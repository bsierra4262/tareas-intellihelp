<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/contrato.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Rutas de escritura que usa ITHOS: proyectos, boards, listas, tarjetas, membresías
//  y el registro de actividad (action). Primero el flujo completo de la grabación
//  (pasos 02 a 16c) y después las reglas de cada ruta una por una.
// ============================================================

$fx_fecha = '2026-01-01 10:00:00.000';
fx_usuario(1, 'admin', ['is_sso_user' => 1]);                    // "ITHOS": admin
fx_usuario(2, 'boardUser');
fx_usuario(3, 'projectOwner');
fx_usuario(4, 'boardUser');
fx_usuario(5, 'boardUser');
fx_usuario(6, 'boardUser', ['is_deactivated' => 1]);
fx_usuario(7, 'admin');                                          // admin que no maneja nada

/** Compara status y forma contra una grabación (se saltea sola si no están las grabaciones). */
$vsContrato = function (string $paso, RespuestaApi $r, string $nombre): void {
    $g = contrato($paso);
    if ($g === null) { return; }
    igual($g['status'], $r->status, "$nombre: status igual al de la grabación $paso");
    $nc = [];
    igual([], comparar_forma($g['response'], $r->cuerpo, '$', $nc), "$nombre: forma igual a la grabación $paso");
    foreach ($nc as $m) { echo "  [NO COMPARADO] $paso $m\n"; }
};
/** Cuenta filas con un WHERE simple. */
/** Campo de un item, 'AUSENTE' si la clave no está (a diferencia de ?? no confunde null con ausente). */
$campo = fn(array $a, string $k) => array_key_exists($k, $a) ? $a[$k] : 'AUSENTE';
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);

// === Flujo completo de ITHOS (pasos 02 a 16c) ===
$r = fx_llamar('POST', '/api/projects', 1, ['name' => 'ZZ-CONTRATO', 'type' => 'private']);
$vsContrato('02', $r, 'POST project');
$proy = $r->cuerpo['item']['id'];
$mgr = $r->cuerpo['included']['projectManagers'][0]['id'];
igual($mgr, $r->cuerpo['item']['ownerProjectManagerId'], 'POST project privado: el creador queda de dueño');
igual('1', $r->cuerpo['included']['projectManagers'][0]['userId'], 'POST project: el creador es project_manager');

$r = fx_llamar('POST', "/api/projects/$proy/boards", 1, ['name' => 'Contrato', 'position' => 65536]);
$vsContrato('03', $r, 'POST board');
$b1 = $r->cuerpo['item']['id'];
igual('1', $r->cuerpo['included']['boardMemberships'][0]['userId'], 'POST board: el creador queda de miembro');
igual(['archive', 'trash'], array_column(q('SELECT type FROM list WHERE board_id = ? ORDER BY type', [$b1])->fetchAll(), 'type'),
    'POST board: crea las listas archive y trash');
igual(0, $cuenta('list', 'board_id = ? AND position IS NOT NULL', [$b1]), 'POST board: archive y trash sin posición');

$r = fx_llamar('POST', "/api/boards/$b1/lists", 1, ['type' => 'active', 'name' => 'Por hacer', 'position' => 65536]);
$vsContrato('05a', $r, 'POST list');
$l1 = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/boards/$b1/lists", 1, ['type' => 'active', 'name' => 'Haciendo', 'position' => 131072, 'color' => 'berry-red']);
$vsContrato('05b', $r, 'POST list con color');
igual('berry-red', $r->cuerpo['item']['color'], 'POST list: guarda el color (Planka lo ignora; ITHOS lo manda al crear las semanas)');
$r2 = fx_llamar('POST', "/api/boards/$b1/lists", 1, ['type' => 'active', 'name' => 'X', 'position' => 1, 'color' => 'no-existe']);
igual(400, $r2->status, 'POST list: color fuera de la paleta -> 400');
$l2 = $r->cuerpo['item']['id'];

$r = fx_llamar('PATCH', "/api/lists/$l1", 1, ['name' => 'Por hacer (renombrada)']);
$vsContrato('06', $r, 'PATCH list');
igual('Por hacer (renombrada)', $r->cuerpo['item']['name'], 'PATCH list: renombra');
ok($r->cuerpo['item']['updatedAt'] !== null, 'PATCH list: setea updatedAt');

$r = fx_llamar('POST', "/api/boards/$b1/board-memberships", 1, ['userId' => '1', 'role' => 'editor']);
$vsContrato('07', $r, 'POST board-membership repetida');
igual([409, ['code' => 'E_CONFLICT', 'message' => 'User already board member']], [$r->status, $r->cuerpo], 'board-membership repetida: 409');

$r = fx_llamar('POST', "/api/projects/$proy/project-managers", 1, ['userId' => '1']);
$vsContrato('08', $r, 'POST project-manager en proyecto privado');
igual([403, ['code' => 'E_FORBIDDEN', 'message' => 'Not enough rights']], [$r->status, $r->cuerpo], 'project-manager en privado: 403');

$r = fx_llamar('POST', "/api/lists/$l1/cards", 1, ['type' => 'project', 'name' => 'Tarjeta de contrato', 'description' => 'Descripcion de prueba', 'position' => 65536]);
$vsContrato('09', $r, 'POST card');
$c1 = $r->cuerpo['item']['id'];
igual(1, $cuenta('action', "card_id = ? AND type = 'createCard'", [$c1]), 'POST card: registra la action createCard');

$r = fx_llamar('PATCH', "/api/cards/$c1", 1, ['listId' => $l2, 'position' => 65536]);
$vsContrato('10', $r, 'PATCH card a otra lista');
igual($l2, $r->cuerpo['item']['listId'], 'PATCH card: queda en la lista nueva');

$r = fx_llamar('POST', "/api/projects/$proy/boards", 1, ['name' => 'Contrato 2', 'position' => 131072]);
$vsContrato('11a', $r, 'POST 2do board');
$b2 = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/boards/$b2/lists", 1, ['type' => 'active', 'name' => 'Destino', 'position' => 65536]);
$vsContrato('11a2', $r, 'POST list en el 2do board');
$l3 = $r->cuerpo['item']['id'];
$r = fx_llamar('PATCH', "/api/cards/$c1", 1, ['boardId' => $b2, 'listId' => $l3, 'position' => 65536]);
$vsContrato('11b', $r, 'PATCH card a otro board');
igual([$b2, $l3, $c1], [$r->cuerpo['item']['boardId'], $r->cuerpo['item']['listId'], $r->cuerpo['item']['id']], 'PATCH card a otro board: mismo id, board y lista nuevos');

$r = fx_llamar('POST', "/api/cards/$c1/card-memberships", 1, ['userId' => '1']);
$vsContrato('12', $r, 'POST card-membership');
$r = fx_llamar('POST', "/api/cards/$c1/card-memberships", 1, ['userId' => '1']);
$vsContrato('13', $r, 'POST card-membership repetida');
igual([409, ['code' => 'E_CONFLICT', 'message' => 'User already card member']], [$r->status, $r->cuerpo], 'card-membership repetida: 409 como el contrato 13');

$r = fx_llamar('DELETE', "/api/projects/$proy", 1);
$vsContrato('16a0', $r, 'DELETE project con boards');
igual([422, ['code' => 'E_UNPROCESSABLE_ENTITY', 'message' => 'Must not have boards']], [$r->status, $r->cuerpo], 'DELETE project con boards: 422');
$r = fx_llamar('DELETE', "/api/boards/$b1", 1);
$vsContrato('16a', $r, 'DELETE board 1');
$r = fx_llamar('DELETE', "/api/boards/$b2", 1);
$vsContrato('16b', $r, 'DELETE board 2');
$r = fx_llamar('DELETE', "/api/projects/$proy", 1);
$vsContrato('16c', $r, 'DELETE project');
igual(0, $cuenta('project_manager', 'project_id = ?', [$proy]), 'DELETE project: borra sus project_manager');
igual(0, $cuenta('project', 'id = ?', [$proy]), 'DELETE project: borra el proyecto');

// === Proyectos ===
$r = fx_llamar('POST', '/api/projects', 1, ['name' => 'Compartido', 'type' => 'shared']);
igual(200, $r->status, 'project shared: 200');
igual(null, $r->cuerpo['item']['ownerProjectManagerId'], 'project shared: sin dueño');
$pc = $r->cuerpo['item']['id'];
igual(200, fx_llamar('POST', '/api/projects', 3, ['name' => 'Del owner', 'type' => 'private'])->status, 'project: projectOwner puede crear');
$x = fx_llamar('POST', '/api/projects', 2, ['name' => 'No', 'type' => 'private']);
igual([404, 'E_NOT_FOUND'], [$x->status, $x->cuerpo['code'] ?? null], 'project: boardUser no puede crear (404 como Planka)');
$x = fx_llamar('POST', '/api/projects', 1, ['type' => 'private']);
igual([400, 'E_MISSING_OR_INVALID_PARAMS'], [$x->status, $x->cuerpo['code'] ?? null], 'project: sin name -> 400');
ok(isset($x->cuerpo['problems'], $x->cuerpo['message']), 'project: el 400 trae problems y message');
$x = fx_llamar('POST', '/api/projects', 1, ['name' => 'a', 'type' => 'otro']);
igual(400, $x->status, 'project: type inválido -> 400');
$x = fx_llamar('POST', '/api/projects', 1, ['name' => str_repeat('a', 129), 'type' => 'shared']);
igual(400, $x->status, 'project: name de más de 128 -> 400');
igual(401, fx_llamar('POST', '/api/projects', null, ['name' => 'a', 'type' => 'shared'])->status, 'project: sin credenciales 401');

// === Project managers ===
// $pc es compartido, manejado por 1. Usuarios: 3 projectOwner, 2 boardUser, 6 desactivado.
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 1, ['userId' => '3']);
igual(200, $x->status, 'project-manager: agrega projectOwner a un compartido');
igual([$pc, '3'], [$x->cuerpo['item']['projectId'] ?? null, $x->cuerpo['item']['userId'] ?? null], 'project-manager: item con projectId y userId');
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 1, ['userId' => '3']);
igual([409, 'User already project manager'], [$x->status, $x->cuerpo['message'] ?? null], 'project-manager repetido: 409');
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 1, ['userId' => '2']);
igual([422, 'User must be admin or project owner'], [$x->status, $x->cuerpo['message'] ?? null], 'project-manager: boardUser -> 422');
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 1, ['userId' => '999']);
igual([404, 'User not found'], [$x->status, $x->cuerpo['message'] ?? null], 'project-manager: usuario inexistente -> 404');
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 1, ['userId' => '6']);
igual([404, 'User not found'], [$x->status, $x->cuerpo['message'] ?? null], 'project-manager: usuario desactivado -> 404');
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 3, ['userId' => '7']);
igual(200, $x->status, 'project-manager: un manager puede sumar a otro admin');
$x = fx_llamar('POST', "/api/projects/$pc/project-managers", 2, ['userId' => '1']);
igual([404, 'Project not found'], [$x->status, $x->cuerpo['message'] ?? null], 'project-manager: quien no es manager ni admin -> 404');
$pc2 = fx_llamar('POST', '/api/projects', 3, ['name' => 'Otro compartido', 'type' => 'shared'])->cuerpo['item']['id'];
igual(200, fx_llamar('POST', "/api/projects/$pc2/project-managers", 7, ['userId' => '7'])->status, 'project-manager: un admin que no maneja el proyecto puede sumarse');
$x = fx_llamar('POST', '/api/projects/999999/project-managers', 1, ['userId' => '1']);
igual([404, 'Project not found'], [$x->status, $x->cuerpo['message'] ?? null], 'project-manager: proyecto inexistente -> 404');
$x = fx_llamar('POST', '/api/projects/abc/project-managers', 1, ['userId' => '1']);
igual(400, $x->status, 'project-manager: id de ruta inválido -> 400');

// === DELETE project ===
$x = fx_llamar('DELETE', "/api/projects/$pc", 2);
igual([404, 'Project not found'], [$x->status, $x->cuerpo['message'] ?? null], 'DELETE project: no manager -> 404');
fx_insertar('project_favorite', ['id' => 1, 'project_id' => (int)$pc2, 'user_id' => 1, 'created_at' => $fx_fecha]);
$x = fx_llamar('DELETE', "/api/projects/$pc2", 3);
igual(200, $x->status, 'DELETE project: manager sin boards -> 200');
igual([0, 0], [$cuenta('project_favorite', 'project_id = ?', [$pc2]), $cuenta('project_manager', 'project_id = ?', [$pc2])], 'DELETE project: borra favoritos y managers');
$x = fx_llamar('DELETE', "/api/projects/$pc2", 3);
igual(404, $x->status, 'DELETE project: ya borrado -> 404');

// === Boards: orden por posición y permisos ===
$x = fx_llamar('POST', "/api/projects/$pc/boards", 2, ['name' => 'X', 'position' => 65536]);
igual([404, 'Project not found'], [$x->status, $x->cuerpo['message'] ?? null], 'POST board: no manager -> 404');
$ba = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'A', 'position' => 65536])->cuerpo['item']['id'];
$bb = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'B', 'position' => 65536]);
igual(200, $bb->status, 'POST board en una posición ocupada: 200');
$pos = array_column(q('SELECT id, position FROM board WHERE project_id = ?', [$pc])->fetchAll(), 'position', 'id');
igual(2, count(array_unique($pos)), 'POST board en una posición ocupada: las posiciones quedan distintas');
$x = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'Sin posición']);
igual(400, $x->status, 'POST board: sin position -> 400');
$x = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'Neg', 'position' => -1]);
igual(400, $x->status, 'POST board: position negativa -> 400');
$x = fx_llamar('DELETE', "/api/boards/$ba", 2);
igual([404, 'Board not found'], [$x->status, $x->cuerpo['message'] ?? null], 'DELETE board: no manager -> 404');
igual(404, fx_llamar('DELETE', '/api/boards/999999', 1)->status, 'DELETE board: inexistente -> 404');

// === Listas ===
// Board $ba: usuario 1 (editor, creador). Se suma 2 como viewer y 4 como editor.
fx_insertar('board_membership', ['id' => 9001, 'project_id' => (int)$pc, 'board_id' => (int)$ba, 'user_id' => 2, 'role' => 'viewer', 'can_comment' => 0, 'created_at' => $fx_fecha]);
fx_insertar('board_membership', ['id' => 9002, 'project_id' => (int)$pc, 'board_id' => (int)$ba, 'user_id' => 4, 'role' => 'editor', 'created_at' => $fx_fecha]);
$x = fx_llamar('POST', "/api/boards/$ba/lists", 2, ['type' => 'active', 'name' => 'L', 'position' => 65536]);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'POST list: viewer -> 403');
$x = fx_llamar('POST', "/api/boards/$ba/lists", 5, ['type' => 'active', 'name' => 'L', 'position' => 65536]);
igual([404, 'Board not found'], [$x->status, $x->cuerpo['message'] ?? null], 'POST list: sin membresía -> 404');
$x = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'archive', 'name' => 'L', 'position' => 65536]);
igual(400, $x->status, 'POST list: type archive no se puede crear -> 400');
$x = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'active', 'position' => 65536]);
igual(400, $x->status, 'POST list: sin name -> 400');
$la = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'active', 'name' => 'Hacer', 'position' => 65536])->cuerpo['item']['id'];
$lb = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'active', 'name' => 'Hecho', 'position' => 65536])->cuerpo['item']['id'];
$lc = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'closed', 'name' => 'Cerrada', 'position' => 262144])->cuerpo['item']['id'];
$pos = array_column(q("SELECT id, position FROM list WHERE board_id = ? AND type IN ('active','closed')", [$ba])->fetchAll(), 'position', 'id');
igual(3, count(array_unique($pos)), 'POST list en posición ocupada: posiciones distintas');
$x = fx_llamar('PATCH', "/api/lists/$la", 2, ['name' => 'Nuevo']);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH list: viewer -> 403');
$x = fx_llamar('PATCH', "/api/lists/$la", 5, ['name' => 'Nuevo']);
igual([404, 'List not found'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH list: sin membresía -> 404');
$x = fx_llamar('PATCH', "/api/lists/$la", 1, ['name' => 'Nuevo', 'color' => 'berry-red', 'position' => 1000]);
igual(['Nuevo', 'berry-red', 1000], [$x->cuerpo['item']['name'] ?? null, $x->cuerpo['item']['color'] ?? null, $x->cuerpo['item']['position'] ?? null], 'PATCH list: nombre, color y posición');
$x = fx_llamar('PATCH', "/api/lists/$la", 1, ['color' => 'no-existe']);
igual(400, $x->status, 'PATCH list: color inválido -> 400');
$x = fx_llamar('PATCH', "/api/lists/$la", 1, ['name' => '']);
igual(400, $x->status, 'PATCH list: name vacío -> 400');
$arch = (string)qv("SELECT id FROM list WHERE board_id = ? AND type = 'archive'", [$ba]);
$x = fx_llamar('PATCH', "/api/lists/$arch", 1, ['name' => 'x']);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH list: la de archivo no es editable -> 403');
igual(404, fx_llamar('PATCH', '/api/lists/999999', 1, ['name' => 'x'])->status, 'PATCH list: inexistente -> 404');

// === Tarjetas: crear ===
q('UPDATE user_account SET subscribe_to_own_cards = 1 WHERE id = 4');
$x = fx_llamar('POST', "/api/lists/$la/cards", 2, ['type' => 'project', 'name' => 'T', 'position' => 65536]);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'POST card: viewer -> 403');
$x = fx_llamar('POST', "/api/lists/$la/cards", 5, ['type' => 'project', 'name' => 'T', 'position' => 65536]);
igual([404, 'List not found'], [$x->status, $x->cuerpo['message'] ?? null], 'POST card: sin membresía -> 404');
$x = fx_llamar('POST', "/api/lists/$la/cards", 1, ['type' => 'project', 'name' => 'T']);
igual([422, 'Position must be present'], [$x->status, $x->cuerpo['message'] ?? null], 'POST card: sin position en lista finita -> 422');
$x = fx_llamar('POST', "/api/lists/$la/cards", 1, ['type' => 'otro', 'name' => 'T', 'position' => 1]);
igual(400, $x->status, 'POST card: type inválido -> 400');
$x = fx_llamar('POST', "/api/lists/$la/cards", 1, ['type' => 'project', 'name' => 'T', 'position' => 1, 'description' => '']);
igual(400, $x->status, 'POST card: description vacía -> 400');
$x = fx_llamar('POST', "/api/lists/$la/cards", 1, ['type' => 'project', 'name' => 'T', 'position' => 1, 'dueDate' => 'mañana']);
igual(400, $x->status, 'POST card: dueDate inválida -> 400');
igual(404, fx_llamar('POST', '/api/lists/999999/cards', 1, ['type' => 'project', 'name' => 'T', 'position' => 1])->status, 'POST card: lista inexistente -> 404');

$x = fx_llamar('POST', "/api/lists/$la/cards", 4, ['type' => 'project', 'name' => 'Con vencimiento', 'position' => 65536, 'dueDate' => '2026-12-31T15:00:00.000Z']);
igual(200, $x->status, 'POST card: con dueDate 200');
$ca = $x->cuerpo['item']['id'];
igual(['2026-12-31T15:00:00.000Z', false, '4', 0, false], [$x->cuerpo['item']['dueDate'], $x->cuerpo['item']['isDueCompleted'],
    $x->cuerpo['item']['creatorUserId'], $x->cuerpo['item']['commentsTotal'], $x->cuerpo['item']['isClosed']],
    'POST card: dueDate guardada, isDueCompleted false, creador y contadores');
igual(1, $cuenta('card_subscription', 'card_id = ? AND user_id = 4', [$ca]), 'POST card: suscribe al creador si subscribe_to_own_cards');
$a = q1("SELECT * FROM action WHERE card_id = ? AND type = 'createCard'", [$ca]);
igual([(string)$ba, '4'], [(string)$a['board_id'], (string)$a['user_id']], 'createCard: action con board y usuario');
igual(['card' => ['name' => 'Con vencimiento'], 'list' => ['id' => $la, 'type' => 'active', 'name' => 'Nuevo']],
    json_decode($a['data'], true), 'createCard: data = card.name y list.id/type/name (como Planka)');
$x = fx_llamar('POST', "/api/lists/$lc/cards", 1, ['type' => 'story', 'name' => 'En cerrada', 'position' => 65536]);
igual([true, 'story'], [$x->cuerpo['item']['isClosed'] ?? null, $x->cuerpo['item']['type'] ?? null], 'POST card en lista closed: nace cerrada');
$cn = fx_llamar('POST', "/api/lists/$la/cards", 1, ['type' => 'project', 'name' => 'Sin suscripción', 'position' => 70000])->cuerpo['item']['id'];
igual(0, $cuenta('card_subscription', 'card_id = ?', [$cn]), 'POST card: sin subscribe_to_own_cards no suscribe');

// === Tarjetas: actualizar y mover ===
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['name' => 'Renombrada']);
igual(['Renombrada', 0], [$x->cuerpo['item']['name'] ?? null, $cuenta('action', "card_id = ? AND type = 'moveCard'", [$cn])], 'PATCH card: renombrar no genera moveCard');
$x = fx_llamar('PATCH', "/api/cards/$cn", 2, ['name' => 'Hackeo']);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH card: viewer no edita -> 403');
$x = fx_llamar('PATCH', "/api/cards/$cn", 2, ['isSubscribed' => true]);
igual([200, 1], [$x->status, $cuenta('card_subscription', 'card_id = ? AND user_id = 2', [$cn])], 'PATCH card: el viewer sí se suscribe');
$x = fx_llamar('PATCH', "/api/cards/$cn", 2, ['isSubscribed' => false]);
igual(0, $cuenta('card_subscription', 'card_id = ? AND user_id = 2', [$cn]), 'PATCH card: el viewer se desuscribe');
igual(404, fx_llamar('PATCH', "/api/cards/$cn", 5, ['name' => 'x'])->status, 'PATCH card: sin membresía -> 404');
igual(404, fx_llamar('PATCH', '/api/cards/999999', 1, ['name' => 'x'])->status, 'PATCH card: inexistente -> 404');
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['name' => '']);
igual(400, $x->status, 'PATCH card: name vacío -> 400');

// Mover entre listas del mismo board
q("UPDATE card SET list_changed_at = '2026-01-01 10:00:00.000' WHERE id = ?", [$cn]);
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['listId' => $lb]);
igual([422, 'Position must be present'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH card: cambiar de lista sin position -> 422');
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['listId' => $lb, 'position' => 65536]);
igual([200, $lb, null], [$x->status, $x->cuerpo['item']['listId'] ?? null, $campo($x->cuerpo['item'], 'prevListId')], 'PATCH card: mueve de lista, prevListId sigue null');
ok(strtotime((string)qv('SELECT list_changed_at FROM card WHERE id = ?', [$cn])) > strtotime('2026-06-01'), 'PATCH card: actualiza list_changed_at');
$a = q1("SELECT * FROM action WHERE card_id = ? AND type = 'moveCard'", [$cn]);
igual(['card' => ['name' => 'Renombrada'], 'fromList' => ['id' => $la, 'type' => 'active', 'name' => 'Nuevo'],
    'toList' => ['id' => $lb, 'type' => 'active', 'name' => 'Hecho']], json_decode((string)($a['data'] ?? 'null'), true),
    'moveCard: data con card.name, fromList y toList');
// A una lista closed: se cierra; de vuelta a active: se reabre
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['listId' => $lc, 'position' => 65536]);
igual(true, $x->cuerpo['item']['isClosed'] ?? null, 'PATCH card: a lista closed la cierra');
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['listId' => $la, 'position' => 65536]);
igual(false, $x->cuerpo['item']['isClosed'] ?? null, 'PATCH card: a lista active la reabre');
// A archive: prev_list_id = la lista de origen y sin posición
$x = fx_llamar('PATCH', "/api/cards/$cn", 1, ['listId' => $arch]);
igual([$la, null], [$x->cuerpo['item']['prevListId'] ?? null, $campo($x->cuerpo['item'], 'position')], 'PATCH card: a archive guarda prevListId y borra la posición');
// Lista de otro board / boardId sin lista
$otroB = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'Otro', 'position' => 999999])->cuerpo['item']['id'];
$otraL = fx_llamar('POST', "/api/boards/$otroB/lists", 1, ['type' => 'active', 'name' => 'O', 'position' => 65536])->cuerpo['item']['id'];
$x = fx_llamar('PATCH', "/api/cards/$ca", 1, ['listId' => $otraL, 'position' => 1]);
igual([404, 'List not found'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH card: lista de otro board sin boardId -> 404');
$x = fx_llamar('PATCH', "/api/cards/$ca", 1, ['boardId' => $otroB, 'position' => 1]);
igual([422, 'List must be present'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH card: boardId sin listId -> 422');
$x = fx_llamar('PATCH', "/api/cards/$ca", 1, ['boardId' => '999999', 'listId' => $otraL, 'position' => 1]);
igual([404, 'Board not found'], [$x->status, $x->cuerpo['message'] ?? null], 'PATCH card: board destino inexistente -> 404');
$x = fx_llamar('PATCH', "/api/cards/$ca", 5, ['dueDate' => null]);
igual(404, $x->status, 'PATCH card: usuario ajeno -> 404');
$x = fx_llamar('PATCH', "/api/cards/$ca", 1, ['dueDate' => null]);
igual([null, null], [$campo($x->cuerpo['item'], 'dueDate'), $campo($x->cuerpo['item'], 'isDueCompleted')], 'PATCH card: quitar dueDate limpia isDueCompleted');

// test_mover_a_otro_board
$b9 = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'Destino', 'position' => 1100000])->cuerpo['item']['id'];
$l9 = fx_llamar('POST', "/api/boards/$b9/lists", 1, ['type' => 'active', 'name' => 'Entrada', 'position' => 65536])->cuerpo['item']['id'];
// El usuario 4 es miembro de origen y destino; el 5 sólo de origen
fx_insertar('board_membership', ['id' => 9003, 'project_id' => (int)$pc, 'board_id' => (int)$b9, 'user_id' => 4, 'role' => 'viewer', 'can_comment' => 0, 'created_at' => $fx_fecha]);
fx_insertar('board_membership', ['id' => 9004, 'project_id' => (int)$pc, 'board_id' => (int)$ba, 'user_id' => 5, 'role' => 'viewer', 'can_comment' => 0, 'created_at' => $fx_fecha]);
fx_insertar('card_membership', ['id' => 9101, 'card_id' => (int)$ca, 'user_id' => 4, 'created_at' => $fx_fecha]);
fx_insertar('card_membership', ['id' => 9102, 'card_id' => (int)$ca, 'user_id' => 5, 'created_at' => $fx_fecha]);
fx_insertar('card_subscription', ['id' => 9103, 'card_id' => (int)$ca, 'user_id' => 5, 'is_permanent' => 0, 'created_at' => $fx_fecha]);
fx_insertar('label', ['id' => 9201, 'board_id' => (int)$ba, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fx_fecha]);
fx_insertar('card_label', ['id' => 9202, 'card_id' => (int)$ca, 'label_id' => 9201, 'created_at' => $fx_fecha]);
q("UPDATE card SET list_changed_at = '2026-01-01 10:00:00.000', prev_list_id = NULL WHERE id = ?", [$ca]);
$antes = q1('SELECT * FROM card WHERE id = ?', [$ca]);
$x = fx_llamar('PATCH', "/api/cards/$ca", 1, ['boardId' => $b9, 'listId' => $l9, 'position' => 65536]);
igual(200, $x->status, 'mover a otro board: 200');
$d = q1('SELECT * FROM card WHERE id = ?', [$ca]);
igual([(string)$ca, (string)$b9, (string)$l9, null], [(string)$d['id'], (string)$d['board_id'], (string)$d['list_id'], $d['prev_list_id']],
    'mover a otro board: mismo id, board_id y list_id nuevos; prev_list_id queda null (como Planka)');
ok($d['list_changed_at'] > $antes['list_changed_at'], 'mover a otro board: list_changed_at se actualizó');
igual(1, $cuenta('card_membership', 'card_id = ? AND user_id = 4', [$ca]), 'mover a otro board: la membresía de quien es miembro del destino sigue');
igual([0, 0], [$cuenta('card_membership', 'card_id = ? AND user_id = 5', [$ca]), $cuenta('card_subscription', 'card_id = ? AND user_id = 5', [$ca])],
    'mover a otro board: se van la membresía y la suscripción de quien no es miembro del destino');
$nuevaEtiqueta = q1('SELECT l.* FROM card_label cl JOIN label l ON l.id = cl.label_id WHERE cl.card_id = ?', [$ca]);
igual(['Urgente', (string)$b9], [$nuevaEtiqueta['name'] ?? null, (string)($nuevaEtiqueta['board_id'] ?? '')], 'mover a otro board: las etiquetas se recrean en el destino');
igual(0, $cuenta('action', "card_id = ? AND type = 'moveCard'", [$ca]), 'mover a otro board: NO hay action moveCard (Planka no la registra)');
$x = fx_llamar('PATCH', "/api/cards/$ca", 1, ['boardId' => $ba, 'listId' => $la, 'position' => 65536]);
igual(200, $x->status, 'mover a otro board: el editor de ambos boards puede volver');

// === Card memberships ===
$x = fx_llamar('POST', "/api/cards/$cn/card-memberships", 1, ['userId' => '5']);
igual([200, $cn, '5'], [$x->status, $x->cuerpo['item']['cardId'] ?? null, $x->cuerpo['item']['userId'] ?? null], 'card-membership: miembro del board -> 200');
igual(1, $cuenta('card_subscription', 'card_id = ? AND user_id = 5 AND is_permanent = 0', [$cn]), 'card-membership: suscribe al asignado');
$a = q1("SELECT * FROM action WHERE card_id = ? AND type = 'addMemberToCard'", [$cn]);
igual(['user' => ['id' => '5', 'name' => 'Usuario 5'], 'card' => ['name' => 'Renombrada']], json_decode((string)($a['data'] ?? 'null'), true),
    'addMemberToCard: data con user.id/name y card.name');
igual('1', (string)($a['user_id'] ?? ''), 'addMemberToCard: la action es del que asigna');
$x = fx_llamar('POST', "/api/cards/$cn/card-memberships", 1, ['userId' => '5']);
igual([409, 'User already card member'], [$x->status, $x->cuerpo['message'] ?? null], 'card-membership duplicada: 409 (como el contrato 13)');
igual(1, $cuenta('action', "card_id = ? AND type = 'addMemberToCard'", [$cn]), 'card-membership duplicada: no suma otra action');
// test_asignar_no_miembro
$x = fx_llamar('POST', "/api/cards/$cn/card-memberships", 1, ['userId' => '3']);
igual([404, ['code' => 'E_NOT_FOUND', 'message' => 'User not found']], [$x->status, $x->cuerpo], 'card-membership: usuario que no es miembro del board -> 404 User not found');
$x = fx_llamar('POST', "/api/cards/$cn/card-memberships", 1, ['userId' => '999']);
igual([404, 'User not found'], [$x->status, $x->cuerpo['message'] ?? null], 'card-membership: usuario inexistente -> 404');
$x = fx_llamar('POST', "/api/cards/$cn/card-memberships", 2, ['userId' => '4']);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'card-membership: viewer -> 403');
igual(404, fx_llamar('POST', "/api/cards/$cn/card-memberships", 7, ['userId' => '4'])->status, 'card-membership: sin membresía en el board -> 404');
igual(404, fx_llamar('POST', '/api/cards/999999/card-memberships', 1, ['userId' => '4'])->status, 'card-membership: tarjeta inexistente -> 404');
igual(400, fx_llamar('POST', "/api/cards/$cn/card-memberships", 1, [])->status, 'card-membership: sin userId -> 400');

// === Board memberships ===
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 1, ['userId' => '7', 'role' => 'viewer']);
igual(200, $x->status, 'board-membership: manager admin suma a otro como viewer');
igual(['viewer', false, $pc, $ba, '7'], [$x->cuerpo['item']['role'], $x->cuerpo['item']['canComment'], $x->cuerpo['item']['projectId'],
    $x->cuerpo['item']['boardId'], $x->cuerpo['item']['userId']], 'board-membership: viewer con canComment false por defecto');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 1, ['userId' => '3', 'role' => 'editor', 'canComment' => true]);
igual([200, null], [$x->status, $campo($x->cuerpo['item'], 'canComment')], 'board-membership: editor siempre con canComment null');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 1, ['userId' => '7', 'role' => 'viewer']);
igual([409, 'User already board member'], [$x->status, $x->cuerpo['message'] ?? null], 'board-membership duplicada: 409');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 1, ['userId' => '999', 'role' => 'viewer']);
igual([404, 'User not found'], [$x->status, $x->cuerpo['message'] ?? null], 'board-membership: usuario inexistente -> 404');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 1, ['userId' => '6', 'role' => 'viewer']);
igual([404, 'User not found'], [$x->status, $x->cuerpo['message'] ?? null], 'board-membership: usuario desactivado -> 404');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 1, ['userId' => '2', 'role' => 'dios']);
igual(400, $x->status, 'board-membership: rol inválido -> 400');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 2, ['userId' => '2', 'role' => 'editor']);
igual([404, 'Board not found'], [$x->status, $x->cuerpo['message'] ?? null], 'board-membership: quien no es manager -> 404');
// Un manager que no es admin ni projectOwner sólo puede sumarse a sí mismo
q("UPDATE user_account SET role = 'boardUser' WHERE id = 3");
q('DELETE FROM board_membership WHERE board_id = ? AND user_id = 3', [$ba]);
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 3, ['userId' => '2', 'role' => 'editor']);
igual([403, 'Not enough rights'], [$x->status, $x->cuerpo['message'] ?? null], 'board-membership: manager común no suma a otros -> 403');
$x = fx_llamar('POST', "/api/boards/$ba/board-memberships", 3, ['userId' => '3', 'role' => 'editor']);
igual(200, $x->status, 'board-membership: manager común se suma a sí mismo');

// === DELETE board: borra todo lo que cuelga ===
$bd = fx_llamar('POST', "/api/projects/$pc/boards", 1, ['name' => 'Para borrar', 'position' => 9000000])->cuerpo['item']['id'];
$ld = fx_llamar('POST', "/api/boards/$bd/lists", 1, ['type' => 'active', 'name' => 'L', 'position' => 65536])->cuerpo['item']['id'];
$cd = fx_llamar('POST', "/api/lists/$ld/cards", 1, ['type' => 'project', 'name' => 'C', 'position' => 65536])->cuerpo['item']['id'];
fx_llamar('POST', "/api/cards/$cd/card-memberships", 1, ['userId' => '1']);
fx_insertar('label', ['id' => 9210, 'board_id' => (int)$bd, 'position' => 65536, 'name' => 'E', 'color' => 'berry-red', 'created_at' => $fx_fecha]);
fx_insertar('card_label', ['id' => 9211, 'card_id' => (int)$cd, 'label_id' => 9210, 'created_at' => $fx_fecha]);
fx_insertar('task_list', ['id' => 9212, 'card_id' => (int)$cd, 'position' => 65536, 'name' => 'TL', 'show_on_front_of_card' => 0, 'hide_completed_tasks' => 0, 'created_at' => $fx_fecha]);
fx_insertar('task', ['id' => 9213, 'task_list_id' => 9212, 'position' => 65536, 'name' => 'T', 'is_completed' => 0, 'created_at' => $fx_fecha]);
fx_insertar('comment', ['id' => 9214, 'card_id' => (int)$cd, 'user_id' => 1, 'text' => 'hola', 'created_at' => $fx_fecha]);
fx_insertar('notification_service', ['id' => 9215, 'board_id' => (int)$bd, 'url' => 'http://x', 'format' => 'text', 'created_at' => $fx_fecha]);
$x = fx_llamar('DELETE', "/api/boards/$bd", 1);
igual(200, $x->status, 'DELETE board: 200');
igual($bd, $x->cuerpo['item']['id'] ?? null, 'DELETE board: devuelve el board');
foreach (['list' => 'board_id = ?', 'card' => 'board_id = ?', 'action' => 'board_id = ?', 'board_membership' => 'board_id = ?',
          'label' => 'board_id = ?', 'notification_service' => 'board_id = ?'] as $tabla => $donde) {
    igual(0, $cuenta($tabla, $donde, [$bd]), "DELETE board: no queda $tabla");
}
foreach (['card_membership', 'card_label', 'card_subscription', 'task_list', 'comment', 'action'] as $tabla) {
    igual(0, $cuenta($tabla, 'card_id = ?', [$cd]), "DELETE board: no queda $tabla de sus tarjetas");
}
igual(0, $cuenta('task', 'id = 9213'), 'DELETE board: no quedan tasks de sus tarjetas');
igual(1, $cuenta('board', 'id = ?', [$ba]), 'DELETE board: no toca otros boards');

// === Cierre en cascada sobre tareas vinculadas ===
$ls = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'active', 'name' => 'Casc', 'position' => 5000000])->cuerpo['item']['id'];
$lcl = fx_llamar('POST', "/api/boards/$ba/lists", 1, ['type' => 'closed', 'name' => 'CascC', 'position' => 6000000])->cuerpo['item']['id'];
$k1 = fx_llamar('POST', "/api/lists/$ls/cards", 1, ['type' => 'project', 'name' => 'K1', 'position' => 65536])->cuerpo['item']['id'];
$k2 = fx_llamar('POST', "/api/lists/$ls/cards", 1, ['type' => 'project', 'name' => 'K2', 'position' => 131072])->cuerpo['item']['id'];
fx_insertar('task_list', ['id' => 9400, 'card_id' => (int)$cn, 'position' => 65536, 'name' => 'TL', 'show_on_front_of_card' => 0, 'hide_completed_tasks' => 0, 'created_at' => $fx_fecha]);
fx_insertar('task', ['id' => 9401, 'task_list_id' => 9400, 'position' => 65536, 'name' => 'v1', 'is_completed' => 0, 'linked_card_id' => (int)$k1, 'created_at' => $fx_fecha]);
fx_insertar('task', ['id' => 9402, 'task_list_id' => 9400, 'position' => 131072, 'name' => 'v2', 'is_completed' => 0, 'linked_card_id' => (int)$k2, 'created_at' => $fx_fecha]);
$comp = fn(int $t) => (int)qv('SELECT is_completed FROM task WHERE id = ?', [$t]);
$cerr = fn(string $c) => (int)qv('SELECT is_closed FROM card WHERE id = ?', [$c]);
// Mover una tarjeta a una lista closed completa su tarea vinculada; volver a active la descompleta
fx_llamar('PATCH', "/api/cards/$k1", 1, ['listId' => $lcl, 'position' => 65536]);
igual([1, 1, 0], [$cerr($k1), $comp(9401), $comp(9402)], 'cerrar tarjeta por mover a lista closed: completa sólo su tarea vinculada');
fx_llamar('PATCH', "/api/cards/$k1", 1, ['listId' => $ls, 'position' => 65536]);
igual([0, 0], [$cerr($k1), $comp(9401)], 'reabrir tarjeta: descompleta su tarea vinculada');
// Cambiar el tipo de la lista cascada a todas sus tarjetas y tareas
$x = fx_llamar('PATCH', "/api/lists/$ls", 1, ['type' => 'closed']);
igual([200, 1, 1, 1, 1], [$x->status, $cerr($k1), $cerr($k2), $comp(9401), $comp(9402)], 'lista active->closed: cierra sus tarjetas y completa las tareas vinculadas');
fx_llamar('PATCH', "/api/lists/$ls", 1, ['type' => 'active']);
igual([0, 0, 0, 0], [$cerr($k1), $cerr($k2), $comp(9401), $comp(9402)], 'lista closed->active: reabre sus tarjetas y descompleta las tareas');
fx_llamar('PATCH', "/api/lists/$ls", 1, ['name' => 'Solo nombre']);
igual([0, 0], [$cerr($k1), $comp(9401)], 'lista: renombrar no toca tarjetas');
