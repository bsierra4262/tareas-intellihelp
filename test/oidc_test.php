<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

$pdo = test_db();
db_usar($pdo);

const OIDC_T_ISSUER = 'https://ithub.test';
$GLOBALS['_config_app'] = [
    'base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba',
    'admin_defecto_email' => 'jefe@x.com',
    'oidc' => ['issuer' => OIDC_T_ISSUER, 'client_id' => 'tareas', 'client_secret' => 'sec', 'scopes' => 'openid email profile',
               'roles_attribute' => 'roles', 'admin_roles' => ['admin'], 'project_owner_roles' => ['responsable'],
               'board_user_roles' => ['usuario']],
];

/** Corre un handler web y devuelve la RespuestaWeb (o null si no cortó). */
function oidc_t_web(callable $h, array $p = []): ?RespuestaWeb {
    $GLOBALS['_set_cookies'] = [];
    try { $h($p); } catch (RespuestaWeb $r) { return $r; }
    return null;
}
/** Cookie encolada por nombre (o null). */
function oidc_t_cookie(string $n): ?array {
    foreach (array_reverse($GLOBALS['_set_cookies'] ?? []) as $c) { if ($c['nombre'] === $n) { return $c; } }
    return null;
}
/** Falso de oidc_http: devuelve el token y el userinfo que se le pasen. */
function oidc_t_falso(array $claims, ?string $nonce, array $override = []): void {
    $GLOBALS['_oidc_llamadas'] = [];
    $GLOBALS['_oidc_http'] = function (string $url, array $form) use ($claims, $nonce, $override): array {
        $GLOBALS['_oidc_llamadas'][] = [$url, $form];
        if (str_ends_with($url, '/oauth/token')) {
            $pl = rtrim(strtr(base64_encode(json_encode(array_merge(['iss' => OIDC_T_ISSUER, 'aud' => 'tareas', 'sub' => $claims['sub'], 'nonce' => $nonce], $override['idt'] ?? []))), '+/', '-_'), '=');
            return $override['token'] ?? ['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => "x.$pl.y"];
        }
        return $override['userinfo'] ?? $claims;
    };
}
/** Arranca el login y devuelve [query del authorize, cookie tareas_oidc, respuesta]. */
function oidc_t_arrancar(): array {
    $_COOKIE = [];
    $r = oidc_t_web('web_app');
    parse_str((string)parse_url($r->headers['Location'], PHP_URL_QUERY), $q);
    $c = oidc_t_cookie('tareas_oidc');
    return [$q, (string)($c['valor'] ?? ''), $r];
}
function oidc_t_volver(string $state, string $cookie): ?RespuestaWeb {
    $_COOKIE = ['tareas_oidc' => $cookie];
    $_GET = ['code' => 'cod', 'state' => $state];
    $_SERVER = ['REMOTE_ADDR' => '5.5.5.5', 'HTTP_USER_AGENT' => 'UA'];
    return oidc_t_web('web_oidc_callback');
}

// ---- resolver_usuario_oidc ----
fx_usuario(1, 'boardUser', ['email' => 'ana@x.com']);
q("INSERT INTO identity_provider_user (id,user_id,issuer,sub) VALUES (1,1,'https://accounts.google.com','sub-google')");

// test_login_por_sub
q("INSERT INTO identity_provider_user (id,user_id,issuer,sub) VALUES (2,1,'ithub','sub-0')");
$u = resolver_usuario_oidc('ithub', 'sub-0', ['email' => 'otro@x.com', 'email_verified' => true, 'name' => 'Ana Nueva', 'roles' => ['admin']]);
igual(1, (int)$u['id'], 'login: por (issuer, sub) encuentra al usuario');
igual('admin', $u['role'], 'login: el rol se sincroniza en cada ingreso');
igual('Ana Nueva', $u['name'], 'login: el nombre se actualiza');
igual('otro@x.com', $u['email'], 'login: el email se actualiza');
igual(1, (int)$u['is_sso_user'], 'login: queda marcado como SSO');

// test_login_cae_por_email
$u = resolver_usuario_oidc('ithub', 'sub-ithub', ['email' => 'OTRO@X.COM', 'email_verified' => true, 'name' => 'Ana', 'roles' => ['usuario']]);
igual(1, (int)$u['id'], 'login: sin vínculo cae por email sin importar mayúsculas (mismo user_account.id)');
igual(1, (int)qv("SELECT COUNT(*) FROM identity_provider_user WHERE issuer='ithub' AND sub='sub-ithub'"), 'login: crea el vínculo nuevo');
igual(3, (int)qv('SELECT COUNT(*) FROM identity_provider_user WHERE user_id = 1'), 'login: queda un vínculo por issuer');
igual(1, (int)qv('SELECT COUNT(*) FROM user_account'), 'login: no duplica usuarios');

// crea el usuario si no existe
$u = resolver_usuario_oidc('ithub', 'sub-nuevo', ['email' => 'nuevo@x.com', 'email_verified' => true, 'name' => 'Nuevo', 'roles' => ['usuario']]);
igual('boardUser', $u['role'], 'login: usuario nuevo con rol boardUser');
igual(1, (int)$u['is_sso_user'], 'login: usuario nuevo es SSO');
igual(1, (int)qv('SELECT COUNT(*) FROM identity_provider_user WHERE user_id = ?', [$u['id']]), 'login: usuario nuevo con su vínculo');

// test_rol_responsable
$u = resolver_usuario_oidc('ithub', 'sub-resp', ['email' => 'resp@x.com', 'email_verified' => true, 'name' => 'Resp', 'roles' => ['responsable']]);
igual('projectOwner', $u['role'], 'rol: responsable -> projectOwner');
$u = resolver_usuario_oidc('ithub', 'sub-resp', ['email' => 'resp@x.com', 'email_verified' => true, 'name' => 'Resp', 'roles' => ['usuario', 'admin']]);
igual('admin', $u['role'], 'rol: gana el más alto (admin)');

// reactiva un usuario dado de baja (como Planka)
q('UPDATE user_account SET is_deactivated = 1 WHERE id = ?', [$u['id']]);
$u = resolver_usuario_oidc('ithub', 'sub-resp', ['email' => 'resp@x.com', 'email_verified' => true, 'name' => 'Resp', 'roles' => ['admin']]);
igual(0, (int)$u['is_deactivated'], 'login: reactiva al usuario (el IdP manda)');

// admin por defecto: el rol no se toca
fx_usuario(7, 'admin', ['email' => 'jefe@x.com']);
$u = resolver_usuario_oidc('ithub', 'sub-jefe', ['email' => 'jefe@x.com', 'email_verified' => true, 'name' => 'Jefe', 'roles' => ['usuario']]);
igual('admin', $u['role'], 'rol: el admin por defecto conserva su rol');

// choque de email al actualizar: se conserva el email anterior
$u = resolver_usuario_oidc('ithub', 'sub-resp', ['email' => 'nuevo@x.com', 'email_verified' => true, 'name' => 'Resp', 'roles' => ['admin']]);
igual('resp@x.com', $u['email'], 'login: si el email nuevo ya es de otro, no se pisa');

// test_login_sin_rol_403
$antes = (int)qv('SELECT COUNT(*) FROM user_account');
$r = null;
try { resolver_usuario_oidc('ithub', 'sub-x', ['email' => 'x@x.com', 'email_verified' => true, 'name' => 'X', 'roles' => ['otro']]); } catch (RespuestaWeb $e) { $r = $e; }
igual(403, $r?->status, 'login: sin rol mapeado da 403');
ok($r !== null && str_contains($r->html, '<html'), 'login: el 403 es una página HTML');
igual($antes, (int)qv('SELECT COUNT(*) FROM user_account'), 'login: el 403 no crea usuario');
$r = null;
try { resolver_usuario_oidc('ithub', 'sub-x', ['email' => 'x@x.com', 'email_verified' => true, 'name' => 'X']); } catch (RespuestaWeb $e) { $r = $e; }
igual(403, $r?->status, 'login: sin claim roles da 403');

// ---- iniciar_sesion ----
$_SERVER = ['REMOTE_ADDR' => '5.5.5.5', 'HTTP_USER_AGENT' => 'UA'];
$GLOBALS['_set_cookies'] = [];
iniciar_sesion(q1('SELECT * FROM user_account WHERE id = 1'));
$c = oidc_t_cookie('tareas_sesion');
ok($c !== null && strlen($c['valor']) === 64, 'sesión: cookie tareas_sesion con token de 32 bytes en hex');
$fila = q1('SELECT * FROM session WHERE user_id = 1');
igual(hash('sha256', $c['valor']), $fila['access_token'], 'sesión: en la base va el sha256, no el token');
igual('5.5.5.5', $fila['remote_address'], 'sesión: guarda la IP');
$_COOKIE = ['tareas_sesion' => $c['valor']];
$_SERVER = ['REMOTE_ADDR' => '9.9.9.9', 'REQUEST_URI' => '/api/projects'];
$r = usuario_api();
igual(1, (int)$r['id'], 'sesión: la cookie autentica la API');
$_COOKIE = ['tareas_sesion' => 'mala'];
try { usuario_api(); $st = null; } catch (RespuestaApi $e) { $st = $e->status; }
igual(401, $st, 'sesión: cookie inválida da 401');
$_COOKIE = [];

// ---- GET / ----
[$q, $cookieOidc, $r] = oidc_t_arrancar();
igual(302, $r->status, 'inicio: sin sesión redirige');
ok(str_starts_with($r->headers['Location'], OIDC_T_ISSUER . '/oauth/authorize?'), 'inicio: va al authorize de ITHub');
igual('tareas', $q['client_id'], 'inicio: client_id');
igual('https://tareas.test/oidc-callback', $q['redirect_uri'], 'inicio: redirect_uri');
igual('code', $q['response_type'], 'inicio: response_type');
igual('openid email profile', $q['scope'], 'inicio: scopes');
igual('S256', $q['code_challenge_method'], 'inicio: PKCE S256');
ok(strlen($q['state']) >= 16 && strlen($q['nonce']) >= 16 && strlen($q['code_challenge']) === 43, 'inicio: state, nonce y code_challenge');

// ---- callback feliz ----
oidc_t_falso(['sub' => 'sub-cb', 'email' => 'cb@x.com', 'email_verified' => true, 'name' => 'Cabe', 'roles' => ['responsable']], $q['nonce']);
$antesS = (int)qv('SELECT COUNT(*) FROM session');
$r = oidc_t_volver($q['state'], $cookieOidc);
igual(302, $r?->status, 'callback: ok redirige');
igual('/', $r?->headers['Location'] ?? null, 'callback: vuelve a /');
igual($antesS + 1, (int)qv('SELECT COUNT(*) FROM session'), 'callback: crea la sesión');
ok(oidc_t_cookie('tareas_sesion') !== null, 'callback: manda la cookie de sesión');
$tok = $GLOBALS['_oidc_llamadas'][0];
ok(str_ends_with($tok[0], '/oauth/token'), 'callback: canjea en /oauth/token');
igual('authorization_code', $tok[1]['grant_type'], 'callback: grant_type');
igual('cod', $tok[1]['code'], 'callback: manda el code');
igual(hash('sha256', $tok[1]['code_verifier'], true), base64_decode(strtr($q['code_challenge'], '-_', '+/') . '='), 'callback: el code_verifier calza con el challenge');
igual('sec', $tok[1]['client_secret'], 'callback: client_secret_post');
ok(str_ends_with($GLOBALS['_oidc_llamadas'][1][0], '/oauth/userinfo'), 'callback: lee userinfo');
igual('projectOwner', qv("SELECT role FROM user_account WHERE email='cb@x.com'"), 'callback: crea con rol projectOwner');

// ---- GET / con sesión ----
$tokSesion = oidc_t_cookie('tareas_sesion')['valor'];
$_COOKIE = ['tareas_sesion' => $tokSesion];
$r = oidc_t_web('web_app');
igual(200, $r->status, 'inicio: con sesión muestra la página');
ok(str_contains($r->html, 'id="arranque"') && str_contains($r->html, 'Cabe'), 'inicio: la app arranca con el usuario');
ok(str_contains($r->html, '<meta name="csrf-token" content="' . csrf_token($tokSesion) . '">'), 'inicio: meta con el token CSRF');

// nombre escapado
q("UPDATE user_account SET name = '<script>alert(1)</script>' WHERE email = 'cb@x.com'");
$r = oidc_t_web('web_app');
ok(!str_contains($r->html, '<script>alert(1)') && str_contains($r->html, '\u003Cscript\u003E'), 'inicio: escapa el nombre en el JSON de arranque');

// ---- logout ----
$m = [1 => csrf_token($tokSesion)];
$_POST = ['csrf' => 'falso'];
$r = oidc_t_web('web_logout');
igual(403, $r?->status, 'logout: CSRF inválido da 403');
igual(0, (int)qv('SELECT COUNT(*) FROM session WHERE deleted_at IS NOT NULL'), 'logout: con CSRF inválido no cierra');
$_POST = ['csrf' => $m[1]];
$r = oidc_t_web('web_logout');
ok($r !== null && $r->status < 400, 'logout: ok');
igual(1, (int)qv('SELECT COUNT(*) FROM session WHERE deleted_at IS NOT NULL'), 'logout: marca deleted_at');
$c = oidc_t_cookie('tareas_sesion');
ok($c !== null && $c['valor'] === '' && $c['expira'] < time(), 'logout: borra la cookie');
$_SERVER = ['REMOTE_ADDR' => '9.9.9.9', 'REQUEST_URI' => '/api/projects'];
$_COOKIE = ['tareas_sesion' => $tokSesion];
try { usuario_api(); $st = null; } catch (RespuestaApi $e) { $st = $e->status; }
igual(401, $st, 'logout: la cookie vieja ya no autentica');

// ---- test_state_invalido ----
[$q, $cookieOidc] = oidc_t_arrancar();
oidc_t_falso(['sub' => 'sub-z', 'email' => 'z@x.com', 'email_verified' => true, 'name' => 'Z', 'roles' => ['usuario']], $q['nonce']);
$antesS = (int)qv('SELECT COUNT(*) FROM session');
$r = oidc_t_volver('otro-state', $cookieOidc);
igual(400, $r?->status, 'state inválido: 400');
igual($antesS, (int)qv('SELECT COUNT(*) FROM session'), 'state inválido: no crea sesión');
igual([], $GLOBALS['_oidc_llamadas'], 'state inválido: ni siquiera llama a ITHub');
$r = oidc_t_volver($q['state'], $cookieOidc . 'x');
igual(400, $r?->status, 'cookie de estado adulterada: 400');
$_COOKIE = []; $_GET = ['code' => 'c', 'state' => $q['state']];
$r = oidc_t_web('web_oidc_callback');
igual(400, $r?->status, 'sin cookie de estado: 400');

// nonce que no calza
[$q, $cookieOidc] = oidc_t_arrancar();
oidc_t_falso(['sub' => 'sub-n', 'email' => 'n@x.com', 'email_verified' => true, 'name' => 'N', 'roles' => ['usuario']], 'otro-nonce');
$r = oidc_t_volver($q['state'], $cookieOidc);
igual(400, $r?->status, 'nonce que no calza: 400');
igual(0, (int)qv("SELECT COUNT(*) FROM user_account WHERE email = 'n@x.com'"), 'nonce que no calza: no crea usuario');

// el canje falla
[$q, $cookieOidc] = oidc_t_arrancar();
oidc_t_falso(['sub' => 's', 'email' => 'e@x.com', 'email_verified' => true, 'name' => 'E', 'roles' => ['usuario']], $q['nonce'], ['token' => ['error' => 'invalid_grant']]);
$r = oidc_t_volver($q['state'], $cookieOidc);
igual(400, $r?->status, 'canje fallido: 400');

// sin rol en el callback: 403 y sin sesión
[$q, $cookieOidc] = oidc_t_arrancar();
oidc_t_falso(['sub' => 'sub-sr', 'email' => 'sr@x.com', 'email_verified' => true, 'name' => 'SR', 'roles' => []], $q['nonce']);
$antesS = (int)qv('SELECT COUNT(*) FROM session');
$r = oidc_t_volver($q['state'], $cookieOidc);
igual(403, $r?->status, 'callback: sin rol da 403');
igual($antesS, (int)qv('SELECT COUNT(*) FROM session'), 'callback: sin rol no crea sesión');

// oidc_http real sin red: falla suave
unset($GLOBALS['_oidc_http']);
igual([], oidc_http('http://127.0.0.1:9/x', ['a' => 'b']), 'oidc_http: sin conexión devuelve []');

// ---- API por cookie: CSRF, cookie vieja y vencimiento ----
$_SERVER = ['REMOTE_ADDR' => '6.6.6.6', 'HTTP_USER_AGENT' => 'UA'];
iniciar_sesion(q1('SELECT * FROM user_account WHERE id = 1'));
$ck = oidc_t_cookie('tareas_sesion')['valor'];
$csrfOk = csrf_token($ck);
/** Llama a usuario_api() con cookie y headers; devuelve el status (200 si pasó). */
function oidc_t_api(string $metodo, string $cookie, array $hdr = []): int {
    $_COOKIE = ['tareas_sesion' => $cookie];
    $_SERVER = array_merge(['REMOTE_ADDR' => '6.6.6.6', 'REQUEST_URI' => '/api/projects', 'REQUEST_METHOD' => $metodo], $hdr);
    try { usuario_api(); return 200; } catch (RespuestaApi $e) { return $e->status; }
}
igual(200, oidc_t_api('GET', $ck), 'csrf: GET con cookie no pide token');
igual(403, oidc_t_api('POST', $ck), 'csrf: POST con cookie sin header da 403');
igual(403, oidc_t_api('POST', $ck, ['HTTP_X_CSRF_TOKEN' => 'malo']), 'csrf: POST con header incorrecto da 403');
igual(200, oidc_t_api('POST', $ck, ['HTTP_X_CSRF_TOKEN' => $csrfOk]), 'csrf: POST con header correcto pasa');
igual(200, oidc_t_api('PATCH', $ck, ['HTTP_X_CSRF_TOKEN' => $csrfOk, 'HTTP_ORIGIN' => 'https://tareas.test']), 'csrf: Origin propio pasa');
igual(403, oidc_t_api('POST', $ck, ['HTTP_X_CSRF_TOKEN' => $csrfOk, 'HTTP_ORIGIN' => 'https://otra.intellihelp.tech']), 'csrf: Origin de otro subdominio da 403');
igual(403, oidc_t_api('DELETE', $ck, ['HTTP_X_CSRF_TOKEN' => $csrfOk, 'HTTP_ORIGIN' => 'null']), 'csrf: Origin null da 403');
$_COOKIE = [];
$_SERVER = ['REMOTE_ADDR' => '6.6.6.6', 'REQUEST_URI' => '/api/projects', 'REQUEST_METHOD' => 'POST', 'HTTP_X_API_KEY' => 'clave1'];
try { usuario_api(); $st = 200; } catch (RespuestaApi $e) { $st = $e->status; }
igual(200, $st, 'csrf: API key en POST sin header sigue andando');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $ck; unset($_SERVER['HTTP_X_API_KEY']);
try { usuario_api(); $st = 200; } catch (RespuestaApi $e) { $st = $e->status; }
igual(200, $st, 'csrf: Bearer en POST sin header sigue andando');

// cookie inválida no cuenta como falla
$antesF = (int)qv('SELECT COUNT(*) FROM api_falla');
for ($i = 0; $i < 25; $i++) { oidc_t_api('GET', 'cookie-vieja-' . $i); }
igual($antesF, (int)qv('SELECT COUNT(*) FROM api_falla'), 'cookie inválida: no registra fallas');
igual(401, oidc_t_api('GET', 'cookie-vieja'), 'cookie inválida: sigue dando 401 (no 429)');

// vencimiento en el servidor
q('UPDATE session SET created_at = UTC_TIMESTAMP(3) - INTERVAL 31 DAY WHERE access_token = ?', [hash('sha256', $ck)]);
igual(401, oidc_t_api('GET', $ck), 'vencimiento: sesión de 31 días da 401 por cookie');
$_COOKIE = []; $_SERVER = ['REMOTE_ADDR' => '6.6.6.7', 'REQUEST_URI' => '/api/projects', 'HTTP_AUTHORIZATION' => 'Bearer ' . $ck];
try { usuario_api(); $st = 200; } catch (RespuestaApi $e) { $st = $e->status; }
igual(401, $st, 'vencimiento: sesión de 31 días da 401 por Bearer');
q('UPDATE session SET created_at = UTC_TIMESTAMP(3) - INTERVAL 29 DAY WHERE access_token = ?', [hash('sha256', $ck)]);
igual(200, oidc_t_api('GET', $ck), 'vencimiento: sesión de 29 días sigue valiendo');
igual(null, (function () use ($ck) { $_COOKIE = ['tareas_sesion' => $ck]; q('UPDATE session SET created_at = UTC_TIMESTAMP(3) - INTERVAL 31 DAY WHERE access_token = ?', [hash('sha256', $ck)]); return usuario_web(); })(), 'vencimiento: usuario_web rechaza la de 31 días');

// ---- id_token: aud, iss y exp ----
/** Corre el callback completo con claims de id_token pisados; devuelve el status de la respuesta. */
$oidcIdt = function (array $idt, array $claims = []) {
    [$q, $ck] = oidc_t_arrancar();
    $cl = array_merge(['sub' => 'sub-idt', 'email' => 'idt@x.com', 'email_verified' => true, 'name' => 'Idt', 'roles' => ['usuario']], $claims);
    oidc_t_falso($cl, $q['nonce'], ['idt' => $idt]);
    return oidc_t_volver($q['state'], $ck)?->status;
};
igual(302, $oidcIdt(['aud' => ['otra-app', 'tareas']]), 'id_token: aud como lista que incluye el client_id sirve');
igual(400, $oidcIdt(['aud' => ['otra-app']]), 'id_token: aud como lista sin el client_id da 400');
igual(400, $oidcIdt(['aud' => 'otra-app']), 'id_token: aud string distinto da 400');
igual(302, $oidcIdt(['iss' => OIDC_T_ISSUER . '/']), 'id_token: iss con barra final se normaliza');
igual(400, $oidcIdt(['iss' => 'https://otro.test']), 'id_token: iss ajeno da 400');
igual(400, $oidcIdt(['exp' => time() - 3600]), 'id_token: exp vencido da 400');
igual(302, $oidcIdt(['exp' => time() - 30]), 'id_token: exp vencido hace 30 s entra (tolerancia de 60 s)');
igual(302, $oidcIdt(['exp' => time() + 600]), 'id_token: exp vigente entra');

// ---- email_verified y nombre de respaldo ----
igual(403, $oidcIdt([], ['sub' => 'sub-nv', 'email' => 'nv@x.com', 'email_verified' => false]), 'email_verified falso: 403');
igual(0, (int)qv("SELECT COUNT(*) FROM user_account WHERE email = 'nv@x.com'"), 'email_verified falso: no crea usuario');
[$q, $ck] = oidc_t_arrancar();
oidc_t_falso(['sub' => 'sub-nc', 'email' => 'nc@x.com', 'name' => 'NC', 'roles' => ['usuario']], $q['nonce']);
igual(403, oidc_t_volver($q['state'], $ck)?->status, 'sin email_verified: 403');
fx_usuario(40, 'boardUser', ['email' => 'viejo@x.com']);
$r = null;
try { resolver_usuario_oidc('ithub', 'sub-viejo', ['email' => 'viejo@x.com', 'email_verified' => false, 'name' => 'V', 'roles' => ['usuario']]); } catch (RespuestaWeb $e) { $r = $e; }
igual(403, $r?->status, 'email_verified falso: no enlaza por email con un usuario existente');
igual(0, (int)qv("SELECT COUNT(*) FROM identity_provider_user WHERE sub = 'sub-viejo'"), 'email_verified falso: no crea el vínculo');
$u = resolver_usuario_oidc('ithub', 'sub-pu', ['email' => 'pu@x.com', 'email_verified' => true, 'preferred_username' => 'pepe.u', 'roles' => ['usuario']]);
igual('pepe.u', $u['name'], 'nombre: sin name usa preferred_username');
$u = resolver_usuario_oidc('ithub', 'sub-ln', ['email' => 'laura.gomez@x.com', 'email_verified' => true, 'roles' => ['usuario']]);
igual('laura.gomez', $u['name'], 'nombre: sin name ni preferred_username usa la parte local del correo');

// ---- test_backchannel: logout_token RS256 verificado con el JWKS (clave de prueba generada acá) ----
$cnf = tempnam(sys_get_temp_dir(), 'cnf');
file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n");   // el PHP de Windows no trae openssl.cnf
$bcNueva = fn() => openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
$bcClave = $bcNueva();
$bcOtra = $bcNueva();
$bcRsa = openssl_pkey_get_details($bcClave)['rsa'];
$bcJwk = fn(string $kid, $clave) => ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256',
    'n' => b64url(openssl_pkey_get_details($clave)['rsa']['n']), 'e' => b64url(openssl_pkey_get_details($clave)['rsa']['e'])];
// El JWKS se pide por oidc_http (GET): el falso cuenta los pedidos y devuelve lo que diga $bcJwks.
$bcJwks = ['keys' => [$bcJwk('k1', $bcClave)]];
$bcPedidos = 0;
$GLOBALS['_oidc_http'] = function (string $url, array $form, bool $get = false) use (&$bcJwks, &$bcPedidos): array {
    if (!str_ends_with($url, '/oauth/jwks') || !$get) { throw new RuntimeException("pedido inesperado a $url"); }
    $bcPedidos++;
    return $bcJwks;
};
$bcDatos = sys_get_temp_dir() . '/tareas_test_bc_' . getmypid();
$GLOBALS['_config_app']['datos_dir'] = $bcDatos;
@unlink($bcDatos . '/cache/jwks.json');
/** logout_token firmado con $clave; $claims pisa los de un token válido (null borra la clave). */
$bcToken = function (array $claims = [], $clave = null, array $cab = []) use (&$bcClave): string {
    $base = ['iss' => OIDC_T_ISSUER, 'aud' => 'tareas', 'iat' => time(), 'exp' => time() + 120, 'jti' => bin2hex(random_bytes(8)),
             'sub' => 'sub-bc', 'events' => ['http://schemas.openid.net/event/backchannel-logout' => new stdClass()]];
    $c = array_filter(array_merge($base, $claims), fn($v) => $v !== null);
    $h = b64url(json_encode(array_merge(['alg' => 'RS256', 'typ' => 'logout+jwt', 'kid' => 'k1'], $cab)));
    $p = b64url(json_encode($c));
    openssl_sign("$h.$p", $firma, $clave ?? $bcClave, OPENSSL_ALGO_SHA256);
    return "$h.$p." . b64url($firma);
};
$bcLlamar = function (?string $tok): RespuestaApi {
    $_SERVER = ['REMOTE_ADDR' => '6.6.6.6', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/oidc-backchannel-logout'];
    $GLOBALS['_cuerpo_request'] = $tok === null ? [] : ['logout_token' => $tok];
    try { web_oidc_backchannel_logout(); } catch (RespuestaApi $r) { return $r; }
    throw new RuntimeException('el back-channel no respondió');
};
fx_usuario(60, 'boardUser', ['email' => 'bc@x.com']);
fx_usuario(61, 'boardUser', ['email' => 'otro-bc@x.com']);
fx_insertar('identity_provider_user', ['id' => 6000, 'user_id' => 60, 'issuer' => OIDC_T_ISSUER, 'sub' => 'sub-bc', 'created_at' => '2026-01-01 10:00:00.000']);
$_SERVER = ['REMOTE_ADDR' => '6.6.6.6'];
$t1 = iniciar_sesion(['id' => 60], false); $t2 = iniciar_sesion(['id' => 60], false); $t3 = iniciar_sesion(['id' => 61], false);
$bcVivas = fn(int $u) => (int)qv('SELECT COUNT(*) FROM session WHERE user_id = ? AND deleted_at IS NULL', [$u]);
q('DELETE FROM api_falla');

igual(400, $bcLlamar($bcToken([], $bcOtra))->status, 'test_backchannel: firma de otra clave da 400');
igual(2, $bcVivas(60), 'test_backchannel: con la firma mal no cierra nada');
$malo = $bcToken(); $malo = substr($malo, 0, -4) . (substr($malo, -4) === 'AAAA' ? 'BBBB' : 'AAAA');
igual(400, $bcLlamar($malo)->status, 'test_backchannel: firma alterada da 400');
igual(400, $bcLlamar($bcToken(['iss' => 'https://otro.test']))->status, 'test_backchannel: otro iss da 400');
igual(400, $bcLlamar($bcToken(['aud' => 'otro-cliente']))->status, 'test_backchannel: aud sin el client_id da 400');
igual(400, $bcLlamar($bcToken(['nonce' => 'n']))->status, 'test_backchannel: con nonce da 400');
igual(400, $bcLlamar($bcToken(['events' => ['otro' => new stdClass()]]))->status, 'test_backchannel: sin el evento de logout da 400');
igual(400, $bcLlamar($bcToken(['exp' => time() - 600]))->status, 'test_backchannel: vencido da 400');
igual(400, $bcLlamar($bcToken(['sub' => null]))->status, 'test_backchannel: sin sub da 400');
igual(400, $bcLlamar($bcToken([], null, ['alg' => 'HS256']))->status, 'test_backchannel: alg distinto de RS256 da 400');
igual(400, $bcLlamar($bcToken([], null, ['kid' => 'k2']))->status, 'test_backchannel: kid desconocido da 400');
igual(400, $bcLlamar(null)->status, 'test_backchannel: sin logout_token da 400');
igual(2, $bcVivas(60), 'test_backchannel: ningún token malo cerró sesiones');
q('DELETE FROM api_falla');
foreach ([[60, 'https://fcm.googleapis.com/fcm/send/bc60'], [61, 'https://fcm.googleapis.com/fcm/send/bc61']] as [$u, $e]) {
    q("INSERT INTO x_push (user_id, endpoint, p256dh, auth, created_at) VALUES (?, ?, 'x', 'y', UTC_TIMESTAMP(3))", [$u, $e]);
}
$r = $bcLlamar($bcToken());
igual([0, 1], [(int)qv('SELECT COUNT(*) FROM x_push WHERE user_id = 60'), (int)qv('SELECT COUNT(*) FROM x_push WHERE user_id = 61')],
    'test_backchannel: borra las suscripciones push del usuario del sub (y no las de otro)');
igual(200, $r->status, 'test_backchannel: token válido da 200');
igual(0, $bcVivas(60), 'test_backchannel: cierra todas las sesiones del usuario del sub');
igual(1, $bcVivas(61), 'test_backchannel: las de otro usuario siguen');
igual(200, $bcLlamar($bcToken(['aud' => ['x', 'tareas']]))->status, 'test_backchannel: aud como lista con el client_id vale');
igual(200, $bcLlamar($bcToken(['sub' => 'sub-que-no-existe']))->status, 'test_backchannel: sub sin usuario da 200 sin cerrar nada');
// App subida antes que la migración 007 (sin x_push): el logout igual cierra las sesiones y da 200 (no 500).
$t4 = iniciar_sesion(['id' => 60], false);
q('RENAME TABLE x_push TO x_push_aparte');
$logAntes = ini_set('error_log', sys_get_temp_dir() . '/oidc_test_bc_' . getmypid() . '.log');
try {
    $r = $bcLlamar($bcToken());
} finally {
    ini_set('error_log', (string)$logAntes);
    q('RENAME TABLE x_push_aparte TO x_push');
}
igual(200, $r->status, 'test_backchannel_sin_x_push: sin la tabla de push, el logout da 200');
igual(0, $bcVivas(60), 'test_backchannel_sin_x_push: y cierra las sesiones igual');
for ($i = 0; $i < AUTH_MAX_FALLAS; $i++) { registrar_falla('6.6.6.6'); }
igual(429, $bcLlamar($bcToken())->status, 'test_backchannel: IP con demasiadas fallas da 429');
q('DELETE FROM api_falla');

// exp obligatorio e iat dentro de la ventana
igual(400, $bcLlamar($bcToken(['exp' => null]))->status, 'test_backchannel_tiempos: sin exp da 400');
igual(400, $bcLlamar($bcToken(['exp' => 'mañana']))->status, 'test_backchannel_tiempos: exp no numérico da 400');
igual(400, $bcLlamar($bcToken(['iat' => time() + 400]))->status, 'test_backchannel_tiempos: iat más de 5 min en el futuro da 400');
igual(200, $bcLlamar($bcToken(['iat' => time() + 200]))->status, 'test_backchannel_tiempos: iat 200 s adelantado (reloj) vale');
igual(400, $bcLlamar($bcToken(['iat' => time() - 700]))->status, 'test_backchannel_tiempos: iat de hace más de 10 min da 400');
igual(200, $bcLlamar($bcToken(['iat' => time() - 500]))->status, 'test_backchannel_tiempos: iat de hace 500 s vale');
q('DELETE FROM api_falla');

// JWKS: cacheado 10 min, se vuelve a pedir una vez ante un kid desconocido, y su caída no cuenta como falla de la IP
@unlink($bcDatos . '/cache/jwks.json');
$bcPedidos = 0;
$bcLlamar($bcToken()); $bcLlamar($bcToken());
igual(1, $bcPedidos, 'test_backchannel_jwks: dos tokens, un solo pedido del JWKS (cache)');
ok(is_file($bcDatos . '/cache/jwks.json'), 'test_backchannel_jwks: el cache vive en datos_dir/cache');
touch($bcDatos . '/cache/jwks.json', time() - 601);
clearstatcache();
$bcLlamar($bcToken());
igual(2, $bcPedidos, 'test_backchannel_jwks: vencidos los 10 min se pide de nuevo');
$bcNuevaClave = $bcNueva();
$bcJwks = ['keys' => [$bcJwk('k1', $bcClave), $bcJwk('k2', $bcNuevaClave)]];   // ITHub rotó: agrega k2
$bcPedidos = 0;
igual(200, $bcLlamar($bcToken([], $bcNuevaClave, ['kid' => 'k2']))->status, 'test_backchannel_jwks: kid nuevo se acepta tras volver a pedir el JWKS');
igual(1, $bcPedidos, 'test_backchannel_jwks: kid desconocido en cache -> un solo pedido nuevo');
$bcPedidos = 0;
igual(400, $bcLlamar($bcToken([], null, ['kid' => 'k9']))->status, 'test_backchannel_jwks: kid que ITHub no tiene da 400');
igual(1, $bcPedidos, 'test_backchannel_jwks: y se pidió una sola vez, no en bucle');
q('DELETE FROM api_falla');
@unlink($bcDatos . '/cache/jwks.json');
$bcJwks = [];   // ITHub caído
$r = $bcLlamar($bcToken());
igual(503, $r->status, 'test_backchannel_jwks: sin JWKS da 503 (ITHub reintenta)');
igual(0, (int)qv('SELECT COUNT(*) FROM api_falla'), 'test_backchannel_jwks: un JWKS caído no cuenta como falla de la IP');
ok(!is_file($bcDatos . '/cache/jwks.json'), 'test_backchannel_jwks: un JWKS vacío no se cachea');
$bcJwks = ['keys' => [$bcJwk('k1', $bcClave)]];
$jwk = ['kty' => 'RSA', 'n' => b64url($bcRsa['n']), 'e' => b64url($bcRsa['e'])];
igual(openssl_pkey_get_details($bcClave)['key'], jwk_a_pem($jwk), 'test_backchannel: jwk_a_pem arma el mismo PEM que OpenSSL');
unset($GLOBALS['_oidc_http'], $GLOBALS['_config_app']['datos_dir']); $GLOBALS['_cuerpo_request'] = null;
@unlink($bcDatos . '/cache/jwks.json'); @rmdir($bcDatos . '/cache'); @rmdir($bcDatos);
@unlink($cnf);

$_COOKIE = []; $_GET = []; $_POST = []; unset($GLOBALS['_config_app']);
