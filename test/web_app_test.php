<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

$pdo = test_db();
db_usar($pdo);

const WA_ISSUER = 'https://ithub.test';
$GLOBALS['_config_app'] = [
    'base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba',
    'oidc' => ['issuer' => WA_ISSUER, 'client_id' => 'tareas', 'client_secret' => 'sec', 'scopes' => 'openid email profile',
               'roles_attribute' => 'roles', 'admin_roles' => ['admin'], 'project_owner_roles' => ['responsable'],
               'board_user_roles' => ['usuario']],
];

function wa_web(callable $h, array $p = []): ?RespuestaWeb {
    $GLOBALS['_set_cookies'] = [];
    try { $h($p); } catch (RespuestaWeb $r) { return $r; }
    return null;
}
function wa_cookie(string $n): ?array {
    foreach (array_reverse($GLOBALS['_set_cookies'] ?? []) as $c) { if ($c['nombre'] === $n) { return $c; } }
    return null;
}
/** GET de una URL de la SPA por el router real. */
function wa_get(string $uri): ?RespuestaWeb {
    $_SERVER = ['REMOTE_ADDR' => '5.5.5.5', 'HTTP_USER_AGENT' => 'UA', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri];
    return wa_web(fn() => despachar('GET', $uri));
}

// Otras pruebas limpian las rutas: se registran de nuevo.
rutas_limpiar();
require __DIR__ . '/../app/web/app/rutas.php';

fx_usuario(1, 'boardUser', ['email' => 'ana@x.com', 'name' => 'Ana']);

// ---- test_app_sin_sesion_va_a_ithub ----
$_COOKIE = [];
$r = wa_get('/boards/1');
igual(302, $r?->status, 'app sin sesión: 302');
ok(str_starts_with($r->headers['Location'] ?? '', WA_ISSUER . '/oauth/authorize?'), 'app sin sesión: va al authorize de ITHub');
$c = wa_cookie('tareas_oidc');
$est = cookie_verificar((string)($c['valor'] ?? ''));
igual('/boards/1', $est['volver'] ?? null, 'app sin sesión: la cookie firmada guarda volver');

// ---- test_volver_a_tarjeta ----
/** Arranca el login con $volver y completa el callback; devuelve la respuesta del callback. */
function wa_callback(string $volver): ?RespuestaWeb {
    $_COOKIE = [];
    $_SERVER = ['REMOTE_ADDR' => '5.5.5.5', 'HTTP_USER_AGENT' => 'UA', 'REQUEST_URI' => $volver];
    $GLOBALS['_set_cookies'] = [];
    $inicio = null;
    try { oidc_iniciar($volver); } catch (RespuestaWeb $r) { $inicio = $r; }
    parse_str((string)parse_url($inicio->headers['Location'], PHP_URL_QUERY), $q);
    $cookie = (string)wa_cookie('tareas_oidc')['valor'];
    $GLOBALS['_oidc_http'] = function (string $url) use ($q): array {
        if (str_ends_with($url, '/oauth/token')) {
            $pl = rtrim(strtr(base64_encode(json_encode(['iss' => WA_ISSUER, 'aud' => 'tareas', 'sub' => 's1', 'nonce' => $q['nonce']])), '+/', '-_'), '=');
            return ['access_token' => 'at', 'id_token' => "x.$pl.y"];
        }
        return ['sub' => 's1', 'email' => 'ana@x.com', 'email_verified' => true, 'name' => 'Ana', 'roles' => ['usuario']];
    };
    $_COOKIE = ['tareas_oidc' => $cookie];
    $_GET = ['code' => 'cod', 'state' => $q['state']];
    return wa_web('web_oidc_callback');
}
$r = wa_callback('/cards/7?x=1');
igual(302, $r?->status, 'volver: callback redirige');
igual('/cards/7?x=1', $r?->headers['Location'] ?? null, 'volver: a la tarjeta, con su query');

// ---- test_volver_externo_ignorado ----
foreach (["/\t/evil.com", "/\x0b/evil.com", '/ /evil.com', "/x\0y", "/\r/evil.com", '//evil.com', '/\evil.com', 'https://evil.com', '/api/projects', "/a\r\nSet-Cookie: x=1", '/' . str_repeat('a', 600)] as $malo) {
    $r = wa_callback($malo);
    igual('/', $r?->headers['Location'] ?? null, 'volver externo ignorado: ' . substr(json_encode($malo), 0, 30));
}
ok(volver_seguro('/boards/3') && volver_seguro('/?a=1') && !volver_seguro(null) && !volver_seguro('') && !volver_seguro('x'), 'volver_seguro: casos básicos');

// ---- test_app_con_sesion ----
$_COOKIE = []; $_SERVER = ['REMOTE_ADDR' => '8.8.8.8'];
$tok = iniciar_sesion(['id' => 1], false);
$_COOKIE = [SESION_COOKIE => $tok];
$v = assets_version();
ok((bool)preg_match('/^[0-9a-f]{10}$/', $v), 'assets_version: 10 hex');
igual($v, assets_version(), 'assets_version: estable');
// ---- test_version_escrita_por_deploy: la huella del deploy (app/version_assets) gana a las fechas ----
$tmpv = sys_get_temp_dir() . '/tareas_version_' . getmypid();
@mkdir($tmpv . '/assets', 0777, true);
file_put_contents($tmpv . '/assets/a.js', 'x');
$porFechas = assets_version_de($tmpv . '/no_existe', $tmpv . '/assets');
ok((bool)preg_match('/^[0-9a-f]{10}$/', $porFechas), 'version: sin archivo se calcula de las fechas (10 hex)');
file_put_contents($tmpv . '/version_assets', "abcdef0123\n");
igual('abcdef0123', assets_version_de($tmpv . '/version_assets', $tmpv . '/assets'), 'version: la del archivo del deploy');
file_put_contents($tmpv . '/version_assets', '../../etc');
igual($porFechas, assets_version_de($tmpv . '/version_assets', $tmpv . '/assets'), 'version: un archivo inválido se ignora');
@unlink($tmpv . '/version_assets'); @unlink($tmpv . '/assets/a.js'); @rmdir($tmpv . '/assets'); @rmdir($tmpv);
igual(['X-Tareas-Version' => $v], cabecera_version(), 'version: header X-Tareas-Version con la huella');
$srcResp = (string)file_get_contents(__DIR__ . '/../app/web/app/respuesta.php');
$emit = substr($srcResp, (int)strpos($srcResp, 'function emitir_respuesta'), 700);
ok(str_contains($emit, 'mandar_cabeceras(cabecera_version())'), 'version: emitir_respuesta manda X-Tareas-Version en toda respuesta de la API');
foreach (['/', '/projects/5', '/boards/1', '/cards/9', '/mis-tarjetas', '/buscar', '/notificaciones', '/perfil', '/admin'] as $uri) {
    $r = wa_get($uri);
    igual(200, $r?->status, "app con sesión: $uri da 200");
}
$r = wa_get('/boards/1');
$html = $r->html;
ok(str_contains($html, '<meta name="csrf-token" content="' . csrf_token($tok) . '">'), 'app: meta csrf-token');
ok(str_contains($html, '<script type="module" src="/assets/v/' . $v . '/js/main.js">'), 'app: script módulo versionado');
ok(str_contains($html, 'lang="es"'), 'app: lang es');
ok(str_contains($html, 'href="/assets/v/' . $v . '/css/tokens.css"') && str_contains($html, 'href="/manifest.webmanifest"')
    && str_contains($html, '<meta name="theme-color" content="#663399">') && str_contains($html, '<noscript>'), 'app: css, manifest, theme-color, noscript');
$css = assets_css();
igual(['fuentes.css', 'tokens.css', 'colores.css', 'base.css'], array_slice($css, 0, 4), 'assets_css: las de base primero');
igual('celular.css', end($css), 'assets_css: celular.css al final (ajusta a las demás)');
ok(str_contains($html, 'href="/assets/v/' . $v . '/css/celular.css"></head>'), 'app: celular.css es el último <link>');
$csp = $r->headers['Content-Security-Policy'] ?? '';
ok(str_contains($csp, "script-src 'self'") && !str_contains($csp, 'unsafe-inline') && str_contains($csp, "form-action 'self' " . WA_ISSUER)
    && str_contains($csp, "worker-src 'self'") && str_contains($csp, "frame-ancestors 'none'"), 'app: CSP estricta con el issuer en form-action');
igual('DENY', $r->headers['X-Frame-Options'] ?? null, 'app: X-Frame-Options');
ok(str_contains($r->headers['Permissions-Policy'] ?? '', 'camera=()'), 'app: Permissions-Policy');
igual($csp, cabeceras_app()['Content-Security-Policy'], 'cabeceras_app: coincide');
ok(isset(cabeceras_app()['Referrer-Policy'], cabeceras_app()['X-Content-Type-Options']), 'cabeceras_app: conserva las de seguridad');

// ---- test_arranque_escapa_script ----
q("UPDATE user_account SET name = '</script><script>alert(1)</script>' WHERE id = 1");
$r = wa_get('/');
igual(substr_count($r->html, '<script'), substr_count($r->html, '</script>'), 'arranque: una sola </script> por cada <script');
preg_match('#<script type="application/json" id="arranque">(.*?)</script>#s', $r->html, $m);
$arr = json_decode($m[1] ?? 'null', true);
igual('</script><script>alert(1)</script>', $arr['usuario']['name'] ?? null, 'arranque: el nombre vuelve intacto');
igual(csrf_token($tok), $arr['csrf'] ?? null, 'arranque: csrf');
igual(['es', 'sistema', $v], [$arr['idioma'] ?? null, $arr['tema'] ?? null, $arr['version'] ?? null], 'arranque: idioma, tema y versión');
ok(is_array($arr) && array_key_exists('vapidPublica', $arr) && $arr['vapidPublica'] === null, 'arranque: vapidPublica null sin config');
igual(subida_limite_efectivo(), $arr['maxSubida'] ?? null, 'arranque: maxSubida = límite efectivo de subida');

// ---- test_idioma_ingles ----
q("UPDATE user_account SET language = 'en-US' WHERE id = 1");
$r = wa_get('/');
ok(str_contains($r->html, '<html lang="en"'), 'idioma: en-US -> lang en');
q('UPDATE user_account SET language = NULL WHERE id = 1');
ok(str_contains(wa_get('/')->html, '<html lang="es"'), 'idioma: nulo -> es');

// ---- test_api_sigue_en_json ----
$_COOKIE = [];
$_SERVER = ['REMOTE_ADDR' => '5.5.5.5', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/nada'];
$st = null;
try { despachar('GET', '/api/nada'); } catch (RespuestaApi $e) { $st = $e->status; }
igual(404, $st, 'api: /api/nada sigue dando 404 JSON');

// ---- test_usuario_forzado ----
$_COOKIE = []; $_SERVER = ['REMOTE_ADDR' => '6.6.6.6', 'REQUEST_URI' => '/api/projects', 'REQUEST_METHOD' => 'POST'];
$antes = (int)qv('SELECT COUNT(*) FROM api_uso');
$GLOBALS['_usuario_forzado'] = ['id' => '1', 'name' => 'Forzado'];
$u = usuario_api();
unset($GLOBALS['_usuario_forzado']);
igual('Forzado', $u['name'], 'usuario_forzado: lo devuelve tal cual');
igual($antes, (int)qv('SELECT COUNT(*) FROM api_uso'), 'usuario_forzado: no inserta en api_uso');
$st = null;
try { usuario_api(); } catch (RespuestaApi $e) { $st = $e->status; }
igual(401, $st, 'usuario_forzado: sin el global vuelve a exigir credenciales');

// ---- pagina_html usa fuentes y tokens locales ----
ok(str_contains(pagina_html('X', ''), '/css/fuentes.css') && str_contains(pagina_html('X', ''), '/css/tokens.css'), 'pagina_html: links a fuentes y tokens locales');
