<?php
/**
 * Приём заказов со страницы maleval.ru/photo: заказ → файлы в Телеграм → ссылка на оплату (Продамус).
 * Настройки (токен, оплата) — в config.php.
 */
const MAX_PHOTOS  = 200;
const MAX_FILE_MB = 20;
const RATE_LIMIT  = 600;        // запросов с одного IP…
const RATE_WINDOW = 600;        // …за 10 минут

// Не даём предупреждениям PHP попадать в ответ и ломать JSON
error_reporting(E_ALL);
ini_set('display_errors', '0');
ob_start();

require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out($ok, $error = null, $code = 200, $extra = []) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    echo json_encode($ok ? array_merge(['ok' => true], $extra) : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) ob_end_clean();
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
        echo json_encode(['ok' => false, 'error' => 'PHP: ' . $e['message']], JSON_UNESCAPED_UNICODE);
    }
});

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(false, 'метод не поддерживается', 405);
if (!function_exists('curl_init')) out(false, 'на сервере не включён cURL', 500);
if (!empty($_POST['website'])) out(true);                       // ловушка для ботов

// Ограничение частоты по IP
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
$rl = sys_get_temp_dir() . '/maleval_photo_' . md5($ip);
$now = time(); $hits = [];
if (is_file($rl)) $hits = array_filter(array_map('intval', explode(',', (string)@file_get_contents($rl))), function ($t) use ($now) { return $t > $now - RATE_WINDOW; });
if (count($hits) >= RATE_LIMIT) out(false, 'слишком много запросов, попробуйте через несколько минут', 429);
$hits[] = $now;
@file_put_contents($rl, implode(',', $hits), LOCK_EX);

function field($k, $max = 100) { return mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max); }
$action = field('action', 20);
$phone  = field('phone', 25);
$digits = preg_replace('/\D/', '', $phone);
if (strlen($digits) === 11 && $digits[0] === '8') $digits = '7' . substr($digits, 1);

// ===== 0. Личный кабинет =====
$account = auth_user();

if ($action === 'ping') { presence_touch(field('vid', 40)); out(true); }   // пульс присутствия (онлайн сейчас)
if ($action === 'stage') { stage_mark(field('vid', 40), field('st', 10)); out(true); }   // шаг воронки: добавил фото / дошёл до оформления

if ($action === 'hit') {                                        // маяк визита — аналитика источников (метка листовки ?s=, переход)
    $vid = preg_replace('/[^a-z0-9]/', '', mb_strtolower(field('vid', 40)));
    presence_touch($vid);
    visit_log([
        's'   => src_norm(field('s', 40)),
        'p'   => promo_norm(field('p', 30)),
        'ref' => ref_host(field('sref', 300)),
        'kw'  => kw_clean(field('kw', 150)),
        'vid' => $vid,
        'dev' => field('dev', 1) === 'd' ? 'd' : 'm',
        'ip'  => $ip,
    ]);
    out(true);
}

if ($action === 'me') {
    if (function_exists('abandoned_run') && random_int(1, 4) === 1) register_shutdown_function(function () { if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); abandoned_run(); if (function_exists('noorder_run')) noorder_run(); });
    if (function_exists('ozon_conn_remind') && random_int(1, 10) === 1) ozon_conn_remind();   // напоминание о переподключении Ozon
    if (function_exists('bonus_remind_run') && random_int(1, 10) === 1)          // раз в сутки: письма «медяки скоро сгорят» — уже после ответа клиенту
        register_shutdown_function(function () { if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); @set_time_limit(300); bonus_remind_run(); abandoned_run(); if (function_exists('noorder_run')) noorder_run(); backup_daily(); });
    $ozon = ozon_price();
    $fmtPrices = [];   // цены печати по форматам (из админки) — для витрины фотосайта
    foreach (array_keys(FORMATS) as $fk) $fmtPrices[$fk] = ['gloss' => fmt_price_of($fk, 'gloss'), 'satin' => fmt_price_of($fk, 'satin')];
    $ozx = ['ozon' => $ozon, 'ozonApi' => $ozon > 0 && ozon_on(), 'cashback' => cb_pct(), 'cbDays' => cb_days(), 'bulk' => (object)array_map(function ($t) { return (object)$t; }, bulk_tiers()), 'gift' => (object)array_map(function ($t) { return (object)$t; }, gift_tiers()), 'giftEvery' => (object)(defined('GIFT_PAIR') && is_array(GIFT_PAIR) ? GIFT_PAIR : []), 'promosLive' => (object)promos_live(), 'promoSum' => promo_min_sum(), 'bonusPct' => bonus_max_pct(), 'payMin' => pay_min(), 'minPhotos' => (object)(defined('MIN_PHOTOS') && is_array(MIN_PHOTOS) ? MIN_PHOTOS : []), 'freeFrom' => free_delivery_from(), 'minOrder' => min_order(), 'prices' => (object)array_map(function ($x) { return (object)$x; }, $fmtPrices)];
    $ozx['cabPromos'] = cab_promos();                       // промокоды на 2-й и 3-й заказ — в личном кабинете
    $ozx['metrika'] = defined('METRIKA_ID') ? (string)METRIKA_ID : '';   // номер счётчика Яндекс Метрики
    $ozx['clothes'] = clothes_cat(); $ozx['side2'] = clothes_side2(); $ozx['clEmb'] = clothes_emb();   // каталог одежды для maleval.ru/clothes
    if ($ozx['ozonApi']) $ozx['ozonFmts'] = array_values(array_filter(array_keys(defined('OZON_ITEMS') ? OZON_ITEMS : []), 'ozon_item'));
    if (!auth_on()) out(true, null, 200, ['auth' => false] + $ozx);
    out(true, null, 200, ['auth' => true, 'levels' => defined('LOYALTY') ? LOYALTY : [], 'user' => $account ? user_public($account) : null] + $ozx);
}
// Проверка «включён ли VPN» (IP вне России) — для плашки перед оплатой
if ($action === 'vpncheck') {
    out(true, null, 200, function_exists('vpn_status') ? vpn_status() : ['vpn' => false, 'country' => '']);
}
// Карта пунктов выдачи Ozon
if ($action === 'ozmap') {
    if (!ozon_on()) out(false, 'карта Ozon недоступна', 400);
    $f = function ($k) { return (float)str_replace(',', '.', field($k, 20)); };
    list($ok, $r) = ozon_map([$f('lb_lat'), $f('lb_long')], [$f('rt_lat'), $f('rt_long')], (int)field('zoom', 3));
    if (!$ok) out(false, $r, 502);
    out(true, null, 200, ['clusters' => $r]);
}
if ($action === 'ozpoints') {
    if (!ozon_on()) out(false, 'карта Ozon недоступна', 400);
    list($ok, $r) = ozon_points(explode(',', field('ids', 2200)));
    if (!$ok) out(false, $r, 502);
    out(true, null, 200, ['points' => $r]);
}
if ($action === 'ozsave' || $action === 'ozsel' || $action === 'ozdel') {   // пункты Ozon в кабинете
    if (!$account) out(false, 'войдите в кабинет', 401);
    $pid = preg_replace('/\D/', '', field('id', 25));
    if ($pid === '') out(false, 'не указан пункт', 400);
    if ($action === 'ozsel') user_ozon_select($account, $pid);
    elseif ($action === 'ozdel') user_ozon_del($account, $pid);
    else {
        if (!ozon_on()) out(false, 'карта Ozon недоступна', 400);
        list($ok, $pts) = ozon_points([$pid]);
        if (!$ok) out(false, $pts, 502);
        if (!$pts) out(false, 'пункт не найден', 404);
        user_ozon_add($account, $pts[0]);
    }
    out(true, null, 200, ['user' => user_public($account)]);
}
if ($action === 'otp') {
    if (!auth_on()) out(false, 'вход пока не подключён', 400);
    $em = email_norm(field('email', 100));
    if ($e = email_check($em)) out(false, $e, 400);
    list($ok, $err) = otp_request($em, $ip);
    if (!$ok) out(false, $err, 429);
    out(true);
}
if ($action === 'login') {
    if (!auth_on()) out(false, 'вход пока не подключён', 400);
    $em = email_norm(field('email', 100));
    if ($e = email_check($em)) out(false, $e, 400);
    list($ok, $err) = otp_verify($em, field('code', 8));
    if (!$ok) out(false, $err, 400);
    auth_set($em);
    $nm = trim(preg_replace('/\s+/u', ' ', field('name', 40)));
    $isNew = false;
    $refBy = ref_owner(field('ref', 12)); if ($refBy === $em) $refBy = null;   // пришёл по ссылке друга (себя пригласить нельзя)
    $src = src_norm(field('src', 40)); $srefh = ref_host(field('sref', 300));   // источник регистрации: метка листовки и переход
    $kw = kw_clean(field('kw', 150)); $cmp = kw_clean(field('cmp', 120));        // ключевая фраза и кампания Директа
    $vid = preg_replace('/[^a-z0-9]/', '', mb_strtolower(field('vid', 40)));     // устройство — для склейки с анонимными визитами
    $u = user_update($em, function ($u) use ($nm, &$isNew, $refBy, $src, $srefh, $vid, $kw, $cmp) {
        if (empty($u['last_login']) && empty($u['registered'])) { $isNew = true; $u['registered'] = date('Y-m-d H:i:s'); if ($refBy && empty($u['orders'])) $u['ref_by'] = $refBy;
            if ($src !== '') $u['src'] = $src; if ($srefh !== '' && $srefh !== 'прямой') $u['ref_host'] = $srefh; if ($kw !== '') $u['kw'] = $kw; if ($cmp !== '') $u['cmp'] = $cmp; }
        if ($vid !== '') { $vs = $u['vids'] ?? []; if (!in_array($vid, $vs, true)) { $vs[] = $vid; $u['vids'] = array_slice($vs, -10); } }
        $u['last_login'] = date('Y-m-d H:i:s'); if (mb_strlen($nm) >= 2) $u['name'] = $nm; return $u;
    });
    if ($isNew) {                                                 // первый вход = регистрация → уведомление в Телеграм (удалится, когда клиент оформит заказ)
        if (!empty($u['ref_by'])) user_update($u['ref_by'], function ($r) { $r['ref_reg_n'] = (int)($r['ref_reg_n'] ?? 0) + 1; return $r; });
        reg_notify($em);
    }
    out(true, null, 200, ['user' => user_public($em)]);
}
if ($action === 'logout') { auth_clear(); out(true); }
if ($action === 'passlogin') {
    if (!auth_on()) out(false, 'вход пока не подключён', 400);
    $em = email_norm(field('email', 100));
    if ($e = email_check($em)) out(false, $e, 400);
    list($ok, $err) = pass_login($em, (string)($_POST['password'] ?? ''), $ip);
    if (!$ok) out(false, $err, 400);
    auth_set($em);
    user_update($em, function ($u) { $u['last_login'] = date('Y-m-d H:i:s'); return $u; });
    out(true, null, 200, ['user' => user_public($em)]);
}
// ===== Вход по Face ID / отпечатку (ключи доступа) =====
if (in_array($action, ['pk_reg_opts', 'pk_reg', 'pk_del', 'pk_login_opts', 'pk_login'], true)) {
    if (!auth_on()) out(false, 'вход пока не подключён', 400);
    try {
        if ($action === 'pk_login_opts') out(true, null, 200, ['options' => pk_login_options($ip)]);
        if ($action === 'pk_login') {
            $em = pk_login(field('token', 40), (string)($_POST['id'] ?? ''), (string)($_POST['clientDataJSON'] ?? ''), (string)($_POST['authenticatorData'] ?? ''),
                           (string)($_POST['signature'] ?? ''), (string)($_POST['userHandle'] ?? ''));
            auth_set($em);
            out(true, null, 200, ['user' => user_public($em)]);
        }
        if (!$account) out(false, 'войдите в кабинет', 401);
        if ($action === 'pk_reg_opts') out(true, null, 200, ['options' => pk_reg_options($account)]);
        if ($action === 'pk_reg') pk_register($account, (string)($_POST['clientDataJSON'] ?? ''), (string)($_POST['attestationObject'] ?? ''));
        if ($action === 'pk_del') pk_delete($account, (string)($_POST['id'] ?? ''));
        out(true, null, 200, ['user' => user_public($account)]);
    } catch (Throwable $e) { out(false, $e instanceof Exception ? $e->getMessage() : 'не удалось проверить ключ устройства', 400); }
}
// ===== Статусы заказов =====
if ($action === 'trackpay') {         // оплата по ссылке из письма / кабинета
    if (!preg_match('/^(\d{3,10})-([a-f0-9]{16})$/', field('code', 40), $m) || !hash_equals(track_sig($m[1]), $m[2])) out(false, 'ссылка неверная', 404);
    $o = order_load($m[1]);
    if (!$o) out(false, 'заказ не найден', 404);
    if (!empty($o['paid'])) out(true, null, 200, ['paid' => true]);
    if (!empty($o['cancelled'])) out(false, 'заказ отменён', 400);
    if ((int)$o['received'] < (int)$o['sheets'] || (int)$o['sum'] <= 0 || !payments_on()) out(false, 'оплата по ссылке недоступна — напишите нам', 400);
    $method = field('method', 5);
    respond_now(['ok' => true, 'url' => payment_url($o, in_array($method, ['AC', 'SBP'], true) ? $method : ''), 'sum' => $o['sum']]);
    announce_order($o['order']);
    exit;
}
if ($action === 'cbhist') {           // история медяков для кабинета
    if (!$account) out(false, 'войдите в кабинет', 401);
    out(true, null, 200, ['items' => cb_history($account), 'days' => cb_days(), 'pct' => cb_pct(), 'max' => bonus_max_pct(), 'ref' => ref_bonus()]);
}
if ($action === 'myorders') {
    if (!$account) out(false, 'войдите в кабинет', 401);
    out(true, null, 200, ['orders' => array_map('order_public', orders_of($account))]);
}
if ($action === 'cancel') {          // отмена заказа клиентом — только до оплаты
    if (!preg_match('/^(\d{3,10})-([a-f0-9]{16})$/', field('code', 40), $m) || !hash_equals(track_sig($m[1]), $m[2])) out(false, 'ссылка неверная', 404);
    $o = order_load($m[1]);
    if (!$o) out(false, 'заказ не найден', 404);
    if (!empty($o['paid'])) out(false, 'заказ уже оплачен — отмена невозможна, напишите нам', 400);
    if (empty($o['cancelled'])) {
        $o = order_update($m[1], function ($x) { $x['cancelled'] = true; $x['cancelled_at'] = date('Y-m-d H:i:s'); return $x; });
        if (!empty($o['announced'])) {                 // если о заказе уже сообщали в Телеграм — меняем статус
            if (!order_tg_cancelled($o)) notify('Заказ отменён № ' . $o['order'], "❌ <b>Заказ № " . h($o['order']) . " отменён клиентом</b> (до оплаты)\n👉 " . admin_url($o['order']));
        }
    }
    out(true, null, 200, ['order' => order_public($o)]);
}
if ($action === 'paidstate') {                  // проверка оплаты после возврата с Продамуса (вебхук мог прийти с задержкой)
    $num = preg_replace('/\D/', '', field('order', 20));
    $o = $num !== '' ? order_load($num) : null;
    if (!$o) out(false, 'заказ не найден', 404);
    $ph = preg_replace('/\D/', '', field('phone', 20));         // лёгкая проверка владельца по телефону
    if ($ph !== '' && substr((string)$o['digits'], -10) !== substr($ph, -10)) out(false, 'нет доступа', 403);
    out(true, null, 200, ['paid' => !empty($o['paid']), 'cancelled' => !empty($o['cancelled']), 'track' => track_url($o['order']), 'tg' => tg_track_link($o['order'])]);
}
if ($action === 'track') {
    if (!preg_match('/^(\d{3,10})-([a-f0-9]{16})$/', field('code', 40), $m) || !hash_equals(track_sig($m[1]), $m[2])) out(false, 'ссылка неверная', 404);
    $o = order_load($m[1]);
    if (!$o) out(false, 'заказ не найден — возможно, он уже в архиве', 404);
    out(true, null, 200, ['order' => order_public($o)]);
}
if ($action === 'news') {             // согласие на рассылку из кабинета
    if (!$account) out(false, 'войдите в кабинет', 401);
    news_set($account, field('on', 1) === '1');
    out(true, null, 200, ['user' => user_public($account)]);
}
if ($action === 'setpass' || $action === 'delpass') {
    if (!$account) out(false, 'войдите в кабинет', 401);
    if ($action === 'delpass') pass_set($account, null);
    else {
        $p = (string)($_POST['password'] ?? '');
        if ($e = pass_check($p)) out(false, $e, 400);
        pass_set($account, $p);
    }
    out(true, null, 200, ['user' => user_public($account)]);
}
if ($action === 'setname') {          // изменить имя в кабинете
    if (!$account) out(false, 'войдите в кабинет', 401);
    $nm = trim(preg_replace('/\s+/u', ' ', field('name', 40)));
    if (mb_strlen($nm) < 2) out(false, 'введите имя', 400);
    user_update($account, function ($u) use ($nm) { $u['name'] = $nm; return $u; });
    out(true, null, 200, ['user' => user_public($account)]);
}

if ($action === 'setnick') {          // ник в кабинете (развлекательный, на доставку не влияет)
    if (!$account) out(false, 'войдите в кабинет', 401);
    $nk = trim(preg_replace('/\s+/u', ' ', field('nick', 40)));
    $nk = mb_substr(preg_replace('/[^\p{L}\p{N} \-]+/u', '', $nk), 0, 30);
    if (mb_strlen($nk) < 2) out(false, 'ник слишком короткий', 400);
    user_update($account, function ($u) use ($nk) { $u['nick'] = $nk; return $u; });
    out(true, null, 200, ['user' => user_public($account)]);
}

// ===== 1. Новый заказ =====
if ($action === 'order') {
    $name   = field('name', 60);
    $paperK = field('paper', 10);
    $fmtK   = field('format', 12);
    $shapes = preg_replace('/[^\p{L}\d ,]/u', '', field('shapes', 80));
    if (mb_strlen($name) < 2) out(false, 'не указано имя', 400);
    if (strlen($digits) !== 11) out(false, 'неверный телефон', 400);
    $email  = field('email', 100);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(false, 'неверная электронная почта', 400);
    if ($account && email_norm($email) !== $account) out(false, 'почта в заказе должна совпадать с почтой кабинета', 400);
    if (field('consent_pd', 2) !== '1' || field('consent_offer', 2) !== '1')
        out(false, 'нужно согласие на обработку персональных данных и принятие оферты', 400);
    $isCl = field('kind', 10) === 'clothes';                         // заказ одежды с печатью (maleval.ru/clothes)
    $clItems = []; $clMeta = []; $freePh = 0;
    if ($isCl) {
        list($clItems, $full, $photos, $sheets, $clMeta) = array_pad(clothes_parse($_POST['items'] ?? ''), 5, null);
        if ($clItems === null) out(false, $full, 400);
        $fmtK = 'clothes'; $fmtName = 'Одежда с печатью'; $paperK = ''; $price = 0; $isSheet = false; $units = $photos;
    } else {
    if ($fmtK === 'docs') $paperK = 'satin';                     // фото на документы — только матовая бумага
    if (in_array($fmtK, ['polaroid', 'instax', 'strip'], true)) $paperK = 'satin';   // поларойд, инстакс, стрип — только сатин
    if (in_array($fmtK, ['p10x15', 'a5', 'a4'], true)) $paperK = 'gloss';             // 10×15, А5, А4 — только глянец
    if (!isset(PAPERS[$paperK])) out(false, 'неизвестная бумага', 400);
    if (!isset(FORMATS[$fmtK])) out(false, 'неизвестный формат', 400);

    list($fmtName, $pGloss, $pSatin, $isSheet) = FORMATS[$fmtK];
    $pGloss = fmt_price_of($fmtK, 'gloss'); $pSatin = fmt_price_of($fmtK, 'satin');   // цены из админки перекрывают константы
    $price  = $paperK === 'satin' ? $pSatin : $pGloss;
    $photos = max(1, min(MAX_PHOTOS, (int)($_POST['photos'] ?? 0)));
    // стрип: до 3 фото в стрипе; стрипов не меньше ceil(фото/3) и не больше числа фото (в стрипе бывают пустые места)
    $strips = max(0, (int)($_POST['strips'] ?? 0));                  // число полос стрипа (с клиента)
    $units  = $fmtK === 'strip' ? max((int)ceil($photos / 3), $strips) : $photos;
    $perSheet = ['polaroid' => 2, 'instax' => 4];                    // карточек на листе 10×15
    $onSheet  = isset($perSheet[$fmtK]) || $fmtK === 'strip';        // печатаем листами 10×15
    $sheets   = $fmtK === 'strip' ? (int)ceil($units / 2) : (isset($perSheet[$fmtK]) ? (int)ceil($photos / $perSheet[$fmtK]) : $units);   // стрип — 2 полосы на лист
    $freePh = gift_free($fmtK, $photos);                             // фото в подарок за количество (поларойд 6+1 …)
    $full   = $fmtK === 'strip' ? $units * $price : ($photos - $freePh) * $price;   // стрип — цена за полосу (до 3 фото), остальные — за фото
    }
    // Получение: самовывоз или доставка Ozon в пункт выдачи
    $delivery = field('delivery', 10) === 'ozon' ? 'ozon' : 'pickup';
    $ozonCity = $ozonPvz = $ozonPointId = ''; $deliveryPrice = 0;
    if ($delivery === 'ozon') {
        if (ozon_price() <= 0) out(false, 'доставка сейчас недоступна, выберите самовывоз', 400);
        $deliveryPrice = ozon_price();
        if (ozon_on()) {
            // Пункт выбран на карте Ozon: проверяем точку, телефон покупателя и наличие товара
            $ozonPointId = preg_replace('/\D/', '', field('ozon_point', 25));
            if ($ozonPointId === '') out(false, 'выберите пункт выдачи Ozon на карте', 400);
            if (count(preg_split('/\s+/u', trim(field('name', 60)))) < 2) out(false, 'для доставки Ozon укажите имя и фамилию получателя', 400);
            list($ok, $pts) = ozon_points([$ozonPointId]);
            if (!$ok) out(false, $pts, 502);
            if (!$pts || !$pts[0]['enabled']) out(false, 'этот пункт выдачи сейчас не работает, выберите другой', 400);
            $ozonCity = $pts[0]['city']; $ozonPvz = trim($pts[0]['name'] . ', ' . $pts[0]['address'], ', ');
            if ($account) user_ozon_add($account, $pts[0]);
            list($ok, $err) = ozon_check_phone($digits);
            if (!$ok) out(false, $err, 400);
            list($ok, $err) = ozon_checkout($digits, $fmtK, $isCl ? $photos : max(1, min(MAX_PHOTOS, (int)($_POST['photos'] ?? 0))), $ozonPointId);
            if (!$ok) out(false, 'доставка в этот пункт недоступна: ' . $err, 400);
        } else {
            $ozonCity = field('ozon_city', 60); $ozonPvz = field('ozon_pvz', 200);
            if (mb_strlen($ozonCity) < 2) out(false, 'укажите город для доставки', 400);
            if (mb_strlen($ozonPvz) < 5) out(false, 'укажите адрес пункта выдачи Ozon', 400);
        }
    }
    list($promoPct, $promoErr, $promoRub) = array_pad(promo_check(field('promo', 30), $digits, $account), 3, null);
    if ($promoErr !== '') out(false, 'промокод: ' . $promoErr, 400);
    if (promo_norm(field('promo', 30)) !== '' && !promo_no_min(field('promo', 30))) {   // промокоды — при заказе печати от PROMO_MIN_SUM ₽ (кроме ПРИВЕТ)
        $pms = promo_min_sum_for(field('promo', 30));
        if ($full < $pms) out(false, "промокод: действует при заказе от {$pms} ₽", 400);
    }
    $loyalPct = $account ? loyalty_level((float)user_load($account)['spent'])[0] : 0;
    list($pct, $why) = best_discount($photos, $promoPct, $loyalPct, $fmtK);
    $discount = (int)ceil($full * $pct / 100);                 // копейки отбрасываем: итог округляем вниз
    $gift = ''; $giftCode = '';
    if ($promoRub && !empty($promoRub['pair'])) {                 // промокод 1+1: ровно 2 поларойда — второй бесплатно
        if ($fmtK !== $promoRub['fmt'] || $photos !== (int)$promoRub['pair']) out(false, 'промокод: действует на заказ ровно из ' . (int)$promoRub['pair'] . ' фото формата «' . (FORMATS[$promoRub['fmt']][0] ?? $promoRub['fmt']) . '»', 400);
        $promoRub = ['rub' => $price * ((int)$promoRub['pair'] - 1)];
    }
    if ($promoRub && !empty($promoRub['gift'])) {                 // промокод-подарок: к заказу кладём подарок (ДРУГ — ещё и скидка %, подарок от REF_MIN ₽)
        $gift = empty($promoRub['giftMin']) || $full >= $promoRub['giftMin'] ? $promoRub['gift'] : ''; $giftCode = promo_norm(field('promo', 30)); $promoRub = null;
    }
    if ($promoRub) {                                              // промокод в рублях: от N фото, скидки не суммируются — берём большую
        $rd = min($full, $promoRub['rub']);
        if ($rd > $discount) { $discount = $rd; $pct = 0; $why = 'promo'; }
    }
    $minOrder = $fmtK === 'strip' ? 0 : min_order();   // стрип — без пола MIN_ORDER (1 полоса = цена полосы)
    $minPh = $fmtK === 'strip' ? 0 : min_photos($fmtK);
    $minExtra = 0;                                                // меньше минимума фото — доплата до минимальной суммы
    if ($minPh > 0) { if ($photos < $minPh) $minExtra = max(0, ($minPh - gift_free($fmtK, $minPh)) * $price - ($full - $discount)); }
    elseif ($minOrder > 0 && $full - $discount < $minOrder) $minExtra = $minOrder - ($full - $discount);   // без минимума в фото — доплата до MIN_ORDER
    if ($full - $discount + $minExtra < pay_min()) $minExtra = pay_min() - ($full - $discount);   // платёж не меньше минимума Продамуса
    if ($deliveryPrice > 0 && free_delivery_from() > 0 && $full - $discount + $minExtra >= free_delivery_from()) { $deliveryPrice = 0; $freeDelivery = true; }   // бесплатная доставка от суммы
    $sum    = $full - $discount + $minExtra + $deliveryPrice;

    orders_cleanup();
    $num = new_order_number();
    // Оплата медяками: бронируем на счёте (вернутся, если заказ не оплатят за сутки)
    $bonus = 0;
    $bonusN = 0;
    if ($account && field('bonus', 1) === '1') {                 // медяками — только целые фото / вещи
        $bu = [];
        if ($isCl) foreach ($clItems as $it) for ($i = 0; $i < (int)$it['q']; $i++) $bu[] = (int)$it['unit'];
        else $bu = array_fill(0, max(0, $photos - $freePh), (int)$price);
        $goodsSum = $sum - $deliveryPrice;
        user_update($account, function ($u) use (&$bonus, &$bonusN, $bu, $goodsSum, $sum, $num) {
            cb_sweep($u); list($bonusN, $want) = bonus_plan($bu, $goodsSum, $sum, cb_balance($u));
            $bonus = $want > 0 ? cb_take($u, $want, $num) : 0; return $u; });
    }
    $total = $sum; $sum -= $bonus;
    $o = [
        'order' => $num, 'created' => date('Y-m-d H:i:s'),
        'name' => $name, 'phone' => $phone, 'digits' => $digits, 'email' => $email,
        'format' => $fmtK, 'fmtName' => $fmtName, 'paper' => $paperK, 'paperName' => $isCl ? 'DTF-печать' : ($fmtK === 'docs' ? 'Матовая' : PAPERS[$paperK]),
        'kind' => $isCl ? 'clothes' : 'photo', 'items' => $clItems, 'files_meta' => $clMeta,
        'price' => $price, 'photos' => $photos, 'free_photos' => $freePh, 'sheets' => $sheets, 'sum' => $sum,
        'full' => $full, 'discount' => $discount, 'pct' => $pct, 'min_extra' => $minExtra,
        'promo' => $why === 'promo' ? promo_norm(field('promo', 30)) : ($why === 'bulk' ? 'за количество' : ($why === 'loyal' ? 'накопительная' : '')),
        'promo_code' => $why === 'promo' ? promo_norm(field('promo', 30)) : $giftCode,
        'gift' => $gift,
        'account' => $account ?: '',
        'src' => src_norm(field('src', 40)), 'ref_host' => ref_host(field('sref', 300)), 'vid' => preg_replace('/[^a-z0-9]/', '', mb_strtolower(field('vid', 40))),   // метка листовки, источник перехода и устройство — для аналитики
        'yclid' => preg_replace('/[^A-Za-z0-9_-]/', '', field('yclid', 100)),   // рекламный клик Яндекс.Директа — для офлайн-конверсий
        'kw' => kw_clean(field('kw', 150)), 'cmp' => kw_clean(field('cmp', 120)), 'cnt' => kw_clean(field('cnt', 120)),   // ключевая фраза, кампания и объявление Директа
        'delivery' => $delivery, 'delivery_price' => $deliveryPrice, 'ozon_city' => $ozonCity, 'ozon_pvz' => $ozonPvz, 'ozon_point_id' => $ozonPointId,
        'total' => $total, 'bonus' => $bonus, 'bonus_n' => $bonusN, 'news' => field('news', 1) === '1',
        'received' => 0, 'paid' => false,
        'consent' => ['time' => date('Y-m-d H:i:s'), 'ip' => $ip, 'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)],
    ];
    if (field('news', 1) === '1') news_set($email, true);   // согласие на рассылку из формы заказа
    if (!order_save($o)) {
        if ($bonus) user_update($account, function ($u) use ($num) { cb_release($u, $num); return $u; });
        out(false, 'не удалось сохранить заказ на сервере (права на папку data)', 500);
    }

    // В Телеграм — только номер, формат и сумма. Имя, телефон и фото остаются на сервере в РФ.
    $shapeLine = '';
    if ($shapes !== '' && in_array($fmtK, ['polaroid', 'instax'], true)) $shapeLine = "🔲 Форма: {$shapes}\n";
    if ($shapes !== '' && in_array($fmtK, ['a4', 'a5', 'p10x15'], true)) $shapeLine = "🔲 Размещение: {$shapes}\n";
    if ($shapes !== '' && $fmtK === 'docs') $shapeLine = "🪪 Документ: {$shapes}\n";
    $contact = "\n👤 " . h($name) . "\n📞 " . h($phone) . "\n"       // контакты клиента и адрес доставки — для менеджера
             . ($email !== '' ? "📧 " . h($email) . "\n" : '')
             . ($delivery === 'ozon' ? "📍 " . h($ozonCity) . ($ozonPvz !== '' ? ": " . h($ozonPvz) : '') . "\n" : '');
    if ($isCl) {
        $lines = '';
        foreach ($clItems as $it) $lines .= '👕 ' . h($it['label']) . ' — ' . h(implode(' + ', array_map(function ($sd) use ($it) { return ($sd === 'back' ? 'спина' : 'перед') . (($it['place'][$sd]['d'] ?? '') === 'papa' ? ' (дизайн PAPA)' : ''); }, $it['sides']))) . (!empty($it['emb']) ? ' · 🧵 вышивка «' . h($it['emb']['text']) . '» (' . ($it['emb']['color'] === 'black' ? 'чёрная нить' : 'розовая нить') . ')' : '') . " · {$it['q']} × " . rub($it['unit']) . "\n";
        $text = "👕 <b>Новый заказ одежды № " . h($o['order']) . "</b>\n" . $lines
              . "🧾 Вещей: {$photos} на " . rub($full) . ($discount ? ' − ' . ($pct ? "{$pct}%" : rub($discount)) . ' = ' . rub($full - $discount) : '') . "\n"
              . ($minExtra ? "➕ До минимального заказа: " . rub($minExtra) . "\n" : '')
              . ($gift !== '' ? "🎁 Подарок по промокоду " . h($giftCode) . ': <b>' . h($gift) . "</b>\n" : '')
              . ($discount ? "🏷 Скидка: " . h($o["promo"]) . "\n" : "")
              . ($delivery === 'ozon' ? "🚚 Доставка Ozon в ПВЗ: " . ($deliveryPrice ? '+' . rub($deliveryPrice) : 'бесплатно') . "\n" : "🏠 Самовывоз\n")
              . ($bonus ? "🎁 Медяками: −" . rub($bonus) . ($bonusN ? " (" . $bonusN . ($isCl ? " шт." : " фото") . ")" : '') . "\n" : '')
              . "💰 Итого: <b>" . rub($sum) . "</b>\n"
              . "🗂 Файлов: {$sheets} (исходники и схемы размещения)\n"
              . ($sum <= 0 ? '' : (payments_on() ? "⏳ Ожидает оплаты\n" : "💬 Онлайн-оплата не подключена — связаться для оплаты\n"))
              . $contact . "👉 Контакты и файлы: " . admin_url($o['order']);
    } else
    $text = "🖼 <b>Новый заказ № " . h($o['order']) . "</b> — " . h($fmtName) . "\n"
          . "📄 Бумага: " . h($fmtK === 'docs' ? 'Матовая' : PAPERS[$paperK]) . "\n"
          . h($shapeLine)
          . ($fmtK === 'strip' ? "🎞 Стрипов: {$units} × {$price} ₽ (фото: {$photos}) = " : "📷 Фото: " . ($photos - $freePh) . " × {$price} ₽ = ") . ($discount ? rub($full) . ($pct ? " − {$pct}% = " : ' − ' . rub($discount) . ' = ') : '') . rub($full - $discount) . "\n"
          . ($freePh ? (gift_every($fmtK) > 1 ? "🎁 Акция 1+1: <b>{$freePh} фото</b> в подарок (оплачено " : "🎁 В подарок за количество: <b>{$freePh} фото</b> (оплачено ") . ($photos - $freePh) . ")\n" : '')
          . ($minExtra ? "➕ До минимального заказа: " . rub($minExtra) . "\n" : '')
          . ($gift !== '' ? "🎁 Подарок по промокоду " . h($giftCode) . ': <b>' . h($gift) . "</b>\n" : '')
          . ($discount ? "🏷 Скидка: " . h($o["promo"]) . "\n" : "")
          . ($delivery === 'ozon' ? "🚚 Доставка Ozon в ПВЗ: " . ($deliveryPrice ? '+' . rub($deliveryPrice) : 'бесплатно') . "\n" : "🏠 Самовывоз\n")
          . ($bonus ? "🎁 Медяками: −" . rub($bonus) . ($bonusN ? " (" . $bonusN . ($isCl ? " шт." : " фото") . ")" : '') . "\n" : '')
          . "💰 Итого: <b>" . rub($sum) . "</b>" . ($bonus && $sum <= 0 ? ' — полностью медяками' : '') . "\n"
          . ($onSheet || $fmtK === 'docs' ? "🗂 Листов 10×15: {$sheets}\n" : "🗂 Файлов: {$sheets}\n")
          . ($sum <= 0 ? '' : (payments_on() ? "⏳ Ожидает оплаты\n" : "💬 Онлайн-оплата не подключена — связаться для оплаты\n"))
          . $contact . "👉 Контакты и файлы: " . admin_url($o['order']);
    // Уведомление уйдёт, только когда клиент перейдёт к оплате (см. ниже, действие pay)
    order_update($o['order'], function ($x) use ($text) { $x['announce'] = $text; return $x; });
    out(true, null, 200, ['order' => $o['order'], 'tg' => tg_track_link($o['order']), 'track' => track_url($o['order'])]);
}

// ===== Проверка промокода (до оформления) =====
if ($action === 'promo') {
    list($pct, $err, $rubP) = array_pad(promo_check(field('promo', 30), $digits, $account), 3, null);
    if ($err !== '') out(false, $err, 400);
    out(true, null, 200, ['pct' => $pct, 'nomin' => promo_no_min(field('promo', 30)), 'minSum' => promo_min_sum_for(field('promo', 30))] + ($rubP ? ['rub' => $rubP['rub'], 'min' => $rubP['min']] + (!empty($rubP['gift']) ? ['gift' => $rubP['gift'], 'giftMin' => (int)($rubP['giftMin'] ?? 0)] : []) + (!empty($rubP['pair']) ? ['pair' => $rubP['pair'], 'fmt' => $rubP['fmt']] : []) : []));
}

// Дальше — только для существующего заказа этого же клиента
$order = preg_replace('/\D/', '', field('order', 10));
$o = $order !== '' ? order_load($order) : null;
if (!$o || $o['digits'] !== $digits) out(false, 'заказ не найден', 404);

// ===== 2. Файл для печати =====
if ($action === 'sheet') {
    $f = isset($_FILES['file']) ? $_FILES['file'] : null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        $code = $f ? $f['error'] : -1;
        out(false, ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE)
            ? 'файл больше лимита сервера (upload_max_filesize)' : 'файл не получен (код ' . $code . ')', 400);
    }
    if ($f['size'] > MAX_FILE_MB * 1024 * 1024) out(false, 'файл слишком большой', 400);
    $magic = @file_get_contents($f['tmp_name'], false, null, 0, 4);
    $isPng = order_is_clothes($o) && $magic === "\x89PNG";              // у одежды исходник может быть PNG (с прозрачностью)
    if (!$isPng && substr((string)$magic, 0, 3) !== "\xFF\xD8\xFF") out(false, order_is_clothes($o) ? 'ожидался JPEG или PNG' : 'ожидался JPEG', 400);
    $index = max(1, min((int)$o['sheets'], (int)($_POST['index'] ?? 1)));

    if (!file_save($o['order'], $index, $f['tmp_name'])) out(false, 'не удалось сохранить файл на сервере (права на папку data)', 500);
    $first = false;
    $o2 = order_update($o['order'], function ($x) use ($index, &$first) {
        $got = isset($x['got']) ? $x['got'] : [];
        $got[$index] = 1; $x['got'] = $got; $x['received'] = count($got);
        if ($x['received'] >= $x['sheets'] && empty($x['files_done'])) { $x['files_done'] = date('Y-m-d H:i:s'); $first = true; }
        return $x;
    });
    out(true);
}

// ===== 2b. Исходное фото клиента (превью для Телеграма) =====
if ($action === 'photo') {
    $f = isset($_FILES['file']) ? $_FILES['file'] : null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) out(false, 'фото не получено', 400);
    if ($f['size'] > MAX_FILE_MB * 1024 * 1024) out(false, 'фото слишком большое', 400);
    $magic = @file_get_contents($f['tmp_name'], false, null, 0, 3);
    if (substr((string)$magic, 0, 3) !== "\xFF\xD8\xFF") out(false, 'ожидался JPEG', 400);
    $total = max(1, min(MAX_PHOTOS, (int)($_POST['total'] ?? $o['photos'])));
    $index = max(1, min($total, (int)($_POST['index'] ?? 1)));
    prev_save($o['order'], $index, $f['tmp_name']);
    order_update($o['order'], function ($x) use ($index) { $p = isset($x['prev_got']) ? $x['prev_got'] : []; $p[$index] = 1; $x['prev_got'] = $p; $x['prev_received'] = count($p); return $x; });
    out(true);
}

// ===== 3. Ссылка на оплату =====
if ($action === 'pay') {
    if (!empty($o['paid'])) out(true, null, 200, ['paid' => true]);
    if ((int)$o['received'] < (int)$o['sheets']) out(false, 'загружены не все файлы заказа (' . (int)$o['received'] . ' из ' . (int)$o['sheets'] . ')', 400);
    if ((int)$o['sum'] <= 0) {          // заказ целиком оплачен медяками
        $first = false;
        $o = order_update($o['order'], function ($x) use (&$first) {
            if (empty($x['paid'])) { $first = true; $x['paid'] = true; $x['paid_at'] = date('Y-m-d H:i:s'); $x['paid_sum'] = 0; $x['paid_bonus'] = true; }
            return $x;
        });
        if ($first) user_on_paid($o, 0);
        respond_now(['ok' => true, 'paid' => true, 'bonus' => true]);
        announce_order($o['order']);
        if ($first) { $o2 = order_load($o['order']);
            if (!$o2 || !order_tg_paid($o2, 'медяками ' . rub($o['bonus'])))
                notify('Оплачен заказ № ' . $o['order'], "✅ <b>Оплачен заказ № " . h($o['order']) . "</b> — медяками " . h(rub($o['bonus'])) . "\n👉 " . admin_url($o['order'])); }
        if ($first) order_mail_client($o, 'Заказ оплачен', mail_text('paid_bonus'));
        exit;
    }
    if (!payments_on()) $resp = ['ok' => true, 'nopay' => true];
    else {
        $method = field('method', 5);
        $resp = ['ok' => true, 'url' => payment_url($o, in_array($method, ['AC', 'SBP'], true) ? $method : ''), 'sum' => $o['sum']];
    }
    respond_now($resp);                 // клиент сразу уходит на оплату…
    announce_order($o['order']);        // …а мы в это время шлём заказ и листы в Телеграм
    exit;
}

out(false, 'неизвестное действие', 400);
