<?php
/**
 * Статусы заказов для клиента: «Мои заказы» в кабинете и ссылка для отслеживания без входа.
 * Для доставки Ozon статус отправления берётся из Ozon (не чаще раза в 30 минут на заказ).
 */

function track_sig($num) { return substr(hash_hmac('sha256', 'track:' . $num, AUTH_SECRET), 0, 16); }
function track_url($num) { return SITE_URL . '?track=' . $num . '-' . track_sig($num); }

/** Обновить статус отправления Ozon (кэш 30 минут) */
function posting_no($p) { return is_array($p) ? (string)($p['posting_number'] ?? '') : (string)$p; }
function order_ozon_refresh($o) {
    if (empty($o['ozon_postings']) || !function_exists('ozon_on') || !ozon_on()) return $o;
    if (!empty($o['ozon_checked']) && time() - (int)$o['ozon_checked'] < 1800) return $o;
    if (in_array($o['ozon_status'] ?? '', ['delivered', 'cancelled'], true)) return $o;
    list($ok, $j) = ozon_call('/v3/posting/fbs/get', ['posting_number' => posting_no($o['ozon_postings'][0])]);
    $upd = ['ozon_checked' => time()];
    if ($ok && !empty($j['result'])) { $upd['ozon_status'] = (string)($j['result']['status'] ?? ''); $upd['ozon_sub'] = (string)($j['result']['substatus'] ?? ''); }
    $r = order_update($o['order'], function ($x) use ($upd) { return array_merge($x, $upd); });
    return $r ?: array_merge($o, $upd);
}

/** Этапы и текущий статус заказа для клиента */
function order_status_public($o) {
    $ozon = ($o['delivery'] ?? '') === 'ozon';
    if ($ozon) $o = order_ozon_refresh($o);
    if (!empty($o['cancelled'])) return ['stage' => -1, 'text' => 'Заказ отменён', 'steps' => ['Оплачен'], 'note' => 'Если это ошибка — напишите нам.', 'done' => false];
    if (!empty($o['refunded'])) return ['stage' => -1, 'text' => 'Возврат оформлен', 'steps' => ['Оплачен'], 'note' => 'Деньги вернутся на карту в течение 1–5 рабочих дней (в отдельных случаях до 30).', 'done' => false];
    $paid = !empty($o['paid']);
    $st = $o['ozon_status'] ?? ''; $sub = $o['ozon_sub'] ?? '';
    if ($ozon) {
        $steps = ['Оплачен', 'Печатаем', 'Передан в Ozon', 'В пути', 'В пункте выдачи', 'Получен'];
        $i = 0; $text = 'Ожидает оплаты'; $note = '';
        if ($paid) { $i = !empty($o['printing']) ? 1 : 0; $text = $i ? 'Печатаем' : 'Оплачен, скоро начнём печать'; }
        if (!empty($o['ozon_order'])) { $i = 2; $text = 'Собираем и передаём в Ozon'; }
        if (in_array($st, ['awaiting_deliver'], true)) { $i = 2; $text = 'Передаём в Ozon'; }
        if (in_array($st, ['driver_pickup', 'sent_by_seller', 'delivering'], true)) { $i = 3; $text = 'В пути'; }
        if (in_array($sub, ['posting_on_way_to_city'], true)) { $i = 3; $text = 'В пути в ваш город'; }
        if (in_array($sub, ['posting_on_way_to_pickup_point'], true)) { $i = 3; $text = 'В пути в пункт выдачи'; }
        if ($sub === 'posting_in_pickup_point') { $i = 4; $text = 'Ждёт вас в пункте выдачи'; $note = 'Заберите заказ поскорее — срок хранения в пункте выдачи ограничен.'; }
        if (in_array($st, ['delivered'], true) || in_array($sub, ['posting_received', 'posting_delivered'], true)) { $i = 5; $text = 'Получен'; }
        if (in_array($st, ['arbitration', 'client_arbitration'], true)) $note = 'Уточняем доставку с Ozon — мы на связи.';
        if ($st === 'cancelled' || $sub === 'posting_canceled') return ['stage' => -1, 'text' => 'Доставка отменена', 'steps' => $steps, 'note' => 'Свяжитесь с нами — разберёмся.', 'done' => false];
        if (!$paid) $i = -1;
    } else {
        $steps = ['Оплачен', 'Печатаем', 'Готов к выдаче', 'Выдан'];
        $i = -1; $text = 'Ожидает оплаты'; $note = '';
        if ($paid) { $i = !empty($o['printing']) ? 1 : 0; $text = $i ? 'Печатаем' : 'Оплачен, скоро начнём печать'; }
        if (!empty($o['ready'])) { $i = 2; $text = 'Готов — можно забирать'; $note = 'Москва, Клинская, 6 · пн–пт 11–20. Назовите номер заказа.'; }
        if (!empty($o['issued'])) { $i = 3; $text = 'Выдан'; $note = ''; }
    }
    return ['stage' => $i, 'text' => $text, 'steps' => $steps, 'note' => $note, 'done' => $i === count($steps) - 1];
}

/** Публичная карточка заказа (без телефона и почты) */
function order_public($o) {
    $s = order_status_public($o);
    return [
        'order' => $o['order'], 'date' => date('d.m.Y', strtotime($o['created'])),
        'what' => $o['fmtName'] . ' · ' . (int)$o['photos'] . (order_is_clothes($o) ? ' шт.' : ' фото'), 'sum' => (int)($o['total'] ?? $o['sum']),
        'delivery' => ($o['delivery'] ?? '') === 'ozon' ? 'ozon' : 'pickup',
        'point' => ($o['delivery'] ?? '') === 'ozon' ? trim((string)($o['ozon_pvz'] ?? '')) : 'Москва, Клинская, 6',
        'posting' => !empty($o['ozon_postings']) ? posting_no($o['ozon_postings'][0]) : '',
        'status' => $s, 'track' => track_url($o['order']), 'paid' => !empty($o['paid']), 'cancelled' => !empty($o['cancelled']), 'refunded' => !empty($o['refunded']),
        'canPay' => empty($o['paid']) && empty($o['cancelled']) && (int)$o['received'] >= (int)$o['sheets'] && (int)$o['sum'] > 0 && payments_on(), 'toPay' => (int)$o['sum'],
        'prev' => count(prev_list($o['order'])),   // сколько превью фото есть у заказа — для миниатюр в кабинете
    ];
}
/** Заказы клиента по почте — новые первыми */
function orders_of($email, $limit = 20) {
    $l = [];
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) {
        $o = order_decode(@file_get_contents($f));
        if (is_array($o) && email_norm($o['email'] ?? '') === $email && (!empty($o['paid']) || (!empty($o['announced']) && strtotime($o['created']) > time() - 3 * 86400))) $l[] = $o;
    }
    usort($l, function ($a, $b) { return strcmp($b['created'], $a['created']); });
    return array_slice($l, 0, $limit);
}

/** Письмо клиенту о смене статуса (со ссылкой для отслеживания) */
function order_mail_client($o, $subject, $line) {
    if (empty($o['email'])) return;
    $tg = function_exists('tg_track_link') ? "\nОтслеживать в Telegram: " . tg_track_link($o['order']) : '';
    send_mail($o['email'], $subject . ': № ' . $o['order'],
        "Здравствуйте" . (!empty($o['name']) ? ', ' . explode(' ', trim($o['name']))[0] : '') . "!\n\n{$line}\n\nСтатус заказа: " . track_url($o['order']) . $tg
        . "\n\nМалевал онлайн\nМосква, Клинская, 6 · пн–пт 11–20\nhttps://maleval.ru/photo/");
}
