<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Extensiones /api/x/* de la fase 2 del Plan 3.
//  Task 23: copiar tableros (POST /api/x/boards/:id/copy) y plantillas de tablero (GET /api/x/templates/boards).
// ============================================================

$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba'];
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$fecha = '2026-01-01 10:00:00.000';

fx_usuario(1, 'admin');        // manager del proyecto 10 y editor del board 100
fx_usuario(2, 'boardUser');    // editor del board 100, no manager
fx_usuario(3, 'boardUser');    // viewer del board 100
fx_usuario(4, 'boardUser');    // sin membresía
fx_proyecto(10, 'Proyecto X');
fx_manager(20, 10, 1);
fx_board(100, 10, 'Origen');
q("UPDATE board SET default_view = 'grid', display_card_ages = 1 WHERE id = 100");
fx_membresia(1001, 100, 10, 1, 'editor');
fx_membresia(1002, 100, 10, 2, 'editor');
fx_membresia(1003, 100, 10, 3, 'viewer');
fx_lista(200, 100, 'active', 65536, 'Hacer');
fx_lista(210, 100, 'active', 131072, 'Vieja');
fx_insertar('x_lista', ['list_id' => 210, 'archivada_at' => $fecha, 'archivada_por' => 1]);   // lista archivada: no se copia
fx_lista(202, 100, 'archive', null, null);
fx_lista(203, 100, 'trash', null, null);
q("UPDATE list SET color = 'lagoon-blue' WHERE id = 200");
foreach ([300, 301, 302] as $i => $c) {
    fx_card(300 + $i, 100, 200, "Tarjeta $i", 65536 * ($i + 1), 2);
    fx_insertar('task_list', ['id' => 500 + $i, 'card_id' => $c, 'position' => 65536, 'name' => "Checklist $i", 'show_on_front_of_card' => 1,
        'hide_completed_tasks' => 0, 'created_at' => $fecha]);
    fx_insertar('task', ['id' => 510 + $i, 'task_list_id' => 500 + $i, 'position' => 65536, 'name' => "Paso $i", 'is_completed' => 1,
        'assignee_user_id' => 2, 'created_at' => $fecha]);
}
fx_card(310, 100, 210, 'En lista archivada', 65536, 2);
fx_card(311, 100, 202, 'Archivada', 65536, 2);
fx_card(312, 100, 203, 'En papelera', 65536, 2);
q("UPDATE card SET description = 'Desc', comments_total = 1 WHERE id = 300");
fx_insertar('comment', ['id' => 700, 'card_id' => 300, 'user_id' => 2, 'text' => 'Un comentario', 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 450, 'card_id' => 300, 'user_id' => 2, 'created_at' => $fecha]);
fx_insertar('label', ['id' => 400, 'board_id' => 100, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('card_label', ['id' => 401, 'card_id' => 300, 'label_id' => 400, 'created_at' => $fecha]);
fx_insertar('custom_field_group', ['id' => 810, 'board_id' => 100, 'position' => 65536, 'name' => 'Grupo', 'created_at' => $fecha]);
fx_insertar('custom_field', ['id' => 820, 'custom_field_group_id' => 810, 'position' => 65536, 'name' => 'Prioridad',
    'show_on_front_of_card' => 1, 'created_at' => $fecha]);
fx_insertar('x_campo', ['custom_field_id' => 820, 'tipo' => 'lista', 'opciones' => '["Alta","Baja"]']);
fx_insertar('custom_field_value', ['id' => 830, 'card_id' => 300, 'custom_field_group_id' => 810, 'custom_field_id' => 820,
    'content' => 'Alta', 'created_at' => $fecha]);
fx_insertar('custom_field_group', ['id' => 811, 'card_id' => 301, 'position' => 65536, 'name' => 'De la tarjeta', 'created_at' => $fecha]);
fx_insertar('custom_field', ['id' => 821, 'custom_field_group_id' => 811, 'position' => 65536, 'name' => 'Nota',
    'show_on_front_of_card' => 0, 'created_at' => $fecha]);
fx_insertar('custom_field_value', ['id' => 831, 'card_id' => 301, 'custom_field_group_id' => 811, 'custom_field_id' => 821,
    'content' => 'Algo', 'created_at' => $fecha]);
fx_insertar('x_tablero', ['board_id' => 100, 'fondo_tipo' => 'color', 'fondo_valor' => 'violeta', 'votos' => 'miembros']);
fx_insertar('x_tarjeta', ['card_id' => 300, 'color_portada' => 'berry-red', 'es_plantilla' => 1]);
fx_insertar('x_tarea', ['task_id' => 510, 'vence' => '2026-12-24 12:00:00.000']);

$maxOrigen = 1003;   // el id más alto del mundo de origen

/** Ids (texto) de las filas de $tabla cuya $col = $v. */
function xf_ids(string $tabla, string $col, string $v): array {
    return array_map('strval', q("SELECT id FROM `$tabla` WHERE `$col` = ? ORDER BY id", [$v])->fetchAll(PDO::FETCH_COLUMN));
}

// ---- test_x_copiar_tablero ----
$r = fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '10', 'name' => 'Copia', 'includeCards' => true]);
igual(200, $r->status, 'test_x_copiar_tablero: 200 ' . json_encode($r->cuerpo['message'] ?? ''));
$nuevo = (string)($r->cuerpo['item']['id'] ?? '0');
igual('Copia', $r->cuerpo['item']['name'] ?? null, 'test_x_copiar_tablero: devuelve el board nuevo (forma de Planka)');
ok((int)$nuevo > $maxOrigen, 'test_x_copiar_tablero: id nuevo y mayor que los del origen');
igual(['grid', true], [$r->cuerpo['item']['defaultView'] ?? null, $r->cuerpo['item']['displayCardAges'] ?? null],
    'test_x_copiar_tablero: copia los ajustes del tablero');
$listas = q('SELECT * FROM list WHERE board_id = ? ORDER BY position, id', [$nuevo])->fetchAll();
$tipos = array_column($listas, 'type');
sort($tipos);
igual(['active', 'archive', 'trash'], $tipos, 'test_x_copiar_tablero: una lista activa (la archivada no) + archive y trash');
$activa = array_values(array_filter($listas, fn($l) => $l['type'] === 'active'));
igual([1, 'Hacer', 'lagoon-blue'], [count($activa), $activa[0]['name'] ?? null, $activa[0]['color'] ?? null], 'test_x_copiar_tablero: la lista con nombre y color');
$tarjetas = q('SELECT * FROM card WHERE board_id = ? ORDER BY position', [$nuevo])->fetchAll();
igual(['Tarjeta 0', 'Tarjeta 1', 'Tarjeta 2'], array_column($tarjetas, 'name'), 'test_x_copiar_tablero: las 3 tarjetas activas, en orden');
ok($tarjetas !== [] && min(array_map('intval', array_column($tarjetas, 'id'))) > $maxOrigen, 'test_x_copiar_tablero: tarjetas con ids nuevos');
igual([(string)$activa[0]['id']], array_values(array_unique(array_map('strval', array_column($tarjetas, 'list_id')))), 'test_x_copiar_tablero: en la lista nueva');
igual(['Desc', 0, '1'], [$tarjetas[0]['description'], (int)$tarjetas[0]['comments_total'], (string)$tarjetas[0]['creator_user_id']],
    'test_x_copiar_tablero: descripción, sin comentarios, creada por quien copia');
$nuevasIds = array_map('strval', array_column($tarjetas, 'id'));
$en = 'card_id IN (' . marcas(3) . ')';
igual(0, $cuenta('comment', $en, $nuevasIds), 'test_x_copiar_tablero: 0 comentarios');
igual(0, $cuenta('card_membership', $en, $nuevasIds), 'test_x_copiar_tablero: no copia miembros de tarjeta');
$tareas = q('SELECT t.* FROM task t JOIN task_list tl ON tl.id = t.task_list_id WHERE tl.' . $en, $nuevasIds)->fetchAll();
igual([3, [0], [null]], [count($tareas), array_values(array_unique(array_map('intval', array_column($tareas, 'is_completed')))),
    array_values(array_unique(array_column($tareas, 'assignee_user_id')))], 'test_x_copiar_tablero: 3 tareas, todas isCompleted=0 y sin asignar');
igual(1, $cuenta('x_tarea', 'task_id IN (' . marcas(3) . ') AND vence IS NOT NULL', array_map('strval', array_column($tareas, 'id'))),
    'test_x_copiar_tablero: copia el vencimiento de la tarea (x_tarea)');
$etiquetas = q('SELECT * FROM label WHERE board_id = ?', [$nuevo])->fetchAll();
igual([['Urgente', 'berry-red']], array_map(fn($l) => [$l['name'], $l['color']], $etiquetas), 'test_x_copiar_tablero: etiquetas del tablero');
igual([(string)$etiquetas[0]['id']], array_map('strval', q('SELECT label_id FROM card_label WHERE card_id = ?', [$tarjetas[0]['id']])->fetchAll(PDO::FETCH_COLUMN)),
    'test_x_copiar_tablero: la etiqueta de la tarjeta apunta a la etiqueta nueva');
$grupos = q('SELECT * FROM custom_field_group WHERE board_id = ?', [$nuevo])->fetchAll();
igual(['Grupo'], array_column($grupos, 'name'), 'test_x_copiar_tablero: grupos de campos del tablero');
$campo = q1('SELECT * FROM custom_field WHERE custom_field_group_id = ?', [$grupos[0]['id']]);
igual(['Prioridad', 'lista'], [$campo['name'] ?? null, qv('SELECT tipo FROM x_campo WHERE custom_field_id = ?', [$campo['id'] ?? 0])],
    'test_x_copiar_tablero: campo con su tipo (x_campo)');
$valor = q1('SELECT * FROM custom_field_value WHERE card_id = ?', [$tarjetas[0]['id']]);
igual(['Alta', (string)$grupos[0]['id'], (string)$campo['id']], [$valor['content'] ?? null, (string)($valor['custom_field_group_id'] ?? ''),
    (string)($valor['custom_field_id'] ?? '')], 'test_x_copiar_tablero: valor del campo, apuntando al grupo y campo nuevos');
$grupoTarjeta = q1('SELECT * FROM custom_field_group WHERE card_id = ?', [$tarjetas[1]['id']]);
$valorTarjeta = q1('SELECT * FROM custom_field_value WHERE card_id = ?', [$tarjetas[1]['id']]);
igual(['De la tarjeta', 'Algo', (string)($grupoTarjeta['id'] ?? '-')], [$grupoTarjeta['name'] ?? null, $valorTarjeta['content'] ?? null,
    (string)($valorTarjeta['custom_field_group_id'] ?? '')], 'test_x_copiar_tablero: grupos propios de la tarjeta con su valor');
igual(['color', 'violeta', 'miembros', 0], array_values(q1('SELECT fondo_tipo, fondo_valor, votos, es_plantilla FROM x_tablero WHERE board_id = ?', [$nuevo]) ?? []),
    'test_x_copiar_tablero: fondo y votos (x_tablero), no plantilla');
igual(['berry-red', 1], array_values(q1('SELECT color_portada, es_plantilla FROM x_tarjeta WHERE card_id = ?', [$tarjetas[0]['id']]) ?? []),
    'test_x_copiar_tablero: x_tarjeta (portada y tarjeta plantilla)');
igual([['1', 'editor']], array_map(fn($m) => [(string)$m['user_id'], $m['role']], q('SELECT * FROM board_membership WHERE board_id = ?', [$nuevo])->fetchAll()),
    'test_x_copiar_tablero: el único miembro es quien copia, como editor');
igual(1, $cuenta('cambio', "evento = 'boardCreate' AND board_id = ?", [$nuevo]), 'test_x_copiar_tablero: boardCreate en /changes (ruling P12)');
igual(0, $cuenta('cambio', "evento = 'cardCreate' AND board_id = ?", [$nuevo]), 'test_x_copiar_tablero: sin un evento por tarjeta');
igual([6, 3, 1], [$cuenta('card', 'board_id = 100'), $cuenta('task', 'id BETWEEN 510 AND 512 AND is_completed = 1'), $cuenta('comment', 'card_id = 300')],
    'test_x_copiar_tablero: el origen no cambia');

// ---- test_x_copiar_sin_tarjetas ----
$r = fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '10', 'name' => 'Vacía', 'includeCards' => false, 'asTemplate' => true]);
igual(200, $r->status, 'test_x_copiar_sin_tarjetas: 200');
$vacio = (string)($r->cuerpo['item']['id'] ?? '0');
igual([0, 1, 1, 1], [$cuenta('card', 'board_id = ?', [$vacio]), $cuenta('list', "board_id = ? AND type = 'active'", [$vacio]),
    $cuenta('label', 'board_id = ?', [$vacio]), $cuenta('custom_field_group', 'board_id = ?', [$vacio])],
    'test_x_copiar_sin_tarjetas: listas, etiquetas y campos, sin tarjetas');
igual(1, (int)qv('SELECT es_plantilla FROM x_tablero WHERE board_id = ?', [$vacio]), 'test_x_copiar_sin_tarjetas: asTemplate la deja como plantilla');
igual(true, $r->cuerpo['included']['xBoards'][0]['isTemplate'] ?? null, 'test_x_copiar_sin_tarjetas: included.xBoards trae isTemplate');

// ---- test_x_copiar_sin_permiso_destino ----
$antes = $cuenta('board');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 2, ['projectId' => '10', 'name' => 'No', 'includeCards' => true]);
igual(403, $r->status, 'test_x_copiar_sin_permiso_destino: editor del origen sin ser manager del destino 403');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 4, ['projectId' => '10', 'name' => 'No', 'includeCards' => true]);
igual(404, $r->status, 'test_x_copiar_sin_permiso_destino: quien no ve el origen 404');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '99', 'name' => 'No', 'includeCards' => true]);
igual(404, $r->status, 'test_x_copiar_sin_permiso_destino: proyecto destino inexistente 404');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '10', 'name' => '', 'includeCards' => true]);
igual(400, $r->status, 'test_x_copiar_sin_permiso_destino: nombre vacío 400');
igual($antes, $cuenta('board'), 'test_x_copiar_sin_permiso_destino: no se creó ningún tablero');

// ---- test_x_plantillas_tablero ----
igual([], fx_llamar('GET', '/api/x/templates/boards', 2)->cuerpo['items'] ?? null, 'test_x_plantillas_tablero: el editor no ve la plantilla de un tablero ajeno');
$r = fx_llamar('GET', '/api/x/templates/boards', 1);
igual([200, [$vacio]], [$r->status, array_column($r->cuerpo['items'] ?? [], 'id')], 'test_x_plantillas_tablero: el manager ve la plantilla');
igual(['10'], array_column($r->cuerpo['included']['projects'] ?? [], 'id'), 'test_x_plantillas_tablero: included.projects');
igual([[$vacio, true]], array_map(fn($x) => [$x['id'], $x['isTemplate']], $r->cuerpo['included']['xBoards'] ?? []), 'test_x_plantillas_tablero: included.xBoards');
fx_llamar('PATCH', '/api/x/boards/100', 1, ['isTemplate' => true]);
igual(['100'], array_column(fx_llamar('GET', '/api/x/templates/boards', 3)->cuerpo['items'] ?? [], 'id'),
    'test_x_plantillas_tablero: un viewer ve la plantilla del tablero que ve');
igual([], fx_llamar('GET', '/api/x/templates/boards', 4)->cuerpo['items'] ?? null, 'test_x_plantillas_tablero: sin membresía, nada');

// ---- test_x_copiar_otro_proyecto ----
// Un grupo que viene de un grupo base del proyecto se "despega" (nombre y campos del base) y el fondo de imagen
// (del proyecto de origen) no viaja.
fx_proyecto(11, 'Otro proyecto');
fx_manager(21, 11, 1);
fx_insertar('base_custom_field_group', ['id' => 800, 'project_id' => 10, 'name' => 'Base', 'created_at' => $fecha]);
fx_insertar('custom_field', ['id' => 840, 'base_custom_field_group_id' => 800, 'position' => 65536, 'name' => 'Del base',
    'show_on_front_of_card' => 0, 'created_at' => $fecha]);
fx_insertar('custom_field_group', ['id' => 812, 'board_id' => 100, 'base_custom_field_group_id' => 800, 'position' => 131072, 'created_at' => $fecha]);
fx_insertar('custom_field_value', ['id' => 832, 'card_id' => 302, 'custom_field_group_id' => 812, 'custom_field_id' => 840,
    'content' => 'De base', 'created_at' => $fecha]);
fx_insertar('uploaded_file', ['id' => '44444444-4444-4444-8444-444444444444', 'references_total' => 1, 'created_at' => $fecha, 'type' => 'background-image', 'size' => 3]);
fx_insertar('background_image', ['id' => 30, 'project_id' => 10, 'uploaded_file_id' => '44444444-4444-4444-8444-444444444444',
    'extension' => 'png', 'size' => 3, 'created_at' => $fecha]);
q("UPDATE x_tablero SET fondo_tipo = 'imagen', fondo_valor = NULL, fondo_imagen_id = 30 WHERE board_id = 100");
$r = fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '11', 'name' => 'En otro', 'includeCards' => true]);
igual([200, '11'], [$r->status, $r->cuerpo['item']['projectId'] ?? null], 'test_x_copiar_otro_proyecto: 200 en el proyecto 11');
$otro = (string)($r->cuerpo['item']['id'] ?? '0');
$g = q1('SELECT * FROM custom_field_group WHERE board_id = ? AND name = ?', [$otro, 'Base']);
igual([true, null], [$g !== null, $g === null ? 'x' : $g['base_custom_field_group_id']], 'test_x_copiar_otro_proyecto: el grupo base se despega con su nombre');
$c = q1('SELECT * FROM custom_field WHERE custom_field_group_id = ?', [$g['id'] ?? 0]);
igual('Del base', $c['name'] ?? null, 'test_x_copiar_otro_proyecto: con los campos del base');
$tarjeta2 = (string)qv("SELECT id FROM card WHERE board_id = ? AND name = 'Tarjeta 2'", [$otro]);
$v = q1('SELECT * FROM custom_field_value WHERE card_id = ? AND content = ?', [$tarjeta2, 'De base']);
igual([(string)($g['id'] ?? ''), (string)($c['id'] ?? '')], [(string)($v['custom_field_group_id'] ?? '-'), (string)($v['custom_field_id'] ?? '-')],
    'test_x_copiar_otro_proyecto: el valor apunta al grupo y campo despegados');
igual([null, null], array_values(q1('SELECT fondo_tipo, fondo_imagen_id FROM x_tablero WHERE board_id = ?', [$otro]) ?? ['x', 'x']),
    'test_x_copiar_otro_proyecto: sin el fondo de imagen del otro proyecto');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '10', 'name' => 'Mismo', 'includeCards' => false]);
$mismo = (string)($r->cuerpo['item']['id'] ?? '0');
igual(['imagen', '30'], array_map(fn($x) => $x === null ? null : (string)$x, array_values(q1('SELECT fondo_tipo, fondo_imagen_id FROM x_tablero WHERE board_id = ?', [$mismo]) ?? [])),
    'test_x_copiar_otro_proyecto: en el mismo proyecto el fondo de imagen se conserva');
igual('800', (string)qv('SELECT base_custom_field_group_id FROM custom_field_group WHERE board_id = ? AND base_custom_field_group_id IS NOT NULL', [$mismo]),
    'test_x_copiar_otro_proyecto: en el mismo proyecto el grupo sigue apuntando al base');

// ---- test_x_copiar_destino_ajeno ----
// Un proyecto que no ve da 404 igual que uno inexistente (no se sondean ids); uno que ve sin ser manager, 403.
fx_proyecto(12, 'Ajeno');
fx_manager(22, 12, 1);
$r = fx_llamar('POST', '/api/x/boards/100/copy', 2, ['projectId' => '12', 'name' => 'No', 'includeCards' => false]);
igual(404, $r->status, 'test_x_copiar_destino_ajeno: proyecto que no ve 404');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 2, ['projectId' => '99', 'name' => 'No', 'includeCards' => false]);
igual(404, $r->status, 'test_x_copiar_destino_ajeno: proyecto inexistente 404 (mismo código)');
$r = fx_llamar('POST', '/api/x/boards/100/copy', 3, ['projectId' => '10', 'name' => 'No', 'includeCards' => false]);
igual(403, $r->status, 'test_x_copiar_destino_ajeno: viewer de un tablero del proyecto (lo ve, no es manager) 403');

// ---- test_x_copiar_falla_revierte ----
// Una falla en medio de la copia (un trigger que rechaza una tarea) revierte el contenido y borra el tablero nuevo.
q("CREATE TRIGGER xf_falla BEFORE INSERT ON task FOR EACH ROW BEGIN
     IF NEW.name = 'Paso 2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'falla de prueba'; END IF;
   END");
$antes = [$cuenta('board'), $cuenta('list'), $cuenta('card'), $cuenta('label'), $cuenta('board_membership'), $cuenta('x_tablero')];
$error = null;
try {
    fx_llamar('POST', '/api/x/boards/100/copy', 1, ['projectId' => '10', 'name' => 'Rota', 'includeCards' => true]);
} catch (Throwable $e) {
    $error = $e;
}
q('DROP TRIGGER IF EXISTS xf_falla');
ok($error !== null && str_contains($error->getMessage(), 'falla de prueba'), 'test_x_copiar_falla_revierte: la falla llega como error (500)');
igual(0, $cuenta('board', "name = 'Rota'"), 'test_x_copiar_falla_revierte: el tablero a medias se borró');
igual($antes, [$cuenta('board'), $cuenta('list'), $cuenta('card'), $cuenta('label'), $cuenta('board_membership'), $cuenta('x_tablero')],
    'test_x_copiar_falla_revierte: ni listas, ni tarjetas, ni etiquetas, ni membresías, ni x_tablero sueltas');
ok($cuenta('cambio', "evento = 'boardDelete' AND JSON_VALUE(datos, '$.item.name') = 'Rota'") > 0,
    'test_x_copiar_falla_revierte: el borrado se avisa (boardDelete)');

// ============================================================
//  Task 27: votos (POST/DELETE /api/x/cards/:id/vote) y tarjetas espejo (/api/x/cards/:id/mirrors, /api/x/mirrors/:id).
// ============================================================
fx_usuario(5, 'boardUser');    // editor sólo del tablero destino 3001 (no ve el origen 3000)
fx_board(3000, 10, 'Tablero origen');
fx_board(3001, 10, 'Tablero destino');
fx_membresia(3100, 3000, 10, 2, 'editor');
fx_membresia(3101, 3000, 10, 3, 'viewer');
fx_membresia(3102, 3001, 10, 2, 'editor');
fx_membresia(3103, 3001, 10, 5, 'editor');
fx_membresia(3104, 3001, 10, 3, 'viewer');
fx_lista(3200, 3000, 'active', 65536, 'Origen hacer');
fx_lista(3210, 3001, 'active', 65536, 'Destino uno');
fx_lista(3211, 3001, 'active', 131072, 'Destino dos');
fx_lista(3212, 3001, 'trash', null, null);
fx_card(3300, 3000, 3200, 'Secreta del origen', 65536, 2);
fx_card(3301, 3001, 3210, 'Propia del destino', 65536, 2);
fx_insertar('label', ['id' => 3400, 'board_id' => 3000, 'position' => 65536, 'name' => 'Etiqueta origen', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('card_label', ['id' => 3401, 'card_id' => 3300, 'label_id' => 3400, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 3402, 'card_id' => 3300, 'user_id' => 2, 'created_at' => $fecha]);
fx_insertar('x_tablero', ['board_id' => 3000, 'votos' => 'miembros']);
$cambios = fn(string $evento) => q('SELECT datos FROM cambio WHERE evento = ? ORDER BY id', [$evento])->fetchAll(PDO::FETCH_COLUMN);

// ---- test_x_votar ----
$r = fx_llamar('POST', '/api/x/cards/3300/vote', 3);
igual(200, $r->status, 'test_x_votar: el viewer (ve el tablero) vota ' . json_encode($r->cuerpo['message'] ?? ''));
igual(['3300', '3'], [$r->cuerpo['item']['cardId'] ?? null, $r->cuerpo['item']['userId'] ?? null], 'test_x_votar: {item: {cardId, userId}}');
ok(isset($r->cuerpo['item']['id']), 'test_x_votar: el ítem lleva id (el store indexa por id)');
$r = fx_llamar('POST', '/api/x/cards/3300/vote', 3);
igual([200, 1], [$r->status, $cuenta('x_voto', 'card_id = 3300')], 'test_x_votar: votar dos veces es idempotente');
igual(1, count($cambios('xVoteUpdate')), 'test_x_votar: el segundo voto no emite otro cambio');
fx_llamar('POST', '/api/x/cards/3300/vote', 2);
$r = fx_llamar('GET', '/api/x/boards/3000', 3);
$votos = $r->cuerpo['included']['votes'] ?? [];
igual([['3300', '2', '3000'], ['3300', '3', '3000']], array_map(fn($v) => [$v['cardId'], $v['userId'], $v['boardId']], $votos),
    'test_x_votar: GET /api/x/boards/:id trae included.votes con boardId');
$r = fx_llamar('DELETE', '/api/x/cards/3300/vote', 3);
igual([200, 1], [$r->status, $cuenta('x_voto', 'card_id = 3300')], 'test_x_votar: DELETE quita el voto propio y nada más');
$r = fx_llamar('DELETE', '/api/x/cards/3300/vote', 3);
igual([200, 1], [$r->status, count($cambios('xVoteDelete'))], 'test_x_votar: quitar de nuevo es idempotente (sin otro cambio)');
$r = fx_llamar('POST', '/api/x/cards/3301/vote', 2);
igual([403, 0], [$r->status, $cuenta('x_voto', 'card_id = 3301')], 'test_x_votar: tablero con voting disabled 403');
$r = fx_llamar('POST', '/api/x/cards/3300/vote', 4);
igual(404, $r->status, 'test_x_votar: quien no ve el tablero 404');
$r = fx_llamar('POST', '/api/x/cards/999999/vote', 2);
igual(404, $r->status, 'test_x_votar: tarjeta inexistente 404');

// ---- test_x_espejo_sin_acceso ----
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 2, ['boardId' => '3001', 'listId' => '3210', 'position' => 131072]);
igual(200, $r->status, 'test_x_espejo_sin_acceso: el editor de los dos crea el espejo ' . json_encode($r->cuerpo['message'] ?? ''));
$espejo = $r->cuerpo['item'] ?? [];
$eid = (string)($espejo['id'] ?? '0');
igual(['3300', '3001', '3210', 131072], [$espejo['cardId'] ?? null, $espejo['boardId'] ?? null, $espejo['listId'] ?? null, $espejo['position'] ?? null],
    'test_x_espejo_sin_acceso: {id, cardId, boardId (el que lo muestra), listId, position}');
igual(['Secreta del origen', 'Tablero origen', 'Origen hacer', ['Etiqueta origen'], ['2']],
    [$espejo['source']['card']['name'] ?? null, $espejo['source']['boardName'] ?? null, $espejo['source']['listName'] ?? null,
     array_column($espejo['source']['labels'] ?? [], 'name'), array_column($espejo['source']['users'] ?? [], 'id')],
    'test_x_espejo_sin_acceso: quien ve el origen recibe source {card, labels, users, boardName, listName}');
$r = fx_llamar('GET', '/api/x/boards/3001', 5);
$espejos = $r->cuerpo['included']['mirrors'] ?? [];
igual([[$eid, null]], array_map(fn($m) => [$m['id'], $m['source']], $espejos), 'test_x_espejo_sin_acceso: quien no ve el origen recibe source:null');
ok(!str_contains((string)json_encode($r->cuerpo), 'Secreta del origen') && !str_contains((string)json_encode($r->cuerpo), 'Etiqueta origen'),
    'test_x_espejo_sin_acceso: ni el nombre ni las etiquetas del origen salen en la respuesta');
$r = fx_llamar('GET', '/api/x/boards/3001', 2);
igual('Secreta del origen', $r->cuerpo['included']['mirrors'][0]['source']['card']['name'] ?? null, 'test_x_espejo_sin_acceso: el que ve los dos sí ve el origen');
$feed = $cambios('xMirrorUpdate');
ok(count($feed) === 1 && !str_contains($feed[0], 'Secreta') && !str_contains($feed[0], 'source'),
    'test_x_espejo_sin_acceso: el cambio del feed (lo ven todos los del destino) no lleva source');
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 5, ['boardId' => '3001', 'listId' => '3210', 'position' => 1]);
igual(404, $r->status, 'test_x_espejo_sin_acceso: no se espeja una tarjeta que no se ve (404)');
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 3, ['boardId' => '3001', 'listId' => '3210', 'position' => 1]);
igual(403, $r->status, 'test_x_espejo_sin_acceso: viewer del destino 403');
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 2, ['boardId' => '3001', 'listId' => '3200', 'position' => 1]);
igual(404, $r->status, 'test_x_espejo_sin_acceso: lista de otro tablero 404');
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 2, ['boardId' => '3001', 'listId' => '3212', 'position' => 1]);
igual(404, $r->status, 'test_x_espejo_sin_acceso: la papelera no recibe espejos (404)');
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 2, ['boardId' => '3001', 'listId' => '3210']);
igual(400, $r->status, 'test_x_espejo_sin_acceso: sin position 400');

// PATCH y DELETE del espejo: editor del tablero que lo muestra.
$r = fx_llamar('PATCH', "/api/x/mirrors/$eid", 5, ['listId' => '3211', 'position' => 7]);
igual([200, '3211', 7, null], [$r->status, $r->cuerpo['item']['listId'] ?? null, $r->cuerpo['item']['position'] ?? null, array_key_exists('source', $r->cuerpo['item'] ?? []) ? $r->cuerpo['item']['source'] : 'x'],
    'test_x_espejo_sin_acceso: PATCH mueve el espejo (el editor del destino, sin ver el origen: source null)');
$r = fx_llamar('PATCH', "/api/x/mirrors/$eid", 5, ['listId' => '3200']);
igual(404, $r->status, 'test_x_espejo_sin_acceso: PATCH a una lista de otro tablero 404');
$r = fx_llamar('PATCH', "/api/x/mirrors/$eid", 3, ['position' => 1]);
igual(403, $r->status, 'test_x_espejo_sin_acceso: PATCH del viewer 403');
$r = fx_llamar('DELETE', "/api/x/mirrors/$eid", 4);
igual(404, $r->status, 'test_x_espejo_sin_acceso: DELETE de quien no ve el destino 404');
$r = fx_llamar('DELETE', "/api/x/mirrors/$eid", 5);
igual([200, 0], [$r->status, $cuenta('x_espejo')], 'test_x_espejo_sin_acceso: DELETE lo borra');
igual(1, count($cambios('xMirrorDelete')), 'test_x_espejo_sin_acceso: DELETE avisa xMirrorDelete');

// ---- test_x_espejo_cascada ----
$r = fx_llamar('POST', '/api/x/cards/3300/mirrors', 2, ['boardId' => '3001', 'listId' => '3210', 'position' => 1]);
igual([200, 1], [$r->status, $cuenta('x_espejo', 'card_id = 3300')], 'test_x_espejo_cascada: espejo creado');
fx_llamar('POST', '/api/x/cards/3300/vote', 2);
$r = fx_llamar('DELETE', '/api/cards/3300', 2);
igual(200, $r->status, 'test_x_espejo_cascada: se borra la tarjeta origen');
igual([0, 0], [$cuenta('x_espejo', 'card_id = 3300'), $cuenta('x_voto', 'card_id = 3300')],
    'test_x_espejo_cascada: borrar la card origen borra sus espejos y votos');

// ---- Task 27, revisión: origen archivado, un espejo por lista, cardId oculto, acceso perdido y cascadas avisadas ----
fx_lista(3201, 3000, 'archive', null, null);
fx_card(3302, 3000, 3200, 'Otra del origen', 131072, 2);
fx_card(3303, 3000, 3201, 'Archivada del origen', 65536, 2);
fx_card(3304, 3000, 3200, 'Tercera del origen', 196608, 2);
fx_board(3002, 10, 'Tablero a borrar');
fx_membresia(3105, 3002, 10, 2, 'editor');
fx_lista(3220, 3002, 'active', 65536, 'Del que se borra');
$avisoBorrado = fn(string $eid) => $cuenta('cambio', "evento = 'xMirrorDelete' AND JSON_VALUE(datos, '$.item.id') = ?", [$eid]);

// test_x_espejo_origen_archivado
$r = fx_llamar('POST', '/api/x/cards/3303/mirrors', 2, ['boardId' => '3001', 'listId' => '3210', 'position' => 1]);
igual([422, 0], [$r->status, $cuenta('x_espejo', 'card_id = 3303')], 'test_x_espejo_origen_archivado: una tarjeta del archivo (o la papelera) no se espeja');

// test_x_espejo_unico_por_lista
$r1 = fx_llamar('POST', '/api/x/cards/3302/mirrors', 2, ['boardId' => '3001', 'listId' => '3210', 'position' => 1]);
$r2 = fx_llamar('POST', '/api/x/cards/3302/mirrors', 2, ['boardId' => '3001', 'listId' => '3210', 'position' => 9]);
$e1 = (string)($r1->cuerpo['item']['id'] ?? '');
igual([200, 200, $e1, 1], [$r1->status, $r2->status, (string)($r2->cuerpo['item']['id'] ?? ''), $cuenta('x_espejo', 'card_id = 3302 AND list_id = 3210')],
    'test_x_espejo_unico_por_lista: el segundo POST a la misma lista devuelve el mismo espejo');
$r = fx_llamar('POST', '/api/x/cards/3302/mirrors', 2, ['boardId' => '3001', 'listId' => '3211', 'position' => 1]);
$e2 = (string)($r->cuerpo['item']['id'] ?? '');
$r = fx_llamar('PATCH', "/api/x/mirrors/$e2", 2, ['listId' => '3210']);
igual([409, '3211'], [$r->status, (string)qv('SELECT list_id FROM x_espejo WHERE id = ?', [$e2])],
    'test_x_espejo_unico_por_lista: mover un espejo a una lista donde la tarjeta ya tiene otro: 409');
$dup = false;
try { q('INSERT INTO x_espejo (id, card_id, board_id, list_id, posicion, created_at) VALUES (99999001, 3302, 3001, 3210, 1, UTC_TIMESTAMP(3))'); }
catch (PDOException $e) { $dup = true; }
ok($dup, 'test_x_espejo_unico_por_lista: UNIQUE(card_id, list_id) en la base (migración 006)');

// test_x_espejo_sin_acceso_sin_card_id
$r = fx_llamar('GET', '/api/x/boards/3001', 5);
$vistos = array_values(array_filter($r->cuerpo['included']['mirrors'] ?? [], fn($m) => $m['id'] === $e1));
$clave = fn(array $m, string $k) => array_key_exists($k, $m) ? $m[$k] : 'falta';
igual([null, null], [$clave($vistos[0] ?? [], 'cardId'), $clave($vistos[0] ?? [], 'source')], 'test_x_espejo_sin_acceso_sin_card_id: sin acceso, cardId y source null');
ok(!str_contains((string)json_encode($r->cuerpo), '3302'), 'test_x_espejo_sin_acceso_sin_card_id: el id de la tarjeta no sale en la respuesta');
$feed = q("SELECT datos FROM cambio WHERE evento = 'xMirrorUpdate' AND JSON_VALUE(datos, '$.item.id') = ?", [$e1])->fetchAll(PDO::FETCH_COLUMN);
ok($feed !== [] && !str_contains(implode('', $feed), 'cardId'), 'test_x_espejo_sin_acceso_sin_card_id: el aviso de /changes no lleva cardId');

// test_x_espejo_acceso_perdido: el viewer de los dos tableros deja de ver el origen
$r = fx_llamar('GET', '/api/x/boards/3001', 3);
$m = array_values(array_filter($r->cuerpo['included']['mirrors'] ?? [], fn($m) => $m['id'] === $e1))[0] ?? [];
igual(['Otra del origen', '3302'], [$m['source']['card']['name'] ?? null, $m['cardId'] ?? null], 'test_x_espejo_acceso_perdido: mientras ve el origen, source y cardId');
q('DELETE FROM board_membership WHERE id = 3101');
$r = fx_llamar('GET', '/api/x/boards/3001', 3);
$m = array_values(array_filter($r->cuerpo['included']['mirrors'] ?? [], fn($m) => $m['id'] === $e1))[0] ?? [];
igual([null, null], [$clave($m, 'source'), $clave($m, 'cardId')], 'test_x_espejo_acceso_perdido: sin la membresía del origen, source y cardId null');

// test_x_votar_por_espejo: ver el espejo no habilita votar la tarjeta original
$r = fx_llamar('POST', '/api/x/cards/3302/vote', 5);
igual([404, 0], [$r->status, $cuenta('x_voto', 'card_id = 3302')], 'test_x_votar_por_espejo: quien sólo ve el espejo recibe 404 al votar el origen');

// test_x_espejo_cascada_avisada
$r = fx_llamar('POST', '/api/x/cards/3302/mirrors', 2, ['boardId' => '3002', 'listId' => '3220', 'position' => 1]);
$e3 = (string)($r->cuerpo['item']['id'] ?? '');
$r = fx_llamar('DELETE', '/api/boards/3002', 1);
igual([200, 0, 1], [$r->status, $cuenta('x_espejo', 'id = ?', [$e3]), $avisoBorrado($e3)],
    'test_x_espejo_cascada_avisada: borrar el tablero destino borra su espejo y avisa xMirrorDelete');
$r = fx_llamar('POST', '/api/x/cards/3304/mirrors', 2, ['boardId' => '3001', 'listId' => '3211', 'position' => 5]);
$e4 = (string)($r->cuerpo['item']['id'] ?? '');
$r = fx_llamar('DELETE', '/api/lists/3211', 2);
igual([200, 0, 1, 0], [$r->status, $cuenta('x_espejo', 'list_id = 3211'), $avisoBorrado($e4), $avisoBorrado($e1)],
    'test_x_espejo_cascada_avisada: borrar la lista destino borra sus espejos y avisa (sólo los de esa lista)');
$r = fx_llamar('DELETE', '/api/cards/3302', 2);
igual([200, 0, 1], [$r->status, $cuenta('x_espejo', 'card_id = 3302'), $avisoBorrado($e1)],
    'test_x_espejo_cascada_avisada: borrar la tarjeta origen borra sus espejos y avisa al tablero que los muestra');

// test_x_espejo_carrera: el INSERT que choca con el UNIQUE (otro pedido lo creó en el medio) devuelve el que ya está.
$r = fx_llamar('POST', '/api/x/cards/3304/mirrors', 2, ['boardId' => '3001', 'listId' => '3210', 'position' => 1]);
$ganador = (string)($r->cuerpo['item']['id'] ?? '');
$antesAvisos = $cuenta('cambio', "evento = 'xMirrorUpdate'");
[$fila, $nuevo] = x_espejo_insertar('3304', '3001', '3210', 2, '2');   // como si la consulta previa no lo hubiera visto
igual([$ganador, false, 1], [(string)$fila['id'], $nuevo, $cuenta('x_espejo', 'card_id = 3304 AND list_id = 3210')],
    'test_x_espejo_carrera: errno 1062 → el espejo existente, sin fila nueva');
igual($antesAvisos, $cuenta('cambio', "evento = 'xMirrorUpdate'"), 'test_x_espejo_carrera: sin aviso');

// test_x_migracion_006_deduplica: sobre una base con espejos repetidos, 006 deja el de id más bajo y crea el índice.
q('DROP INDEX x_espejo_card_list_unique ON x_espejo');
foreach ([99999011, 99999010, 99999012] as $id) {
    q('INSERT INTO x_espejo (id, card_id, board_id, list_id, posicion, created_at) VALUES (?, 3304, 3000, 3200, 1, UTC_TIMESTAMP(3))', [$id]);
}
db_cargar_script(db(), (string)file_get_contents(__DIR__ . '/../app/db/migraciones/006_x_espejos_unico.sql'));
igual(['99999010'], array_map('strval', q('SELECT id FROM x_espejo WHERE card_id = 3304 AND list_id = 3200')->fetchAll(PDO::FETCH_COLUMN)),
    'test_x_migracion_006_deduplica: de los repetidos queda el de id más bajo');
igual([$ganador], array_map('strval', q('SELECT id FROM x_espejo WHERE card_id = 3304 AND list_id = 3210')->fetchAll(PDO::FETCH_COLUMN)),
    'test_x_migracion_006_deduplica: los que no están repetidos no se tocan');
igual(1, (int)qv("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema = DATABASE()
    AND table_name = 'x_espejo' AND index_name = 'x_espejo_card_list_unique' AND non_unique = 0"), 'test_x_migracion_006_deduplica: el índice único quedó');
db_cargar_script(db(), (string)file_get_contents(__DIR__ . '/../app/db/migraciones/006_x_espejos_unico.sql'));
igual(1, $cuenta('x_espejo', 'card_id = 3304 AND list_id = 3200'), 'test_x_migracion_006_deduplica: correrla otra vez no cambia nada (idempotente)');
