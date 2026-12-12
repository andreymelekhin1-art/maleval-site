<?php
/**
 * Общие функции для send.php и pay_notify.php.
 */
require __DIR__ . '/config.php';
date_default_timezone_set('Europe/Moscow');

// Если mbstring не установлен — работаем через обычные строковые функции
if (!function_exists('mb_strlen')) { function mb_strlen($s, $e = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $a, $l = null, $e = null) { return $l === null ? substr((string)$s, $a) : substr((string)$s, $a, $l); } }

// формат => [название, цена глянец, цена сатин, листы по 2 шт. (поларойд)]
const FORMATS = [
    'a4'       => ['A4 (21×29,7 см)',        104, 104, false],
    'a5'       => ['A5 (14,8×21 см)',         72,  72, false],
    'p10x15'   => ['10×15 см',                14,  14, false],
    'polaroid' => ['Поларойд 7,5×10 см',      50, 50, true ],
    'strip'    => ['Стрип 5×15 см',            50,  50, false],   // цена за фото, в стрипе до 3 фото
    'instax'   => ['Инстакс мини 5×7,5 см',   40,  40, false],
    // 'docs'     => ['Фото на документы (лист 10×15)', 300, 300, false],   // раздел убран с сайта
];
const PAPERS = ['gloss' => 'Глянец', 'satin' => 'Сатин'];

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function rub($n) { return number_format((float)$n, 0, '', ' ') . ' ₽'; }
function payments_on() { return PRODAMUS_FORM !== '' && PRODAMUS_SECRET !== ''; }

/** Подпись Продамуса (официальный алгоритм: значения в строки, сортировка ключей, JSON, HMAC-SHA256) */
class Hmac {
    static function create($data, $key, $algo = 'sha256') {
        if (!in_array($algo, hash_algos())) return false;
        $data = (array)$data;
        array_walk_recursive($data, function (&$v) { $v = strval($v); });
        self::_sort($data);
        $data = json_encode($data, JSON_UNESCAPED_UNICODE);
        return hash_hmac($algo, $data, $key);
    }
    static function verify($data, $key, $sign, $algo = 'sha256') {
        $_sign = self::create($data, $key, $algo);
        return $_sign && $sign !== '' && hash_equals(strtolower($_sign), strtolower((string)$sign));
    }
    private static function _sort(&$data) {
        ksort($data, SORT_REGULAR);
        foreach ($data as &$arr) if (is_array($arr)) self::_sort($arr);
    }
}

/** Запрос к Телеграму. Возвращает [true, ответ] или [false, текст ошибки]. Сам ждёт при 429. */
function tg_call($method, $params) {
    for ($try = 1; $try <= 4; $try++) {
        $ch = curl_init('https://api.telegram.org/bot' . TG_TOKEN . '/' . $method);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $params, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        $res = curl_exec($ch); $err = curl_error($ch);
        if ($res === false) return [false, 'сервер не достучался до Телеграма: ' . $err];
        $j = json_decode($res, true);
        if (!empty($j['ok'])) return [true, $j];
        if (isset($j['error_code']) && (int)$j['error_code'] === 429 && $try < 4) {
            $wait = isset($j['parameters']['retry_after']) ? (int)$j['parameters']['retry_after'] : 3;
            sleep(max(1, min($wait, 25)));
            continue;
        }
        return [false, 'Телеграм: ' . (isset($j['description']) ? $j['description'] : 'ошибка')];
    }
    return [false, 'Телеграм: слишком много запросов, попробуйте позже'];
}

// ===== Уведомления: Телеграм + почта, с очередью на случай недоступности Телеграма =====
function queue_file() { return data_dir() . '/tg_queue.php'; }
function queue_load() { $q = order_decode(@file_get_contents(queue_file())); return is_array($q) ? $q : []; }
function queue_save($q) { @file_put_contents(queue_file(), order_encode(array_values($q)), LOCK_EX); }

function mail_notify($subject, $text) {
    if (NOTIFY_EMAIL === '') return false;
    $body = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    return send_mail(NOTIFY_EMAIL, $subject, $body) === '';      // через SMTP, если настроен (письма реже уходят в спам)
}

/** Уведомить сотрудников. Никогда не прерывает оформление заказа. */
function notify($subject, $text, $html = true) {
    mail_notify($subject, $text);
    $params = ['chat_id' => TG_CHAT, 'text' => $text, 'disable_web_page_preview' => 'true'];
    if ($html) $params['parse_mode'] = 'HTML';
    return tg_try(['p' => $params]);
}

/**
 * Сообщить о заказе (Телеграм + почта) — один раз, когда клиент дошёл до оплаты.
 * До этого заказ и файлы лежат на сервере, а уведомления не отправляются.
 */
function announce_order($num) {
    $first = false;
    $o = order_update($num, function ($x) use (&$first) {
        if (empty($x['announced'])) { $first = true; $x['announced'] = date('Y-m-d H:i:s'); }
        return $x;
    });
    if (!$first || !$o) return false;
    @set_time_limit(0);
    if (!empty($o['announce'])) tg_announce_main($o);
    // листы для печати и фото клиента в Телеграм не шлём — всё лежит в карточке заказа в админке
    order_mail_photos($o);                // копия файлов заказа на производственную почту
    return true;
}

/** Убрать из тела строку о статусе оплаты — при смене статуса её показывает шапка */
function tg_base_clean($base) {
    $lines = array_filter(preg_split('/\n/', (string)$base), function ($l) {
        return mb_strpos($l, 'Ожидает оплаты') === false && mb_strpos($l, 'Онлайн-оплата не подключена') === false;
    });
    return rtrim(implode("\n", $lines));
}

/** Единый рендер карточки заказа: статус в шапке вычисляется из текущего состояния заказа (одно сообщение на весь жизненный цикл). */
function order_card_text($o) {
    $base = tg_base_clean((string)($o['tg_base'] ?? $o['announce'] ?? ('Заказ № ' . $o['order'])));
    if (!empty($o['refunded'])) {
        $head = "\xE2\x86\xA9\xEF\xB8\x8F <b>Заказ № {$o['order']} — ВОЗВРАТ</b> \xC2\xB7 " . rub((float)($o['refund_sum'] ?? $o['paid_sum'] ?? 0));
    } elseif (!empty($o['cancelled'])) {
        $head = "❌ <b>Заказ № {$o['order']} ОТМЕНЁН клиентом</b> · до оплаты";
    } elseif (!empty($o['paid'])) {
        $ps = (float)($o['paid_sum'] ?? $o['sum'] ?? 0);
        $sumText = (!empty($o['paid_bonus']) && $ps <= 0) ? 'медяками' : (rub($ps) . (!empty($o['paid_bonus']) ? ' медяками' : ''));
        $head = "✅ <b>Заказ № {$o['order']} ОПЛАЧЕН</b> · " . $sumText;
    } else {
        $head = "🟡 <b>Новый заказ № {$o['order']}</b> · ожидает оплаты";
    }
    return $head . "\n\n" . $base;
}

/** Главное сообщение о заказе — шлём напрямую и запоминаем message_id, чтобы потом отредактировать статус. */
function tg_announce_main($o) {
    $text = order_card_text($o);
    mail_notify('Новый заказ № ' . $o['order'], $text);
    if (!tg_is_down()) {
        list($ok, $j) = tg_call('sendMessage', ['chat_id' => TG_CHAT, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
        if ($ok) {
            @unlink(tg_down_file()); queue_flush(true);
            $mid = (int)($j['result']['message_id'] ?? 0);
            if ($mid) order_update($o['order'], function ($x) use ($mid) { $x['tg_msg_id'] = $mid; $x['tg_chat'] = TG_CHAT; $x['tg_base'] = $x['announce'] ?? ''; return $x; });
            reg_cleanup($o);
            return true;
        }
        @touch(tg_down_file());
    }
    tg_try(['main' => $o['order']]);   // не ушло сразу — пошлём из очереди, там запомним message_id и текущий статус
    return false;
}

/** Перерисовать карточку заказа в текущий статус (оплачен / возврат / отменён). true — если сообщение отредактировали. */
function order_tg_sync($o) {
    if (empty($o['tg_msg_id']) || empty($o['tg_chat'])) return false;
    list($ok) = tg_call('editMessageText', ['chat_id' => $o['tg_chat'], 'message_id' => (int)$o['tg_msg_id'], 'text' => order_card_text($o), 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
    return $ok;
}
function order_tg_paid($o, $sumText = '') { return order_tg_sync($o); }
function order_tg_refunded($o)            { return order_tg_sync($o); }
function order_tg_cancelled($o)           { return order_tg_sync($o); }

/** Удалить уведомление о регистрации клиента: когда он дошёл до заказа, почта уже в карточке заказа. */
function reg_cleanup($o) {
    $em = email_norm((string)($o['email'] ?? '')); if ($em === '' || !is_file(user_file($em))) return;
    $u = user_load($em); $mid = (int)($u['tg_reg_msg'] ?? 0); $chat = (string)($u['tg_reg_chat'] ?? '');
    if ($mid && $chat !== '') tg_call('deleteMessage', ['chat_id' => $chat, 'message_id' => $mid]);
    user_update($em, function ($x) { unset($x['tg_reg_msg'], $x['tg_reg_chat']); $x['tg_reg_skip'] = 1; return $x; });  // skip — если уведомление о регистрации ещё в очереди, не слать его
}
function reg_cleanup_num($num) { $o = order_load($num); if ($o) reg_cleanup($o); }

/** Текст уведомления о регистрации */
function reg_text($u, $em) {
    $h = function ($x) { return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
    return "🆕 <b>Новая регистрация на сайте</b>\n"
         . 'Имя: ' . $h(($u['name'] ?? '') !== '' ? $u['name'] : '—') . "\n"
         . 'Почта: ' . $h($em)
         . (!empty($u['orders']) ? "\nОплаченных заказов раньше: " . (int)$u['orders'] : '')
         . (!empty($u['ref_by']) ? "\n🤝 По приглашению: " . $h($u['ref_by']) : '');
}
/** Уведомить о регистрации и запомнить message_id — чтобы удалить, когда клиент оформит заказ. */
function reg_notify($em) {
    $em = email_norm($em); $u = user_load($em); if (!$u || !empty($u['tg_reg_skip'])) return;
    $text = reg_text($u, $em); mail_notify('Новая регистрация', $text);
    if (!tg_is_down()) {
        list($ok, $j) = tg_call('sendMessage', ['chat_id' => TG_CHAT, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
        if ($ok) {
            @unlink(tg_down_file()); queue_flush(true);
            $mid = (int)($j['result']['message_id'] ?? 0);
            if ($mid) user_update($em, function ($x) use ($mid) { $x['tg_reg_msg'] = $mid; $x['tg_reg_chat'] = TG_CHAT; return $x; });
            return;
        }
        @touch(tg_down_file());
    }
    tg_try(['reg' => $em]);
}

/** Ответить браузеру сразу и продолжить работу (отправку уведомлений) уже без клиента */
function respond_now($payload) {
    while (ob_get_level() > 0) ob_end_clean();
    ignore_user_abort(true);
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (!headers_sent()) { header('Content-Length: ' . strlen($body)); header('Connection: close'); }
    echo $body;
    @flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}

/** Отправить лист заказа файлом в Телеграм (без сжатия). При сбое — в очередь. */
function tg_sheet($num, $index, $total) {
    return tg_try(['doc' => [(string)$num, (int)$index, (int)$total]]);
}

function tg_down_file() { return data_dir() . '/tg_down'; }
function tg_is_down() { $d = tg_down_file(); return is_file($d) && filemtime($d) > time() - 120; } // после сбоя 2 минуты не пробуем

function tg_send_job($m) {
    if (isset($m['p'])) return tg_call('sendMessage', $m['p'])[0];
    if (isset($m['edit'])) return tg_call('editMessageText', $m['edit'])[0];
    if (isset($m['main'])) {                                   // карточка заказа из очереди — рисуем текущий статус и запоминаем message_id
        $o = order_load($m['main']); if (!$o) return true;
        list($ok, $j) = tg_call('sendMessage', ['chat_id' => TG_CHAT, 'text' => order_card_text($o), 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
        if ($ok) { $mid = (int)($j['result']['message_id'] ?? 0);
            if ($mid) order_update($m['main'], function ($x) use ($mid) { $x['tg_msg_id'] = $mid; $x['tg_chat'] = TG_CHAT; $x['tg_base'] = $x['announce'] ?? ''; return $x; });
            reg_cleanup_num($m['main']); }
        return $ok;
    }
    if (isset($m['reg'])) {                                    // уведомление о регистрации из очереди — если клиент ещё не заказал
        $em = email_norm($m['reg']); $u = user_load($em); if (!$u || !empty($u['tg_reg_skip'])) return true;
        list($ok, $j) = tg_call('sendMessage', ['chat_id' => TG_CHAT, 'text' => reg_text($u, $em), 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
        if ($ok) { $mid = (int)($j['result']['message_id'] ?? 0); if ($mid) user_update($em, function ($x) use ($mid) { $x['tg_reg_msg'] = $mid; $x['tg_reg_chat'] = TG_CHAT; return $x; }); }
        return $ok;
    }
    if (isset($m['photos'])) return tg_send_photos_job($m['photos']);
    list($num, $index, $total) = $m['doc'];
    $src = file_path($num, $index);
    if (!is_file($src)) return true;                       // файл уже удалён — отправлять нечего
    $tmp = tempnam(sys_get_temp_dir(), 'tg');
    $in = fopen($src, 'rb'); fseek($in, strlen(ORDER_GUARD)); $out = fopen($tmp, 'wb');
    stream_copy_to_stream($in, $out); fclose($in); fclose($out);
    $ext = file_ext($src); $o = order_load($num); $lbl = $o['files_meta'][$index] ?? '';
    $name = 'zakaz_' . $num . '_' . str_pad($index, 3, '0', STR_PAD_LEFT) . '.' . $ext;
    list($ok) = tg_call('sendDocument', [
        'chat_id' => TG_CHAT,
        'document' => new CURLFile($tmp, $ext === 'png' ? 'image/png' : 'image/jpeg', $name),
        'caption' => $lbl !== '' ? "Заказ № {$num} — {$index} из {$total}: {$lbl}" : "Заказ № {$num} — лист {$index} из {$total}",
        'disable_content_type_detection' => 'true',
    ]);
    @unlink($tmp);
    return $ok;
}

/** Отправить пачку исходных фото (≤10) альбомом; одиночное — обычным фото. Файлы — с guard, снимаем его во временный. */
function tg_send_photos_job($job) {
    list($num, $idxs, $capFirst) = $job;
    $tmps = []; $files = []; $media = [];
    foreach (array_values($idxs) as $j => $idx) {
        $src = prev_path($num, $idx);
        if (!is_file($src)) continue;
        $tmp = tempnam(sys_get_temp_dir(), 'tgp');
        $in = fopen($src, 'rb'); fseek($in, strlen(ORDER_GUARD)); $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out); fclose($in); fclose($out); $tmps[] = $tmp;
        $key = 'p' . $idx; $name = 'foto_' . $num . '_' . str_pad($idx, 3, '0', STR_PAD_LEFT) . '.jpg';
        $files[$key] = new CURLFile($tmp, 'image/jpeg', $name);
        $mm = ['type' => 'photo', 'media' => 'attach://' . $key];
        if ($j === 0 && $capFirst !== '') $mm['caption'] = $capFirst;
        $media[] = $mm;
    }
    if (!$media) return true;
    if (count($media) === 1) {
        $k = array_key_first($files);
        $p = ['chat_id' => TG_CHAT, 'photo' => $files[$k]];
        if ($capFirst !== '') $p['caption'] = $capFirst;
        list($ok) = tg_call('sendPhoto', $p);
    } else {
        list($ok) = tg_call('sendMediaGroup', ['chat_id' => TG_CHAT, 'media' => json_encode($media, JSON_UNESCAPED_UNICODE)] + $files);
    }
    foreach ($tmps as $t) @unlink($t);
    return $ok;
}

/** Разослать исходные фото заказа в Телеграм — альбомами по 10 */
function tg_send_previews($o) {
    $list = prev_list($o['order']); if (!$list) return;
    $idxs = array_keys($list); $total = count($idxs); $first = true;
    foreach (array_chunk($idxs, 10) as $chunk) {
        tg_try(['photos' => [$o['order'], $chunk, $first ? "🖼 Заказ № {$o['order']} — фото клиента ({$total} шт.)" : '']]);
        $first = false;
    }
}

function tg_try($job) {
    $ok = false;
    if (!tg_is_down()) {
        $ok = tg_send_job($job);
        if ($ok) { @unlink(tg_down_file()); queue_flush(true); } else @touch(tg_down_file());
    }
    if (!$ok) { $q = queue_load(); $job['t'] = time(); $job['tries'] = 1; $q[] = $job; queue_save(array_slice($q, -1000)); }
    return $ok;
}

/** Дослать то, что не ушло в Телеграм (не чаще раза в минуту, до 5 сообщений за раз) */
function queue_flush($now = false) {
    $q = queue_load(); if (!$q) return;
    $mark = data_dir() . '/tg_queue.last';
    if (!$now && is_file($mark) && filemtime($mark) > time() - 60) return;
    if (!$now && tg_is_down()) return;
    @touch($mark);
    $fp = fopen(data_dir() . '/tg_queue.lock', 'c');           // не отправлять одно и то же из двух запросов сразу
    if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) return;
    $q = queue_load(); $left = []; $sent = 0; $fail = false;
    foreach ($q as $m) {
        if ($fail || $sent >= 10) { $left[] = $m; continue; }
        if (tg_send_job($m)) { $sent++; continue; }
        $fail = true; @touch(tg_down_file());                     // Телеграм не отвечает — остальное позже
        $m['tries']++; if ($m['t'] > time() - 7 * 86400) $left[] = $m;
    }
    // за время отправки могли добавиться новые задания
    $new = array_slice(queue_load(), count($q));
    queue_save(array_merge($left, $new));
    flock($fp, LOCK_UN); fclose($fp);
}

// ===== Хранение заказов (папка data закрыта от посетителей через .htaccess) =====
function data_dir() {
    $d = __DIR__ . '/data';
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
        @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents($d . '/index.html', '');
    }
    return $d;
}
// Файлы заказов — .php с «exit» в начале: даже если открыть по ссылке, сервер ничего не покажет
const ORDER_GUARD = "<?php exit; ?>\n";
function order_file($num) { return data_dir() . '/order_' . preg_replace('/\D/', '', $num) . '.php'; }
function order_decode($raw) {
    $raw = (string)$raw;
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}
function order_encode($o) { return ORDER_GUARD . json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT); }
function order_load($num) {
    $f = order_file($num);
    if (!is_file($f)) return null;
    return order_decode(@file_get_contents($f));
}
function order_save($o) {
    return @file_put_contents(order_file($o['order']), order_encode($o), LOCK_EX) !== false;
}
/** Изменить заказ под блокировкой (чтобы параллельные запросы не затёрли счётчик) */
function order_update($num, $fn) {
    $f = order_file($num);
    $h = @fopen($f, 'c+'); if (!$h) return null;
    flock($h, LOCK_EX);
    $o = order_decode(stream_get_contents($h));
    if (!is_array($o)) { flock($h, LOCK_UN); fclose($h); return null; }
    $o = $fn($o);
    ftruncate($h, 0); rewind($h);
    fwrite($h, order_encode($o));
    fflush($h); flock($h, LOCK_UN); fclose($h);
    return $o;
}
/** Новый короткий номер заказа: 4 цифры, без повторов среди сохранённых */
function new_order_number() {
    for ($i = 0; $i < 50; $i++) {
        $n = (string)random_int(1000, 9999);
        if (!is_file(order_file($n))) return $n;
    }
    return (string)random_int(10000, 99999);
}
// ===== Файлы заказов: тоже .php с «exit» в начале, по прямой ссылке не открываются =====
function files_dir($num) { return data_dir() . '/files/' . preg_replace('/\D/', '', $num); }
function file_path($num, $index) { return files_dir($num) . '/' . str_pad((int)$index, 3, '0', STR_PAD_LEFT) . '.php'; }
function file_save($num, $index, $tmp) {
    $d = files_dir($num);
    if (!is_dir($d)) @mkdir($d, 0750, true);
    $in = @fopen($tmp, 'rb'); $out = @fopen(file_path($num, $index), 'wb');
    if (!$in || !$out) return false;
    fwrite($out, ORDER_GUARD);
    stream_copy_to_stream($in, $out);
    fclose($in); fclose($out);
    return true;
}
function file_list($num) {
    $r = [];
    foreach (glob(files_dir($num) . '/*.php') ?: [] as $f) $r[(int)basename($f, '.php')] = $f;
    ksort($r); return $r;
}
/** Тип файла заказа по первым байтам: png или jpg */
function file_ext($path) { $h = @fopen($path, 'rb'); if (!$h) return 'jpg'; fseek($h, strlen(ORDER_GUARD)); $b = fread($h, 4); fclose($h); return $b === "\x89PNG" ? 'png' : 'jpg'; }
// Превью исходных фото клиента — отдельно от листов печати, чтобы прислать в Телеграм «как есть»
function prev_dir($num) { return files_dir($num) . '/prev'; }
function prev_path($num, $index) { return prev_dir($num) . '/' . str_pad((int)$index, 3, '0', STR_PAD_LEFT) . '.php'; }
function prev_save($num, $index, $tmp) {
    $d = prev_dir($num); if (!is_dir($d)) @mkdir($d, 0750, true);
    $in = @fopen($tmp, 'rb'); $out = @fopen(prev_path($num, $index), 'wb');
    if (!$in || !$out) return false;
    fwrite($out, ORDER_GUARD); stream_copy_to_stream($in, $out); fclose($in); fclose($out);
    return true;
}
function prev_list($num) { $r = []; foreach (glob(prev_dir($num) . '/*.php') ?: [] as $f) $r[(int)basename($f, '.php')] = $f; ksort($r); return $r; }
function file_output($path) {          // отдаёт JPEG без защитного префикса
    $h = fopen($path, 'rb'); fseek($h, strlen(ORDER_GUARD)); fpassthru($h); fclose($h);
}
function rrmdir($d) {
    foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? rrmdir($f) : @unlink($f);
    @rmdir($d);
}
function files_delete($num) { rrmdir(files_dir($num)); }

/** Удаление по срокам из Политики: файлы — FILES_DAYS, записи заказов — ORDERS_DAYS */
function orders_cleanup($force = false) {
    if (!$force && random_int(1, 20) !== 1) return;
    $now = time();
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) {
        $num = preg_replace('/\D/', '', basename($f));
        $o = order_decode(@file_get_contents($f));
        $created = $o && !empty($o['created']) ? strtotime($o['created']) : filemtime($f);
        if ($created < $now - FILES_DAYS * 86400 && is_dir(files_dir($num))) files_delete($num);
        if ($created < $now - ORDERS_DAYS * 86400) { files_delete($num); @unlink($f); }
    }
    foreach (glob(data_dir() . '/files/*', GLOB_ONLYDIR) ?: [] as $d) {       // файлы без заказа
        if (!is_file(order_file(basename($d))) && filemtime($d) < $now - 86400) rrmdir($d);
    }
}
function admin_url($num = '') { return SITE_URL . 'admin.php' . ($num !== '' ? '?o=' . $num : ''); }

// ===== Личный кабинет: вход по коду на почту, аккаунты, накопительная скидка =====
// Аккаунт = адрес почты (в нижнем регистре). Файлы аккаунтов называются по хешу адреса.
function auth_on() { return defined('AUTH_ON') && AUTH_ON && defined('AUTH_SECRET') && AUTH_SECRET !== ''; }
function email_norm($e) { return mb_strtolower(trim((string)$e), 'UTF-8'); }
function email_key($e) { return substr(sha1(email_norm($e)), 0, 24); }
function user_file($email) { return data_dir() . '/user_' . email_key($email) . '.php'; }
function user_load($email) {
    $u = order_decode(@file_get_contents(user_file($email)));
    return is_array($u) ? $u : ['email' => email_norm($email), 'created' => date('Y-m-d H:i:s'), 'spent' => 0, 'orders' => 0, 'promos' => []];
}
function user_save($u) { return @file_put_contents(user_file($u['email']), order_encode($u), LOCK_EX) !== false; }
function user_update($email, $fn) {
    $fp = @fopen(user_file($email) . '.lock', 'c'); if ($fp) flock($fp, LOCK_EX);
    $u = $fn(user_load($email)); user_save($u);
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
    return $u;
}
/** Уровень накопительной скидки: [текущий %, следующий порог ₽ или 0, % на следующем] */
function loyalty_level($spent) {
    $lv = defined('LOYALTY') ? LOYALTY : []; ksort($lv);
    $pct = 0; $next = 0; $nextPct = 0;
    foreach ($lv as $from => $p) { if ($spent >= $from) $pct = (int)$p; elseif (!$next) { $next = (int)$from; $nextPct = (int)$p; } }
    return [$pct, $next, $nextPct];
}

// Одноразовые почтовые сервисы не принимаем
const DISPOSABLE_DOMAINS = ['temp-mail.org', 'tempmail.com', 'temp-mail.io', 'tempmail.ru', '10minutemail.com', '10minutemail.net', 'guerrillamail.com',
    'guerrillamail.net', 'sharklasers.com', 'mailinator.com', 'yopmail.com', 'yopmail.fr', 'trashmail.com', 'getnada.com', 'dropmail.me',
    'emailondeck.com', 'fakeinbox.com', 'mohmal.com', 'tempail.com', 'throwawaymail.com', 'maildrop.cc', 'mail.tm', 'minutemail.com',
    'dispostable.com', 'crazymailing.com', 'tempr.email', 'discard.email', 'mailnesia.com', 'mintemail.com', 'spamgourmet.com', 'cuvox.de', 'armyspy.com'];
function email_check($e) {
    $e = email_norm($e);
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return 'неверный адрес почты';
    $d = substr($e, strrpos($e, '@') + 1);
    if (in_array($d, DISPOSABLE_DOMAINS, true)) return 'временные почтовые ящики не подходят, укажите свою почту';
    return '';
}

// Вход: подписанная кука «почта(base64).срок.подпись» — без серверных сессий, живёт AUTH_DAYS дней
const AUTH_COOKIE = 'mlv_client';
function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec($s) { return base64_decode(strtr($s, '-_', '+/')); }
function auth_sign($id, $exp) { return hash_hmac('sha256', $id . '.' . $exp, AUTH_SECRET); }
function auth_user() {
    if (!auth_on()) return null;
    $c = (string)($_COOKIE[AUTH_COOKIE] ?? '');
    if (!preg_match('/^([A-Za-z0-9_-]+)\.(\d+)\.([a-f0-9]{64})$/', $c, $m)) return null;
    if ((int)$m[2] < time() || !hash_equals(auth_sign($m[1], $m[2]), $m[3])) return null;
    $e = email_norm(b64u_dec($m[1]));
    return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
}
function auth_set($email) {
    $exp = time() + AUTH_DAYS * 86400; $id = b64u(email_norm($email));
    setcookie(AUTH_COOKIE, $id . '.' . $exp . '.' . auth_sign($id, $exp),
        ['expires' => $exp, 'path' => '/photo/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
}
function auth_clear() { setcookie(AUTH_COOKIE, '', ['expires' => time() - 3600, 'path' => '/photo/', 'httponly' => true, 'samesite' => 'Lax']); }

// ===== Отправка писем: через SMTP (если настроен) или встроенной почтой хостинга =====
function smtp_send($to, $subject, $body, $extra = '') {
    $host = SMTP_HOST; $port = (int)SMTP_PORT;
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15);
    if (!$fp) return 'почтовый сервер недоступен: ' . $es;
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) { $r = ''; while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function ($c, $ok) use ($fp, $read) { if ($c !== null) @fwrite($fp, $c . "\r\n"); $r = $read(); return in_array(substr($r, 0, 3), (array)$ok, true) ? '' : (trim($r) !== '' ? trim($r) : 'сервер не ответил'); };
    $host_name = parse_url(SITE_URL, PHP_URL_HOST) ?: 'localhost';
    if ($e = $cmd(null, '220')) return 'SMTP: ' . $e;
    if ($e = $cmd('EHLO ' . $host_name, '250')) return 'SMTP: ' . $e;
    if ($port === 587) {
        if ($e = $cmd('STARTTLS', '220')) return 'SMTP: ' . $e;
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'SMTP: не удалось включить TLS';
        if ($e = $cmd('EHLO ' . $host_name, '250')) return 'SMTP: ' . $e;
    }
    if ($e = $cmd('AUTH LOGIN', '334')) return 'SMTP: ' . $e;
    if ($e = $cmd(base64_encode(SMTP_USER), '334')) return 'SMTP: ' . $e;
    if ($e = $cmd(base64_encode(SMTP_PASS), '235')) return 'SMTP: неверный логин или пароль почты';
    $from = SMTP_FROM !== '' ? SMTP_FROM : SMTP_USER;
    if ($e = $cmd('MAIL FROM:<' . $from . '>', '250')) return 'SMTP: ' . $e;
    if ($e = $cmd('RCPT TO:<' . $to . '>', ['250', '251'])) return 'SMTP: адрес не принят';
    if ($e = $cmd('DATA', '354')) return 'SMTP: ' . $e;
    $headers = "From: =?UTF-8?B?" . base64_encode('Малевал') . "?= <{$from}>\r\nTo: <{$to}>\r\n"
             . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . date('r') . "\r\n"
             . "Message-ID: <" . bin2hex(random_bytes(8)) . "@{$host_name}>\r\nMIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n" . $extra;
    @fwrite($fp, $headers . "\r\n" . chunk_split(base64_encode($body)) . "\r\n.\r\n");
    $e = $cmd(null, '250'); $cmd('QUIT', ['221', '250']); fclose($fp);
    return $e ? 'SMTP: ' . $e : '';
}
/** Отправить письмо клиенту → '' или текст ошибки */
function send_mail($to, $subject, $body, $extra = '') {
    $err = send_mail_raw($to, $subject, $body, $extra);
    mail_log($to, $subject, $err);
    return $err;
}
// ===== Журнал писем: кому, когда, тема, дошло ли до почтового сервера (по месяцам) =====
function mail_log_file($ym) { return data_dir() . '/maillog_' . preg_replace('/\D/', '', $ym) . '.php'; }
// ===== Лог входящих вебхуков оплаты (диагностика Продамуса) =====
function pay_log_file($ym) { return data_dir() . '/paylog_' . preg_replace('/\D/', '', $ym) . '.php'; }
function pay_log($entry) {
    $f = pay_log_file(date('Ym'));
    $entry['t'] = time();
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n";
    if (!is_file($f)) @file_put_contents($f, ORDER_GUARD . "\n", LOCK_EX);
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
}
function pay_log_read($ym) {
    $raw = @file_get_contents(pay_log_file($ym)); if (!$raw) return [];
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $l = [];
    foreach (explode("\n", $raw) as $srow) { $x = json_decode($srow, true); if (is_array($x)) $l[] = $x; }
    return array_reverse($l);
}
function pay_log_months() {
    $r = [];
    foreach (glob(data_dir() . '/paylog_*.php') ?: [] as $f) if (preg_match('/paylog_(\d{6})\.php$/', $f, $m)) $r[] = $m[1];
    rsort($r); return $r;
}

// ===== Лог визитов (аналитика источников: метки листовок ?s= и переходы) =====
function visit_log_file($ym) { return data_dir() . '/visits_' . preg_replace('/\D/', '', $ym) . '.php'; }
function visit_log($entry) {
    $f = visit_log_file(date('Ym'));
    $entry['t'] = time();
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n";
    if (!is_file($f)) @file_put_contents($f, ORDER_GUARD . "\n", LOCK_EX);
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
}
function visit_log_read($ym) {
    $raw = @file_get_contents(visit_log_file($ym)); if (!$raw) return [];
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $l = [];
    foreach (explode("\n", $raw) as $srow) { $x = json_decode($srow, true); if (is_array($x)) $l[] = $x; }
    return $l;   // хронологический порядок
}
function visit_log_months() {
    $r = [];
    foreach (glob(data_dir() . '/visits_*.php') ?: [] as $f) if (preg_match('/visits_(\d{6})\.php$/', $f, $m)) $r[] = $m[1];
    rsort($r); return $r;
}
// ===== Шаги воронки (vid → время достижения шага: p=добавил фото, c=оформление) =====
function stage_file() { return data_dir() . '/stages.php'; }
function stage_map() {
    $raw = @file_get_contents(stage_file()); if (strpos((string)$raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $m = json_decode((string)$raw, true); return is_array($m) ? $m : [];
}
function stage_mark($vid, $st) {
    $vid = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string)$vid)); if ($vid === '') return;
    $k = $st === 'checkout' ? 'c' : ($st === 'photo' ? 'p' : ''); if ($k === '') return;
    $fp = @fopen(stage_file() . '.lock', 'c'); if ($fp) flock($fp, LOCK_EX);
    $m = stage_map();
    if (empty($m[$vid][$k])) $m[$vid][$k] = time();   // первый раз — фиксируем время шага
    if (count($m) > 20000) { uasort($m, function ($a, $b) { return max($a) <=> max($b); }); $m = array_slice($m, -15000, null, true); }
    @file_put_contents(stage_file(), ORDER_GUARD . json_encode($m), LOCK_EX);
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
}
// ===== Присутствие «онлайн сейчас» (компактный файл vid → время последнего пульса) =====
function presence_file() { return data_dir() . '/presence.php'; }
function presence_touch($vid) {
    $vid = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string)$vid)); if ($vid === '') return;
    $fp = @fopen(presence_file(), 'c+'); if (!$fp) return;
    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
        $m = json_decode(trim($raw), true); if (!is_array($m)) $m = [];
        $now = time(); $m[$vid] = $now;
        foreach ($m as $k => $t) if (!is_int($t) || $t < $now - 1800) unset($m[$k]);   // старше 30 мин убираем, файл не растёт
        ftruncate($fp, 0); rewind($fp);
        fwrite($fp, ORDER_GUARD . "\n" . json_encode($m));
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}
/** Сколько устройств активно за последние $within секунд (по умолчанию 5 минут = «онлайн сейчас») */
function presence_online($within = 300) {
    $raw = @file_get_contents(presence_file()); if (!$raw) return 0;
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $m = json_decode(trim($raw), true); if (!is_array($m)) return 0;
    $now = time(); $n = 0;
    foreach ($m as $t) if (is_int($t) && $t >= $now - $within) $n++;
    return $n;
}

/** Метка источника (из ?s=): латиница/кириллица/цифры/дефис, нижний регистр, до 40 символов */
function src_norm($s) {
    $s = mb_strtolower(trim((string)$s));
    $s = preg_replace('/[^a-z\x{0430}-\x{044f}\x{0451}0-9_\-]+/u', '-', $s);
    return mb_substr(trim($s, '-'), 0, 40);
}
/** Ключевая фраза / кампания / объявление из UTM: чистим управляющие символы, обрезаем длину.
 *  Если Директ не подставил макрос (пришёл буквальный «{keyword}» и т.п.) — считаем пустым. */
function kw_clean($s) {
    $s = trim((string)$s);
    if ($s === '' || preg_match('/^\{.*\}$/', $s)) return '';          // неподставленный макрос Директа
    $s = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s);                 // убираем управляющие символы
    $s = preg_replace('/\s+/u', ' ', $s);
    return mb_substr(trim($s), 0, 150);
}
/** Источник перехода из referrer → короткое имя (instagram, telegram, vk, яндекс, google…) */
function ref_host($url) {
    $h = mb_strtolower((string)parse_url((string)$url, PHP_URL_HOST));
    if ($h === '') return 'прямой';
    $h = preg_replace('/^www\./', '', $h);
    $own = preg_replace('/^www\./', '', (string)parse_url(SITE_URL, PHP_URL_HOST));
    if ($own !== '' && ($h === $own || substr($h, -strlen('.' . $own)) === '.' . $own)) return 'прямой';
    $map = ['instagram.com'=>'instagram','l.instagram.com'=>'instagram','t.me'=>'telegram','telegram.me'=>'telegram','telegram.org'=>'telegram','vk.com'=>'vk','m.vk.com'=>'vk','vk.ru'=>'vk','ok.ru'=>'одноклассники','yandex.ru'=>'яндекс','ya.ru'=>'яндекс','dzen.ru'=>'дзен','google.com'=>'google','google.ru'=>'google','youtube.com'=>'youtube','youtu.be'=>'youtube','wa.me'=>'whatsapp','api.whatsapp.com'=>'whatsapp','2gis.ru'=>'2гис'];
    foreach ($map as $d => $n) if ($h === $d || substr($h, -strlen('.' . $d)) === '.' . $d) return $n;
    return $h;
}

function mail_log($to, $subject, $err) {
    $f = mail_log_file(date('Ym'));
    $subj = preg_replace('/(Код для входа: )\d+/u', '$1••••', (string)$subject);   // коды входа в журнал не пишем
    $line = json_encode(['t' => time(), 'to' => email_norm($to), 's' => $subj, 'e' => (string)$err], JSON_UNESCAPED_UNICODE) . "\n";
    if (!is_file($f)) @file_put_contents($f, ORDER_GUARD . "\n", LOCK_EX);
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
}
/** Записи журнала за месяц (новые сверху), можно отфильтровать по почте */
function mail_log_read($ym, $email = '') {
    $raw = @file_get_contents(mail_log_file($ym)); if (!$raw) return [];
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    $l = [];
    foreach (explode("\n", $raw) as $s) { $x = json_decode($s, true); if (is_array($x) && ($email === '' || $x['to'] === $email)) $l[] = $x; }
    return array_reverse($l);
}
function mail_log_months() {
    $m = [];
    foreach (glob(data_dir() . '/maillog_*.php') ?: [] as $f) if (preg_match('/maillog_(\d{6})\.php$/', $f, $mm)) $m[] = $mm[1];
    rsort($m); return $m;
}
function send_mail_raw($to, $subject, $body, $extra = '') {
    if (defined('SMTP_HOST') && SMTP_HOST !== '') return smtp_send($to, $subject, $body, $extra);
    $host = parse_url(SITE_URL, PHP_URL_HOST) ?: 'maleval.ru';
    $from = defined('SMTP_FROM') && SMTP_FROM !== '' ? SMTP_FROM : 'noreply@' . $host;
    $h = "From: =?UTF-8?B?" . base64_encode('Малевал') . "?= <{$from}>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64" . ($extra !== '' ? "\r\n" . rtrim($extra) : '');
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', chunk_split(base64_encode($body)), $h, '-f' . $from) ? '' : 'письмо не отправлено (почта хостинга)';
}

// ===== Определение зарубежного IP / VPN перед оплатой =====
/** Реальный IP клиента (за прокси хостинга он может быть в заголовках) */
function client_ip() {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
        if (!empty($_SERVER[$h])) { $ip = trim(explode(',', $_SERVER[$h])[0]); if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip; }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}
/** Код страны по IP через бесплатный сервис, короткий таймаут, fail-open */
function geo_lookup($ip) {
    if (!function_exists('curl_init')) return '';
    $ch = curl_init('https://api.country.is/' . urlencode($ip));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 3]);
    $res = curl_exec($ch);
    if ($res && ($j = json_decode($res, true)) && !empty($j['country'])) return strtoupper(substr((string)$j['country'], 0, 2));
    return '';
}
/** Страна клиента по IP с кэшем по IP на 7 дней. '' — не определили. */
function geo_country($ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return '';
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return 'RU';   // локальные/приватные — считаем своими
    $f = data_dir() . '/geo_' . substr(hash('sha256', $ip), 0, 16) . '.php';
    $c = order_decode(@file_get_contents($f));
    if (is_array($c) && isset($c['cc'], $c['t']) && $c['t'] > time() - 7 * 86400) return (string)$c['cc'];
    $cc = geo_lookup($ip);
    if ($cc !== '') @file_put_contents($f, order_encode(['cc' => $cc, 't' => time()]), LOCK_EX);
    return $cc;
}
/** Похоже, клиент за VPN/прокси (IP вне России). Возвращает ['vpn'=>bool, 'country'=>'XX']. Неизвестно → vpn=false. */
function vpn_status() {
    if (defined('VPN_CHECK') && !VPN_CHECK) return ['vpn' => false, 'country' => ''];
    $home = defined('GEO_HOME') ? strtoupper(GEO_HOME) : 'RU';
    $cc = geo_country(client_ip());
    return ['vpn' => $cc !== '' && $cc !== $home, 'country' => $cc];
}

/** Прочитать файл заказа без защитного префикса ORDER_GUARD */
function file_read_guard($path) {
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path); if ($raw === false) return null;
    if (strpos($raw, ORDER_GUARD) === 0) $raw = substr($raw, strlen(ORDER_GUARD));
    return $raw;
}

/** SMTP-транспорт для готового письма: заголовки и тело передаются как есть (для вложений). '' или ошибка. */
function smtp_send_raw($to, $headers, $body) {
    $host = SMTP_HOST; $port = (int)SMTP_PORT;
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 20);
    if (!$fp) return 'почтовый сервер недоступен: ' . $es;
    stream_set_timeout($fp, 40);
    $read = function () use ($fp) { $r = ''; while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function ($c, $ok) use ($fp, $read) { if ($c !== null) @fwrite($fp, $c . "\r\n"); $r = $read(); return in_array(substr($r, 0, 3), (array)$ok, true) ? '' : (trim($r) !== '' ? trim($r) : 'сервер не ответил'); };
    $host_name = parse_url(SITE_URL, PHP_URL_HOST) ?: 'localhost';
    if ($e = $cmd(null, '220')) return 'SMTP: ' . $e;
    if ($e = $cmd('EHLO ' . $host_name, '250')) return 'SMTP: ' . $e;
    if ($port === 587) {
        if ($e = $cmd('STARTTLS', '220')) return 'SMTP: ' . $e;
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'SMTP: не удалось включить TLS';
        if ($e = $cmd('EHLO ' . $host_name, '250')) return 'SMTP: ' . $e;
    }
    if ($e = $cmd('AUTH LOGIN', '334')) return 'SMTP: ' . $e;
    if ($e = $cmd(base64_encode(SMTP_USER), '334')) return 'SMTP: ' . $e;
    if ($e = $cmd(base64_encode(SMTP_PASS), '235')) return 'SMTP: неверный логин или пароль почты';
    $from = SMTP_FROM !== '' ? SMTP_FROM : SMTP_USER;
    if ($e = $cmd('MAIL FROM:<' . $from . '>', '250')) return 'SMTP: ' . $e;
    if ($e = $cmd('RCPT TO:<' . $to . '>', ['250', '251'])) return 'SMTP: адрес не принят';
    if ($e = $cmd('DATA', '354')) return 'SMTP: ' . $e;
    $data = preg_replace('/\r\n|\r|\n/', "\r\n", $headers . "\r\n\r\n" . $body);   // CRLF
    $data = preg_replace('/\r\n\./', "\r\n..", $data);                            // dot-stuffing
    @fwrite($fp, $data . "\r\n.\r\n");
    $e = $cmd(null, '250'); $cmd('QUIT', ['221', '250']); fclose($fp);
    return $e ? 'SMTP: ' . $e : '';
}

/** Письмо с вложениями (multipart/mixed). $files: [ ['name'=>, 'data'=>, 'mime'=>], … ]. '' или ошибка. */
function send_mail_attach($to, $subject, $text, $files) {
    $boundary = 'mlv' . bin2hex(random_bytes(10));
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text));
    foreach ($files as $f) {
        $body .= "--$boundary\r\nContent-Type: " . $f['mime'] . "; name=\"" . $f['name'] . "\"\r\n"
               . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $f['name'] . "\"\r\n\r\n"
               . chunk_split(base64_encode($f['data']));
    }
    $body .= "--$boundary--\r\n";
    $ctype = "multipart/mixed; boundary=\"$boundary\"";
    $host_name = parse_url(SITE_URL, PHP_URL_HOST) ?: 'maleval.ru';
    if (defined('SMTP_HOST') && SMTP_HOST !== '') {
        $from = SMTP_FROM !== '' ? SMTP_FROM : SMTP_USER;
        $headers = "From: =?UTF-8?B?" . base64_encode('Малевал') . "?= <{$from}>\r\nTo: <{$to}>\r\n"
                 . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . date('r') . "\r\n"
                 . "Message-ID: <" . bin2hex(random_bytes(8)) . "@{$host_name}>\r\nMIME-Version: 1.0\r\nContent-Type: " . $ctype;
        $err = smtp_send_raw($to, $headers, $body);
    } else {
        $from = defined('SMTP_FROM') && SMTP_FROM !== '' ? SMTP_FROM : 'noreply@' . $host_name;
        $h = "From: =?UTF-8?B?" . base64_encode('Малевал') . "?= <{$from}>\r\nMIME-Version: 1.0\r\nContent-Type: " . $ctype;
        $err = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $h, '-f' . $from) ? '' : 'письмо не отправлено (почта хостинга)';
    }
    mail_log($to, $subject, $err);
    return $err;
}

const PHOTO_COPY_MAX = 15728640;   // ~15 МБ сырых данных на одно письмо (≈20 МБ после base64)
/** Копия файлов заказа (исходники клиента + готовые листы) на производственную почту. Большой заказ — несколькими письмами. */
function order_mail_photos($o) {
    $to = defined('PHOTO_COPY_EMAIL') ? trim(PHOTO_COPY_EMAIL) : '';
    if ($to === '') return;
    $num = $o['order']; $items = [];
    foreach (prev_list($num) as $idx => $path) {                 // исходные фото клиента
        $raw = file_read_guard($path); if ($raw === null) continue;
        $items[] = ['name' => 'foto_' . $num . '_' . str_pad($idx, 3, '0', STR_PAD_LEFT) . '.jpg', 'data' => $raw, 'mime' => 'image/jpeg', 'kind' => 'исходник'];
    }
    foreach (file_list($num) as $idx => $path) {                 // готовые листы для печати
        $raw = file_read_guard($path); if ($raw === null) continue;
        $ext = file_ext($path);
        $items[] = ['name' => 'list_' . $num . '_' . str_pad($idx, 3, '0', STR_PAD_LEFT) . '.' . $ext, 'data' => $raw, 'mime' => $ext === 'png' ? 'image/png' : 'image/jpeg', 'kind' => 'лист'];
    }
    if (!$items) return;
    $batches = [[]]; $size = 0;                                   // бьём на письма по размеру вложений
    foreach ($items as $it) {
        $sz = strlen($it['data']);
        if ($batches[count($batches) - 1] && $size + $sz > PHOTO_COPY_MAX) { $batches[] = []; $size = 0; }
        $batches[count($batches) - 1][] = $it; $size += $sz;
    }
    $n = count($batches);
    foreach ($batches as $i => $batch) {
        $part = $n > 1 ? ' (часть ' . ($i + 1) . ' из ' . $n . ')' : '';
        $src = 0; $sh = 0; foreach ($batch as $x) { $x['kind'] === 'исходник' ? $src++ : $sh++; }
        $text = "Заказ № {$num}{$part}\n\nВо вложении: исходников — {$src}, листов — {$sh}.\n"
              . (!empty($o['announce']) ? "\n" . trim(preg_replace('/\n{3,}/', "\n\n", strip_tags(str_replace(['<br>', '</p>'], "\n", $o['announce'])))) . "\n" : '')
              . "\nКарточка заказа: " . admin_url($num);
        $files = array_map(function ($x) { return ['name' => $x['name'], 'data' => $x['data'], 'mime' => $x['mime']]; }, $batch);
        send_mail_attach($to, "Файлы заказа № {$num}{$part}", $text, $files);
    }
}

// ===== Одноразовые коды =====
function otp_file($email) { return data_dir() . '/otp_' . email_key($email) . '.php'; }
/** Отправить код на почту. Ограничения: раз в 60 с и 5 в сутки на адрес, 20 в сутки с одного IP. */
function otp_request($email, $ip) {
    $f = otp_file($email);
    $o = order_decode(@file_get_contents($f)); if (!is_array($o)) $o = [];
    $now = time();
    $day = array_values(array_filter($o['sent'] ?? [], function ($t) use ($now) { return $t > $now - 86400; }));
    if ($day && end($day) > $now - 60) return [false, 'код уже отправлен, повторить можно через ' . (60 - ($now - end($day))) . ' с'];
    if (count($day) >= 5) return [false, 'слишком много попыток, попробуйте завтра'];
    $ipf = data_dir() . '/otpip_' . md5($ip) . '.php';
    $ips = order_decode(@file_get_contents($ipf)); if (!is_array($ips)) $ips = [];
    $ips = array_values(array_filter($ips, function ($t) use ($now) { return $t > $now - 86400; }));
    if (count($ips) >= 20) return [false, 'слишком много попыток с вашего устройства, попробуйте завтра'];
    $code = (string)random_int(1000, 9999);
    $err = send_mail($email, "Код для входа: {$code}",
        "Ваш код для входа на maleval.ru: {$code}\n\nКод действует 10 минут. Если вы не запрашивали вход — просто проигнорируйте это письмо.\n\nМалевал онлайн\nhttps://maleval.ru/photo/");
    if ($err !== '') return [false, $err];
    $day[] = $now; $ips[] = $now;
    @file_put_contents($ipf, order_encode($ips), LOCK_EX);
    @file_put_contents($f, order_encode(['hash' => password_hash($code, PASSWORD_DEFAULT), 'exp' => $now + 600, 'tries' => 0, 'sent' => $day]), LOCK_EX);
    return [true, ''];
}
// ===== Вход по паролю =====
function pass_hits($key, $win) {
    $f = data_dir() . '/passf_' . md5($key) . '.php';
    $l = order_decode(@file_get_contents($f)); if (!is_array($l)) $l = [];
    $now = time();
    return [$f, array_values(array_filter($l, function ($t) use ($now, $win) { return $t > $now - $win; }))];
}
function pass_fail($key, $win) { list($f, $l) = pass_hits($key, $win); $l[] = time(); @file_put_contents($f, order_encode($l), LOCK_EX); }
/** Вход по паролю → [ok, ошибка] */
function pass_login($email, $pass, $ip) {
    list(, $byMail) = pass_hits('m' . $email, 900);
    list(, $byIp) = pass_hits('i' . $ip, 3600);
    if (count($byMail) >= 8) return [false, 'слишком много неверных попыток — подождите 15 минут или войдите по коду из письма'];
    if (count($byIp) >= 30) return [false, 'слишком много попыток с вашего устройства, попробуйте позже'];
    $u = is_file(user_file($email)) ? user_load($email) : null;
    if (!$u || empty($u['pass']) || !password_verify($pass, $u['pass'])) {
        pass_fail('m' . $email, 900); pass_fail('i' . $ip, 3600);
        return [false, 'неверная почта или пароль'];
    }
    if (password_needs_rehash($u['pass'], PASSWORD_DEFAULT)) user_update($email, function ($x) use ($pass) { $x['pass'] = password_hash($pass, PASSWORD_DEFAULT); return $x; });
    return [true, ''];
}
function pass_check($p) {
    if (mb_strlen($p) < 8) return 'пароль — не короче 8 символов';
    if (strlen($p) > 72) return 'слишком длинный пароль';
    if (!preg_match('/\d/', $p) || !preg_match('/\pL/u', $p)) return 'в пароле должны быть буквы и цифры';
    return '';
}
function pass_set($email, $pass) {
    $had = !empty(user_load($email)['pass']);
    user_update($email, function ($u) use ($pass) {
        if ($pass === null) unset($u['pass']); else $u['pass'] = password_hash($pass, PASSWORD_DEFAULT);
        $u['pass_at'] = date('Y-m-d H:i:s'); return $u;
    });
    $what = $pass === null ? 'Пароль для входа удалён' : ($had ? 'Пароль для входа изменён' : 'Для входа установлен пароль');
    send_mail($email, $what, "{$what} в личном кабинете maleval.ru (" . date('d.m.Y H:i') . ").\n\nЕсли это были не вы — войдите по коду из письма и смените пароль.\n\nМалевал онлайн\nhttps://maleval.ru/photo/");
}
function otp_verify($email, $code) {
    $f = otp_file($email);
    $o = order_decode(@file_get_contents($f));
    if (!is_array($o) || empty($o['hash'])) return [false, 'сначала запросите код'];
    if ($o['exp'] < time()) return [false, 'код устарел, запросите новый'];
    if ($o['tries'] >= 5) return [false, 'слишком много неверных попыток, запросите новый код'];
    if (!password_verify(preg_replace('/\D/', '', $code), $o['hash'])) {
        $o['tries']++; @file_put_contents($f, order_encode($o), LOCK_EX);
        return [false, 'неверный код'];
    }
    unset($o['hash']); @file_put_contents($f, order_encode($o), LOCK_EX);   // код одноразовый
    return [true, ''];
}
/** Что показать в кабинете */
// ===== Пункты выдачи Ozon в кабинете: список + текущий =====
const OZON_POINTS_MAX = 10;
/** Список пунктов пользователя (со старым одиночным полем ozon_point) */
function user_ozon_list($u) {
    $l = is_array($u['ozon_points'] ?? null) ? $u['ozon_points'] : [];
    if (!$l && !empty($u['ozon_point']['id'])) $l = [$u['ozon_point']];
    return array_values($l);
}
function user_ozon_cur($u) {
    $l = user_ozon_list($u); $cur = (string)($u['ozon_cur'] ?? ($u['ozon_point']['id'] ?? ''));
    foreach ($l as $p) if ((string)$p['id'] === $cur) return $p;
    return $l[0] ?? null;
}
/** Добавить пункт (или поднять уже сохранённый) и сделать его текущим */
function user_ozon_add($email, $pt) {
    user_update($email, function ($u) use ($pt) {
        $n = ['id' => (string)$pt['id'], 'name' => (string)$pt['name'], 'address' => (string)$pt['address'], 'city' => (string)($pt['city'] ?? ''), 'type' => (string)($pt['type'] ?? '')];
        $l = array_values(array_filter(user_ozon_list($u), function ($p) use ($n) { return (string)$p['id'] !== $n['id']; }));
        array_unshift($l, $n);
        $u['ozon_points'] = array_slice($l, 0, OZON_POINTS_MAX); $u['ozon_cur'] = $n['id']; unset($u['ozon_point']);
        return $u;
    });
}
function user_ozon_select($email, $id) {
    user_update($email, function ($u) use ($id) {
        $u['ozon_points'] = user_ozon_list($u); unset($u['ozon_point']);
        foreach ($u['ozon_points'] as $p) if ((string)$p['id'] === (string)$id) $u['ozon_cur'] = (string)$id;
        return $u;
    });
}
function user_ozon_del($email, $id) {
    user_update($email, function ($u) use ($id) {
        $u['ozon_points'] = array_values(array_filter(user_ozon_list($u), function ($p) use ($id) { return (string)$p['id'] !== (string)$id; }));
        unset($u['ozon_point']);
        if ((string)($u['ozon_cur'] ?? '') === (string)$id) $u['ozon_cur'] = $u['ozon_points'][0]['id'] ?? '';
        return $u;
    });
}
function user_public($email) {
    $u = !empty(user_load($email)['cb_hold']) ? user_update($email, function ($u) { cb_sweep($u); return $u; }) : user_load($email);
    $lots = cb_lots($u); $soon = null;
    if ($lots) { $d = date('Y-m-d', $lots[0]['exp']); $a = 0; foreach ($lots as $x) if (date('Y-m-d', $x['exp']) === $d) $a += $x['a']; $soon = ['a' => $a, 'date' => date('d.m.Y', $lots[0]['exp'])]; }
    list($pct, $next, $nextPct) = loyalty_level((float)$u['spent']);
    return ['email' => $u['email'], 'name' => (string)($u['name'] ?? ''), 'nick' => (string)($u['nick'] ?? ''), 'hasPass' => !empty($u['pass']), 'news' => !empty($u['news']) && !isset(unsub_list()[email_norm($u['email'])]), 'passkeys' => function_exists('pk_public') ? pk_public($u) : [], 'spent' => (float)$u['spent'], 'orders' => (int)$u['orders'], 'pct' => $pct,
            'next' => $next, 'nextPct' => $nextPct, 'promos' => array_values($u['promos'] ?? []),
            'ozon' => user_ozon_cur($u), 'ozonList' => user_ozon_list($u),
            'bonus' => cb_balance($u), 'bonusSoon' => $soon,
            'ref' => auth_on() ? ref_code($u['email']) : '', 'refReg' => (int)($u['ref_reg_n'] ?? 0), 'refMin' => ref_min(), 'refPaid' => (int)($u['ref_paid_n'] ?? 0), 'refBonus' => ref_bonus(),
            'refPromo' => ref_until($u) ? ref_promo() : '', 'refUntil' => ref_until($u) ? date('d.m.Y', ref_until($u)) : ''];
}

// Использованные промокоды по номерам телефонов — чтобы ПРИВЕТ не использовали повторно с новой почтой
function promo_phones_file() { return data_dir() . '/promo_phones.php'; }
function promo_used_by_phone($code, $digits) {
    $m = order_decode(@file_get_contents(promo_phones_file()));
    return is_array($m) && isset($m[$code]) && in_array($digits, $m[$code], true);
}
function promo_mark_phone($code, $digits) {
    if ($code === '' || strlen($digits) !== 11) return;
    $fp = @fopen(promo_phones_file() . '.lock', 'c'); if ($fp) flock($fp, LOCK_EX);
    $m = order_decode(@file_get_contents(promo_phones_file())); if (!is_array($m)) $m = [];
    if (!in_array($digits, $m[$code] ?? [], true)) $m[$code][] = $digits;
    @file_put_contents(promo_phones_file(), order_encode($m), LOCK_EX);
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
}
/** После оплаты: начислить сумму в накопительную и погасить промокод (по почте и по телефону) */
function user_on_paid($o, $sum) {
    if (!empty($o['promo_code'])) promo_mark_phone($o['promo_code'], $o['digits'] ?? '');
    if (empty($o['account'])) return 0;
    $earn = 0;
    user_update($o['account'], function ($u) use ($o, $sum, &$earn) {
        $u['spent'] = (float)$u['spent'] + (float)$sum + (int)($o['bonus'] ?? 0); $u['orders'] = (int)$u['orders'] + 1;
        if (!empty($o['promo_code']) && !in_array($o['promo_code'], $u['promos'] ?? [], true)) $u['promos'][] = $o['promo_code'];
        // медяки, списанные на этот заказ: снимаем бронь (если бронь уже вернулась — списываем заново)
        $num = (string)$o['order'];
        if (isset($u['cb_hold'][$num])) unset($u['cb_hold'][$num]);
        elseif (!empty($o['bonus'])) { cb_take($u, (int)$o['bonus'], $num); unset($u['cb_hold'][$num]); }
        // кэшбэк с оплаченной деньгами печати (без доставки)
        $base = max(0, (float)$sum - (float)($o['delivery_price'] ?? 0));
        $earn = (int)floor($base * cb_pct() / 100);
        if ($earn > 0) $u['cb'][] = ['a' => $earn, 'exp' => time() + cb_days() * 86400, 'o' => $num];
        return $u;
    });
    if ($earn > 0) order_update($o['order'], function ($x) use ($earn) { $x['cashback'] = $earn; return $x; });
    ref_on_paid($o['account'], (string)$o['order']);
    return $earn;
}

// ===== Реферальная программа: ссылка ?r=КОД, другу −20% и M&M’s, пригласившему REF_BONUS медяков =====
function ref_days() { return defined('REF_DAYS') ? max(1, (int)REF_DAYS) : 60; }
/** До какого времени у приглашённого действует ДРУГ (0 — не действует): ждёт первого заказа от REF_MIN ₽, но не дольше REF_DAYS дней */
function ref_until($u) {
    if (empty($u['ref_by']) || !empty($u['ref_paid'])) return 0;
    $used = array_map('promo_norm', $u['promos'] ?? []);
    if (in_array(promo_norm(ref_promo()), $used, true)) return 0;
    foreach (defined('PROMOS') ? PROMOS : [] as $k => $v) if ((($v[1] ?? '') === 'first' || ($v[1] ?? '') === true) && in_array(promo_norm($k), $used, true)) return 0;   // взял ПРИВЕТ — ДРУГ сгорел
    $t = strtotime($u['registered'] ?? ($u['created'] ?? 'now')) + ref_days() * 86400;
    return $t > time() ? $t : 0;
}
function ref_min() { return defined('REF_MIN') ? max(0, (int)REF_MIN) : 500; }
function ref_bonus() { return defined('REF_BONUS') ? max(0, (int)REF_BONUS) : 100; }
function ref_promo() { return defined('REF_PROMO') ? (string)REF_PROMO : 'ДРУГ'; }
function ref_map_file() { return data_dir() . '/refs.php'; }
function ref_map() { $m = order_decode(@file_get_contents(ref_map_file())); return is_array($m) ? $m : []; }
/** Код приглашения клиента (создаётся при первом обращении): 6 символов без похожих букв */
function ref_code($email) {
    $u = user_load($email); if (!empty($u['ref'])) return $u['ref'];
    $fp = @fopen(ref_map_file() . '.lock', 'c'); if ($fp) flock($fp, LOCK_EX);
    $m = ref_map(); $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do { $c = ''; for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)]; } while (isset($m[$c]));
    $m[$c] = email_norm($email); @file_put_contents(ref_map_file(), order_encode($m), LOCK_EX);
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
    user_update($email, function ($u) use ($c) { if (empty($u['ref'])) $u['ref'] = $c; return $u; });
    return user_load($email)['ref'];
}
function ref_owner($code) { $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$code)); return $c !== '' ? (ref_map()[$c] ?? null) : null; }
/** Первая оплата приглашённого: пригласившему — REF_BONUS медяков (один раз) и уведомление в Телеграм */
function ref_on_paid($account, $order) {
    $u = user_load($account);
    if (empty($u['ref_by']) || !empty($u['ref_paid'])) return;
    $o = order_load($order); if (!$o || (int)($o['full'] ?? 0) < ref_min()) return;   // медяки — только за первый заказ от REF_MIN ₽
    if (strtotime($u['registered'] ?? ($u['created'] ?? 'now')) + ref_days() * 86400 < strtotime($o['created'] ?? 'now')) return;   // и только в срок REF_DAYS
    user_update($account, function ($u) { $u['ref_paid'] = date('Y-m-d H:i:s'); return $u; });
    $b = ref_bonus(); $by = $u['ref_by'];
    user_update($by, function ($r) use ($b, $order) {
        if ($b > 0) $r['cb'][] = ['a' => $b, 'a0' => $b, 'exp' => time() + cb_days() * 86400, 'o' => 'ref:' . $order];
        $r['ref_paid_n'] = (int)($r['ref_paid_n'] ?? 0) + 1; return $r;
    });
    if (function_exists('tg_try') && defined('TG_CHAT')) {
        $h = function ($x) { return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
        tg_try(['p' => ['chat_id' => TG_CHAT, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true',
            'text' => "🤝 <b>Друг по приглашению оплатил заказ №" . $h($order) . "</b>
Пригласил: " . $h($by) . ($b ? "
Начислено " . $b . " медяков" : '')]]);
    }
}

// ===== Кэшбэк медяками =====
function cb_pct()  { $p = pricing_load(); if (isset($p['cashback_pct'])) return max(0, (int)$p['cashback_pct']); return defined('CASHBACK_PCT') ? max(0, (int)CASHBACK_PCT) : 0; }
function cb_days() { return defined('CASHBACK_DAYS') ? max(1, (int)CASHBACK_DAYS) : 365; }
/** Действующие начисления, по сроку — ближайшие первыми */
function cb_lots($u) {
    $now = time(); $l = [];
    foreach ($u['cb'] ?? [] as $x) if ((int)$x['a'] > 0 && (int)$x['exp'] > $now) $l[] = $x;
    usort($l, function ($a, $b) { return $a['exp'] - $b['exp']; });
    return $l;
}
function cb_balance($u) { $s = 0; foreach (cb_lots($u) as $x) $s += (int)$x['a']; return $s; }
/** Списать до $amount медяков в бронь заказа → сколько списали */
function cb_take(&$u, $amount, $order) {
    $lots = cb_lots($u); $left = max(0, (int)$amount); $taken = [];
    foreach ($lots as &$x) {
        if (!$left) break;
        $t = min($left, (int)$x['a']); $x['a'] -= $t; $left -= $t;
        $taken[] = ['a' => $t, 'exp' => $x['exp'], 'o' => $x['o'] ?? ''];
    }
    unset($x);
    $old = array_filter($u['cb'] ?? [], function ($x) { return ((int)$x['a'] > 0 && (int)$x['exp'] <= time()) || ((int)$x['a'] <= 0 && isset($x['a0'])); });   // сгоревшие оставляем — для истории
    $u['cb'] = array_values(array_merge($old, array_filter($lots, function ($x) { return $x['a'] > 0 || isset($x['a0']); })));
    $sum = 0; foreach ($taken as $t) $sum += $t['a'];
    if ($sum) $u['cb_hold'][(string)$order] = ['lots' => $taken, 'at' => time()];
    return $sum;
}
/** Вернуть бронь заказа на счёт */
function cb_release(&$u, $order) {
    $h = $u['cb_hold'][(string)$order] ?? null; if (!$h) return 0;
    $back = 0;
    foreach ($h['lots'] as $t) if ((int)$t['exp'] > time()) { $u['cb'][] = $t; $back += (int)$t['a']; }
    unset($u['cb_hold'][(string)$order]);
    return $back;
}
/** История медяков: начисления и списания по оплаченным заказам, бонусы за друзей, сгоревшие остатки (новые сверху) */
function cb_history($email, $limit = 100) {
    $u = user_load($email); $h = [];
    foreach (orders_of($email, 500) as $o) {
        if (empty($o['paid'])) continue;
        $t = strtotime($o['paid_at'] ?? $o['created']); $n = (string)$o['order'];
        if (!empty($o['bonus'])) $h[] = ['k' => 'spend', 'a' => -(int)$o['bonus'], 't' => $t, 'o' => $n];
        if (!empty($o['cashback'])) $h[] = ['k' => 'earn', 'a' => (int)$o['cashback'], 't' => $t + 1, 'o' => $n];
    }
    foreach ($u['cb'] ?? [] as $x) {
        $o = (string)($x['o'] ?? '');
        if (strpos($o, 'ref:') === 0) $h[] = ['k' => 'ref', 'a' => (int)($x['a0'] ?? ref_bonus()), 't' => (int)$x['exp'] - cb_days() * 86400, 'o' => substr($o, 4)];
        elseif ($o !== '' && !ctype_digit($o) && isset($x['a0'])) $h[] = ['k' => 'adj', 'a' => (int)$x['a0'], 't' => (int)($x['at'] ?? ((int)$x['exp'] - cb_days() * 86400)), 'o' => ''];   // ручное начисление
        if ((int)$x['a'] > 0 && (int)$x['exp'] <= time()) $h[] = ['k' => 'burn', 'a' => -(int)$x['a'], 't' => (int)$x['exp'], 'o' => ''];
    }
    foreach ($u['cb_adj'] ?? [] as $x) if ((int)$x['a']) $h[] = ['k' => 'adj', 'a' => (int)$x['a'], 't' => (int)$x['t'], 'o' => ''];   // ручное списание
    usort($h, function ($a, $b) { return $b['t'] - $a['t']; });
    return array_slice($h, 0, $limit);
}
/** Медяками оплачиваются только целые товары: фото (или вещи) целиком, по цене со скидкой, сначала самые дешёвые.
 *  $units — цены единиц без скидки, $goods — сумма печати к оплате (со скидкой и доплатой до минимума),
 *  $total — вместе с доставкой. Остаток деньгами — 0 или не меньше минимального платежа. → [штук, медяков] */
function bonus_plan(array $units, $goods, $total, $bal) {
    $full = array_sum($units); if (!$units || $full <= 0 || $bal <= 0) return [0, 0];
    $r = $goods / $full; sort($units);
    $eff = array_map(function ($u) use ($r) { return (int)ceil($u * $r); }, $units);
    $k = 0; $amt = 0;
    foreach ($eff as $e) { if ($amt + $e > $bal) break; $amt += $e; $k++; }
    $amt = min($amt, (int)$goods);
    while ($k > 0 && $total - $amt > 0 && $total - $amt < pay_min()) { $k--; $amt = min((int)$goods, array_sum(array_slice($eff, 0, $k))); }
    return [$k, $amt];
}
/** Ручная правка медяков из админки: плюс — новое начисление, минус — списание (сначала ближайшие к сгоранию) → итоговый баланс */
function cb_adjust($email, $amount, $note = '', $days = 0) {
    $amount = (int)$amount; if (!$amount) return cb_balance(user_load($email));
    $u = user_update($email, function ($u) use ($amount, $note, $days) {
        if (empty($u['created'])) $u['created'] = date('Y-m-d H:i:s');
        if ($amount > 0) $u['cb'][] = ['a' => $amount, 'a0' => $amount, 'exp' => time() + max(1, (int)$days ?: cb_days()) * 86400, 'o' => 'adm', 'at' => time(), 'note' => $note];
        else {
            $left = -$amount; $lots = cb_lots($u);
            foreach ($lots as &$x) { if (!$left) break; $t = min($left, (int)$x['a']); $x['a'] -= $t; $left -= $t; } unset($x);
            $old = array_filter($u['cb'] ?? [], function ($x) { return ((int)$x['a'] > 0 && (int)$x['exp'] <= time()) || ((int)$x['a'] <= 0 && isset($x['a0'])); });
            $u['cb'] = array_values(array_merge($old, array_filter($lots, function ($x) { return $x['a'] > 0 || isset($x['a0']); })));
            $u['cb_adj'][] = ['a' => $amount + $left, 't' => time(), 'note' => $note];
        }
        return $u;
    });
    return cb_balance($u);
}
/** Удалить клиента: кабинет, код приглашения; по желанию — его заказы и файлы */
function client_delete($email, $withOrders = false) {
    $email = email_norm($email); $f = user_file($email);
    $u = user_load($email);
    if (!empty($u['ref'])) { $m = ref_map(); unset($m[$u['ref']]); @file_put_contents(ref_map_file(), order_encode($m), LOCK_EX); }
    @unlink($f); @unlink($f . '.lock');
    $n = 0;
    if ($withOrders) foreach (glob(data_dir() . '/order_*.php') ?: [] as $of) {
        $o = order_decode(@file_get_contents($of));
        if (is_array($o) && email_norm($o['email'] ?? '') === $email) { files_delete($o['order']); @unlink($of); $n++; }
    }
    return $n;
}
/** Брони неоплаченных заказов старше суток возвращаются */
function cb_sweep(&$u) {
    foreach (array_keys($u['cb_hold'] ?? []) as $num) {
        $o = order_load($num);
        if ($o && !empty($o['paid'])) { unset($u['cb_hold'][$num]); continue; }
        if (!$o || time() - (int)$u['cb_hold'][$num]['at'] > 86400) cb_release($u, $num);
    }
}

// ===== Скидки =====
function promo_norm($code) { return mb_strtoupper(trim(preg_replace('/\s+/u', '', (string)$code)), 'UTF-8'); }
/** Был ли у клиента (по телефону) уже оплаченный заказ */
function has_paid_order($digits) {
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) {
        $o = order_decode(@file_get_contents($f));
        if (is_array($o) && !empty($o['paid']) && isset($o['digits']) && $o['digits'] === $digits) return true;
    }
    return false;
}
/** Сколько оплаченных заказов у телефона */
function paid_orders_count($digits) {
    $n = 0;
    foreach (glob(data_dir() . '/order_*.php') ?: [] as $f) {
        $o = order_decode(@file_get_contents($f));
        if (is_array($o) && !empty($o['paid']) && ($o['digits'] ?? '') === $digits) $n++;
    }
    return $n;
}
/** Проверка промокода: [скидка %, ошибка или ''] */
/** Промокод ещё действует? 5-й элемент — дата, с которой он больше не работает (по Москве) */
function promo_live($p) { $until = $p[4] ?? ''; return $until === '' || date('Y-m-d') < $until; }
/** Действующие промокоды для карточек на сайте: [код => дата окончания] */
function promos_live() { $r = []; foreach ((defined('PROMOS') ? PROMOS : []) as $k => $v) if (promo_live($v) && !empty($v[4])) $r[$k] = $v[4]; return $r; }
function promo_check($code, $digits, $account = null) {
    $c = promo_norm($code);
    if ($c === '') return [0, '', null];
    if (auth_on() && !$account) return [0, 'войдите в кабинет по почте, чтобы применить промокод'];
    $list = defined('PROMOS') ? PROMOS : [];
    $map = [];
    foreach ($list as $k => $v) $map[promo_norm($k)] = $v;
    if (!isset($map[$c]) || !promo_live($map[$c])) return [0, isset($map[$c]) ? 'срок действия промокода закончился' : 'такого промокода нет'];
    $pct = $map[$c][0]; $cond = $map[$c][1] ?? '';
    $kind = $map[$c][2] ?? '';
    $rub = $kind === 'rub' ? ['rub' => (int)$pct, 'min' => (int)($map[$c][3] ?? 0)]   // скидка в рублях
         : ($kind === 'pair' ? ['rub' => 0, 'min' => 0, 'pair' => max(2, (int)($map[$c][3] ?? 2)), 'fmt' => (string)($map[$c][5] ?? 'polaroid')]   // 1+1 на ровно N фото формата
         : ($kind === 'gift' ? ['rub' => 0, 'min' => (int)($map[$c][3] ?? 0), 'gift' => (string)($map[$c][5] ?? 'подарок')]   // подарок
         : ($kind === 'pctgift' ? ['rub' => 0, 'min' => 0, 'gift' => (string)($map[$c][5] ?? 'подарок'), 'keep' => 1, 'giftMin' => $cond === 'ref' ? ref_min() : (int)($map[$c][7] ?? 0)] : null)));   // скидка % и подарок (ДРУГ)   // 8-й элемент — с какой суммы подарок
    if ($rub && empty($rub['keep'])) $pct = 0;
    if ($cond === 'ref') {                                        // промокод друга: только по приглашению и только на первый заказ
        if (!$account) return [0, 'войдите в кабинет по почте, чтобы применить промокод'];
        $ru = user_load($account);
        if (empty($ru['ref_by'])) return [0, 'этот промокод — для друзей по приглашению'];
        if (!ref_until($ru)) return [0, !empty($ru['ref_paid']) || in_array(promo_norm(ref_promo()), array_map('promo_norm', $ru['promos'] ?? []), true) ? 'скидка от друга уже использована' : 'срок скидки от друга закончился'];
    }
    if ($cond === true) $cond = 'first';
    $firstOnly = $cond === 'first';
    if ($cond === 'second') {
        $n = $account ? (int)user_load($account)['orders'] : (strlen($digits) === 11 ? paid_orders_count($digits) : -1);
        if ($n === 0) return [0, 'промокод действует на второй заказ — сначала оформите первый'];
        if ($n > 1) return [0, 'промокод действует только на второй заказ'];
    }
    if ($cond === 'third') {
        $n = $account ? (int)user_load($account)['orders'] : (strlen($digits) === 11 ? paid_orders_count($digits) : -1);
        if ($n >= 0 && $n < 2) return [0, 'промокод действует на третий заказ — сначала оформите ' . ($n === 0 ? 'первые два' : 'второй')];
        if ($n > 2) return [0, 'промокод действует только на третий заказ'];
    }
    if ($account) {
        $u = user_load($account);
        if ($cond === 'first' && ref_until($u)) return [0, 'для вас есть промокод ' . ref_promo() . ' — та же скидка 20%, а от ' . ref_min() . ' ₽ ещё подарок от друга'];   // приглашённому — ДРУГ вместо ПРИВЕТ
        $aliases = array_keys(array_filter($map, function ($v) use ($map, $c) { return $v === $map[$c]; }));   // ПРИВЕТ и PRIVET — один промокод
        if (array_intersect($aliases, $u['promos'] ?? [])) return [0, 'вы уже использовали этот промокод'];
        if ($firstOnly && (int)$u['orders'] > 0) return [0, 'промокод действует только на первый заказ'];
        if (strlen($digits) === 11) {
            foreach ($aliases as $al) if (promo_used_by_phone($al, $digits)) return [0, 'этот промокод уже использован с этим номером телефона'];
            if ($firstOnly && has_paid_order($digits)) return [0, 'промокод действует только на первый заказ'];
        }
    } elseif ($firstOnly && strlen($digits) === 11 && has_paid_order($digits)) return [0, 'промокод действует только на первый заказ'];
    return [(int)$pct, '', $rub];
}
/** Итоговая скидка: большая из промокода и скидки за количество → [%, откуда] */
/** Ступени скидки за количество: [фото => %]. BULK_TIERS бывает общим [20 => 10] или по форматам ['polaroid' => [6 => 30]] */
function bulk_all() {
    $t = defined('BULK_TIERS') ? BULK_TIERS : (defined('BULK_PCT') && BULK_PCT > 0 ? [BULK_FROM => BULK_PCT] : []);
    foreach ($t as $k => $v) if (!is_array($v)) return ['*' => $t];   // старый формат — одна шкала на все форматы
    return $t;
}
function bulk_tiers($fmt = null) {
    $all = bulk_all();
    if ($fmt === null) { foreach ($all as $k => &$v) ksort($v); return $all; }
    $t = $all[$fmt] ?? ($all['*'] ?? []); ksort($t); return $t;
}
/** Фото в подарок за количество: GIFT_TIERS [формат => [оплаченных фото => в подарок]] */
function gift_tiers($fmt = null) {
    $all = defined('GIFT_TIERS') && is_array(GIFT_TIERS) ? GIFT_TIERS : [];
    if ($fmt === null) { foreach ($all as $k => &$v) ksort($v); return $all; }
    $t = $all[$fmt] ?? []; ksort($t); return $t;
}
/** Акция «1+1»: при заказе ровно N фото одно бесплатно (GIFT_PAIR в config.php), 0 — нет акции */
function gift_every($fmt) { return defined('GIFT_PAIR') && is_array(GIFT_PAIR) ? (int)(GIFT_PAIR[$fmt] ?? 0) : 0; }
/** Сколько из загруженных фото бесплатно: «6+1» — из 7 фото платят за 6 */
function gift_free($fmt, $photos) {
    $pair = gift_every($fmt);
    if ($pair > 1) return (int)$photos === $pair ? 1 : 0;          // «1+1»: ровно 2 фото — второе бесплатно, дальше без скидки
    $free = 0;
    foreach (gift_tiers($fmt) as $q => $k) if ($photos > $q) $free = max($free, min((int)$k, $photos - (int)$q));
    return $free;
}
/** С какого числа фото действуют промокоды на формате (0 — промокоды на этот формат не действуют) */
/** Промокоды действуют при заказе печати от этой суммы, ₽ (PROMO_MIN_SUM в config.php, по умолчанию 300) */
/** Минимальный платёж деньгами, ₽ — ограничение Продамуса (PAY_MIN в config.php, по умолчанию 50) */
function pay_min() { return defined('PAY_MIN') ? max(0, (int)PAY_MIN) : 50; }
/** Какую долю заказа можно оплатить медяками, % (BONUS_MAX_PCT в config.php, по умолчанию 50) */
function bonus_max_pct() { return defined('BONUS_MAX_PCT') ? max(0, min(100, (int)BONUS_MAX_PCT)) : 50; }
/** Промокоды для личного кабинета: на второй и третий заказ → [[code, pct, n]] (латинские дубли пропускаем) */
function cab_promos() {
    $out = []; $seen = [];
    foreach (defined('PROMOS') ? PROMOS : [] as $k => $v) {
        $n = ['second' => 2, 'third' => 3][$v[1] ?? ''] ?? 0;
        if (!$n || !promo_live($v) || ($v[2] ?? '') !== '' && ($v[2] ?? '') !== 'pct') continue;
        $key = json_encode($v); if (isset($seen[$key])) continue; $seen[$key] = 1;
        $out[] = ['code' => (string)$k, 'pct' => (int)$v[0], 'n' => $n];
    }
    return $out;
}
/** Промокоды без минимальной суммы (PROMO_NO_MIN в config.php, по умолчанию ПРИВЕТ) */
function promo_no_min($code) {
    $l = defined('PROMO_NO_MIN') && is_array(PROMO_NO_MIN) ? PROMO_NO_MIN : ['ПРИВЕТ', 'PRIVET'];
    if (in_array(promo_norm($code), array_map('promo_norm', $l), true)) return true;
    foreach (defined('PROMOS') ? PROMOS : [] as $k => $v) if (promo_norm($k) === promo_norm($code) && (($v[2] ?? '') === 'pair' || ($v[1] ?? '') === 'ref' || (($v[1] ?? '') === 'first' && ($v[2] ?? '') === 'pctgift') || in_array($v[1] ?? '', ['second', 'third'], true))) return true;   // 1+1, ДРУГ, СОСЕДИ, СНОВА, ТРЕТИЙ — без порога
    return false;
}
function promo_min_sum() { return defined('PROMO_MIN_SUM') ? (int)PROMO_MIN_SUM : 300; }
/** Порог конкретного промокода: 7-й элемент в PROMOS (КИНДЕР — от 500 ₽), иначе общий PROMO_MIN_SUM */
function promo_min_sum_for($code) {
    $c = promo_norm($code);
    foreach (defined('PROMOS') ? PROMOS : [] as $k => $v) if (promo_norm($k) === $c && isset($v[6]) && (int)$v[6] > 0) return (int)$v[6];
    return promo_min_sum();
}
function promo_min($fmt) { if (!defined('PROMO_MIN') || !is_array(PROMO_MIN)) return 1; return (int)(PROMO_MIN[$fmt] ?? 0); }
function min_photos($fmt) { return defined('MIN_PHOTOS') && is_array(MIN_PHOTOS) ? (int)(MIN_PHOTOS[$fmt] ?? 0) : 0; }
/* ===== Редактируемые из админки цены (data_dir()/pricing.json) — перекрывают константы config.php ===== */
function pricing_load() {
    static $c = null;
    if ($c === null) { $f = data_dir() . '/pricing.json'; $c = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : []; if (!is_array($c)) $c = []; }
    return $c;
}
function pricing_save(array $a) {
    return @file_put_contents(data_dir() . '/pricing.json', json_encode($a, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) !== false;
}
/** Цена фото по формату и бумаге (глянец/сатин); из настроек или из FORMATS. */
function fmt_price_of($fmt, $paper) {
    $p = pricing_load(); $i = ($paper === 'satin') ? 2 : 1;
    if (isset($p['formats'][$fmt][$paper]) && (int)$p['formats'][$fmt][$paper] > 0) return (int)$p['formats'][$fmt][$paper];
    return isset(FORMATS[$fmt][$i]) ? (int)FORMATS[$fmt][$i] : 0;
}
function ozon_price() {
    $p = pricing_load();
    if (isset($p['ozon_delivery'])) return max(0, (int)$p['ozon_delivery']);
    return defined('OZON_DELIVERY_PRICE') ? (int)OZON_DELIVERY_PRICE : 0;
}
function min_order() {
    $p = pricing_load();
    if (isset($p['min_order'])) return max(0, (int)$p['min_order']);
    return defined('MIN_ORDER') ? (int)MIN_ORDER : 0;
}
function free_delivery_from() {
    $p = pricing_load();
    if (isset($p['free_delivery_from'])) return max(0, (int)$p['free_delivery_from']);
    static $ov = null;   // запасной путь — файл shop_settings.php, затем константа config.php
    if ($ov === null) { $f = __DIR__ . '/shop_settings.php'; $s = is_file($f) ? @include $f : null; $ov = (is_array($s) && isset($s['free_delivery_from'])) ? (int)$s['free_delivery_from'] : -1; }
    if ($ov >= 0) return $ov;
    return defined('FREE_DELIVERY_FROM') ? (int)FREE_DELIVERY_FROM : 0;
}
function best_discount($photos, $promoPct, $loyalPct = 0, $fmt = null) {
    $bulk = 0;
    foreach (bulk_tiers($fmt ?? '*') as $from => $pct) if ($photos >= $from) $bulk = max($bulk, (int)$pct);
    $best = [0, ''];
    foreach (['promo' => $promoPct, 'loyal' => $loyalPct, 'bulk' => $bulk] as $why => $p) if ($p > $best[0]) $best = [(int)$p, $why];
    return $best;
}

/** Ссылка на оплату в Продамусе */
function payment_url($o, $method = '') {
    // Цену товара отправляем уже ИТОГОВУЮ (после скидки и медяков), доставку — отдельной строкой.
    // Раньше слали полную цену + поле discount_value: Продамус его не вычитал из суммы к оплате,
    // и клиент видел цену без скидки. Теперь к оплате всегда ровно $o['sum'] — как на сайте.
    $goodsNet = max(1, (int)$o['sum'] - (int)($o['delivery_price'] ?? 0));
    $data = [
        'do'             => 'pay',
        'order_id'       => $o['order'],
        'customer_phone' => '+' . $o['digits'],
        'products'       => [[
            'name'     => order_is_clothes($o) ? ('Заказ одежды с печатью № ' . $o['order']) : ('Печать фото: ' . $o['fmtName'] . ', ' . $o['paperName']),
            'price'    => (string)$goodsNet,
            'quantity' => '1',
        ]],
        'urlReturn'  => order_site($o) . '?unpaid=' . $o['order'],
        'urlSuccess' => order_site($o) . '?paid=' . $o['order'],
        'urlNotification' => SITE_URL . 'pay_notify.php',   // вебхук об оплате — задаём прямо в ссылке, чтобы не зависеть от поля в кабинете Продамуса
    ];
    if (!empty($o['email'])) $data['customer_email'] = $o['email'];   // на эту почту Продамус пришлёт чек
    if (!empty($o['delivery_price'])) $data['products'][] = ['name' => 'Доставка Ozon до пункта выдачи', 'price' => (string)(int)$o['delivery_price'], 'quantity' => '1'];   // доставка отдельной строкой; скидка уже учтена в цене товара
    if ($method !== '') $data['payment_method'] = $method;                                  // клиент выбрал на сайте: картой или СБП
    elseif (defined('PAY_METHODS') && PAY_METHODS !== '') {
        if (strpos(PAY_METHODS, '|') === false) $data['payment_method'] = PAY_METHODS;   // один способ — сразу на него
        else $data['available_payment_methods'] = PAY_METHODS;                            // несколько — выбор только из них
    }
    $data['signature'] = Hmac::create($data, PRODAMUS_SECRET);
    return PRODAMUS_FORM . (strpos(PRODAMUS_FORM, '?') === false ? '?' : '&') . http_build_query($data);
}

require_once __DIR__ . '/lib_ozon.php';
require_once __DIR__ . '/lib_passkey.php';
require_once __DIR__ . '/lib_status.php';
require_once __DIR__ . '/lib_crm.php';
require_once __DIR__ . '/lib_tgbot.php';

// ===== Одежда (maleval.ru/clothes): каталог, цены, разбор корзины =====
/** Каталог: CLOTHES в config.php перекрывает эти значения. price — с печатью на одной стороне, второй стороне +CLOTHES_SIDE2 ₽ */
function clothes_cat() {
    if (defined('CLOTHES') && is_array(CLOTHES)) { $cat = CLOTHES; }
    else {
        $sz = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
        $col = ['white' => 'белый', 'black' => 'чёрный', 'grey' => 'серый меланж', 'beige' => 'бежевый'];
        $cat = [
            'tee'    => ['name' => 'Футболка', 'price' => 1490, 'colors' => $col, 'sizes' => $sz],
            'sweat'  => ['name' => 'Свитшот',  'price' => 2790, 'colors' => $col, 'sizes' => $sz],
            'hoodie' => ['name' => 'Худи',     'price' => 3490, 'colors' => $col, 'sizes' => $sz],
        ];
    }
    $p = pricing_load();   // цены из админки перекрывают базовые
    if (!empty($p['clothes']) && is_array($p['clothes'])) foreach ($cat as $k => &$c) { if (isset($p['clothes'][$k]) && (int)$p['clothes'][$k] > 0) $c['price'] = (int)$p['clothes'][$k]; }
    unset($c);
    return $cat;
}
function clothes_side2() { $p = pricing_load(); if (isset($p['clothes_side2'])) return max(0, (int)$p['clothes_side2']); return defined('CLOTHES_SIDE2') ? (int)CLOTHES_SIDE2 : 500; }
function clothes_emb() { $p = pricing_load(); if (isset($p['clothes_emb'])) return max(0, (int)$p['clothes_emb']); return defined('CLOTHES_EMB') ? (int)CLOTHES_EMB : 350; }   // доплата за вышивку надписи
function order_is_clothes($o) { return ($o['kind'] ?? '') === 'clothes'; }
function order_site($o) { return order_is_clothes($o) ? preg_replace('~photo/?$~', 'clothes/', SITE_URL) : SITE_URL; }
/** Разбор корзины из формы: [строки, сумма, штук, файлов, подписи файлов] или [null, ошибка] */
function clothes_parse($json) {
    $cat = clothes_cat(); $in = json_decode((string)$json, true);
    if (!is_array($in) || !$in) return [null, 'корзина пуста'];
    if (count($in) > 20) return [null, 'слишком много позиций в заказе'];
    $items = []; $full = 0; $qty = 0; $files = 0; $meta = [];
    $sideName = ['front' => 'перед', 'back' => 'спина'];
    foreach ($in as $it) {
        $t = (string)($it['t'] ?? ''); if (!isset($cat[$t])) return [null, 'неизвестная вещь'];
        $c = $cat[$t]; $col = (string)($it['c'] ?? ''); $sz = (string)($it['s'] ?? '');
        if (!isset($c['colors'][$col])) return [null, 'неизвестный цвет'];
        if (!in_array($sz, $c['sizes'], true)) return [null, 'неизвестный размер'];
        $q = max(1, min(50, (int)($it['q'] ?? 1)));
        $sides = array_values(array_intersect(['front', 'back'], (array)($it['sides'] ?? [])));
        if (!$sides) return [null, 'добавьте принт хотя бы на одну сторону'];
        $place = [];
        foreach ($sides as $sd) { $p = (array)($it['place'][$sd] ?? []); $place[$sd] = ['x' => round((float)($p['x'] ?? 0)), 'y' => round((float)($p['y'] ?? 0)), 'w' => round((float)($p['w'] ?? 0)), 'h' => round((float)($p['h'] ?? 0)), 'd' => ($p['d'] ?? '') === 'papa' ? 'papa' : '']; }
        $emb = (array)($it['emb'] ?? []); $embText = mb_substr(trim((string)($emb['text'] ?? '')), 0, 40); $embColor = (($emb['color'] ?? '') === 'black') ? 'black' : 'pink';
        $unit = (int)$c['price'] + (count($sides) > 1 ? clothes_side2() : 0) + ($embText !== '' ? clothes_emb() : 0);
        $label = $c['name'] . ', ' . $c['colors'][$col] . ', ' . $sz;
        foreach ($sides as $sd) {
            $pl = $place[$sd];
            $meta[++$files] = "{$label} — {$sideName[$sd]}: " . ($pl['d'] === 'papa' ? 'дизайн PAPA, PNG 230×60 мм' : "исходник, печать {$pl['w']}×{$pl['h']} мм");
            $meta[++$files] = "{$label} — {$sideName[$sd]}: как разместить ({$pl['y']} мм от горловины, " . ($pl['x'] ? ($pl['x'] > 0 ? '+' : '') . "{$pl['x']} мм от центра" : 'по центру') . ')';
        }
        $items[] = ['t' => $t, 'name' => $c['name'], 'c' => $col, 'color' => $c['colors'][$col], 's' => $sz, 'q' => $q, 'sides' => $sides, 'place' => $place, 'unit' => $unit, 'label' => $label, 'emb' => $embText !== '' ? ['text' => $embText, 'color' => $embColor] : null];
        $full += $unit * $q; $qty += $q;
    }
    return [$items, $full, $qty, $files, $meta];
}
/** Строки для Продамуса */
function clothes_products($o) {
    $r = [];
    foreach ($o['items'] as $it) $r[] = ['name' => $it['label'] . ' с печатью (' . (count($it['sides']) > 1 ? 'перед и спина' : ($it['sides'][0] === 'back' ? 'спина' : 'перед')) . ')', 'price' => (string)$it['unit'], 'quantity' => (string)$it['q']];
    return $r;
}

