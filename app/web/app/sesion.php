<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/respuesta.php';
require_once __DIR__ . '/auth_api.php';   // ip_cliente()

// ============================================================
//  Sesión web: cookie `tareas_sesion` (HttpOnly; Secure; SameSite=Lax; Path=/).
//  En la cookie va un token al azar de 32 bytes (hex); en la tabla session sólo
//  su SHA-256, así que una copia de la base no sirve para entrar. La misma fila
//  vale como Bearer en la API (auth_por_bearer).
//  Además: token CSRF derivado de la sesión y cookie firmada con el estado
//  transitorio del login OIDC (state, nonce, verificador PKCE), para no depender
//  de $_SESSION de PHP.
// ============================================================

const SESION_COOKIE = 'tareas_sesion';
const SESION_DURACION = 30 * 86400;   // la cookie dura 30 días; el cierre real es deleted_at
const SESION_VENCE_DIAS = 30;         // la sesión vale 30 días en el servidor, no sólo en la cookie
const OIDC_COOKIE = 'tareas_oidc';
const OIDC_COOKIE_TTL = 600;          // 10 minutos para completar el login en ITHub

/** Clave para firmar cookies y CSRF (secret_key de la config). Sin ella no se sigue. */
function sesion_secreto(): string {
    $k = (string)(config_app()['secret_key'] ?? '');
    if ($k === '') { throw new RuntimeException('Falta secret_key en la config'); }
    return $k;
}

/** Crea la sesión del usuario (fila en session + cookie si $cookie) y devuelve el token. */
function iniciar_sesion(array $u, bool $cookie = true): string {
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO session (id, user_id, access_token, remote_address, user_agent, created_at, updated_at)
       VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3))',
        [nuevo_id(), $u['id'], hash('sha256', $token), ip_cliente(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000)]);
    if ($cookie) { cookie_encolar(SESION_COOKIE, $token, time() + SESION_DURACION); }
    return $token;
}

/** Cierra la sesión del token (deleted_at) y borra la cookie. */
function cerrar_sesion(string $token): void {
    q('UPDATE session SET deleted_at = UTC_TIMESTAMP(3) WHERE access_token = ? AND deleted_at IS NULL', [hash('sha256', $token)]);
    cookie_encolar(SESION_COOKIE, '', time() - 86400);
}

/** Usuario de la cookie de sesión web (activo, sesión viva) o null. No cuenta fallas: es navegación, no API. */
function usuario_web(): ?array {
    $tok = (string)($_COOKIE[SESION_COOKIE] ?? '');
    return $tok === '' ? null : q1('SELECT u.* FROM session s JOIN user_account u ON u.id = s.user_id
        WHERE s.access_token = ? AND s.deleted_at IS NULL AND u.is_deactivated = 0
        AND s.created_at > UTC_TIMESTAMP(3) - INTERVAL ' . SESION_VENCE_DIAS . ' DAY', [hash('sha256', $tok)]);
}

/** Token CSRF de una sesión: HMAC del token de cookie, sin guardar nada. */
function csrf_token(string $tokenSesion): string {
    return hash_hmac('sha256', 'csrf|' . $tokenSesion, sesion_secreto());
}

function b64url(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function b64url_dec(string $t): string { return (string)base64_decode(strtr($t, '-_', '+/'), true); }

/** Valor firmado para la cookie de estado del login: base64url(json).hmac. */
function cookie_firmar(array $datos): string {
    $p = b64url(json_encode($datos + ['exp' => time() + OIDC_COOKIE_TTL]));
    return $p . '.' . hash_hmac('sha256', $p, sesion_secreto());
}

/** Datos de una cookie firmada, o null si la firma no calza, está rota o venció. */
function cookie_verificar(string $valor): ?array {
    [$p, $firma] = explode('.', $valor, 2) + [1 => ''];
    if ($p === '' || !hash_equals(hash_hmac('sha256', $p, sesion_secreto()), $firma)) { return null; }
    $d = json_decode(b64url_dec($p), true);
    return is_array($d) && ($d['exp'] ?? 0) >= time() ? $d : null;
}
