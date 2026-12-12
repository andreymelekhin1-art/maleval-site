<?php
/**
 * Уведомления об оплате от Продамуса.
 * Адрес этого файла (https://maleval.ru/photo/pay_notify.php) нужно указать
 * в личном кабинете Продамуса как «URL для уведомлений».
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';

function done($code, $text) { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); echo $text; exit; }

// Логируем КАЖДЫЙ вызов — чтобы видеть, доходит ли вебхук и почему отклонён
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$ip     = $_SERVER['REMOTE_ADDR'] ?? '';
$sign   = $_SERVER['HTTP_SIGN'] ?? ($_POST['signature'] ?? ($_POST['sign'] ?? ''));   // подпись: заголовок Sign или поле
$data   = $_POST;
$log = function ($outcome, $extra = []) use ($method, $ip, $sign, $data) {
    pay_log([
        'ip'      => $ip,
        'method'  => $method,
        'has_sign' => $sign !== '',
        'order'   => preg_replace('/\D/', '', (string)($data['order_num'] ?? '')),
        'status'  => (string)($data['payment_status'] ?? ''),
        'sum'     => (string)($data['sum'] ?? ''),
        'fields'  => array_slice(array_keys($data), 0, 30),
        'outcome' => $outcome,
    ] + $extra);
};

if ($method !== 'POST') { $log('отклонён: не POST'); done(405, 'method not allowed'); }
if (!payments_on())     { $log('отклонён: платежи не настроены'); done(503, 'payments not configured'); }
if (!$data)             { $log('отклонён: пустой запрос'); done(400, 'empty'); }

if (!Hmac::verify($data, PRODAMUS_SECRET, $sign)) { $log('отклонён: подпись неверна'); done(400, 'signature incorrect'); }

$num    = preg_replace('/\D/', '', (string)($data['order_num'] ?? ''));
$status = strtolower((string)($data['payment_status'] ?? ''));
$sum    = (float)str_replace(',', '.', (string)($data['sum'] ?? '0'));
$pid    = (string)($data['order_id'] ?? '');

$o = $num !== '' ? order_load($num) : null;

if ($status !== 'success') { $log('ок, но статус не success: ' . $status); done(200, 'ok'); }
if (!$o)                   { $log('подпись ок, но заказ не найден на сайте'); }

$first = false;
if ($o) {
    $o = order_update($num, function ($x) use ($sum, $pid, &$first) {
        if (empty($x['paid'])) { $first = true; $x['paid'] = true; $x['paid_at'] = date('Y-m-d H:i:s'); $x['paid_sum'] = $sum; $x['prodamus_id'] = $pid; }
        return $x;
    });
    if ($first) user_on_paid($o, $sum);            // накопительная скидка и погашение промокода
    if ($first) order_mail_client($o, 'Заказ оплачен', mail_text('paid'));
    if ($first) order_tg_push($o, 'Оплата получена');   // пуш клиенту в бот (если привязан)
    announce_order($num);                          // если о заказе ещё не сообщали — сначала сам заказ и листы
}
if ($first || !$o) {                               // повторные уведомления не дублируем
    $o2 = $o ? order_load($num) : null;            // перечитываем — в announce_order записан message_id
    $edited = $o2 ? order_tg_paid($o2, rub($sum)) : false;   // меняем статус прямо в сообщении заказа
    $warn = ($o2 && abs($sum - (float)$o2['sum']) > 0.5) ? "\n⚠️ Сумма не совпадает: ожидалось " . h(rub($o2['sum'])) : '';
    if (!$edited || $warn !== '') {                // если отредактировать не вышло (или расхождение) — обычное уведомление
        $text = "✅ <b>Оплачен заказ № " . h($num) . "</b> — " . h(rub($sum)) . $warn;
        $text .= $o2 ? "\n👉 " . admin_url($num) : "\n⚠️ Заказ не найден на сайте — проверьте в кабинете Продамуса";
        notify('Оплачен заказ № ' . $num, $text);
    }
}

$log($o ? ($first ? 'оплата отмечена' : 'повтор (уже было оплачено)') : 'заказ не найден');
done(200, 'success');
