<?php
/**
 * Отслеживание заказа клиентом в Telegram-боте.
 * Клиент открывает бота по ссылке из письма (t.me/<bot>?start=<номер>-<подпись>),
 * бот показывает статус и кнопку «Обновить». При смене статуса бот присылает сообщение.
 * Общие функции (используются и вебхуком tg_bot.php, и pay_notify/admin для пушей).
 */

/** Секрет вебхука — чтобы принимать апдейты только от Telegram */
function tg_hook_secret() { return substr(hash_hmac('sha256', 'tg-webhook', AUTH_SECRET), 0, 24); }

/** Юзернейм бота (getMe, кэш в файле data) */
function tg_bot_username() {
    $f = data_dir() . '/tg_bot_user.php';
    $c = @file_get_contents($f);
    if ($c !== false) { $c = trim(str_replace(ORDER_GUARD, '', $c)); if ($c !== '') return $c; }
    if (!function_exists('tg_call')) return '';
    list($ok, $j) = tg_call('getMe', []);
    $u = $ok && !empty($j['result']['username']) ? (string)$j['result']['username'] : '';
    if ($u !== '') @file_put_contents($f, ORDER_GUARD . $u, LOCK_EX);
    return $u;
}

/** Ссылка для клиента: открыть бота по заказу (fallback — веб-трекинг) */
function tg_track_link($num) {
    $u = tg_bot_username();
    return $u !== '' ? 'https://t.me/' . $u . '?start=' . $num . '-' . track_sig($num) : track_url($num);
}

/** Проверка токена заказа <номер>-<подпись>; вернёт номер либо null */
function tg_parse_code($code) {
    if (!preg_match('/^(\d{3,10})-([a-f0-9]{16})$/', (string)$code, $m)) return null;
    return hash_equals(track_sig($m[1]), $m[2]) ? $m[1] : null;
}

/** Текст статусной карточки для бота (HTML) */
function tg_status_text($o) {
    $s = order_status_public($o);
    $cur = (int)$s['stage']; $lines = [];
    foreach ($s['steps'] as $i => $name) {
        $mark = $i < $cur ? '✅' : ($i === $cur ? '🔸' : '▫️');
        $lines[] = $mark . ' ' . $name;
    }
    $pub = order_public($o);
    $t = 'Заказ № ' . $o['order'] . "\n" . htmlspecialchars($pub['what'])
        . "\n\nСтатус: <b>" . htmlspecialchars($s['text']) . "</b>\n\n" . implode("\n", $lines);
    if (!empty($s['note'])) $t .= "\n\n" . htmlspecialchars($s['note']);
    if ($pub['delivery'] === 'pickup') $t .= "\n\n📍 Самовывоз: Москва, Клинская 6 · пн–пт 11–20";
    elseif (!empty($pub['posting'])) $t .= "\n\n📦 Ozon, отправление " . htmlspecialchars($pub['posting']);
    $t .= "\n\n⏱ обновлено в " . date('H:i');
    return $t;
}

/** Инлайн-кнопка «Обновить статус» */
function tg_status_kb($num) {
    return ['inline_keyboard' => [[['text' => '🔄 Обновить статус', 'callback_data' => 's:' . $num . '-' . track_sig($num)]]]];
}

/** Карта «chat_id клиента → номер заказа» (для пересылки сообщений клиента менеджеру) */
function tg_clients_file() { return data_dir() . '/tg_clients.php'; }
function tg_clients_load() {
    $raw = @file_get_contents(tg_clients_file()); if ($raw === false) return [];
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $j = json_decode($raw, true); return is_array($j) ? $j : [];
}
function tg_client_set($chat, $num) {
    $m = tg_clients_load(); $m[(string)$chat] = (string)$num;
    if (count($m) > 5000) $m = array_slice($m, -4000, null, true);   // не разрастаться без предела
    @file_put_contents(tg_clients_file(), ORDER_GUARD . json_encode($m, JSON_UNESCAPED_UNICODE), LOCK_EX);
}
function tg_client_order($chat) { $m = tg_clients_load(); return (string)($m[(string)$chat] ?? ''); }

/* --- отметка «этот чат уже запускал бота» — чтобы /start срабатывал один раз --- */
function tg_started_file() { return data_dir() . '/tg_started.php'; }
function tg_started_load() {
    $raw = @file_get_contents(tg_started_file()); if ($raw === false) return [];
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $j = json_decode($raw, true); return is_array($j) ? $j : [];
}
function tg_is_started($chat) { $m = tg_started_load(); return isset($m[(string)$chat]); }
function tg_mark_started($chat) {
    $m = tg_started_load(); if (isset($m[(string)$chat])) return;
    $m[(string)$chat] = date('Y-m-d H:i:s');
    if (count($m) > 10000) $m = array_slice($m, -8000, null, true);
    @file_put_contents(tg_started_file(), ORDER_GUARD . json_encode($m, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** Статус клиенту: шлём новое сообщение и удаляем прошлое — в чате всегда одно актуальное (безопасно). */
function order_tg_push($o, $prefix = '') {
    try {
        $num = $o['order'] ?? null; if ($num === null) return;
        if (function_exists('order_load')) { $f = order_load($num); if ($f) $o = $f; }   // свежий заказ: tg_client, tg_status_mid, статус
        if (empty($o['tg_client']) || !function_exists('tg_call')) return;
        $txt = ($prefix !== '' ? '<b>' . htmlspecialchars($prefix) . "</b>\n\n" : '') . tg_status_text($o);
        $oldmid = isset($o['tg_status_mid']) ? $o['tg_status_mid'] : null;
        list($ok, $r) = tg_call('sendMessage', ['chat_id' => $o['tg_client'], 'text' => $txt, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
        if ($ok && is_array($r) && !empty($r['result']['message_id'])) {
            $newmid = $r['result']['message_id'];
            if (function_exists('order_update')) order_update($num, function ($x) use ($newmid) { $x['tg_status_mid'] = $newmid; return $x; });
            if ($oldmid) tg_call('deleteMessage', ['chat_id' => $o['tg_client'], 'message_id' => $oldmid]);   // убрать прошлое статус-сообщение
        }
    } catch (Throwable $e) { /* пуш не критичен */ }
}
