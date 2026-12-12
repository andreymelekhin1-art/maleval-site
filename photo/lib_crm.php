<?php
/**
 * CRM: этапы заказов (канбан), база клиентов, рассылки, отписка, напоминания о медяках.
 */

// ===== Этапы заказа =====
const STAGES = [
    'new'    => 'Новые',
    'paid'   => 'Оплачены',
    'print'  => 'В печати',
    'ready'  => 'Готовы / в Ozon',
    'done'   => 'Выданы',
    'cancel' => 'Отменены',
];
/** Этап заказа: ручной (если задан) или по отметкам */
function order_stage($o) {
    if (!empty($o['stage']) && isset(STAGES[$o['stage']])) return $o['stage'];
    if (!empty($o['cancelled'])) return 'cancel';
    if (!empty($o['issued']) || in_array($o['ozon_status'] ?? '', ['delivered'], true)) return 'done';
    if (!empty($o['ready']) || !empty($o['ozon_order'])) return 'ready';
    if (!empty($o['printing'])) return 'print';
    if (!empty($o['paid'])) return 'paid';
    return 'new';
}
/** Перевести заказ на этап (с побочными действиями) → [ok, сообщение] */
function order_set_stage($num, $stage) {
    if (!isset(STAGES[$stage])) return [false, 'нет такого этапа'];
    $o = order_load($num); if (!$o) return [false, 'заказ не найден'];
    $was = order_stage($o); $now = date('Y-m-d H:i:s'); $msg = '';
    $mailReady = $stage === 'ready' && ($o['delivery'] ?? '') !== 'ozon' && empty($o['ready']);
    $o = order_update($num, function ($x) use ($stage, $now) {
        $x['stage'] = $stage;
        if ($stage === 'print' && empty($x['printing'])) $x['printing'] = $now;
        if ($stage === 'ready' && ($x['delivery'] ?? '') !== 'ozon' && empty($x['ready'])) $x['ready'] = $now;
        if ($stage === 'done' && empty($x['issued']) && ($x['delivery'] ?? '') !== 'ozon') $x['issued'] = $now;
        if ($stage === 'cancel') $x['cancelled'] = $now; else unset($x['cancelled']);
        $x['stage_log'][] = [$now, $stage];
        return $x;
    });
    if ($mailReady && $o) { order_mail_client($o, 'Заказ готов', mail_text('ready')); $msg = 'клиенту отправлено письмо «Заказ готов»'; }
    if ($stage === 'ready' && ($o['delivery'] ?? '') === 'ozon' && empty($o['ozon_order'])) $msg = 'не забудьте нажать «Создать заказ в Ozon» в карточке заказа';
    return [true, $msg];
}

// ===== Заказы и клиенты =====
function all_orders() {
    $rows = [];
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) { $o = order_decode(@file_get_contents($f)); if (is_array($o) && !empty($o['order'])) $rows[] = $o; }
    usort($rows, function ($a, $b) { return strcmp($b['created'], $a['created']); });
    return $rows;
}
/** Устройства (vid) известных клиентов — у кого есть аккаунт или заказ: чтобы не числить их анонимными */
function known_vids($orders = null) {
    if ($orders === null) $orders = all_orders();
    $k = [];
    foreach (glob(data_dir() . '/user_*.php') ?: [] as $f) {
        $u = order_decode(@file_get_contents($f)); if (!is_array($u)) continue;
        foreach (($u['vids'] ?? []) as $v) if ($v !== '') $k[$v] = 1;
        if (!empty($u['vid'])) $k[$u['vid']] = 1;
    }
    foreach ($orders as $o) if (!empty($o['vid'])) $k[$o['vid']] = 1;
    return $k;
}
/** Анонимные посетители: визиты по устройствам, которые ещё не стали клиентами. $months — сколько последних месяцев смотреть */
function anon_visitors($exclude = null, $months = 6) {
    if ($exclude === null) $exclude = known_vids();
    $agg = [];
    foreach (array_slice(visit_log_months(), 0, max(1, $months)) as $ym) foreach (visit_log_read($ym) as $v) {
        $vid = (string)($v['vid'] ?? ''); if ($vid === '' || isset($exclude[$vid])) continue;
        $t = (int)($v['t'] ?? 0);
        if (!isset($agg[$vid])) $agg[$vid] = ['vid' => $vid, 'n' => 0, 'first' => $t, 'last' => $t, 'src' => '', 'src_t' => PHP_INT_MAX, 'ref' => '', 'ref_t' => PHP_INT_MAX, 'dev' => $v['dev'] ?? 'm'];
        $a = &$agg[$vid]; $a['n']++; $a['first'] = min($a['first'], $t); $a['last'] = max($a['last'], $t);
        if (!empty($v['s']) && $t < $a['src_t']) { $a['src'] = (string)$v['s']; $a['src_t'] = $t; }
        if (!empty($v['ref']) && $v['ref'] !== 'прямой' && $t < $a['ref_t']) { $a['ref'] = (string)$v['ref']; $a['ref_t'] = $t; }
        unset($a);
    }
    usort($agg, function ($a, $b) { return $b['last'] <=> $a['last']; });
    return array_values($agg);
}
/** Источник клиента/заказа для админки: метка листовки (🔖) и/или источник перехода */
function src_label($src, $ref) {
    $src = trim((string)$src); $ref = trim((string)$ref);
    $p = [];
    if ($src !== '') $p[] = '🔖 <b>' . h($src) . '</b>';
    if ($ref !== '' && $ref !== 'прямой') $p[] = h($ref);
    return $p ? implode(' · ', $p) : '<span class="muted">—</span>';
}
function all_clients($orders = null) {
    if ($orders === null) $orders = all_orders();
    $c = [];
    $blank = function ($em) { return ['email' => $em, 'name' => '', 'phone' => '', 'account' => false, 'orders' => 0, 'paid' => 0, 'spent' => 0, 'bonus' => 0,
        'first' => '', 'last' => '', 'last_paid' => '', 'last_login' => '', 'promos' => [], 'key' => email_key($em), 'news' => false, 'soon' => null,
        'src' => '', 'ref' => '', 'src_t' => '~', 'ref_t' => '~', 'ref_by' => '', 'kw' => '', 'cmp' => '', 'reg' => '']; };   // источник первого касания (метка листовки и переход) + кто пригласил
    foreach (glob(data_dir() . '/user_*.php') ?: [] as $f) {
        $u = order_decode(@file_get_contents($f)); if (!is_array($u) || empty($u['email'])) continue;
        $x = $blank($u['email']);
        $x['account'] = true; $x['name'] = (string)($u['name'] ?? ''); $x['bonus'] = cb_balance($u); $x['promos'] = $u['promos'] ?? [];
        $x['first'] = (string)($u['created'] ?? ''); $x['last_login'] = (string)($u['last_login'] ?? ''); $x['last'] = $x['last_login'];
        $x['news'] = !empty($u['news']);
        $regt = (string)($u['registered'] ?? $u['created'] ?? '');                 // источник, записанный при регистрации
        if (!empty($u['src'])) { $x['src'] = (string)$u['src']; $x['src_t'] = $regt; }
        if (!empty($u['ref_host'])) { $x['ref'] = (string)$u['ref_host']; $x['ref_t'] = $regt; }
        $x['ref_by'] = (string)($u['ref_by'] ?? '');                                 // кто пригласил (почта пригласившего)
        $x['kw'] = (string)($u['kw'] ?? ''); $x['cmp'] = (string)($u['cmp'] ?? ''); $x['reg'] = $regt;   // ключ Директа и кампания первого входа
        $lots = cb_lots($u); if ($lots) $x['soon'] = ['a' => (int)$lots[0]['a'], 'exp' => (int)$lots[0]['exp']];
        $c[$x['email']] = $x;
    }
    foreach ($orders as $o) {                               // заказы — от новых к старым
        $em = email_norm($o['email'] ?? ''); if ($em === '') continue;
        if (!isset($c[$em])) $c[$em] = $blank($em);
        $x = &$c[$em];
        if ($x['phone'] === '') $x['phone'] = (string)($o['phone'] ?? '');
        if ($x['name'] === '') $x['name'] = (string)($o['name'] ?? '');
        if (!$x['account'] && !empty($o['news'])) $x['news'] = true;
        $x['orders']++;
        if (!empty($o['paid'])) { $x['paid']++; $x['spent'] += (float)($o['paid_sum'] ?? 0) + (int)($o['bonus'] ?? 0); if ($x['last_paid'] === '') $x['last_paid'] = $o['created']; }
        if ($x['last'] === '' || strcmp($o['created'], $x['last']) > 0) $x['last'] = $o['created'];
        if ($x['first'] === '' || strcmp($o['created'], $x['first']) < 0) $x['first'] = $o['created'];
        if (!empty($o['src']) && strcmp($o['created'], $x['src_t']) < 0) { $x['src_t'] = $o['created']; $x['src'] = (string)$o['src']; }   // метка — из самого раннего заказа с меткой
        if (!empty($o['ref_host']) && $o['ref_host'] !== 'прямой' && strcmp($o['created'], $x['ref_t']) < 0) { $x['ref_t'] = $o['created']; $x['ref'] = (string)$o['ref_host']; }
        unset($x);
    }
    $unsub = unsub_list();
    foreach ($c as &$x) if (isset($unsub[$x['email']])) $x['news'] = false;
    unset($x);
    $c = array_values($c);
    usort($c, function ($a, $b) { return strcmp($b['last'], $a['last']); });
    return $c;
}

// ===== Согласие на рассылку и отписка =====
function unsub_file() { return data_dir() . '/unsub.php'; }
function unsub_list() { $l = order_decode(@file_get_contents(unsub_file())); return is_array($l) ? $l : []; }
function unsub_sig($email) { return substr(hash_hmac('sha256', 'unsub:' . email_norm($email), AUTH_SECRET), 0, 20); }
function unsub_url($email) { return SITE_URL . 'unsub.php?e=' . rawurlencode(b64u(email_norm($email))) . '&s=' . unsub_sig($email); }
/** Согласие (true) или отписка (false) — для кабинета и для гостей */
function news_set($email, $on) {
    $email = email_norm($email);
    $l = unsub_list();
    if ($on) unset($l[$email]); else $l[$email] = date('Y-m-d H:i:s');
    @file_put_contents(unsub_file(), order_encode($l), LOCK_EX);
    if (is_file(user_file($email))) user_update($email, function ($u) use ($on) { $u['news'] = $on; $u['news_at'] = date('Y-m-d H:i:s'); return $u; });
}

// ===== Рассылки =====
const SEGMENTS = [
    'all'     => 'Все, кто согласился на рассылку',
    'sleep'   => 'Давно не заказывали',
    'bonus'   => 'Скоро сгорят медяки',
    'noorder' => 'Вошли в кабинет, но ни разу не оплатили',
    'once'    => 'Заказали один раз',
];
/** Получатели сегмента. $days — для «давно не заказывали» и «скоро сгорят медяки». */
function segment_list($seg, $days = 60) {
    $out = []; $now = time();
    foreach (all_clients() as $x) {
        $svc = $seg === 'bonus';                                         // напоминание о медяках — сервисное письмо по счёту
        if (!$svc && !$x['news']) continue;
        if ($svc && isset(unsub_list()[$x['email']])) continue;
        if ($seg === 'sleep' && ($x['paid'] < 1 || strtotime($x['last_paid']) > $now - $days * 86400)) continue;
        if ($seg === 'bonus' && (!$x['soon'] || $x['soon']['exp'] > $now + $days * 86400 || $x['bonus'] <= 0)) continue;
        if ($seg === 'noorder' && (!$x['account'] || $x['paid'] > 0)) continue;
        if ($seg === 'once' && $x['paid'] !== 1) continue;
        $out[] = $x;
    }
    return $out;
}
/** Подстановки в письмо */
function mail_fill($text, $x) {
    $name = trim(explode(' ', trim((string)($x['name'] ?? '')))[0] ?? '');
    return strtr($text, [
        '{имя}' => $name !== '' ? $name : 'друг', '{медяки}' => rub((int)($x['bonus'] ?? 0)), '{бонусы}' => rub((int)($x['bonus'] ?? 0)),   // старое название — для сохранённых шаблонов
        '{сгорят}' => !empty($x['soon']) ? rub($x['soon']['a']) : '',
        '{дата}' => isset($x['date']) ? date('d.m.Y', $x['date']) : (!empty($x['soon']) ? date('d.m.Y', $x['soon']['exp']) : ''),
        '{сайт}' => SITE_URL,
        '{номер}' => (string)($x['num'] ?? ''), '{формат}' => (string)($x['fmt'] ?? ''), '{количество}' => (string)($x['qty'] ?? ''),
        '{сумма}' => isset($x['sum']) ? rub((int)$x['sum']) : '', '{ссылка}' => (string)($x['link'] ?? ''),
        '{промокод}' => (string)($x['promo'] ?? ''), '{пвз}' => (string)($x['pvz'] ?? ''), '{мин}' => isset($x['min']) ? rub((int)$x['min']) : '',
    ]);
}

// ===== Редактируемые в админке шаблоны писем (?tpl=1). Пусто в сохранённом — берётся текст по умолчанию ниже. =====
function mail_tpl_file() { return data_dir() . '/mailtpl.php'; }
function mail_tpl_all() { $d = order_decode(@file_get_contents(mail_tpl_file())); return is_array($d) ? $d : []; }
function mail_tpl($key, $default) { $all = mail_tpl_all(); return (isset($all[$key]) && trim((string)$all[$key]) !== '') ? (string)$all[$key] : $default; }
function mail_tpl_save($key, $text) { $all = mail_tpl_all(); $text = rtrim((string)$text); if (trim($text) === '') unset($all[$key]); else $all[$key] = $text; return @file_put_contents(mail_tpl_file(), order_encode($all), LOCK_EX) !== false; }
/** Собрать текст письма: сохранённый шаблон или дефолт, с подстановкой плейсхолдеров */
function mail_text($key, $vars = []) { $reg = mail_templates(); return mail_fill(mail_tpl($key, $reg[$key]['body'] ?? ''), $vars); }
/** Реестр писем: ключ => [label, note, kind(order|auto), ph(список плейсхолдеров), body(текст по умолчанию)] */
function mail_templates() {
    return [
        'paid'       => ['label' => 'Заказ оплачен (картой или СБП)', 'kind' => 'order', 'ph' => ['{имя}'],
            'note' => 'Клиенту после подтверждения оплаты.', 'body' => 'Спасибо! Оплата получена — начинаем печатать. Следить за статусом можно по ссылке ниже или в личном кабинете.'],
        'paid_bonus' => ['label' => 'Заказ оплачен медяками', 'kind' => 'order', 'ph' => ['{имя}'],
            'note' => 'Когда заказ оплачен полностью медяками.', 'body' => 'Заказ оплачен медяками — начинаем печатать. Следить за статусом можно по ссылке ниже или в личном кабинете.'],
        'ready'      => ['label' => 'Заказ готов к выдаче (самовывоз)', 'kind' => 'order', 'ph' => ['{имя}'],
            'note' => 'Когда отмечаешь заказ готовым.', 'body' => 'Ваш заказ напечатан и ждёт вас: Москва, Клинская, 6 (пн–пт 11–20). Назовите номер заказа при получении.'],
        'ozon'       => ['label' => 'Заказ передан в Ozon', 'kind' => 'order', 'ph' => ['{имя}', '{пвз}'],
            'note' => 'Когда заказ с доставкой Ozon передан в доставку. {пвз} — адрес пункта выдачи.', 'body' => 'Заказ напечатан и передан в доставку Ozon. Когда он придёт в пункт выдачи ({пвз}), статус по ссылке ниже сменится на «Ждёт вас в пункте выдачи».'],
        'refund'     => ['label' => 'Возврат по заказу', 'kind' => 'order', 'ph' => ['{имя}'],
            'note' => 'При оформлении возврата.', 'body' => 'Мы оформили возврат по вашему заказу. Деньги вернутся на карту в течение 1–5 рабочих дней (в отдельных случаях банк берёт до 30). Если остались вопросы — напишите нам.'],
        'abandon'    => ['label' => 'Брошенная корзина (фото загружены, не оплатил)', 'kind' => 'auto', 'ph' => ['{имя}', '{номер}', '{формат}', '{количество}', '{сумма}', '{ссылка}'],
            'note' => 'Авто-письмо через несколько часов, если заказ не оплачен.', 'body' => "{имя}, ваши фото ждут печати!\n\nЗаказ № {номер}: {формат}, {количество} — {сумма}.\nФото уже у нас, осталось оплатить — по ссылке ниже, картой или по СБП:\n{ссылка}\n\nЕсли страница оплаты не открывается — выключите VPN.\nЕсли передумали — просто проигнорируйте это письмо."],
        'bonus_expire' => ['label' => 'Медяки скоро сгорят', 'kind' => 'auto', 'ph' => ['{имя}', '{медяки}', '{сгорят}', '{дата}', '{сайт}'],
            'note' => 'Авто-письмо, когда у клиента скоро сгорают медяки.', 'body' => "{имя}, у вас на счёте медяков на {медяки}, из них {сгорят} сгорят {дата}.\n\nМедяками можно оплатить целые фото в заказе: 1 медяк = 1 ₽, поларойд — 100 медяков. Загрузите фото — медяки спишутся при оформлении.\n{сайт}"],
        'friend_expire' => ['label' => 'Скидка 20% от друга скоро сгорит', 'kind' => 'auto', 'ph' => ['{имя}', '{дата}', '{мин}', '{сайт}'],
            'note' => 'Авто-письмо, когда сгорает скидка по приглашению. {мин} — минимальная сумма для подарка.', 'body' => "{имя}, ваша скидка 20% от друга сгорит {дата}.\n\nОна действует на первый заказ, а при заказе от {мин} к нему ещё M&M’s в подарок. Скидка применится сама, когда вы войдёте в кабинет 📸\n{сайт}"],
        'noorder'    => ['label' => 'Почему не заказали (после регистрации)', 'kind' => 'auto', 'ph' => ['{имя}', '{ссылка}', '{сайт}'],
            'note' => 'Авто-письмо через ~20 ч, если зарегистрировался, но не заказал. {ссылка} — страница с кнопками причин.', 'body' => "{имя}, вы завели кабинет на Малевал, но ещё не оформили заказ.\n\nПодскажите, что остановило? Это один клик — и очень помогает нам стать удобнее:\n{ссылка}\n\nА если просто не дошли руки — оформите со скидкой −20% по промокоду ПРИВЕТ. Загрузите фото, промокод применится сам:\n{сайт}"],
    ];
}
function mail_footer($email, $service = false) {
    return "\n\n—\nМалевал онлайн · Москва, Клинская, 6 · " . SITE_URL
         . ($service ? "\nЭто сервисное письмо о вашем заказе или счёте медяков на maleval.ru." : "\nВы получили это письмо, потому что согласились получать новости и акции Малевал.")
         . "\nОтписаться: " . unsub_url($email);
}
function mail_headers_unsub($email) {
    return 'List-Unsubscribe: <' . unsub_url($email) . ">\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n";
}
function campaign_file($id) { return data_dir() . '/mail_' . preg_replace('/[^a-z0-9]/', '', $id) . '.php'; }
function campaign_load($id) { $c = order_decode(@file_get_contents(campaign_file($id))); return is_array($c) ? $c : null; }
function campaign_save($c) { return @file_put_contents(campaign_file($c['id']), order_encode($c), LOCK_EX) !== false; }
function campaigns() {
    $l = [];
    foreach (glob(data_dir() . '/mail_*.php') ?: [] as $f) { $c = order_decode(@file_get_contents($f)); if (is_array($c)) $l[] = $c; }
    usort($l, function ($a, $b) { return strcmp($b['created'], $a['created']); });
    return $l;
}
function campaign_create($seg, $days, $subject, $body) {
    $rcpt = []; foreach (segment_list($seg, $days) as $x) $rcpt[] = ['email' => $x['email'], 'x' => $x];
    $c = ['id' => date('ymdHis') . bin2hex(random_bytes(3)), 'created' => date('Y-m-d H:i:s'), 'seg' => $seg, 'days' => $days,
          'subject' => $subject, 'body' => $body, 'rcpt' => $rcpt, 'pos' => 0, 'sent' => 0, 'fail' => [], 'done' => !$rcpt];
    campaign_save($c);
    return $c;
}
/** Отправить следующую порцию → кампания */
function campaign_step($id, $batch = 15) {
    $c = campaign_load($id); if (!$c || $c['done']) return $c;
    @set_time_limit(120);
    $svc = $c['seg'] === 'bonus'; $unsub = unsub_list();
    for ($k = 0; $k < $batch && $c['pos'] < count($c['rcpt']); $k++) {
        $r = $c['rcpt'][$c['pos']++];
        if (isset($unsub[$r['email']])) continue;                      // успел отписаться
        $err = send_mail($r['email'], mail_fill($c['subject'], $r['x']), mail_fill($c['body'], $r['x']) . mail_footer($r['email'], $svc), mail_headers_unsub($r['email']));
        if ($err === '') $c['sent']++; else $c['fail'][] = [$r['email'], $err];
    }
    if ($c['pos'] >= count($c['rcpt'])) { $c['done'] = true; $c['finished'] = date('Y-m-d H:i:s'); }
    campaign_save($c);
    return $c;
}

// ===== Автонапоминание: медяки сгорят через 14 дней =====
const BONUS_REMIND_DAYS = 14;
function bonus_remind_run() {
    $f = data_dir() . '/bonus_remind.php';
    $st = order_decode(@file_get_contents($f)); if (!is_array($st)) $st = [];
    if (($st['day'] ?? '') === date('Y-m-d')) return 0;
    $st['day'] = date('Y-m-d'); @file_put_contents($f, order_encode($st), LOCK_EX);
    $unsub = unsub_list(); $n = 0; $lim = time() + BONUS_REMIND_DAYS * 86400;
    foreach (glob(data_dir() . '/user_*.php') ?: [] as $uf) {
        $u = order_decode(@file_get_contents($uf)); if (!is_array($u) || empty($u['email']) || isset($unsub[$u['email']])) continue;
        $due = 0; $exp = 0;
        foreach (cb_lots($u) as $l) if ($l['exp'] <= $lim && empty($l['rem'])) { $due += (int)$l['a']; $exp = $exp ? min($exp, $l['exp']) : $l['exp']; }
        if ($due <= 0) continue;
        $x = ['name' => $u['name'] ?? '', 'bonus' => cb_balance($u), 'soon' => ['a' => $due, 'exp' => $exp]];
        $body = mail_text('bonus_expire', $x);
        if (send_mail($u['email'], 'Медяки скоро сгорят — ' . rub($due), $body . mail_footer($u['email'], true), mail_headers_unsub($u['email'])) === '') {
            user_update($u['email'], function ($u) use ($lim) { foreach ($u['cb'] as &$l) if ($l['exp'] <= $lim) $l['rem'] = 1; unset($l); return $u; });
            $n++;
        }
    }
    // скидка от друга (ДРУГ) сгорит через 7 дней — одно письмо
    foreach (glob(data_dir() . '/user_*.php') ?: [] as $uf) {
        $u = order_decode(@file_get_contents($uf)); if (!is_array($u) || empty($u['email']) || !empty($u['ref_rem'])) continue;
        $till = ref_until($u); if (!$till || $till > time() + 7 * 86400) continue;
        $x = ['name' => $u['name'] ?? '', 'date' => $till, 'min' => ref_min()];
        $body = mail_text('friend_expire', $x);
        if (send_mail($u['email'], 'Скидка 20% от друга скоро сгорит', $body . mail_footer($u['email'], true), mail_headers_unsub($u['email'])) === '') {
            user_update($u['email'], function ($u) { $u['ref_rem'] = date('Y-m-d H:i:s'); return $u; }); $n++;
        }
    }
    return $n;
}

// ===== Резервные копии базы (клиенты, заказы, медяки, рассылки) =====
const BACKUP_KEEP = 14;                                       // сколько последних копий хранить
function backup_dir() { $d = data_dir() . '/backup'; if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }
function backup_list() {
    $l = glob(backup_dir() . '/backup_*.{zip,tar.gz}', GLOB_BRACE) ?: [];
    rsort($l); return $l;
}
/** Сделать копию сейчас → [ok, путь|ошибка] */
function backup_make() {
    @set_time_limit(120);
    $skip = '/^(otp|otpip|passf|pkc|tg)_/';                     // временное: коды входа, счётчики попыток
    $files = [];
    foreach (glob(data_dir() . '/*.php') ?: [] as $f) if (!preg_match($skip, basename($f))) $files[] = $f;
    $name = 'backup_' . date('Y-m-d_His') . '_' . bin2hex(random_bytes(4));
    if (class_exists('ZipArchive')) {
        $path = backup_dir() . '/' . $name . '.zip'; $z = new ZipArchive();
        if ($z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return [false, 'не удалось создать архив'];
        foreach ($files as $f) $z->addFile($f, 'data/' . basename($f));
        $z->addFromString('README.txt', "Резервная копия базы Малевал онлайн от " . date('d.m.Y H:i') . ".\nВосстановление: распакуйте папку data поверх photo/data на хостинге.\nФото к заказам в копию не входят.\n");
        $z->close();
    } elseif (class_exists('PharData')) {
        $tar = backup_dir() . '/' . $name . '.tar';
        try { $p = new PharData($tar); foreach ($files as $f) $p->addFile($f, 'data/' . basename($f)); $p->compress(Phar::GZ); unset($p); @unlink($tar); }
        catch (Exception $e) { return [false, 'архив: ' . $e->getMessage()]; }
        $path = $tar . '.gz';
    } else return [false, 'на хостинге нет ZipArchive и PharData'];
    $l = backup_list();
    foreach (array_slice($l, BACKUP_KEEP) as $old) @unlink($old);
    return [true, $path];
}
/** Раз в сутки — автоматически */
function backup_daily() {
    $l = backup_list();
    if ($l && filemtime($l[0]) > time() - 86400) return;
    $lock = @fopen(backup_dir() . '/.lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    list($ok, $r) = backup_make();
    if (!$ok) notify('Резервная копия не создана', '⚠️ Резервная копия базы не создана: ' . h($r));
    flock($lock, LOCK_UN); fclose($lock);
}

// ===== Брошенные заказы: фото загружены, но не оплачены =====
const ABANDON_AFTER = 7200;          // через 2 часа после оформления
const ABANDON_UNTIL = 259200;        // не позже 3 суток
function abandoned_run() {
    $f = data_dir() . '/abandon_run.php';
    $st = order_decode(@file_get_contents($f)); if (!is_array($st)) $st = [];
    if (time() - (int)($st['at'] ?? 0) < 1200) return 0;      // проверяем не чаще раза в 20 минут
    @file_put_contents($f, order_encode(['at' => time()]), LOCK_EX);
    $unsub = unsub_list(); $n = 0; $now = time();
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $of) {
        $o = order_decode(@file_get_contents($of));
        if (!is_array($o) || !empty($o['paid']) || !empty($o['cancelled']) || !empty($o['abandon_mail']) || empty($o['email'])) continue;
        $age = $now - strtotime($o['created']);
        if ($age < ABANDON_AFTER || $age > ABANDON_UNTIL || (int)$o['received'] < (int)$o['sheets'] || (int)$o['sum'] <= 0) continue;
        if (isset($unsub[email_norm($o['email'])])) continue;
        if (paid_after($o)) continue;                          // клиент уже оформил и оплатил новый заказ
        $o = order_update($o['order'], function ($x) { if (empty($x['abandon_mail'])) $x['abandon_mail'] = date('Y-m-d H:i:s'); else $x['_skip'] = 1; return $x; });
        if (!$o || !empty($o['_skip'])) continue;
        $cl = order_is_clothes($o);
        $body = mail_text('abandon', ['name' => $o['name'], 'num' => $o['order'], 'fmt' => $o['fmtName'], 'qty' => $o['photos'] . ' ' . ($cl ? 'шт.' : 'фото'), 'sum' => $o['sum'], 'link' => track_url($o['order'])]);
        if (send_mail($o['email'], 'Ваши фото ждут — заказ № ' . $o['order'], $body . mail_footer($o['email'], true), mail_headers_unsub($o['email'])) === '') $n++;
    }
    return $n;
}
/** Есть ли у клиента оплаченный заказ, оформленный позже этого */
function paid_after($o) {
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) {
        $x = order_decode(@file_get_contents($f));
        if (is_array($x) && !empty($x['paid']) && email_norm($x['email'] ?? '') === email_norm($o['email']) && strcmp($x['created'], $o['created']) > 0) return true;
    }
    return false;
}

// ===== «Почему не заказали»: письмо зарегистрированным без заказа + сбор причин =====
const NOORDER_AFTER = 72000;          // письмо через 20 ч после регистрации
const NOORDER_UNTIL = 2592000;        // не позже 30 суток после регистрации
const NOORDER_MAX   = 25;             // не больше писем за один проход
const WHY_REASONS = [
    'price'    => 'Дорого',
    'howto'    => 'Не разобрался, как заказать',
    'trust'    => 'Не уверен в качестве',
    'delivery' => 'Не устроили доставка или сроки',
    'later'    => 'Пока просто не собрался',
    'changed'  => 'Передумал, уже не нужно',
    'other'    => 'Другая причина',
];
function why_sig($email) { return substr(hash_hmac('sha256', 'why:' . email_norm($email), AUTH_SECRET), 0, 20); }
function why_url($email) { return SITE_URL . 'why.php?e=' . rawurlencode(b64u(email_norm($email))) . '&s=' . why_sig($email); }
function why_check($email, $sig) { $email = email_norm((string)$email); return $email !== '' && hash_equals(why_sig($email), (string)$sig); }
function why_file() { return data_dir() . '/whyreasons.php'; }
function why_data() { $d = order_decode(@file_get_contents(why_file())); return is_array($d) ? ($d + ['by' => [], 'log' => []]) : ['by' => [], 'log' => []]; }
function why_log($email, $code, $text = '') {
    $email = email_norm($email); if (!isset(WHY_REASONS[$code]) || $email === '') return false;
    $text = mb_substr(trim((string)$text), 0, 500);
    $lock = @fopen(why_file() . '.lock', 'c'); if ($lock) flock($lock, LOCK_EX);
    $d = why_data(); $row = ['e' => $email, 'code' => $code, 'text' => $text, 'at' => date('Y-m-d H:i:s')];
    $d['by'][email_key($email)] = $row;                       // одна актуальная причина на клиента — счётчики не задваиваются
    array_unshift($d['log'], $row); $d['log'] = array_slice($d['log'], 0, 500);
    @file_put_contents(why_file(), order_encode($d), LOCK_EX);
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    if (is_file(user_file($email))) user_update($email, function ($u) use ($code, $text) { $u['why_reason'] = $code; $u['why_text'] = $text; $u['why_at'] = date('Y-m-d H:i:s'); return $u; });
    return true;
}
function why_counts() { $c = []; foreach (why_data()['by'] as $r) $c[$r['code']] = ($c[$r['code']] ?? 0) + 1; arsort($c); return $c; }
/** Сколько писем «почему не заказали» отправлено всего (по пометкам в кабинетах) */
function why_sent_count() { $n = 0; foreach (glob(data_dir() . '/user_*.php') ?: [] as $uf) { $u = order_decode(@file_get_contents($uf)); if (is_array($u) && !empty($u['why_mail'])) $n++; } return $n; }

/** Автописьмо: зарегистрировался, но за сутки не оформил заказ */
function noorder_run() {
    $f = data_dir() . '/noorder_run.php';
    $st = order_decode(@file_get_contents($f)); if (!is_array($st)) $st = [];
    if (time() - (int)($st['at'] ?? 0) < 1200) return 0;      // не чаще раза в 20 мин
    @file_put_contents($f, order_encode(['at' => time()]), LOCK_EX);
    $ordered = [];                                            // почты, у кого есть хоть один заказ
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $of) { $o = order_decode(@file_get_contents($of)); if (is_array($o) && !empty($o['email'])) $ordered[email_norm($o['email'])] = 1; }
    $unsub = unsub_list(); $now = time(); $n = 0;
    foreach (glob(data_dir() . '/user_*.php') ?: [] as $uf) {
        if ($n >= NOORDER_MAX) break;
        $u = order_decode(@file_get_contents($uf));
        if (!is_array($u) || empty($u['email']) || !empty($u['why_mail'])) continue;
        $em = email_norm($u['email']);
        if (isset($unsub[$em]) || isset($ordered[$em])) continue;
        $reg = strtotime((string)($u['registered'] ?? $u['created'] ?? '')); if (!$reg) continue;
        $age = $now - $reg; if ($age < NOORDER_AFTER || $age > NOORDER_UNTIL) continue;
        user_update($em, function ($u) { $u['why_mail'] = date('Y-m-d H:i:s'); return $u; });   // помечаем до отправки — не долбим повторно
        $body = mail_text('noorder', ['name' => $u['name'] ?? '', 'link' => why_url($em)]);
        if (send_mail($em, 'Что вас остановило? 📸', $body . mail_footer($em, true), mail_headers_unsub($em)) === '') $n++;
    }
    return $n;
}
