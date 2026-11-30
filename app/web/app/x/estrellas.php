<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  Estrellas de tablero (Planka sólo tiene proyectos favoritos). Son personales: no van a /changes.
// ============================================================

const X_ESTRELLA_SALTO = 65536;

/** star {boardId, position}. */
function x_presentar_estrella(array $fila): array {
    return ['boardId' => (string)$fila['board_id'], 'position' => (float)$fila['posicion']];
}

/** GET /api/x/stars — las mías, sólo de tableros que todavía veo, por posición. */
function api_x_estrellas_index(array $params): never {
    $u = usuario_api();
    $filas = q('SELECT * FROM x_estrella WHERE user_id = ? ORDER BY posicion, board_id', [$u['id']])->fetchAll();
    $visibles = array_values(array_filter($filas, fn($f) => puede_ver_board($u, (string)$f['board_id'])));
    json(200, ['items' => array_map('x_presentar_estrella', $visibles)]);
}

/** PUT /api/x/boards/:id/star {position?} — idempotente; sin position, al final (o la que ya tenía). */
function api_x_estrella_poner(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_ver($u, $id);
    $in = leer_entrada([], ['position' => ['tipo' => 'number', 'min' => 0]]);

    $actual = q1('SELECT * FROM x_estrella WHERE user_id = ? AND board_id = ?', [$u['id'], $id]);
    if ($actual === null) {
        $pos = $in['position'] ?? ((float)(qv('SELECT MAX(posicion) FROM x_estrella WHERE user_id = ?', [$u['id']]) ?? 0) + X_ESTRELLA_SALTO);
        q('INSERT INTO x_estrella (user_id, board_id, posicion, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP(3))
           ON DUPLICATE KEY UPDATE posicion = posicion', [$u['id'], $id, $pos]);
    } elseif (array_key_exists('position', $in)) {
        q('UPDATE x_estrella SET posicion = ? WHERE user_id = ? AND board_id = ?', [$in['position'], $u['id'], $id]);
    }
    json(200, ['item' => x_presentar_estrella(q1('SELECT * FROM x_estrella WHERE user_id = ? AND board_id = ?', [$u['id'], $id]))]);
}

/** DELETE /api/x/boards/:id/star */
function api_x_estrella_quitar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_ver($u, $id);
    q('DELETE FROM x_estrella WHERE user_id = ? AND board_id = ?', [$u['id'], $id]);
    json(200, ['item' => ['boardId' => $id]]);
}
