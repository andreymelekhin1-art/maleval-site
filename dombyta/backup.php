<?php
/* ================== НАСТРОЙКИ ==================
   Скопируй СЮДА те же 4 значения, что в api.php
   (DB_HOST, DB_NAME, DB_USER, DB_PASS) и тот же TOKEN.
   Файл делает ежедневную резервную копию базы в папку /backups.
================================================= */
$DB_HOST = '127.0.0.1';              // как в api.php
$DB_NAME = 'u3604889_dombyta';       // как в api.php
$DB_USER = 'u3604889_dombyta';       // как в api.php
$DB_PASS = 'Dombyta2588zx';          // пароль базы
$TOKEN   = 'mvl-dombyta-7Kq2Xp9fR4tB';   // тот же токен, что в index.html и api.php

$KEEP_DAYS = 60;                 // сколько дней хранить копии
$DIR = __DIR__ . '/backups';     // папка с копиями
/* =============================================== */

header('Content-Type: application/json; charset=utf-8');

$token = isset($_GET['token']) ? $_GET['token'] : (isset($_POST['token']) ? $_POST['token'] : '');
if ($token !== $TOKEN) {
  http_response_code(403);
  echo json_encode(array('error' => 'forbidden'));
  exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : (isset($_POST['action']) ? $_POST['action'] : 'snapshot');

/* папка для копий + запрет прямого доступа из интернета */
if (!is_dir($DIR)) {
  @mkdir($DIR, 0755, true);
  @file_put_contents($DIR . '/.htaccess', "Require all denied\nDeny from all\n");
}

try {
  $pdo = new PDO(
    "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
    $DB_USER, $DB_PASS,
    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION)
  );
} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(array('error' => 'db'));
  exit;
}

/* --- сделать копию (вызывается по cron и из приложения раз в день) --- */
if ($action === 'snapshot') {
  $rows = $pdo->query("SELECT k, v FROM store")->fetchAll(PDO::FETCH_KEY_PAIR);
  if (!$rows) $rows = array();
  $date = date('Y-m-d');
  $file = 'backup-' . $date . '.json';
  $json = json_encode(array('date' => $date, 'data' => $rows), JSON_UNESCAPED_UNICODE);
  $ok = @file_put_contents($DIR . '/' . $file, $json);
  if ($ok === false) {
    http_response_code(500);
    echo json_encode(array('error' => 'write', 'dir' => $DIR));
    exit;
  }
  /* удалить копии старше KEEP_DAYS */
  foreach (glob($DIR . '/backup-*.json') as $f) {
    if (filemtime($f) < time() - $KEEP_DAYS * 86400) @unlink($f);
  }
  echo json_encode(array('ok' => true, 'file' => $file, 'keys' => count($rows), 'bytes' => strlen($json)));
  exit;
}

/* --- список копий --- */
if ($action === 'list') {
  $out = array();
  foreach (glob($DIR . '/backup-*.json') as $f) {
    $out[] = array('file' => basename($f), 'size' => filesize($f), 'time' => filemtime($f));
  }
  echo json_encode(array('ok' => true, 'backups' => $out));
  exit;
}

/* --- скачать конкретную копию (для восстановления), ?date=ГГГГ-ММ-ДД --- */
if ($action === 'get') {
  $date = isset($_GET['date']) ? preg_replace('/[^0-9\-]/', '', $_GET['date']) : '';
  $f = $DIR . '/backup-' . $date . '.json';
  if ($date === '' || !is_file($f)) {
    http_response_code(404);
    echo json_encode(array('error' => 'notfound'));
    exit;
  }
  echo file_get_contents($f);
  exit;
}

http_response_code(400);
echo json_encode(array('error' => 'bad action'));
