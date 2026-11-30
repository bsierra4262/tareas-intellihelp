<?php
declare(strict_types=1);

// ============================================================
//  Endurecimiento de la revisión final del Plan 1: errores PHP que no se filtran, auth en
//  toda ruta /api/, api_uso, config en Hostinger, headers de la API y la carrera de membresías.
// ============================================================

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/errores.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ---- display_errors apagado y warnings como excepciones ----
$antesDisplay = ini_get('display_errors');
ini_set('display_errors', '1');
instalar_manejo_errores();
igual('0', ini_get('display_errors'), 'errores: display_errors queda apagado');
igual('1', ini_get('log_errors'), 'errores: log_errors queda prendido');
$cap = null;
try { $x = []; echo $x['no_existe']; } catch (ErrorException $e) { $cap = $e; }
ok($cap !== null, 'errores: un warning se vuelve ErrorException (clean 500 en index.php)');
$cap = null;
try { @file_get_contents('/no/existe/nunca'); } catch (ErrorException $e) { $cap = $e; }
ok($cap === null, 'errores: el operador @ sigue silenciando');
restore_error_handler();
ini_set('display_errors', (string)$antesDisplay);

// El front controller de punta a punta: con display_errors=1 en el php de afuera, un warning en un
// handler sale como JSON 500 limpio y sin rutas del servidor.
$tmp = sys_get_temp_dir() . '/tareas_front_' . getmypid();
@mkdir($tmp);
file_put_contents("$tmp/rutas.php", "<?php ruta('GET', '/api/boom', function (array \$p) { \$a = []; echo \$a['x']; });");
// En Windows el php de desarrollo trae las extensiones apagadas (ver bin/test.sh); en el servidor ya vienen.
$ini = ['-d', 'display_errors=1', '-d', 'html_errors=0'];
if (PHP_OS_FAMILY === 'Windows') {
    $ini = array_merge($ini, ['-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=curl', '-d', 'extension=pdo_mysql']);
}
$script = '<?php $_SERVER["REQUEST_METHOD"] = "GET"; $GLOBALS["_config_app"] = [];' . "\n"
    . 'require ' . var_export(realpath(__DIR__ . '/../app/web/app/errores.php'), true) . '; instalar_manejo_errores();' . "\n"
    . 'require ' . var_export(realpath(__DIR__ . '/../app/web/app/bootstrap.php'), true) . '; require ' . var_export("$tmp/rutas.php", true) . ';' . "\n"
    . 'try { despachar("GET", "/api/boom"); } catch (RespuestaApi $r) { emitir_respuesta($r); } catch (Throwable $e) { emitir_respuesta(new RespuestaApi(500, ["code" => "E_INTERNAL", "message" => "Internal server error"])); }';
file_put_contents("$tmp/front.php", $script);
$cmd = escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $ini)) . ' ' . escapeshellarg("$tmp/front.php") . (PHP_OS_FAMILY === 'Windows' ? ' 2>NUL' : ' 2>/dev/null');
if (!function_exists('shell_exec') || in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
    echo "  [SALTEADA] front controller de punta a punta: este PHP tiene shell_exec deshabilitado
";   // el hosting lo bloquea
} else {
    $salida = (string)shell_exec($cmd);
    $j = json_decode($salida, true);
    igual('E_INTERNAL', $j['code'] ?? null, 'errores: front controller con display_errors=1 emite JSON 500 limpio');
    ok(!str_contains($salida, 'Warning') && !str_contains($salida, $tmp), 'errores: la salida no trae warnings ni rutas del servidor');
}
@unlink("$tmp/rutas.php"); @unlink("$tmp/front.php"); @rmdir($tmp);

// ---- toda ruta /api/ exige credenciales ----
fx_llamar('GET', '/api/projects', null);   // carga la tabla de rutas
$vistas = 0; $sinAuth = [];
foreach ($GLOBALS['_rutas'] as [$metodo, , $h, $patron]) {
    if (!str_starts_with($patron, '/api/')) { continue; }
    $path = preg_replace('/(?<![A-Za-z_]):[A-Za-z_][A-Za-z0-9_]*/', '1', str_replace(['[:]', '::'], ['-', ':'], $patron));
    $_SERVER = ['REMOTE_ADDR' => '7.7.7.7', 'REQUEST_URI' => $path, 'REQUEST_METHOD' => $metodo];
    $_COOKIE = [];
    $GLOBALS['_cuerpo_request'] = null;
    $vistas++;
    try { despachar($metodo, $path); $st = 'sin respuesta'; } catch (RespuestaApi $r) { $st = $r->status; }
    if ($st !== 401) { $sinAuth[] = "$metodo $patron -> $st"; }
}
ok($vistas >= 10, "rutas: el test recorre las rutas /api/ registradas ($vistas)");
igual([], $sinAuth, 'rutas: toda ruta /api/ sin credenciales responde 401');

// ---- api_uso: sólo API key / Bearer, nunca cookie; purga de las viejas ----
fx_usuario(1, 'admin');
$_COOKIE = []; $_GET = [];
$antes = (int)qv('SELECT COUNT(*) FROM api_uso');
fx_llamar('GET', '/api/projects', 1);
igual($antes + 1, (int)qv('SELECT COUNT(*) FROM api_uso'), 'api_uso: la API key registra');
$tok = bin2hex(random_bytes(16));
q('INSERT INTO session (id, user_id, access_token, remote_address, user_agent, created_at) VALUES (1, 1, ?, ?, ?, UTC_TIMESTAMP(3))', [hash('sha256', $tok), '1.1.1.1', 'UA']);
$_SERVER = ['REMOTE_ADDR' => '1.1.1.1', 'REQUEST_URI' => '/api/projects', 'REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => "Bearer $tok"];
usuario_api();
igual($antes + 2, (int)qv('SELECT COUNT(*) FROM api_uso'), 'api_uso: el Bearer registra');
$_COOKIE = [SESION_COOKIE => $tok];
$_SERVER = ['REMOTE_ADDR' => '1.1.1.1', 'REQUEST_URI' => '/api/projects', 'REQUEST_METHOD' => 'GET'];
usuario_api();
igual($antes + 2, (int)qv('SELECT COUNT(*) FROM api_uso'), 'api_uso: la cookie de la web NO registra');
$_COOKIE = [];
q('INSERT INTO api_uso (user_id, ip, ruta, ts) VALUES (1, ?, ?, UTC_TIMESTAMP(3) - INTERVAL 91 DAY)', ['2.2.2.2', '/vieja']);
q('INSERT INTO api_uso (user_id, ip, ruta, ts) VALUES (1, ?, ?, UTC_TIMESTAMP(3) - INTERVAL 89 DAY)', ['2.2.2.2', '/reciente']);
igual(1, purgar_api_uso(), 'api_uso: la purga borra sólo lo de más de 90 días');
igual(1, (int)qv("SELECT COUNT(*) FROM api_uso WHERE ruta = '/reciente'"), 'api_uso: la purga respeta lo reciente');

// ---- config en Hostinger ----
$enHostinger = '/home/u1/domains/intellihelp.tech/public_html/tareas-pr/app';
igual('/home/u1/tareas_config/tareas-pr.php', ruta_config_de($enHostinger), 'config: en Hostinger usa tareas_config/<carpeta>.php');
igual('/home/u1/tareas_config/pruebas.php', ruta_config_de('/home/u1/domains/a.tech/public_html/sub/pruebas/app'), 'config: la carpeta del sitio sale de la ruta (con subcarpetas)');
ok(!str_contains(ruta_config_de($enHostinger), 'server-config'), 'config: bajo /domains/ nunca usa la config local');
ok(!str_ends_with(ruta_config_de($enHostinger), 'tareas_config/config.php'), 'config: sin respaldo compartido config.php');
ok(str_ends_with(ruta_config_de('/dev/repo/app/web/app'), '/server-config/config.php'), 'config: fuera de Hostinger usa app/server-config/config.php');

// ---- headers y UTF-8 de la respuesta de la API ----
ob_start();
set_error_handler(fn() => true);   // en CLI header() avisa que ya hubo salida
emitir_respuesta(new RespuestaApi(200, ['n' => "bad\xB1utf8"]));
restore_error_handler();
$cuerpo = ob_get_clean();
$j = json_decode($cuerpo, true);
ok(is_array($j) && str_contains($j['n'], "\u{FFFD}"), 'respuesta: UTF-8 inválido se reemplaza y el JSON sale entero');
// En CLI headers_list() no ve los headers: se verifica en el código que emitir_respuesta los manda.
$src = (string)file_get_contents(__DIR__ . '/../app/web/app/respuesta.php');
$api = substr($src, (int)strpos($src, 'function emitir_respuesta'), 700);
ok(str_contains($api, "'Cache-Control: no-store'") && str_contains($api, "'X-Content-Type-Options: nosniff'"), 'respuesta: emitir_respuesta manda Cache-Control no-store y nosniff');

// ---- carrera de membresías: el duplicado de la base da el mismo 409 que la verificación previa ----
fx_proyecto(1); fx_manager(1, 1, 1); fx_board(1, 1); fx_lista(1, 1, 'active'); fx_card(1, 1, 1);
fx_usuario(2, 'boardUser'); fx_membresia(1, 1, 1, 2);
$caso = function (callable $f): ?RespuestaApi { try { $f(); } catch (RespuestaApi $r) { return $r; } return null; };
$r = $caso(fn() => o_409_si_duplicado(fn() => insertar_fila('project_manager', ['id' => 99, 'project_id' => 1, 'user_id' => 1]), 'User already project manager'));
igual([409, ['code' => 'E_CONFLICT', 'message' => 'User already project manager']], [$r?->status, $r?->cuerpo], 'carrera: project_manager duplicado en la base da 409');
$r = $caso(fn() => o_409_si_duplicado(fn() => insertar_fila('board_membership', ['id' => 99, 'project_id' => 1, 'board_id' => 1, 'user_id' => 2, 'role' => 'editor', 'can_comment' => null]), 'User already board member'));
igual([409, ['code' => 'E_CONFLICT', 'message' => 'User already board member']], [$r?->status, $r?->cuerpo], 'carrera: board_membership duplicada en la base da 409');
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
$r = $caso(fn() => o_409_si_duplicado(fn() => en_transaccion(fn() => insertar_fila('card_membership', ['id' => 99, 'card_id' => 1, 'user_id' => 2])), 'User already card member'));
igual([409, ['code' => 'E_CONFLICT', 'message' => 'User already card member']], [$r?->status, $r?->cuerpo], 'carrera: card_membership duplicada en la base da 409');
ok(!db()->inTransaction(), 'carrera: no queda transacción abierta');
$r = null;
try { o_409_si_duplicado(fn() => q('INSERT INTO inexistente_xx VALUES (1)'), 'x'); } catch (PDOException $e) { $r = $e; }
ok($r instanceof PDOException, 'carrera: otros errores de base siguen subiendo (no se disfrazan de 409)');
