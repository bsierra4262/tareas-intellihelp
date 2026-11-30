<?php
declare(strict_types=1);

require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/api/escritura.php';
require_once __DIR__ . '/eventos.php';
require_once __DIR__ . '/notificaciones.php';
require_once __DIR__ . '/x/automatizacion/motor.php';

// ============================================================
//  Registro de actividad: la tabla `action` con los mismos tipos y formas de `data` que Planka
//  (createCard, moveCard, addMemberToCard). Es lo que muestra el historial de cada tarjeta.
// ============================================================

/**
 * Anota una acción de la tarjeta y devuelve su fila de `action`. $data tiene la forma de Planka según el tipo:
 *   createCard      {card: {name}, list: {id, type, name}}
 *   moveCard        {card: {name}, fromList: {id, type, name}, toList: {id, type, name}}
 *   addMemberToCard {user: {id, name}, card: {name}}
 *   removeMemberFromCard {user: {id, name}, card: {name}}   (no notifica)
 * Después anota el evento actionCreate y notifica (notificar_accion). No abre transacción propia: llamarla
 * fuera de una, ya con la escritura confirmada (el id sale de nuevo_id()). Solo el INSERT puede tirar.
 */
function registrar_accion(string $cardId, ?string $userId, string $tipo, array $data, string $boardId): array {
    $id = nuevo_id();
    insertar_fila('action', [
        'id' => $id, 'card_id' => $cardId, 'user_id' => $userId,
        'type' => $tipo, 'data' => $data, 'board_id' => $boardId,
    ]);
    $accion = q1('SELECT * FROM action WHERE id = ?', [$id]);

    try {
        $actor = $userId !== null ? q1('SELECT * FROM user_account WHERE id = ?', [$userId]) : null;
        $card = q1('SELECT * FROM card WHERE id = ?', [$cardId]);
        $board = q1('SELECT * FROM board WHERE id = ?', [$boardId]);
        if ($actor === null || $card === null || $board === null) { return $accion; }
        $proyecto = q1('SELECT * FROM project WHERE id = ?', [$board['project_id']]);
        $lista = q1('SELECT * FROM list WHERE id = ?', [$card['list_id']]);
        emitir_evento('actionCreate', ['item' => presentar('action', $accion), 'included' => [
            'projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)],
            'lists' => [presentar('list', $lista)], 'cards' => [presentar('card', $card)],
        ]], null, $actor, ['boards' => [$boardId], 'project' => null, 'users' => []]);
        notificar_accion($accion, $actor, $card, $board);
    } catch (Throwable $e) {
        error_log("registrar_accion($tipo): falló el aviso de la acción: " . $e->getMessage());
    }
    if ($userId !== null) { x_evento_de_accion($tipo, $data, $cardId, $boardId, $userId); }
    return $accion;
}

/**
 * Evento de automatización de una acción (ruling P13): createCard -> tarjeta_creada, moveCard -> tarjeta_movida,
 * addMemberToCard -> miembro_agregado, completeTask -> checklist_completa (sólo si quedó hecha toda esa checklist).
 * x_evento nunca tira.
 */
function x_evento_de_accion(string $tipo, array $data, string $cardId, string $boardId, string $userId): void {
    try {
        [$evento, $datos] = match ($tipo) {
            'createCard' => ['tarjeta_creada', ['listId' => (string)($data['list']['id'] ?? '')]],
            'moveCard' => ['tarjeta_movida', ['fromListId' => (string)($data['fromList']['id'] ?? ''), 'toListId' => (string)($data['toList']['id'] ?? '')]],
            'addMemberToCard' => ['miembro_agregado', ['userId' => (string)($data['user']['id'] ?? '')]],
            'completeTask' => ['checklist_completa', ['taskListId' => (string)qv('SELECT task_list_id FROM task WHERE id = ?', [$data['task']['id'] ?? '0'])]],
            default => [null, []],
        };
        if ($evento === null) { return; }
        if ($evento === 'checklist_completa'
            && ($datos['taskListId'] === '' || qv('SELECT 1 FROM task WHERE task_list_id = ? AND is_completed = 0 LIMIT 1', [$datos['taskListId']]) !== null)) {
            return;
        }
        x_evento($evento, $boardId, $cardId, $datos, $userId);
    } catch (Throwable $e) {
        error_log("x_evento_de_accion($tipo): " . $e->getMessage());
    }
}
