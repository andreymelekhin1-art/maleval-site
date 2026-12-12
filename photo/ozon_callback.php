<?php
/**
 * Возврат из Ozon после «Разрешить» в кабинете продавца: меняем code на токены.
 * Адрес этого файла указывается в приложении на dev.ozon.ru как Redirect URL.
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_name('mlv_admin');
session_start();

function back($msg) { header('Location: admin.php?ozon=1&msg=' . rawurlencode($msg)); exit; }

if (empty($_SESSION['ok'])) back('Сначала войдите в админку, затем нажмите «Подключить Ozon».');
$state = (string)($_GET['state'] ?? '');
if ($state === '' || empty($_SESSION['ozon_state']) || !hash_equals($_SESSION['ozon_state'], $state)) back('Ссылка устарела. Нажмите «Подключить Ozon» ещё раз.');
unset($_SESSION['ozon_state']);
if (!empty($_GET['error'])) back('Ozon не выдал доступ: ' . mb_substr((string)$_GET['error'], 0, 100));
$code = (string)($_GET['code'] ?? '');
if ($code === '') back('Ozon не передал код доступа.');

list($ok, $r) = ozon_token_request(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => ozon_redirect_uri()]);
if (!$ok) back('Не удалось получить токен: ' . $r);
$t = ozon_store_token($r);
back(empty($t['refresh_token']) ? 'Подключено, но Ozon не выдал refresh_token — доступ продержится только час.' : 'Ozon подключён ✓');
