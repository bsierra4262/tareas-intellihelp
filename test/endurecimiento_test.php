<?php
declare(strict_types=1);

// ============================================================
//  Endurecimiento de la revisión final del Plan 1: auth en
//  toda ruta /api/, api_uso, config en Hostinger, headers de la API y la carrera de membresías.
// ============================================================

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/errores.php';
require_once __DIR__ . '/../app/web/app/archivos.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ---- toda ruta /api/ exige credenciales ----
fx_llamar('GET', '/api/projects', null);   // carga la tabla de rutas
$vistas = 0; $sinAuth = [];
foreach ($GLOBALS['_rutas'] as [$metodo, , $h, $patron]) {
    if (!str_starts_with($patron, '/api/') || in_array("$metodo $patron", RUTAS_PUBLICAS, true)) { continue; }
    // '::nombre' -> ':1'; '[:]' se protege con un marcador para que el ':nombre' siguiente se reemplace; al final el marcador vuelve a ':'.
    $path = str_replace("\x01", ':', preg_replace('/:[A-Za-z_]\w*/', '1', str_replace('[:]', "\x01", preg_replace('/::[A-Za-z_]\w*/', ':1', $patron))));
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
// En CLI headers_list() no ve los headers: nosniff se prueba por el resultado de cabeceras_seguridad() (ruling F24);
// Cache-Control sigue siendo un header literal de emitir_respuesta.
$src = (string)file_get_contents(__DIR__ . '/../app/web/app/respuesta.php');
$api = substr($src, (int)strpos($src, 'function emitir_respuesta'), 700);
ok(str_contains($api, "'Cache-Control: no-store'") && str_contains($api, "cabeceras_seguridad('api'"), 'respuesta: emitir_respuesta manda Cache-Control no-store y las cabeceras de seguridad');
igual('nosniff', cabeceras_seguridad('api', false)['X-Content-Type-Options'] ?? null, 'respuesta: las cabeceras de la API llevan nosniff');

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

// ============================================================
//  Arrastre de la Task 24
// ============================================================

// ---- cuerpo_request: primero el JSON, $_POST solo si no hay un objeto JSON ----
igual(['a' => 1], cuerpo_de('{"a":1}', ['b' => '2']), 'test_cuerpo_json_primero: JSON con Content-Type de formulario gana a $_POST');
igual(['b' => '2'], cuerpo_de('', ['b' => '2']), 'test_cuerpo_json_primero: multipart (input vacío) usa $_POST');
igual(['b' => '2'], cuerpo_de('[1,2]', ['b' => '2']), 'test_cuerpo_json_primero: una lista JSON no es un cuerpo: usa $_POST');
igual(['b' => '2'], cuerpo_de('b=2', ['b' => '2']), 'test_cuerpo_json_primero: formulario urlencoded usa $_POST');
igual([], cuerpo_de('no es json', []), 'test_cuerpo_json_primero: sin nada, []');

// ---- tras_commit/en_transaccion en la capa de base; archivos.php no depende de api/escritura.php ----
igual('db.php', basename((string)(new ReflectionFunction('tras_commit'))->getFileName()), 'test_tras_commit_capa_baja: tras_commit vive en db.php');
igual('db.php', basename((string)(new ReflectionFunction('en_transaccion'))->getFileName()), 'test_tras_commit_capa_baja: en_transaccion vive en db.php');
ok(!str_contains((string)file_get_contents(__DIR__ . '/../app/web/app/archivos.php'), 'escritura.php'), 'test_tras_commit_capa_baja: archivos.php no requiere api/escritura.php');
$corrio = false;
en_transaccion(function () use (&$corrio) { tras_commit(function () use (&$corrio) { $corrio = true; }); ok(!$corrio, 'test_tras_commit_capa_baja: dentro de la transacción espera'); });
ok($corrio, 'test_tras_commit_capa_baja: corre después del commit');
$corrio = false;
try { en_transaccion(function () use (&$corrio) { tras_commit(function () use (&$corrio) { $corrio = true; }); throw new RuntimeException('x'); }); } catch (RuntimeException) {}
ok(!$corrio, 'test_tras_commit_capa_baja: con rollback no corre');

// ---- la purga de api_uso nunca rompe un request ----
$r = null;
$logPrevio = ini_get('error_log');
$logTmp = tempnam(sys_get_temp_dir(), 'log');
ini_set('error_log', $logTmp);   // el error va al log, no a la salida de la batería
try { purgar_api_uso_a_veces(1, function (): int { throw new PDOException('tabla bloqueada'); }); $r = 'sigue'; } catch (Throwable $e) { $r = $e; }
ini_set('error_log', (string)$logPrevio);
igual('sigue', $r, 'test_purga_api_uso_segura: un error al purgar no sube');
ok(str_contains((string)file_get_contents($logTmp), 'tabla bloqueada'), 'test_purga_api_uso_segura: el error queda en el log');
@unlink($logTmp);
$borradas = 0;
purgar_api_uso_a_veces(1, function () use (&$borradas): int { $borradas++; return 0; });
igual(1, $borradas, 'test_purga_api_uso_segura: con 1 de 1 purga siempre');
ok(str_contains((string)file_get_contents(__DIR__ . '/../app/web/app/auth_api.php'), 'purgar_api_uso_a_veces()'), 'test_purga_api_uso_segura: usuario_api usa la purga segura');

// ---- el 500 de respaldo (bootstrap sin cargar) y el del apagado llevan no-store y nosniff ----
$c5 = cabeceras_500_crudo();
igual(['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'],
    array_intersect_key($c5, ['Content-Type' => 1, 'Cache-Control' => 1, 'X-Content-Type-Options' => 1]), 'test_500_crudo_cabeceras: no-store y nosniff');
$idx = (string)file_get_contents(__DIR__ . '/../app/web/index.php');
ok(str_contains($idx, 'responder_500_crudo()') && !str_contains($idx, "header('Content-Type"), 'test_500_crudo_cabeceras: index.php usa la misma respuesta cruda');
