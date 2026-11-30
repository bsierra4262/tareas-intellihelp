<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Grupos de campos personalizados: base (proyecto) y de board/tarjeta
//  (base-custom-field-groups/*.js y custom-field-groups/*.js de Planka).
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ?', [$evento]);
$fecha = '2026-01-01 10:00:00.000';

fx_usuario(1, 'admin');
fx_usuario(2, 'boardUser');   // manager del proyecto 10
fx_usuario(3, 'boardUser');   // editor del board 1
fx_usuario(4, 'boardUser');   // viewer del board 1
fx_usuario(5, 'boardUser');   // sin relación
fx_proyecto(10, 'P');
fx_proyecto(11, 'Q');
fx_manager(21, 10, 2);
fx_board(1, 10, 'A', 65536);
fx_board(2, 11, 'Otro', 65536);
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
fx_lista(1, 1, 'active', 65536, 'Hacer');
fx_card(1, 1, 1, 'T1', 65536);
fx_insertar('base_custom_field_group', ['id' => 900, 'project_id' => 11, 'name' => 'Ajeno', 'created_at' => $fecha]);

// ---- test_grupo_base_crud ----
$r = fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 2, ['name' => 'Cliente']);
igual(200, $r->status, 'test_grupo_base_crud: crear 200');
igual(['10', 'Cliente'], [$r->cuerpo['item']['projectId'] ?? null, $r->cuerpo['item']['name'] ?? null], 'test_grupo_base_crud: item');
$base = $r->cuerpo['item']['id'];
igual(1, $cambios('baseCustomFieldGroupCreate'), 'test_grupo_base_crud: emite baseCustomFieldGroupCreate');
igual(404, fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 3, ['name' => 'x'])->status, 'test_grupo_base_crud: no manager 404');
igual(404, fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 1, ['name' => 'x'])->status, 'test_grupo_base_crud: admin no manager 404');
igual('Project not found', fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 5, ['name' => 'x'])->cuerpo['message'] ?? null, 'test_grupo_base_crud: mensaje');
igual(404, fx_llamar('POST', '/api/projects/99/base-custom-field-groups', 2, ['name' => 'x'])->status, 'test_grupo_base_crud: proyecto inexistente 404');
igual(400, fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 2, [])->status, 'test_grupo_base_crud: falta name 400');
igual(400, fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 2, ['name' => str_repeat('a', 129)])->status, 'test_grupo_base_crud: name largo 400');

$r = fx_llamar('PATCH', "/api/base-custom-field-groups/$base", 2, ['name' => 'Cliente 2']);
igual('Cliente 2', $r->cuerpo['item']['name'] ?? null, 'test_grupo_base_crud: editar');
igual(1, $cambios('baseCustomFieldGroupUpdate'), 'test_grupo_base_crud: emite baseCustomFieldGroupUpdate');
igual(400, fx_llamar('PATCH', "/api/base-custom-field-groups/$base", 2, ['name' => ''])->status, 'test_grupo_base_crud: name vacío 400');
igual('Base custom field group not found', fx_llamar('PATCH', "/api/base-custom-field-groups/$base", 3, ['name' => 'z'])->cuerpo['message'] ?? null, 'test_grupo_base_crud: editar no manager 404');
igual(404, fx_llamar('DELETE', "/api/base-custom-field-groups/$base", 3)->status, 'test_grupo_base_crud: borrar no manager 404');
$r = fx_llamar('DELETE', "/api/base-custom-field-groups/$base", 2);
igual(200, $r->status, 'test_grupo_base_crud: borrar 200');
igual($base, $r->cuerpo['item']['id'] ?? null, 'test_grupo_base_crud: borrar devuelve item');
igual(1, $cambios('baseCustomFieldGroupDelete'), 'test_grupo_base_crud: emite baseCustomFieldGroupDelete');
igual(0, $cuenta('base_custom_field_group', 'id = ?', [$base]), 'test_grupo_base_crud: fila borrada');
igual(404, fx_llamar('DELETE', "/api/base-custom-field-groups/$base", 2)->status, 'test_grupo_base_crud: borrar de nuevo 404');

// ---- test_grupo_en_board_con_base ----
$base = fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 2, ['name' => 'Base'])->cuerpo['item']['id'];
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 65536, 'baseCustomFieldGroupId' => $base]);
igual(200, $r->status, 'test_grupo_en_board_con_base: 200');
igual(['1', null, $base, null], [$r->cuerpo['item']['boardId'] ?? null, $r->cuerpo['item']['cardId'] ?? null,
    $r->cuerpo['item']['baseCustomFieldGroupId'] ?? null, $r->cuerpo['item']['name'] ?? null], 'test_grupo_en_board_con_base: item');
$gBoard = $r->cuerpo['item']['id'];
igual(1, $cambios('customFieldGroupCreate'), 'test_grupo_en_board_con_base: emite customFieldGroupCreate');
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 1, 'baseCustomFieldGroupId' => '900']);
igual([404, 'Base custom field group not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_grupo_en_board_con_base: base de otro proyecto 404');
igual(403, fx_llamar('POST', '/api/boards/1/custom-field-groups', 4, ['position' => 1, 'name' => 'x'])->status, 'test_grupo_en_board_con_base: viewer 403');
igual('Board not found', fx_llamar('POST', '/api/boards/1/custom-field-groups', 5, ['position' => 1, 'name' => 'x'])->cuerpo['message'] ?? null, 'test_grupo_en_board_con_base: sin membresía 404');
// Misma posición: se reordena y quedan distintas
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 65536, 'name' => 'Propio']);
igual('Propio', $r->cuerpo['item']['name'] ?? null, 'test_grupo_en_board_con_base: con nombre');
$pos = array_map('floatval', array_column(q('SELECT position FROM custom_field_group WHERE board_id = 1')->fetchAll(), 'position'));
igual(2, count(array_unique($pos)), 'test_grupo_en_board_con_base: posiciones distintas');
igual(400, fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['name' => 'x'])->status, 'test_grupo_en_board_con_base: falta position 400');

// ---- test_grupo_sin_base_ni_nombre_422 ----
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 1]);
igual([422, 'Base custom field group or name must be present'], [$r->status, $r->cuerpo['message'] ?? null], 'test_grupo_sin_base_ni_nombre_422: board');
igual(422, fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 1, 'name' => null])->status, 'test_grupo_sin_base_ni_nombre_422: name null');
igual(422, fx_llamar('POST', '/api/cards/1/custom-field-groups', 3, ['position' => 1])->status, 'test_grupo_sin_base_ni_nombre_422: tarjeta');

// ---- test_grupo_en_tarjeta ----
$r = fx_llamar('POST', '/api/cards/1/custom-field-groups', 3, ['position' => 65536, 'name' => 'En tarjeta']);
igual(200, $r->status, 'test_grupo_en_tarjeta: 200');
igual([null, '1', 'En tarjeta'], [$r->cuerpo['item']['boardId'] ?? null, $r->cuerpo['item']['cardId'] ?? null, $r->cuerpo['item']['name'] ?? null], 'test_grupo_en_tarjeta: item');
$gCard = $r->cuerpo['item']['id'];
igual(403, fx_llamar('POST', '/api/cards/1/custom-field-groups', 4, ['position' => 1, 'name' => 'x'])->status, 'test_grupo_en_tarjeta: viewer 403');
igual('Card not found', fx_llamar('POST', '/api/cards/1/custom-field-groups', 5, ['position' => 1, 'name' => 'x'])->cuerpo['message'] ?? null, 'test_grupo_en_tarjeta: sin membresía 404');
igual(404, fx_llamar('POST', '/api/cards/1/custom-field-groups', 3, ['position' => 1, 'baseCustomFieldGroupId' => '900'])->status, 'test_grupo_en_tarjeta: base ajena 404');
igual(200, fx_llamar('POST', '/api/cards/1/custom-field-groups', 3, ['position' => 1, 'baseCustomFieldGroupId' => $base])->status, 'test_grupo_en_tarjeta: con base');

// ---- editar ----
$r = fx_llamar('PATCH', "/api/custom-field-groups/$gCard", 3, ['name' => 'Nuevo', 'position' => 5]);
igual(['Nuevo', 5.0], [$r->cuerpo['item']['name'] ?? null, (float)($r->cuerpo['item']['position'] ?? 0)], 'test_grupo_editar: tarjeta');
igual(true, $cambios('customFieldGroupUpdate') >= 1, 'test_grupo_editar: emite customFieldGroupUpdate');
igual(403, fx_llamar('PATCH', "/api/custom-field-groups/$gCard", 4, ['name' => 'z'])->status, 'test_grupo_editar: viewer 403');
igual('Custom field group not found', fx_llamar('PATCH', "/api/custom-field-groups/$gCard", 5, ['name' => 'z'])->cuerpo['message'] ?? null, 'test_grupo_editar: sin membresía 404');

// ---- test_nombre_null_con_base_ok ----
igual(200, fx_llamar('PATCH', "/api/custom-field-groups/$gBoard", 3, ['name' => null])->status, 'test_nombre_null_con_base_ok: con base 200');
$r = fx_llamar('PATCH', "/api/custom-field-groups/$gCard", 3, ['name' => null]);
igual([422, 'Name must not be null'], [$r->status, $r->cuerpo['message'] ?? null], 'test_nombre_null_con_base_ok: sin base 422');
igual(400, fx_llamar('PATCH', "/api/custom-field-groups/$gCard", 3, ['name' => ''])->status, 'test_nombre_null_con_base_ok: vacío 400');

// ---- test_grupo_show_incluye_campos ----
fx_insertar('custom_field', ['id' => 701, 'custom_field_group_id' => $gCard, 'position' => 1, 'name' => 'Campo', 'show_on_front_of_card' => 0, 'created_at' => $fecha]);
fx_insertar('custom_field', ['id' => 702, 'custom_field_group_id' => $gBoard, 'position' => 1, 'name' => 'De board', 'show_on_front_of_card' => 0, 'created_at' => $fecha]);
fx_insertar('custom_field_value', ['id' => 801, 'card_id' => 1, 'custom_field_group_id' => $gCard, 'custom_field_id' => 701, 'content' => 'hola', 'created_at' => $fecha]);
$r = fx_llamar('GET', "/api/custom-field-groups/$gCard", 4);
igual(200, $r->status, 'test_grupo_show_incluye_campos: viewer ve');
igual(['701'], array_column($r->cuerpo['included']['customFields'] ?? [], 'id'), 'test_grupo_show_incluye_campos: campos');
igual(['801'], array_column($r->cuerpo['included']['customFieldValues'] ?? [], 'id'), 'test_grupo_show_incluye_campos: valores');
$r = fx_llamar('GET', "/api/custom-field-groups/$gBoard", 4);
igual([['702'], []], [array_column($r->cuerpo['included']['customFields'] ?? [], 'id'), $r->cuerpo['included']['customFieldValues'] ?? null], 'test_grupo_show_incluye_campos: de board sin valores');
igual(200, fx_llamar('GET', "/api/custom-field-groups/$gCard", 2)->status, 'test_grupo_show_incluye_campos: manager ve');
igual(404, fx_llamar('GET', "/api/custom-field-groups/$gCard", 5)->status, 'test_grupo_show_incluye_campos: sin acceso 404');
igual(200, fx_llamar('GET', "/api/custom-field-groups/$gCard", 1)->status, 'test_grupo_show_incluye_campos: admin en proyecto compartido');

// ---- borrar grupo ----
igual(403, fx_llamar('DELETE', "/api/custom-field-groups/$gCard", 4)->status, 'test_grupo_borrar: viewer 403');
igual(200, fx_llamar('DELETE', "/api/custom-field-groups/$gCard", 3)->status, 'test_grupo_borrar: 200');
igual([0, 0, 1], [$cuenta('custom_field', 'custom_field_group_id = ?', [$gCard]), $cuenta('custom_field_value', 'custom_field_group_id = ?', [$gCard]),
    $cuenta('custom_field', 'id = 702')], 'test_grupo_borrar: borra campos y valores del grupo');
igual(1, $cambios('customFieldGroupDelete'), 'test_grupo_borrar: emite customFieldGroupDelete');
igual(404, fx_llamar('DELETE', "/api/custom-field-groups/$gCard", 3)->status, 'test_grupo_borrar: de nuevo 404');

// ---- test_borrar_base_cascada ----
fx_insertar('custom_field', ['id' => 703, 'base_custom_field_group_id' => $base, 'position' => 1, 'name' => 'Base campo', 'show_on_front_of_card' => 0, 'created_at' => $fecha]);
$usan = array_column(q('SELECT id FROM custom_field_group WHERE base_custom_field_group_id = ?', [$base])->fetchAll(), 'id');
igual(true, count($usan) >= 2, 'test_borrar_base_cascada: hay grupos que usan la base');
fx_insertar('custom_field', ['id' => 704, 'custom_field_group_id' => $usan[0], 'position' => 1, 'name' => 'Copia', 'show_on_front_of_card' => 0, 'created_at' => $fecha]);
fx_insertar('custom_field_value', ['id' => 802, 'card_id' => 1, 'custom_field_group_id' => $usan[0], 'custom_field_id' => 704, 'content' => 'x', 'created_at' => $fecha]);
igual(200, fx_llamar('DELETE', "/api/base-custom-field-groups/$base", 2)->status, 'test_borrar_base_cascada: 200');
igual([0, 0, 0, 0, 0], [
    $cuenta('base_custom_field_group', 'id = ?', [$base]),
    $cuenta('custom_field', 'base_custom_field_group_id = ?', [$base]),
    $cuenta('custom_field_group', 'base_custom_field_group_id = ?', [$base]),
    $cuenta('custom_field', 'id = 704'),
    $cuenta('custom_field_value', 'id = 802'),
], 'test_borrar_base_cascada: base, sus campos, los grupos que la usan y sus campos/valores');
igual(1, $cuenta('base_custom_field_group', 'id = 900'), 'test_borrar_base_cascada: la de otro proyecto sigue');

// ============================================================
//  Campos y valores (custom-fields/*.js y custom-field-values/*.js de Planka)
// ============================================================
fx_usuario(6, 'boardUser');   // sin relación
fx_board(3, 10, 'B', 131072);
fx_membresia(32, 3, 10, 3, 'editor');
fx_lista(3, 3, 'active', 65536, 'Destino');

// ---- test_campo_en_grupo ----
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 65536, 'name' => 'Datos']);
$gb = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/custom-field-groups/$gb/custom-fields", 3, ['position' => 65536, 'name' => 'Teléfono', 'showOnFrontOfCard' => true]);
igual(200, $r->status, 'test_campo_en_grupo: crear 200');
igual([$gb, 'Teléfono', true], [$r->cuerpo['item']['customFieldGroupId'] ?? null, $r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['showOnFrontOfCard'] ?? null], 'test_campo_en_grupo: item');
$campoA = $r->cuerpo['item']['id'];
igual(1, $cambios('customFieldCreate'), 'test_campo_en_grupo: emite customFieldCreate');
$r = fx_llamar('POST', "/api/custom-field-groups/$gb/custom-fields", 3, ['position' => 65536, 'name' => 'Otro']);
$campoB = $r->cuerpo['item']['id'];
igual(403, fx_llamar('POST', "/api/custom-field-groups/$gb/custom-fields", 4, ['position' => 1, 'name' => 'x'])->status, 'test_campo_en_grupo: viewer 403');
igual(404, fx_llamar('POST', "/api/custom-field-groups/$gb/custom-fields", 6, ['position' => 1, 'name' => 'x'])->status, 'test_campo_en_grupo: sin acceso 404');
igual(404, fx_llamar('POST', '/api/custom-field-groups/999999/custom-fields', 3, ['position' => 1, 'name' => 'x'])->status, 'test_campo_en_grupo: grupo inexistente 404');
igual(400, fx_llamar('POST', "/api/custom-field-groups/$gb/custom-fields", 3, ['position' => 1])->status, 'test_campo_en_grupo: falta name 400');
$antesUpd = $cambios('customFieldUpdate');
$r = fx_llamar('PATCH', "/api/custom-fields/$campoA", 3, ['name' => 'Tel', 'showOnFrontOfCard' => false]);
igual([200, 'Tel', false], [$r->status, $r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['showOnFrontOfCard'] ?? null], 'test_campo_en_grupo: PATCH');
igual($antesUpd + 1, $cambios('customFieldUpdate'), 'test_campo_en_grupo: PATCH emite customFieldUpdate');
igual(403, fx_llamar('PATCH', "/api/custom-fields/$campoA", 4, ['name' => 'z'])->status, 'test_campo_en_grupo: PATCH viewer 403');
igual(404, fx_llamar('PATCH', "/api/custom-fields/$campoA", 6, ['name' => 'z'])->status, 'test_campo_en_grupo: PATCH sin acceso 404');
igual(404, fx_llamar('PATCH', '/api/custom-fields/999999', 3, ['name' => 'z'])->status, 'test_campo_en_grupo: PATCH inexistente 404');

// ---- test_campo_en_base_aparece_en_grupos ----
$r = fx_llamar('POST', '/api/projects/10/base-custom-field-groups', 2, ['name' => 'Base2']);
$base2 = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/base-custom-field-groups/$base2/custom-fields", 2, ['position' => 65536, 'name' => 'Empresa']);
igual(200, $r->status, 'test_campo_en_base_aparece_en_grupos: crear 200');
igual([$base2, null], [$r->cuerpo['item']['baseCustomFieldGroupId'] ?? null, array_key_exists('customFieldGroupId', $r->cuerpo['item']) ? $r->cuerpo['item']['customFieldGroupId'] : 'x'], 'test_campo_en_base_aparece_en_grupos: item en la base');
$campoBase = $r->cuerpo['item']['id'];
igual(404, fx_llamar('POST', "/api/base-custom-field-groups/$base2/custom-fields", 3, ['position' => 1, 'name' => 'x'])->status, 'test_campo_en_base_aparece_en_grupos: no manager 404');
igual(404, fx_llamar('POST', '/api/base-custom-field-groups/999999/custom-fields', 2, ['position' => 1, 'name' => 'x'])->status, 'test_campo_en_base_aparece_en_grupos: base inexistente 404');
$r = fx_llamar('GET', '/api/projects/10', 2);
ok(in_array($campoBase, array_column($r->cuerpo['included']['customFields'] ?? [], 'id'), true), 'test_campo_en_base_aparece_en_grupos: aparece en el proyecto');
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 131072, 'baseCustomFieldGroupId' => $base2]);
$gDeBase = $r->cuerpo['item']['id'];
igual(200, fx_llamar('PATCH', "/api/custom-fields/$campoBase", 2, ['name' => 'Empresa X'])->status, 'test_campo_en_base_aparece_en_grupos: PATCH manager');
igual(404, fx_llamar('PATCH', "/api/custom-fields/$campoBase", 3, ['name' => 'Y'])->status, 'test_campo_en_base_aparece_en_grupos: PATCH de base por no manager 404');
igual(200, fx_llamar('PATCH', "/api/cards/1/custom-field-values/customFieldGroupId:$gDeBase:customFieldId:$campoBase", 3, ['content' => 'ACME'])->status, 'test_campo_en_base_aparece_en_grupos: valor sobre campo de la base');

// ---- test_valor_upsert ----
$ruta = "/api/cards/1/custom-field-values/customFieldGroupId:$gb:customFieldId:$campoA";
$r = fx_llamar('PATCH', $ruta, 3, ['content' => 'uno']);
igual([200, 'uno', '1', $gb, $campoA], [$r->status, $r->cuerpo['item']['content'] ?? null, $r->cuerpo['item']['cardId'] ?? null,
    $r->cuerpo['item']['customFieldGroupId'] ?? null, $r->cuerpo['item']['customFieldId'] ?? null], 'test_valor_upsert: primer PATCH crea');
$antesVal = $cambios('customFieldValueUpdate');
$r = fx_llamar('PATCH', $ruta, 3, ['content' => 'dos']);
igual(200, $r->status, 'test_valor_upsert: segundo PATCH 200');
igual([1, 'dos'], [$cuenta('custom_field_value', 'card_id = 1 AND custom_field_group_id = ? AND custom_field_id = ?', [$gb, $campoA]),
    qv('SELECT content FROM custom_field_value WHERE card_id = 1 AND custom_field_group_id = ? AND custom_field_id = ?', [$gb, $campoA])], 'test_valor_upsert: una sola fila con el último content');
igual($antesVal + 1, $cambios('customFieldValueUpdate'), 'test_valor_upsert: emite customFieldValueUpdate cada vez');
igual(403, fx_llamar('PATCH', $ruta, 4, ['content' => 'z'])->status, 'test_valor_upsert: viewer 403');
igual(404, fx_llamar('PATCH', $ruta, 6, ['content' => 'z'])->status, 'test_valor_upsert: sin acceso 404');
igual(400, fx_llamar('PATCH', $ruta, 3, ['content' => str_repeat('a', 513)])->status, 'test_valor_upsert: content > 512 es 400');
igual(400, fx_llamar('PATCH', $ruta, 3, [])->status, 'test_valor_upsert: falta content 400');

// ---- test_valor_campo_de_otro_grupo_404 ----
$r = fx_llamar('POST', '/api/boards/1/custom-field-groups', 3, ['position' => 262144, 'name' => 'Otro grupo']);
$gOtro = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/custom-field-groups/$gOtro/custom-fields", 3, ['position' => 1, 'name' => 'Ajeno']);
$campoOtro = $r->cuerpo['item']['id'];
$r = fx_llamar('PATCH', "/api/cards/1/custom-field-values/customFieldGroupId:$gb:customFieldId:$campoOtro", 3, ['content' => 'x']);
igual([404, 'Custom field not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_valor_campo_de_otro_grupo_404: campo de otro grupo');
$r = fx_llamar('PATCH', "/api/cards/1/custom-field-values/customFieldGroupId:$gb:customFieldId:999999", 3, ['content' => 'x']);
igual([404, 'Custom field not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_valor_campo_de_otro_grupo_404: campo inexistente');
$r = fx_llamar('PATCH', "/api/cards/1/custom-field-values/customFieldGroupId:999999:customFieldId:$campoA", 3, ['content' => 'x']);
igual([404, 'Custom field group not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_valor_campo_de_otro_grupo_404: grupo inexistente');
fx_card(2, 3, 3, 'Otra', 65536);
$r = fx_llamar('PATCH', "/api/cards/2/custom-field-values/customFieldGroupId:$gb:customFieldId:$campoA", 3, ['content' => 'x']);
igual([404, 'Custom field group not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_valor_campo_de_otro_grupo_404: grupo de otro board');
fx_card(3, 1, 1, 'Hermana', 131072);
$r = fx_llamar('POST', '/api/cards/3/custom-field-groups', 3, ['position' => 1, 'name' => 'De tarjeta']);
$gTarj = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/custom-field-groups/$gTarj/custom-fields", 3, ['position' => 1, 'name' => 'C']);
$campoTarj = $r->cuerpo['item']['id'];
igual(404, fx_llamar('PATCH', "/api/cards/1/custom-field-values/customFieldGroupId:$gTarj:customFieldId:$campoTarj", 3, ['content' => 'x'])->status, 'test_valor_campo_de_otro_grupo_404: grupo de otra tarjeta');
igual(200, fx_llamar('PATCH', "/api/cards/3/custom-field-values/customFieldGroupId:$gTarj:customFieldId:$campoTarj", 3, ['content' => 'x'])->status, 'test_valor_campo_de_otro_grupo_404: grupo de la propia tarjeta');

// ---- test_borrar_valor_inexistente_404 ----
$rutaOtro = "/api/cards/1/custom-field-values/customFieldGroupId:$gOtro:customFieldId:$campoOtro";
$r = fx_llamar('DELETE', $rutaOtro, 3);
igual([404, 'Custom field value not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_borrar_valor_inexistente_404: 404');
igual(403, fx_llamar('DELETE', $ruta, 4)->status, 'test_borrar_valor_inexistente_404: viewer 403');
igual(404, fx_llamar('DELETE', $ruta, 6)->status, 'test_borrar_valor_inexistente_404: sin acceso 404');
$r = fx_llamar('DELETE', $ruta, 3);
igual([200, 'dos'], [$r->status, $r->cuerpo['item']['content'] ?? null], 'test_borrar_valor_inexistente_404: borrar existente');
igual(1, $cambios('customFieldValueDelete'), 'test_borrar_valor_inexistente_404: emite customFieldValueDelete');
igual(404, fx_llamar('DELETE', $ruta, 3)->status, 'test_borrar_valor_inexistente_404: de nuevo 404');

// ---- borrar campo borra sus valores ----
fx_llamar('PATCH', $ruta, 3, ['content' => 'otra vez']);
igual(403, fx_llamar('DELETE', "/api/custom-fields/$campoA", 4)->status, 'test_campo_borrar: viewer 403');
igual(404, fx_llamar('DELETE', "/api/custom-fields/$campoA", 6)->status, 'test_campo_borrar: sin acceso 404');
$r = fx_llamar('DELETE', "/api/custom-fields/$campoA", 3);
igual(200, $r->status, 'test_campo_borrar: 200');
igual([0, 0], [$cuenta('custom_field', 'id = ?', [$campoA]), $cuenta('custom_field_value', 'custom_field_id = ?', [$campoA])], 'test_campo_borrar: borra el campo y sus valores');
igual(1, $cambios('customFieldDelete'), 'test_campo_borrar: emite customFieldDelete');
igual(404, fx_llamar('DELETE', "/api/custom-fields/$campoA", 3)->status, 'test_campo_borrar: de nuevo 404');
igual(404, fx_llamar('DELETE', "/api/custom-fields/$campoBase", 3)->status, 'test_campo_borrar: base por no manager 404');
igual(200, fx_llamar('DELETE', "/api/custom-fields/$campoBase", 2)->status, 'test_campo_borrar: base por manager 200');
igual(0, $cuenta('custom_field_value', 'custom_field_id = ?', [$campoBase]), 'test_campo_borrar: borrar campo de base borra sus valores');

// ---- test_mover_tarjeta_conserva_valores ----
fx_llamar('PATCH', "/api/cards/1/custom-field-values/customFieldGroupId:$gb:customFieldId:$campoB", 3, ['content' => 'persiste']);
$r = fx_llamar('PATCH', '/api/cards/1', 3, ['boardId' => '3', 'listId' => '3', 'position' => 65536]);
igual(200, $r->status, 'test_mover_tarjeta_conserva_valores: mover 200');
$r = fx_llamar('GET', '/api/cards/1', 3);
igual(['persiste'], array_column($r->cuerpo['included']['customFieldValues'] ?? [], 'content'), 'test_mover_tarjeta_conserva_valores: se ve en la tarjeta');
