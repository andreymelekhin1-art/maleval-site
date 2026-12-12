<?php
/**
 * Вход по Face ID / Touch ID / отпечатку — ключи доступа (WebAuthn, passkeys).
 * Сайт хранит только открытую часть ключа; биометрия не покидает устройство клиента.
 * Аттестация не запрашивается (attestation: none) — проверяем подпись входа открытым ключом.
 */

const PK_MAX = 10;                                   // ключей на аккаунт

function pk_rp_id()  { return parse_url(SITE_URL, PHP_URL_HOST); }
function pk_origin() { $u = parse_url(SITE_URL); return $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : ''); }

// ---- минимальный CBOR ----
function cbor_decode($s, &$i = 0) {
    $b = ord($s[$i++]); $mt = $b >> 5; $ai = $b & 31;
    if ($ai < 24) $v = $ai;
    elseif ($ai === 24) { $v = ord($s[$i]); $i += 1; }
    elseif ($ai === 25) { $v = unpack('n', substr($s, $i, 2))[1]; $i += 2; }
    elseif ($ai === 26) { $v = unpack('N', substr($s, $i, 4))[1]; $i += 4; }
    elseif ($ai === 27) { $v = unpack('J', substr($s, $i, 8))[1]; $i += 8; }
    else throw new Exception('CBOR: неподдерживаемая длина');
    switch ($mt) {
        case 0: return $v;
        case 1: return -1 - $v;
        case 2: case 3: $r = substr($s, $i, $v); $i += $v; return $r;
        case 4: $a = []; for ($k = 0; $k < $v; $k++) $a[] = cbor_decode($s, $i); return $a;
        case 5: $m = []; for ($k = 0; $k < $v; $k++) { $key = cbor_decode($s, $i); $m[$key] = cbor_decode($s, $i); } return $m;
        case 6: return cbor_decode($s, $i);                          // тег — берём значение
        case 7: if ($ai === 20) return false; if ($ai === 21) return true; return null;
    }
    throw new Exception('CBOR: ошибка');
}

// ---- DER-кодирование открытого ключа (COSE → PEM) ----
function der_len($n) { if ($n < 128) return chr($n); $b = ''; while ($n > 0) { $b = chr($n & 255) . $b; $n >>= 8; } return chr(0x80 | strlen($b)) . $b; }
function der($tag, $body) { return chr($tag) . der_len(strlen($body)) . $body; }
function der_uint($bin) { $bin = ltrim($bin, "\0"); if ($bin === '' || ord($bin[0]) & 0x80) $bin = "\0" . $bin; return der(0x02, $bin); }
function pk_cose_to_pem($cose) {
    $kty = $cose[1] ?? null; $alg = $cose[3] ?? null;
    if ($kty === 2 && $alg === -7 && ($cose[-1] ?? 0) === 1 && strlen($cose[-2] ?? '') === 32 && strlen($cose[-3] ?? '') === 32) {
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $cose[-2] . $cose[-3];
    } elseif ($kty === 3 && $alg === -257 && !empty($cose[-1]) && !empty($cose[-2])) {
        $rsa = der(0x30, der_uint($cose[-1]) . der_uint($cose[-2]));
        $spki = der(0x30, der(0x30, der(0x06, hex2bin('2a864886f70d010101')) . "\x05\x00") . der(0x03, "\0" . $rsa));
    } else return [null, 0];
    return ["-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n", $alg];
}

// ---- разбор authenticatorData ----
function pk_auth_data($ad) {
    if (strlen($ad) < 37) throw new Exception('короткие данные устройства');
    $r = ['rpIdHash' => substr($ad, 0, 32), 'flags' => ord($ad[32]), 'counter' => unpack('N', substr($ad, 33, 4))[1]];
    if ($r['flags'] & 0x40) {                                              // AT — есть данные ключа
        $l = unpack('n', substr($ad, 53, 2))[1];
        $r['credId'] = substr($ad, 55, $l);
        $i = 0; $r['cose'] = cbor_decode(substr($ad, 55 + $l), $i);
    }
    return $r;
}
function pk_check_client($cdj, $type, $challenge) {
    $c = json_decode($cdj, true);
    if (!is_array($c) || ($c['type'] ?? '') !== $type) throw new Exception('неверный тип запроса');
    if (!hash_equals(b64u($challenge), rtrim((string)($c['challenge'] ?? ''), '='))) throw new Exception('запрос устарел, попробуйте ещё раз');
    if (($c['origin'] ?? '') !== pk_origin()) throw new Exception('ключ создан для другого сайта');
}
function pk_check_flags($a) {
    if (!hash_equals(hash('sha256', pk_rp_id(), true), $a['rpIdHash'])) throw new Exception('ключ создан для другого сайта');
    if (!($a['flags'] & 0x01)) throw new Exception('устройство не подтвердило присутствие');
    if (!($a['flags'] & 0x04)) throw new Exception('устройство не проверило Face ID / отпечаток');
}
/** Название устройства по браузеру */
function pk_device_name() {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $os = preg_match('/iPhone/', $ua) ? 'iPhone' : (preg_match('/iPad/', $ua) ? 'iPad' : (preg_match('/Android/', $ua) ? 'Android' : (preg_match('/Macintosh|Mac OS X/', $ua) ? 'Mac' : (preg_match('/Windows/', $ua) ? 'Windows' : 'устройство'))));
    $br = preg_match('/YaBrowser/', $ua) ? 'Яндекс Браузер' : (preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/Firefox|FxiOS/', $ua) ? 'Firefox' : (preg_match('/Chrome|CriOS/', $ua) ? 'Chrome' : (preg_match('/Safari/', $ua) ? 'Safari' : ''))));
    return trim($os . ($br ? ', ' . $br : ''));
}

// ---- регистрация ключа (клиент уже вошёл) ----
function pk_reg_options($email) {
    $chal = random_bytes(32);
    $u = user_update($email, function ($u) use ($chal) { $u['pk_chal'] = ['c' => b64u($chal), 't' => time()]; return $u; });
    $ex = [];
    foreach ($u['passkeys'] ?? [] as $k) $ex[] = ['type' => 'public-key', 'id' => $k['id']];
    return [
        'challenge' => b64u($chal),
        'rp' => ['name' => 'Малевал онлайн', 'id' => pk_rp_id()],
        'user' => ['id' => b64u(email_key($email)), 'name' => $u['email'], 'displayName' => ($u['name'] ?? '') !== '' ? $u['name'] : $u['email']],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
        'attestation' => 'none', 'timeout' => 120000, 'excludeCredentials' => $ex,
    ];
}
function pk_register($email, $cdjB64, $attB64) {
    $u = user_load($email);
    $ch = $u['pk_chal'] ?? null;
    if (!$ch || time() - $ch['t'] > 300) throw new Exception('запрос устарел, попробуйте ещё раз');
    $cdj = b64u_dec($cdjB64);
    pk_check_client($cdj, 'webauthn.create', b64u_dec($ch['c']));
    $i = 0; $att = cbor_decode(b64u_dec($attB64), $i);
    if (!is_array($att) || !isset($att['authData'])) throw new Exception('неверный ответ устройства');
    $a = pk_auth_data($att['authData']);
    pk_check_flags($a);
    if (empty($a['credId']) || empty($a['cose'])) throw new Exception('устройство не передало ключ');
    list($pem, $alg) = pk_cose_to_pem($a['cose']);
    if (!$pem) throw new Exception('этот тип ключа не поддерживается');
    if (count($u['passkeys'] ?? []) >= PK_MAX) throw new Exception('сохранено максимум устройств — удалите ненужное');
    $id = b64u($a['credId']);
    user_update($email, function ($u) use ($id, $pem, $alg, $a) {
        unset($u['pk_chal']);
        $u['passkeys'] = array_values(array_filter($u['passkeys'] ?? [], function ($k) use ($id) { return $k['id'] !== $id; }));
        $u['passkeys'][] = ['id' => $id, 'pem' => $pem, 'alg' => $alg, 'counter' => $a['counter'], 'name' => pk_device_name(), 'created' => date('Y-m-d H:i:s'), 'used' => ''];
        return $u;
    });
}

// ---- вход по ключу ----
function pk_login_options($ip) {
    list(, $hits) = pass_hits('k' . $ip, 3600);
    if (count($hits) >= 60) throw new Exception('слишком много попыток, попробуйте позже');
    pass_fail('k' . $ip, 3600);                                         // считаем запросы с адреса
    $chal = random_bytes(32); $tok = bin2hex(random_bytes(12));
    @file_put_contents(data_dir() . '/pkc_' . $tok . '.php', order_encode(['c' => b64u($chal), 't' => time()]), LOCK_EX);
    foreach (glob(data_dir() . '/pkc_*.php') ?: [] as $f) if (filemtime($f) < time() - 600) @unlink($f);
    return ['token' => $tok, 'challenge' => b64u($chal), 'rpId' => pk_rp_id(), 'userVerification' => 'required', 'timeout' => 120000];
}
/** → почта вошедшего */
function pk_login($tok, $credId, $cdjB64, $adB64, $sigB64, $uhB64) {
    $f = data_dir() . '/pkc_' . preg_replace('/[^a-f0-9]/', '', $tok) . '.php';
    $ch = order_decode(@file_get_contents($f)); @unlink($f);                // запрос одноразовый
    if (!is_array($ch) || time() - $ch['t'] > 300) throw new Exception('запрос устарел, попробуйте ещё раз');
    $key = preg_replace('/[^a-f0-9]/', '', (string)b64u_dec($uhB64));
    $uf = data_dir() . '/user_' . $key . '.php';
    $u = $key !== '' && is_file($uf) ? order_decode(@file_get_contents($uf)) : null;
    if (!is_array($u) || empty($u['email'])) throw new Exception('ключ не найден — войдите по почте и добавьте Face ID заново');
    $k = null; foreach ($u['passkeys'] ?? [] as $x) if (hash_equals($x['id'], rtrim($credId, '='))) $k = $x;
    if (!$k) throw new Exception('этот ключ удалён — войдите по почте и добавьте Face ID заново');
    $cdj = b64u_dec($cdjB64); $ad = b64u_dec($adB64);
    pk_check_client($cdj, 'webauthn.get', b64u_dec($ch['c']));
    $a = pk_auth_data($ad);
    pk_check_flags($a);
    $ok = openssl_verify($ad . hash('sha256', $cdj, true), b64u_dec($sigB64), $k['pem'], OPENSSL_ALGO_SHA256);
    if ($ok !== 1) throw new Exception('подпись не прошла проверку');
    if (($a['counter'] || $k['counter']) && $a['counter'] <= $k['counter']) throw new Exception('ключ похож на копию — войдите по почте');
    $email = $u['email'];
    user_update($email, function ($u) use ($k, $a) {
        foreach ($u['passkeys'] as &$x) if ($x['id'] === $k['id']) { $x['counter'] = $a['counter']; $x['used'] = date('Y-m-d H:i:s'); }
        unset($x); $u['last_login'] = date('Y-m-d H:i:s'); return $u;
    });
    return $email;
}
function pk_delete($email, $id) {
    user_update($email, function ($u) use ($id) { $u['passkeys'] = array_values(array_filter($u['passkeys'] ?? [], function ($k) use ($id) { return $k['id'] !== $id; })); return $u; });
}
function pk_public($u) {
    $l = [];
    foreach ($u['passkeys'] ?? [] as $k) $l[] = ['id' => $k['id'], 'name' => $k['name'], 'created' => substr($k['created'], 0, 10), 'used' => substr($k['used'], 0, 10)];
    return $l;
}
