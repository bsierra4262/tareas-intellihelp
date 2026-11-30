<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';
require_once __DIR__ . '/../app/web/app/archivos.php';

db_usar(test_db());
$GLOBALS['_config_app'] = ['datos_dir' => sys_get_temp_dir() . '/tareas_test_tarjetas_' . getmypid()];

// ============================================================
//  Tarjetas: índice paginado de listas sin fin, ver, duplicar, leer notificaciones,
//  borrar y sacar miembro.
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);
$claves_de = function (array $incluido): array { $k = array_keys($incluido); sort($k); return $k; };
$fecha = '2026-01-01 10:00:00.000';

fx_usuario(1, 'admin');
fx_usuario(2, 'projectOwner');   // manager del proyecto 10 (sin membresía)
fx_usuario(3, 'boardUser', ['subscribe_to_own_cards' => 1]);   // editor de los boards 1 y 2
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
fx_lista(20, 2, 'active', 65536, 'Destino');
fx_lista(21, 2, 'archive', null, null);

// ---- GET /api/lists/:listId/cards ----
// 60 tarjetas en el archivo: list_changed_at distinto (una por minuto), la 159 es la más nueva
for ($i = 0; $i < 60; $i++) {
    $id = 100 + $i;
    fx_card($id, 1, 3, "Arch $i", 0);
    q('UPDATE card SET position = NULL, list_changed_at = ? WHERE id = ?', [sprintf('2026-02-01 10:%02d:00.000', $i), $id]);
}
$claves = ['attachments', 'cardLabels', 'cardMemberships', 'customFieldGroups', 'customFieldValues', 'customFields', 'taskLists', 'tasks', 'users'];
$r = fx_llamar('GET', '/api/lists/3/cards', 3);
igual(200, $r->status, 'test_cards_index_paginado: 200');
$p1 = $r->cuerpo['items'] ?? [];
igual(50, count($p1), 'test_cards_index_paginado: primera página 50');
igual(['159', '158', '110'], [$p1[0]['id'] ?? null, $p1[1]['id'] ?? null, $p1[49]['id'] ?? null], 'test_cards_index_paginado: más nueva primero');
igual($claves, $claves_de($r->cuerpo['included'] ?? []), 'test_cards_index: claves de included');
$ult = $p1[49];
$consulta = 'before[listChangedAt]=' . rawurlencode($ult['listChangedAt']) . '&before[id]=' . $ult['id'];
$r = fx_llamar('GET', "/api/lists/3/cards?$consulta", 3);
igual(10, count($r->cuerpo['items'] ?? []), 'test_cards_index_paginado: segunda página 10');
igual(['109', '100'], [$r->cuerpo['items'][0]['id'] ?? null, $r->cuerpo['items'][9]['id'] ?? null], 'test_cards_index_paginado: sigue donde quedó');
$r = fx_llamar('GET', '/api/lists/3/cards?before=' . rawurlencode(json_encode(['listChangedAt' => $ult['listChangedAt'], 'id' => $ult['id']])), 3);
igual(10, count($r->cuerpo['items'] ?? []), 'test_cards_index_paginado: before también como JSON');
// Mismo list_changed_at: desempata por id
fx_card(170, 1, 3, 'Empate A', 0); fx_card(171, 1, 3, 'Empate B', 0);
q("UPDATE card SET position = NULL, list_changed_at = '2026-03-01 10:00:00.000' WHERE id IN (170, 171)");
$r = fx_llamar('GET', '/api/lists/3/cards?before[listChangedAt]=2026-03-01T10:00:00.000Z&before[id]=171', 3);
igual(['170'], array_slice(array_column($r->cuerpo['items'] ?? [], 'id'), 0, 1), 'test_cards_index_before_desempata_por_id');
q('DELETE FROM card WHERE id IN (170, 171)');
igual(400, fx_llamar('GET', '/api/lists/3/cards?before[listChangedAt]=ayer&before[id]=5', 3)->status, 'test_cards_index_before_invalido_400');
igual(404, fx_llamar('GET', '/api/lists/3/cards', 5)->status, 'test_cards_index_ajeno_404');
igual([404, 'List not found'], [($r = fx_llamar('GET', '/api/lists/999/cards', 3))->status, $r->cuerpo['message'] ?? null], 'test_cards_index_lista_inexistente_404');
igual(200, fx_llamar('GET', '/api/lists/3/cards', 2)->status, 'test_cards_index_manager_ve');
igual(200, fx_llamar('GET', '/api/lists/3/cards', 1)->status, 'test_cards_index_admin_ve_compartido');

// search: busca en name y description, % y _ son literales
fx_card(180, 1, 3, '100% real', 0);
fx_card(181, 1, 3, 'cien por ciento', 0);
fx_card(182, 1, 3, 'a_b', 0);
fx_card(183, 1, 3, 'axb', 0);
q("UPDATE card SET position = NULL, description = 'Hay un Gato negro' WHERE id = 181");
q('UPDATE card SET position = NULL WHERE id IN (180, 182, 183)');
$ids = function (string $consulta): array {
    $r = fx_llamar('GET', '/api/lists/3/cards?' . $consulta, 3);
    $x = array_column($r->cuerpo['items'] ?? [], 'id'); sort($x); return $x;
};
igual(['180'], $ids('search=' . rawurlencode('%')), 'test_cards_index_search: % es literal');
igual(['182'], $ids('search=' . rawurlencode('_')), 'test_cards_index_search: _ es literal');
igual(['181'], $ids('search=gato'), 'test_cards_index_search: busca en description sin distinguir mayúsculas');
igual(['181'], $ids('search=' . rawurlencode('negro gato')), 'test_cards_index_search: varias palabras, todas');
igual(['159'], $ids('search=' . rawurlencode('Arch 59')), 'test_cards_index_search: en name');
igual([], $ids('search=nadie'), 'test_cards_index_search: sin resultados');
igual(400, fx_llamar('GET', '/api/lists/3/cards?search=', 3)->status, 'test_cards_index_search_vacio_400');
q('DELETE FROM card WHERE id IN (180, 181, 182, 183)');

// userIds y labelIds
fx_insertar('label', ['id' => 501, 'board_id' => 1, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('label', ['id' => 502, 'board_id' => 2, 'position' => 65536, 'name' => 'Otra', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('card_label', ['id' => 501, 'card_id' => 101, 'label_id' => 501, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 901, 'card_id' => 102, 'user_id' => 6, 'created_at' => $fecha]);
fx_insertar('task_list', ['id' => 901, 'card_id' => 103, 'position' => 65536, 'name' => 'TL', 'show_on_front_of_card' => 0, 'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 901, 'task_list_id' => 901, 'assignee_user_id' => 6, 'position' => 65536, 'name' => 'x', 'is_completed' => 0, 'created_at' => $fecha]);
igual(['101'], $ids('labelIds=501'), 'test_cards_index_labelIds');
igual([], $ids('labelIds=502'), 'test_cards_index_labelIds_de_otro_board_no_devuelve_nada');
igual(['102', '103'], $ids('userIds=6'), 'test_cards_index_userIds: miembro o asignado de tarea');
igual([], $ids('userIds=5'), 'test_cards_index_userIds_no_miembro_del_board');
igual([], $ids('userIds=6,5&labelIds=501'), 'test_cards_index_userIds_y_labelIds: se cumplen los dos');
$r = fx_llamar('GET', '/api/lists/3/cards?userIds=6', 3);
igual([['102'], ['901'], ['901']], [array_column($r->cuerpo['included']['cardMemberships'] ?? [], 'cardId'), array_column($r->cuerpo['included']['taskLists'] ?? [], 'id'), array_column($r->cuerpo['included']['tasks'] ?? [], 'id')], 'test_cards_index: included de las tarjetas devueltas');
igual(400, fx_llamar('GET', '/api/lists/3/cards?userIds=a,b', 3)->status, 'test_cards_index_userIds_invalido_400');

// papelera vacía
$r = fx_llamar('GET', '/api/lists/4/cards', 3);
igual([200, []], [$r->status, $r->cuerpo['items'] ?? null], 'test_cards_index_trash_vacio: items []');
igual([$claves, true], [$claves_de($r->cuerpo['included'] ?? []), ($r->cuerpo['included']['users'] ?? null) === []], 'test_cards_index_trash_vacio: included completo y vacío');

// ---- GET /api/cards/:id ----
fx_card(200, 1, 1, 'Orig', 65536, 3);
q("UPDATE card SET description = 'desc', due_date = '2026-05-01 00:00:00.000', is_due_completed = 1, stopwatch = '{\"startedAt\":null,\"total\":5}' WHERE id = 200");
fx_card(201, 1, 1, 'Otra', 131072);
fx_insertar('card_subscription', ['id' => 200, 'card_id' => 200, 'user_id' => 3, 'is_permanent' => 1, 'created_at' => $fecha]);
fx_insertar('card_label', ['id' => 600, 'card_id' => 200, 'label_id' => 501, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 600, 'card_id' => 200, 'user_id' => 3, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 601, 'card_id' => 200, 'user_id' => 6, 'created_at' => $fecha]);
fx_insertar('card_subscription', ['id' => 601, 'card_id' => 200, 'user_id' => 6, 'is_permanent' => 0, 'created_at' => $fecha]);
fx_insertar('task_list', ['id' => 600, 'card_id' => 200, 'position' => 65536, 'name' => 'Pasos', 'show_on_front_of_card' => 1, 'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 600, 'task_list_id' => 600, 'assignee_user_id' => 3, 'position' => 65536, 'name' => 'uno', 'is_completed' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 601, 'task_list_id' => 600, 'assignee_user_id' => 6, 'position' => 131072, 'name' => 'dos', 'is_completed' => 1, 'created_at' => $fecha]);
fx_insertar('custom_field_group', ['id' => 600, 'card_id' => 200, 'position' => 65536, 'name' => 'Datos', 'created_at' => $fecha]);
fx_insertar('custom_field', ['id' => 600, 'custom_field_group_id' => 600, 'position' => 65536, 'name' => 'Campo', 'show_on_front_of_card' => 1, 'created_at' => $fecha]);
fx_insertar('custom_field_value', ['id' => 600, 'card_id' => 200, 'custom_field_group_id' => 600, 'custom_field_id' => 600, 'content' => 'valor', 'created_at' => $fecha]);
$uf = crear_uploaded_file('attachment', 'text/plain', 10);
fx_insertar('attachment', ['id' => 600, 'card_id' => 200, 'creator_user_id' => 3, 'type' => 'link', 'name' => 'enlace',
    'data' => json_encode(['url' => 'https://ejemplo.com/x', 'hostname' => 'ejemplo.com']), 'created_at' => $fecha]);
fx_insertar('attachment', ['id' => 601, 'card_id' => 200, 'creator_user_id' => 3, 'type' => 'file', 'name' => 'a.txt',
    'data' => json_encode(['uploadedFileId' => $uf, 'filename' => 'a.txt', 'mimeType' => 'text/plain', 'sizeInBytes' => 10, 'image' => null]), 'created_at' => $fecha]);
q('UPDATE card SET cover_attachment_id = 601 WHERE id = 200');

$r = fx_llamar('GET', '/api/cards/200', 3);
igual(200, $r->status, 'test_card_show: 200');
igual(['200', true, '3'], [$r->cuerpo['item']['id'] ?? null, $r->cuerpo['item']['isSubscribed'] ?? null, $r->cuerpo['item']['creatorUserId'] ?? null], 'test_card_show: item con isSubscribed');
igual($claves, $claves_de($r->cuerpo['included'] ?? []), 'test_card_show: claves de included');
$i = $r->cuerpo['included'] ?? [];
igual([2, 1, 2, 2, 1, 1, 1, ['3']], [count($i['cardMemberships']), count($i['cardLabels']), count($i['tasks']), count($i['attachments']), count($i['taskLists']),
    count($i['customFieldGroups']), count($i['customFieldValues']), array_column($i['users'], 'id')], 'test_card_show: lo que cuelga de la tarjeta');
igual(false, fx_llamar('GET', '/api/cards/201', 3)->cuerpo['item']['isSubscribed'] ?? null, 'test_card_show: isSubscribed false si no está suscripto');
igual([404, 'Card not found'], [($r = fx_llamar('GET', '/api/cards/200', 5))->status, $r->cuerpo['message'] ?? null], 'test_card_show_ajeno_404');
igual(200, fx_llamar('GET', '/api/cards/200', 4)->status, 'test_card_show: el viewer ve');
igual(200, fx_llamar('GET', '/api/cards/200', 2)->status, 'test_card_show: el manager ve');
igual(200, fx_llamar('GET', '/api/cards/200', 1)->status, 'test_card_show: el admin ve el proyecto compartido');
igual(404, fx_llamar('GET', '/api/cards/999', 3)->status, 'test_card_show: inexistente 404');

// ---- POST /api/cards/:id/duplicate ----
$antesCreate = $cambios('cardCreate');
$r = fx_llamar('POST', '/api/cards/200/duplicate', 3, ['position' => 1000]);
igual(200, $r->status, 'test_duplicar_copia_todo: 200');
$n = $r->cuerpo['item'] ?? [];
$nid = $n['id'] ?? '0';
igual(['Orig (copia)', '3', '1', 'desc', true, false], [$n['name'] ?? null, $n['creatorUserId'] ?? null, $n['listId'] ?? null, $n['description'] ?? null,
    $nid !== '200', array_key_exists('isSubscribed', $n)], 'test_duplicar_copia_todo: nombre con (copia), creador y datos');
igual(['2026-05-01T00:00:00.000Z', true, ['startedAt' => null, 'total' => 5], 1000], [$n['dueDate'] ?? null, $n['isDueCompleted'] ?? null, $n['stopwatch'] ?? null, $n['position'] ?? null],
    'test_duplicar_copia_todo: vencimiento, cronómetro y posición');
$inc = $r->cuerpo['included'] ?? [];
igual(array_values(array_diff($claves, ['users'])), $claves_de($inc), 'test_duplicar_copia_todo: claves de included');
$miembros = array_column($inc['cardMemberships'] ?? [], 'userId'); sort($miembros);
igual([['3', '6'], ['501']], [$miembros, array_column($inc['cardLabels'] ?? [], 'labelId')], 'test_duplicar_copia_todo: miembros y etiquetas');
igual(true, ($inc['cardLabels'][0]['id'] ?? '600') !== '600' && ($inc['cardMemberships'][0]['id'] ?? '600') !== '600', 'test_duplicar_copia_todo: ids nuevos en etiquetas y miembros');
igual([['Pasos'], ['uno', 'dos'], true], [array_column($inc['taskLists'] ?? [], 'name'), array_column($inc['tasks'] ?? [], 'name'), $inc['tasks'][1]['isCompleted'] ?? null], 'test_duplicar_copia_todo: listas de tareas y tareas');
igual(true, ($inc['taskLists'][0]['id'] ?? '600') !== '600' && ($inc['tasks'][0]['taskListId'] ?? '') === ($inc['taskLists'][0]['id'] ?? 'x'), 'test_duplicar_copia_todo: tareas cuelgan de la lista nueva');
igual([['Datos'], ['Campo'], ['valor']], [array_column($inc['customFieldGroups'] ?? [], 'name'), array_column($inc['customFields'] ?? [], 'name'), array_column($inc['customFieldValues'] ?? [], 'content')], 'test_duplicar_copia_todo: campos personalizados');
igual(true, ($inc['customFieldGroups'][0]['id'] ?? '600') !== '600' && ($inc['customFields'][0]['id'] ?? '600') !== '600'
    && ($inc['customFieldValues'][0]['customFieldGroupId'] ?? '') === ($inc['customFieldGroups'][0]['id'] ?? 'x')
    && ($inc['customFieldValues'][0]['customFieldId'] ?? '') === ($inc['customFields'][0]['id'] ?? 'x'), 'test_duplicar_copia_todo: valores apuntan a los grupos y campos nuevos');
igual(['enlace', 'a.txt'], array_column($inc['attachments'] ?? [], 'name'), 'test_duplicar_copia_todo: adjuntos');
igual('https://ejemplo.com/x', $inc['attachments'][0]['data']['url'] ?? null, 'test_duplicar_copia_todo: adjunto link con su url');
igual($nid, (string)qv('SELECT id FROM card WHERE cover_attachment_id = ?', [$inc['attachments'][1]['id'] ?? '0']), 'test_duplicar_copia_todo: la portada apunta al adjunto nuevo');
igual(1, $cuenta('card_subscription', 'card_id = ? AND user_id = 3', [$nid]), 'test_duplicar: suscribe al creador (subscribe_to_own_cards)');
igual([1, 1], [$cuenta('action', "type = 'createCard' AND card_id = ?", [$nid]), $cambios('cardCreate') - $antesCreate], 'test_duplicar_copia_todo: registra createCard y emite cardCreate');
igual([1, 1], [$cuenta('card', 'id = 200'), $cuenta('card_membership', 'card_id = 200 AND user_id = 6')], 'test_duplicar: no toca al original');

// archivo compartido
igual(2, (int)qv('SELECT references_total FROM uploaded_file WHERE id = ?', [$uf]), 'test_duplicar_archivo_comparte_upload: references_total = 2');
$dataNueva = json_decode((string)qv("SELECT data FROM attachment WHERE card_id = ? AND type = 'file'", [$nid]), true);
igual($uf, $dataNueva['uploadedFileId'] ?? null, 'test_duplicar_archivo_comparte_upload: mismo uploaded_file');

// nombre dado, a otra lista (cerrada) y a una lista sin fin
$r = fx_llamar('POST', '/api/cards/200/duplicate', 3, ['position' => 65536, 'name' => 'Mi copia', 'listId' => '2']);
igual(['Mi copia', '2', true], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['listId'] ?? null, $r->cuerpo['item']['isClosed'] ?? null], 'test_duplicar_a_lista_cerrada: cierra la copia');
$r = fx_llamar('POST', '/api/cards/200/duplicate', 3, ['listId' => '3']);
igual([200, true, '3'], [$r->status, array_key_exists('position', $r->cuerpo['item'] ?? []) && $r->cuerpo['item']['position'] === null, $r->cuerpo['item']['listId'] ?? null], 'test_duplicar_a_archivo: sin posición');

// errores
igual([422, 'Position must be present'], [($r = fx_llamar('POST', '/api/cards/200/duplicate', 3, []))->status, $r->cuerpo['message'] ?? null], 'test_duplicar_sin_posicion_422');
igual([422, 'List must be present'], [($r = fx_llamar('POST', '/api/cards/200/duplicate', 3, ['boardId' => '2', 'position' => 1]))->status, $r->cuerpo['message'] ?? null], 'test_duplicar_otro_board_sin_lista_422');
igual(403, fx_llamar('POST', '/api/cards/200/duplicate', 4, ['position' => 1])->status, 'test_duplicar_viewer_403');
igual([404, 'Card not found'], [($r = fx_llamar('POST', '/api/cards/200/duplicate', 5, ['position' => 1]))->status, $r->cuerpo['message'] ?? null], 'test_duplicar_ajeno_404');
igual([404, 'List not found'], [($r = fx_llamar('POST', '/api/cards/200/duplicate', 2, ['position' => 1]))->status, $r->cuerpo['message'] ?? null], 'test_duplicar_manager_sin_membresia_404');
igual([404, 'Board not found'], [($r = fx_llamar('POST', '/api/cards/200/duplicate', 6, ['boardId' => '2', 'listId' => '20', 'position' => 1]))->status, $r->cuerpo['message'] ?? null], 'test_duplicar_board_destino_ajeno_404');
igual([404, 'List not found'], [($r = fx_llamar('POST', '/api/cards/200/duplicate', 3, ['listId' => '20', 'position' => 1]))->status, $r->cuerpo['message'] ?? null], 'test_duplicar_lista_de_otro_board_404');

// a otro board: etiquetas por nombre, sin miembros ajenos, tareas sin asignar a no miembros
$r = fx_llamar('POST', '/api/cards/200/duplicate', 3, ['boardId' => '2', 'listId' => '20', 'position' => 65536]);
igual(200, $r->status, 'test_duplicar_a_otro_board: 200');
$inc = $r->cuerpo['included'] ?? [];
igual(['2', '20', null], [$r->cuerpo['item']['boardId'] ?? null, $r->cuerpo['item']['listId'] ?? null, $r->cuerpo['item']['prevListId'] ?? null], 'test_duplicar_a_otro_board: board y lista');
igual(['3'], array_column($inc['cardMemberships'] ?? [], 'userId'), 'test_duplicar_a_otro_board: solo los miembros del board destino');
igual(1, $cuenta('label', "board_id = 2 AND name = 'Urgente' AND color = 'berry-red'"), 'test_duplicar_a_otro_board: crea la etiqueta en el destino');
igual(true, count($inc['cardLabels'] ?? []) === 1 && ($inc['cardLabels'][0]['labelId'] ?? '501') !== '501', 'test_duplicar_a_otro_board: la etiqueta es la del destino');
igual(['3', null], array_map(fn($t) => $t['assigneeUserId'], $inc['tasks'] ?? []), 'test_duplicar_a_otro_board: asignado ajeno queda sin asignar');
igual(['Datos'], array_column($inc['customFieldGroups'] ?? [], 'name'), 'test_duplicar_a_otro_board: los campos de la tarjeta se copian');

// ---- POST /api/cards/:id/read-notifications ----
fx_card(300, 1, 1, 'Notif', 196608);
fx_card(301, 1, 1, 'Otra notif', 262144);
foreach ([[1, 3, 300, 0], [2, 3, 300, 0], [3, 6, 300, 0], [4, 3, 301, 0], [5, 3, 300, 1]] as [$id, $uid, $cid, $leida]) {
    fx_insertar('notification', ['id' => $id, 'user_id' => $uid, 'creator_user_id' => 6, 'board_id' => 1, 'card_id' => $cid,
        'type' => 'moveCard', 'data' => '{}', 'is_read' => $leida, 'created_at' => $fecha]);
}
$r = fx_llamar('POST', '/api/cards/300/read-notifications', 3);
igual(200, $r->status, 'test_read_notifications: 200');
igual('300', $r->cuerpo['item']['id'] ?? null, 'test_read_notifications: item = la tarjeta');
$notifs = array_column($r->cuerpo['included']['notifications'] ?? [], 'id'); sort($notifs);
igual(['1', '2'], $notifs, 'test_read_notifications: devuelve las que marcó');
igual([true, true], [($r->cuerpo['included']['notifications'][0]['isRead'] ?? null), ($r->cuerpo['included']['notifications'][1]['isRead'] ?? null)], 'test_read_notifications: isRead true en la respuesta');
igual([1, 1, 0, 0, 1], array_map(fn($id) => (int)qv('SELECT is_read FROM notification WHERE id = ?', [$id]), [1, 2, 3, 4, 5]), 'test_read_notifications: is_read = 1 solo en las mías de esa tarjeta');
igual(2, (int)qv("SELECT COUNT(*) FROM cambio WHERE evento = 'notificationUpdate' AND user_id = 3"), 'test_read_notifications: emite notificationUpdate por notificación');
igual([], fx_llamar('POST', '/api/cards/300/read-notifications', 3)->cuerpo['included']['notifications'] ?? null, 'test_read_notifications: la segunda vez no hay nada');
igual(200, fx_llamar('POST', '/api/cards/300/read-notifications', 4)->status, 'test_read_notifications: el viewer puede');
igual(200, fx_llamar('POST', '/api/cards/300/read-notifications', 2)->status, 'test_read_notifications: el manager puede');
igual([404, 'Card not found'], [($r = fx_llamar('POST', '/api/cards/300/read-notifications', 5))->status, $r->cuerpo['message'] ?? null], 'test_read_notifications_ajeno_404');

// ---- DELETE /api/cards/:cardId/card-memberships/userId::userId ----
$antesNotifs = $cuenta('notification');
igual([404, 'User not card member'], [($r = fx_llamar('DELETE', '/api/cards/200/card-memberships/userId:5', 3))->status, $r->cuerpo['message'] ?? null], 'test_sacar_miembro_no_miembro_404');
igual(403, fx_llamar('DELETE', '/api/cards/200/card-memberships/userId:6', 4)->status, 'test_sacar_miembro_viewer_403');
igual([404, 'Card not found'], [($r = fx_llamar('DELETE', '/api/cards/200/card-memberships/userId:6', 5))->status, $r->cuerpo['message'] ?? null], 'test_sacar_miembro_ajeno_404');
igual(404, fx_llamar('DELETE', '/api/cards/200/card-memberships/userId:6', 2)->status, 'test_sacar_miembro_manager_sin_membresia_404');
$r = fx_llamar('DELETE', '/api/cards/200/card-memberships/userId:6', 3);
igual(200, $r->status, 'test_sacar_miembro: 200');
igual(['601', '200', '6'], [$r->cuerpo['item']['id'] ?? null, $r->cuerpo['item']['cardId'] ?? null, $r->cuerpo['item']['userId'] ?? null], 'test_sacar_miembro: item = la membresía');
igual(0, $cuenta('card_membership', 'card_id = 200 AND user_id = 6'), 'test_sacar_miembro: la borra');
igual(0, $cuenta('card_subscription', 'card_id = 200 AND user_id = 6'), 'test_sacar_miembro: quita la suscripción no permanente');
igual(1, $cuenta('card_subscription', 'card_id = 200 AND user_id = 3'), 'test_sacar_miembro: no toca otras suscripciones');
igual(1, $cuenta('action', "type = 'removeMemberFromCard' AND card_id = 200"), 'test_sacar_miembro_registra_accion');
$a = json_decode((string)qv("SELECT data FROM action WHERE type = 'removeMemberFromCard'"), true);
igual([['id' => '6', 'name' => 'Usuario 6'], ['name' => 'Orig']], [$a['user'] ?? null, $a['card'] ?? null], 'test_sacar_miembro_registra_accion: data');
igual([$antesNotifs, 1], [$cuenta('notification'), $cambios('cardMembershipDelete')], 'test_sacar_miembro: no notifica y emite cardMembershipDelete');
igual(404, fx_llamar('DELETE', '/api/cards/200/card-memberships/userId:6', 3)->status, 'test_sacar_miembro: la segunda vez 404');

// ---- DELETE /api/cards/:id ----
// Dos tarjetas con el mismo archivo (references_total = 2)
$uf2 = crear_uploaded_file('attachment', 'text/plain', 5);
fx_card(400, 1, 1, 'Del A', 327680); fx_card(401, 1, 1, 'Del B', 393216);
foreach ([[700, 400], [701, 401]] as [$aid, $cid]) {
    fx_insertar('attachment', ['id' => $aid, 'card_id' => $cid, 'creator_user_id' => 3, 'type' => 'file', 'name' => 'b.txt',
        'data' => json_encode(['uploadedFileId' => $uf2, 'filename' => 'b.txt', 'mimeType' => 'text/plain', 'sizeInBytes' => 5, 'image' => null]), 'created_at' => $fecha]);
}
q('UPDATE uploaded_file SET references_total = 2 WHERE id = ?', [$uf2]);
fx_insertar('comment', ['id' => 700, 'card_id' => 400, 'user_id' => 3, 'text' => 'hola', 'created_at' => $fecha]);
igual(403, fx_llamar('DELETE', '/api/cards/400', 4)->status, 'test_borrar_tarjeta_viewer_403');
igual([404, 'Card not found'], [($r = fx_llamar('DELETE', '/api/cards/400', 5))->status, $r->cuerpo['message'] ?? null], 'test_borrar_tarjeta_ajeno_404');
igual(404, fx_llamar('DELETE', '/api/cards/400', 2)->status, 'test_borrar_tarjeta_manager_sin_membresia_404');
igual(404, fx_llamar('DELETE', '/api/cards/999', 3)->status, 'test_borrar_tarjeta_inexistente_404');
$r = fx_llamar('DELETE', '/api/cards/400', 3);
igual([200, '400'], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_borrar_tarjeta: 200 y item');
igual([0, 0, 0], [$cuenta('card', 'id = 400'), $cuenta('attachment', 'card_id = 400'), $cuenta('comment', 'card_id = 400')], 'test_borrar_tarjeta: borra la tarjeta y lo suyo');
igual(1, $cambios('cardDelete'), 'test_borrar_tarjeta: emite cardDelete');
igual(1, (int)qv('SELECT references_total FROM uploaded_file WHERE id = ?', [$uf2]), 'test_borrar_tarjeta_suelta_archivos: references_total baja a 1');
igual(200, fx_llamar('DELETE', '/api/cards/401', 3)->status, 'test_borrar_tarjeta: la otra');
igual(0, $cuenta('uploaded_file', 'id = ?', [$uf2]), 'test_borrar_tarjeta_suelta_archivos: sin referencias se borra la fila');
igual(1, $cuenta('uploaded_file', 'id = ?', [$uf]), 'test_borrar_tarjeta: no toca archivos de otras tarjetas');
unset($GLOBALS['_config_app']);
