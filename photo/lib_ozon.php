<?php
const OZON_LIB_VER = 5;   // версия файла — админка проверяет, что загружен свежий
/**
 * Ozon Доставка для продавцов (Seller API, OAuth частного приложения).
 * Токены хранятся в data/ozon_tokens.php, обновляются автоматически.
 */

if (!defined('OZON_API'))   define('OZON_API', 'https://api-seller.ozon.ru');
if (!defined('OZON_TOKEN')) define('OZON_TOKEN', 'https://xapi.ozon.ru/oauth/token');
if (!defined('OZON_AUTH'))  define('OZON_AUTH', 'https://seller.ozon.ru/app/appstore/oauth/authorize');

function ozon_configured() { return defined('OZON_CLIENT_ID') && OZON_CLIENT_ID !== '' && defined('OZON_CLIENT_SECRET') && OZON_CLIENT_SECRET !== ''; }
function ozon_redirect_uri() { return SITE_URL . 'ozon_callback.php'; }
function ozon_tokens_file() { return data_dir() . '/ozon_tokens.php'; }
function ozon_tokens() { $t = order_decode(@file_get_contents(ozon_tokens_file())); return is_array($t) ? $t : []; }
function ozon_tokens_save($t) { @file_put_contents(ozon_tokens_file(), order_encode($t), LOCK_EX); }
/** Интеграция готова: ключи заданы, магазин подключён (есть refresh_token) */
function ozon_on() { return ozon_configured() && !empty(ozon_tokens()['refresh_token']); }

function ozon_auth_url($state) {
    return OZON_AUTH . '?' . http_build_query([
        'response_type' => 'code', 'access_type' => 'offline', 'prompt' => 'select_company',
        'client_id' => OZON_CLIENT_ID, 'redirect_uri' => ozon_redirect_uri(),
        'scope' => defined('OZON_SCOPES') ? OZON_SCOPES : 'seller-api.ozon-logistics', 'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986);
}

/** Запрос к oauth/token. Сначала form-urlencoded (стандарт OAuth), при отказе — JSON. → [ok, ответ|ошибка] */
function ozon_token_request($params) {
    $params += ['client_id' => OZON_CLIENT_ID, 'client_secret' => OZON_CLIENT_SECRET];
    foreach (['form', 'json'] as $mode) {
        $ch = curl_init(OZON_TOKEN);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => [$mode === 'form' ? 'Content-Type: application/x-www-form-urlencoded' : 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => $mode === 'form' ? http_build_query($params) : json_encode($params)]);
        $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($res === false) return [false, 'Ozon недоступен: ' . $err];
        $j = json_decode($res, true);
        if ($code === 200 && !empty($j['access_token'])) return [true, $j];
        $msg = is_array($j) ? ($j['error_description'] ?? $j['message'] ?? $j['error'] ?? $res) : $res;
        if ($mode === 'json' || !in_array($code, [400, 415], true)) return [false, "oauth/token ($code): " . mb_substr((string)$msg, 0, 300)];
    }
    return [false, 'oauth/token: неизвестная ошибка'];
}
/** Срок действия из JWT (поле exp), если токен — JWT */
function ozon_jwt_exp($tok) {
    $p = explode('.', (string)$tok); if (count($p) < 2) return 0;
    $j = json_decode((string)base64_decode(strtr($p[1], '-_', '+/') . str_repeat('=', (4 - strlen($p[1]) % 4) % 4)), true);
    return is_array($j) && !empty($j['exp']) ? (int)$j['exp'] : 0;
}
function ozon_store_token($j) {
    $t = ozon_tokens();
    $t['access_token'] = $j['access_token'];
    $ttl = (int)($j['expires_in'] ?? 0);
    if ($ttl <= 0 || $ttl > 86400) $ttl = 3600;                    // защита от странных значений
    $exp = time() + $ttl;
    $jwt = ozon_jwt_exp($j['access_token']);                       // срок из самого токена — надёжнее
    if ($jwt && $jwt < $exp) $exp = $jwt;
    $t['expires'] = $exp - 120;
    if (!empty($j['refresh_token']) && $j['refresh_token'] !== ($t['refresh_token'] ?? '')) { $t['refresh_token'] = $j['refresh_token']; $t['refresh_at'] = date('Y-m-d H:i:s'); unset($t['warned']); }
    if (empty($t['connected'])) $t['connected'] = date('Y-m-d H:i:s');
    ozon_tokens_save($t);
    return $t;
}
/** Действующий access_token (обновляет по refresh_token при необходимости) → [token|null, ошибка] */
function ozon_access() {
    if (!ozon_configured()) return [null, 'не заданы OZON_CLIENT_ID и OZON_CLIENT_SECRET в config.php'];
    $t = ozon_tokens();
    $valid = function ($t) { $j = ozon_jwt_exp($t['access_token'] ?? ''); return !empty($t['access_token']) && ($t['expires'] ?? 0) > time() && (!$j || $j - 60 > time()); };
    if ($valid($t)) return [$t['access_token'], ''];
    if (empty($t['refresh_token'])) return [null, 'магазин не подключён — нажмите «Подключить Ozon» в админке'];
    $fp = @fopen(ozon_tokens_file() . '.lock', 'c'); if ($fp) flock($fp, LOCK_EX);
    $t = ozon_tokens();                                   // пока ждали блокировку, токен мог обновить другой запрос
    if ($valid($t)) { if ($fp) { flock($fp, LOCK_UN); fclose($fp); } return [$t['access_token'], '']; }
    list($ok, $r) = ozon_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']]);
    if ($ok && empty($r['access_token'])) { $ok = false; $r = 'в ответе Ozon нет access_token: ' . mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 300); }
    if ($ok) $t = ozon_store_token($r);
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
    if (!$ok) {
        if (stripos($r, 'invalid_refresh_token') !== false || stripos($r, 'invalid_grant') !== false) { $t['refresh_token'] = ''; ozon_tokens_save($t); }
        return [null, 'не удалось обновить доступ к Ozon: ' . $r];
    }
    return [$t['access_token'], ''];
}
/** Вызов метода Seller API → [ok, данные|текст ошибки, http-код] */
function ozon_call($path, $body, $retry = true) {
    list($tok, $err) = ozon_access();
    if (!$tok) return [false, $err, 0];
    $ch = curl_init(OZON_API . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($body ?: new stdClass(), JSON_UNESCAPED_UNICODE)]);
    $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $e = curl_error($ch); curl_close($ch);
    if ($res === false) return [false, 'Ozon недоступен: ' . $e, 0];
    $j = json_decode($res, true);
    if ($code === 200 && is_array($j)) return [true, $j, $code];
    if ($code === 401 && $retry) {                                  // токен истёк раньше, чем мы думали — обновляем и повторяем
        $t = ozon_tokens(); if (($t['access_token'] ?? '') === $tok) { $t['expires'] = 0; ozon_tokens_save($t); }
        return ozon_call($path, $body, false);
    }
    $msg = is_array($j) ? ($j['message'] ?? $j['error'] ?? json_encode($j, JSON_UNESCAPED_UNICODE)) : $res;
    return [false, "Ozon $path ($code): " . mb_substr((string)$msg, 0, 400), $code];
}

// ===== Пункты выдачи =====
/** Кластеры точек на участке карты (кэш 10 минут) */
function ozon_map($lb, $rt, $zoom) {
    $r = function ($v) { return round((float)$v, 3); };
    $body = ['viewport' => ['left_bottom' => ['lat' => $r($lb[0]), 'long' => $r($lb[1])], 'right_top' => ['lat' => $r($rt[0]), 'long' => $r($rt[1])]],
             'zoom' => max(0, min(19, (int)$zoom))];
    $cf = sys_get_temp_dir() . '/mlv_ozmap_' . md5(json_encode($body));
    if (is_file($cf) && filemtime($cf) > time() - 600) { $c = json_decode((string)@file_get_contents($cf), true); if (is_array($c)) return [true, $c]; }
    list($ok, $j) = ozon_call('/v1/delivery/map', $body);
    if (!$ok) return [false, $j];
    $out = [];
    foreach ($j['clusters'] ?? [] as $c) {
        $out[] = ['lat' => (float)($c['coordinate']['lat'] ?? 0), 'long' => (float)($c['coordinate']['long'] ?? 0), 'n' => (int)($c['points_count'] ?? 0),
                  'ids' => array_slice(array_map('strval', $c['map_point_ids'] ?? []), 0, 50), 'vp' => $c['viewport'] ?? null];
    }
    @file_put_contents($cf, json_encode($out));
    return [true, $out];
}
/** Подробности о точках (до 100) → только доступные, в коротком виде */
function ozon_points($ids) {
    $ids = array_values(array_slice(array_filter(array_map(function ($v) { return preg_replace('/\D/', '', (string)$v); }, (array)$ids)), 0, 100));
    if (!$ids) return [true, []];
    list($ok, $j) = ozon_call('/v1/delivery/point/info', ['map_point_ids' => $ids]);
    if (!$ok) return [false, $j];
    $out = [];
    foreach ($j['points'] ?? [] as $p) {
        $m = $p['delivery_method'] ?? [];
        $out[] = ['id' => (string)($m['map_point_id'] ?? ''), 'enabled' => !empty($p['enabled']), 'name' => (string)($m['name'] ?? ''),
                  'address' => (string)($m['address'] ?? ''), 'city' => (string)($m['address_details']['city'] ?? ''),
                  'type' => (string)($m['delivery_type']['name'] ?? ''), 'storage' => (int)($m['storage_period'] ?? 0),
                  'description' => mb_substr((string)($m['description'] ?? ''), 0, 300),
                  'lat' => (float)($m['coordinates']['lat'] ?? 0), 'long' => (float)($m['coordinates']['long'] ?? 0)];
    }
    return [true, $out];
}

// ===== Расчёт и заказ =====
/** Товар Ozon для формата из config.php: ['sku' => …, 'offer_id' => …] или null */
function ozon_item($fmt) {
    $m = defined('OZON_ITEMS') ? OZON_ITEMS : [];
    $it = $m[$fmt] ?? null;
    return ($it && (!empty($it['sku']) || !empty($it['offer_id']))) ? $it : null;
}
function ozon_items($fmt, $qty) {
    $it = ozon_item($fmt);
    if (!$it) return null;
    $row = ['quantity' => (int)$qty];
    if (!empty($it['sku'])) $row['sku'] = (int)$it['sku'];
    if (!empty($it['offer_id'])) $row['offer_id'] = (string)$it['offer_id'];
    return [$row];
}
function ozon_schema() { return defined('OZON_SCHEMA') && in_array(OZON_SCHEMA, ['MIX', 'FBO', 'FBS'], true) ? OZON_SCHEMA : 'FBS'; }

/** Доступна ли доставка Ozon для телефона */
function ozon_check_phone($digits) {
    list($ok, $j) = ozon_call('/v1/delivery/check', ['client_phone' => $digits]);
    if (!$ok) return [false, $j];
    return [!empty($j['is_possible']), !empty($j['is_possible']) ? '' : 'Ozon не может доставить заказ на этот номер телефона'];
}
/** Расчёт доставки в точку → [ok, первый доступный сплит|ошибка] */
function ozon_checkout($digits, $fmt, $qty, $pointId) {
    $items = ozon_items($fmt, $qty);
    if (!$items) return [false, 'для этого формата не указан товар Ozon (OZON_ITEMS в config.php)'];
    list($ok, $j) = ozon_call('/v2/delivery/checkout', ['buyer_phone' => $digits, 'delivery_schema' => ozon_schema(),
        'delivery_type' => ['pick_up' => ['map_point_id' => (int)$pointId]], 'items' => $items]);
    if (!$ok) return [false, $j];
    foreach ($j['splits'] ?? [] as $s) {
        $why = $s['unavailable_reason'] ?? 'UNSPECIFIED';
        if ($why === 'UNSPECIFIED' && $s['commissions'] !== null && !empty($s['delivery_method'])) return [true, $s];
    }
    $why = $j['splits'][0]['unavailable_reason'] ?? 'нет вариантов';
    $human = ['OUT_OF_STOCK' => 'на Ozon нет остатка товара', 'PICKUP_POINT_DISABLED' => 'пункт выдачи временно не работает',
              'NO_ROUTE' => 'Ozon не доставляет в этот пункт', 'DELIVERY_UNAVAILABLE' => 'доставка сейчас недоступна'];
    return [false, 'Ozon: ' . ($human[$why] ?? $why)];
}
function ozon_money($rub) { $u = (int)floor($rub); return ['currency_code' => 'RUB', 'units' => $u, 'nanos' => (int)round(($rub - $u) * 1e9)]; }
function ozon_name_parts($full) {
    $p = preg_split('/\s+/u', trim((string)$full));
    if (count($p) >= 3) return [$p[1], $p[0], $p[2]];          // Фамилия Имя Отчество
    if (count($p) === 2) return [$p[0], $p[1], ''];            // Имя Фамилия
    return [$p[0] ?? '', '', ''];
}
/** Создать заказ в Ozon по оплаченному заказу сайта → [ok, номер заказа Ozon|ошибка] */
function ozon_create_order($o) {
    if (($o['delivery'] ?? '') !== 'ozon' || empty($o['ozon_point_id'])) return [false, 'в заказе нет выбранного пункта Ozon'];
    list($ok, $s) = ozon_checkout($o['digits'], $o['format'], $o['photos'], $o['ozon_point_id']);
    if (!$ok) return [false, $s];
    $dm = $s['delivery_method']; $ts = $dm['timeslots'][0] ?? [];
    $unit = round(((float)$o['sum'] - (float)($o['delivery_price'] ?? 0)) / max(1, (int)$o['photos']), 2);
    $mine = ozon_items($o['format'], $o['photos']) ?: [];
    $ident = $mine[0] ?? [];                                     // наш товар из config — там точно есть артикул/SKU
    $items = [];
    foreach (($s['items'] ?? $mine) as $it) {
        $sku = (int)($it['sku'] ?? 0); if (!$sku) $sku = (int)($ident['sku'] ?? 0);
        $off = (string)($it['offer_id'] ?? ''); if (!$off) $off = (string)($ident['offer_id'] ?? '');
        $row = ['quantity' => (int)($it['quantity'] ?? ($ident['quantity'] ?? (int)$o['photos'])), 'price' => ozon_money($unit)];
        // /v2/order/create требует РОВНО ОДИН идентификатор товара: sku ИЛИ offer_id, не оба сразу
        if ($sku) $row['sku'] = $sku;
        elseif ($off) $row['offer_id'] = $off;
        $items[] = $row;
    }
    list($first, $last, $middle) = ozon_name_parts($o['name']);
    $body = [
        'buyer' => ['first_name' => $first, 'last_name' => $last, 'middle_name' => $middle, 'phone' => $o['digits']],
        'recipient' => ['recipient_first_name' => $first, 'recipient_last_name' => $last, 'recipient_middle_name' => $middle, 'recipient_phone' => $o['digits']],
        'delivery' => ['pick_up' => ['map_point_id' => (int)$o['ozon_point_id']]],
        'delivery_schema' => ozon_schema(),
        'splits' => [[
            'delivery_method' => array_filter([
                'delivery_method_id' => $dm['id'] ?? null, 'delivery_type' => $dm['delivery_type'] ?? null,
                'logistic_date_range' => $ts['logistic_date_range'] ?? null, 'timeslot_id' => $ts['timeslot_id'] ?? null,
                'price' => ozon_money((float)($o['delivery_price'] ?? 0)),
            ], function ($v) { return $v !== null; }),
            'items' => $items,
            'warehouse_id' => $s['warehouse_id'] ?? 0,
        ]],
    ];
    list($ok, $j) = ozon_call('/v2/order/create', $body);
    if (!$ok) return [false, $j . ' | отправлено: ' . json_encode($items, JSON_UNESCAPED_UNICODE)];   // диагностика: что ушло в Ozon
    if (empty($j['order_number'])) return [false, 'Ozon не вернул номер заказа: ' . json_encode($j, JSON_UNESCAPED_UNICODE)];
    return [true, $j];
}

// ===== Видимость товаров на витрине Ozon =====
/** SKU товаров из OZON_ITEMS: где SKU не указан — ищем по артикулу. → [ok, [fmt=>sku], [fmt=>причина]] */
function ozon_item_skus() {
    $m = defined('OZON_ITEMS') ? OZON_ITEMS : [];
    $skus = []; $miss = []; $need = [];
    foreach ($m as $fmt => $it) {
        if (!empty($it['sku'])) $skus[$fmt] = (int)$it['sku'];
        elseif (!empty($it['offer_id'])) $need[$fmt] = (string)$it['offer_id'];
    }
    if ($need) {
        list($ok, $j) = ozon_call('/v3/product/info/list', ['offer_id' => array_values(array_unique($need))]);
        if (!$ok) return [false, $j, []];
        $by = [];
        foreach ($j['items'] ?? [] as $p) {
            $sku = (int)($p['sku'] ?? 0);
            if (!$sku) foreach ($p['sources'] ?? [] as $src) if (!empty($src['sku'])) { $sku = (int)$src['sku']; break; }
            if ($sku && isset($p['offer_id'])) $by[(string)$p['offer_id']] = $sku;
        }
        foreach ($need as $fmt => $oid) {
            if (isset($by[$oid])) $skus[$fmt] = $by[$oid];
            else $miss[$fmt] = 'нет карточки с артикулом ' . $oid . ' (или у неё ещё нет SKU)';
        }
    }
    return [true, $skus, $miss];
}
/** Текущая видимость: [ok, [sku=>OZON|SELECT|OZON_SELECT|NONE]] */
function ozon_visibility_info($skus) {
    if (!$skus) return [true, []];
    list($ok, $j) = ozon_call('/v1/product/visibility/info', ['skus' => array_map('strval', array_values($skus))]);
    if (!$ok) return [false, $j];
    $r = [];
    foreach ($j['items'] ?? [] as $i) $r[(int)$i['sku']] = (string)($i['showcases_visibility'] ?? 'UNSPECIFIED');
    return [true, $r];
}
/** Скрыть (NONE) или показать (OZON) товары. → [ok, ошибки по SKU] */
function ozon_visibility_set($skus, $placement) {
    $body = ['item_placement' => []];
    foreach (array_values($skus) as $s) $body['item_placement'][] = ['sku' => (int)$s, 'placement' => $placement];
    list($ok, $j) = ozon_call('/v1/product/visibility/set', $body);
    if (!$ok) return [false, $j];
    $err = [];
    foreach ($j['items_errors'] ?? [] as $e) $err[(int)($e['sku'] ?? 0)] = (string)($e['code'] ?? 'ошибка');
    return [true, $err];
}
function ozon_visibility_label($v) {
    return ['NONE' => 'скрыт с витрины', 'OZON' => 'виден на Ozon', 'SELECT' => 'виден в Ozon Селект', 'OZON_SELECT' => 'виден на Ozon и в Селект'][$v] ?? 'неизвестно';
}


// ===== Срок подключения к Ozon (refresh-токен живёт ~6 месяцев) =====
const OZON_REFRESH_DAYS = 180;
const OZON_WARN_DAYS    = 14;
/** Состояние подключения: [статус, дней осталось, дата окончания]. Статус: none | ok | soon | lost */
function ozon_conn_state() {
    if (!ozon_configured()) return ['none', 0, 0];
    $t = ozon_tokens();
    if (empty($t['connected'])) return ['none', 0, 0];
    if (empty($t['refresh_token'])) return ['lost', 0, 0];
    $from = strtotime($t['refresh_at'] ?? $t['connected']) ?: time();
    $exp = $from + OZON_REFRESH_DAYS * 86400;
    $days = (int)ceil(($exp - time()) / 86400);
    return [$days <= OZON_WARN_DAYS ? 'soon' : 'ok', $days, $exp];
}
/** Текст предупреждения или '' */
function ozon_conn_warning() {
    list($st, $days, $exp) = ozon_conn_state();
    if ($st === 'lost') return 'Ozon отключился от сайта — доставка через карту не работает. Нажмите «Подключить заново» в админке.';
    if ($st === 'soon') return $days > 0
        ? 'Подключение к Ozon закончится примерно через ' . $days . ' дн. (' . date('d.m.Y', $exp) . '). Нажмите «Подключить заново» в админке, чтобы доставка не остановилась.'
        : 'Срок подключения к Ozon истёк или вот-вот истечёт. Нажмите «Подключить заново» в админке.';
    return '';
}
/** Раз в сутки напоминает в Телеграм и на почту, если пора переподключить Ozon */
function ozon_conn_remind() {
    $w = ozon_conn_warning(); if ($w === '') return;
    $t = ozon_tokens(); $today = date('Y-m-d');
    if (($t['warned'] ?? '') === $today) return;
    $t['warned'] = $today; ozon_tokens_save($t);
    notify('Ozon: пора переподключить', '⚠️ <b>Ozon Доставка</b>' . "\n" . h($w) . "\n👉 " . SITE_URL . 'admin.php?ozon=1');
}
