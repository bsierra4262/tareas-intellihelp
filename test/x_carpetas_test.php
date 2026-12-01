<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/migraciones.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Carpetas de proyectos del menú lateral (/api/x/folders, PUT /api/x/projects/:id/folder): compartidas,
//  las administran admin y projectOwner; mover un proyecto, admin o manager de ese proyecto. Migración 009.
// ============================================================

$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba'];
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);

fx_usuario(1, 'admin');          // admin, no es manager de nada
fx_usuario(2, 'projectOwner');   // manager de 10 y 11
fx_usuario(3, 'boardUser');      // miembro de un tablero de 10; manager de 12
fx_usuario(4, 'boardUser');      // nada
fx_usuario(5, 'projectOwner');   // nada
fx_proyecto(10, 'Julio 2026');
fx_proyecto(11, 'Agosto 2026');
fx_proyecto(12, 'Privado de 3');
fx_manager(20, 10, 2);
fx_manager(21, 11, 2);
fx_manager(22, 12, 3);
q('UPDATE project SET owner_project_manager_id = 22 WHERE id = 12');   // privado: el admin no lo ve
fx_board(100, 10, 'Tablero julio');
fx_membresia(1001, 100, 10, 3, 'editor');

// ---- test_x_carpetas_migracion ----
ok(in_array(9, array_map('intval', q('SELECT version FROM esquema_version')->fetchAll(PDO::FETCH_COLUMN)), true),
    'test_x_carpetas_migracion: test_db() aplica la 009');
$hay = q("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'x_carpeta%'")
    ->fetchAll(PDO::FETCH_COLUMN);
sort($hay);
igual(['x_carpeta', 'x_carpeta_proyecto'], $hay, 'test_x_carpetas_migracion: crea x_carpeta y x_carpeta_proyecto');
db_cargar_script(db(), (string)file_get_contents(__DIR__ . '/../app/db/migraciones/009_x_carpetas.sql'));
ok(true, 'test_x_carpetas_migracion: correrla otra vez no falla (idempotente)');

// ---- test_x_carpetas_crear ----
$r = fx_llamar('POST', '/api/x/folders', 2, ['name' => '  Tareas ITHOS ']);
igual(200, $r->status, 'test_x_carpetas_crear: projectOwner crea (200)');
$carpeta = $r->cuerpo['item'] ?? [];
ok(is_string($carpeta['id'] ?? null) && id_valido($carpeta['id']), 'test_x_carpetas_crear: id como string');
igual(['Tareas ITHOS', 65536.0], [$carpeta['name'] ?? null, $carpeta['position'] ?? null], 'test_x_carpetas_crear: nombre recortado y primera posición');
$r = fx_llamar('POST', '/api/x/folders', 1, ['name' => 'Otra', 'position' => 10]);
igual([200, 10.0], [$r->status, $r->cuerpo['item']['position'] ?? null], 'test_x_carpetas_crear: admin crea con position');
$otra = $r->cuerpo['item']['id'] ?? '';
$r = fx_llamar('POST', '/api/x/folders', 1, ['name' => 'Tercera']);
igual(131072.0, $r->cuerpo['item']['position'] ?? null, 'test_x_carpetas_crear: sin position va al final');
$tercera = $r->cuerpo['item']['id'] ?? '';
igual(403, fx_llamar('POST', '/api/x/folders', 3, ['name' => 'No'])->status, 'test_x_carpetas_crear: boardUser no crea (403)');
igual(400, fx_llamar('POST', '/api/x/folders', 2, ['name' => '   '])->status, 'test_x_carpetas_crear: nombre vacío 400');
igual(400, fx_llamar('POST', '/api/x/folders', 2, [])->status, 'test_x_carpetas_crear: sin nombre 400');
igual(400, fx_llamar('POST', '/api/x/folders', 2, ['name' => str_repeat('a', 129)])->status, 'test_x_carpetas_crear: nombre largo 400');
igual(401, fx_llamar('POST', '/api/x/folders', null, ['name' => 'x'])->status, 'test_x_carpetas_crear: sin sesión 401');

// ---- test_x_carpetas_renombrar_ordenar ----
$r = fx_llamar('PATCH', "/api/x/folders/{$carpeta['id']}", 5, ['name' => 'Tareas ITHOS 2026', 'position' => 1]);
igual([200, 'Tareas ITHOS 2026', 1.0], [$r->status, $r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['position'] ?? null],
    'test_x_carpetas_renombrar_ordenar: otro projectOwner renombra y ordena (compartidas)');
igual(403, fx_llamar('PATCH', "/api/x/folders/{$carpeta['id']}", 3, ['name' => 'X'])->status, 'test_x_carpetas_renombrar_ordenar: boardUser 403');
igual(404, fx_llamar('PATCH', '/api/x/folders/999999', 2, ['name' => 'X'])->status, 'test_x_carpetas_renombrar_ordenar: carpeta inexistente 404');
igual(400, fx_llamar('PATCH', "/api/x/folders/{$carpeta['id']}", 2, ['name' => ''])->status, 'test_x_carpetas_renombrar_ordenar: nombre vacío 400');
igual(400, fx_llamar('PATCH', '/api/x/folders/abc', 2, ['name' => 'X'])->status, 'test_x_carpetas_renombrar_ordenar: id inválido 400');

// ---- test_x_carpetas_mover_proyecto ----
q('DELETE FROM cambio');
$r = fx_llamar('PUT', '/api/x/projects/10/folder', 2, ['folderId' => $carpeta['id']]);
igual([200, ['projectId' => '10', 'folderId' => $carpeta['id']]], [$r->status, $r->cuerpo['item'] ?? null],
    'test_x_carpetas_mover_proyecto: el manager lo mete en la carpeta');
igual($carpeta['id'], (string)qv('SELECT carpeta_id FROM x_carpeta_proyecto WHERE project_id = 10'), 'test_x_carpetas_mover_proyecto: queda la fila');
ok($cuenta('cambio', "evento = 'xProjectFolderUpdate' AND project_id = 10") === 1, 'test_x_carpetas_mover_proyecto: avisa en /changes del proyecto');
igual(0, $cuenta('webhook_envio'), 'test_x_carpetas_mover_proyecto: no va a webhooks');
igual(200, fx_llamar('PUT', '/api/x/projects/10/folder', 2, ['folderId' => $carpeta['id']])->status, 'test_x_carpetas_mover_proyecto: repetir es idempotente');
igual(1, $cuenta('x_carpeta_proyecto', 'project_id = 10'), 'test_x_carpetas_mover_proyecto: sigue una sola fila');
$r = fx_llamar('PUT', '/api/x/projects/11/folder', 1, ['folderId' => $carpeta['id']]);
igual(200, $r->status, 'test_x_carpetas_mover_proyecto: el admin mueve un proyecto compartido sin ser manager');
igual(403, fx_llamar('PUT', '/api/x/projects/10/folder', 3, ['folderId' => $otra])->status,
    'test_x_carpetas_mover_proyecto: miembro de un tablero (ve el proyecto, no es manager) 403');
igual(404, fx_llamar('PUT', '/api/x/projects/10/folder', 4, ['folderId' => $otra])->status, 'test_x_carpetas_mover_proyecto: quien no lo ve 404');
igual(404, fx_llamar('PUT', '/api/x/projects/12/folder', 1, ['folderId' => $otra])->status,
    'test_x_carpetas_mover_proyecto: admin con un proyecto privado ajeno 404');
igual(404, fx_llamar('PUT', '/api/x/projects/999999/folder', 1, ['folderId' => $otra])->status, 'test_x_carpetas_mover_proyecto: proyecto inexistente 404');
igual(404, fx_llamar('PUT', '/api/x/projects/10/folder', 2, ['folderId' => '999999'])->status, 'test_x_carpetas_mover_proyecto: carpeta inexistente 404');
igual(400, fx_llamar('PUT', '/api/x/projects/10/folder', 2, [])->status, 'test_x_carpetas_mover_proyecto: sin folderId 400');
$r = fx_llamar('PUT', '/api/x/projects/12/folder', 3, ['folderId' => $tercera]);
igual(200, $r->status, 'test_x_carpetas_mover_proyecto: un boardUser manager de su proyecto lo mueve');

// ---- test_x_carpetas_listar (visibilidad) ----
$r = fx_llamar('GET', '/api/x/folders', 2);
igual(200, $r->status, 'test_x_carpetas_listar: 200');
igual([[$carpeta['id'], 'Tareas ITHOS 2026', 1.0], [$otra, 'Otra', 10.0], [$tercera, 'Tercera', 131072.0]],
    array_map(fn($c) => [$c['id'], $c['name'], $c['position']], $r->cuerpo['items'] ?? []),
    'test_x_carpetas_listar: quien administra carpetas las ve todas (también vacías), por posición');
$pf = $r->cuerpo['included']['projectFolders'] ?? [];
usort($pf, fn($a, $b) => strcmp($a['projectId'], $b['projectId']));
igual([['projectId' => '10', 'folderId' => $carpeta['id']], ['projectId' => '11', 'folderId' => $carpeta['id']]], $pf,
    'test_x_carpetas_listar: projectFolders sólo de proyectos que ve (12 es privado de 3)');
$r = fx_llamar('GET', '/api/x/folders', 3);
igual([$carpeta['id'], $tercera], array_column($r->cuerpo['items'] ?? [], 'id'),
    'test_x_carpetas_listar: boardUser ve sólo las carpetas con algún proyecto visible');
$pf = $r->cuerpo['included']['projectFolders'] ?? [];
usort($pf, fn($a, $b) => strcmp($a['projectId'], $b['projectId']));
igual([['projectId' => '10', 'folderId' => $carpeta['id']], ['projectId' => '12', 'folderId' => $tercera]], $pf,
    'test_x_carpetas_listar: boardUser ve la ubicación de 10 (miembro) y 12 (manager), no la de 11');
$r = fx_llamar('GET', '/api/x/folders', 4);
igual([200, [], []], [$r->status, $r->cuerpo['items'] ?? null, $r->cuerpo['included']['projectFolders'] ?? null],
    'test_x_carpetas_listar: quien no ve nada recibe listas vacías');
$r = fx_llamar('GET', '/api/x/folders', 1);
igual(3, count($r->cuerpo['items'] ?? []), 'test_x_carpetas_listar: el admin las ve todas');
igual(['10', '11'], array_values(array_map('strval', array_column($r->cuerpo['included']['projectFolders'] ?? [], 'projectId'))),
    'test_x_carpetas_listar: el admin no ve la ubicación del privado ajeno');
igual(401, fx_llamar('GET', '/api/x/folders', null)->status, 'test_x_carpetas_listar: sin sesión 401');

// ---- test_x_carpetas_quitar_proyecto ----
$r = fx_llamar('PUT', '/api/x/projects/11/folder', 2, ['folderId' => null]);
igual([200, ['projectId' => '11', 'folderId' => null]], [$r->status, $r->cuerpo['item'] ?? null], 'test_x_carpetas_quitar_proyecto: folderId null lo saca');
igual(0, $cuenta('x_carpeta_proyecto', 'project_id = 11'), 'test_x_carpetas_quitar_proyecto: se borra la fila');
ok($cuenta('cambio', "evento = 'xProjectFolderDelete' AND project_id = 11") === 1, 'test_x_carpetas_quitar_proyecto: avisa xProjectFolderDelete');
igual(200, fx_llamar('PUT', '/api/x/projects/11/folder', 2, ['folderId' => null])->status, 'test_x_carpetas_quitar_proyecto: suelto otra vez, 200');

// ---- test_x_carpetas_cambios ----
q('DELETE FROM cambio');
fx_llamar('PATCH', "/api/x/folders/$otra", 1, ['name' => 'Otra bis']);
$destinos = array_map('strval', q("SELECT user_id FROM cambio WHERE evento = 'xFolderUpdate' AND user_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
sort($destinos);
igual(['1', '2', '5'], $destinos, 'test_x_carpetas_cambios: una carpeta sin proyectos se avisa a admins y projectOwners');
q('DELETE FROM cambio');
fx_llamar('PATCH', "/api/x/folders/{$carpeta['id']}", 1, ['position' => 2]);
$destinos = array_map('strval', q("SELECT user_id FROM cambio WHERE evento = 'xFolderUpdate' AND user_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
sort($destinos);
igual(['1', '2', '3', '5'], $destinos, 'test_x_carpetas_cambios: con proyectos, también a quien ve alguno (3 es miembro de 100)');
$fila = json_decode((string)qv("SELECT datos FROM cambio WHERE evento = 'xFolderUpdate' LIMIT 1"), true);
igual(['id' => $carpeta['id'], 'name' => 'Tareas ITHOS 2026', 'position' => 2.0], $fila['item'] ?? null, 'test_x_carpetas_cambios: el ítem es la carpeta');

// ---- test_x_carpetas_borrar ----
q('DELETE FROM cambio');
igual(403, fx_llamar('DELETE', "/api/x/folders/$tercera", 3)->status, 'test_x_carpetas_borrar: boardUser 403');
$r = fx_llamar('DELETE', "/api/x/folders/$tercera", 2);
igual([200, $tercera], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_x_carpetas_borrar: projectOwner la borra');
igual([0, 0], [$cuenta('x_carpeta', 'id = ?', [$tercera]), $cuenta('x_carpeta_proyecto', 'carpeta_id = ?', [$tercera])],
    'test_x_carpetas_borrar: se va la carpeta y sus filas');
igual(1, $cuenta('project', 'id = 12'), 'test_x_carpetas_borrar: el proyecto queda (suelto)');
ok($cuenta('cambio', "evento = 'xFolderDelete' AND user_id = 3") === 1, 'test_x_carpetas_borrar: avisa xFolderDelete a quien veía un proyecto de adentro');
igual(404, fx_llamar('DELETE', "/api/x/folders/$tercera", 2)->status, 'test_x_carpetas_borrar: otra vez 404');

// ---- test_x_carpetas_borrar_proyecto ----
fx_proyecto(13, 'Para borrar');
fx_manager(23, 13, 2);
fx_llamar('PUT', '/api/x/projects/13/folder', 2, ['folderId' => $otra]);
igual(1, $cuenta('x_carpeta_proyecto', 'project_id = 13'), 'test_x_carpetas_borrar_proyecto: está en la carpeta');
igual(200, fx_llamar('DELETE', '/api/projects/13', 2)->status, 'test_x_carpetas_borrar_proyecto: DELETE /api/projects/:id 200');
igual(0, $cuenta('x_carpeta_proyecto', 'project_id = 13'), 'test_x_carpetas_borrar_proyecto: se va su fila');
igual(1, $cuenta('x_carpeta', 'id = ?', [$otra]), 'test_x_carpetas_borrar_proyecto: la carpeta queda');

// ---- test_x_carpetas_auto_ubicacion ----
// 2 creó 10 (en la carpeta) y 11 (suelto); el más reciente de los suyos decide.
q("UPDATE project SET created_at = '2026-07-01 10:00:00.000' WHERE id = 10");
q("UPDATE project SET created_at = '2026-06-01 10:00:00.000' WHERE id = 11");
$r = fx_llamar('POST', '/api/projects', 2, ['type' => 'private', 'name' => 'Septiembre 2026']);
igual(200, $r->status, 'test_x_carpetas_auto_ubicacion: POST /api/projects 200');
$nuevo = $r->cuerpo['item']['id'] ?? '';
igual($carpeta['id'], (string)qv('SELECT carpeta_id FROM x_carpeta_proyecto WHERE project_id = ?', [$nuevo]),
    'test_x_carpetas_auto_ubicacion: entra a la carpeta del proyecto anterior más reciente del mismo creador');
ok(!array_key_exists('folderId', $r->cuerpo['item'] ?? []) && array_keys($r->cuerpo['included'] ?? []) === ['projectManagers'],
    'test_x_carpetas_auto_ubicacion: la respuesta de Planka no cambia');
ok($cuenta('cambio', "evento = 'xProjectFolderUpdate' AND project_id = ?", [$nuevo]) === 1, 'test_x_carpetas_auto_ubicacion: avisa la ubicación');
// El más reciente de 2 ahora es el nuevo (en carpeta). Si lo saco, el siguiente cae suelto.
fx_llamar('PUT', "/api/x/projects/$nuevo/folder", 2, ['folderId' => null]);
$r = fx_llamar('POST', '/api/projects', 2, ['type' => 'shared', 'name' => 'Octubre 2026']);
igual(0, $cuenta('x_carpeta_proyecto', 'project_id = ?', [$r->cuerpo['item']['id'] ?? '']),
    'test_x_carpetas_auto_ubicacion: si el anterior está suelto, el nuevo queda suelto');
// Un creador sin proyectos anteriores: suelto. Los de otro creador no cuentan.
$r = fx_llamar('POST', '/api/projects', 5, ['type' => 'private', 'name' => 'Primero de 5']);
igual(0, $cuenta('x_carpeta_proyecto', 'project_id = ?', [$r->cuerpo['item']['id'] ?? '']),
    'test_x_carpetas_auto_ubicacion: sin proyecto anterior propio, suelto');
// Ser manager agregado de un proyecto ajeno no lo hace "suyo": cuenta el primer manager (el que lo creó).
fx_proyecto(14, 'De 3 con 5 de manager');
fx_manager(24, 14, 3);
fx_manager(25, 14, 5);
q("UPDATE project SET created_at = '2027-01-01 10:00:00.000' WHERE id = 14");
fx_llamar('PUT', '/api/x/projects/14/folder', 3, ['folderId' => $carpeta['id']]);
$r = fx_llamar('POST', '/api/projects', 5, ['type' => 'private', 'name' => 'Segundo de 5']);
igual(0, $cuenta('x_carpeta_proyecto', 'project_id = ?', [$r->cuerpo['item']['id'] ?? '']),
    'test_x_carpetas_auto_ubicacion: un proyecto donde sólo es manager agregado no cuenta');

// ---- test_x_carpetas_auto_ubicacion_no_rompe_alta (I1) ----
// App subida antes que la migración: sin x_carpeta_proyecto, crear un proyecto igual anda.
q('RENAME TABLE x_carpeta_proyecto TO x_carpeta_proyecto_aparte');
$logAntes = ini_set('error_log', sys_get_temp_dir() . '/x_carpetas_test_' . getmypid() . '.log');
try {
    $r = fx_llamar('POST', '/api/projects', 2, ['type' => 'private', 'name' => 'Sin tabla de carpetas']);
} finally {
    ini_set('error_log', (string)$logAntes);
    q('RENAME TABLE x_carpeta_proyecto_aparte TO x_carpeta_proyecto');
}
igual(200, $r->status, 'test_x_carpetas_auto_ubicacion_no_rompe_alta: sin la tabla, POST /api/projects da 200');
igual(1, $cuenta('project', 'id = ?', [$r->cuerpo['item']['id'] ?? '']), 'test_x_carpetas_auto_ubicacion_no_rompe_alta: el proyecto quedó creado');
igual(1, $cuenta('project_manager', 'project_id = ?', [$r->cuerpo['item']['id'] ?? '']), 'test_x_carpetas_auto_ubicacion_no_rompe_alta: con su manager');
$sinTabla = $r->cuerpo['item']['id'] ?? '';

// ---- test_x_carpetas_evento_trae_carpeta (I2) ----
q('DELETE FROM cambio');
fx_llamar('PUT', '/api/x/projects/11/folder', 2, ['folderId' => $otra]);
$fila = json_decode((string)qv("SELECT datos FROM cambio WHERE evento = 'xProjectFolderUpdate' AND project_id = 11"), true);
igual([['id' => $otra, 'name' => 'Otra bis', 'position' => 10.0]], $fila['included']['xFolders'] ?? null,
    'test_x_carpetas_evento_trae_carpeta: xProjectFolderUpdate trae la carpeta en included.xFolders');
fx_llamar('PUT', "/api/x/projects/$sinTabla/folder", 2, ['folderId' => $carpeta['id']]);   // el más reciente de 2, en la carpeta
q('DELETE FROM cambio');
$r = fx_llamar('POST', '/api/projects', 2, ['type' => 'private', 'name' => 'Auto con carpeta']);
$fila = json_decode((string)qv("SELECT datos FROM cambio WHERE evento = 'xProjectFolderUpdate' AND project_id = ?", [$r->cuerpo['item']['id'] ?? '']), true);
igual($carpeta['id'], $fila['included']['xFolders'][0]['id'] ?? null, 'test_x_carpetas_evento_trae_carpeta: también en la ubicación automática');
