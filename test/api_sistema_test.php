<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Bootstrap, config, términos y access tokens (bootstrap/, config/, terms/, access-tokens/ de Planka).
// ============================================================

$GLOBALS['_config_app'] = [
    'base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba',
    'oidc' => ['issuer' => 'https://ithub.test', 'client_id' => 'tareas', 'client_secret' => 'sec', 'scopes' => 'openid email profile',
               'roles_attribute' => 'roles', 'admin_roles' => ['admin'], 'project_owner_roles' => ['responsable'],
               'board_user_roles' => ['usuario']],
];
fx_usuario(1, 'admin');
fx_usuario(2, 'boardUser');

/** Llamada a la API con cabeceras extra (Bearer, cookie) y sin API key salvo que se pida. */
function sis_llamar(string $metodo, string $path, ?array $cuerpo = null, array $server = [], array $cookie = []): RespuestaApi {
    $_SERVER = ['REMOTE_ADDR' => '8.8.8.8', 'REQUEST_URI' => $path, 'REQUEST_METHOD' => $metodo] + $server;
    $_COOKIE = $cookie;
    $_GET = [];
    $consulta = explode('?', $path, 2)[1] ?? '';
    if ($consulta !== '') { parse_str($consulta, $_GET); }
    $GLOBALS['_cuerpo_request'] = $cuerpo;
    rutas_limpiar();
    require __DIR__ . '/../app/web/app/rutas.php';
    try { despachar($metodo, $path); } catch (RespuestaApi $r) { $_COOKIE = []; return $r; }
    throw new RuntimeException("Sin respuesta: $metodo $path");
}

// ---- test_bootstrap_publico ----
$r = sis_llamar('GET', '/api/bootstrap');
igual(200, $r->status, 'test_bootstrap_publico: 200 sin credenciales');
$it = $r->cuerpo['item'] ?? [];
igual(true, $it['oidc']['isEnforced'] ?? null, 'test_bootstrap_publico: isEnforced');
$url = (string)($it['oidc']['authorizationUrl'] ?? '');
ok(str_starts_with($url, 'https://ithub.test/oauth/authorize?'), 'test_bootstrap_publico: authorizationUrl');
ok(str_contains($url, 'client_id=tareas') && str_contains($url, rawurlencode('https://tareas.test/oidc-callback')), 'test_bootstrap_publico: client_id y redirect_uri');
igual('https://ithub.test/oauth/logout', $it['oidc']['endSessionUrl'] ?? null, 'test_bootstrap_publico: endSessionUrl');
igual(['en-US', 'es-ES'], $it['termsLanguages'] ?? null, 'test_bootstrap_publico: termsLanguages');
igual('2.1.1', $it['version'] ?? null, 'test_bootstrap_publico: version');
ok(!array_key_exists('activeUsersLimit', $it), 'test_bootstrap_publico: sin activeUsersLimit para anónimos');

// ---- test_bootstrap_admin_extra ----
$r = fx_llamar('GET', '/api/bootstrap', 1);
ok(array_key_exists('activeUsersLimit', $r->cuerpo['item']) && $r->cuerpo['item']['activeUsersLimit'] === null, 'test_bootstrap_admin_extra: admin ve activeUsersLimit null');
$r = fx_llamar('GET', '/api/bootstrap', 2);
ok(!array_key_exists('activeUsersLimit', $r->cuerpo['item']), 'test_bootstrap_admin_extra: no admin no lo ve');
$r = sis_llamar('GET', '/api/bootstrap', null, ['HTTP_X_API_KEY' => 'clave-mala']);
igual(200, $r->status, 'test_bootstrap_publico: credencial mala igual da 200');

// ---- términos ----
$r = sis_llamar('GET', '/api/terms?language=en-US');
igual('en-US', $r->cuerpo['item']['language'] ?? null, 'terms: idioma pedido');
ok(strlen((string)($r->cuerpo['item']['content'] ?? '')) > 20 && strlen((string)($r->cuerpo['item']['signature'] ?? '')) === 64, 'terms: content y signature');
$r2 = sis_llamar('GET', '/api/terms?language=xx-XX');
igual('es-ES', $r2->cuerpo['item']['language'] ?? null, 'terms: idioma desconocido cae al por defecto');
igual($r->cuerpo['item']['signature'], $r2->cuerpo['item']['signature'], 'terms: la firma no depende del idioma pedido');

// ---- test_config_no_admin_404 ----
foreach ([['GET', '/api/config', null], ['PATCH', '/api/config', ['smtpHost' => 'x']], ['POST', '/api/config/test-smtp', null]] as [$m, $p, $c]) {
    $r = fx_llamar($m, $p, 2, $c);
    igual([404, ['code' => 'E_NOT_FOUND']], [$r->status, $r->cuerpo], "test_config_no_admin_404: $m $p");
}

// ---- test_config_sin_smtp ----
$r = fx_llamar('GET', '/api/config', 1);
igual(200, $r->status, 'test_config_sin_smtp: 200');
$claves = array_keys($r->cuerpo['item'] ?? []);
igual([], array_values(array_filter($claves, fn($k) => str_starts_with($k, 'smtp'))), 'test_config_sin_smtp: ninguna clave smtp');
ok(is_string($r->cuerpo['item']['id'] ?? null), 'test_config_sin_smtp: id texto');
$r = fx_llamar('PATCH', '/api/config', 1, ['smtpHost' => 'smtp.x.com', 'smtpPort' => 587, 'smtpSecure' => true]);
igual(200, $r->status, 'config PATCH: 200');
igual([], array_values(array_filter(array_keys($r->cuerpo['item'] ?? []), fn($k) => str_starts_with($k, 'smtp'))), 'config PATCH: item sin smtp');
$r = fx_llamar('PATCH', '/api/config', 1, ['smtpPort' => 70000]);
igual(400, $r->status, 'config PATCH: puerto fuera de rango da 400');
$r = fx_llamar('PATCH', '/api/config', 1, ['smtpHost' => '']);
igual(400, $r->status, 'config PATCH: host vacío da 400');

// ---- arrastre T24: presentar_config con lista blanca (una columna nueva de config nunca sale) ----
q('ALTER TABLE config ADD COLUMN clave_nueva_x TEXT NULL');
q("UPDATE config SET clave_nueva_x = 'secreto' WHERE id = 1");
$r = fx_llamar('GET', '/api/config', 1);
$claves = array_keys($r->cuerpo['item'] ?? []);
sort($claves);
igual(['createdAt', 'id', 'updatedAt'], $claves, 'test_config_lista_blanca: solo id, createdAt y updatedAt');
q('ALTER TABLE config DROP COLUMN clave_nueva_x');

// ---- test_test_smtp_403 ----
$r = fx_llamar('POST', '/api/config/test-smtp', 1);
igual([403, ['code' => 'E_FORBIDDEN', 'message' => 'Not available']], [$r->status, $r->cuerpo], 'test_test_smtp_403');

// ---- test_access_token_sso_403 ----
$r = sis_llamar('POST', '/api/access-tokens', ['emailOrUsername' => 'u1@x.com', 'password' => 'Abc12345!']);
igual([403, ['code' => 'E_FORBIDDEN', 'message' => 'Use single sign-on']], [$r->status, $r->cuerpo], 'test_access_token_sso_403');
$r = sis_llamar('POST', '/api/access-tokens', []);
igual(400, $r->status, 'access-tokens: sin cuerpo valida primero (400)');

// ---- accept-terms / revoke-pending-token ----
$r = sis_llamar('POST', '/api/access-tokens/accept-terms', ['pendingToken' => 'x', 'signature' => str_repeat('a', 64)]);
igual([401, ['code' => 'E_UNAUTHORIZED', 'message' => 'Invalid pending token']], [$r->status, $r->cuerpo], 'accept-terms: 401 Invalid pending token');
$r = sis_llamar('POST', '/api/access-tokens/accept-terms', ['pendingToken' => 'x', 'signature' => 'corta']);
igual(400, $r->status, 'accept-terms: firma de largo incorrecto da 400');
$r = sis_llamar('POST', '/api/access-tokens/revoke-pending-token', ['pendingToken' => 'x']);
igual([404, ['code' => 'E_NOT_FOUND', 'message' => 'Pending token not found']], [$r->status, $r->cuerpo], 'revoke-pending-token: 404');

// ---- test_exchange_oidc_ok ----
/** Falso de oidc_http: token con id_token y userinfo. */
function sis_falso_oidc(array $claims, string $nonce, array $override = []): void {
    $GLOBALS['_oidc_http'] = function (string $url, array $form) use ($claims, $nonce, $override): array {
        if (str_ends_with($url, '/oauth/token')) {
            $pl = rtrim(strtr(base64_encode(json_encode(['iss' => 'https://ithub.test', 'aud' => 'tareas', 'sub' => $claims['sub'] ?? 's', 'nonce' => $nonce])), '+/', '-_'), '=');
            return $override['token'] ?? ['access_token' => 'at', 'id_token' => "x.$pl.y"];
        }
        return $override['userinfo'] ?? $claims;
    };
}
$claims = ['sub' => 'sub-api', 'email' => 'api@x.com', 'email_verified' => true, 'name' => 'Api User', 'roles' => ['usuario']];
sis_falso_oidc($claims, 'nonce-1');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual(200, $r->status, 'test_exchange_oidc_ok: 200');
$token = $r->cuerpo['item'] ?? null;
ok(is_string($token) && strlen($token) >= 32, 'test_exchange_oidc_ok: devuelve un token');
igual(1, (int)qv("SELECT COUNT(*) FROM user_account WHERE email = 'api@x.com'"), 'test_exchange_oidc_ok: crea el usuario');
$r = sis_llamar('GET', '/api/projects', null, ['HTTP_AUTHORIZATION' => "Bearer $token"]);
igual(200, $r->status, 'test_exchange_oidc_ok: el token sirve como Bearer');

// errores del canje
sis_falso_oidc($claims, 'otro-nonce');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual([401, ['code' => 'E_UNAUTHORIZED', 'message' => 'Invalid code or nonce']], [$r->status, $r->cuerpo], 'exchange: nonce que no calza da 401');
sis_falso_oidc($claims, 'nonce-1', ['token' => []]);
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual(401, $r->status, 'exchange: ITHub sin tokens da 401');
sis_falso_oidc($claims, 'nonce-1', ['userinfo' => ['sub' => 'otro-sub']]);
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual([401, ['code' => 'E_UNAUTHORIZED', 'message' => 'Invalid userinfo configuration']], [$r->status, $r->cuerpo], 'exchange: userinfo que no calza da 401');
sis_falso_oidc(['sub' => 's2', 'email_verified' => true, 'name' => 'X', 'roles' => ['usuario']], 'nonce-1');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual([422, 'E_UNPROCESSABLE_ENTITY'], [$r->status, $r->cuerpo['code'] ?? null], 'exchange: sin email da 422');
sis_falso_oidc(['sub' => 's3', 'email' => 's3@x.com', 'email_verified' => true, 'name' => 'S3', 'roles' => ['otro']], 'nonce-1');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual(403, $r->status, 'exchange: sin rol mapeado da 403');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['nonce' => 'n']);
igual(400, $r->status, 'exchange: falta code da 400');

// ---- debug-oidc: público (como Planka) pero apagado salvo oidc.debug ----
$r = sis_llamar('POST', '/api/access-tokens/debug-oidc', ['code' => 'c', 'nonce' => 'nonce-1']);
igual([403, ['code' => 'E_FORBIDDEN', 'message' => 'Not enough rights']], [$r->status, $r->cuerpo], 'debug-oidc: apagado da 403');
$GLOBALS['_config_app']['oidc']['debug'] = true;
sis_falso_oidc($claims, 'nonce-1');
$r = sis_llamar('POST', '/api/access-tokens/debug-oidc', ['code' => 'c', 'nonce' => 'nonce-1']);
igual(200, $r->status, 'debug-oidc: 200 con debug');
ok(array_key_exists('item', $r->cuerpo) && $r->cuerpo['item'] === null && str_contains(implode("\n", $r->cuerpo['included']['logs'] ?? []), 'api@x.com'), 'debug-oidc: item null y logs con los claims');
unset($GLOBALS['_config_app']['oidc']['debug']);

// ---- arrastre T24: email no verificado y bloqueo por IP en el canje y en debug-oidc ----
q('DELETE FROM api_falla');
sis_falso_oidc(['sub' => 's-nv', 'email' => 'nv@x.com', 'email_verified' => false, 'name' => 'NV', 'roles' => ['usuario']], 'nonce-1');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual([403, ['code' => 'E_FORBIDDEN', 'message' => 'Email not verified']], [$r->status, $r->cuerpo], 'test_exchange_email_no_verificado: 403');
igual(0, (int)qv("SELECT COUNT(*) FROM user_account WHERE email = 'nv@x.com'"), 'test_exchange_email_no_verificado: no crea usuario');
$GLOBALS['_config_app']['oidc']['debug'] = true;
sis_falso_oidc($claims, 'otro-nonce');
$antes = (int)qv('SELECT COUNT(*) FROM api_falla');
$r = sis_llamar('POST', '/api/access-tokens/debug-oidc', ['code' => 'c', 'nonce' => 'nonce-1']);
igual(200, $r->status, 'test_debug_oidc_bloqueo: un canje fallido sigue dando los logs');
igual($antes + 1, (int)qv('SELECT COUNT(*) FROM api_falla'), 'test_debug_oidc_bloqueo: el canje fallido cuenta como falla de la IP');
$ipSis = $_SERVER['REMOTE_ADDR'];
for ($i = 0; $i < AUTH_MAX_FALLAS; $i++) { registrar_falla($ipSis); }
sis_falso_oidc($claims, 'nonce-1');
$r = sis_llamar('POST', '/api/access-tokens/debug-oidc', ['code' => 'c', 'nonce' => 'nonce-1']);
igual(429, $r->status, 'test_debug_oidc_bloqueo: IP bloqueada da 429 en debug-oidc');
$r = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c1', 'nonce' => 'nonce-1']);
igual(429, $r->status, 'test_exchange_bloqueo: IP bloqueada da 429 en exchange-with-oidc');
q('DELETE FROM api_falla');
unset($GLOBALS['_config_app']['oidc']['debug']);

// ---- test_logout_api_key_404 ----
$r = fx_llamar('DELETE', '/api/access-tokens/me', 1);
igual([404, ['code' => 'E_NOT_FOUND']], [$r->status, $r->cuerpo], 'test_logout_api_key_404');
igual(401, sis_llamar('DELETE', '/api/access-tokens/me')->status, 'logout: sin credenciales 401');

// ---- test_logout_bearer ----
$r = sis_llamar('DELETE', '/api/access-tokens/me', null, ['HTTP_AUTHORIZATION' => "Bearer $token"]);
igual([200, ['item' => $token]], [$r->status, $r->cuerpo], 'test_logout_bearer: 200 con el token');
$r = sis_llamar('GET', '/api/projects', null, ['HTTP_AUTHORIZATION' => "Bearer $token"]);
igual(401, $r->status, 'test_logout_bearer: después el Bearer da 401');

// ---- logout con cookie (exige CSRF) ----
sis_falso_oidc($claims, 'nonce-2');
$tok2 = sis_llamar('POST', '/api/access-tokens/exchange-with-oidc', ['code' => 'c2', 'nonce' => 'nonce-2'])->cuerpo['item'];
$r = sis_llamar('DELETE', '/api/access-tokens/me', null, ['HTTP_X_CSRF_TOKEN' => csrf_token($tok2)], [SESION_COOKIE => $tok2]);
igual([200, ['item' => $tok2]], [$r->status, $r->cuerpo], 'logout: con cookie y CSRF cierra la sesión');
igual(401, sis_llamar('GET', '/api/projects', null, [], [SESION_COOKIE => $tok2])->status, 'logout: la cookie ya no sirve');

// ---- test_internal_404 ----
$r = fx_llamar('PATCH', '/api/_internal/config', 1, ['activeUsersLimit' => 5]);
igual([404, ['code' => 'E_NOT_FOUND']], [$r->status, $r->cuerpo], 'test_internal_404');
igual(401, fx_llamar('PATCH', '/api/_internal/config', null, [])->status, 'internal: sin credenciales 401');

// ---- RUTAS_PUBLICAS ----
igual(['GET /api/bootstrap', 'GET /api/terms', 'POST /api/access-tokens', 'POST /api/access-tokens/exchange-with-oidc',
       'POST /api/access-tokens/debug-oidc', 'POST /api/access-tokens/accept-terms', 'POST /api/access-tokens/revoke-pending-token',
       'GET /swagger.json', 'GET /api/docs'], RUTAS_PUBLICAS, 'RUTAS_PUBLICAS');
