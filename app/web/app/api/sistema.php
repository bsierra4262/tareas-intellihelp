<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/usuarios.php';
require_once __DIR__ . '/webhooks.php';   // alcance_webhook
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../oidc.php';

// ============================================================
//  Bootstrap, config, términos y access tokens (bootstrap/, config/, terms/, access-tokens/,
//  _internal/ de Planka). El ingreso es solo por ITHub (OIDC forzado) y el SMTP vive en la config
//  del servidor, no en la base.
// ============================================================

/** Versión de Planka que se imita (config/version.js). */
const VERSION_PLANKA = '2.1.1';

/** Rutas que no exigen credenciales (policies.js de Planka, más swagger y docs propios). Formato "MÉTODO patrón". */
const RUTAS_PUBLICAS = [
    'GET /api/bootstrap', 'GET /api/terms', 'POST /api/access-tokens', 'POST /api/access-tokens/exchange-with-oidc',
    'POST /api/access-tokens/debug-oidc', 'POST /api/access-tokens/accept-terms', 'POST /api/access-tokens/revoke-pending-token',
    'GET /swagger.json', 'GET /api/docs',
];

// ---------- bootstrap y términos ----------

/** Bloque `oidc` del bootstrap (getBootstrap del hook oidc): null si el cliente no está configurado. */
function bootstrap_oidc(): ?array {
    $c = oidc_cfg();
    if ((string)($c['client_id'] ?? '') === '') { return null; }
    return [
        'authorizationUrl' => $c['issuer'] . '/oauth/authorize?' . http_build_query([
            'client_id' => $c['client_id'], 'redirect_uri' => oidc_redirect_uri(),
            'response_type' => 'code', 'scope' => $c['scopes'],
        ], '', '&', PHP_QUERY_RFC3986),
        'endSessionUrl' => $c['issuer'] . '/oauth/logout',
        'isEnforced' => true,
    ];
}

/** Idiomas de los términos (archivos app/web/app/terminos/<idioma>.md), ordenados. */
function terminos_idiomas(): array {
    $l = array_map(fn($f) => basename($f, '.md'), glob(__DIR__ . '/../terminos/*.md') ?: []);
    sort($l);
    return $l;
}

/** Idioma por defecto de los términos: es-ES si existe, si no el primero. */
function terminos_idioma_defecto(): string {
    $l = terminos_idiomas();
    return in_array('es-ES', $l, true) ? 'es-ES' : $l[0];
}

/** Contenido de los términos en un idioma. */
function terminos_contenido(string $idioma): string {
    return (string)file_get_contents(__DIR__ . "/../terminos/$idioma.md");
}

/** Firma de los términos vigentes: SHA-256 del texto del idioma por defecto. */
function terminos_firma(): string {
    return hash('sha256', terminos_contenido(terminos_idioma_defecto()));
}

/** GET /api/bootstrap (pública; un admin ve además el límite de usuarios activos). */
function api_bootstrap(array $params): never {
    $u = usuario_api_opcional();
    $item = ['oidc' => bootstrap_oidc(), 'termsLanguages' => terminos_idiomas(), 'version' => VERSION_PLANKA];
    if ($u !== null && es_admin($u)) { $item['activeUsersLimit'] = null; }
    json(200, ['item' => $item]);
}

/** GET /api/terms?language= (pública) */
function api_terminos(array $params): never {
    $idioma = (string)($_GET['language'] ?? '');
    if (!in_array($idioma, terminos_idiomas(), true)) { $idioma = terminos_idioma_defecto(); }
    json(200, ['item' => ['language' => $idioma, 'content' => terminos_contenido($idioma), 'signature' => terminos_firma()]]);
}

// ---------- config ----------

/** Admin que hace el pedido; a cualquier otro, 404 pelado (is-admin). */
function admin_config(): array {
    $u = usuario_api();
    if (!es_admin($u)) { no_encontrado_pelado(); }
    return $u;
}

/** Fila principal de config (id 1); la crea si no existe (Config.qm.getOneMain). */
function config_principal(): array {
    q('INSERT IGNORE INTO config (id, smtp_secure, smtp_tls_reject_unauthorized, created_at) VALUES (1, 0, 1, UTC_TIMESTAMP(3))');
    return q1('SELECT * FROM config WHERE id = 1');
}

/** Claves de config que se exponen: las de Planka sin los smtp* (present-one.js con SMTP_HOST), que son de la config del servidor. */
const CAMPOS_CONFIG_PUBLICOS = ['id', 'createdAt', 'updatedAt'];

/** Config presentada con lista blanca: una columna nueva de la tabla nunca sale sola por la API. */
function presentar_config(array $fila): array {
    return array_intersect_key(presentar('config', $fila), array_flip(CAMPOS_CONFIG_PUBLICOS));
}

/** GET /api/config */
function api_config_ver(array $params): never {
    admin_config();
    json(200, ['item' => presentar_config(config_principal())]);
}

/** PATCH /api/config: valida los campos como Planka, pero no guarda el SMTP (es de la config del servidor). */
function api_config_actualizar(array $params): never {
    $u = admin_config();
    $texto = ['max' => 256, 'noVacio' => true, 'nulo' => true];
    leer_entrada($params, [
        'smtpHost' => $texto,
        'smtpPort' => ['tipo' => 'number', 'min' => 0, 'nulo' => true, 'custom' => fn($v) => $v <= 65535],
        'smtpName' => $texto,
        'smtpSecure' => ['tipo' => 'boolean'],
        'smtpTlsRejectUnauthorized' => ['tipo' => 'boolean'],
        'smtpUser' => $texto,
        'smtpPassword' => $texto,
        'smtpFrom' => $texto,
    ]);
    config_principal();
    q('UPDATE config SET updated_at = UTC_TIMESTAMP(3) WHERE id = 1');
    $item = presentar_config(q1('SELECT * FROM config WHERE id = 1'));
    emitir_evento('configUpdate', ['item' => $item], null, $u, alcance_webhook());
    json(200, ['item' => $item]);
}

/** POST /api/config/test-smtp: el SMTP es de la config del servidor, así que no hay nada que probar desde la API. */
function api_config_probar_smtp(array $params): never {
    admin_config();
    error_api(403, 'E_FORBIDDEN', 'Not available');
}

/** PATCH /api/_internal/config: no hay usuario interno, así que a todos 404 pelado (después de autenticar). */
function api_interno_config(array $params): never {
    usuario_api();
    no_encontrado_pelado();
}

// ---------- access tokens ----------

/** POST /api/access-tokens: el ingreso con usuario y contraseña está apagado (OIDC forzado). */
function api_token_crear(array $params): never {
    leer_entrada($params, [
        'emailOrUsername' => ['max' => 256, 'requerido' => true],
        'password' => ['max' => 256, 'requerido' => true],
        'withHttpOnlyToken' => ['tipo' => 'boolean'],
    ]);
    error_api(403, 'E_FORBIDDEN', 'Use single sign-on');
}

/** Reglas de entrada del canje de OIDC (exchange-with-oidc y debug-oidc). */
function reglas_canje_oidc(): array {
    return ['code' => ['max' => 2048, 'requerido' => true], 'nonce' => ['max' => 1024, 'requerido' => true]];
}

/** POST /api/access-tokens/exchange-with-oidc {code, nonce, withHttpOnlyToken?} -> {item: <token>} */
function api_token_canjear_oidc(array $params): never {
    $in = leer_entrada($params, reglas_canje_oidc() + ['withHttpOnlyToken' => ['tipo' => 'boolean']]);
    $c = oidc_cfg();
    if ((string)($c['client_id'] ?? '') === '' || (string)($c['client_secret'] ?? '') === '') {
        error_api(500, 'E_INTERNAL', 'Invalid OIDC configuration');
    }
    if (bloqueada(ip_cliente())) { error_api(429, 'E_TOO_MANY_REQUESTS', 'Too many requests'); }

    $canje = oidc_canjear($in['code'], $in['nonce']);
    if (isset($canje['error'])) {
        registrar_falla(ip_cliente());   // cuenta contra la IP, como una credencial mala
        $canje['error'] === 'userinfo'
            ? error_api(401, 'E_UNAUTHORIZED', 'Invalid userinfo configuration')
            : error_api(401, 'E_UNAUTHORIZED', 'Invalid code or nonce');
    }
    $falla = oidc_claims_invalidos($canje['claims'], $canje['sub']);
    if ($falla !== null) {
        match ($falla['motivo']) {
            'faltan' => error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Unable to retrieve required values (email, name)'),
            'sin_verificar' => error_api(403, 'E_FORBIDDEN', 'Email not verified'),
            default => error_api(403, 'E_FORBIDDEN', 'Not enough rights'),
        };
    }
    $usuario = resolver_usuario_oidc($c['issuer'], $canje['sub'], $canje['claims']);
    // withHttpOnlyToken se acepta pero no pone cookie: emitir_respuesta no manda cookies y el front usa Bearer.
    json(200, ['item' => iniciar_sesion($usuario, false)]);
}

/** Líneas de log de debug-oidc: canje, claims y rol que les tocaría. */
function logs_debug_oidc(string $code, string $nonce): array {
    $c = oidc_cfg();
    $logs = ['Starting OIDC debug flow...', ''];
    if ((string)($c['client_id'] ?? '') === '') {
        return [...$logs, 'OIDC client is not initialized.', 'Hint: Check your OIDC issuer and client configuration.'];
    }
    $logs[] = 'Exchanging authorization code...';
    $canje = oidc_canjear($code, $nonce);
    if (isset($canje['error'])) {
        registrar_falla(ip_cliente());   // igual que el canje real: un code malo cuenta contra la IP
        return [...$logs, $canje['error'] === 'userinfo' ? 'Failed to fetch user claims.' : 'Failed to exchange authorization code.',
            'Hint: Check redirect URI, client secret, and nonce handling.'];
    }
    $claims = $canje['claims'];
    $logs = [...$logs, 'Authorization code exchanged and claims fetched successfully.', '', 'Raw claims received:',
        json_encode($claims, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ''];
    $falla = oidc_claims_invalidos($claims, $canje['sub']);
    $logs[] = $falla === null ? 'OIDC debug completed successfully. Matched user role: ' . oidc_rol($claims)
        : 'OIDC debug detected a problem: ' . $falla['detalle'];
    return $logs;
}

/** POST /api/access-tokens/debug-oidc: pública como en Planka, pero apagada salvo oidc.debug en la config. */
function api_token_debug_oidc(array $params): never {
    $in = leer_entrada($params, reglas_canje_oidc());
    if (empty(oidc_cfg()['debug'])) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    if (bloqueada(ip_cliente())) { error_api(429, 'E_TOO_MANY_REQUESTS', 'Too many requests'); }
    json(200, ['item' => null, 'included' => ['logs' => logs_debug_oidc($in['code'], $in['nonce'])]]);
}

/** POST /api/access-tokens/accept-terms: no hay tokens pendientes (los términos no son obligatorios). */
function api_token_aceptar_terminos(array $params): never {
    leer_entrada($params, [
        'pendingToken' => ['max' => 1024, 'requerido' => true],
        'signature' => ['requerido' => true, 'custom' => fn($v) => strlen($v) === 64],
        'initialLanguage' => ['en' => USUARIO_IDIOMAS, 'nulo' => true],
    ]);
    error_api(401, 'E_UNAUTHORIZED', 'Invalid pending token');
}

/** POST /api/access-tokens/revoke-pending-token: tampoco hay tokens pendientes que revocar. */
function api_token_revocar_pendiente(array $params): never {
    leer_entrada($params, ['pendingToken' => ['max' => 1024, 'requerido' => true]]);
    error_api(404, 'E_NOT_FOUND', 'Pending token not found');
}

/** DELETE /api/access-tokens/me: cierra la sesión del Bearer o de la cookie. Con API key (sin sesión), 404 pelado. */
function api_token_cerrar(array $params): never {
    $u = usuario_api();
    $clave = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($clave !== '' && auth_por_api_key($clave) !== null) { no_encontrado_pelado(); }
    $token = auth_bearer_del_request();
    $dueno = $token !== null ? auth_por_bearer($token) : null;
    if ($dueno === null) {
        $token = (string)($_COOKIE[SESION_COOKIE] ?? '');
        $dueno = $token !== '' ? auth_por_bearer($token) : null;
    }
    if ($dueno === null || (string)$dueno['id'] !== (string)$u['id']) { no_encontrado_pelado(); }
    cerrar_sesion($token);
    json(200, ['item' => $token]);
}
