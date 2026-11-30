<?php
declare(strict_types=1);

require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/api/escritura.php';
require_once __DIR__ . '/eventos.php';
require_once __DIR__ . '/notificaciones.php';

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
    return $accion;
}
