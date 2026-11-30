<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Listas: GET /api/lists/:id, sort, move-cards, clear, DELETE y PATCH con boardId.
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);
$fecha = '2026-01-01 10:00:00.000';

fx_usuario(1, 'admin');
fx_usuario(2, 'projectOwner');   // manager del proyecto 10
fx_usuario(3, 'boardUser');      // editor de los boards 1 y 2
fx_usuario(4, 'boardUser');      // viewer del board 1
fx_usuario(5, 'boardUser');      // sin relación
fx_usuario(6, 'boardUser');      // editor del board 1 solamente

fx_proyecto(10, 'Compartido');
fx_manager(100, 10, 2);
fx_board(1, 10, 'A', 65536);
fx_board(2, 10, 'B', 131072);
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
fx_membresia(61, 1, 10, 6, 'editor');
fx_membresia(32, 2, 10, 3, 'editor');
fx_lista(1, 1, 'active', 65536, 'Hacer');
fx_lista(2, 1, 'closed', 131072, 'Cerradas');
fx_lista(3, 1, 'archive', null, null);
fx_lista(4, 1, 'trash', null, null);
fx_lista(5, 1, 'active', 196608, 'Mover');
fx_lista(6, 1, 'active', 262144, 'Vacia');
fx_lista(20, 2, 'active', 65536, 'Destino');
fx_lista(23, 2, 'archive', null, null);
fx_lista(24, 2, 'trash', null, null);

// Lista 1: nombres para ordenar (el orden de creación es 1, 2, 3)
fx_card(1, 1, 1, 'banana', 65536, 3);
fx_card(2, 1, 1, 'Cherry', 131072);
fx_card(3, 1, 1, 'apple', 196608);
q("UPDATE card SET created_at = '2026-03-01 10:00:00.000' WHERE id = 1");
q("UPDATE card SET created_at = '2026-02-01 10:00:00.000' WHERE id = 2");
q("UPDATE card SET created_at = '2026-01-01 10:00:00.000' WHERE id = 3");
q("UPDATE card SET due_date = '2026-05-01 00:00:00.000' WHERE id = 2");
q("UPDATE card SET due_date = '2026-04-01 00:00:00.000' WHERE id = 3");
fx_insertar('card_subscription', ['id' => 1, 'card_id' => 1, 'user_id' => 3, 'is_permanent' => 0, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 3, 'created_at' => $fecha]);
fx_insertar('task_list', ['id' => 1, 'card_id' => 1, 'position' => 65536, 'name' => 'TL', 'show_on_front_of_card' => 0,
    'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 1, 'task_list_id' => 1, 'assignee_user_id' => null, 'position' => 65536, 'name' => 'x',
    'is_completed' => 0, 'created_at' => $fecha]);
// Lista 2 (closed): tres tarjetas
foreach ([11, 12, 13] as $i => $id) { fx_card($id, 1, 2, "C$id", 65536 * ($i + 1)); }
q('UPDATE card SET is_closed = 1 WHERE list_id = 2');
// Papelera: dos tarjetas con sus adjuntos y comentarios
foreach ([21, 22] as $id) { fx_card($id, 1, 4, "P$id"); q("UPDATE card SET position = NULL WHERE id = $id"); }
fx_insertar('comment', ['id' => 1, 'card_id' => 21, 'user_id' => 3, 'text' => 'hola', 'created_at' => $fecha]);
// Lista 5: una tarjeta con etiqueta y dos miembros (3 está en el board 2, 6 no)
fx_card(31, 1, 5, 'M1', 65536);
fx_insertar('label', ['id' => 501, 'board_id' => 1, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('card_label', ['id' => 501, 'card_id' => 31, 'label_id' => 501, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 31, 'card_id' => 31, 'user_id' => 3, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 32, 'card_id' => 31, 'user_id' => 6, 'created_at' => $fecha]);

// ---- GET /api/lists/:id ----
$r = fx_llamar('GET', '/api/lists/1', 3);
igual(200, $r->status, 'test_list_show: 200');
igual('1', $r->cuerpo['item']['id'] ?? null, 'test_list_show: item');
igual(['1', '2', '3'], array_column($r->cuerpo['included']['cards'] ?? [], 'id'), 'test_list_show: tarjetas por posición');
igual(['attachments', 'cardLabels', 'cardMemberships', 'cards', 'customFieldGroups', 'customFieldValues', 'customFields', 'taskLists', 'tasks', 'users'],
    (function () use ($r) { $k = array_keys($r->cuerpo['included'] ?? []); sort($k); return $k; })(), 'test_list_show: claves de included');
igual([true, '1'], [$r->cuerpo['included']['cards'][0]['isSubscribed'] ?? null, $r->cuerpo['included']['taskLists'][0]['id'] ?? null], 'test_list_show: isSubscribed y taskLists');
igual(['3'], array_column($r->cuerpo['included']['users'] ?? [], 'id'), 'test_list_show: usuarios = creadores');
igual(200, fx_llamar('GET', '/api/lists/1', 2)->status, 'test_list_show: el manager ve');
igual([404, 'List not found'], [($r = fx_llamar('GET', '/api/lists/1', 5))->status, $r->cuerpo['message'] ?? null], 'test_list_show: sin acceso 404');
igual(404, fx_llamar('GET', '/api/lists/4', 3)->status, 'test_list_show: la papelera no se ve');
igual(404, fx_llamar('GET', '/api/lists/999', 3)->status, 'test_list_show: inexistente 404');

// ---- POST /api/lists/:id/sort ----
$r = fx_llamar('POST', '/api/lists/1/sort', 3, ['fieldName' => 'name']);
igual(200, $r->status, 'test_sort_por_nombre: 200');
$pos = [];
foreach (q('SELECT id, position FROM card WHERE list_id = 1')->fetchAll() as $c) { $pos[(string)$c['id']] = (float)$c['position']; }
igual([16384.0, 32768.0, 49152.0], [$pos['3'], $pos['1'], $pos['2']], 'test_sort_por_nombre: posiciones 16384, 32768, 49152 en orden alfabético');
igual(['3', '1', '2'], array_column($r->cuerpo['included']['cards'] ?? [], 'id'), 'test_sort_por_nombre: respuesta en orden');
igual(3, $cambios('cardUpdate'), 'test_sort_por_nombre: emite cardUpdate por tarjeta');
$r = fx_llamar('POST', '/api/lists/1/sort', 3, ['fieldName' => 'name', 'order' => 'desc']);
igual(['2', '1', '3'], array_column($r->cuerpo['included']['cards'] ?? [], 'id'), 'test_sort_desc');
$r = fx_llamar('POST', '/api/lists/1/sort', 3, ['fieldName' => 'createdAt']);
igual(['3', '2', '1'], array_column($r->cuerpo['included']['cards'] ?? [], 'id'), 'test_sort_created_at');
$r = fx_llamar('POST', '/api/lists/1/sort', 3, ['fieldName' => 'dueDate']);
igual(['3', '2', '1'], array_column($r->cuerpo['included']['cards'] ?? [], 'id'), 'test_sort_due_date: sin vencimiento al final');
igual(400, fx_llamar('POST', '/api/lists/1/sort', 3, ['fieldName' => 'otro'])->status, 'test_sort_campo_invalido: 400');
igual(403, fx_llamar('POST', '/api/lists/1/sort', 4, ['fieldName' => 'name'])->status, 'test_sort_viewer_403');
igual(404, fx_llamar('POST', '/api/lists/1/sort', 5, ['fieldName' => 'name'])->status, 'test_sort_ajeno_404');
$r = fx_llamar('POST', '/api/lists/3/sort', 3, ['fieldName' => 'name']);
igual([422, 'Cannot be sorted as endless list'], [$r->status, $r->cuerpo['message'] ?? null], 'test_sort_archive_422');
igual(422, fx_llamar('POST', '/api/lists/4/sort', 3, ['fieldName' => 'name'])->status, 'test_sort_trash_422');

// ---- POST /api/lists/:id/move-cards ----
$antes = $cambios('cardUpdate');
$r = fx_llamar('POST', '/api/lists/2/move-cards', 3, ['listId' => '3']);
igual(200, $r->status, 'test_move_cards: 200');
igual(3, count($r->cuerpo['included']['cards'] ?? []), 'test_move_cards: 3 tarjetas');
igual(3, count($r->cuerpo['included']['actions'] ?? []), 'test_move_cards: 3 acciones en la respuesta');
igual(3, $cuenta('action', "type = 'moveCard' AND card_id IN (11, 12, 13)"), 'test_move_cards: 3 acciones moveCard guardadas');
igual([3, 0], [$cuenta('card', 'list_id = 3 AND position IS NULL AND prev_list_id = 2 AND list_changed_at > ?', ['2026-06-01']), $cuenta('card', 'list_id = 2')],
    'test_move_cards: queda sin posición, con prev_list_id y list_changed_at');
$a = json_decode((string)qv("SELECT data FROM action WHERE card_id = 11"), true);
igual(['2', '3'], [(string)$a['fromList']['id'], (string)$a['toList']['id']], 'test_move_cards: data de la acción');
igual(3, $cambios('cardUpdate') - $antes, 'test_move_cards: emite cardUpdate por tarjeta');
igual(403, fx_llamar('POST', '/api/lists/1/move-cards', 3, ['listId' => '3'])->status, 'test_move_cards_lista_activa_403');
igual(403, fx_llamar('POST', '/api/lists/2/move-cards', 4, ['listId' => '3'])->status, 'test_move_cards_viewer_403');
igual(404, fx_llamar('POST', '/api/lists/2/move-cards', 5, ['listId' => '3'])->status, 'test_move_cards_ajeno_404');
igual(404, fx_llamar('POST', '/api/lists/2/move-cards', 3, ['listId' => '1'])->status, 'test_move_cards_destino_no_archive_404');
igual(404, fx_llamar('POST', '/api/lists/2/move-cards', 3, ['listId' => '23'])->status, 'test_move_cards_destino_de_otro_board_404');

// ---- POST /api/lists/:id/clear ----
igual([403, 'Not enough rights'], [($r = fx_llamar('POST', '/api/lists/1/clear', 3))->status, $r->cuerpo['message'] ?? null], 'test_clear_activa_rechaza');
igual(3, $cuenta('card', 'list_id = 1'), 'test_clear_activa_rechaza: no borra nada');
igual(403, fx_llamar('POST', '/api/lists/4/clear', 4)->status, 'test_clear_viewer_403');
igual(404, fx_llamar('POST', '/api/lists/4/clear', 5)->status, 'test_clear_ajeno_404');
$r = fx_llamar('POST', '/api/lists/4/clear', 3);
igual(200, $r->status, 'test_clear_trash: 200');
igual('4', $r->cuerpo['item']['id'] ?? null, 'test_clear_trash: item');
igual([0, 0, 1], [$cuenta('card', 'list_id = 4'), $cuenta('comment', 'card_id IN (21, 22)'), $cuenta('list', 'id = 4')], 'test_clear_trash: tarjetas y comentarios fuera, la lista queda');
igual(1, $cambios('listClear'), 'test_clear_trash: emite listClear');
igual(200, fx_llamar('POST', '/api/lists/24/clear', 2)->status, 'test_clear_manager_sin_membresia: 200');

// ---- DELETE /api/lists/:id ----
igual(403, fx_llamar('DELETE', '/api/lists/6', 4)->status, 'test_borrar_lista_viewer_403');
igual(404, fx_llamar('DELETE', '/api/lists/6', 5)->status, 'test_borrar_lista_ajeno_404');
igual(403, fx_llamar('DELETE', '/api/lists/4', 3)->status, 'test_borrar_lista_trash_403');
fx_card(61, 1, 6, 'V1', 65536);
fx_card(62, 1, 6, 'V2', 131072);
$r = fx_llamar('DELETE', '/api/lists/6', 3);
igual(200, $r->status, 'test_borrar_lista_manda_a_papelera: 200');
igual(['61', '62'], array_column($r->cuerpo['included']['cards'] ?? [], 'id'), 'test_borrar_lista_manda_a_papelera: cards en la respuesta');
igual([2, 0, 0], [$cuenta('card', 'list_id = 4 AND position IS NULL AND id IN (61, 62)'), $cuenta('list', 'id = 6'), $cuenta('card', 'list_id = 6')],
    'test_borrar_lista_manda_a_papelera: tarjetas en trash sin posición, lista borrada');
igual(1, $cambios('listDelete'), 'test_borrar_lista_manda_a_papelera: emite listDelete');
igual(200, fx_llamar('GET', '/api/boards/1', 3)->status, 'test_borrar_lista: el board sigue entero');

// ---- PATCH /api/lists/:id con boardId ----
igual(404, fx_llamar('PATCH', '/api/lists/5', 3, ['boardId' => '999'])->status, 'test_lista_a_otro_board: board inexistente 404');
igual(404, fx_llamar('PATCH', '/api/lists/5', 6, ['boardId' => '2'])->status, 'test_lista_a_otro_board: sin membresía en el destino 404');
$r = fx_llamar('PATCH', '/api/lists/5', 3, ['boardId' => '2', 'position' => 1000]);
igual(200, $r->status, 'test_lista_a_otro_board: 200');
igual(['2', 1000.0], [$r->cuerpo['item']['boardId'] ?? null, (float)($r->cuerpo['item']['position'] ?? 0)], 'test_lista_a_otro_board: item en el board nuevo');
igual(['31', '2'], [(string)qv('SELECT id FROM card WHERE list_id = 5'), (string)qv('SELECT board_id FROM card WHERE id = 31')], 'test_lista_a_otro_board: la tarjeta conserva su id y pasa de board');
igual(['Urgente'], array_column(q('SELECT l.name FROM label l JOIN card_label cl ON cl.label_id = l.id WHERE cl.card_id = 31')->fetchAll(), 'name'), 'test_lista_a_otro_board: etiqueta con el mismo nombre');
igual(['2'], [(string)qv("SELECT board_id FROM label l JOIN card_label cl ON cl.label_id = l.id WHERE cl.card_id = 31")], 'test_lista_a_otro_board: la etiqueta es del destino');
igual(['3'], array_map('strval', array_column(q('SELECT user_id FROM card_membership WHERE card_id = 31')->fetchAll(), 'user_id')), 'test_lista_a_otro_board: los no miembros salen');
igual(1, $cuenta('label', 'board_id = 1'), 'test_lista_a_otro_board: la etiqueta vieja queda en el origen');
igual(2, $cuenta('cambio', "evento = 'listUpdate' AND board_id IS NOT NULL"), 'test_lista_a_otro_board: listUpdate a los dos boards');
$viejo = json_decode((string)qv("SELECT datos FROM cambio WHERE evento = 'listUpdate' AND board_id = 1 ORDER BY id DESC LIMIT 1"), true);
igual(['id' => '5', 'boardId' => null], $viejo['item'] ?? null, 'test_lista_a_otro_board: el board viejo recibe {id, boardId:null}');
igual(403, fx_llamar('PATCH', '/api/lists/1', 4, ['boardId' => '2'])->status, 'test_lista_a_otro_board: viewer en el origen 403');
fx_board(3, 10, 'C', 196608);
fx_membresia(33, 3, 10, 3, 'viewer');
igual(403, fx_llamar('PATCH', '/api/lists/1', 3, ['boardId' => '3'])->status, 'test_lista_a_otro_board: viewer en el destino 403');
igual(3, $cuenta('card', 'list_id = 1'), 'test_lista_a_otro_board: el rechazo no mueve nada');

// ---- PATCH /api/lists/:id {type}: isClosed de las tarjetas y tareas vinculadas, sólo al feed ----
fx_lista(7, 1, 'active', 327680, 'A cerrar');
fx_card(71, 1, 7, 'C1', 65536);
fx_card(72, 1, 7, 'C2', 131072);
fx_card(81, 2, 20, 'Con tarea vinculada', 65536);
fx_insertar('task_list', ['id' => 801, 'card_id' => 81, 'position' => 65536, 'name' => 'TL', 'show_on_front_of_card' => 1, 'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 802, 'task_list_id' => 801, 'linked_card_id' => 71, 'position' => 65536, 'name' => 'vinculada', 'is_completed' => 0, 'created_at' => $fecha]);
fx_insertar('webhook', ['id' => 700, 'name' => 'oyente', 'url' => 'https://o.example/h', 'created_at' => $fecha]);   // events null: escucha todo
$antesWebhooks = (int)qv('SELECT COALESCE(MAX(id), 0) FROM webhook_envio');
$antesCambio = (int)qv('SELECT COALESCE(MAX(id), 0) FROM cambio');
$r = fx_llamar('PATCH', '/api/lists/7', 3, ['type' => 'closed']);
igual(200, $r->status, 'test_lista_cerrar_emite_tarjetas: 200');
igual(['item'], array_keys($r->cuerpo), 'test_lista_cerrar_emite_tarjetas: la respuesta es sólo {item}, como Planka');
$filas = q('SELECT evento, board_id, datos FROM cambio WHERE id > ? ORDER BY id', [$antesCambio])->fetchAll();
$deTarjetas = array_values(array_filter($filas, fn($f) => $f['evento'] === 'cardUpdate'));
igual([['id' => '71', 'isClosed' => true], ['id' => '72', 'isClosed' => true]],
    array_map(fn($f) => json_decode((string)$f['datos'], true)['item'], $deTarjetas), 'test_lista_cerrar_emite_tarjetas: cardUpdate {id, isClosed} por tarjeta');
igual(['1', '1'], array_map(fn($f) => (string)$f['board_id'], $deTarjetas), 'test_lista_cerrar_emite_tarjetas: al board de la lista');
$deTareas = array_values(array_filter($filas, fn($f) => $f['evento'] === 'taskUpdate'));
igual(1, count($deTareas), 'test_lista_cerrar_emite_tareas: un taskUpdate');
$tarea = json_decode((string)($deTareas[0]['datos'] ?? '{}'), true)['item'] ?? [];
igual(['802', true, '2'], [$tarea['id'] ?? null, $tarea['isCompleted'] ?? null, (string)($deTareas[0]['board_id'] ?? '')],
    'test_lista_cerrar_emite_tareas: tarea completada, al board de su tarjeta');
$aWebhooks = array_map(fn($c) => json_decode((string)$c, true)['event'] ?? null,
    q('SELECT cuerpo FROM webhook_envio WHERE id > ?', [$antesWebhooks])->fetchAll(PDO::FETCH_COLUMN));
igual(['listUpdate'], $aWebhooks, 'test_lista_cerrar_sin_webhooks: el webhook recibe sólo listUpdate (como Planka)');
igual(1, (int)qv('SELECT is_completed FROM task WHERE id = 802'), 'test_lista_cerrar_emite_tareas: la tarea quedó completa en la base');
