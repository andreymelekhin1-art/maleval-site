<?php
// Миниатюра фото заказа для личного кабинета. Доступ только владельцу (по подписанной куке).
require __DIR__ . '/lib.php';

$num = preg_replace('/\D/', '', (string)($_GET['o'] ?? ''));
$i   = (int)($_GET['i'] ?? 0);
if ($num === '' || $i < 1) { http_response_code(404); exit; }

$account = auth_user();
if (!$account) { http_response_code(403); exit; }

$o = order_load($num);
if (!$o || email_norm($o['email'] ?? '') !== email_norm($account)) { http_response_code(403); exit; }

$list = prev_list($num);
if (!isset($list[$i])) { http_response_code(404); exit; }

header('Content-Type: image/jpeg');
header('Cache-Control: private, max-age=86400');
file_output($list[$i]);
