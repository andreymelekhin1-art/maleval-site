<?php
/* ================== НАСТРОЙКИ ==================
   Заполни данные своей базы MySQL (из панели REG.RU) и
   придумай секретный токен — такой же пропиши в index.html
   в строке:  const SYNC={url:'api.php', token:'...', on:true};
================================================= */
$DB_HOST = '127.0.0.1';              // адрес сервера базы
$DB_NAME = 'u3604889_dombyta';       // имя базы
$DB_USER = 'u3604889_dombyta';       // пользователь базы
$DB_PASS = 'Dombyta2588zx';          // пароль базы
$TOKEN   = 'mvl-dombyta-7Kq2Xp9fR4tB';   // тот же токен, что в index.html
/* =============================================== */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

$raw = file_get_contents('php://input');
$in  = json_decode($raw, true);
if (!is_array($in)) $in = array();

$token = isset($_GET['token']) ? $_GET['token'] : (isset($in['token']) ? $in['token'] : '');
if ($token !== $TOKEN) {
  http_response_code(403);
  echo json_encode(array('error' => 'forbidden'));
  exit;
}

try {
  $pdo = new PDO(
    "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
    $DB_USER, $DB_PASS,
    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION)
  );
  $pdo->exec("CREATE TABLE IF NOT EXISTS store (
    k VARCHAR(191) PRIMARY KEY,
    v LONGTEXT,
    updated BIGINT
  ) DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(array('error' => 'db'));
  exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : (isset($in['action']) ? $in['action'] : '');

if ($action === 'getall') {
  $rows = $pdo->query("SELECT k, v FROM store")->fetchAll(PDO::FETCH_KEY_PAIR);
  echo json_encode(array('data' => $rows ? $rows : new stdClass()));
  exit;
}

if ($action === 'set') {
  $k = isset($in['key']) ? $in['key'] : '';
  $v = isset($in['value']) ? $in['value'] : '';
  if ($k === '') { echo json_encode(array('error' => 'nokey')); exit; }
  $st = $pdo->prepare("REPLACE INTO store (k, v, updated) VALUES (?, ?, ?)");
  $st->execute(array($k, $v, round(microtime(true) * 1000)));
  echo json_encode(array('ok' => true));
  exit;
}

if ($action === 'del') {
  $k = isset($in['key']) ? $in['key'] : '';
  if ($k !== '') {
    $pdo->prepare("DELETE FROM store WHERE k = ?")->execute(array($k));
  }
  echo json_encode(array('ok' => true));
  exit;
}

echo json_encode(array('error' => 'unknown action'));
