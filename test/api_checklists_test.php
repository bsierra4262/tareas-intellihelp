<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Checklists: listas de tareas y tareas (task-lists/*.js y tasks/*.js de Planka).
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);

fx_usuario(1, 'admin');
fx_usuario(3, 'boardUser');   // editor del board 1
fx_usuario(4, 'boardUser');   // viewer del board 1
fx_usuario(5, 'boardUser');   // sin relación
fx_usuario(6, 'boardUser');   // miembro del board 2
fx_proyecto(10, 'P');
fx_board(1, 10, 'A', 65536);
fx_board(2, 10, 'B', 131072);
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
fx_membresia(62, 2, 10, 6, 'editor');
fx_lista(1, 1, 'active', 65536, 'Hacer');
fx_lista(21, 2, 'active', 65536, 'Otra');
fx_card(1, 1, 1, 'T1', 65536);
fx_card(2, 1, 1, 'Cerrada', 131072);
q('UPDATE card SET is_closed = 1 WHERE id = 2');
fx_card(3, 1, 1, 'Abierta', 196608);
fx_card(9, 2, 21, 'Ajena', 65536);
fx_insertar('task_list', ['id' => 7001, 'card_id' => 9, 'position' => 65536, 'name' => 'Ajena',
    'show_on_front_of_card' => 1, 'hide_completed_tasks' => 0]);

// ---- test_checklist_crud ----
$r = fx_llamar('POST', '/api/cards/1/task-lists', 3, ['position' => 65536, 'name' => 'Pasos']);
igual(200, $r->status, 'test_checklist_crud: crear 200');
$tl = $r->cuerpo['item']['id'] ?? '';
igual(['1', 'Pasos', true, false], [$r->cuerpo['item']['cardId'] ?? null, $r->cuerpo['item']['name'] ?? null,
    $r->cuerpo['item']['showOnFrontOfCard'] ?? null, $r->cuerpo['item']['hideCompletedTasks'] ?? null], 'test_checklist_crud: item y valores por defecto');
igual(1, $cambios('taskListCreate'), 'test_checklist_crud: emite taskListCreate');
igual(400, fx_llamar('POST', '/api/cards/1/task-lists', 3, ['position' => 1])->status, 'test_checklist_crud: falta name 400');
igual(403, fx_llamar('POST', '/api/cards/1/task-lists', 4, ['position' => 1, 'name' => 'x'])->status, 'test_checklist_crud: viewer 403');
igual('Card not found', fx_llamar('POST', '/api/cards/1/task-lists', 5, ['position' => 1, 'name' => 'x'])->cuerpo['message'] ?? null, 'test_checklist_crud: sin membresía 404');

$r = fx_llamar('GET', "/api/task-lists/$tl", 3);
igual(200, $r->status, 'test_checklist_crud: ver 200');
igual([], $r->cuerpo['included']['tasks'] ?? null, 'test_checklist_crud: ver trae included.tasks');
igual(200, fx_llamar('GET', "/api/task-lists/$tl", 4)->status, 'test_checklist_crud: viewer puede ver');
igual(200, fx_llamar('GET', "/api/task-lists/$tl", 1)->status, 'test_checklist_crud: admin ve proyecto compartido');
igual('Task list not found', fx_llamar('GET', "/api/task-lists/$tl", 5)->cuerpo['message'] ?? null, 'test_checklist_crud: ver sin acceso 404');

$r = fx_llamar('PATCH', "/api/task-lists/$tl", 3, ['name' => 'Otros', 'hideCompletedTasks' => true, 'showOnFrontOfCard' => false]);
igual(200, $r->status, 'test_checklist_crud: editar 200');
igual(['Otros', true, false], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['hideCompletedTasks'] ?? null,
    $r->cuerpo['item']['showOnFrontOfCard'] ?? null], 'test_checklist_crud: editar aplica');
igual(1, $cambios('taskListUpdate'), 'test_checklist_crud: emite taskListUpdate');
igual(400, fx_llamar('PATCH', "/api/task-lists/$tl", 3, ['name' => ''])->status, 'test_checklist_crud: name vacío 400');
igual(403, fx_llamar('PATCH', "/api/task-lists/$tl", 4, ['name' => 'z'])->status, 'test_checklist_crud: editar viewer 403');
igual(404, fx_llamar('PATCH', '/api/task-lists/99999', 3, ['name' => 'z'])->status, 'test_checklist_crud: editar inexistente 404');

// segunda lista con la misma posición: se reordenan
$r = fx_llamar('POST', '/api/cards/1/task-lists', 3, ['position' => 65536, 'name' => 'Segunda']);
$tl2 = $r->cuerpo['item']['id'];
$pos = array_map('floatval', array_column(q('SELECT position FROM task_list WHERE card_id = 1')->fetchAll(), 'position'));
igual(2, count(array_unique($pos)), 'test_checklist_crud: posiciones distintas');

// ---- tarea normal ----
$r = fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 65536, 'name' => 'Uno']);
igual(200, $r->status, 'test_checklist_crud: crear tarea 200');
$t1 = $r->cuerpo['item']['id'] ?? '';
igual(['Uno', false, null, null], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['isCompleted'] ?? null,
    $r->cuerpo['item']['linkedCardId'] ?? null, $r->cuerpo['item']['assigneeUserId'] ?? null], 'test_checklist_crud: tarea item');
igual(1, $cambios('taskCreate'), 'test_checklist_crud: emite taskCreate');
igual(1, count(fx_llamar('GET', "/api/task-lists/$tl", 3)->cuerpo['included']['tasks'] ?? []), 'test_checklist_crud: ver lista trae la tarea');
igual(403, fx_llamar('POST', "/api/task-lists/$tl/tasks", 4, ['position' => 1, 'name' => 'x'])->status, 'test_checklist_crud: tarea viewer 403');
igual('Task list not found', fx_llamar('POST', "/api/task-lists/$tl/tasks", 5, ['position' => 1, 'name' => 'x'])->cuerpo['message'] ?? null, 'test_checklist_crud: tarea sin acceso 404');

// ---- test_tarea_vinculada_toma_nombre ----
$r = fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 131072, 'linkedCardId' => '2', 'name' => 'Ignorado']);
igual(200, $r->status, 'test_tarea_vinculada_toma_nombre: 200');
igual(['Cerrada', true, '2'], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['isCompleted'] ?? null,
    $r->cuerpo['item']['linkedCardId'] ?? null], 'test_tarea_vinculada_toma_nombre: nombre de la tarjeta y completa por estar cerrada');
$vinc = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 196608, 'linkedCardId' => '3']);
igual(['Abierta', false], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['isCompleted'] ?? null], 'test_tarea_vinculada_toma_nombre: abierta no queda completa');
$r = fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 262144, 'linkedCardId' => '99999']);
igual([404, 'Linked card not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_tarea_vinculada_toma_nombre: tarjeta inexistente 404');
$r = fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 262144, 'linkedCardId' => '9']);
igual([404, 'Linked card not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_tarea_vinculada_toma_nombre: tarjeta de board sin acceso 404');
// una tarea vinculada solo admite mover (taskListId, position)
igual(403, fx_llamar('PATCH', "/api/tasks/$vinc", 3, ['name' => 'otro'])->status, 'test_tarea_vinculada_toma_nombre: no se renombra');
igual(403, fx_llamar('PATCH', "/api/tasks/$vinc", 3, ['isCompleted' => false])->status, 'test_tarea_vinculada_toma_nombre: no se completa a mano');
igual(200, fx_llamar('PATCH', "/api/tasks/$vinc", 3, ['position' => 1])->status, 'test_tarea_vinculada_toma_nombre: sí se reposiciona');

// ---- test_tarea_sin_nombre_ni_vinculo_422 ----
$r = fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 1]);
igual([422, 'Linked card or name must be present'], [$r->status, $r->cuerpo['message'] ?? null], 'test_tarea_sin_nombre_ni_vinculo_422');
igual(422, fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 1, 'name' => null])->status, 'test_tarea_sin_nombre_ni_vinculo_422: name null');
igual(400, fx_llamar('POST', "/api/task-lists/$tl/tasks", 3, ['position' => 1, 'name' => ''])->status, 'test_tarea_sin_nombre_ni_vinculo_422: name vacío 400');

// ---- test_completar_registra_accion ----
$antesUpdate = $cambios('taskUpdate');
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['isCompleted' => true]);
igual(200, $r->status, 'test_completar_registra_accion: 200');
igual(true, $r->cuerpo['item']['isCompleted'] ?? null, 'test_completar_registra_accion: completa');
$a = q1("SELECT * FROM action WHERE type = 'completeTask'");
igual(['1', '3', ['card' => ['name' => 'T1'], 'task' => ['id' => $t1, 'name' => 'Uno']]],
    [(string)($a['card_id'] ?? ''), (string)($a['user_id'] ?? ''), json_decode((string)($a['data'] ?? 'null'), true)], 'test_completar_registra_accion: data de completeTask');
igual(1, $cambios('actionCreate'), 'test_completar_registra_accion: emite actionCreate');
igual(1, $cambios('taskUpdate') - $antesUpdate, 'test_completar_registra_accion: emite taskUpdate');
fx_llamar('PATCH', "/api/tasks/$t1", 3, ['isCompleted' => true]);
igual(1, $cuenta('action', "type = 'completeTask'"), 'test_completar_registra_accion: sin cambio no registra');
fx_llamar('PATCH', "/api/tasks/$t1", 3, ['isCompleted' => false]);
igual(1, $cuenta('action', "type = 'uncompleteTask'"), 'test_completar_registra_accion: uncompleteTask');

// ---- test_asignar_no_miembro_404 ----
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['assigneeUserId' => '5']);
igual([404, 'User not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_asignar_no_miembro_404');
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['assigneeUserId' => '4']);
igual([200, '4'], [$r->status, $r->cuerpo['item']['assigneeUserId'] ?? null], 'test_asignar_no_miembro_404: miembro sí');
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['assigneeUserId' => null]);
igual([true, null], [array_key_exists('assigneeUserId', $r->cuerpo['item'] ?? []), $r->cuerpo['item']['assigneeUserId'] ?? null], 'test_asignar_no_miembro_404: desasignar con null');
igual(403, fx_llamar('PATCH', "/api/tasks/$t1", 4, ['name' => 'z'])->status, 'test_asignar_no_miembro_404: viewer 403');
igual('Task not found', fx_llamar('PATCH', "/api/tasks/$t1", 5, ['name' => 'z'])->cuerpo['message'] ?? null, 'test_asignar_no_miembro_404: sin acceso 404');

// ---- test_mover_tarea_a_otra_checklist ----
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['taskListId' => $tl2, 'position' => 65536]);
igual([200, $tl2], [$r->status, $r->cuerpo['item']['taskListId'] ?? null], 'test_mover_tarea_a_otra_checklist: se mueve');
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['taskListId' => '7001']);
igual([404, 'Task list not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_mover_tarea_a_otra_checklist: lista de otra tarjeta 404');
$r = fx_llamar('PATCH', "/api/tasks/$t1", 3, ['name' => 'Renombrada', 'position' => 1]);
igual('Renombrada', $r->cuerpo['item']['name'] ?? null, 'test_mover_tarea_a_otra_checklist: editar nombre');

// ---- DELETE tarea ----
igual(403, fx_llamar('DELETE', "/api/tasks/$vinc", 4)->status, 'test_borrar_tarea: viewer 403');
$r = fx_llamar('DELETE', "/api/tasks/$t1", 3);
igual(200, $r->status, 'test_borrar_tarea: 200');
igual(0, $cuenta('task', 'id = ?', [$t1]), 'test_borrar_tarea: se borró');
igual(1, $cambios('taskDelete'), 'test_borrar_tarea: emite taskDelete');
igual(404, fx_llamar('DELETE', "/api/tasks/$t1", 3)->status, 'test_borrar_tarea: ya borrada 404');

// ---- test_borrar_checklist_borra_tareas ----
fx_llamar('POST', "/api/task-lists/$tl2/tasks", 3, ['position' => 1, 'name' => 'a']);
fx_llamar('POST', "/api/task-lists/$tl2/tasks", 3, ['position' => 2, 'name' => 'b']);
igual(2, $cuenta('task', 'task_list_id = ?', [$tl2]), 'test_borrar_checklist_borra_tareas: hay tareas');
igual(403, fx_llamar('DELETE', "/api/task-lists/$tl2", 4)->status, 'test_borrar_checklist_borra_tareas: viewer 403');
$r = fx_llamar('DELETE', "/api/task-lists/$tl2", 3);
igual(200, $r->status, 'test_borrar_checklist_borra_tareas: 200');
igual([0, 0], [$cuenta('task', 'task_list_id = ?', [$tl2]), $cuenta('task_list', 'id = ?', [$tl2])], 'test_borrar_checklist_borra_tareas: borra lista y tareas');
igual(1, $cambios('taskListDelete'), 'test_borrar_checklist_borra_tareas: emite taskListDelete');
igual(404, fx_llamar('DELETE', "/api/task-lists/$tl2", 3)->status, 'test_borrar_checklist_borra_tareas: ya borrada 404');
