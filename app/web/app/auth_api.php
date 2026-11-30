<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/respuesta.php';
require_once __DIR__ . '/sesion.php';

// ============================================================
//  Autenticación de la API + límite de intentos fallidos por IP.
//  Orden de credenciales: X-API-Key -> Authorization: Bearer -> cookie de sesión web.
//  Todo el tiempo se maneja en UTC desde la propia base (UTC_TIMESTAMP), así no
//  depende de la zona horaria de cada conexión.
// ============================================================

const AUTH_MAX_FALLAS = 20;      // fallas permitidas por IP...
const AUTH_VENTANA_MIN = 10;     // ...dentro de esta ventana (minutos)
const USO_RETENCION_DIAS = 90;   // api_uso guarda esta cantidad de días
const USO_PURGA_UNA_DE = 100;    // se purga en 1 de cada N llamadas registradas

/** IP del cliente. Hostinger no pone proxy delante que haya que creer: sólo REMOTE_ADDR. */
function ip_cliente(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** ¿Esta IP ya juntó AUTH_MAX_FALLAS fallas dentro de la ventana? */
function bloqueada(string $ip): bool {
    $n = (int)qv('SELECT COUNT(*) FROM api_falla WHERE ip = ? AND ts > UTC_TIMESTAMP(3) - INTERVAL ' . AUTH_VENTANA_MIN . ' MINUTE', [$ip]);
    return $n >= AUTH_MAX_FALLAS;
}

/** Anota una falla de autenticación y, de paso, purga las de más de la ventana. */
function registrar_falla(string $ip): void {
    q('DELETE FROM api_falla WHERE ts < UTC_TIMESTAMP(3) - INTERVAL ' . AUTH_VENTANA_MIN . ' MINUTE');
    q('INSERT INTO api_falla (ip, ts) VALUES (?, UTC_TIMESTAMP(3))', [$ip]);
}

/** Fila de user_account activo que corresponde a la API key, o null. */
function auth_por_api_key(string $clave): ?array {
    return q1('SELECT * FROM user_account WHERE api_key_hash = ? AND is_deactivated = 0', [hash('sha256', $clave)]);
}

/** Fila de user_account activo dueño de la sesión con ese token (se guarda su sha256), o null. */
function auth_por_bearer(string $token): ?array {
    return q1('SELECT u.* FROM session s JOIN user_account u ON u.id = s.user_id
               WHERE s.access_token = ? AND s.deleted_at IS NULL AND u.is_deactivated = 0
               AND s.created_at > UTC_TIMESTAMP(3) - INTERVAL ' . SESION_VENCE_DIAS . ' DAY', [hash('sha256', $token)]);
}

/** Token del header Authorization: Bearer (con o sin el prefijo REDIRECT_ de FastCGI), o null. */
function auth_bearer_del_request(): ?string {
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    return preg_match('/^Bearer\s+(\S+)\s*$/i', $h, $m) ? $m[1] : null;
}

/**
 * Usuario que llama a la API (fila de user_account) o corta con 401/429.
 * - IP con demasiadas fallas: 429 antes de mirar nada (corta la fuerza bruta aunque venga una clave buena).
 * - Credencial presente pero mala: cuenta como falla. Sin credenciales: 401 sin contar.
 * - Cada autenticación válida por API key o Bearer deja una fila en api_uso (la cookie del navegador no:
 *   es la web, no el bot), y de vez en cuando se purgan las viejas.
 */
function usuario_api(): array {
    // Llamadas internas (api_interna: automatizaciones, correo a tablero): el usuario ya viene resuelto, sin CSRF
    // ni api_uso. Ningún request HTTP puede setear este global.
    if (is_array($GLOBALS['_usuario_forzado'] ?? null)) { return $GLOBALS['_usuario_forzado']; }
    $ip = ip_cliente();
    if (bloqueada($ip)) {
        error_api(429, 'E_TOO_MANY_REQUESTS', 'Too many requests');
    }

    $hayCredencial = false;
    $usuario = null;

    $clave = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($clave !== '') {
        $hayCredencial = true;
        $usuario = auth_por_api_key($clave);
    }
    if ($usuario === null && ($token = auth_bearer_del_request()) !== null) {
        $hayCredencial = true;
        $usuario = auth_por_bearer($token);
    }
    // Cookie de sesión web (misma tabla session que el Bearer). Una cookie vieja o inválida NO cuenta como
    // falla (sólo da 401): si no, un navegador con sesión cerrada bloquearía la IP compartida de la oficina.
    $porCookie = false;
    if ($usuario === null && ($tok = (string)($_COOKIE[SESION_COOKIE] ?? '')) !== '') {
        $usuario = auth_por_bearer($tok);
        $porCookie = $usuario !== null;
    }
    // Con cookie, los métodos que escriben exigen CSRF: token propio y Origin (si viene) igual al de base_url.
    // Las cookies de *.intellihelp.tech son same-site, así que SameSite=Lax solo no alcanza.
    if ($porCookie && !in_array(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)) {
        $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $origen = $_SERVER['HTTP_ORIGIN'] ?? null;
        $b = parse_url((string)(config_app()['base_url'] ?? ''));
        $propio = isset($b['scheme'], $b['host']) ? $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '') : '';
        if ($csrf === '' || !hash_equals(csrf_token($_COOKIE[SESION_COOKIE]), $csrf)
            || ($origen !== null && ($propio === '' || $origen !== $propio))) {
            error_api(403, 'E_FORBIDDEN', 'CSRF token missing or invalid');
        }
    }

    if ($usuario === null) {
        if ($hayCredencial) { registrar_falla($ip); }
        error_api(401, 'E_UNAUTHORIZED', 'Access token is missing, invalid or expired');
    }

    if (!$porCookie) {
        $ruta = substr((string)preg_split('/[?#]/', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0], 0, 255);
        q('INSERT INTO api_uso (user_id, ip, ruta, ts) VALUES (?, ?, ?, UTC_TIMESTAMP(3))', [$usuario['id'], $ip, $ruta]);
        purgar_api_uso_a_veces();
    }
    return $usuario;
}

/**
 * Usuario de la API si trae credenciales válidas; null si no trae o no valen (rutas públicas que
 * muestran algo más a quien está autenticado). Una credencial mala cuenta como falla y el 429 sigue subiendo.
 */
function usuario_api_opcional(): ?array {
    try {
        return usuario_api();
    } catch (RespuestaApi $r) {
        if ($r->status === 401) { return null; }
        throw $r;
    }
}

/** Borra de api_uso lo anterior a USO_RETENCION_DIAS. Devuelve cuántas filas borró. */
function purgar_api_uso(): int {
    return q('DELETE FROM api_uso WHERE ts < UTC_TIMESTAMP(3) - INTERVAL ' . USO_RETENCION_DIAS . ' DAY')->rowCount();
}

/**
 * Purga api_uso en 1 de cada $unaDe llamadas. Un error al purgar (tabla bloqueada, etc.) va al log y nunca rompe
 * el request que lo disparó. $purga reemplaza a purgar_api_uso() en las pruebas.
 */
function purgar_api_uso_a_veces(int $unaDe = USO_PURGA_UNA_DE, ?callable $purga = null): void {
    if (random_int(1, max(1, $unaDe)) !== 1) { return; }
    try {
        ($purga ?? 'purgar_api_uso')();
    } catch (Throwable $e) {
        error_log('purgar_api_uso: ' . $e->getMessage());
    }
}
