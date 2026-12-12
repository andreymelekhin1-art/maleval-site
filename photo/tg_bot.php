<?php
/**
 * Вебхук Telegram-бота: отслеживание заказа клиентом.
 * Настройка один раз (из браузера): tg_bot.php?setup=<ADMIN_PASSWORD>
 * Дальше Telegram сам шлёт сюда апдейты.
 */
require __DIR__ . '/lib.php';

/* ---- диагностика: tg_bot.php?info=<ADMIN_PASSWORD> ---- */
if (isset($_GET['info'])) {
    header('Content-Type: text/plain; charset=utf-8');
    if (!hash_equals(ADMIN_PASSWORD, (string)$_GET['info'])) { http_response_code(403); exit('нет доступа'); }
    list($ok, $j) = tg_call('getWebhookInfo', []);
    echo json_encode($j['result'] ?? $j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/* ---- одноразовая настройка вебхука ---- */
if (isset($_GET['setup'])) {
    header('Content-Type: text/plain; charset=utf-8');
    if (!hash_equals(ADMIN_PASSWORD, (string)$_GET['setup'])) { http_response_code(403); exit('нет доступа'); }
    list($ok, $j) = tg_call('setWebhook', [
        // секрет и в заголовке, и в query: некоторые хостинги вырезают кастомный заголовок, query не трогают
        'url' => SITE_URL . 'tg_bot.php?wh=' . tg_hook_secret(),
        'secret_token' => tg_hook_secret(),
        'allowed_updates' => json_encode(['message', 'callback_query']),
        'drop_pending_updates' => 'true',
    ]);
    $u = tg_bot_username();
    echo 'setWebhook: ' . ($ok ? 'OK' : 'ошибка') . "\n" . json_encode($j, JSON_UNESCAPED_UNICODE)
        . "\n\nБот: @" . $u . "\nСсылка-пример: " . ($u !== '' ? 'https://t.me/' . $u . '?start=<номер>-<подпись>' : '—')
        . "\n\nГотово. Клиенты будут открывать бота по ссылке из письма о заказе.";
    exit;
}

/* ---- приём апдейта от Telegram ---- */
$secret = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
$qsec = (string)($_GET['wh'] ?? '');
// принимаем апдейт, если совпал секрет в заголовке ИЛИ в query (заголовок на части хостингов вырезается)
if (!hash_equals(tg_hook_secret(), $secret) && !hash_equals(tg_hook_secret(), $qsec)) { http_response_code(403); exit; }
$upd = json_decode(file_get_contents('php://input'), true);
if (!is_array($upd)) { http_response_code(200); exit; }

function tg_reply($chat, $text, $kb = null) {
    $p = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true'];
    if ($kb) $p['reply_markup'] = json_encode($kb);
    tg_call('sendMessage', $p);
}

try {
    /* сообщение: личный чат клиента или ответ менеджера в группе заказов */
    if (!empty($upd['message'])) {
        $m = $upd['message'];
        $ctype = $m['chat']['type'] ?? '';
        $chat = $m['chat']['id'] ?? null;
        $text = trim((string)($m['text'] ?? ''));

        /* --- ответ менеджера в группе заказов → отправить клиенту --- */
        if ($ctype !== 'private') {
            if (defined('TG_CHAT') && (string)$chat === (string)TG_CHAT && !empty($m['reply_to_message']['text']) && $text !== ''
                && preg_match('/№\s*(\d{3,10})/u', (string)$m['reply_to_message']['text'], $mm)) {
                $rt = (string)$m['reply_to_message']['text'];
                $isClientFwd = mb_strpos($rt, 'Сообщение по заказу') !== false;   // ответ на пересланное сообщение клиента
                $isInit = strpos($text, '/w ') === 0 || strpos($text, '/W ') === 0; // написать первым (ответом на карточку заказа)
                if ($isClientFwd || $isInit) {
                    $send = $isInit ? trim(mb_substr($text, 3)) : $text;
                    $o = order_load($mm[1]);
                    if ($o && !empty($o['tg_client']) && $send !== '') {
                        tg_call('sendMessage', ['chat_id' => $o['tg_client'], 'text' => "💬 <b>Малевал</b>\n" . htmlspecialchars(mb_substr($send, 0, 3000)),
                            'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
                        order_update($mm[1], function ($x) { $x['tg_chat_last'] = date('Y-m-d H:i:s'); return $x; });
                        tg_call('sendMessage', ['chat_id' => TG_CHAT, 'text' => "✅ Отправлено клиенту (заказ №{$mm[1]})", 'reply_to_message_id' => $m['message_id']]);
                    } elseif ($o && empty($o['tg_client'])) {
                        tg_call('sendMessage', ['chat_id' => TG_CHAT, 'text' => "⚠️ Клиент по заказу №{$mm[1]} ещё не открывал бота — написать не получится.", 'reply_to_message_id' => $m['message_id']]);
                    }
                }
            }
            http_response_code(200); exit;   // прочие групповые сообщения игнорируем
        }

        /* --- личный чат с клиентом --- */
        if (preg_match('~^/start\s+(\S+)~', $text, $mm)) {
            $num = tg_parse_code($mm[1]);
            $o = $num ? order_load($num) : null;
            if (!$o) { tg_reply($chat, 'Заказ не найден. Откройте бота по ссылке из письма о заказе.'); http_response_code(200); exit; }
            $already = (tg_client_order($chat) === (string)$num);   // чат уже привязан к этому заказу
            order_update($num, function ($x) use ($chat) { $x['tg_client'] = $chat; return $x; });   // привязка чата для пушей и переписки
            tg_client_set($chat, $num);
            tg_mark_started($chat);
            $o['tg_client'] = $chat;
            if (!$already) {
                tg_reply($chat, "Готово! Буду присылать сюда обновления по заказу, и здесь же можно написать нам — ответим в этом чате.");
            }
            order_tg_push($o);   // актуальное статус-сообщение (одно, заменяется при смене статуса)
        } elseif ($text === '/start') {
            if (tg_is_started($chat)) { http_response_code(200); exit; }   // /start без ссылки — срабатывает только один раз
            tg_mark_started($chat);
            tg_reply($chat, "Это бот Малевал для отслеживания заказа.\n\nОткройте бота по ссылке из письма о заказе — я покажу статус, буду присылать обновления, и здесь же можно написать нам.\n\nВопросы: Москва, Клинская 6 · пн–пт 11–20.");
        } elseif ($text !== '' && strpos($text, '/') !== 0) {
            $num = tg_client_order($chat);                 // сообщение клиента → менеджеру (если чат привязан к заказу)
            $o = $num !== '' ? order_load($num) : null;
            if ($o) {
                $nm = !empty($o['name']) ? ' от ' . htmlspecialchars(explode(' ', trim($o['name']))[0]) : '';
                if (defined('TG_CHAT')) tg_call('sendMessage', ['chat_id' => TG_CHAT,
                    'text' => "💬 <b>Сообщение по заказу №{$num}</b>{$nm}:\n" . htmlspecialchars(mb_substr($text, 0, 3000)) . "\n\n↩️ Нажмите «Ответить» или ответьте на это сообщение.",
                    'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true',
                    'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '↩️ Ответить', 'callback_data' => 'r:' . $num]]]])]);
                order_update($num, function ($x) { $x['tg_chat_last'] = date('Y-m-d H:i:s'); return $x; });
                tg_reply($chat, "Передал менеджеру — ответим здесь же. 🙌");
            } else {
                tg_reply($chat, "Чтобы связать вас с заказом, откройте бота по ссылке из письма о заказе — тогда сможете писать нам здесь.");
            }
        } else {
            tg_reply($chat, "Это бот Малевал для отслеживания заказа.\n\nОткройте бота по ссылке из письма о заказе — я покажу статус, буду присылать обновления, и здесь же можно написать нам.\n\nВопросы: Москва, Клинская 6 · пн–пт 11–20.");
        }
        http_response_code(200); exit;
    }

    /* нажатие «Обновить статус» */
    if (!empty($upd['callback_query'])) {
        $cq = $upd['callback_query'];
        $data = (string)($cq['data'] ?? '');
        $chat = $cq['message']['chat']['id'] ?? null;
        $mid = $cq['message']['message_id'] ?? null;
        /* кнопка «Ответить» в группе заказов → попросить менеджера ввести текст (ForceReply) */
        if (strpos($data, 'r:') === 0 && defined('TG_CHAT') && (string)$chat === (string)TG_CHAT) {
            $num = preg_replace('/\D/', '', substr($data, 2));
            if ($num !== '') {
                tg_call('sendMessage', ['chat_id' => $chat,
                    'text' => "✍️ Сообщение по заказу №{$num}\nНапишите ответ клиенту ответом на это сообщение.",
                    'reply_markup' => json_encode(['force_reply' => true, 'input_field_placeholder' => 'Ответ клиенту…'])]);
            }
            tg_call('answerCallbackQuery', ['callback_query_id' => $cq['id']]);
            http_response_code(200); exit;
        }
        if (strpos($data, 's:') === 0 && $chat) {
            $num = tg_parse_code(substr($data, 2));
            $o = $num ? order_load($num) : null;
            if ($o) tg_call('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => tg_status_text($o),
                'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);   // старые сообщения с кнопкой: обновляем и убираем кнопку
        }
        tg_call('answerCallbackQuery', ['callback_query_id' => $cq['id'], 'text' => 'Обновлено']);
        http_response_code(200); exit;
    }
} catch (Throwable $e) { /* не отвечаем Telegram ошибкой, чтобы он не повторял апдейт */ }
http_response_code(200);
