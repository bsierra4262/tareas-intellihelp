<?php
declare(strict_types=1);

require_once __DIR__ . '/../comun.php';
require_once __DIR__ . '/../../ids.php';
require_once __DIR__ . '/modelo.php';
require_once __DIR__ . '/motor.php';

// ============================================================
//  API de automatización (privada de la interfaz, fuera del OpenAPI público):
//    GET    /api/x/boards/:id/rules            {items: rule[]}             cualquiera que ve el tablero
//    POST   /api/x/boards/:id/rules            {type, name, trigger, actions} -> {item}     editor
//    PATCH  /api/x/rules/:id                   {name?, trigger?, actions?, isActive?} -> {item}   editor
//    DELETE /api/x/rules/:id                   {item}                       editor
//    POST   /api/x/rules/:id/run               {cardId?} -> {item: ruleRun} (sólo botones)  editor
//    GET    /api/x/rules/:id/runs?limit=50     {items: ruleRun[]}           cualquiera que ve el tablero
//  Quien cambia disparador o acciones pasa a ser su creador: las acciones corren como él (nadie hace actuar a otro).
//  Pausar, reactivar o renombrar no cambia de creador (salvo reactivar una cuyo creador ya no puede editar).
//  Los cambios salen por /changes como xRuleUpdate / xRuleDelete (sólo emitir_cambio, nunca webhooks).
// ============================================================

/** Fila de x_regla o 404. */
function x_regla_o_404(array $params): array {
    $r = q1('SELECT * FROM x_regla WHERE id = ?', [x_id($params)]);
    if ($r === null) { error_api(404, 'E_NOT_FOUND', 'Rule not found'); }
    return $r;
}

/** GET /api/x/boards/:id/rules */
function api_x_reglas_index(array $params): never {
    $u = usuario_api();
    $boardId = x_id($params);
    x_exigir_ver($u, $boardId);
    $filas = q('SELECT r.*, u.name AS creador_nombre FROM x_regla r LEFT JOIN user_account u ON u.id = r.creador_user_id
                WHERE r.board_id = ? ORDER BY r.tipo, r.created_at, r.id', [$boardId])->fetchAll();
    json(200, ['items' => array_map('x_presentar_regla', $filas)]);
}

/** POST /api/x/boards/:id/rules */
function api_x_regla_crear(array $params): never {
    $u = usuario_api();
    $boardId = x_id($params);
    x_exigir_editar($u, $boardId);
    $in = leer_entrada([], [
        'type' => ['en' => X_REGLA_TIPOS, 'requerido' => true],
        'name' => ['max' => 200, 'noVacio' => true, 'requerido' => true],
        'trigger' => ['tipo' => 'json', 'requerido' => true],
        'actions' => ['tipo' => 'json', 'requerido' => true],
    ]);
    [$disp, $acc] = x_regla_validar($in['type'], $in['trigger'], $in['actions'], $boardId);
    if ((int)qv('SELECT COUNT(*) FROM x_regla WHERE board_id = ?', [$boardId]) >= X_REGLAS_MAX_POR_TABLERO) {
        error_api(422, 'E_RULE_LIMIT', 'Too many rules in this board');   // código propio: la interfaz lo distingue
    }
    $id = nuevo_id();
    q('INSERT INTO x_regla (id, board_id, tipo, nombre, disparador, acciones, activa, creador_user_id, created_at, updated_at)
       VALUES (?, ?, ?, ?, ?, ?, 1, ?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3))',
        [$id, $boardId, $in['type'], trim($in['name']), x_json($disp), x_json($acc), $u['id']]);
    x_regla_responder($id);
}

/** PATCH /api/x/rules/:id */
function api_x_regla_actualizar(array $params): never {
    $u = usuario_api();
    $regla = x_regla_o_404($params);
    $boardId = (string)$regla['board_id'];
    x_exigir_editar($u, $boardId);
    $in = leer_entrada([], [
        'name' => ['max' => 200, 'noVacio' => true],
        'trigger' => ['tipo' => 'json'],
        'actions' => ['tipo' => 'json'],
        'isActive' => ['tipo' => 'boolean'],
    ]);
    $v = [];
    if (array_key_exists('name', $in)) { $v['nombre'] = trim($in['name']); }
    if (array_key_exists('trigger', $in) || array_key_exists('actions', $in)) {
        $v['creador_user_id'] = $u['id'];   // quien cambia lo que hace la regla pasa a ser su responsable
        [$disp, $acc] = x_regla_validar((string)$regla['tipo'],
            $in['trigger'] ?? json_decode((string)$regla['disparador'], true),
            $in['actions'] ?? json_decode((string)$regla['acciones'], true), $boardId);
        $v['disparador'] = x_json($disp);
        $v['acciones'] = x_json($acc);
    }
    if (array_key_exists('isActive', $in)) {
        $v['activa'] = (int)$in['isActive'];
        // Pausar o renombrar no cambia de responsable. Reactivar una regla cuyo responsable ya no puede editar el
        // tablero (la que se desactivó sola por eso) la adopta quien la reactiva: si no, volvería a fallar.
        $creador = $regla['creador_user_id'] === null ? null : usuario_activo((string)$regla['creador_user_id']);
        if ($in['isActive'] && ($creador === null || !puede_editar_board($creador, $boardId))) { $v['creador_user_id'] = $u['id']; }
    }
    if ($v === []) { x_regla_responder((string)$regla['id']); }
    $sets = implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($v)));
    q("UPDATE x_regla SET $sets, updated_at = UTC_TIMESTAMP(3) WHERE id = ?", [...array_values($v), $regla['id']]);
    x_regla_responder((string)$regla['id']);
}

/** DELETE /api/x/rules/:id */
function api_x_regla_borrar(array $params): never {
    $u = usuario_api();
    $regla = x_regla_o_404($params);
    x_exigir_editar($u, (string)$regla['board_id']);
    q('DELETE FROM x_regla WHERE id = ?', [$regla['id']]);
    x_registrar_cambio((string)$regla['board_id'], 'rule', (string)$regla['id'], null);
    json(200, ['item' => x_presentar_regla($regla)]);
}

/** POST /api/x/rules/:id/run {cardId?} — aprieta un botón: corre ya, y @actor es quien lo aprieta. */
function api_x_regla_correr(array $params): never {
    $u = usuario_api();
    $regla = x_regla_o_404($params);
    $boardId = (string)$regla['board_id'];
    x_exigir_editar($u, $boardId);
    if (!in_array($regla['tipo'], ['boton_tarjeta', 'boton_tablero'], true)) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Only buttons can be run');
    }
    if (!(int)$regla['activa']) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Rule is not active'); }
    $cardId = null;
    if ($regla['tipo'] === 'boton_tarjeta') {
        $cardId = leer_entrada([], ['cardId' => ['tipo' => 'id', 'requerido' => true]])['cardId'];
        if ((string)qv('SELECT board_id FROM card WHERE id = ?', [$cardId]) !== $boardId) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    }
    // Lo que hace el botón cuenta como el primer eslabón de la cadena (profundidad 1).
    $ej = x_regla_correr($regla, $cardId, ['actorId' => (string)$u['id']], 1);
    if ($ej === null) { error_api(500, 'E_INTERNAL', 'Rule run failed'); }
    json(200, ['item' => x_presentar_ejecucion($ej)]);
}

/** GET /api/x/rules/:id/runs?limit=50 — las más nuevas primero (1..200). */
function api_x_regla_ejecuciones(array $params): never {
    $u = usuario_api();
    $regla = x_regla_o_404($params);
    x_exigir_ver($u, (string)$regla['board_id']);
    $limite = $_GET['limit'] ?? '50';
    if (!is_string($limite) || !ctype_digit($limite) || (int)$limite < 1 || (int)$limite > 200) {
        parametros_invalidos(['Invalid "limit": Value must be an integer 1..200.']);
    }
    $filas = q('SELECT * FROM x_regla_ejecucion WHERE regla_id = ? ORDER BY id DESC LIMIT ' . (int)$limite, [$regla['id']])->fetchAll();
    json(200, ['items' => array_map('x_presentar_ejecucion', $filas)]);
}

/** Emite xRuleUpdate y responde {item}. */
function x_regla_responder(string $id): never {
    $fila = q1('SELECT * FROM x_regla WHERE id = ?', [$id]);
    $item = x_presentar_regla($fila);
    x_registrar_cambio((string)$fila['board_id'], 'rule', $id, $item);
    json(200, ['item' => $item]);
}

function x_json(array $v): string {
    return json_encode($v === [] ? new stdClass() : $v, JSON_UNESCAPED_UNICODE);
}
