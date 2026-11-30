<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/api/cambios.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Registro de cambios para el refresco cada 4 s: GET /api/boards/:id/changes y GET /api/changes.
// ============================================================

/** Base: usuario 1 editor de los boards 1 y 2 (proyecto 1); usuario 2 sin acceso; usuario 3 manager del proyecto 2. */
function ca_base(): void {
    foreach (['notification', 'action', 'card_subscription', 'board_subscription', 'card_membership', 'card', 'list',
              'board_membership', 'board', 'project_manager', 'project', 'user_account', 'cambio', 'webhook_envio',
              'correo_cola', 'servicio_envio'] as $t) {
        q("DELETE FROM `$t`");
    }
    q('ALTER TABLE cambio AUTO_INCREMENT = 1');
    fx_usuario(1); fx_usuario(2); fx_usuario(3);
    fx_proyecto(1); fx_proyecto(2, 'Otro', 1);
    fx_manager(1, 2, 3);
    fx_board(1, 1); fx_board(2, 1, 'Board 2', 131072); fx_board(3, 2, 'Board 3');
    fx_membresia(1, 1, 1, 1); fx_membresia(2, 2, 1, 1);
    fx_lista(10, 1, 'active'); fx_lista(20, 2, 'active');
    fx_card(1, 1, 10, 'Tarjeta', 65536, 1);
}

/** Inserta una fila de cambio con id explícito; $hace = segundos atrás de `creado`. */
function ca_cambio(int $id, ?int $board, ?int $proyecto, ?int $usuario, string $evento = 'cardUpdate', int $hace = 2): void {
    q('INSERT INTO cambio (id, board_id, project_id, user_id, evento, datos, creado)
       VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(3) - INTERVAL ? SECOND)',
        [$id, $board, $proyecto, $usuario, $evento, json_encode(['item' => ['id' => (string)$id]]), $hace]);
}

/** Llama y devuelve [status, cuerpo como lo vería el cliente (vuelta por JSON)]. */
function ca_get(string $path, int $usuario): array {
    $r = fx_llamar('GET', $path, $usuario);
    return [$r->status, json_decode(json_encode($r->cuerpo), true)];
}

// --- test_cambios_sin_since ---
ca_base();
ca_cambio(1, 1, null, null); ca_cambio(2, 3, null, null); ca_cambio(3, 1, null, null);
[$st, $c] = ca_get('/api/boards/1/changes', 1);
igual(200, $st, 'test_cambios_sin_since: 200');
igual(['items' => [], 'cursor' => '3', 'resync' => false], $c, 'test_cambios_sin_since: items vacíos y cursor = MAX(id) como texto');
ca_cambio(4, 1, null, null, 'cardUpdate', 0);
[, $c] = ca_get('/api/boards/1/changes', 1);
igual('3', $c['cursor'], 'test_cambios_sin_since: el MAX no cuenta filas del último segundo');
ca_base();
[, $c] = ca_get('/api/boards/1/changes', 1);
igual('0', $c['cursor'], 'test_cambios_sin_since: tabla vacía da cursor "0"');

// --- test_cambios_desde_cursor ---
ca_base();
ca_cambio(1, 1, null, null, 'cardCreate'); ca_cambio(2, 3, null, null); ca_cambio(3, 1, null, null, 'cardUpdate');
ca_cambio(4, null, null, 2); ca_cambio(5, 1, null, null, 'cardDelete');
[$st, $c] = ca_get('/api/boards/1/changes?since=1', 1);
igual(200, $st, 'test_cambios_desde_cursor: 200');
igual([['id' => '3', 'event' => 'cardUpdate', 'data' => ['item' => ['id' => '3']]],
       ['id' => '5', 'event' => 'cardDelete', 'data' => ['item' => ['id' => '5']]]], $c['items'],
    'test_cambios_desde_cursor: vuelven 2, en orden, solo del board (ni el board 3 ni el usuario 2)');
igual(['5', false], [$c['cursor'], $c['resync']], 'test_cambios_desde_cursor: cursor = id del último');
[, $c] = ca_get('/api/boards/1/changes?since=5', 1);
igual(['items' => [], 'cursor' => '5', 'resync' => false], $c, 'test_cambios_desde_cursor: sin novedades devuelve el mismo since');
[$st, $c] = ca_get('/api/boards/1/changes?since=abc', 1);
igual([400, 'E_MISSING_OR_INVALID_PARAMS'], [$st, $c['code']], 'test_cambios_desde_cursor: since inválido da 400');
[$st, $c] = ca_get('/api/changes?since=-1', 1);
igual([400, 'E_MISSING_OR_INVALID_PARAMS'], [$st, $c['code']], 'test_cambios_desde_cursor: since negativo en /api/changes da 400');
q("UPDATE cambio SET datos = '{\"item\":{\"id\":\"5\",\"data\":{}},\"included\":{\"users\":[]}}' WHERE id = 5");
$r = fx_llamar('GET', '/api/boards/1/changes?since=4', 1);
igual('{"id":"5","data":{}}', json_encode($r->cuerpo['items'][0]['data']->item), 'test_cambios_desde_cursor: un objeto vacío sale como {}');

// --- test_cambios_espera_un_segundo ---
ca_base();
ca_cambio(1, 1, null, null); ca_cambio(2, 1, null, null, 'cardUpdate', 0);
[, $c] = ca_get('/api/boards/1/changes?since=0', 1);
igual([['1'], '1'], [array_column($c['items'], 'id'), $c['cursor']], 'test_cambios_espera_un_segundo: el cambio de ahora no sale todavía');

// --- test_cambios_ajeno_404 ---
ca_base();
[$st, $c] = ca_get('/api/boards/1/changes?since=0', 2);
igual([404, ['code' => 'E_NOT_FOUND', 'message' => 'Board not found']], [$st, $c], 'test_cambios_ajeno_404: sin acceso, 404 Board not found');
[$st, $c] = ca_get('/api/boards/999/changes', 1);
igual([404, 'Board not found'], [$st, $c['message']], 'test_cambios_ajeno_404: board inexistente, 404');
$r = fx_llamar('GET', '/api/boards/1/changes', null);
igual(401, $r->status, 'test_cambios_ajeno_404: sin credenciales, 401');

// --- test_cambios_mover_entre_boards (Review Focus 2) ---
ca_base();
$r = fx_llamar('PATCH', '/api/cards/1', 1, ['boardId' => '2', 'listId' => '20', 'position' => 65536]);
igual(200, $r->status, 'test_cambios_mover_entre_boards: PATCH 200');
q('UPDATE cambio SET creado = creado - INTERVAL 2 SECOND');
[, $viejo] = ca_get('/api/boards/1/changes?since=0', 1);
[, $nuevo] = ca_get('/api/boards/2/changes?since=0', 1);
$upd = fn($c) => array_values(array_filter($c['items'], fn($i) => $i['event'] === 'cardUpdate'));
// La Task 2 (ronda de revisión) fijó que el board viejo recibe {item: {id, boardId: null}}, como el socket de Planka.
igual([['id' => '1', 'boardId' => null]], array_column(array_column($upd($viejo), 'data'), 'item'),
    'test_cambios_mover_entre_boards: el board viejo recibe cardUpdate {id, boardId: null}');
$it = array_column(array_column($upd($nuevo), 'data'), 'item');
igual([['1', '2', '20']], array_map(fn($i) => [$i['id'], $i['boardId'], $i['listId']], $it),
    'test_cambios_mover_entre_boards: el board nuevo recibe cardUpdate con boardId = nuevo');

// --- test_cambios_resync ---
ca_base();
ca_cambio(50, 1, null, null); ca_cambio(51, 1, null, null);
[, $c] = ca_get('/api/boards/1/changes?since=1', 1);
igual(['items' => [], 'cursor' => '51', 'resync' => true], $c, 'test_cambios_resync: since purgado da resync con cursor = MAX(id)');
[, $c] = ca_get('/api/boards/1/changes?since=49', 1);
igual([['50', '51'], false], [array_column($c['items'], 'id'), $c['resync']], 'test_cambios_resync: since = más viejo - 1 no es resync');
ca_base();
[, $c] = ca_get('/api/boards/1/changes?since=0', 1);
igual(['items' => [], 'cursor' => '0', 'resync' => false], $c, 'test_cambios_resync: tabla vacía no es resync');
ca_base();
$valores = [];
for ($i = 1; $i <= 501; $i++) { array_push($valores, $i, 1, 'cardUpdate', '{"item":{}}'); }
q('INSERT INTO cambio (id, board_id, evento, datos, creado) VALUES '
    . implode(',', array_fill(0, 501, '(?, ?, ?, ?, UTC_TIMESTAMP(3) - INTERVAL 2 SECOND)')), $valores);
[, $c] = ca_get('/api/boards/1/changes?since=0', 1);
igual(['items' => [], 'cursor' => '501', 'resync' => true], $c, 'test_cambios_resync: más de 500 pendientes da resync');
q('DELETE FROM cambio WHERE id = 501');
[, $c] = ca_get('/api/boards/1/changes?since=0', 1);
igual([500, '500', false], [count($c['items']), $c['cursor'], $c['resync']], 'test_cambios_resync: 500 justos se entregan');

// --- test_cambios_notificacion_en_feed ---
ca_base();
fx_insertar('card_subscription', ['id' => 901, 'card_id' => 1, 'user_id' => 1, 'is_permanent' => 0]);
fx_usuario(4); fx_membresia(4, 1, 1, 4);
fx_lista(11, 1, 'active', 131072);
igual(200, fx_llamar('PATCH', '/api/cards/1', 4, ['listId' => '11', 'position' => 65536])->status,
    'test_cambios_notificacion_en_feed: otro usuario mueve la tarjeta');
q('UPDATE cambio SET creado = creado - INTERVAL 2 SECOND');
$notif = fn($c) => array_values(array_filter($c['items'], fn($i) => $i['event'] === 'notificationCreate'));
[, $c] = ca_get('/api/boards/1/changes?since=0', 1);
igual(1, count($notif($c)), 'test_cambios_notificacion_en_feed: aparece en /api/boards/1/changes');
[, $c] = ca_get('/api/boards/2/changes?since=0', 1);
igual(1, count($notif($c)), 'test_cambios_notificacion_en_feed: también en el feed de otro board (va por user_id)');
[, $c] = ca_get('/api/changes?since=0', 1);
igual(1, count($notif($c)), 'test_cambios_notificacion_en_feed: aparece en /api/changes');
ok(!in_array('cardUpdate', array_column($c['items'], 'event'), true), 'test_cambios_notificacion_en_feed: /api/changes no trae lo de los boards');
[, $c] = ca_get('/api/changes?since=0', 4);
igual([], $notif($c), 'test_cambios_notificacion_en_feed: el que movió no la recibe');

// --- test_cambios_globales (GET /api/changes) ---
ca_base();
ca_cambio(1, null, 1, null, 'projectUpdate');    // proyecto 1: lo ve el 1 (miembro de un board)
ca_cambio(2, null, 2, null, 'projectUpdate');    // proyecto 2: lo ve el 3 (manager)
ca_cambio(3, null, null, 2, 'projectDelete');    // aviso directo al usuario 2
ca_cambio(4, 1, null, null, 'cardUpdate');       // de un board: no va en /api/changes
[, $c] = ca_get('/api/changes?since=0', 1);
igual([['1'], '1'], [array_column($c['items'], 'id'), $c['cursor']], 'test_cambios_globales: el miembro ve su proyecto');
[, $c] = ca_get('/api/changes?since=0', 3);
igual(['2'], array_column($c['items'], 'id'), 'test_cambios_globales: el manager ve su proyecto');
[, $c] = ca_get('/api/changes?since=0', 2);
igual(['3'], array_column($c['items'], 'id'), 'test_cambios_globales: el usuario ve lo que le llega directo');
q("UPDATE user_account SET role = 'admin' WHERE id = 2");
[, $c] = ca_get('/api/changes?since=0', 2);
igual(['1', '3'], array_column($c['items'], 'id'), 'test_cambios_globales: un admin ve los proyectos compartidos (sin dueño)');
[, $c] = ca_get('/api/changes', 2);
igual(['items' => [], 'cursor' => '4', 'resync' => false], $c, 'test_cambios_globales: sin since da el cursor');
[, $c] = ca_get('/api/changes?since=4', 2);
igual(['items' => [], 'cursor' => '4', 'resync' => false], $c, 'test_cambios_globales: sin novedades');

// --- purgar_cambios ---
ca_base();
ca_cambio(1, 1, null, null, 'cardUpdate', 8 * 86400); ca_cambio(2, 1, null, null, 'cardUpdate', 6 * 86400);
igual(1, purgar_cambios(), 'purgar_cambios: borra las filas de más de 7 días');
igual(['2'], array_map('strval', q('SELECT id FROM cambio')->fetchAll(PDO::FETCH_COLUMN)), 'purgar_cambios: quedan las recientes');

// --- test_cambios_board_hermano: los eventos de un board no llegan a los miembros de otro board del proyecto ---
ca_base();
fx_usuario(4); fx_usuario(5, 'projectOwner'); fx_usuario(6); fx_usuario(7, 'admin');
fx_manager(2, 1, 5);
fx_membresia(4, 1, 1, 4);   // el 4 solo ve el board 1
$asentar = fn() => q('UPDATE cambio SET creado = creado - INTERVAL 2 SECOND');
$r = fx_llamar('PATCH', '/api/boards/2', 5, ['name' => 'Board 2 renombrado']);
igual(200, $r->status, 'test_cambios_board_hermano: el manager renombra el board 2');
$r = fx_llamar('POST', '/api/projects/1/boards', 5, ['position' => 1, 'name' => 'Board nuevo']);
igual(200, $r->status, 'test_cambios_board_hermano: el manager crea un board');
$nuevoBoard = (string)$r->cuerpo['item']['id'];
$r = fx_llamar('POST', '/api/boards/2/board-memberships', 5, ['userId' => '6', 'role' => 'editor']);
igual(200, $r->status, 'test_cambios_board_hermano: el manager suma al 6 al board 2');
$r = fx_llamar('DELETE', "/api/boards/$nuevoBoard", 5);
igual(200, $r->status, 'test_cambios_board_hermano: el manager borra el board nuevo');
$asentar();
[, $c] = ca_get('/api/changes?since=0', 4);
igual([], array_column($c['items'], 'event'), 'test_cambios_board_hermano: el miembro del board 1 no recibe nada de los boards 2 y nuevo');
[, $c] = ca_get('/api/boards/1/changes?since=0', 4);
igual([], array_column($c['items'], 'event'), 'test_cambios_board_hermano: tampoco por el feed del board 1');
[, $c] = ca_get('/api/changes?since=0', 1);
ok(in_array('boardUpdate', array_column($c['items'], 'event'), true) && !in_array('boardCreate', array_column($c['items'], 'event'), true),
    'test_cambios_board_hermano: el miembro del board 2 recibe su boardUpdate y no el boardCreate ajeno');
[, $c] = ca_get('/api/changes?since=0', 6);
igual(['boardMembershipCreate'], array_column($c['items'], 'event'), 'test_cambios_board_hermano: el usuario agregado recibe su boardMembershipCreate');
[, $c] = ca_get('/api/changes?since=0', 7);
$deBoard = array_values(array_unique(array_intersect(array_column($c['items'], 'event'), ['boardCreate', 'boardUpdate', 'boardDelete'])));
sort($deBoard);
igual(['boardCreate', 'boardDelete', 'boardUpdate'], $deBoard, 'test_cambios_board_hermano: el admin ve los eventos de board de un proyecto compartido');
[, $c] = ca_get('/api/changes?since=0', 5);
igual(4, count(array_intersect(['boardCreate', 'boardUpdate', 'boardDelete', 'boardMembershipCreate'], array_column($c['items'], 'event'))),
    'test_cambios_board_hermano: el manager recibe los cuatro eventos');

// --- test_cambios_sin_datos_privados: el feed de un no admin nunca trae el email (ni la apiKeyPrefix) de otro usuario ---
ca_base();
fx_usuario(4); fx_usuario(5, 'projectOwner'); fx_usuario(6); fx_usuario(7, 'admin');
fx_manager(2, 1, 5);
fx_membresia(4, 1, 1, 4);
q('DELETE FROM webhook');
fx_insertar('webhook', ['id' => 500, 'name' => 'oyente', 'url' => 'https://o.example/h', 'created_at' => '2026-01-01 10:00:00.000']);
$r = fx_llamar('POST', '/api/boards/1/board-memberships', 5, ['userId' => '6', 'role' => 'viewer']);
igual(200, $r->status, 'test_cambios_sin_datos_privados: se suma al 6 al board 1');
$r = fx_llamar('PATCH', '/api/users/6', 7, ['name' => 'Seis']);
igual(200, $r->status, 'test_cambios_sin_datos_privados: el admin renombra al 6');
$asentar();
$todo = function (int $u, string $path) { [, $c] = ca_get($path, $u); return json_encode($c['items']); };
foreach ([[4, '/api/boards/1/changes?since=0'], [4, '/api/changes?since=0'], [1, '/api/boards/1/changes?since=0'], [5, '/api/changes?since=0']] as [$u, $p]) {
    $j = $todo($u, $p);
    ok(!str_contains($j, 'u6@x.com') && !str_contains($j, '"email"') && !str_contains($j, 'apiKeyPrefix'),
        "test_cambios_sin_datos_privados: usuario $u en $p no ve email ni apiKeyPrefix");
}
ok(str_contains($todo(4, '/api/boards/1/changes?since=0'), 'boardMembershipCreate'), 'test_cambios_sin_datos_privados: el miembro sí recibe el boardMembershipCreate');
ok(str_contains($todo(6, '/api/changes?since=0'), 'u6@x.com'), 'test_cambios_sin_datos_privados: el propio usuario ve su email');
ok(str_contains($todo(7, '/api/changes?since=0'), 'u6@x.com'), 'test_cambios_sin_datos_privados: un admin ve el email');
ok(str_contains((string)qv("SELECT cuerpo FROM webhook_envio WHERE cuerpo LIKE '%boardMembershipCreate%'"), 'u6@x.com'),
    'test_cambios_sin_datos_privados: el webhook sigue con la forma completa (con email)');
q('DELETE FROM webhook');
