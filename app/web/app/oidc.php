<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/respuesta.php';
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/validar.php';   // cuerpo_request (back-channel logout)
require_once __DIR__ . '/pages/inicio.php';
require_once __DIR__ . '/pages/app.php';   // volver_seguro()

// ============================================================
//  Ingreso web con ITHub (OpenID Connect, Authorization Code + PKCE S256).
//  ITHub (ithub-portal) ofrece: {issuer}/oauth/authorize, /oauth/token (client_secret_basic
//  o client_secret_post), /oauth/userinfo (Bearer o access_token por POST), /oauth/logout.
//  Soporta PKCE S256 y nonce (va en el id_token). Los roles vienen en `roles` (lista).
//  Flujo: GET / -> authorize; ITHub vuelve a /oidc-callback; se cambia el code por
//  tokens, se lee userinfo (como Planka: claims desde userinfo), se resuelve el usuario
//  y se abre la sesión. Los pedidos a ITHub pasan por oidc_http(), reemplazable en tests
//  con $GLOBALS['_oidc_http'].
// ============================================================

/** Config OIDC con defaults de ITHub. */
function oidc_cfg(): array {
    $c = (array)(config_app()['oidc'] ?? []);
    $c['issuer'] = rtrim((string)($c['issuer'] ?? '') ?: 'https://ithub.intellihelp.tech', '/');
    $c['scopes'] = (string)($c['scopes'] ?? '') ?: 'openid email profile';
    $c['roles_attribute'] = (string)($c['roles_attribute'] ?? '') ?: 'roles';
    foreach (['admin_roles' => 'admin', 'project_owner_roles' => 'responsable', 'board_user_roles' => 'usuario'] as $k => $def) {
        $c[$k] = !empty($c[$k]) ? (array)$c[$k] : [$def];
    }
    return $c;
}

/** URL de vuelta registrada en ITHub. */
function oidc_redirect_uri(): string {
    return rtrim((string)(config_app()['base_url'] ?? ''), '/') . '/oidc-callback';
}

/**
 * POST de formulario a ITHub (o GET con $get, como el JWKS); devuelve el JSON decodificado ([] si no hay conexión
 * o la respuesta no es JSON). Reemplazable con $GLOBALS['_oidc_http'] (callable($url, $form, $get)).
 */
function oidc_http(string $url, array $form, bool $get = false): array {
    if (isset($GLOBALS['_oidc_http'])) { return ($GLOBALS['_oidc_http'])($url, $form, $get); }
    $ch = curl_init($url);
    $opciones = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ];
    if (!$get) { $opciones += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)]; }
    curl_setopt_array($ch, $opciones);
    $res = curl_exec($ch);
    curl_close($ch);
    return is_string($res) ? (json_decode($res, true) ?: []) : [];
}

/** Lee una clave con puntos ('a.b') de los claims, como _.get de Planka. */
function oidc_claim(array $claims, string $ruta): mixed {
    foreach (explode('.', $ruta) as $k) {
        if (!is_array($claims) || !array_key_exists($k, $claims)) { return null; }
        $claims = $claims[$k];
    }
    return $claims;
}

/** Rol de Planka según los claims (admin > projectOwner > boardUser), o null si no corresponde ninguno. */
function oidc_rol(array $claims): ?string {
    $cfg = oidc_cfg();
    $roles = oidc_claim($claims, $cfg['roles_attribute']);
    if (!is_array($roles)) { return null; }
    foreach (['admin' => 'admin_roles', 'projectOwner' => 'project_owner_roles', 'boardUser' => 'board_user_roles'] as $rol => $k) {
        if (in_array('*', $cfg[$k], true) || array_intersect($cfg[$k], $roles)) { return $rol; }
    }
    return null;
}

/**
 * Chequeos del id_token (sin firma): iss igual al issuer sin importar la barra final, aud string o lista
 * que incluya el client_id, y exp (si viene) no vencido, con 60 s de tolerancia de reloj.
 */
function oidc_id_token_valido(array $idc, string $issuer, string $clientId): bool {
    if (rtrim((string)($idc['iss'] ?? ''), '/') !== rtrim($issuer, '/')) { return false; }
    $aud = $idc['aud'] ?? null;
    if (!(is_string($aud) ? $aud === $clientId : (is_array($aud) && in_array($clientId, $aud, true)))) { return false; }
    if (array_key_exists('exp', $idc) && (!is_numeric($idc['exp']) || (float)$idc['exp'] < time() - 60)) { return false; }
    return true;
}

/** Nombre del usuario: name -> preferred_username -> parte local del correo (ITHub manda name; esto es por si falta). */
function oidc_nombre(array $claims): string {
    $email = trim((string)($claims['email'] ?? ''));
    $nombre = trim((string)($claims['name'] ?? ''));
    if ($nombre === '') { $nombre = trim((string)($claims['preferred_username'] ?? '')); }
    if ($nombre === '' && str_contains($email, '@')) { $nombre = trim(explode('@', $email, 2)[0]); }
    return $nombre;
}

/**
 * Chequeos de los claims antes de crear o enlazar un usuario. Devuelve null si están bien o
 * ['status', 'titulo', 'detalle', 'motivo' => 'faltan'|'sin_verificar'|'sin_rol'] si no.
 * El correo se usa para enlazar con un usuario existente y para crear uno nuevo, así que tiene que
 * venir verificado. ITHub (ithub-portal, oidc_claims_usuario) siempre manda email_verified = true: sus
 * correos son de Google Workspace, ya verificados al ingresar a ITHub. Se exige el claim igual, por si
 * algún día cambia el proveedor.
 */
function oidc_claims_invalidos(array $claims, string $sub): ?array {
    $email = trim((string)($claims['email'] ?? ''));
    if ($sub === '' || $email === '' || oidc_nombre($claims) === '') {
        return ['status' => 400, 'titulo' => 'Faltan datos', 'detalle' => 'ITHub no mandó el identificador, el correo o el nombre.', 'motivo' => 'faltan'];
    }
    if (($claims['email_verified'] ?? null) !== true) {
        return ['status' => 403, 'titulo' => 'Correo sin verificar', 'detalle' => 'ITHub no confirmó que tu correo esté verificado.', 'motivo' => 'sin_verificar'];
    }
    if (oidc_rol($claims) === null) {
        return ['status' => 403, 'titulo' => 'Sin acceso', 'detalle' => 'Tu cuenta de ITHub no tiene un rol para esta aplicación. Pedile acceso a un administrador.', 'motivo' => 'sin_rol'];
    }
    return null;
}

/** Corta con una página de error. */
function oidc_error(int $status, string $titulo, string $detalle): never {
    pagina($status, pagina_html($titulo, '<h1>' . h($titulo) . '</h1><p>' . h($detalle)
        . '</p><p><a class="boton" href="/">Volver a intentar</a></p>'));
}

/**
 * Resuelve (y crea o sincroniza) el usuario de un ingreso OIDC. Corta con 403 si no
 * tiene ningún rol mapeado, con 403 si el correo no viene verificado y con 400 si faltan sub, email o nombre.
 * Orden (como Planka): vínculo (issuer, sub) -> email sin importar mayúsculas (crea el
 * vínculo) -> usuario nuevo con is_sso_user=1. En cada ingreso actualiza nombre, email
 * (si no es de otro), is_sso_user, is_deactivated=0 y rol (salvo el admin por defecto).
 */
function resolver_usuario_oidc(string $issuer, string $sub, array $claims): array {
    $falla = oidc_claims_invalidos($claims, $sub);
    if ($falla !== null) { oidc_error($falla['status'], $falla['titulo'], $falla['detalle']); }
    $email = trim((string)($claims['email'] ?? ''));
    $nombre = oidc_nombre($claims);
    $rol = oidc_rol($claims);
    $u = null;
    $vinculo = q1('SELECT user_id FROM identity_provider_user WHERE issuer = ? AND sub = ?', [$issuer, $sub]);
    if ($vinculo) { $u = q1('SELECT * FROM user_account WHERE id = ?', [$vinculo['user_id']]); }
    if ($u === null) {
        // Fallback por email: 7 de 8 vínculos migrados son de Google y ITHub trae otro issuer/sub.
        $u = q1('SELECT * FROM user_account WHERE LOWER(email) = LOWER(?)', [$email]);
    }

    if ($u === null) {
        $id = nuevo_id();
        q("INSERT INTO user_account (id, email, role, name, subscribe_to_own_cards, subscribe_to_card_when_commenting,
            turn_off_recent_card_highlighting, enable_favorites_by_default, default_editor_mode, default_home_view,
            default_projects_order, is_sso_user, is_deactivated, created_at)
            VALUES (?, ?, ?, ?, 0, 1, 0, 1, 'wysiwyg', 'groupedProjects', 'byDefault', 1, 0, UTC_TIMESTAMP(3))",
            [$id, $email, $rol, $nombre]);
        $u = q1('SELECT * FROM user_account WHERE id = ?', [$id]);
    }
    if (!$vinculo) {
        q('INSERT IGNORE INTO identity_provider_user (id, user_id, issuer, sub, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(3))',
            [nuevo_id(), $u['id'], $issuer, $sub]);
    }

    // Sincronización de cada ingreso (el IdP manda).
    $cambios = ['name' => $nombre, 'is_sso_user' => 1, 'is_deactivated' => 0];
    $otro = q1('SELECT id FROM user_account WHERE LOWER(email) = LOWER(?) AND id <> ?', [$email, $u['id']]);
    if ($otro === null) { $cambios['email'] = $email; }
    $admDefecto = (string)(config_app()['admin_defecto_email'] ?? '');
    if ($admDefecto === '' || strcasecmp($u['email'], $admDefecto) !== 0) { $cambios['role'] = $rol; }
    $set = [];
    foreach ($cambios as $col => $v) { $set[] = "$col = ?"; }
    q('UPDATE user_account SET ' . implode(', ', $set) . ', updated_at = UTC_TIMESTAMP(3) WHERE id = ?',
        [...array_values($cambios), $u['id']]);
    return q1('SELECT * FROM user_account WHERE id = ?', [$u['id']]);
}

/**
 * Arma la URL de authorize y la cookie firmada con state, nonce y verificador PKCE. Corta con redirección.
 * $volver (ruta propia, ver volver_seguro) se guarda en la cookie para volver ahí después del ingreso.
 */
function oidc_iniciar(?string $volver = null): never {
    $c = oidc_cfg();
    $cli = (string)($c['client_id'] ?? '');
    if ($cli === '' || (string)($c['client_secret'] ?? '') === '') {
        oidc_error(500, 'Ingreso sin configurar', 'Falta configurar el cliente de ITHub.');
    }
    $state = bin2hex(random_bytes(16));
    $nonce = bin2hex(random_bytes(16));
    $ver = b64url(random_bytes(48));
    $datos = ['state' => $state, 'nonce' => $nonce, 'ver' => $ver];
    if (volver_seguro($volver)) { $datos['volver'] = $volver; }
    cookie_encolar(OIDC_COOKIE, cookie_firmar($datos), time() + OIDC_COOKIE_TTL);
    redirigir($c['issuer'] . '/oauth/authorize?' . http_build_query([
        'client_id' => $cli, 'redirect_uri' => oidc_redirect_uri(), 'response_type' => 'code',
        'scope' => $c['scopes'], 'state' => $state, 'nonce' => $nonce,
        'code_challenge' => b64url(hash('sha256', $ver, true)), 'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986));
}

/**
 * Canjea el code en ITHub y valida la respuesta: access_token presente, id_token con el nonce dado, iss, aud y exp
 * (sin firma: llega directo de ITHub por TLS) y userinfo cuyo sub coincide con el del id_token. Sin PKCE si no se
 * pasa verificador. Devuelve ['claims' => ..., 'sub' => ...] o ['error' => 'token'|'userinfo'].
 */
function oidc_canjear(string $code, string $nonce, ?string $verificador = null): array {
    $c = oidc_cfg();
    $form = [
        'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => oidc_redirect_uri(),
        'client_id' => $c['client_id'] ?? '', 'client_secret' => $c['client_secret'] ?? '',
    ];
    if ($verificador !== null && $verificador !== '') { $form['code_verifier'] = $verificador; }
    $tok = oidc_http($c['issuer'] . '/oauth/token', $form);
    $acc = (string)($tok['access_token'] ?? '');
    $idt = explode('.', (string)($tok['id_token'] ?? ''));
    $idc = count($idt) === 3 ? json_decode(b64url_dec($idt[1]), true) : null;
    if ($acc === '' || !is_array($idc)
        || !hash_equals($nonce, (string)($idc['nonce'] ?? ''))
        || !oidc_id_token_valido($idc, $c['issuer'], (string)($c['client_id'] ?? ''))) {
        return ['error' => 'token'];
    }
    $claims = oidc_http($c['issuer'] . '/oauth/userinfo', ['access_token' => $acc]);
    $sub = (string)($claims['sub'] ?? '');
    if ($sub === '' || $sub !== (string)($idc['sub'] ?? '')) { return ['error' => 'userinfo']; }
    return ['claims' => $claims, 'sub' => $sub];
}

/** GET /oidc-callback: valida state, canjea el code, valida el nonce, lee userinfo y abre la sesión. */
function web_oidc_callback(array $p = []): void {
    $c = oidc_cfg();
    $est = cookie_verificar((string)($_COOKIE[OIDC_COOKIE] ?? ''));
    cookie_encolar(OIDC_COOKIE, '', time() - 86400);   // el estado sirve una sola vez
    $state = (string)($_GET['state'] ?? '');
    if ($est === null || $state === '' || !hash_equals((string)$est['state'], $state)) {
        oidc_error(400, 'Ingreso inválido', 'La solicitud de ingreso venció o no es válida. Probá de nuevo.');
    }
    if (isset($_GET['error'])) {
        oidc_error(($_GET['error'] === 'access_denied') ? 403 : 400, 'Ingreso cancelado', 'ITHub no autorizó el ingreso.');
    }
    $code = (string)($_GET['code'] ?? '');
    if ($code === '') { oidc_error(400, 'Ingreso inválido', 'Falta el código de ITHub.'); }

    $canje = oidc_canjear($code, (string)$est['nonce'], (string)$est['ver']);
    if (isset($canje['error'])) {
        oidc_error(400, 'Ingreso inválido', $canje['error'] === 'userinfo'
            ? 'No se pudieron leer tus datos en ITHub.' : 'No se pudo validar la respuesta de ITHub.');
    }
    $claims = $canje['claims'];
    $sub = $canje['sub'];

    iniciar_sesion(resolver_usuario_oidc($c['issuer'], $sub, $claims));
    $volver = $est['volver'] ?? null;
    redirigir(is_string($volver) && volver_seguro($volver) ? $volver : '/');
}

// ============================================================
//  Back-channel logout (OpenID Connect Back-Channel Logout 1.0). ITHub lo anuncia en su discovery
//  (backchannel_logout_supported: true): cuando el usuario sale de ITHub, ITHub hace un POST a
//  /oidc-backchannel-logout con un logout_token (JWT RS256 firmado con sus claves del JWKS) y acá se
//  cierran todas las sesiones de ese usuario. El JWKS se pide por oidc_http (GET) y se guarda
//  JWKS_CACHE_SEG segundos en datos_dir/cache/jwks.json.
// ============================================================

const EVENTO_BACKCHANNEL = 'http://schemas.openid.net/event/backchannel-logout';
const JWKS_CACHE_SEG = 600;          // el JWKS se reusa 10 minutos
const LOGOUT_IAT_FUTURO_SEG = 300;   // iat hasta 5 min adelantado (relojes)
const LOGOUT_IAT_VIEJO_SEG = 600;    // iat de hasta 10 min atrás

/** Archivo del cache del JWKS, o null si no hay datos_dir configurado (entonces no se cachea). */
function oidc_jwks_cache(): ?string {
    $d = rtrim((string)(config_app()['datos_dir'] ?? ''), '/\\');
    return $d === '' ? null : "$d/cache/jwks.json";
}

/**
 * Claves públicas de ITHub ({keys: [...]}); [] si no hay conexión o no es JSON. Usa el cache si tiene menos de
 * JWKS_CACHE_SEG segundos, salvo $refrescar. Un JWKS sin claves no se cachea.
 */
function oidc_jwks(bool $refrescar = false): array {
    $cache = oidc_jwks_cache();
    if (!$refrescar && $cache !== null && is_file($cache) && time() - (int)filemtime($cache) < JWKS_CACHE_SEG) {
        $d = json_decode((string)file_get_contents($cache), true);
        if (is_array($d) && !empty($d['keys'])) { return $d; }
    }
    $c = oidc_cfg();
    $d = oidc_http((string)($c['jwks_uri'] ?? '') ?: $c['issuer'] . '/oauth/jwks', [], true);
    if (!empty($d['keys']) && is_array($d['keys']) && $cache !== null) {
        if (is_dir(dirname($cache)) || @mkdir(dirname($cache), 0775, true)) {
            // Escritura atómica: otro request nunca lee un JSON a medias.
            $tmp = $cache . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, json_encode($d)) !== false) { @rename($tmp, $cache); } else { @unlink($tmp); }
        }
    }
    return $d;
}

/** Largo DER (forma corta o larga). */
function der_largo(int $n): string {
    if ($n < 0x80) { return chr($n); }
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}

/** INTEGER DER positivo a partir de sus bytes big-endian. */
function der_entero(string $bytes): string {
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '' || (ord($bytes[0]) & 0x80)) { $bytes = "\0" . $bytes; }
    return "\x02" . der_largo(strlen($bytes)) . $bytes;
}

/** PEM de una clave pública RSA de un JWK (n, e en base64url); null si no es una clave RSA usable. */
function jwk_a_pem(array $jwk): ?string {
    if (($jwk['kty'] ?? '') !== 'RSA' || !is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null)) { return null; }
    $n = b64url_dec($jwk['n']);
    $e = b64url_dec($jwk['e']);
    if ($n === '' || $e === '') { return null; }
    $rsa = der_entero($n) . der_entero($e);
    $rsa = "\x30" . der_largo(strlen($rsa)) . $rsa;
    $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";   // rsaEncryption + NULL
    $bits = "\x03" . der_largo(strlen($rsa) + 1) . "\0" . $rsa;
    $spki = "\x30" . der_largo(strlen($alg . $bits)) . $alg . $bits;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Claves del JWKS que pueden firmar un token con ese kid (todas las de firma si no hay kid). */
function jwks_candidatas(array $jwks, ?string $kid): array {
    return array_values(array_filter((array)($jwks['keys'] ?? []), fn($k) => is_array($k)
        && ($kid === null || ($k['kid'] ?? null) === $kid) && (!isset($k['use']) || $k['use'] === 'sig')));
}

/**
 * Valida un logout_token. Devuelve ['claims' => ...] o ['error' => 'token'|'jwks'] ('jwks' = no se pudo leer el JWKS
 * de ITHub: no es culpa del que llama). Exige: RS256 con una clave del JWKS (la del kid, si viene), iss igual al
 * issuer, aud con el client_id, exp numérico y no vencido (60 s de tolerancia), iat entre 10 min atrás y 5 min
 * adelante, events con la clave de back-channel logout, sin nonce y con sub (no se guarda el sid).
 */
function oidc_validar_logout_token(string $jwt): array {
    $partes = explode('.', $jwt);
    if (count($partes) !== 3) { return ['error' => 'token']; }
    [$h64, $p64, $f64] = $partes;
    $cab = json_decode(b64url_dec($h64), true);
    $claims = json_decode(b64url_dec($p64), true);
    $firma = b64url_dec($f64);
    if (!is_array($cab) || !is_array($claims) || $firma === '' || ($cab['alg'] ?? '') !== 'RS256') { return ['error' => 'token']; }

    $c = oidc_cfg();
    $cliente = (string)($c['client_id'] ?? '');
    $ahora = time();
    if ($cliente === '' || !is_numeric($claims['exp'] ?? null) || !oidc_id_token_valido($claims, $c['issuer'], $cliente)) { return ['error' => 'token']; }
    $iat = $claims['iat'] ?? null;
    if (!is_numeric($iat) || $iat > $ahora + LOGOUT_IAT_FUTURO_SEG || $iat < $ahora - LOGOUT_IAT_VIEJO_SEG) { return ['error' => 'token']; }
    if (array_key_exists('nonce', $claims)) { return ['error' => 'token']; }
    if (!is_array($claims['events'] ?? null) || !array_key_exists(EVENTO_BACKCHANNEL, $claims['events'])) { return ['error' => 'token']; }
    if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') { return ['error' => 'token']; }

    $kid = isset($cab['kid']) ? (string)$cab['kid'] : null;
    $jwks = oidc_jwks();
    $claves = jwks_candidatas($jwks, $kid);
    if ($claves === []) {
        // kid desconocido (ITHub rotó sus claves) o cache vacío: se vuelve a pedir una sola vez.
        $jwks = oidc_jwks(true);
        $claves = jwks_candidatas($jwks, $kid);
    }
    if (empty($jwks['keys'])) { return ['error' => 'jwks']; }
    foreach ($claves as $jwk) {
        $pem = jwk_a_pem($jwk);
        if ($pem !== null && openssl_verify("$h64.$p64", $firma, $pem, OPENSSL_ALGO_SHA256) === 1) { return ['claims' => $claims]; }
    }
    return ['error' => 'token'];
}

/**
 * POST /oidc-backchannel-logout {logout_token} (formulario, lo manda ITHub servidor a servidor): cierra todas
 * las sesiones del usuario vinculado al sub. 200 si el token vale (aunque no haya sesiones), 400 si no.
 * Un token malo cuenta como falla de la IP (429 al pasarse, como el ingreso de la API); si el JWKS de ITHub no
 * se pudo leer, 503 sin contar falla: ITHub reintenta.
 */
function web_oidc_backchannel_logout(array $p = []): never {
    $ip = ip_cliente();
    if (bloqueada($ip)) { error_api(429, 'E_TOO_MANY_REQUESTS', 'Too many requests'); }
    $tok = cuerpo_request()['logout_token'] ?? null;
    $v = is_string($tok) ? oidc_validar_logout_token($tok) : ['error' => 'token'];
    if (($v['error'] ?? null) === 'jwks') {
        json(503, ['error' => 'temporarily_unavailable', 'error_description' => 'Unable to fetch the issuer keys']);
    }
    if (isset($v['error'])) {
        registrar_falla($ip);
        json(400, ['error' => 'invalid_request', 'error_description' => 'Invalid logout_token']);
    }
    q('UPDATE session SET deleted_at = UTC_TIMESTAMP(3)
       WHERE deleted_at IS NULL AND user_id IN (SELECT user_id FROM identity_provider_user WHERE issuer = ? AND sub = ?)',
        [oidc_cfg()['issuer'], $v['claims']['sub']]);
    // Sus suscripciones push (Task 29) también: salió de ITHub, sus navegadores dejan de recibir avisos. Nunca rompe el
    // logout: si falla (p. ej. la app subida antes que la migración 007), las sesiones ya quedaron cerradas.
    try {
        q('DELETE FROM x_push WHERE user_id IN (SELECT user_id FROM identity_provider_user WHERE issuer = ? AND sub = ?)',
            [oidc_cfg()['issuer'], $v['claims']['sub']]);
    } catch (Throwable $e) {
        error_log('web_oidc_backchannel_logout x_push: ' . $e->getMessage());
    }
    json(200, []);
}
