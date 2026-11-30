<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../api/etiquetas.php';   // COLORES_ETIQUETA

// ============================================================
//  xCard: fecha de inicio, color de portada y plantilla de una tarjeta (tabla x_tarjeta).
// ============================================================

/** xCard {id, cardId, startDate, coverColor, isTemplate} de una fila de x_tarjeta (o los valores por defecto). */
function x_presentar_tarjeta(string $cardId, ?array $fila): array {
    return [
        'id' => $cardId, 'cardId' => $cardId,
        'startDate' => fecha_iso($fila['fecha_inicio'] ?? null),
        'coverColor' => $fila['color_portada'] ?? null,
        'isTemplate' => (bool)($fila['es_plantilla'] ?? false),
    ];
}

/** xCards de las tarjetas $cardIds que tienen fila. */
function x_tarjetas_de(array $cardIds): array {
    return array_map(fn($f) => x_presentar_tarjeta((string)$f['card_id'], $f), filas_en('x_tarjeta', 'card_id', $cardIds, 'card_id'));
}

/** PATCH /api/x/cards/:id {startDate?: iso|null, coverColor?: color de etiqueta|null, isTemplate?: bool} */
function api_x_tarjeta_actualizar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    $boardId = x_board_de('card', $id);
    if ($boardId === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    x_exigir_editar($u, $boardId);
    $in = leer_entrada([], [
        'startDate' => ['tipo' => 'fecha', 'nulo' => true],
        'coverColor' => ['en' => COLORES_ETIQUETA, 'nulo' => true],
        'isTemplate' => ['tipo' => 'boolean'],
    ]);

    $sets = [];
    $valores = [];
    if (array_key_exists('startDate', $in)) { $sets[] = 'fecha_inicio = ?'; $valores[] = $in['startDate'] === null ? null : fecha_a_db($in['startDate']); }
    if (array_key_exists('coverColor', $in)) { $sets[] = 'color_portada = ?'; $valores[] = $in['coverColor']; }
    if (array_key_exists('isTemplate', $in)) { $sets[] = 'es_plantilla = ?'; $valores[] = (int)$in['isTemplate']; }
    if ($sets !== []) {
        q('INSERT IGNORE INTO x_tarjeta (card_id) VALUES (?)', [$id]);
        q('UPDATE x_tarjeta SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP(3) WHERE card_id = ?', [...$valores, $id]);
    }
    $item = x_presentar_tarjeta($id, q1('SELECT * FROM x_tarjeta WHERE card_id = ?', [$id]));
    if ($sets !== []) { x_registrar_cambio($boardId, 'card', $id, $item); }
    json(200, ['item' => $item]);
}
