<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Boards y membresías de board: PATCH /api/boards/:id, importType al crear,
//  PATCH y DELETE /api/board-memberships/:id.
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);

fx_usuario(1, 'admin');
fx_usuario(2, 'projectOwner');   // manager del proyecto 10
fx_usuario(3, 'boardUser');      // editor del board 1
fx_usuario(4, 'boardUser');      // viewer del board 1
fx_usuario(5, 'boardUser');      // sin relación

fx_proyecto(10, 'Compartido');
fx_manager(100, 10, 2);
fx_board(1, 10, 'A', 65536);
fx_board(2, 10, 'B', 131072);
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
q('UPDATE board_membership SET can_comment = 0 WHERE id = 41');
fx_lista(1, 1, 'active');
fx_card(1, 1, 1, 'T1');
fx_card(2, 1, 1, 'T2');
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 3, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('card_membership', ['id' => 2, 'card_id' => 2, 'user_id' => 4, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('card_subscription', ['id' => 1, 'card_id' => 1, 'user_id' => 3, 'is_permanent' => 0, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('card_subscription', ['id' => 2, 'card_id' => 2, 'user_id' => 4, 'is_permanent' => 0, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('board_subscription', ['id' => 1, 'board_id' => 1, 'user_id' => 4, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('task_list', ['id' => 1, 'card_id' => 2, 'position' => 65536, 'name' => 'L', 'show_on_front_of_card' => 0,
    'hide_completed_tasks' => 0, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('task', ['id' => 1, 'task_list_id' => 1, 'assignee_user_id' => 4, 'position' => 65536, 'name' => 'x',
    'is_completed' => 0, 'created_at' => '2026-01-01 10:00:00.000']);

// ---- PATCH /api/boards/:id ----
$r = fx_llamar('PATCH', '/api/boards/1', 2, ['name' => 'Renombrado', 'defaultView' => 'list', 'displayCardAges' => true]);
igual(200, $r->status, 'test_board_renombrar_manager: 200');
igual(['Renombrado', 'list', true], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['defaultView'] ?? null, $r->cuerpo['item']['displayCardAges'] ?? null],
    'test_board_renombrar_manager: item');
igual('Renombrado', qv('SELECT name FROM board WHERE id = 1'), 'test_board_renombrar_manager: guardado');
igual(1, $cambios('boardUpdate'), 'test_board_renombrar_manager: emite boardUpdate');

$r = fx_llamar('PATCH', '/api/boards/1', 3, ['name' => 'Otro']);
igual([403, 'Not enough rights'], [$r->status, $r->cuerpo['message'] ?? null], 'test_board_renombrar_miembro_403');
igual('Renombrado', qv('SELECT name FROM board WHERE id = 1'), 'test_board_renombrar_miembro_403: no cambia');
$r = fx_llamar('PATCH', '/api/boards/1', 2, ['isSubscribed' => true]);
igual(403, $r->status, 'test_board_manager_sin_membresia_no_suscribe: 403 (no es miembro)');
$r = fx_llamar('PATCH', '/api/boards/1', 5, ['name' => 'X']);
igual([404, 'Board not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_board_ajeno_404');
$r = fx_llamar('PATCH', '/api/boards/1', 2, ['defaultView' => 'tabla']);
igual(400, $r->status, 'test_board_vista_invalida: 400');
$r = fx_llamar('PATCH', '/api/boards/1', 2, ['name' => '']);
igual(400, $r->status, 'test_board_nombre_vacio: 400');

// La posición reordena entre los boards del proyecto
$r = fx_llamar('PATCH', '/api/boards/2', 2, ['position' => 1000]);
igual(200, $r->status, 'test_board_posicion: 200');
igual(1000.0, (float)$r->cuerpo['item']['position'], 'test_board_posicion: queda donde se pidió');
igual(['2', '1'], array_map('strval', array_column(q('SELECT id FROM board WHERE project_id = 10 ORDER BY position')->fetchAll(), 'id')), 'test_board_posicion: orden');

// Suscripción
$r = fx_llamar('PATCH', '/api/boards/1', 3, ['isSubscribed' => true]);
igual(200, $r->status, 'test_board_suscribirse_miembro: 200');
igual(1, $cuenta('board_subscription', 'board_id = 1 AND user_id = 3'), 'test_board_suscribirse_miembro: fila');
$r = fx_llamar('GET', '/api/boards/1', 3);
igual(true, $r->cuerpo['item']['isSubscribed'] ?? null, 'test_board_suscribirse_miembro: GET devuelve isSubscribed=true');
$r = fx_llamar('PATCH', '/api/boards/1', 3, ['isSubscribed' => true]);
igual(200, $r->status, 'test_board_suscribirse_dos_veces: 200');
igual(1, $cuenta('board_subscription', 'board_id = 1 AND user_id = 3'), 'test_board_suscribirse_dos_veces: sin duplicar');
$r = fx_llamar('PATCH', '/api/boards/1', 3, ['isSubscribed' => false]);
igual(0, $cuenta('board_subscription', 'board_id = 1 AND user_id = 3'), 'test_board_desuscribirse: fila borrada');

// ---- importType al crear ----
$r = fx_llamar('POST', '/api/projects/10/boards', 2, ['name' => 'Imp', 'position' => 1, 'importType' => 'trello']);
igual([422, 'Invalid import file'], [$r->status, $r->cuerpo['message'] ?? null], 'test_board_import_422');
igual(0, $cuenta('board', "name = 'Imp'"), 'test_board_import_422: no crea nada');

// ---- PATCH /api/board-memberships/:id ----
$r = fx_llamar('PATCH', '/api/board-memberships/41', 2, ['canComment' => true]);
igual(200, $r->status, 'test_membresia_viewer_comenta: 200');
igual(true, $r->cuerpo['item']['canComment'] ?? null, 'test_membresia_viewer_comenta: canComment true');
$r = fx_llamar('PATCH', '/api/board-memberships/31', 2, ['role' => 'viewer']);
igual(200, $r->status, 'test_membresia_a_viewer: 200');
igual(['viewer', false], [$r->cuerpo['item']['role'] ?? null, $r->cuerpo['item']['canComment'] ?? 'AUSENTE'], 'test_membresia_a_viewer: canComment=false');
$r = fx_llamar('PATCH', '/api/board-memberships/31', 2, ['role' => 'editor', 'canComment' => true]);
igual(['editor', null], [$r->cuerpo['item']['role'] ?? null, array_key_exists('canComment', $r->cuerpo['item']) ? $r->cuerpo['item']['canComment'] : 'AUSENTE'], 'test_membresia_a_editor: canComment=null');
igual(null, qv('SELECT can_comment FROM board_membership WHERE id = 31'), 'test_membresia_a_editor: guardado null');
igual(3, $cambios('boardMembershipUpdate'), 'test_membresia_update: eventos');
$r = fx_llamar('PATCH', '/api/board-memberships/41', 3, ['canComment' => false]);
igual([404, 'Board membership not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_membresia_update_no_manager_404');
$r = fx_llamar('PATCH', '/api/board-memberships/41', 2, ['role' => 'dios']);
igual(400, $r->status, 'test_membresia_rol_invalido: 400');

// ---- DELETE /api/board-memberships/:id ----
$r = fx_llamar('DELETE', '/api/board-memberships/31', 5);
igual(404, $r->status, 'test_membresia_borrar_ajeno_404');
$r = fx_llamar('DELETE', '/api/board-memberships/41', 4);
igual(200, $r->status, 'test_salir_del_board: 200');
igual('41', $r->cuerpo['item']['id'] ?? null, 'test_salir_del_board: item');
igual(0, $cuenta('board_membership', 'id = 41'), 'test_salir_del_board: sin membresia');
igual(0, $cuenta('card_membership', 'user_id = 4'), 'test_salir_del_board: sin card_membership');
igual(0, $cuenta('card_subscription', 'user_id = 4'), 'test_salir_del_board: sin card_subscription');
igual(0, $cuenta('board_subscription', 'user_id = 4'), 'test_salir_del_board: sin board_subscription');
igual(null, qv('SELECT assignee_user_id FROM task WHERE id = 1'), 'test_salir_del_board: tarea sin asignado');
igual(1, $cuenta('card_membership', 'user_id = 3'), 'test_salir_del_board: no toca a otros');
igual(1, $cambios('boardMembershipDelete'), 'test_salir_del_board: emite boardMembershipDelete en el board');
$aviso = (int)qv("SELECT COUNT(*) FROM cambio WHERE evento = 'boardMembershipDelete' AND user_id = 4");
igual(1, $aviso, 'test_salir_del_board: el que sale se entera por su canal');

$r = fx_llamar('DELETE', '/api/board-memberships/31', 2);
igual(200, $r->status, 'test_membresia_borrar_manager: 200');
$r = fx_llamar('DELETE', '/api/board-memberships/31', 2);
igual(404, $r->status, 'test_membresia_borrar_inexistente: 404');
