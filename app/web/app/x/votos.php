<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/extras.php';

// ============================================================
//  Votos en tarjetas (tabla x_voto). Se vota si el tablero tiene voting 'members' (x_tablero.votos = 'miembros');
//  votar requiere sólo VER el tablero: los lectores también votan, como en Trello.
//  xVote {id: "<cardId>:<userId>", cardId, userId, boardId, createdAt}; extras de GET /api/x/boards/:id: `votes`.
// ============================================================

function x_presentar_voto(array $f): array {
    $cardId = (string)$f['card_id'];
    $userId = (string)$f['user_id'];
    return ['id' => "$cardId:$userId", 'cardId' => $cardId, 'userId' => $userId, 'boardId' => (string)$f['board_id'],
        'createdAt' => fecha_iso($f['created_at'])];
}

/** Votos de las tarjetas del tablero (también las archivadas o en la papelera). */
function x_votos_de_tablero(string $boardId): array {
    $filas = q('SELECT v.card_id, v.user_id, v.created_at, c.board_id FROM x_voto v JOIN card c ON c.id = v.card_id
                WHERE c.board_id = ? ORDER BY v.card_id, v.user_id', [$boardId])->fetchAll();
    return array_map('x_presentar_voto', $filas);
}

x_extras_registrar('votes', fn(string $boardId, array $u) => x_votos_de_tablero($boardId));

/**
 * Comprobaciones comunes de votar y quitar el voto: tarjeta que existe y se ve (si no, 404) en un tablero con los
 * votos activados (si no, 403). Devuelve [usuario, cardId, boardId].
 */
function x_voto_preparar(array $params): array {
    $u = usuario_api();
    $id = x_id($params);
    $boardId = x_board_de('card', $id);
    if ($boardId === null || !puede_ver_board($u, $boardId)) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    if ((qv('SELECT votos FROM x_tablero WHERE board_id = ?', [$boardId]) ?? 'desactivados') !== 'miembros') {
        error_api(403, 'E_FORBIDDEN', 'Voting is disabled on this board');
    }
    return [$u, $id, $boardId];
}

/** POST /api/x/cards/:id/vote — idempotente: votar dos veces deja un voto (y un solo aviso). */
function api_x_votar(array $params): never {
    [$u, $id, $boardId] = x_voto_preparar($params);
    $uid = (string)$u['id'];
    $nuevo = q('INSERT IGNORE INTO x_voto (card_id, user_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(3))', [$id, $uid])->rowCount() > 0;
    $f = q1('SELECT card_id, user_id, created_at, ? AS board_id FROM x_voto WHERE card_id = ? AND user_id = ?', [$boardId, $id, $uid]);
    $item = x_presentar_voto($f);
    if ($nuevo) { x_registrar_cambio($boardId, 'vote', $item['id'], $item); }
    json(200, ['item' => $item]);
}

/** DELETE /api/x/cards/:id/vote — idempotente: sin voto no hace nada (ni avisa). */
function api_x_quitar_voto(array $params): never {
    [$u, $id, $boardId] = x_voto_preparar($params);
    $uid = (string)$u['id'];
    $item = ['id' => "$id:$uid", 'cardId' => $id, 'userId' => $uid, 'boardId' => $boardId];
    if (q('DELETE FROM x_voto WHERE card_id = ? AND user_id = ?', [$id, $uid])->rowCount() > 0) {
        x_registrar_cambio($boardId, 'vote', $item['id'], null);
    }
    json(200, ['item' => $item]);
}
