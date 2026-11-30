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
               WHERE s.access_token = ? AND s.deleted_at IS NULL AND u.is_deactivated = 0', [hash('sha256', $token)]);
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
 * - Cada autenticación válida deja una fila en api_uso.
 */
function usuario_api(): array {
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
    // Cookie de sesión web (la misma tabla session que el Bearer). SameSite=Lax frena el CSRF de otros sitios.
    if ($usuario === null && ($tok = (string)($_COOKIE[SESION_COOKIE] ?? '')) !== '') {
        $hayCredencial = true;
        $usuario = auth_por_bearer($tok);
    }

    if ($usuario === null) {
        if ($hayCredencial) { registrar_falla($ip); }
        error_api(401, 'E_UNAUTHORIZED', 'Access token is missing, invalid or expired');
    }

    $ruta = substr((string)preg_split('/[?#]/', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0], 0, 255);
    q('INSERT INTO api_uso (user_id, ip, ruta, ts) VALUES (?, ?, ?, UTC_TIMESTAMP(3))', [$usuario['id'], $ip, $ruta]);
    return $usuario;
}
