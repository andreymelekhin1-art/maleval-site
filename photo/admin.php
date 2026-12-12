<?php
/**
 * Заказы — страница для сотрудников. Вход по паролю ADMIN_PASSWORD из config.php.
 * Здесь контакты клиентов, файлы для печати (по одному или архивом), статус оплаты.
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax',   // Lax — чтобы вход сохранялся при возврате из Ozon
    'secure' => !empty($_SERVER['HTTPS'])]);
session_name('mlv_admin');
session_start();

function page($title, $body) {
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title><style>'
       . ':root{--bg:#f3f3f1;--ink:#1d1d1f;--muted:#6b6b70;--accent:#2f6fed;--line:#e2e2e0}*{box-sizing:border-box}'
       . 'body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--ink);font-size:14px}'
       . '.wrap{max-width:1100px;margin:0 auto;padding:16px}h1{font-size:20px;margin:0 0 12px}a{color:var(--accent)}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px;margin-bottom:12px}'
       . 'table{border-collapse:collapse;width:100%}th,td{padding:8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{color:var(--muted);font-weight:500}'
       . '.tw{overflow-x:auto}.ok{color:#2e7d32;font-weight:600}.wait{color:#b26a00}.muted{color:var(--muted)}'
       . '.btn{display:inline-block;padding:8px 14px;border-radius:8px;border:1px solid var(--line);background:#fafafa;color:var(--ink);text-decoration:none;cursor:pointer;font-size:14px}'
       . '.btn.p{background:var(--accent);border-color:var(--accent);color:#fff}.btn.d{color:#c62828}'
       . '.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:10px}.grid a{display:block;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:#fff;text-decoration:none;color:var(--muted);font-size:12px}'
       . '.grid img{display:block;width:100%;height:140px;object-fit:contain;background:#f7f7f5}.grid span{display:block;padding:4px 6px}'
       . 'input{padding:10px;border:1px solid var(--line);border-radius:8px;font-size:16px;width:100%;max-width:320px}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}'
       . 'dl{display:grid;grid-template-columns:max-content 1fr;gap:6px 14px;margin:0}dt{color:var(--muted)}'
       . '.wrap.wide{max-width:none}.board{display:flex;gap:10px;overflow-x:auto;padding-bottom:10px;align-items:flex-start}.col{flex:0 0 250px;background:#e9e9e6;border-radius:12px;padding:8px;min-height:120px}'
       . '.col.over{background:#dfe8ff}.colh{display:flex;justify-content:space-between;align-items:baseline;padding:2px 4px 8px;gap:6px}.colh span{color:var(--muted);font-size:12px}'
       . '.cards{display:flex;flex-direction:column;gap:8px;min-height:60px}.kc{background:#fff;border:1px solid var(--line);border-radius:10px;padding:10px;display:flex;flex-direction:column;gap:4px;cursor:grab;font-size:13px}'
       . '.kc.dr{opacity:.4}.kh,.kf{display:flex;justify-content:space-between;gap:6px}.kh span{color:var(--muted);font-size:12px}.ks{font-size:12px;padding:4px;border:1px solid var(--line);border-radius:6px;background:#fafafa;margin-top:2px}'
       . 'select.sel{padding:10px;border:1px solid var(--line);border-radius:8px;font-size:15px;background:#fff}textarea{width:100%;min-height:200px;padding:10px;border:1px solid var(--line);border-radius:8px;font:15px/1.4 system-ui}'
       . '.tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px;margin-bottom:12px}.tile{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px;display:flex;flex-direction:column;gap:4px}'
       . '.tile span{color:var(--muted);font-size:13px}.tile b{font-size:26px;font-weight:700}.tile small{font-size:12px;color:var(--muted)}.neg{color:#c62828;font-weight:600}'
       . '.cwrap{position:relative}.chart{width:100%;height:auto;display:block}.chart .gl{stroke:#ececea;stroke-width:1}.chart .gl.base{stroke:#cfcfcc}.chart .ax{fill:#8a8a8f;font-size:12px}'
       . '.chart .bar{fill:#2f6fed}.chart .hit{fill:transparent;cursor:pointer}.chart .hit.on{fill:rgba(47,111,237,.08)}'
       . '.tip{position:absolute;pointer-events:none;background:#1d1d1f;color:#fff;font-size:13px;padding:8px 10px;border-radius:8px;white-space:nowrap}'
       . '.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:12px}.grid2 .card{margin:0}'
       . '.toast{position:fixed;left:50%;bottom:20px;transform:translateX(-50%);background:#1d1d1f;color:#fff;padding:10px 16px;border-radius:10px;font-size:14px;z-index:9;max-width:90vw}.toast.bad{background:#c62828}'
       . '</style></head><body><div class="wrap' . ($title === 'Воронка' ? ' wide' : '') . '">' . $body . '</div></body></html>';
    exit;
}

// ===== Вход =====
if (ADMIN_PASSWORD === '') page('Заказы', '<div class="card">Страница отключена: задайте ADMIN_PASSWORD в config.php.</div>');
if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: admin.php'); exit; }
if (empty($_SESSION['ok'])) {
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['password'])) {
        if (hash_equals(ADMIN_PASSWORD, (string)$_POST['password'])) {
            session_regenerate_id(true);
            $_SESSION['ok'] = 1; $_SESSION['csrf'] = bin2hex(random_bytes(16));
            header('Location: admin.php' . (isset($_GET['o']) ? '?o=' . preg_replace('/\D/', '', $_GET['o']) : '')); exit;
        }
        sleep(2); $err = '<p style="color:#c62828">Неверный пароль</p>';
    }
    page('Вход', '<div class="card" style="max-width:380px;margin:40px auto"><h1>Заказы · вход</h1>' . $err
        . '<form method="post"><div class="row"><input type="password" name="password" placeholder="Пароль" autofocus required>'
        . '<button class="btn p">Войти</button></div></form></div>');
}
$csrf = $_SESSION['csrf'];
orders_cleanup();
queue_flush();

if (isset($_GET['online'])) { header('Content-Type: application/json'); echo json_encode(['n' => presence_online(300)]); exit; }   // «онлайн сейчас» — для автообновления бейджа

// ===== Файл / архив =====
if (isset($_GET['file'], $_GET['o'])) {
    $num = preg_replace('/\D/', '', $_GET['o']); $list = file_list($num); $i = (int)$_GET['file'];
    if (!isset($list[$i])) { http_response_code(404); exit('нет файла'); }
    $ext = file_ext($list[$i]);
    header('Content-Type: ' . ($ext === 'png' ? 'image/png' : 'image/jpeg'));
    header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="zakaz_' . $num . '_' . str_pad($i, 3, '0', STR_PAD_LEFT) . '.' . $ext . '"');
    file_output($list[$i]); exit;
}
if (isset($_GET['photo'], $_GET['o'])) {
    $num = preg_replace('/\D/', '', $_GET['o']); $list = prev_list($num); $i = (int)$_GET['photo'];
    if (!isset($list[$i])) { http_response_code(404); exit('нет фото'); }
    header('Content-Type: image/jpeg');
    header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="foto_' . $num . '_' . str_pad($i, 3, '0', STR_PAD_LEFT) . '.jpg"');
    file_output($list[$i]); exit;
}
if (isset($_GET['zip'], $_GET['o'])) {
    $num = preg_replace('/\D/', '', $_GET['o']); $list = file_list($num); $prev = prev_list($num);
    if ((!$list && !$prev) || !class_exists('ZipArchive')) { http_response_code(404); exit('архив недоступен — скачайте файлы по одному'); }
    @set_time_limit(300);
    $tmp = tempnam(sys_get_temp_dir(), 'mlvzip'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    foreach ($list as $i => $path) {
        $h = fopen($path, 'rb'); fseek($h, strlen(ORDER_GUARD));
        $z->addFromString('listy/list_' . $num . '_' . str_pad($i, 3, '0', STR_PAD_LEFT) . '.' . file_ext($path), stream_get_contents($h)); fclose($h);
    }
    foreach ($prev as $i => $path) {                                  // + исходные фото
        $h = fopen($path, 'rb'); fseek($h, strlen(ORDER_GUARD));
        $z->addFromString('foto/foto_' . $num . '_' . str_pad($i, 3, '0', STR_PAD_LEFT) . '.jpg', stream_get_contents($h)); fclose($h);
    }
    $z->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="zakaz_' . $num . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp); @unlink($tmp); exit;
}

// ===== Действия =====
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['act'], $_POST['o'])) {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('bad token'); }
    $num = preg_replace('/\D/', '', $_POST['o']);
    if ($_POST['act'] === 'issued') { $oi = order_update($num, function ($x) { $x['issued'] = date('Y-m-d H:i:s'); return $x; }); if ($oi) order_tg_push($oi, 'Заказ выдан'); }
    if ($_POST['act'] === 'refund') {                               // оформить возврат (деньги возвращаются в кабинете Продамуса)
        $or = order_load($num);
        if ($or && !empty($or['paid']) && empty($or['refunded']) && empty($or['cancelled'])) {
            $rs = (float)($or['paid_sum'] ?? $or['sum'] ?? 0);
            $or = order_update($num, function ($x) use ($rs) { $x['refunded'] = true; $x['refunded_at'] = date('Y-m-d H:i:s'); $x['refund_sum'] = $rs; return $x; });
            if (!empty($or['account'])) user_update($or['account'], function ($u) use ($num) {   // откат кэшбэка за этот заказ
                if (!empty($u['cb']) && is_array($u['cb'])) foreach ($u['cb'] as &$lot) if ((string)($lot['o'] ?? '') === (string)$num && (int)($lot['a'] ?? 0) > 0) { $lot['a0'] = $lot['a']; $lot['a'] = 0; $lot['note'] = 'возврат заказа'; }
                return $u;
            });
            if (!order_tg_refunded($or)) notify('Возврат № ' . $num, '↩️ <b>Заказ № ' . h($num) . ' — возврат оформлен</b> · ' . h(rub($rs)) . "\n👉 " . admin_url($num));
            order_mail_client($or, 'Возврат по заказу № ' . $num, mail_text('refund'));
            order_tg_push($or, 'Возврат оформлен');
        }
    }
    if ($_POST['act'] === 'markpaid') {                              // ручная отметка оплаты (если вебхук Продамуса не долетел)
        $op = order_load($num);
        if ($op && empty($op['paid']) && empty($op['cancelled'])) {
            $first = false;
            $op = order_update($num, function ($x) use (&$first) { if (empty($x['paid'])) { $first = true; $x['paid'] = true; $x['paid_at'] = date('Y-m-d H:i:s'); $x['paid_sum'] = (float)($x['sum'] ?? 0); $x['paid_manual'] = true; } return $x; });
            if ($first) {
                user_on_paid($op, (float)($op['sum'] ?? 0));
                order_mail_client($op, 'Заказ оплачен', mail_text('paid'));
                announce_order($num); $op2 = order_load($num);
                if (!order_tg_paid($op2, rub((float)($op2['sum'] ?? 0)))) notify('Оплачен заказ № ' . $num, '✅ <b>Заказ № ' . h($num) . ' отмечен оплаченным вручную</b>' . "\n👉 " . admin_url($num));
                if ($op2) order_tg_push($op2, 'Оплата получена');
            }
        }
    }
    if ($_POST['act'] === 'ready') {
        $r = order_update($num, function ($x) { if (empty($x['ready'])) $x['ready'] = date('Y-m-d H:i:s'); return $x; });
        if ($r) { order_mail_client($r, 'Заказ готов', mail_text('ready')); order_tg_push($r, 'Заказ готов'); }
    }
    if ($_POST['act'] === 'delfiles') files_delete($num);
    if ($_POST['act'] === 'delorder') { files_delete($num); @unlink(order_file($num)); header('Location: admin.php'); exit; }
    if ($_POST['act'] === 'ozon_create') {
        $o = order_load($num);
        if ($o && empty($o['ozon_order'])) {
            list($ok, $r) = ozon_create_order($o);
            order_update($num, function ($x) use ($ok, $r) {
                if ($ok) { $x['ozon_order'] = $r['order_number']; $x['ozon_postings'] = $r['postings'] ?? []; $x['ozon_created'] = date('Y-m-d H:i:s'); unset($x['ozon_error']); }
                else $x['ozon_error'] = $r;
                return $x;
            });
            $oo = order_load($num); if ($oo && !empty($oo['ozon_order'])) { order_mail_client($oo, 'Заказ передан в Ozon', mail_text('ozon', ['pvz' => $oo['ozon_pvz'] ?? ''])); order_tg_push($oo, 'Передан в Ozon'); }
        }
    }
    header('Location: admin.php?o=' . $num); exit;
}

function status_html($o) {
    if (!empty($o['refunded'])) return '<span class="wait">возврат оформлен</span>';
    if (!empty($o['cancelled'])) return '<span class="muted">отменён</span>';
    if (!empty($o['issued'])) return '<span class="ok">выдан</span>';
    if (!empty($o['ready'])) return '<span class="ok">готов к выдаче</span>';
    if (!empty($o['ozon_order'])) return '<span class="ok">передан в Ozon</span>';
    if (!empty($o['printing'])) return '<span class="ok">в печати</span>';
    if (!empty($o['paid'])) return '<span class="ok">оплачен</span>';
    if (isset($o['announce']) && empty($o['announced'])) return '<span class="muted">не перешёл к оплате</span>';
    return payments_on() ? '<span class="wait">ждёт оплаты</span>' : '<span class="wait">оплата при связи</span>';
}
$top = '<div class="row" style="justify-content:space-between;margin-bottom:8px"><h1><a href="admin.php" style="color:inherit;text-decoration:none">Заказы</a></h1><span><span style="font-weight:700;color:#1a7f37;margin-right:10px" title="Уникальных посетителей на сайте за последние 5 минут">🟢 <b id="onlineN">·</b> онлайн</span><a class="btn" href="admin.php?prices=1">Цены</a> <a class="btn" href="admin.php?board=1">Воронка</a> <a class="btn" href="admin.php?clients=1">Клиенты</a> <a class="btn" href="admin.php?mail=1">Рассылки</a> <a class="btn" href="admin.php?mails=1">Письма</a> <a class="btn" href="admin.php?tpl=1">Шаблоны</a> <a class="btn" href="admin.php?paylog=1">Оплаты</a> <a class="btn" href="admin.php?stats=1">Аналитика</a> <a class="btn" href="admin.php?why=1">Причины</a> <a class="btn" href="admin.php?backup=1">Копии</a> <a class="btn" href="admin.php?ozon=1">Ozon</a> <a class="btn" href="admin.php?testmail=1">Проверить почту</a> <a class="btn" href="admin.php?logout=1">Выйти</a></span></div><script>(function(){var e=document.getElementById(\'onlineN\');if(!e)return;function u(){fetch(\'admin.php?online=1\').then(function(r){return r.json();}).then(function(j){e.textContent=j.n;}).catch(function(){});}u();setInterval(u,20000);})();</script>';

// ===== Ozon: подключение и проверка =====
if (isset($_GET['prices'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $clamp = function ($v) { return max(0, min(1000000, (int)$v)); };
        $formats = [];
        foreach (array_keys(FORMATS) as $k) { $v = $clamp($_POST['fmt'][$k] ?? 0); if ($v > 0) $formats[$k] = ['gloss' => $v, 'satin' => $v]; }
        $clothes = [];
        foreach (['tee', 'sweat', 'hoodie'] as $k) { $v = $clamp($_POST['cl'][$k] ?? 0); if ($v > 0) $clothes[$k] = $v; }
        pricing_save([
            'formats'            => $formats,
            'clothes'            => $clothes,
            'clothes_side2'      => $clamp($_POST['side2'] ?? 0),
            'clothes_emb'        => $clamp($_POST['emb'] ?? 0),
            'ozon_delivery'      => $clamp($_POST['ozon'] ?? 0),
            'free_delivery_from' => $clamp($_POST['freefrom'] ?? 0),
            'min_order'          => $clamp($_POST['minorder'] ?? 0),
            'cashback_pct'       => max(0, min(100, (int)($_POST['cashback'] ?? 0))),
        ]);
        header('Location: admin.php?prices=1&saved=1'); exit;
    }
    $cat = clothes_cat();
    $row = function ($label, $name, $val, $suffix = '₽', $hint = '') {
        return '<div class="row" style="margin-bottom:8px"><label style="flex:1 1 170px;max-width:260px">' . h($label) . ($hint ? ' <span class="muted" style="font-size:12px">' . h($hint) . '</span>' : '') . '</label><input type="number" min="0" step="1" name="' . h($name) . '" value="' . (int)$val . '" style="max-width:130px"><span class="muted">' . h($suffix) . '</span></div>';
    };
    $fmtRows = '';
    foreach (FORMATS as $k => $f) $fmtRows .= $row($f[0], "fmt[$k]", fmt_price_of($k, 'gloss'));
    $clRows = '';
    foreach (['tee' => 'Футболка', 'sweat' => 'Свитшот', 'hoodie' => 'Худи'] as $k => $nm) $clRows .= $row($nm, "cl[$k]", $cat[$k]['price'] ?? 0);
    $body = $top . '<h1>Цены</h1>'
        . (isset($_GET['saved']) ? '<div class="card" style="border-color:#2e7d32"><span class="ok">✓ Цены сохранены — применились на обоих сайтах</span></div>' : '')
        . '<form method="post"><input type="hidden" name="csrf" value="' . h($csrf) . '"><div class="grid2">'
        . '<div class="card"><h1 style="font-size:16px">Печать фото <span class="muted" style="font-size:12px">— цена за фото</span></h1>' . $fmtRows . '</div>'
        . '<div class="card"><h1 style="font-size:16px">Одежда</h1>' . $clRows
            . $row('Доплата за 2-ю сторону', 'side2', clothes_side2())
            . $row('Доплата за вышивку', 'emb', clothes_emb()) . '</div>'
        . '<div class="card"><h1 style="font-size:16px">Доставка</h1>'
            . $row('Доставка Ozon', 'ozon', ozon_price())
            . $row('Бесплатно от', 'freefrom', free_delivery_from(), '₽', '0 — выкл') . '</div>'
        . '<div class="card"><h1 style="font-size:16px">Прочее</h1>'
            . $row('Минимальный заказ', 'minorder', min_order())
            . $row('Кэшбэк', 'cashback', cb_pct(), '%') . '</div>'
        . '</div><div class="row" style="margin-top:12px"><button class="btn p" type="submit">Сохранить</button> <a class="btn" href="admin.php">← к заказам</a></div></form>'
        . '<p class="muted" style="margin-top:10px">Цены применяются сразу на обоих сайтах (фото и одежда) и к расчёту заказов. «Бесплатно от 0» выключает порог. Настройки хранятся в data/pricing.json, config.php не трогается.</p>';
    page('Цены', $body);
}
if (isset($_GET['ozon']) && (!defined('OZON_LIB_VER') || OZON_LIB_VER < 4 || !function_exists('ozon_jwt_exp'))) {
    page('Ozon', $top . '<div class="card" style="background:#fde8e8"><b>На хостинге старый файл lib_ozon.php.</b><br>Загрузите новый <code>lib_ozon.php</code> в папку <code>' . h(__DIR__) . '</code> с заменой и обновите эту страницу.</div>');
}
if (isset($_GET['ozon'])) {
    if (isset($_GET['connect']) && ozon_configured()) {
        $_SESSION['ozon_state'] = bin2hex(random_bytes(12));
        header('Location: ' . ozon_auth_url($_SESSION['ozon_state'])); exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && hash_equals($csrf, (string)($_POST['csrf'] ?? '')) && ($_POST['oz'] ?? '') === 'off') {
        @unlink(ozon_tokens_file()); header('Location: admin.php?ozon=1&msg=' . rawurlencode('Ozon отключён на сайте')); exit;
    }
    $ozAct = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && hash_equals($csrf, (string)($_POST['csrf'] ?? '')) ? ($_POST['oz'] ?? '') : '';
    if (($ozAct === 'hide' || $ozAct === 'show') && ozon_on()) {
        list($ok, $skus, $miss) = ozon_item_skus();
        if (!$ok) $msg = 'Ozon: ' . $skus;
        elseif (!$skus) $msg = 'Не найдено ни одной карточки: ' . implode('; ', $miss);
        else {
            list($ok2, $err) = ozon_visibility_set(array_unique($skus), $ozAct === 'hide' ? 'NONE' : 'OZON');
            if (!$ok2) $msg = 'Ozon: ' . $err;
            else {
                $done = count(array_unique($skus)) - count($err);
                $msg = ($ozAct === 'hide' ? 'Скрыто с витрины' : 'Возвращено на витрину') . ': ' . $done . ' из ' . count(array_unique($skus));
                foreach ($err as $sku => $code) $msg .= '; SKU ' . $sku . ' — ' . $code;
                if ($miss) $msg .= '; ' . implode('; ', $miss);
            }
        }
        header('Location: admin.php?ozon=1&msg=' . rawurlencode($msg)); exit;
    }
    $t = ozon_tokens(); $b = $top . '<p><a href="admin.php">← Все заказы</a></p>';
    if (!empty($_GET['msg'])) $b .= '<div class="card" style="background:#fff6e5">' . h($_GET['msg']) . '</div>';
    $b .= '<div class="card"><h1>Ozon Доставка</h1><dl>'
        . '<dt>Ключи приложения</dt><dd>' . (ozon_configured() ? '<span class="ok">заданы</span> (Client ID ' . h(substr(OZON_CLIENT_ID, 0, 8)) . '…)' : '<span class="wait">не заданы — впишите OZON_CLIENT_ID и OZON_CLIENT_SECRET в config.php</span>') . '</dd>'
        . '<dt>Redirect URL</dt><dd><code>' . h(ozon_redirect_uri()) . '</code> — укажите его в приложении на dev.ozon.ru</dd>'
        . '<dt>Магазин</dt><dd>' . (ozon_on() ? '<span class="ok">подключён</span> ' . h($t['connected'] ?? '') . (function () { list($st, $d, $e) = ozon_conn_state(); return $e ? '. Подключение действует примерно до <b>' . date('d.m.Y', $e) . '</b>' . ($st === 'soon' ? ' <span style="color:#c62828">— пора нажать «Подключить заново»</span>' : ' (напомним в Телеграм за ' . OZON_WARN_DAYS . ' дней)') : ''; })() : '<span class="wait">не подключён</span>') . '</dd>'
        . '<dt>Товары по форматам</dt><dd>';
    $vis = []; $fsku = []; $fmiss = [];
    if (ozon_on()) {
        list($okS, $fsku, $fmiss) = ozon_item_skus();
        if ($okS && $fsku) { list($okV, $v) = ozon_visibility_info(array_unique($fsku)); if ($okV) $vis = $v; }
        if (!$okS) { $fsku = []; $fmiss = []; }
    }
    foreach (['polaroid' => 'Поларойд', 'instax' => 'Инстакс', 'strip' => 'Стрип', 'p10x15' => '10×15', 'a5' => 'А5', 'a4' => 'А4'] as $k => $n) {
        $it = ozon_item($k);
        $b .= h($n) . ': ' . ($it ? trim((!empty($it['sku']) ? 'SKU ' . h($it['sku']) : '') . ($it['offer_id'] !== '' ? ' арт. ' . h($it['offer_id']) : '')) : '<span class="wait">не указан</span>');
        if (isset($fsku[$k]) && empty($it['sku'])) $b .= ' · SKU ' . h($fsku[$k]);
        if (isset($fsku[$k], $vis[$fsku[$k]])) $b .= ' · ' . ($vis[$fsku[$k]] === 'NONE' ? '<span class="ok">скрыт с витрины</span>' : '<span class="wait">' . h(ozon_visibility_label($vis[$fsku[$k]])) . '</span>');
        if (isset($fmiss[$k])) $b .= ' · <span class="wait">' . h($fmiss[$k]) . '</span>';
        $b .= '<br>';
    }
    $b .= '</dd><dt>На сайте</dt><dd>' . (ozon_on() && OZON_DELIVERY_PRICE > 0 ? 'клиенты выбирают пункт выдачи на карте Ozon' : 'клиенты вписывают адрес пункта вручную') . '</dd></dl>'
        . '<div class="row" style="margin-top:12px">'
        . (ozon_configured() ? '<a class="btn p" href="admin.php?ozon=1&connect=1">' . (ozon_on() ? 'Подключить заново' : 'Подключить Ozon') . '</a>' : '')
        . (ozon_on() ? ' <a class="btn" href="admin.php?ozon=1&test=1">Проверить связь</a>'
            . ' <form method="post" style="display:inline" onsubmit="return confirm(\'Отключить Ozon на сайте?\')"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="oz" value="off"><button class="btn d">Отключить</button></form>' : '')
        . (ozon_on() ? '</div><div class="row" style="margin-top:8px">'
            . '<form method="post" style="display:inline" onsubmit="return confirm(\'Скрыть товары-фото с витрины Ozon? Доставка через сайт продолжит работать.\')"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="oz" value="hide"><button class="btn p">Скрыть товары с витрины Ozon</button></form>'
            . ' <form method="post" style="display:inline"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="oz" value="show"><button class="btn">Вернуть на витрину</button></form>' : '')
        . '</div></div>';
    if (isset($_GET['refresh']) && ozon_on()) {             // принудительно обновить доступ
        $t0 = ozon_tokens(); $t0['expires'] = 0; ozon_tokens_save($t0);
        list($tok, $err) = ozon_access();
        $b .= '<div class="card"><b>Обновление доступа</b><br>' . ($tok ? '<span class="ok">получен новый ключ</span>' : '<span style="color:#c62828">' . h($err) . '</span>') . '</div>';
    }
    if (ozon_on()) {
        $t1 = ozon_tokens(); $je = ozon_jwt_exp($t1['access_token'] ?? '');
        $b .= '<div class="card muted">Время сервера: ' . date('d.m.Y H:i:s') . '. Ключ доступа действует до: ' . (!empty($t1['expires']) ? date('d.m.Y H:i:s', $t1['expires'] + 120) : '—')
            . ($je ? ' (по самому ключу — ' . date('d.m.Y H:i:s', $je) . ')' : '') . ' · <a href="admin.php?ozon=1&refresh=1">Обновить доступ</a></div>';
    }
    if (isset($_GET['test']) && ozon_on()) {
        // Москва, центр: кластеры пунктов и подробности по одному из них
        list($ok, $cl) = ozon_map([55.70, 37.50], [55.80, 37.75], 11);
        $b .= '<div class="card"><b>Проверка</b><br>';
        if (!$ok) $b .= '<span class="d" style="color:#c62828">' . h($cl) . '</span>';
        else {
            $ids = []; foreach ($cl as $c) $ids = array_merge($ids, $c['ids']);
            $b .= '<span class="ok">Карта пунктов работает</span>: кластеров ' . count($cl) . ', точек в выборке ' . count($ids) . '<br>';
            list($ok2, $pts) = ozon_points(array_slice($ids, 0, 3));
            $b .= $ok2 ? ($pts ? 'Пример пункта: ' . h($pts[0]['name'] . ' — ' . $pts[0]['address']) . ' (хранение ' . (int)$pts[0]['storage'] . ' дн.)' : 'Подробности пунктов не пришли')
                       : '<span style="color:#c62828">' . h($pts) . '</span>';
        }
        $b .= '</div>';
    }
    page('Ozon', $b);
}
if (isset($_GET['testmail'])) {      // тестовое письмо на NOTIFY_EMAIL — проверка настроек SMTP
    $err = send_mail(NOTIFY_EMAIL, 'Проверка почты сайта', "Если вы видите это письмо, отправка почты с сайта работает.\nВремя: " . date('d.m.Y H:i:s'));
    $top .= '<div class="card" style="background:' . ($err === '' ? '#e8f5ec' : '#fde8e8') . '">'
          . ($err === '' ? 'Тестовое письмо отправлено на ' . h(NOTIFY_EMAIL) . '. Проверьте входящие и «Спам».' : 'Письмо не отправлено: ' . h($err)) . '</div>';
}
if (function_exists('ozon_conn_warning') && ($ow = ozon_conn_warning()) !== '') $top .= '<div class="card" style="background:#fde8e8">⚠️ ' . h($ow) . ' <a href="admin.php?ozon=1">Открыть Ozon →</a></div>';
if (function_exists('ozon_conn_remind')) ozon_conn_remind();
if (function_exists('backup_daily')) register_shutdown_function(function () { if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); backup_daily(); abandoned_run(); if (function_exists('noorder_run')) noorder_run(); });
$qn = count(queue_load());
if ($qn) $top .= '<div class="card" style="background:#fff6e5">Телеграм недоступен с сервера: ' . $qn . ' уведомл. ждут отправки (дублируются на почту ' . h(NOTIFY_EMAIL) . ').</div>';

// ===== Один заказ =====
if (isset($_GET['o'])) {
    $num = preg_replace('/\D/', '', $_GET['o']); $o = order_load($num);
    if (!$o) page('Заказ', $top . '<div class="card">Заказ № ' . h($num) . ' не найден (возможно, удалён по сроку хранения). <a href="admin.php">Все заказы</a></div>');
    $files = file_list($num); $photos = prev_list($num);
    $flash = '';
    $form = function ($act, $label, $cls, $confirm = '') use ($num, $csrf) {
        return '<form method="post" style="display:inline"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>'
            . '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="o" value="' . h($num) . '">'
            . '<input type="hidden" name="act" value="' . h($act) . '"><button class="btn ' . $cls . '">' . h($label) . '</button></form>';
    };
    $b = $top . $flash . '<p><a href="admin.php">← Все заказы</a></p><div class="card"><dl>'
        . '<dt>Заказ</dt><dd><b>№ ' . h($num) . '</b> · ' . h($o['created']) . ' · ' . status_html($o) . '</dd>'
        . '<dt>Клиент</dt><dd>' . h($o['name']) . ', <a href="tel:+' . h($o['digits']) . '">' . h($o['phone']) . '</a>'
        . (!empty($o['email']) ? ', <a href="mailto:' . h($o['email']) . '">' . h($o['email']) . '</a>' : '') . '</dd>'
        . '<dt>Источник</dt><dd>' . src_label($o['src'] ?? '', $o['ref_host'] ?? '') . '</dd>'
        . (!empty($o['kw']) || !empty($o['cmp']) || !empty($o['cnt']) ? '<dt>Ключ / кампания</dt><dd>'
            . (!empty($o['kw']) ? '🔑 <b>' . h($o['kw']) . '</b>' : '')
            . (!empty($o['cmp']) ? (!empty($o['kw']) ? ' · ' : '') . 'кампания ' . h($o['cmp']) : '')
            . (!empty($o['cnt']) ? ' · объявл. ' . h($o['cnt']) : '') . '</dd>' : '')
        . (order_is_clothes($o)
            ? '<dt>Вещи</dt><dd>' . implode('<br>', array_map(function ($it) { return '👕 <b>' . h($it['label']) . '</b> — ' . h(implode(' + ', array_map(function ($sd) use ($it) { $p = $it['place'][$sd]; return ($sd === 'back' ? 'спина' : 'перед') . (($p['d'] ?? '') === 'papa' ? ' — дизайн PAPA' : '') . " {$p['w']}×{$p['h']} мм, {$p['y']} мм от горловины" . ($p['x'] ? ', ' . ($p['x'] > 0 ? '+' : '') . $p['x'] . ' мм от центра' : ''); }, $it['sides']))) . (!empty($it['emb']) ? ' · 🧵 вышивка «' . h($it['emb']['text']) . '» (' . ($it['emb']['color'] === 'black' ? 'чёрная' : 'розовая') . ' нить)' : '') . ' · ' . (int)$it['q'] . ' × ' . h(rub($it['unit'])); }, $o['items'])) . '</dd>'
            : '<dt>Формат</dt><dd>' . h($o['fmtName']) . ', ' . h($o['paperName']) . '</dd>')
        . '<dt>Получение</dt><dd>' . (($o['delivery'] ?? '') === 'ozon'
            ? '<b>Доставка Ozon</b> в пункт выдачи: ' . h(trim(($o['ozon_city'] ?? '') . ', ' . ($o['ozon_pvz'] ?? ''), ', ')) . (!empty($o['ozon_point_id']) ? ' <span class="muted">(точка ' . h($o['ozon_point_id']) . ')</span>' : '') . ' · ' . h(rub($o['delivery_price']))
              . (!empty($o['ozon_order']) ? '<br>Заказ Ozon <b>' . h($o['ozon_order']) . '</b>, отправления: ' . h(implode(', ', $o['ozon_postings'] ?? [])) . ' — дальше сборка и этикетка в кабинете продавца (FBS)' : '')
              . (!empty($o['ozon_error']) ? '<br><span style="color:#c62828">Ошибка Ozon: ' . h($o['ozon_error']) . '</span>' : '')
            : 'Самовывоз') . '</dd>'
        . '<dt>Сумма</dt><dd>' . (order_is_clothes($o) ? (int)$o['photos'] . ' шт. на ' . h(rub($o['full'])) . ' = ' : (int)$o['photos'] . ' фото' . (!empty($o['free_photos']) ? ' (из них ' . (int)$o['free_photos'] . ' в подарок' . (gift_every($o['format']) > 1 ? ' по акции 1+1' : ' за количество') . ')' : '') . ' — ' . ((int)$o['photos'] - (int)($o['free_photos'] ?? 0)) . ' × ' . (int)$o['price'] . ' ₽ = ')
        . (!empty($o['discount']) ? h(rub($o['full'])) . ' − ' . ((int)$o['pct'] ? (int)$o['pct'] . '%' : h(rub($o['discount']))) . ' (' . h($o['promo']) . ') = ' : '')
        . (!empty($o['delivery_price']) ? h(rub(($o['total'] ?? $o['sum']) - $o['delivery_price'])) . ' + доставка ' . h(rub($o['delivery_price'])) . ' = ' : '')
        . (!empty($o['bonus']) ? h(rub($o['total'])) . ' − медяками ' . h(rub($o['bonus'])) . ' = ' : '') . '<b>' . h(rub($o['sum'])) . '</b>'
        . (!empty($o['paid']) ? ' · оплачено ' . h($o['paid_at']) . (!empty($o['paid_bonus']) ? ' (медяками)' : ' (' . h(rub($o['paid_sum'])) . ')') : '')
        . (!empty($o['cashback']) ? ' · кэшбэк клиенту +' . h(rub($o['cashback'])) : '') . '</dd>'
        . (!empty($o['gift']) ? '<dt>Подарок</dt><dd>🎁 <b>' . h($o['gift']) . '</b> (промокод ' . h($o['promo_code'] ?? '') . ')</dd>' : '')
        . '<dt>Файлы</dt><dd>Листов: ' . count($files) . ' из ' . (int)$o['sheets'] . ' · фото: ' . count($photos) . ($files || $photos ? '' : ' (удалены или ещё не загружены)') . '</dd>'
        . '<dt>Согласия</dt><dd class="muted">' . h($o['consent']['time'] ?? '') . ', IP ' . h($o['consent']['ip'] ?? '') . '</dd>'
        . '</dl><div class="row" style="margin-top:12px">'
        . (($files || $photos) && class_exists('ZipArchive') ? '<a class="btn p" href="admin.php?o=' . h($num) . '&zip=1">Скачать все файлы (ZIP)</a>' : '')
        . ((($o['delivery'] ?? '') === 'ozon' && !empty($o['ozon_point_id']) && empty($o['ozon_order']) && ozon_on())
            ? (!empty($o['paid']) ? $form('ozon_create', 'Создать заказ в Ozon', 'p', 'Создать заказ в Ozon? После этого его нельзя изменить.') : '<span class="muted">Заказ в Ozon можно создать после оплаты</span>') : '')
        . (($o['delivery'] ?? '') !== 'ozon' && !empty($o['paid']) && empty($o['ready']) && empty($o['issued']) ? $form('ready', 'Готов к выдаче (письмо клиенту)', 'p') : '')
        . (empty($o['paid']) && empty($o['cancelled']) ? $form('markpaid', 'Отметить «оплачен» вручную', 'p', 'Отметить заказ оплаченным вручную (если вебхук Продамуса не пришёл)? Клиент получит письмо об оплате.') : '')
        . (!empty($o['paid']) && empty($o['refunded']) && empty($o['cancelled']) ? $form('refund', 'Оформить возврат', 'd', 'Оформить возврат по заказу? На сайте проставится статус «возврат», медяки за заказ отзовутся, клиент получит письмо. Сами деньги вернёте в кабинете Продамуса (кнопка ниже).') : '')
        . (!empty($o['paid']) && defined('PRODAMUS_FORM') ? '<a class="btn" href="' . h(rtrim(PRODAMUS_FORM, '/')) . '" target="_blank" rel="noopener">Кабинет Продамуса (вернуть деньги по заказу № ' . h($num) . ')</a>' : '')
        . (empty($o['issued']) ? $form('issued', 'Отметить «выдан»', '') : '')
        . ($files || $photos ? $form('delfiles', 'Удалить файлы', 'd', 'Удалить файлы заказа с сервера?') : '')
        . $form('delorder', 'Удалить заказ целиком', 'd', 'Удалить заказ и все данные клиента?')
        . '</div></div>';
    if ($files) {
        $b .= '<div class="card"><h3 style="margin:0 0 10px">Листы для печати</h3><div class="grid">';
        foreach ($files as $i => $p) $b .= '<a href="admin.php?o=' . h($num) . '&file=' . $i . '&dl=1" title="Скачать"><img loading="lazy" src="admin.php?o=' . h($num) . '&file=' . $i . '" alt=""><span>№ ' . $i . (!empty($o['files_meta'][$i]) ? ' · ' . h($o['files_meta'][$i]) : '') . ' · скачать</span></a>';
        $b .= '</div></div>';
    }
    if ($photos) {
        $b .= '<div class="card"><h3 style="margin:0 0 10px">Фото клиента</h3><div class="grid">';
        foreach ($photos as $i => $p) $b .= '<a href="admin.php?o=' . h($num) . '&photo=' . $i . '&dl=1" title="Скачать"><img loading="lazy" src="admin.php?o=' . h($num) . '&photo=' . $i . '" alt=""><span>фото ' . $i . ' · скачать</span></a>';
        $b .= '</div></div>';
    }
    page('Заказ № ' . $num, $b);
}

// ===== Клиенты: кабинеты + все, кто оформлял заказы (по почте) =====
// ===== Аналитика =====
if (isset($_GET['stats'])) {
    $per = (int)($_GET['p'] ?? 30); if (!in_array($per, [7, 30, 90, 365], true)) $per = 30;
    $now = time(); $from = strtotime('today', $now) - ($per - 1) * 86400; $prevFrom = $from - $per * 86400;
    $orders = all_orders();
    $firstPaid = [];                                                   // первая оплата клиента — для «новый / повторный»
    foreach (array_reverse($orders) as $o) if (!empty($o['paid'])) { $em = email_norm($o['email'] ?? $o['phone']); if (!isset($firstPaid[$em])) $firstPaid[$em] = $o['order']; }
    $calc = function ($a, $b) use ($orders, $firstPaid) {
        $r = ['created' => 0, 'paid' => 0, 'money' => 0, 'bonus' => 0, 'disc' => 0, 'cash' => 0, 'new' => 0, 'rep' => 0, 'fmt' => [], 'dlv' => ['pickup' => 0, 'ozon' => 0], 'promo' => [], 'aband' => 0, 'back' => 0, 'photos' => 0];
        foreach ($orders as $o) {
            $c = strtotime($o['created']);
            if ($c >= $a && $c < $b) {
                $r['created']++;
                if (!empty($o['abandon_mail'])) { $r['aband']++; if (!empty($o['paid'])) $r['back']++; }
            }
            if (empty($o['paid'])) continue;
            $t = strtotime($o['paid_at'] ?? $o['created']); if ($t < $a || $t >= $b) continue;
            $sum = (float)($o['paid_sum'] ?? 0) + (int)($o['bonus'] ?? 0);
            $r['paid']++; $r['money'] += (float)($o['paid_sum'] ?? 0); $r['bonus'] += (int)($o['bonus'] ?? 0); $r['disc'] += (int)($o['discount'] ?? 0);
            $r['cash'] += (int)($o['cashback'] ?? 0); $r['photos'] += (int)$o['photos'];
            $em = email_norm($o['email'] ?? $o['phone']); if (($firstPaid[$em] ?? '') === $o['order']) $r['new']++; else $r['rep']++;
            $f = $o['fmtName']; $r['fmt'][$f] = ($r['fmt'][$f] ?? [0, 0]); $r['fmt'][$f][0]++; $r['fmt'][$f][1] += $sum;
            $r['dlv'][($o['delivery'] ?? '') === 'ozon' ? 'ozon' : 'pickup']++;
            if (!empty($o['promo'])) { $k = $o['promo']; $r['promo'][$k] = ($r['promo'][$k] ?? [0, 0]); $r['promo'][$k][0]++; $r['promo'][$k][1] += (int)$o['discount']; }
        }
        return $r;
    };
    $cur = $calc($from, $now + 1); $prev = $calc($prevFrom, $from);
    // ряды для графика: дни (≤90) или месяцы (год)
    $buckets = [];
    if ($per <= 90) for ($t = $from; $t <= $now; $t += 86400) $buckets[date('Y-m-d', $t)] = ['l' => date('d.m', $t), 'v' => 0, 'n' => 0];
    else for ($i = 11; $i >= 0; $i--) { $m = date('Y-m', strtotime("first day of -$i month", $now)); $buckets[$m] = ['l' => $m, 'v' => 0, 'n' => 0]; }
    foreach ($orders as $o) {
        if (empty($o['paid'])) continue; $t = strtotime($o['paid_at'] ?? $o['created']); if ($t < $from) continue;
        $k = $per <= 90 ? date('Y-m-d', $t) : date('Y-m', $t); if (!isset($buckets[$k])) continue;
        $buckets[$k]['v'] += (float)($o['paid_sum'] ?? 0) + (int)($o['bonus'] ?? 0); $buckets[$k]['n']++;
    }
    $mon = ['01' => 'янв', '02' => 'фев', '03' => 'мар', '04' => 'апр', '05' => 'май', '06' => 'июн', '07' => 'июл', '08' => 'авг', '09' => 'сен', '10' => 'окт', '11' => 'ноя', '12' => 'дек'];
    if ($per > 90) foreach ($buckets as $k => &$bk) $bk['l'] = $mon[substr($k, 5, 2)]; unset($bk);
    $total = $cur['money'] + $cur['bonus']; $ptotal = $prev['money'] + $prev['bonus'];
    $delta = function ($a, $b) { if (!$b) return $a ? '<span class="muted">новое</span>' : ''; $d = round(($a - $b) / $b * 100); return '<span class="' . ($d >= 0 ? 'ok' : 'neg') . '">' . ($d >= 0 ? '▲ ' : '▼ ') . abs($d) . '%</span>'; };
    $tile = function ($label, $val, $sub = '') { return '<div class="tile"><span>' . h($label) . '</span><b>' . $val . '</b><small>' . $sub . '</small></div>'; };
    $avg = $cur['paid'] ? $total / $cur['paid'] : 0; $pavg = $prev['paid'] ? $ptotal / $prev['paid'] : 0;
    $conv = $cur['created'] ? round($cur['paid'] / $cur['created'] * 100) : 0;
    $pp = ''; foreach ([7 => '7 дней', 30 => '30 дней', 90 => '90 дней', 365 => 'год'] as $k => $n) $pp .= '<a class="btn' . ($k === $per ? ' p' : '') . '" href="admin.php?stats=1&p=' . $k . '">' . $n . '</a> ';
    $b = $top . '<div class="row" style="margin-bottom:12px">' . $pp . '<span class="muted">сравнение с предыдущими ' . $per . ' дн.</span></div><div class="tiles">'
       . $tile('Выручка', h(rub($total)), $delta($total, $ptotal) . ($cur['bonus'] ? ' · из них медяками ' . h(rub($cur['bonus'])) : ''))
       . $tile('Оплаченных заказов', $cur['paid'], $delta($cur['paid'], $prev['paid']) . ' · ' . $cur['photos'] . ' фото')
       . $tile('Средний чек', h(rub(round($avg))), $delta($avg, $pavg))
       . $tile('Оплатили из оформивших', $conv . '%', $cur['created'] . ' оформлено')
       . $tile('Повторные покупки', ($cur['paid'] ? round($cur['rep'] / $cur['paid'] * 100) : 0) . '%', $cur['new'] . ' новых · ' . $cur['rep'] . ' повторных')
       . $tile('Вернули письмом', $cur['back'] . ' из ' . $cur['aband'], 'заказы после письма «фото ждут»')
       . '</div>';
    // график выручки
    $max = 0; foreach ($buckets as $bk) $max = max($max, $bk['v']);
    $nice = function ($m) { if ($m <= 0) return 100; $p = pow(10, floor(log10($m))); foreach ([1, 2, 2.5, 5, 10] as $k) if ($k * $p >= $m) return $k * $p; return 10 * $p; };
    $top_ = $nice($max); $W = 1000; $H = 240; $L = 56; $B = 26; $n = count($buckets); $bw = ($W - $L) / max(1, $n); $gap = min(6, $bw * .25);
    $svg = '<svg viewBox="0 -14 ' . $W . ' ' . ($H + $B + 14) . '" class="chart" role="img" aria-label="Выручка по ' . ($per <= 90 ? 'дням' : 'месяцам') . '">';
    for ($g = 0; $g <= 4; $g++) { $y = $H - $H * $g / 4; $v = $top_ * $g / 4;
        $svg .= '<line x1="' . $L . '" x2="' . $W . '" y1="' . $y . '" y2="' . $y . '" class="gl' . ($g ? '' : ' base') . '"/><text x="' . ($L - 8) . '" y="' . ($y + 4) . '" class="ax" text-anchor="end">' . ($v >= 1000 ? round($v / 1000, 1) . 'к' : (int)$v) . '</text>'; }
    $i = 0; $every = max(1, (int)ceil($n / 12));
    foreach ($buckets as $k => $bk) {
        $x = $L + $i * $bw + $gap / 2; $w = max(1, $bw - $gap); $h = $top_ ? $bk['v'] / $top_ * $H : 0;
        if ($h > 0) { $r = min(4, $w / 2, $h); $y = $H - $h;
            $svg .= '<path class="bar" d="M' . $x . ',' . $H . 'V' . ($y + $r) . 'Q' . $x . ',' . $y . ' ' . ($x + $r) . ',' . $y . 'H' . ($x + $w - $r) . 'Q' . ($x + $w) . ',' . $y . ' ' . ($x + $w) . ',' . ($y + $r) . 'V' . $H . 'Z"/>'; }
        $svg .= '<rect class="hit" x="' . ($L + $i * $bw) . '" y="0" width="' . $bw . '" height="' . $H . '" data-t="' . h($bk['l'] . ($per <= 90 ? '' : ' ' . substr($k, 0, 4))) . '" data-v="' . h(rub(round($bk['v']))) . '" data-n="' . $bk['n'] . '"/>';
        if ($i % $every === 0) $svg .= '<text x="' . ($L + $i * $bw + $bw / 2) . '" y="' . ($H + 18) . '" class="ax" text-anchor="middle">' . h($bk['l']) . '</text>';
        $i++;
    }
    $svg .= '</svg>';
    $b .= '<div class="card"><h1>Выручка по ' . ($per <= 90 ? 'дням' : 'месяцам') . '</h1><div class="cwrap">' . $svg . '<div class="tip" id="tip" hidden></div></div></div>';
    // таблицы
    $tbl = function ($title, $head, $rows) { if (!$rows) return ''; $h = '<div class="card tw"><h1>' . h($title) . '</h1><table><tr>'; foreach ($head as $c) $h .= '<th>' . h($c) . '</th>'; $h .= '</tr>';
        foreach ($rows as $r) { $h .= '<tr>'; foreach ($r as $c) $h .= '<td>' . $c . '</td>'; $h .= '</tr>'; } return $h . '</table></div>'; };
    uasort($cur['fmt'], function ($a, $b) { return $b[1] <=> $a[1]; });
    $fr = []; foreach ($cur['fmt'] as $f => $v) $fr[] = [h($f), $v[0], h(rub(round($v[1]))), ($total ? round($v[1] / $total * 100) : 0) . '%'];
    $pr = []; foreach ($cur['promo'] as $k => $v) $pr[] = [h($k), $v[0], h(rub($v[1]))];
    $dl = [['🏠 Самовывоз', $cur['dlv']['pickup']], ['📦 Ozon', $cur['dlv']['ozon']]];
    $b .= '<div class="grid2">' . $tbl('Форматы', ['Формат', 'Заказов', 'Выручка', 'Доля'], $fr)
        . $tbl('Получение', ['Способ', 'Заказов'], $dl)
        . $tbl('Скидки и промокоды', ['Скидка', 'Заказов', 'Сумма скидок'], $pr)
        . $tbl('Медяки', ['', 'Сумма'], [['Начислено кэшбэком', h(rub($cur['cash']))], ['Оплачено медяками', h(rub($cur['bonus']))]]) . '</div>';
    // ===== Источники: визиты по меткам листовок и переходам =====
    $visits = []; $fromYm = date('Ym', $from);
    foreach (visit_log_months() as $ym) { if ($ym < $fromYm) continue; foreach (visit_log_read($ym) as $v) if ((int)($v['t'] ?? 0) >= $from) $visits[] = $v; }
    $srcV = []; $refV = []; $totV = 0; $uAll = [];
    foreach ($visits as $v) {
        $totV++; if (!empty($v['vid'])) $uAll[$v['vid']] = 1;
        $sk = ($v['s'] ?? '') !== '' ? $v['s'] : '—';
        $srcV[$sk] = $srcV[$sk] ?? ['v' => 0, 'u' => []]; $srcV[$sk]['v']++; if (!empty($v['vid'])) $srcV[$sk]['u'][$v['vid']] = 1;
        $rk = $v['ref'] ?? 'прямой'; $refV[$rk] = ($refV[$rk] ?? 0) + 1;
    }
    $srcO = [];
    foreach ($orders as $o) {
        if (strtotime($o['created']) < $from) continue;
        $sk = !empty($o['src']) ? $o['src'] : '—';
        $srcO[$sk] = $srcO[$sk] ?? ['n' => 0, 'p' => 0, 'r' => 0]; $srcO[$sk]['n']++;
        if (!empty($o['paid'])) { $srcO[$sk]['p']++; $srcO[$sk]['r'] += (float)($o['paid_sum'] ?? 0) + (int)($o['bonus'] ?? 0); }
    }
    // Ключевые фразы Директа: по заказам (utm_term), с оплатами и выручкой
    $kwO = [];
    foreach ($orders as $o) {
        if (strtotime($o['created']) < $from) continue;
        $k = trim((string)($o['kw'] ?? '')); if ($k === '') continue;
        $kwO[$k] = $kwO[$k] ?? ['n' => 0, 'p' => 0, 'r' => 0, 'cmp' => (string)($o['cmp'] ?? '')];
        $kwO[$k]['n']++;
        if (!empty($o['paid'])) { $kwO[$k]['p']++; $kwO[$k]['r'] += (float)($o['paid_sum'] ?? 0) + (int)($o['bonus'] ?? 0); }
    }
    uasort($kwO, function ($a, $b) { return [$b['r'], $b['p'], $b['n']] <=> [$a['r'], $a['p'], $a['n']]; });
    $kwRows = [];
    foreach ($kwO as $k => $d) $kwRows[] = ['🔑 <b>' . h($k) . '</b>' . ($d['cmp'] !== '' ? ' <span class="muted">(камп. ' . h($d['cmp']) . ')</span>' : ''), $d['n'], $d['p'] ?: '—', $d['r'] ? h(rub(round($d['r']))) : '—'];
    // Ключевые фразы Директа: по визитам (кто заходит) и по авторизациям (кто логинится)
    $kwV = [];
    foreach ($visits as $v) { $k = trim((string)($v['kw'] ?? '')); if ($k === '') continue; $kwV[$k] = $kwV[$k] ?? ['v' => 0, 'u' => []]; $kwV[$k]['v']++; if (!empty($v['vid'])) $kwV[$k]['u'][$v['vid']] = 1; }
    uasort($kwV, function ($a, $b) { return [$b['v'], count($b['u'])] <=> [$a['v'], count($a['u'])]; });
    $kwVRows = []; foreach ($kwV as $k => $d) $kwVRows[] = ['🔑 <b>' . h($k) . '</b>', $d['v'], count($d['u'])];
    $kwA = [];
    foreach (all_clients($orders) as $cl) { if (empty($cl['account'])) continue; $k = trim((string)($cl['kw'] ?? '')); if ($k === '') continue; if (!empty($cl['reg']) && strtotime($cl['reg']) < $from) continue; $kwA[$k] = $kwA[$k] ?? ['n' => 0, 'cmp' => (string)($cl['cmp'] ?? '')]; $kwA[$k]['n']++; }
    uasort($kwA, function ($a, $b) { return $b['n'] <=> $a['n']; });
    $kwARows = []; foreach ($kwA as $k => $d) $kwARows[] = ['🔑 <b>' . h($k) . '</b>' . ($d['cmp'] !== '' ? ' <span class="muted">(камп. ' . h($d['cmp']) . ')</span>' : ''), $d['n']];
    $srcRows = [];
    foreach (array_unique(array_merge(array_keys($srcV), array_keys($srcO))) as $k) {
        $vv = $srcV[$k]['v'] ?? 0; $uu = count($srcV[$k]['u'] ?? []);
        $on = $srcO[$k]['n'] ?? 0; $op = $srcO[$k]['p'] ?? 0; $rr = $srcO[$k]['r'] ?? 0;
        $srcRows[] = ['k' => $k, 'v' => $vv, 'u' => $uu, 'n' => $on, 'p' => $op, 'r' => $rr, 'cv' => $vv ? round($op / $vv * 100) : null];
    }
    usort($srcRows, function ($a, $b) { return [$b['r'], $b['v'], $b['n']] <=> [$a['r'], $a['v'], $a['n']]; });
    $sr = [];
    foreach ($srcRows as $r) {
        $label = $r['k'] === '—' ? '<span class="muted">без метки</span>' : '<b>' . h($r['k']) . '</b>';
        $cv = ($r['cv'] === null || $r['k'] === '—') ? '—' : $r['cv'] . '%';   // у «без метки» конверсия недостоверна (визиты до трекинга)
        $sr[] = [$label, $r['v'] ?: '—', $r['u'] ?: '—', $r['n'] ?: '—', $r['p'] ?: '—', $r['r'] ? h(rub(round($r['r']))) : '—', $cv];
    }
    arsort($refV); $rr2 = []; foreach ($refV as $k => $v) $rr2[] = [h($k), $v];
    $tagged = 0; foreach ($srcRows as $x) if ($x['k'] !== '—') $tagged += $x['v'];
    // ===== Воронка поведения: зашёл → фото → оформление → заказ → оплата (по vid) =====
    $stg = stage_map(); $vPhoto = []; $vCheck = [];
    foreach ($stg as $vd => $m) { if (!empty($m['p']) && $m['p'] >= $from) $vPhoto[$vd] = 1; if (!empty($m['c']) && $m['c'] >= $from) $vCheck[$vd] = 1; }
    $vOrder = []; $vPaid = [];
    foreach ($orders as $oo) { if (strtotime($oo['created']) < $from) continue; $vd = (string)($oo['vid'] ?? ''); if ($vd === '') continue; $vOrder[$vd] = 1; if (!empty($oo['paid'])) $vPaid[$vd] = 1; }
    $fsteps = [['Зашёл на сайт', count($uAll)], ['Добавил фото', count($vPhoto)], ['Дошёл до оформления', count($vCheck)], ['Оформил заказ', count($vOrder)], ['Оплатил', count($vPaid)]];
    $fTop = max(1, $fsteps[0][1]); $frows = ''; $fprev = null;
    foreach ($fsteps as $st) {
        $cnt = $st[1]; $w = max(2, round($cnt / $fTop * 100)); $ofTop = $fsteps[0][1] ? round($cnt / $fsteps[0][1] * 100) : 0;
        $drop = ($fprev !== null && $fprev > 0) ? round(($fprev - $cnt) / $fprev * 100) : null;
        $frows .= '<div style="display:flex;align-items:center;gap:10px;margin:7px 0">'
            . '<div style="width:160px;font-size:13px;flex-shrink:0">' . h($st[0]) . '</div>'
            . '<div style="flex:1;background:#f1efe9;border-radius:7px;height:24px;min-width:40px;overflow:hidden"><div style="width:' . $w . '%;height:100%;background:#1a7f37"></div></div>'
            . '<div style="width:130px;text-align:right;font-size:13px;flex-shrink:0"><b>' . $cnt . '</b> <span class="muted">' . $ofTop . '%</span>'
            . ($drop !== null ? ' <span style="color:#c62828">−' . $drop . '%</span>' : '') . '</div></div>';
        $fprev = $cnt;
    }
    $b .= '<div class="card"><h1>Воронка поведения</h1>' . $frows
        . '<p class="muted">По уникальным посетителям за период. «−%» — отвал от предыдущего шага. Шаги «Добавил фото» и «оформление» считаются с момента включения этой статистики — наполняются постепенно.</p></div>';
    $b .= '<div class="tiles" style="margin-top:8px">' . $tile('Визитов', $totV, count($uAll) . ' уникальных') . $tile('С меткой листовки', $tagged, 'переходы по ?s=') . '</div>'
        . '<div class="grid2">' . $tbl('Источники / листовки', ['Метка', 'Визиты', 'Уников', 'Заказов', 'Оплачено', 'Выручка', 'Конверсия'], $sr)
        . $tbl('Откуда переходят', ['Источник', 'Визиты'], $rr2) . '</div>'
        . ($kwVRows ? $tbl('Ключи — заходят на сайт (визиты)', ['Ключ', 'Визиты', 'Уников'], $kwVRows) : '')
        . ($kwARows ? $tbl('Ключи — авторизуются', ['Ключ', 'Авторизаций'], $kwARows) : '')
        . ($kwRows ? $tbl('Ключевые фразы Директа (по заказам)', ['Ключ', 'Заказов', 'Оплачено', 'Выручка'], $kwRows)
            . '<p class="muted">Ключ берётся из <b>utm_term={keyword}</b> в ссылке Директа. Пусто — значит в объявлениях нет метки utm_term или заказ не из Директа. Детальную разбивку по ставкам и показам смотрите в Яндекс Метрике (Директ, сводка) с целью <b>paid</b>.</p>' : '')
        . '<p class="muted">Чтобы отследить листовку, добавьте к ссылке метку <b>?s=</b>, например <b>' . h(rtrim(SITE_URL, '/')) . '/?p=sosedi&amp;s=a6-metro</b> — у каждой листовки своя метка. «Конверсия» — доля визитов с меткой, дошедших до оплаты. Визит считается один раз на сессию.</p>';
    $b .= '<p class="muted">Выручка — оплаты деньгами и медяками по дате оплаты. «Оплатили из оформивших» — доля заказов за период, которые оплатили.</p>'
        . '<script>const tip=document.getElementById("tip"),wrap=tip.parentNode;
document.querySelectorAll(".chart .hit").forEach(r=>{r.addEventListener("mousemove",e=>{tip.innerHTML="<b>"+r.dataset.t+"</b><br>"+r.dataset.v+" · заказов: "+r.dataset.n;tip.hidden=false;
 const b=wrap.getBoundingClientRect();let x=e.clientX-b.left+12;if(x>b.width-170)x-=190;tip.style.left=x+"px";tip.style.top=(e.clientY-b.top-10)+"px";r.classList.add("on");});
 r.addEventListener("mouseleave",()=>{tip.hidden=true;r.classList.remove("on");});
 r.addEventListener("click",e=>r.dispatchEvent(new MouseEvent("mousemove",e)));});</script>';
    page('Аналитика', $b);
}

// ===== Резервные копии =====
// ===== Почему не заказывают =====
if (isset($_GET['why'])) {
    $d = why_data(); $counts = why_counts(); $sent = why_sent_count();
    $resp = count($d['by']); $rate = $sent > 0 ? round($resp * 100 / $sent) : 0;
    $tile = function ($label, $val, $sub = '') { return '<div class="tile"><span>' . h($label) . '</span><b>' . $val . '</b><small>' . h($sub) . '</small></div>'; };
    $b = $top . '<div class="card"><h1>Почему не заказывают</h1><p class="muted">Через 20 ч после регистрации клиенту без заказа уходит письмо с вопросом «что остановило». Ответ — в один клик из письма — попадает сюда. Письмо уходит один раз; тем, кто отписался или уже заказывал, не шлём. Причины копите здесь и исправляйте, что мешает заказывать.</p></div>';
    $b .= '<div class="tiles">' . $tile('Писем отправлено', $sent) . $tile('Ответили', $resp) . $tile('Отклик', $rate . '%') . '</div>';
    if ($counts) {
        $max = max($counts); $b .= '<div class="card"><h1>Причины</h1>';
        foreach ($counts as $code => $n) {
            $w = $max > 0 ? round($n * 100 / $max) : 0;
            $b .= '<div style="margin:10px 0"><div class="row" style="justify-content:space-between;margin-bottom:4px"><span>' . h(WHY_REASONS[$code] ?? $code) . '</span><b>' . $n . '</b></div>'
                . '<div style="height:9px;background:var(--line);border-radius:6px;overflow:hidden"><div style="height:9px;width:' . $w . '%;background:#111"></div></div></div>';
        }
        $b .= '</div>';
    } else {
        $b .= '<div class="card"><p class="muted">Пока никто не ответил. Как только клиенты начнут отмечать причины — появятся здесь.</p></div>';
    }
    if (!empty($d['log'])) {
        $b .= '<div class="card tw"><h1>Последние ответы</h1><table><tr><th>Когда</th><th>Почта</th><th>Причина</th><th>Комментарий</th></tr>';
        foreach (array_slice($d['log'], 0, 100) as $r)
            $b .= '<tr><td>' . h(date('d.m H:i', strtotime($r['at']))) . '</td><td>' . h($r['e']) . '</td><td>' . h(WHY_REASONS[$r['code']] ?? $r['code']) . '</td><td>' . h($r['text']) . '</td></tr>';
        $b .= '</table></div>';
    }
    page('Причины', $b);
}

if (isset($_GET['backup'])) {
    if (isset($_GET['dl'])) {
        $f = backup_dir() . '/' . basename((string)$_GET['dl']);
        if (!preg_match('/^backup_[\w-]+\.(zip|tar\.gz)$/', basename($f)) || !is_file($f)) { http_response_code(404); exit('нет файла'); }
        header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="maleval-' . basename($f) . '"');
        header('Content-Length: ' . filesize($f)); readfile($f); exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        list($ok, $r) = backup_make();
        header('Location: admin.php?backup=1&msg=' . rawurlencode($ok ? 'Копия создана' : 'Ошибка: ' . $r)); exit;
    }
    $b = $top . (!empty($_GET['msg']) ? '<div class="card" style="background:#e8f5ec">' . h($_GET['msg']) . '</div>' : '')
       . '<div class="card"><h1>Резервные копии базы</h1><p class="muted">Каждый день сайт сам сохраняет копию клиентов, заказов, медяков и рассылок (без фото). Хранятся последние ' . BACKUP_KEEP . ' копий. '
       . 'Копии лежат на том же хостинге — раз в неделю-месяц скачивайте свежую себе на компьютер или в облако.</p>'
       . '<form method="post"><input type="hidden" name="csrf" value="' . h($csrf) . '"><button class="btn p">Сделать копию сейчас</button></form></div>';
    $l = backup_list();
    $b .= '<div class="card tw"><table><tr><th>Дата</th><th>Размер</th><th></th></tr>';
    foreach ($l as $f) $b .= '<tr><td>' . date('d.m.Y H:i', filemtime($f)) . '</td><td>' . round(filesize($f) / 1024) . ' КБ</td><td><a class="btn" href="admin.php?backup=1&dl=' . h(rawurlencode(basename($f))) . '">Скачать</a></td></tr>';
    $b .= '</table>' . ($l ? '' : '<p class="muted">Копий пока нет — первая появится сегодня автоматически или по кнопке выше.</p>') . '</div>'
       . '<p class="muted">Как восстановить: распакуйте архив и загрузите папку <code>data</code> поверх <code>photo/data</code> на хостинге.</p>';
    page('Копии', $b);
}

// ===== Рассылки =====
if (isset($_GET['mail']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('bad token'); }
    $seg = isset(SEGMENTS[$_POST['seg'] ?? '']) ? $_POST['seg'] : 'all'; $days = max(1, min(730, (int)($_POST['days'] ?? 60)));
    $subj = trim((string)($_POST['subject'] ?? '')); $body = trim(str_replace("\r", '', (string)($_POST['body'] ?? '')));
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'step') { header('Content-Type: application/json; charset=utf-8'); $c = campaign_step((string)($_POST['id'] ?? ''));
        echo json_encode($c ? ['ok' => true, 'pos' => $c['pos'], 'total' => count($c['rcpt']), 'sent' => $c['sent'], 'fail' => count($c['fail']), 'done' => $c['done']] : ['ok' => false]); exit; }
    if ($subj === '' || $body === '') { header('Location: admin.php?mail=1&err=' . rawurlencode('Заполните тему и текст')); exit; }
    if ($do === 'test') {
        $l = segment_list($seg, $days);
        $x = $l[0] ?? ['name' => 'Андрей', 'bonus' => 150, 'soon' => ['a' => 50, 'exp' => time() + 10 * 86400], 'email' => NOTIFY_EMAIL];
        $err = send_mail(NOTIFY_EMAIL, '[ТЕСТ] ' . mail_fill($subj, $x), mail_fill($body, $x) . mail_footer(NOTIFY_EMAIL, $seg === 'bonus'), mail_headers_unsub(NOTIFY_EMAIL));
        $_SESSION['mail_draft'] = compact('seg', 'days', 'subj', 'body');
        header('Location: admin.php?mail=1&new=1&msg=' . rawurlencode($err === '' ? 'Тестовое письмо отправлено на ' . NOTIFY_EMAIL : 'Не отправлено: ' . $err)); exit;
    }
    if ($do === 'start') { $c = campaign_create($seg, $days, $subj, $body); unset($_SESSION['mail_draft']); header('Location: admin.php?mail=1&run=' . $c['id']); exit; }
}
if (isset($_GET['mail'])) {
    $b = $top;
    if (!empty($_GET['msg'])) $b .= '<div class="card" style="background:#e8f5ec">' . h($_GET['msg']) . '</div>';
    if (!empty($_GET['err'])) $b .= '<div class="card" style="background:#fde8e8">' . h($_GET['err']) . '</div>';
    $clients = all_clients(); $agree = count(array_filter($clients, function ($x) { return $x['news']; }));
    if (!empty($_GET['run']) && ($c = campaign_load((string)$_GET['run']))) {
        $b .= '<p><a href="admin.php?mail=1">← Все рассылки</a></p><div class="card"><h1>' . h($c['subject']) . '</h1><p class="muted">' . h(SEGMENTS[$c['seg']]) . ' · получателей: ' . count($c['rcpt']) . '</p>'
            . '<div style="height:10px;background:#eee;border-radius:5px;overflow:hidden"><div id="bar" style="height:100%;width:0;background:var(--accent)"></div></div><p id="st" class="muted">…</p>'
            . ($c['fail'] ? '<details><summary>Не доставлено: ' . count($c['fail']) . '</summary>' . implode('<br>', array_map(function ($f) { return h($f[0] . ' — ' . $f[1]); }, $c['fail'])) . '</details>' : '')
            . '<p class="muted">Не закрывайте страницу, пока идёт отправка. Если закрыли — откройте снова, отправка продолжится с того же места.</p></div>'
            . '<script>const CSRF=' . json_encode($csrf) . ',ID=' . json_encode($c['id']) . ';
async function go(){const fd=new FormData();fd.append("csrf",CSRF);fd.append("do","step");fd.append("id",ID);
 try{const j=await (await fetch("admin.php?mail=1",{method:"POST",body:fd})).json();
 document.getElementById("bar").style.width=(j.total?j.pos/j.total*100:100)+"%";
 document.getElementById("st").textContent=(j.done?"Готово: ":"Отправляем… ")+"отправлено "+j.sent+" из "+j.total+(j.fail?", не доставлено "+j.fail:"");
 if(!j.done)setTimeout(go,800);}catch(e){document.getElementById("st").textContent="Пауза — нет связи, пробуем снова…";setTimeout(go,5000);}}
go();</script>';
        page('Рассылка', $b);
    }
    $d = $_SESSION['mail_draft'] ?? ['seg' => 'all', 'days' => 60, 'subj' => '', 'body' => ''];
    $seg = isset(SEGMENTS[$_GET['seg'] ?? '']) ? $_GET['seg'] : $d['seg']; $days = isset($_GET['days']) ? max(1, (int)$_GET['days']) : (int)$d['days'];
    $list = segment_list($seg, $days);
    $tpl = [
        'all'     => ['Новинки в Малевал онлайн', "{имя}, привет!\n\nРассказываем, что нового: …\n\nЗаказать печать: {сайт}"],
        'sleep'   => ['Скучаем по вашим фото', "{имя}, давно не виделись!\n\nПора напечатать новые фото — поларойды, 10×15, A4.\nА ещё у вас на счёте медяков на {медяки} — ими можно оплатить заказ.\n\n{сайт}"],
        'bonus'   => ['Медяки скоро сгорят', "{имя}, у вас на счёте медяков на {медяки}, из них {сгорят} сгорят {дата}.\n\nМедяками можно оплатить целые фото в заказе: 1 медяк = 1 ₽.\n{сайт}"],
        'noorder' => ['Ваш первый заказ', "{имя}, вы зарегистрировались, но ещё ничего не заказали.\n\nПромокод ПРИВЕТ даёт −20% на первый заказ, а с каждого заказа возвращаем часть суммы медяками.\n{сайт}"],
        'once'    => ['Спасибо за заказ — −10% на следующий', "{имя}, спасибо за заказ!\n\nПромокод СНОВА даёт −10% на следующий заказ — он уже ждёт вас в личном кабинете.\n\nЗаказать печать: {сайт}"],
    ];
    $subj = $d['subj'] !== '' && $d['seg'] === $seg ? $d['subj'] : $tpl[$seg][0]; $body = $d['body'] !== '' && $d['seg'] === $seg ? $d['body'] : $tpl[$seg][1];
    $segOpt = ''; foreach (SEGMENTS as $k => $n) $segOpt .= '<option value="' . $k . '"' . ($k === $seg ? ' selected' : '') . '>' . h($n) . '</option>';
    $b .= '<div class="card"><h1>Новая рассылка</h1><p class="muted">Согласились получать рассылку: <b>' . $agree . '</b> из ' . count($clients) . ' клиентов. Рекламные письма уходят только им (закон «О рекламе»). Напоминание о медяках — сервисное, уходит всем, у кого сгорают медяки и кто не отписался.</p>'
        . '<form method="get" class="row" style="margin-bottom:10px"><input type="hidden" name="mail" value="1"><select name="seg" class="sel" onchange="this.form.submit()">' . $segOpt . '</select>'
        . (in_array($seg, ['sleep', 'bonus'], true) ? '<label class="row" style="gap:6px">' . ($seg === 'sleep' ? 'не заказывали' : 'сгорят в течение') . ' <input name="days" type="number" min="1" value="' . $days . '" style="width:80px"> дней</label><button class="btn">Обновить</button>' : '')
        . '</form><p>Получателей: <b>' . count($list) . '</b>' . ($list ? ' <span class="muted">— ' . h(implode(', ', array_map(function ($x) { return $x['email']; }, array_slice($list, 0, 8)))) . (count($list) > 8 ? ' и ещё ' . (count($list) - 8) : '') . '</span>' : '') . '</p>'
        . '<form method="post"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="seg" value="' . h($seg) . '"><input type="hidden" name="days" value="' . $days . '">'
        . '<p><input name="subject" value="' . h($subj) . '" placeholder="Тема письма" style="max-width:none"></p><textarea name="body">' . h($body) . '</textarea>'
        . '<p class="muted">Подстановки: {имя} {медяки} {сгорят} {дата} {сайт}. Подпись и ссылка «Отписаться» добавятся сами.</p>'
        . '<div class="row"><button class="btn" name="do" value="test">Отправить тест себе</button><button class="btn p" name="do" value="start"' . ($list ? ' onclick="return confirm(\'Отправить ' . count($list) . ' письм.?\')"' : ' disabled') . '>Отправить ' . count($list) . ' получателям</button></div></form></div>';
    $cs = campaigns();
    if ($cs) {
        $b .= '<div class="card tw"><h1>Отправленные</h1><table><tr><th>Дата</th><th>Тема</th><th>Кому</th><th>Отправлено</th></tr>';
        foreach ($cs as $c) $b .= '<tr><td>' . h(substr($c['created'], 0, 16)) . '</td><td><a href="admin.php?mail=1&run=' . h($c['id']) . '">' . h($c['subject']) . '</a></td><td>' . h(SEGMENTS[$c['seg']] ?? '') . '</td><td>'
            . $c['sent'] . ' из ' . count($c['rcpt']) . ($c['done'] ? '' : ' <span class="wait">не завершена</span>') . (count($c['fail']) ? ' <span class="muted">· ошибок ' . count($c['fail']) . '</span>' : '') . '</td></tr>';
        $b .= '</table></div>';
    }
    $b .= '<p class="muted">Автоматически: за ' . BONUS_REMIND_DAYS . ' дней до сгорания медяков клиент получает письмо-напоминание (один раз на каждое начисление).</p>';
    page('Рассылки', $b);
}

// ===== Воронка заказов (канбан) =====
if (isset($_GET['board']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'error' => 'обновите страницу']); exit; }
    list($ok, $m) = order_set_stage(preg_replace('/\D/', '', (string)($_POST['o'] ?? '')), (string)($_POST['stage'] ?? ''));
    echo json_encode(['ok' => $ok, 'msg' => $m, 'error' => $ok ? '' : $m], JSON_UNESCAPED_UNICODE); exit;
}
if (isset($_GET['board'])) {
    $q = mb_strtolower(trim((string)($_GET['q'] ?? '')), 'UTF-8'); $qd = preg_replace('/\D/', '', $q);
    $dl = in_array($_GET['dlv'] ?? '', ['pickup', 'ozon'], true) ? $_GET['dlv'] : '';
    $all = !empty($_GET['all']); $since = time() - 30 * 86400;
    $cols = array_fill_keys(array_keys(STAGES), []);
    foreach (all_orders() as $o) {
        $st = order_stage($o);
        if (!$all && in_array($st, ['done', 'cancel', 'new'], true) && strtotime($o['created']) < $since) continue;
        if ($dl !== '' && (($o['delivery'] ?? '') === 'ozon' ? 'ozon' : 'pickup') !== $dl) continue;
        if ($q !== '' && mb_strpos(mb_strtolower($o['order'] . ' ' . $o['name'] . ' ' . ($o['email'] ?? ''), 'UTF-8'), $q) === false
            && ($qd === '' || strpos(preg_replace('/\D/', '', (string)$o['phone']), $qd) === false)) continue;
        $cols[$st][] = $o;
    }
    $ago = function ($t) { $d = time() - strtotime($t); return $d < 3600 ? max(1, (int)($d / 60)) . ' мин' : ($d < 86400 ? (int)($d / 3600) . ' ч' : (int)($d / 86400) . ' дн'); };
    $sel = function ($cur) { $h = ''; foreach (STAGES as $k => $n) $h .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . h($n) . '</option>'; return $h; };
    $b = $top . '<div class="card"><form class="row" method="get"><input type="hidden" name="board" value="1"><input name="q" value="' . h($_GET['q'] ?? '') . '" placeholder="№, имя, телефон или почта">'
       . '<select name="dlv" class="sel"><option value="">все</option><option value="pickup"' . ($dl === 'pickup' ? ' selected' : '') . '>самовывоз</option><option value="ozon"' . ($dl === 'ozon' ? ' selected' : '') . '>Ozon</option></select>'
       . '<label class="row" style="gap:4px"><input type="checkbox" name="all" value="1" style="width:auto"' . ($all ? ' checked' : '') . '>старше 30 дней</label><button class="btn p">Показать</button></form></div>'
       . '<div class="board">';
    foreach (STAGES as $k => $n) {
        $sum = 0; foreach ($cols[$k] as $o) $sum += (int)($o['total'] ?? $o['sum']);
        $b .= '<div class="col" data-stage="' . $k . '"><div class="colh"><b>' . h($n) . '</b><span>' . count($cols[$k]) . ($sum ? ' · ' . h(rub($sum)) : '') . '</span></div><div class="cards">';
        foreach ($cols[$k] as $o) {
            $oz = ($o['delivery'] ?? '') === 'ozon';
            $b .= '<div class="kc" draggable="true" data-o="' . h($o['order']) . '"><div class="kh"><a href="admin.php?o=' . h($o['order']) . '"><b>№ ' . h($o['order']) . '</b></a><span>' . $ago($o['created']) . '</span></div>'
                . '<div>' . h($o['name']) . ' <span class="muted">' . h($o['phone']) . '</span></div>'
                . '<div class="muted">' . h($o['fmtName']) . ' · ' . (int)$o['photos'] . (order_is_clothes($o) ? ' шт.' : ' фото') . '</div>'
                . '<div class="kf"><b>' . h(rub($o['total'] ?? $o['sum'])) . '</b><span>' . ($oz ? '📦 Ozon' : '🏠 самовывоз') . (empty($o['paid']) ? ' · <span class="wait">не оплачен</span>' : '') . '</span></div>'
                . ($oz && !empty($o['paid']) && empty($o['ozon_order']) ? '<div class="wait" style="font-size:12px">нужно создать заказ в Ozon</div>' : '')
                . '<select class="ks" aria-label="Этап">' . $sel($k) . '</select></div>';
        }
        $b .= '</div></div>';
    }
    $b .= '</div><div id="toast" class="toast" hidden></div><script>
const CSRF=' . json_encode($csrf) . ';
function toast(t,bad){const e=document.getElementById("toast");e.textContent=t;e.className="toast"+(bad?" bad":"");e.hidden=false;clearTimeout(e._t);e._t=setTimeout(()=>e.hidden=true,4000);}
function recount(){document.querySelectorAll(".col").forEach(c=>{const n=c.querySelectorAll(".kc").length;c.querySelector(".colh span").textContent=n;});}
async function move(card,stage){
  const from=card.closest(".col").dataset.stage; if(from===stage)return;
  if(stage==="cancel"&&!confirm("Отменить заказ № "+card.dataset.o+"?")){card.querySelector(".ks").value=from;return;}
  const fd=new FormData();fd.append("csrf",CSRF);fd.append("o",card.dataset.o);fd.append("stage",stage);
  try{const r=await fetch("admin.php?board=1",{method:"POST",body:fd});const j=await r.json();
    if(!j.ok){toast(j.error||"не получилось",true);card.querySelector(".ks").value=from;return;}
    document.querySelector(\'.col[data-stage="\'+stage+\'"] .cards\').prepend(card);card.querySelector(".ks").value=stage;recount();
    toast("№ "+card.dataset.o+" → "+document.querySelector(\'.col[data-stage="\'+stage+\'"] b\').textContent+(j.msg?" · "+j.msg:""));
  }catch(e){toast("нет связи",true);card.querySelector(".ks").value=from;}
}
let drag=null;
document.querySelectorAll(".kc").forEach(c=>{c.addEventListener("dragstart",e=>{drag=c;c.classList.add("dr");e.dataTransfer.effectAllowed="move";e.dataTransfer.setData("text/plain",c.dataset.o);});
  c.addEventListener("dragend",()=>{c.classList.remove("dr");document.querySelectorAll(".col").forEach(x=>x.classList.remove("over"));});
  c.querySelector(".ks").addEventListener("change",e=>move(c,e.target.value));});
document.querySelectorAll(".col").forEach(col=>{col.addEventListener("dragover",e=>{e.preventDefault();col.classList.add("over");});
  col.addEventListener("dragleave",e=>{if(!col.contains(e.relatedTarget))col.classList.remove("over");});
  col.addEventListener("drop",e=>{e.preventDefault();col.classList.remove("over");if(drag)move(drag,col.dataset.stage);});});
</script>';
    page('Воронка', $b);
}

function csv_out($file, $head, $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    $h = fopen('php://output', 'w'); fwrite($h, "\xEF\xBB\xBF");          // BOM — чтобы Excel открыл кириллицу
    fputcsv($h, $head, ';');
    foreach ($rows as $r) fputcsv($h, array_map(function ($v) { $v = (string)$v; return preg_match('/^[=@]|^[+\-](?![\d\s()\-]+$)/', $v) ? "'" . $v : $v; }, $r), ';');
    fclose($h); exit;
}
if (isset($_GET['csv'])) {
    $orders = all_orders();
    if ($_GET['csv'] === 'yclid') {                          // офлайн-конверсии для Яндекс.Метрики/Директа (формат с запятыми, без BOM)
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="yandex_offline_conversions_' . date('Y-m-d') . '.csv"');
        echo "Yclid,Target,DateTime,Price,Currency\n";
        foreach ($orders as $o) {
            if (empty($o['yclid']) || empty($o['paid'])) continue;   // только оплаченные заказы с рекламным кликом
            $ts = strtotime($o['paid_at'] ?? $o['created'] ?? 'now') ?: time();
            $price = (int)round((float)($o['paid_sum'] ?? $o['sum'] ?? 0));
            echo $o['yclid'] . ',paid,' . $ts . ',' . $price . ",RUB\n";
        }
        exit;
    }
    if ($_GET['csv'] === 'clients') {
        $rows = [];
        foreach (all_clients($orders) as $x) $rows[] = [$x['name'], $x['email'], $x['phone'], $x['account'] ? 'да' : 'нет', $x['orders'], $x['paid'], $x['spent'], $x['bonus'],
            implode(', ', $x['promos']), $x['news'] ? 'да' : 'нет', $x['src'] ?? '', $x['ref'] ?? '', $x['first'], $x['last']];
        csv_out('clients_' . date('Y-m-d') . '.csv', ['Имя', 'Почта', 'Телефон', 'Кабинет', 'Заказов', 'Оплачено заказов', 'Оплачено, ₽', 'Медяки', 'Промокоды', 'Рассылка', 'Метка листовки', 'Источник перехода', 'Первый визит', 'Последняя активность'], $rows);
    }
    $rows = [];
    foreach ($orders as $o) $rows[] = [$o['order'], $o['created'], $o['name'], $o['phone'], $o['email'] ?? '', $o['fmtName'], $o['paperName'], $o['photos'],
        $o['total'] ?? $o['sum'], $o['discount'] ?? 0, $o['promo'] ?? '', $o['bonus'] ?? 0, $o['sum'], ($o['delivery'] ?? '') === 'ozon' ? 'Ozon: ' . trim(($o['ozon_city'] ?? '') . ', ' . ($o['ozon_pvz'] ?? ''), ', ') : 'самовывоз',
        $o['delivery_price'] ?? 0, !empty($o['paid']) ? 'да' : 'нет', $o['paid_at'] ?? '', $o['cashback'] ?? 0, !empty($o['issued']) ? 'да' : 'нет', $o['src'] ?? '', $o['ref_host'] ?? '', $o['yclid'] ?? ''];
    csv_out('orders_' . date('Y-m-d') . '.csv', ['№', 'Дата', 'Имя', 'Телефон', 'Почта', 'Формат', 'Бумага', 'Фото', 'Сумма до медяков', 'Скидка, ₽', 'Скидка', 'Медяками', 'К оплате', 'Получение', 'Доставка, ₽', 'Оплачен', 'Дата оплаты', 'Кэшбэк', 'Выдан', 'Метка листовки', 'Источник перехода', 'yclid (Директ)'], $rows);
}
// ===== Журнал писем =====
// ===== Шаблоны писем =====
if (isset($_GET['tpl'])) {
    $reg = mail_templates();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        foreach ($reg as $k => $t) if (isset($_POST['t_' . $k])) mail_tpl_save($k, (string)$_POST['t_' . $k]);
        header('Location: admin.php?tpl=1&msg=' . rawurlencode('Шаблоны сохранены')); exit;
    }
    $saved = mail_tpl_all();
    $b = $top . '<div class="card"><h1>Шаблоны писем</h1><p class="muted">Тексты писем клиентам. Измените и нажмите «Сохранить» — письма сразу пойдут с новым текстом. Очистите поле и сохраните — вернётся стандартный текст. В фигурных скобках — плейсхолдеры, они подставятся автоматически. В письмах о заказе сверху добавляется «Здравствуйте, имя!», снизу — ссылка на статус и подпись; в авто-рассылках снизу — подпись и «отписаться».</p>'
       . (isset($_GET['msg']) ? '<p style="color:#1a7f37;font-weight:700;margin:8px 0 0">' . h((string)$_GET['msg']) . '</p>' : '') . '</div>';
    $b .= '<form method="post"><input type="hidden" name="csrf" value="' . h($csrf) . '">';
    foreach ($reg as $k => $t) {
        $cur = isset($saved[$k]) && trim((string)$saved[$k]) !== '' ? (string)$saved[$k] : $t['body'];
        $overridden = isset($saved[$k]) && trim((string)$saved[$k]) !== '';
        $chips = '';
        foreach ($t['ph'] as $p) $chips .= '<code style="background:#eef2ff;border-radius:5px;padding:1px 6px;margin:0 4px 4px 0;font-size:12px;display:inline-block">' . h($p) . '</code>';
        $b .= '<div class="card"><div class="row" style="justify-content:space-between;align-items:baseline;gap:8px"><b>' . h($t['label']) . '</b>'
            . '<span class="muted" style="font-size:12px;white-space:nowrap">' . ($overridden ? 'изменён' : 'стандартный') . '</span></div>'
            . '<p class="muted" style="margin:4px 0 8px">' . h($t['note']) . '<br>Плейсхолдеры: ' . $chips . '</p>'
            . '<textarea name="t_' . h($k) . '" rows="' . ($t['kind'] === 'auto' ? 8 : 3) . '" style="width:100%;box-sizing:border-box;border:1px solid #ddd;border-radius:10px;padding:10px;font:14px/1.5 system-ui;resize:vertical">' . h($cur) . '</textarea></div>';
    }
    $b .= '<div class="card" style="position:sticky;bottom:0;z-index:5"><button class="btn p">Сохранить</button></div></form>';
    page('Шаблоны писем', $b);
}

if (isset($_GET['mails'])) {
    $months = mail_log_months(); $ym = preg_replace('/\D/', '', (string)($_GET['m'] ?? '')) ?: ($months[0] ?? date('Ym'));
    $q = email_norm((string)($_GET['q'] ?? ''));
    $list = mail_log_read($ym);
    if ($q !== '') $list = array_values(array_filter($list, function ($x) use ($q) { return strpos($x['to'], $q) !== false; }));
    $mn = ['01' => 'январь', '02' => 'февраль', '03' => 'март', '04' => 'апрель', '05' => 'май', '06' => 'июнь', '07' => 'июль', '08' => 'август', '09' => 'сентябрь', '10' => 'октябрь', '11' => 'ноябрь', '12' => 'декабрь'];
    $sel = ''; foreach ($months ?: [$ym] as $m) $sel .= '<option value="' . h($m) . '"' . ($m === $ym ? ' selected' : '') . '>' . h(($mn[substr($m, 4, 2)] ?? '') . ' ' . substr($m, 0, 4)) . '</option>';
    $ok = count(array_filter($list, function ($x) { return $x['e'] === ''; }));
    $b = $top . '<div class="card"><form class="row" method="get"><input type="hidden" name="mails" value="1"><select name="m" onchange="this.form.submit()">' . $sel . '</select>'
       . '<input name="q" value="' . h($_GET['q'] ?? '') . '" placeholder="Почта клиента"><button class="btn p">Найти</button>' . ($q !== '' ? ' <a class="btn" href="admin.php?mails=1&m=' . h($ym) . '">Сбросить</a>' : '') . '</form>'
       . '<p class="muted" style="margin:10px 0 0">Писем: ' . count($list) . ', ушло: ' . $ok . ', с ошибкой: ' . (count($list) - $ok) . '. Коды входа в журнале скрыты. Журнал ведётся с момента обновления сайта.</p></div>';
    $t = '<div class="card tw"><table><tr><th>Когда</th><th>Кому</th><th>Тема</th><th>Статус</th></tr>';
    foreach (array_slice($list, 0, 1000) as $x)
        $t .= '<tr><td style="white-space:nowrap">' . date('d.m.Y H:i', $x['t']) . '</td><td><a href="admin.php?client=' . h(email_key($x['to'])) . '">' . h($x['to']) . '</a></td><td>' . h($x['s']) . '</td><td>'
            . ($x['e'] === '' ? '<span class="ok">ушло</span>' : '<span class="wait" title="' . h($x['e']) . '">ошибка</span>') . '</td></tr>';
    $t .= '</table>' . ($list ? '' : '<p class="muted">Писем за этот месяц нет.</p>') . '</div>';
    page('Письма', $b . $t);
}

if (isset($_GET['paylog'])) {
    $months = pay_log_months(); $ym = preg_replace('/\D/', '', (string)($_GET['m'] ?? '')) ?: ($months[0] ?? date('Ym'));
    $list = pay_log_read($ym);
    $mn = ['01' => 'январь', '02' => 'февраль', '03' => 'март', '04' => 'апрель', '05' => 'май', '06' => 'июнь', '07' => 'июль', '08' => 'август', '09' => 'сентябрь', '10' => 'октябрь', '11' => 'ноябрь', '12' => 'декабрь'];
    $sel = ''; foreach ($months ?: [$ym] as $m) $sel .= '<option value="' . h($m) . '"' . ($m === $ym ? ' selected' : '') . '>' . h(($mn[substr($m, 4, 2)] ?? '') . ' ' . substr($m, 0, 4)) . '</option>';
    $okc = count(array_filter($list, function ($x) { return strpos((string)($x['outcome'] ?? ''), 'отмечена') !== false; }));
    $note = $list ? '' : '<b>За этот месяц вебхуков от Продамуса не было.</b> Это значит, что Продамус не вызывает <code>pay_notify.php</code> — проверьте, что в кабинете Продамуса в поле «URL для уведомлений» указан адрес <code>' . h(rtrim(SITE_URL, '/')) . '/pay_notify.php</code>, и что задан секретный ключ (он должен совпадать с PRODAMUS_SECRET в config.php).';
    $b = $top . '<div class="card"><form class="row" method="get"><input type="hidden" name="paylog" value="1"><select name="m" onchange="this.form.submit()">' . $sel . '</select><button class="btn p">Обновить</button></form>'
       . '<p class="muted" style="margin:10px 0 0">Вызовов: ' . count($list) . ', оплат отмечено: ' . $okc . '. Сюда пишется каждый вызов <code>pay_notify.php</code> — удобно проверять, доходит ли вебхук и почему отклонён. ' . $note . '</p></div>';
    $t = '<div class="card tw"><table><tr><th>Когда</th><th>IP</th><th>Заказ</th><th>Статус Prodamus</th><th>Сумма</th><th>Подпись</th><th>Итог</th></tr>';
    foreach (array_slice($list, 0, 1000) as $x) {
        $good = strpos((string)($x['outcome'] ?? ''), 'отмечена') !== false || strpos((string)($x['outcome'] ?? ''), 'повтор') !== false;
        $bad = strpos((string)($x['outcome'] ?? ''), 'отклонён') !== false;
        $t .= '<tr><td style="white-space:nowrap">' . date('d.m.Y H:i:s', (int)($x['t'] ?? 0)) . '</td><td>' . h($x['ip'] ?? '') . '</td><td>' . h($x['order'] ?? '') . '</td><td>' . h($x['status'] ?? '') . '</td><td>' . h($x['sum'] ?? '') . '</td><td>'
            . (!empty($x['has_sign']) ? '<span class="ok">есть</span>' : '<span class="wait">нет</span>') . '</td><td>'
            . ($good ? '<span class="ok">' . h($x['outcome']) . '</span>' : ($bad ? '<span class="wait">' . h($x['outcome']) . '</span>' : '<span class="muted">' . h($x['outcome'] ?? '') . '</span>')) . '</td></tr>';
    }
    $t .= '</table>' . ($list ? '' : '<p class="muted">Записей нет.</p>') . '</div>';
    page('Лог оплат', $b . $t);
}
// ===== Клиент: ручные медяки и удаление =====
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['cact'], $_POST['ckey'])) {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('bad token'); }
    $key = preg_replace('/[^a-f0-9]/', '', (string)$_POST['ckey']); $em = null;
    foreach (all_clients() as $c) if ($c['key'] === $key) $em = $c['email'];
    if (!$em) { header('Location: admin.php?clients=1'); exit; }
    if ($_POST['cact'] === 'bonus') {
        $amt = (int)preg_replace('/[^\d-]/', '', (string)($_POST['amount'] ?? '0'));
        $bal = cb_adjust($em, $amt, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 100), (int)($_POST['days'] ?? 0));
        $_SESSION['flash'] = $amt ? ($amt > 0 ? "Начислено {$amt} медяков" : 'Списано ' . (-$amt) . ' медяков') . ", на счёте {$bal}" : 'Сумма не указана';
        header('Location: admin.php?client=' . $key); exit;
    }
    if ($_POST['cact'] === 'delete' && ($_POST['confirm'] ?? '') === 'УДАЛИТЬ') {
        $n = client_delete($em, !empty($_POST['orders']));
        $_SESSION['flash'] = 'Клиент ' . $em . ' удалён' . ($n ? ", заказов удалено: {$n}" : '');
        header('Location: admin.php?clients=1'); exit;
    }
    $_SESSION['flash'] = 'Чтобы удалить, впишите слово УДАЛИТЬ';
    header('Location: admin.php?client=' . $key); exit;
}
$flash = ''; if (!empty($_SESSION['flash'])) { $flash = '<div class="card" style="background:#eaffc2">' . h($_SESSION['flash']) . '</div>'; unset($_SESSION['flash']); }
if (isset($_GET['client'])) {
    $key = preg_replace('/[^a-f0-9]/', '', (string)$_GET['client']);
    $orders = all_orders(); $x = null;
    $clients = all_clients($orders);
    foreach ($clients as $c) if ($c['key'] === $key) $x = $c;
    if (!$x) page('Клиент', $top . '<div class="card">Клиент не найден. <a href="admin.php?clients=1">← Все клиенты</a></div>');
    $u = $x['account'] ? user_load($x['email']) : null;
    $b = $top . '<p><a href="admin.php?clients=1">← Все клиенты</a></p><div class="card"><h1>' . h($x['name'] !== '' ? $x['name'] : $x['email']) . '</h1><dl>'
       . '<dt>Почта</dt><dd>' . h($x['email']) . '</dd><dt>Телефон</dt><dd>' . h($x['phone'] ?: '—') . '</dd>'
       . '<dt>Кабинет</dt><dd>' . ($x['account'] ? '<span class="ok">есть</span>' . ($x['last_login'] ? ', последний вход ' . h(substr($x['last_login'], 0, 16)) : '') : '<span class="muted">не входил</span>') . '</dd>'
       . '<dt>Заказов</dt><dd>' . $x['orders'] . ', оплачено ' . $x['paid'] . ' на ' . h(rub($x['spent'])) . '</dd>'
       . ($x['account'] ? '<dt>Медяки</dt><dd><b>' . h(rub($x['bonus'])) . '</b>' : '');
    if ($u) {
        $lots = cb_lots($u);
        if ($lots) { $b .= '<br><span class="muted">'; foreach ($lots as $l) $b .= h(rub($l['a'])) . ' до ' . date('d.m.Y', $l['exp']) . ((($l['o'] ?? '') === 'adm') ? ' (вручную' . (!empty($l['note']) ? ': ' . h($l['note']) : '') . ')' : (strpos((string)($l['o'] ?? ''), 'ref:') === 0 ? ' (за друга)' : (!empty($l['o']) && $l['o'] !== 'test' ? ' (за № ' . h($l['o']) . ')' : ''))) . '<br>'; $b .= '</span>'; }
        if (!empty($u['cb_hold'])) { $hs = 0; foreach ($u['cb_hold'] as $hh) foreach ($hh['lots'] as $t) $hs += $t['a']; $b .= '<br><span class="wait">в брони неоплаченных заказов: ' . h(rub($hs)) . '</span>'; }
        $b .= '</dd><dt>Промокоды</dt><dd>' . h($x['promos'] ? implode(', ', $x['promos']) : '—') . '</dd>';
        $pts = user_ozon_list($u);
        if ($pts) { $b .= '<dt>Пункты Ozon</dt><dd>'; foreach ($pts as $pt) $b .= h($pt['address']) . '<br>'; $b .= '</dd>'; }
    }
    $b .= '<dt>Источник</dt><dd>' . src_label($x['src'] ?? '', $x['ref'] ?? '') . '</dd>';
    if (!empty($x['ref_by']))                                     // кто пригласил этого клиента
        $b .= '<dt>Кто пригласил</dt><dd>🤝 <a href="admin.php?client=' . h(email_key($x['ref_by'])) . '">' . h($x['ref_by']) . '</a></dd>';
    $invitees = array_values(array_filter($clients, function ($c) use ($x) { return mb_strtolower((string)($c['ref_by'] ?? '')) === mb_strtolower($x['email']); }));
    if ($invitees) {                                              // кого пригласил сам этот клиент
        $paidInv = count(array_filter($invitees, function ($c) { return $c['paid'] > 0; }));
        $links = implode(', ', array_map(function ($c) { return '<a href="admin.php?client=' . h($c['key']) . '">' . h($c['name'] !== '' ? $c['name'] : $c['email']) . '</a>'; }, array_slice($invitees, 0, 30)));
        $b .= '<dt>Пригласил друзей</dt><dd><b>' . count($invitees) . '</b>' . ($paidInv ? ', из них оплатили ' . $paidInv : '') . ' · ' . $links . '</dd>';
    }
    $b .= '<dt>Первый визит</dt><dd>' . h(substr($x['first'], 0, 16)) . '</dd></dl></div>';
    $b = str_replace($top, $top . $flash, $b);
    $ml = []; foreach (array_slice(mail_log_months(), 0, 12) as $m) $ml = array_merge($ml, mail_log_read($m, $x['email']));
    $b .= '<div class="card"><h2 style="margin-top:0">Письма клиенту</h2>' . ($ml ? '<table>' : '<p class="muted" style="margin:0">Писем пока не было (журнал ведётся с момента обновления сайта).</p>');
    foreach (array_slice($ml, 0, 50) as $m) $b .= '<tr><td style="white-space:nowrap">' . date('d.m.Y H:i', $m['t']) . '</td><td>' . h($m['s']) . '</td><td>' . ($m['e'] === '' ? '<span class="ok">ушло</span>' : '<span class="wait" title="' . h($m['e']) . '">ошибка</span>') . '</td></tr>';
    $b .= ($ml ? '</table>' : '') . '</div>';
    $b .= '<div class="card"><h2 style="margin-top:0">Медяки вручную</h2>'
        . '<form method="post" class="row" style="flex-wrap:wrap;gap:8px"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="cact" value="bonus"><input type="hidden" name="ckey" value="' . h($x['key']) . '">'
        . '<input name="amount" type="number" step="1" placeholder="Сколько: 100 или −50" style="width:190px" required>'
        . '<input name="note" placeholder="За что (видно только вам)" style="flex:1;min-width:180px">'
        . '<input name="days" type="number" min="1" value="' . cb_days() . '" title="Сколько дней действуют" style="width:90px"> <span class="muted">дней</span>'
        . '<button class="btn p">Сохранить</button></form>'
        . '<p class="muted" style="margin:8px 0 0">Плюс — начислить, минус — списать. Клиент увидит «Подправили баланс» в истории медяков.' . ($x['account'] ? '' : ' У клиента ещё нет кабинета — медяки будут ждать его, когда он войдёт с этой почтой.') . '</p></div>';
    $b .= '<div class="card" style="border:1px solid #f3c0c0"><h2 style="margin-top:0;color:#c0392b">Удалить клиента</h2>'
        . '<form method="post" class="row" style="flex-wrap:wrap;gap:8px" onsubmit="return confirm(\'Удалить клиента ' . h($x['email']) . '? Это нельзя отменить.\')">'
        . '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="cact" value="delete"><input type="hidden" name="ckey" value="' . h($x['key']) . '">'
        . '<label style="display:flex;gap:6px;align-items:center;white-space:nowrap"><input type="checkbox" name="orders" value="1" style="width:auto;flex:none"> удалить и все его заказы с файлами</label>'
        . '<input name="confirm" placeholder="впишите УДАЛИТЬ" style="width:170px" autocomplete="off">'
        . '<button class="btn" style="background:#c0392b;color:#fff">Удалить</button></form>'
        . '<p class="muted" style="margin:8px 0 0">Удаляются кабинет, медяки, пункты выдачи и ссылка-приглашение. Без галочки заказы останутся в списке заказов (для учёта), но клиент из базы пропадёт, если у него нет заказов.</p></div>';
    $t = '<div class="card tw"><table><tr><th>№</th><th>Дата</th><th>Заказ</th><th>Сумма</th><th>Статус</th></tr>';
    foreach ($orders as $o) if (email_norm($o['email'] ?? '') === $x['email'])
        $t .= '<tr><td><a href="admin.php?o=' . h($o['order']) . '"><b>' . h($o['order']) . '</b></a></td><td>' . h(substr($o['created'], 0, 16)) . '</td><td>' . h($o['fmtName']) . ', ' . (int)$o['photos'] . ' фото</td><td>' . h(rub($o['sum'])) . (!empty($o['bonus']) ? ' <span class="muted">+ медяками ' . h(rub($o['bonus'])) . '</span>' : '') . '</td><td>' . status_html($o) . '</td></tr>';
    page('Клиент', $b . $t . '</table>' . ($x['orders'] ? '' : '<p class="muted">Заказов пока нет.</p>') . '</div>');
}
if (isset($_GET['clients'])) {
    $q = mb_strtolower(trim((string)($_GET['q'] ?? '')), 'UTF-8'); $qd = preg_replace('/\D/', '', $q);
    $all = all_clients(all_orders()); $list = [];
    foreach ($all as $x) {
        if ($q !== '' && mb_strpos(mb_strtolower($x['name'] . ' ' . $x['email'], 'UTF-8'), $q) === false && ($qd === '' || strpos(preg_replace('/\D/', '', $x['phone']), $qd) === false)) continue;
        $list[] = $x;
    }
    $acc = count(array_filter($all, function ($x) { return $x['account']; }));
    $anon = $q === '' ? anon_visitors(null, 6) : [];                       // анонимы — только без поиска (у них нет имени/почты для поиска)
    $b = $top . '<div class="card"><form class="row" method="get"><input type="hidden" name="clients" value="1"><input name="q" value="' . h($_GET['q'] ?? '') . '" placeholder="Имя, почта или телефон"><button class="btn p">Найти</button>'
       . ($q !== '' ? ' <a class="btn" href="admin.php?clients=1">Сбросить</a>' : '') . '<span style="flex:1"></span><a class="btn" href="admin.php?csv=clients">Скачать клиентов (Excel)</a> <a class="btn" href="admin.php?csv=orders">Скачать заказы (Excel)</a> <a class="btn" href="admin.php?csv=yclid">Офлайн-конверсии Директа</a></form>'
       . '<p class="muted" style="margin:10px 0 0">Всего клиентов: ' . count($all) . ', из них с кабинетом: ' . $acc . ($anon ? ' · анонимных посетителей: ' . count($anon) : '') . ($q !== '' ? '. Найдено: ' . count($list) : '') . '</p></div>';
    $t = '<div class="card tw"><table><tr><th>Клиент</th><th>Телефон</th><th>Заказы</th><th>Оплачено</th><th>Медяки</th><th>Источник</th><th>Активность</th></tr>';
    foreach ($list as $x)
        $t .= '<tr><td><a href="admin.php?client=' . h($x['key']) . '"><b>' . h($x['name'] !== '' ? $x['name'] : '—') . '</b></a><br><span class="muted">' . h($x['email']) . '</span>' . ($x['account'] ? ' <span class="ok" title="есть кабинет">●</span>' : '') . ($x['news'] ? ' <span title="согласен на рассылку">✉️</span>' : '') . '</td>'
            . '<td>' . h($x['phone'] ?: '—') . '</td><td>' . $x['orders'] . ($x['paid'] !== $x['orders'] ? ' <span class="muted">(оплачено ' . $x['paid'] . ')</span>' : '') . '</td>'
            . '<td>' . h(rub($x['spent'])) . '</td><td>' . ($x['account'] ? h(rub($x['bonus'])) : '<span class="muted">—</span>') . '</td><td>' . src_label($x['src'] ?? '', $x['ref'] ?? '') . '</td><td>' . h(substr($x['last'], 0, 10)) . '</td></tr>';
    $t .= '</table>' . ($list ? '' : '<p class="muted">Никого не нашли.</p>') . '</div>';
    $av = '';
    if ($anon) {
        $rowsA = '';
        foreach (array_slice($anon, 0, 300) as $a)
            $rowsA .= '<tr><td>👤 <span class="muted">аноним</span></td><td>' . src_label($a['src'], $a['ref']) . '</td><td>' . ($a['dev'] === 'd' ? '💻' : '📱') . '</td><td>' . $a['n'] . '</td><td style="white-space:nowrap">' . date('d.m.Y H:i', $a['first']) . '</td><td style="white-space:nowrap">' . date('d.m.Y H:i', $a['last']) . '</td></tr>';
        $av = '<div class="card tw"><h2 style="margin-top:0">Анонимные посетители <span class="muted" style="font-weight:400;font-size:14px">— заходили, но пока не зарегистрировались</span></h2>'
            . '<table><tr><th>Клиент</th><th>Источник</th><th>Устр.</th><th>Визитов</th><th>Первый визит</th><th>Последний</th></tr>' . $rowsA . '</table>'
            . '<p class="muted" style="margin:8px 0 0">Как только посетитель зарегистрируется или оформит заказ — он уйдёт отсюда и появится выше как обычный клиент (с тем же источником). Показаны визиты за последние 6 месяцев.</p></div>';
    }
    page('Клиенты', $flash . $b . $t . $av . '<p class="muted">● — у клиента есть личный кабинет, ✉️ — согласен на рассылку. Клиенты без кабинета — те, кто оформлял заказ без входа (по почте из заказа). 👤 — аноним: заходил по ссылке, но не оставил контактов.</p>');
}

// ===== Список =====
$rows = [];
foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) { $o = order_decode(@file_get_contents($f)); if ($o) $rows[] = $o; }
usort($rows, function ($a, $b) { return strcmp($b['created'], $a['created']); });
$t = '<div class="card tw"><table><tr><th>№</th><th>Дата</th><th>Клиент</th><th>Заказ</th><th>Сумма</th><th>Статус</th><th>Файлы</th></tr>';
foreach ($rows as $o) {
    $n = h($o['order']);
    $t .= '<tr><td><a href="admin.php?o=' . $n . '"><b>' . $n . '</b></a></td><td>' . h(substr($o['created'], 0, 16)) . '</td>'
        . '<td>' . h($o['name']) . '<br><span class="muted">' . h($o['phone']) . '</span></td>'
        . '<td>' . h($o['fmtName']) . '<br><span class="muted">' . h($o['paperName']) . ', ' . (int)$o['photos'] . (order_is_clothes($o) ? ' шт.' : ' фото') . '</span></td>'
        . '<td>' . h(rub($o['sum'])) . '</td><td>' . status_html($o) . '</td><td>' . count(file_list($o['order'])) . '/' . (int)$o['sheets'] . '</td></tr>';
}
$t .= '</table>' . ($rows ? '' : '<p class="muted">Заказов пока нет.</p>') . '</div>';
page('Заказы', $top . $t . '<p class="muted">Фото удаляются автоматически через ' . FILES_DAYS . ' дней после заказа, данные заказов — через ' . round(ORDERS_DAYS / 365) . ' года.</p>');
