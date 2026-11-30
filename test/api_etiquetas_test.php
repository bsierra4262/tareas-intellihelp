<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Etiquetas del board y etiquetas de tarjeta (labels/*.js y card-labels/*.js de Planka).
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);

fx_usuario(1, 'admin');
fx_usuario(3, 'boardUser');   // editor de los boards 1 y 2
fx_usuario(4, 'boardUser');   // viewer del board 1
fx_usuario(5, 'boardUser');   // sin relación
fx_proyecto(10, 'P');
fx_board(1, 10, 'A', 65536);
fx_board(2, 10, 'B', 131072);
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
fx_membresia(32, 2, 10, 3, 'editor');
fx_lista(1, 1, 'active', 65536, 'Hacer');
fx_lista(20, 2, 'active', 65536, 'Otra');
fx_card(1, 1, 1, 'T1', 65536);
fx_card(2, 1, 1, 'T2', 131072);

// ---- POST /api/boards/:boardId/labels ----
$r = fx_llamar('POST', '/api/boards/1/labels', 3, ['position' => 65536, 'name' => 'Bug', 'color' => 'berry-red']);
igual(200, $r->status, 'test_crear_etiqueta: 200');
igual(['1', 'Bug', 'berry-red', 65536.0], [$r->cuerpo['item']['boardId'] ?? null, $r->cuerpo['item']['name'] ?? null,
    $r->cuerpo['item']['color'] ?? null, (float)($r->cuerpo['item']['position'] ?? 0)], 'test_crear_etiqueta: item');
$bug = $r->cuerpo['item']['id'];
igual(1, $cambios('labelCreate'), 'test_crear_etiqueta: emite labelCreate');
$r = fx_llamar('POST', '/api/boards/1/labels', 3, ['position' => 65536, 'name' => null, 'color' => 'lagoon-blue']);
igual(200, $r->status, 'test_crear_etiqueta: name null permitido');
$sinNombre = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', '/api/boards/1/labels', 3, ['position' => 65536, 'name' => 'Otra', 'color' => 'berry-red']);
$otra = $r->cuerpo['item']['id'];
// Misma posición pedida: las que chocan se reordenan y quedan todas distintas
$pos = array_map('floatval', array_column(q('SELECT position FROM label WHERE board_id = 1 ORDER BY id')->fetchAll(), 'position'));
igual(3, count(array_unique($pos)), 'test_crear_etiqueta: posiciones distintas tras reordenar');
igual(400, fx_llamar('POST', '/api/boards/1/labels', 3, ['position' => 1, 'name' => '', 'color' => 'berry-red'])->status, 'test_crear_etiqueta: name vacío 400');
igual(400, fx_llamar('POST', '/api/boards/1/labels', 3, ['name' => 'x', 'color' => 'berry-red'])->status, 'test_crear_etiqueta: falta position 400');

// ---- colores ----
igual(400, fx_llamar('POST', '/api/boards/1/labels', 3, ['position' => 1, 'name' => 'x', 'color' => 'fucsia'])->status, 'test_color_invalido_400: crear');
igual(400, fx_llamar('PATCH', "/api/labels/$bug", 3, ['color' => 'fucsia'])->status, 'test_color_invalido_400: editar');
igual(400, fx_llamar('POST', '/api/boards/1/labels', 3, ['position' => 1, 'name' => 'x'])->status, 'test_color_invalido_400: falta color');

// ---- permisos ----
igual(403, fx_llamar('POST', '/api/boards/1/labels', 4, ['position' => 1, 'color' => 'berry-red'])->status, 'test_viewer_403: crear');
igual(403, fx_llamar('PATCH', "/api/labels/$bug", 4, ['name' => 'z'])->status, 'test_viewer_403: editar');
igual(403, fx_llamar('DELETE', "/api/labels/$bug", 4)->status, 'test_viewer_403: borrar');
igual(403, fx_llamar('POST', '/api/cards/1/card-labels', 4, ['labelId' => $bug])->status, 'test_viewer_403: poner en tarjeta');
igual(404, fx_llamar('POST', '/api/boards/1/labels', 5, ['position' => 1, 'color' => 'berry-red'])->status, 'test_sin_membresia_404: crear');
igual('Label not found', fx_llamar('PATCH', "/api/labels/$bug", 5, ['name' => 'z'])->cuerpo['message'] ?? null, 'test_sin_membresia_404: editar');
igual(404, fx_llamar('POST', '/api/boards/999/labels', 3, ['position' => 1, 'color' => 'berry-red'])->status, 'test_board_inexistente_404');
igual(404, fx_llamar('PATCH', '/api/labels/999', 3, ['name' => 'z'])->status, 'test_etiqueta_inexistente_404: editar');
igual(404, fx_llamar('DELETE', '/api/labels/999', 3)->status, 'test_etiqueta_inexistente_404: borrar');

// ---- PATCH ----
$r = fx_llamar('PATCH', "/api/labels/$bug", 3, ['name' => 'Error', 'color' => 'pink-tulip', 'position' => 200000]);
igual(200, $r->status, 'test_editar_etiqueta: 200');
igual(['Error', 'pink-tulip', 200000.0], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['color'] ?? null, (float)($r->cuerpo['item']['position'] ?? 0)], 'test_editar_etiqueta: item');
igual(1, $cambios('labelUpdate'), 'test_editar_etiqueta: emite labelUpdate');
igual(200, fx_llamar('PATCH', "/api/labels/$sinNombre", 3, ['name' => null])->status, 'test_editar_etiqueta: name null');

// ---- card-labels ----
fx_insertar('label', ['id' => 500, 'board_id' => 2, 'position' => 65536, 'name' => 'Ajena', 'color' => 'berry-red', 'created_at' => '2026-01-01 10:00:00.000']);
$r = fx_llamar('POST', '/api/cards/1/card-labels', 3, ['labelId' => '500']);
igual([404, 'Label not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_etiqueta_de_otro_board_404');
igual(404, fx_llamar('POST', '/api/cards/999/card-labels', 3, ['labelId' => $bug])->status, 'test_tarjeta_inexistente_404');
igual(400, fx_llamar('POST', '/api/cards/1/card-labels', 3, [])->status, 'test_card_label: falta labelId 400');
$r = fx_llamar('POST', '/api/cards/1/card-labels', 3, ['labelId' => $bug]);
igual(200, $r->status, 'test_card_label: 200');
igual(['1', $bug], [$r->cuerpo['item']['cardId'] ?? null, $r->cuerpo['item']['labelId'] ?? null], 'test_card_label: item');
igual(1, $cambios('cardLabelCreate'), 'test_card_label: emite cardLabelCreate');
$r = fx_llamar('POST', '/api/cards/1/card-labels', 3, ['labelId' => $bug]);
igual([409, 'Label already in card'], [$r->status, $r->cuerpo['message'] ?? null], 'test_etiqueta_duplicada_409');
igual(1, $cuenta('card_label', 'card_id = 1'), 'test_etiqueta_duplicada_409: no se duplica');

$r = fx_llamar('DELETE', "/api/cards/1/card-labels/labelId:$otra", 3);
igual([404, 'Label not in card'], [$r->status, $r->cuerpo['message'] ?? null], 'test_card_label_borrar: no está en la tarjeta');
igual(403, fx_llamar('DELETE', "/api/cards/1/card-labels/labelId:$bug", 4)->status, 'test_card_label_borrar: viewer 403');
$r = fx_llamar('DELETE', "/api/cards/1/card-labels/labelId:$bug", 3);
igual(200, $r->status, 'test_card_label_borrar: 200');
igual([0, 1], [$cuenta('card_label'), $cambios('cardLabelDelete')], 'test_card_label_borrar: borrada y evento');

// ---- DELETE etiqueta ----
fx_llamar('POST', '/api/cards/1/card-labels', 3, ['labelId' => $bug]);
fx_llamar('POST', '/api/cards/2/card-labels', 3, ['labelId' => $bug]);
fx_llamar('POST', '/api/cards/2/card-labels', 3, ['labelId' => $otra]);
$r = fx_llamar('DELETE', "/api/labels/$bug", 3);
igual(200, $r->status, 'test_borrar_etiqueta_saca_de_tarjetas: 200');
igual($bug, $r->cuerpo['item']['id'] ?? null, 'test_borrar_etiqueta_saca_de_tarjetas: item');
igual([0, 0, 1], [$cuenta('label', 'id = ?', [$bug]), $cuenta('card_label', 'label_id = ?', [$bug]), $cuenta('card_label')], 'test_borrar_etiqueta_saca_de_tarjetas: cascada a card_label');
igual(1, $cambios('labelDelete'), 'test_borrar_etiqueta_saca_de_tarjetas: emite labelDelete');
