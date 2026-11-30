<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';

// ============================================================
//  Listas (api/controllers/lists/{create,update}.js de Planka).
//  Sólo se crean/editan listas kanban (active y closed); archive y trash las crea el board.
// ============================================================

const LISTAS_KANBAN = ['active', 'closed'];
const COLORES_LISTA = ['berry-red', 'pumpkin-orange', 'lagoon-blue', 'pink-tulip', 'light-mud',
    'orange-peel', 'bright-moss', 'antique-blue', 'dark-granite', 'turquoise-sea'];

/** Listas kanban del board (por position, id), sin la $excepto. */
function listas_kanban(string $boardId, ?string $excepto = null): array {
    $filas = filas_en('list', 'board_id', [$boardId], 'position, id');
    return array_values(array_filter($filas, fn($l) => in_array($l['type'], LISTAS_KANBAN, true) && (string)$l['id'] !== $excepto));
}

/** POST /api/boards/:boardId/lists. El color del request se ignora al crear (Planka no lo toma). */
function api_lista_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'type' => ['en' => LISTAS_KANBAN, 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
    ]);
    $camino = camino_board($in['boardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    exigir_editor($u, $in['boardId'], 'Board not found');

    $id = nuevo_id();
    en_transaccion(function () use ($in, $id) {
        $lugar = insertar_en_posicion((float)$in['position'], listas_kanban($in['boardId']));
        aplicar_reposiciones('list', $lugar['repositions']);
        insertar_fila('list', ['id' => $id, 'board_id' => $in['boardId'], 'type' => $in['type'],
            'position' => $lugar['position'], 'name' => $in['name']]);
    });
    json(200, ['item' => presentar('list', q1('SELECT * FROM list WHERE id = ?', [$id]))]);
}

/**
 * PATCH /api/lists/:id — name, type, position, color. (El boardId para mover la lista a otro board
 * no se usa en ITHOS: se ignora.)
 */
function api_lista_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'type' => ['en' => LISTAS_KANBAN],
        'position' => ['tipo' => 'number', 'min' => 0],
        'name' => ['noVacio' => true, 'max' => 128],
        'color' => ['en' => COLORES_LISTA, 'nulo' => true],
    ]);
    $camino = camino_lista($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $lista = $camino['list'];
    $m = membresia_board((string)$u['id'], (string)$lista['board_id']);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    if (!in_array($lista['type'], LISTAS_KANBAN, true) || $m['role'] !== 'editor') {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    $valores = array_intersect_key($in, array_flip(['type', 'position', 'name', 'color']));
    $fila = en_transaccion(function () use ($in, $lista, &$valores) {
        if (isset($valores['position'])) {
            $lugar = insertar_en_posicion((float)$valores['position'], listas_kanban((string)$lista['board_id'], (string)$lista['id']));
            aplicar_reposiciones('list', $lugar['repositions']);
            $valores['position'] = $lugar['position'];
        }
        $fila = actualizar_fila('list', $in['id'], $valores);
        // active <-> closed: las tarjetas de la lista se cierran/reabren y sus tareas vinculadas se completan/descompletan
        if (isset($valores['type']) && $valores['type'] !== $lista['type']) {
            $cerrada = $valores['type'] === 'closed';
            q('UPDATE card SET is_closed = ?, updated_at = UTC_TIMESTAMP(3) WHERE list_id = ?', [(int)$cerrada, $lista['id']]);
            $tarjetas = ids_en('card', 'list_id', [(string)$lista['id']]);
            if ($tarjetas !== []) {
                q('UPDATE task SET is_completed = ?, updated_at = UTC_TIMESTAMP(3) WHERE linked_card_id IN (' . marcas(count($tarjetas)) . ')', [(int)$cerrada, ...$tarjetas]);
            }
        }
        return $fila;
    });
    json(200, ['item' => presentar('list', $fila)]);
}
