<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Comentarios con menciones y registro de actividad (comments/*.js y actions/*.js de Planka).
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);
$total = fn(int $card) => (int)qv('SELECT comments_total FROM card WHERE id = ?', [$card]);

fx_usuario(1, 'admin');
fx_usuario(3, 'boardUser');   // editor del board 1, autor
fx_usuario(4, 'boardUser');   // viewer sin can_comment
fx_usuario(5, 'boardUser');   // sin relación
fx_usuario(6, 'boardUser');   // viewer con can_comment
fx_usuario(7, 'boardUser');   // editor mencionado
fx_usuario(8, 'boardUser');   // editor suscripto a la tarjeta
fx_usuario(9, 'boardUser');   // manager del proyecto, sin membresía
fx_proyecto(10, 'P');
fx_manager(91, 10, 9);
fx_board(1, 10, 'A', 65536);
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
fx_membresia(61, 1, 10, 6, 'viewer');
q('UPDATE board_membership SET can_comment = 1 WHERE id = 61');
fx_membresia(71, 1, 10, 7, 'editor');
fx_membresia(81, 1, 10, 8, 'editor');
fx_lista(1, 1, 'active', 65536, 'Hacer');
fx_card(1, 1, 1, 'T1', 65536);
fx_card(2, 1, 1, 'T2', 131072);
fx_insertar('card_subscription', ['id' => 8001, 'card_id' => 1, 'user_id' => 8, 'is_permanent' => 1]);

// ---- test_comentar_editor ----
$r = fx_llamar('POST', '/api/cards/1/comments', 3, ['text' => 'Hola']);
igual(200, $r->status, 'test_comentar_editor: 200');
igual(['1', '3', 'Hola'], [$r->cuerpo['item']['cardId'] ?? null, $r->cuerpo['item']['userId'] ?? null, $r->cuerpo['item']['text'] ?? null], 'test_comentar_editor: item');
igual(1, $cambios('commentCreate'), 'test_comentar_editor: emite commentCreate');
igual(400, fx_llamar('POST', '/api/cards/1/comments', 3, [])->status, 'test_comentar_editor: falta text 400');
igual('Card not found', fx_llamar('POST', '/api/cards/1/comments', 5, ['text' => 'x'])->cuerpo['message'] ?? null, 'test_comentar_editor: sin membresía 404');
igual('Card not found', fx_llamar('POST', '/api/cards/1/comments', 9, ['text' => 'x'])->cuerpo['message'] ?? null, 'test_comentar_editor: manager sin membresía 404 (como Planka)');
igual('Card not found', fx_llamar('POST', '/api/cards/999/comments', 3, ['text' => 'x'])->cuerpo['message'] ?? null, 'test_comentar_editor: tarjeta inexistente 404');

// ---- test_comentar_viewer_sin_permiso_403 ----
$r = fx_llamar('POST', '/api/cards/1/comments', 4, ['text' => 'x']);
igual([403, 'Not enough rights'], [$r->status, $r->cuerpo['message'] ?? null], 'test_comentar_viewer_sin_permiso_403');

// ---- test_comentar_viewer_can_comment ----
igual(200, fx_llamar('POST', '/api/cards/1/comments', 6, ['text' => 'ok'])->status, 'test_comentar_viewer_can_comment');

// ---- test_texto_crudo ----
$r = fx_llamar('POST', '/api/cards/1/comments', 3, ['text' => '<b>x</b>']);
igual('<b>x</b>', $r->cuerpo['item']['text'] ?? null, 'test_texto_crudo: respuesta');
igual('<b>x</b>', qv('SELECT text FROM comment WHERE id = ?', [$r->cuerpo['item']['id'] ?? 0]), 'test_texto_crudo: base');

// ---- test_comments_total ----
igual(3, $total(1), 'test_comments_total: suma 1 por comentario (3 hechos)');

// ---- test_mencion_notifica ----
q('DELETE FROM notification');
fx_llamar('POST', '/api/cards/2/comments', 3, ['text' => 'Ey @[Usuario 7](7) y @[Ajeno](5) y @[Yo](3)']);
igual(1, $cuenta('notification', "user_id = 7 AND type = 'mentionInComment'"), 'test_mencion_notifica: el mencionado recibe mentionInComment');
igual(0, $cuenta('notification', "user_id = 7 AND type = 'commentCard'"), 'test_mencion_notifica: y no commentCard');
$n = q1('SELECT * FROM notification WHERE user_id = 7');
igual(true, $n !== null && $n['comment_id'] !== null, 'test_mencion_notifica: lleva comment_id');
// ---- test_mencion_no_miembro_ignorada ----
igual(0, $cuenta('notification', 'user_id = 5'), 'test_mencion_no_miembro_ignorada: no miembro sin notificación');
igual(0, $cuenta('notification', 'user_id = 3'), 'test_mencion_no_miembro_ignorada: el autor no se notifica');

// suscriptor a la tarjeta 1 recibe commentCard; el mencionado y suscripto recibe solo mention
q('DELETE FROM notification');
fx_insertar('card_subscription', ['id' => 8002, 'card_id' => 1, 'user_id' => 7, 'is_permanent' => 1]);
fx_llamar('POST', '/api/cards/1/comments', 3, ['text' => 'mira @[U7](7)']);
igual(1, $cuenta('notification', "user_id = 8 AND type = 'commentCard'"), 'test_mencion_notifica: suscriptor recibe commentCard');
igual([1, 0], [$cuenta('notification', "user_id = 7 AND type = 'mentionInComment'"), $cuenta('notification', "user_id = 7 AND type = 'commentCard'")], 'test_mencion_notifica: mencionado suscripto solo mention');

// suscribe al autor si subscribe_to_card_when_commenting
q('UPDATE user_account SET subscribe_to_card_when_commenting = 1 WHERE id = 3');
igual(0, $cuenta('card_subscription', 'user_id = 3 AND card_id = 1'), 'suscripcion: antes no');
fx_llamar('POST', '/api/cards/1/comments', 3, ['text' => 'a']);
fx_llamar('POST', '/api/cards/1/comments', 3, ['text' => 'b']);
igual(1, $cuenta('card_subscription', 'user_id = 3 AND card_id = 1'), 'suscripcion: el autor queda suscripto una sola vez');

// ---- GET paginado ----
fx_card(3, 1, 1, 'Muchos', 196608);
for ($i = 1; $i <= 55; $i++) { fx_insertar('comment', ['id' => 5000 + $i, 'card_id' => 3, 'user_id' => 3, 'text' => "c$i", 'created_at' => '2026-01-01 00:00:00.000']); }
$r = fx_llamar('GET', '/api/cards/3/comments', 3);
igual(200, $r->status, 'test_comments_paginado: 200');
igual(50, count($r->cuerpo['items'] ?? []), 'test_comments_paginado: 50 la primera página');
igual('5055', $r->cuerpo['items'][0]['id'] ?? null, 'test_comments_paginado: del más nuevo al más viejo');
igual(['3'], array_column($r->cuerpo['included']['users'] ?? [], 'id'), 'test_comments_paginado: included.users');
$r2 = fx_llamar('GET', '/api/cards/3/comments?beforeId=' . ($r->cuerpo['items'][49]['id'] ?? 0), 3);
igual(5, count($r2->cuerpo['items'] ?? []), 'test_comments_paginado: 5 en la segunda');
igual(200, fx_llamar('GET', '/api/cards/3/comments', 9)->status, 'comentarios: manager sin membresía ve');
igual(200, fx_llamar('GET', '/api/cards/3/comments', 1)->status, 'comentarios: admin de proyecto compartido ve');
igual('Card not found', fx_llamar('GET', '/api/cards/3/comments', 5)->cuerpo['message'] ?? null, 'comentarios: sin acceso 404');
igual(400, fx_llamar('GET', '/api/cards/3/comments?beforeId=abc', 3)->status, 'comentarios: beforeId inválido 400');

// ---- PATCH ----
$c = fx_llamar('POST', '/api/cards/2/comments', 3, ['text' => 'orig'])->cuerpo['item']['id'];
$antes = $cambios('commentUpdate');
$r = fx_llamar('PATCH', "/api/comments/$c", 3, ['text' => 'nuevo']);
igual([200, 'nuevo'], [$r->status, $r->cuerpo['item']['text'] ?? null], 'comment PATCH: autor edita');
igual($antes + 1, $cambios('commentUpdate'), 'comment PATCH: emite commentUpdate');
igual(400, fx_llamar('PATCH', "/api/comments/$c", 3, ['text' => ''])->status, 'comment PATCH: vacío 400');
igual('Comment not found', fx_llamar('PATCH', "/api/comments/$c", 7, ['text' => 'x'])->cuerpo['message'] ?? null, 'comment PATCH: otro usuario 404');
igual('Comment not found', fx_llamar('PATCH', '/api/comments/999999', 3, ['text' => 'x'])->cuerpo['message'] ?? null, 'comment PATCH: inexistente 404');
// autor que pasó a viewer sin can_comment: 403
$cv = fx_llamar('POST', '/api/cards/2/comments', 6, ['text' => 'v'])->cuerpo['item']['id'];
q('UPDATE board_membership SET can_comment = 0 WHERE id = 61');
igual(403, fx_llamar('PATCH', "/api/comments/$cv", 6, ['text' => 'x'])->status, 'comment PATCH: viewer sin can_comment 403');

// ---- DELETE ----
$antesTotal = $total(2);
igual('Not enough rights', fx_llamar('DELETE', "/api/comments/$c", 7)->cuerpo['message'] ?? null, 'comment DELETE: otro editor 403');
igual('Not enough rights', fx_llamar('DELETE', "/api/comments/$c", 5)->cuerpo['message'] ?? null, 'comment DELETE: no autor sin membresía 403 (orden de Planka)');
fx_insertar('comment', ['id' => 5901, 'card_id' => 2, 'user_id' => 5, 'text' => 'z']);
igual('Comment not found', fx_llamar('DELETE', '/api/comments/5901', 5)->cuerpo['message'] ?? null, 'comment DELETE: autor sin membresía 404');
$antes = $cambios('commentDelete');
$r = fx_llamar('DELETE', "/api/comments/$c", 3);
igual(200, $r->status, 'comment DELETE: autor 200');
igual($antesTotal - 1, $total(2), 'test_comments_total: DELETE resta 1');
igual($antes + 1, $cambios('commentDelete'), 'comment DELETE: emite commentDelete');
igual(404, fx_llamar('DELETE', "/api/comments/$c", 3)->status, 'comment DELETE: ya borrado 404');
// manager sin membresía borra comentario ajeno
$r = fx_llamar('DELETE', "/api/comments/$cv", 9);
igual(200, $r->status, 'comment DELETE: manager borra ajeno');
// viewer sin can_comment, autor, no manager: 403
fx_insertar('comment', ['id' => 5900, 'card_id' => 2, 'user_id' => 4, 'text' => 'z']);
igual(403, fx_llamar('DELETE', '/api/comments/5900', 4)->status, 'comment DELETE: viewer sin can_comment 403');

// ---- actions ----
fx_card(4, 1, 1, 'Act', 262144);
for ($i = 1; $i <= 55; $i++) {
    fx_insertar('action', ['id' => 6000 + $i, 'card_id' => 4, 'user_id' => 3, 'type' => 'createCard',
        'data' => json_encode(['card' => ['name' => 'x'], 'list' => ['id' => '1', 'type' => 'active', 'name' => 'L']]),
        'board_id' => 1, 'created_at' => '2026-01-01 00:00:00.000']);
}
$r = fx_llamar('GET', '/api/boards/1/actions', 3);
igual(200, $r->status, 'test_actions_board_paginado: 200');
igual(50, count($r->cuerpo['items'] ?? []), 'test_actions_board_paginado: 50');
igual('6055', $r->cuerpo['items'][0]['id'] ?? null, 'test_actions_board_paginado: más nuevo primero');
igual(['3'], array_column($r->cuerpo['included']['users'] ?? [], 'id'), 'test_actions_board_paginado: included.users');
$r2 = fx_llamar('GET', '/api/boards/1/actions?beforeId=' . ($r->cuerpo['items'][49]['id'] ?? 0), 3);
igual(5, count($r2->cuerpo['items'] ?? []), 'test_actions_board_paginado: 5 en la segunda');
igual('Board not found', fx_llamar('GET', '/api/boards/1/actions', 5)->cuerpo['message'] ?? null, 'actions board: sin acceso 404');
igual(200, fx_llamar('GET', '/api/boards/1/actions', 9)->status, 'actions board: manager ve');
igual(200, fx_llamar('GET', '/api/boards/1/actions', 1)->status, 'actions board: admin ve');
$r = fx_llamar('GET', '/api/cards/4/actions', 4);
igual([200, 50], [$r->status, count($r->cuerpo['items'] ?? [])], 'actions card: viewer ve, 50');
igual(5, count(fx_llamar('GET', '/api/cards/4/actions?beforeId=' . ($r->cuerpo['items'][49]['id'] ?? 0), 4)->cuerpo['items'] ?? []), 'actions card: segunda página');
igual('Card not found', fx_llamar('GET', '/api/cards/4/actions', 5)->cuerpo['message'] ?? null, 'actions card: sin acceso 404');
