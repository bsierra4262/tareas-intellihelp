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
