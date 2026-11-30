<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  xList: lista archivada (Planka no archiva listas). La lista sigue existiendo para la API de Planka;
//  la interfaz la oculta. Con fila en x_lista = archivada; restaurar borra la fila.
// ============================================================

/** xList {id, listId, archivedAt, archivedByUserId}. */
function x_presentar_lista(string $listId, ?array $fila): array {
    return [
        'id' => $listId, 'listId' => $listId,
        'archivedAt' => fecha_iso($fila['archivada_at'] ?? null),
        'archivedByUserId' => isset($fila['archivada_por']) ? (string)$fila['archivada_por'] : null,
    ];
}

/** xLists de las listas $listIds archivadas. */
function x_listas_de(array $listIds): array {
    return array_map(fn($f) => x_presentar_lista((string)$f['list_id'], $f), filas_en('x_lista', 'list_id', $listIds, 'list_id'));
}

/** Lista editable por $u: [lista, boardId]. Sólo las kanban (active/closed): archive y trash son del sistema. */
function x_lista_editable(array $u, array $params): array {
    $id = x_id($params);
    $lista = q1('SELECT * FROM list WHERE id = ?', [$id]);
    if ($lista === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $boardId = (string)$lista['board_id'];
    x_exigir_editar($u, $boardId);
    if (!in_array($lista['type'], LISTAS_FINITAS, true)) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Only active or closed lists can be archived'); }
    return [$lista, $boardId];
}

/** POST /api/x/lists/:id/archive — si ya estaba archivada, conserva la fecha y quién la archivó. */
function api_x_lista_archivar(array $params): never {
    $u = usuario_api();
    [$lista, $boardId] = x_lista_editable($u, $params);
    $id = (string)$lista['id'];
    q('INSERT IGNORE INTO x_lista (list_id, archivada_at, archivada_por) VALUES (?, UTC_TIMESTAMP(3), ?)', [$id, $u['id']]);
    $item = x_presentar_lista($id, q1('SELECT * FROM x_lista WHERE list_id = ?', [$id]));
    x_registrar_cambio($boardId, 'list', $id, $item);
    json(200, ['item' => $item]);
}

/** POST /api/x/lists/:id/restore */
function api_x_lista_restaurar(array $params): never {
    $u = usuario_api();
    [$lista, $boardId] = x_lista_editable($u, $params);
    $id = (string)$lista['id'];
    q('DELETE FROM x_lista WHERE list_id = ?', [$id]);
    $item = x_presentar_lista($id, null);
    x_registrar_cambio($boardId, 'list', $id, $item);
    json(200, ['item' => $item]);
}
