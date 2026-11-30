<?php
declare(strict_types=1);

require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/api/escritura.php';

// ============================================================
//  Registro de actividad: la tabla `action` con los mismos tipos y formas de `data` que Planka
//  (createCard, moveCard, addMemberToCard). Es lo que muestra el historial de cada tarjeta.
// ============================================================

/**
 * Anota una acción de la tarjeta. $data tiene la forma de Planka según el tipo:
 *   createCard      {card: {name}, list: {id, type, name}}
 *   moveCard        {card: {name}, fromList: {id, type, name}, toList: {id, type, name}}
 *   addMemberToCard {user: {id, name}, card: {name}}
 * No abre transacción propia: llamarla fuera de una (el id sale de nuevo_id()).
 */
function registrar_accion(string $cardId, ?string $userId, string $tipo, array $data, string $boardId): void {
    insertar_fila('action', [
        'id' => nuevo_id(), 'card_id' => $cardId, 'user_id' => $userId,
        'type' => $tipo, 'data' => $data, 'board_id' => $boardId,
    ]);
    // TODO (Plan 3): notificar a suscriptores de la tarjeta/board (createCard, moveCard) y al miembro agregado
    // (addMemberToCard), y mandar a los servicios externos del board, como hace Planka en actions/create-one.
}
