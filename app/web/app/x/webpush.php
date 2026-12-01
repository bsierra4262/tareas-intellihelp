<?php
declare(strict_types=1);

// ============================================================
//  Web Push sin librerías (Plan 3, Task 29): cifrado del mensaje (RFC 8291, cuerpo "aes128gcm" de RFC 8188) y
//  autenticación VAPID del servidor (RFC 8292, JWT ES256). Todo con la extensión openssl de PHP:
//  ECDH P-256 (openssl_pkey_derive), HKDF-SHA256 (hash_hkdf), AES-128-GCM (openssl_encrypt) y ECDSA (openssl_sign).
//  Las claves viajan como base64url: la pública es el punto sin comprimir (65 bytes, 0x04||X||Y) y la privada
//  VAPID el escalar d (32 bytes). Para openssl se arman los PEM a mano (DER de largo fijo para P-256).
//  Puro: sin base ni red (eso es push.php).
// ============================================================

/** Prefijo DER de SubjectPublicKeyInfo para id-ecPublicKey + prime256v1; sigue el BIT STRING con el punto de 65 bytes. */
const WEBPUSH_SPKI_P256 = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

/** Registro único de RFC 8188: el mensaje (con su delimitador y la etiqueta GCM) tiene que entrar en 4096 bytes. */
const WEBPUSH_RS = 4096;

/** Validez del JWT de VAPID (RFC 8292 pide como mucho 24 h). */
const WEBPUSH_VAPID_SEG = 12 * 3600;

function b64u_cod(string $b): string {
    return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
}

/** base64url (con o sin relleno) -> bytes; null si no es base64url válido. */
function b64u_dec(string $s): ?string {
    if (!preg_match('/^[A-Za-z0-9_-]*={0,2}$/D', $s)) { return null; }
    $r = base64_decode(strtr(rtrim($s, '='), '-_', '+/'), true);
    return $r === false ? null : $r;
}

/** ¿Es un punto P-256 sin comprimir (0x04 || X || Y, 65 bytes)? La curva la verifica openssl al usarlo. */
function webpush_es_punto(?string $p): bool {
    return $p !== null && strlen($p) === 65 && $p[0] === "\x04";
}

/** PEM de clave pública a partir del punto sin comprimir. */
function webpush_pem_publica(string $punto): string {
    if (!webpush_es_punto($punto)) { throw new InvalidArgumentException('clave pública P-256 inválida'); }
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(WEBPUSH_SPKI_P256) . $punto), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** PEM (SEC1 "EC PRIVATE KEY") a partir del escalar d (32 bytes) y su punto público. */
function webpush_pem_privada(string $d, string $punto): string {
    if (strlen($d) !== 32 || !webpush_es_punto($punto)) { throw new InvalidArgumentException('clave privada P-256 inválida'); }
    // SEQUENCE { INTEGER 1, OCTET STRING d, [0] OID prime256v1, [1] BIT STRING punto }
    $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $punto;
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

/** Punto sin comprimir de una clave EC de openssl. */
function webpush_punto_de(OpenSSLAsymmetricKey $k): string {
    $ec = openssl_pkey_get_details($k)['ec'] ?? null;
    if (!is_array($ec) || !isset($ec['x'], $ec['y'])) { throw new RuntimeException('no es una clave EC'); }
    return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
}

/**
 * Clave P-256 nueva. El PHP de Windows no trae openssl.cnf y openssl_pkey_new falla sin él: en ese caso se reintenta
 * con uno mínimo en la carpeta temporal (en el hosting no hace falta).
 */
function webpush_clave_nueva(): OpenSSLAsymmetricKey {
    $opciones = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
    $k = openssl_pkey_new($opciones);
    if ($k === false) {
        while (openssl_error_string() !== false) {}   // vacía la cola de errores del intento anterior
        // default_bits: sin él, PHP toma 0 bits y corta antes de mirar que es EC.
        $cnf = sys_get_temp_dir() . '/tareas_webpush_openssl.cnf';
        if (!is_file($cnf)) { @file_put_contents($cnf, "[req]\ndistinguished_name=dn\ndefault_bits=2048\n[dn]\n"); }
        $k = openssl_pkey_new($opciones + ['config' => $cnf]);
    }
    if ($k === false) { throw new RuntimeException('openssl no pudo generar la clave: ' . (string)openssl_error_string()); }
    return $k;
}

/** Par P-256 nuevo: ['publica' => b64u del punto, 'privada' => b64u de d]. Lo usa bin/generar_vapid.php. */
function webpush_generar_par(): array {
    $k = webpush_clave_nueva();
    $ec = openssl_pkey_get_details($k)['ec'];
    return ['publica' => b64u_cod(webpush_punto_de($k)), 'privada' => b64u_cod(str_pad($ec['d'], 32, "\0", STR_PAD_LEFT))];
}

/**
 * Cuerpo cifrado (RFC 8291 sobre RFC 8188 "aes128gcm", un solo registro) de $payload para la suscripción
 * ($p256dhB64u = clave pública del navegador, $authB64u = su secreto de 16 bytes). Los dos últimos parámetros
 * (clave efímera en PEM y sal de 16 bytes) son sólo para reproducir el vector del RFC: en uso real van null y
 * se generan nuevos en cada mensaje. Tira InvalidArgumentException si la suscripción no sirve.
 */
function webpush_cifrar(string $payload, string $p256dhB64u, string $authB64u, ?string $privEfimeraPem = null, ?string $sal = null): string {
    $uaPublica = b64u_dec($p256dhB64u);
    $auth = b64u_dec($authB64u);
    if (!webpush_es_punto($uaPublica)) { throw new InvalidArgumentException('p256dh inválida'); }
    if ($auth === null || strlen($auth) !== 16) { throw new InvalidArgumentException('auth inválido'); }
    // El registro: payload || 0x02 (último registro, sin relleno) cifrado + 16 de etiqueta; la cabecera son 86 bytes.
    if (strlen($payload) + 1 + 16 + 86 > WEBPUSH_RS) { throw new InvalidArgumentException('mensaje demasiado largo'); }
    $sal ??= random_bytes(16);
    if (strlen($sal) !== 16) { throw new InvalidArgumentException('la sal son 16 bytes'); }

    $efimera = $privEfimeraPem === null
        ? webpush_clave_nueva()
        : openssl_pkey_get_private($privEfimeraPem);
    if ($efimera === false) { throw new RuntimeException('clave efímera: ' . (string)openssl_error_string()); }
    $asPublica = webpush_punto_de($efimera);
    $navegador = openssl_pkey_get_public(webpush_pem_publica($uaPublica));
    if ($navegador === false) { throw new InvalidArgumentException('p256dh no es un punto de P-256'); }
    $secreto = openssl_pkey_derive($navegador, $efimera, 32);
    if ($secreto === false) { throw new RuntimeException('ECDH: ' . (string)openssl_error_string()); }

    // RFC 8291 §3.4: IKM = HKDF(auth, ecdh, "WebPush: info" 0x00 ua_public as_public, 32)
    $ikm = hash_hkdf('sha256', $secreto, 32, "WebPush: info\0" . $uaPublica . $asPublica, $auth);
    // RFC 8188 §2.2 y §2.3
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);
    $etiqueta = '';
    $cifrado = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $etiqueta, '', 16);
    if ($cifrado === false) { throw new RuntimeException('AES-GCM: ' . (string)openssl_error_string()); }
    // Cabecera: sal (16) || rs (uint32) || idlen (1) || keyid (la pública efímera)
    return $sal . pack('N', WEBPUSH_RS) . chr(strlen($asPublica)) . $asPublica . $cifrado . $etiqueta;
}

/** Entero DER (con su 0x00 de signo o ceros de más) -> 32 bytes. */
function webpush_entero_32(string $v): string {
    $v = ltrim($v, "\0");
    if (strlen($v) > 32) { throw new InvalidArgumentException('entero de firma demasiado largo'); }
    return str_pad($v, 32, "\0", STR_PAD_LEFT);
}

/** Firma ECDSA DER (SEQUENCE { INTEGER r, INTEGER s }) -> R||S de 64 bytes (JWS ES256). */
function webpush_der_a_rs(string $der): string {
    $i = 0;
    $leerLargo = function () use ($der, &$i): int {
        $l = ord($der[$i++] ?? "\0");
        if ($l & 0x80) {
            $n = $l & 0x7f;
            $l = 0;
            for ($k = 0; $k < $n; $k++) { $l = ($l << 8) | ord($der[$i++] ?? "\0"); }
        }
        return $l;
    };
    if (($der[$i++] ?? '') !== "\x30") { throw new InvalidArgumentException('firma DER inválida'); }
    $leerLargo();
    $partes = [];
    foreach ([0, 1] as $_) {
        if (($der[$i++] ?? '') !== "\x02") { throw new InvalidArgumentException('firma DER inválida'); }
        $l = $leerLargo();
        $partes[] = webpush_entero_32(substr($der, $i, $l));
        $i += $l;
    }
    return $partes[0] . $partes[1];
}

/** R||S (64 bytes) -> firma DER (para openssl_verify). */
function webpush_rs_a_der(string $rs): string {
    if (strlen($rs) !== 64) { throw new InvalidArgumentException('firma R||S inválida'); }
    $entero = function (string $v): string {
        $v = ltrim($v, "\0");
        if ($v === '' || (ord($v[0]) & 0x80)) { $v = "\0" . $v; }
        return "\x02" . chr(strlen($v)) . $v;
    };
    $cuerpo = $entero(substr($rs, 0, 32)) . $entero(substr($rs, 32));
    return "\x30" . chr(strlen($cuerpo)) . $cuerpo;
}

/**
 * Valor de la cabecera Authorization de VAPID (RFC 8292): "vapid t=<JWT ES256>, k=<pública>".
 * $cfg = ['publica' => b64u del punto, 'privada' => b64u de d, 'sujeto' => 'mailto:…' o https]. aud = origen del
 * endpoint (esquema, host y puerto si no es el de siempre); exp = $ahora + 12 h.
 */
function webpush_vapid(string $endpoint, array $cfg, int $ahora): string {
    $p = parse_url($endpoint);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') === '') { throw new InvalidArgumentException('endpoint inválido'); }
    $aud = 'https://' . $p['host'] . (isset($p['port']) && (int)$p['port'] !== 443 ? ':' . (int)$p['port'] : '');
    $publica = b64u_dec((string)($cfg['publica'] ?? ''));
    $d = b64u_dec((string)($cfg['privada'] ?? ''));
    if (!webpush_es_punto($publica) || $d === null || strlen($d) !== 32) { throw new InvalidArgumentException('claves VAPID inválidas'); }
    $json = fn(array $x) => b64u_cod(json_encode($x, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $datos = $json(['typ' => 'JWT', 'alg' => 'ES256']) . '.'
        . $json(['aud' => $aud, 'exp' => $ahora + WEBPUSH_VAPID_SEG, 'sub' => (string)($cfg['sujeto'] ?? '')]);
    $clave = openssl_pkey_get_private(webpush_pem_privada($d, $publica));
    if ($clave === false || !openssl_sign($datos, $firma, $clave, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('VAPID: no se pudo firmar: ' . (string)openssl_error_string());
    }
    return 'vapid t=' . $datos . '.' . b64u_cod(webpush_der_a_rs($firma)) . ', k=' . b64u_cod($publica);
}
