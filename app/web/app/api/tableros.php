<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/tarjetas.php';
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  GET /api/boards/:id — el board con todo lo que cuelga (api/controllers/boards/show.js de Planka).
//  Sin acceso responde igual que si no existiera (404 "Board not found"), para no filtrar su existencia.
//  Sólo trae tarjetas de listas finitas (active/closed); las de archive/trash no.
// ============================================================


function api_tablero_ver(array $params): never {
    $u = usuario_api();
    $id = exigir_id('id', (string)($params['id'] ?? ''));

    if (!puede_ver_board($u, $id)) {
        error_api(404, 'E_NOT_FOUND', 'Board not found');
    }
    $board = q1('SELECT * FROM board WHERE id = ?', [$id]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$board['project_id']]);

    $item = presentar('board', $board);
    $item['isSubscribed'] = q1('SELECT id FROM board_subscription WHERE board_id = ? AND user_id = ?', [$id, $u['id']]) !== null;

    $membresias = filas_en('board_membership', 'board_id', [$id]);
    $labels = filas_en('label', 'board_id', [$id], 'position, id');
    $listas = filas_en('list', 'board_id', [$id], 'position, id');
    $finitas = array_column(array_filter($listas, fn($l) => in_array($l['type'], LISTAS_FINITAS, true)), 'id');

    $cards = filas_en('card', 'list_id', $finitas, 'position, id');
    $cardIds = array_column($cards, 'id');
    $usuarioIds = [...array_column($membresias, 'user_id'), ...array_filter(array_column($cards, 'creator_user_id'), fn($x) => $x !== null)];

    $taskLists = filas_en('task_list', 'card_id', $cardIds, 'position, id');
    $tasks = filas_en('task', 'task_list_id', array_column($taskLists, 'id'), 'position, id');
    $gruposBoard = filas_en('custom_field_group', 'board_id', [$id], 'position, id');
    $gruposCard = filas_en('custom_field_group', 'card_id', $cardIds, 'position, id');
    $grupos = [...$gruposBoard, ...$gruposCard];

    $suscritas = array_flip(array_column(
        $cardIds === [] ? [] : q('SELECT card_id FROM card_subscription WHERE user_id = ? AND card_id IN (' . marcas(count($cardIds)) . ')',
            [$u['id'], ...$cardIds])->fetchAll(), 'card_id'));
    $cardsPresentadas = array_map(function ($c) use ($suscritas) {
        $x = presentar('card', $c);
        $x['isSubscribed'] = isset($suscritas[$c['id']]);
        return $x;
    }, $cards);

    json(200, [
        'item' => $item,
        'included' => [
            'boardMemberships' => presentar_filas('board_membership', $membresias),
            'labels' => presentar_filas('label', $labels),
            'lists' => presentar_filas('list', $listas),
            'cards' => $cardsPresentadas,
            'cardMemberships' => presentar_filas('card_membership', filas_en('card_membership', 'card_id', $cardIds)),
            'cardLabels' => presentar_filas('card_label', filas_en('card_label', 'card_id', $cardIds)),
            'taskLists' => presentar_filas('task_list', $taskLists),
            'tasks' => presentar_filas('task', $tasks),
            'customFieldGroups' => presentar_filas('custom_field_group', $grupos),
            'customFields' => presentar_filas('custom_field', filas_en('custom_field', 'custom_field_group_id', array_column($grupos, 'id'), 'position, id')),
            'customFieldValues' => presentar_filas('custom_field_value', filas_en('custom_field_value', 'card_id', $cardIds)),
            'users' => usuarios_presentados($usuarioIds, $u),
            'projects' => [presentar('project', $proyecto)],
            'attachments' => array_map('presentar_attachment', filas_en('attachment', 'card_id', $cardIds)),
        ],
    ]);
}

// ============================================================
//  POST /api/projects/:projectId/boards — crea el board con su membresía de editor para el creador
//  y las listas archive y trash (como Planka 2.x). Sólo un manager del proyecto.
// ============================================================

function api_tablero_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'projectId' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
    ]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['projectId']]);
    if ($proyecto === null || !es_manager((string)$u['id'], $in['projectId'])) {
        error_api(404, 'E_NOT_FOUND', 'Project not found');
    }

    $boardId = nuevo_id(); $membresiaId = nuevo_id(); $archivoId = nuevo_id(); $papeleraId = nuevo_id();
    en_transaccion(function () use ($in, $u, $boardId, $membresiaId, $archivoId, $papeleraId) {
        $lugar = insertar_en_posicion((float)$in['position'], filas_en('board', 'project_id', [$in['projectId']], 'position, id'));
        aplicar_reposiciones('board', $lugar['repositions']);
        insertar_fila('board', ['id' => $boardId, 'project_id' => $in['projectId'], 'position' => $lugar['position'], 'name' => $in['name'],
            'default_view' => 'kanban', 'default_card_type' => 'project', 'limit_card_types_to_default_one' => 0,
            'always_display_card_creator' => 0, 'expand_task_lists_by_default' => 0, 'display_card_ages' => 0]);
        insertar_fila('board_membership', ['id' => $membresiaId, 'project_id' => $in['projectId'], 'board_id' => $boardId,
            'user_id' => $u['id'], 'role' => 'editor']);
        insertar_fila('list', ['id' => $archivoId, 'board_id' => $boardId, 'type' => 'archive']);
        insertar_fila('list', ['id' => $papeleraId, 'board_id' => $boardId, 'type' => 'trash']);
    });
    $item = presentar('board', q1('SELECT * FROM board WHERE id = ?', [$boardId]));
    $membresia = presentar('board_membership', q1('SELECT * FROM board_membership WHERE id = ?', [$membresiaId]));
    emitir_evento('boardCreate', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)], 'boardMemberships' => [$membresia]]],
        null, $u, ['boards' => [$boardId], 'project' => $in['projectId'], 'users' => []]);
    json(200, [
        'item' => $item,
        'included' => ['boardMemberships' => [$membresia]],
    ]);
}

// ============================================================
//  DELETE /api/boards/:id — sólo un manager del proyecto. Borra todo lo que cuelga del board
//  (boards/delete-related de Planka). Las acciones de tarjetas se van con ellas; las que
//  queden sueltas del board pierden el board_id.
// ============================================================

function api_tablero_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_board($in['id']);
    if ($camino === null || !es_manager((string)$u['id'], (string)$camino['project']['id'])) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    $board = $camino['board'];
    $relacionados = usuarios_relacionados_board($in['id'], (string)$camino['project']['id']);   // antes de borrar las membresías

    en_transaccion(function () use ($in) {
        $listas = ids_en('list', 'board_id', [$in['id']]);
        $tarjetas = array_unique([...ids_en('card', 'list_id', $listas), ...ids_en('card', 'board_id', [$in['id']])]);
        borrar_tarjetas($tarjetas);
        borrar_en('list', 'id', $listas);
        q('DELETE FROM board_membership WHERE board_id = ?', [$in['id']]);
        q('DELETE FROM board_subscription WHERE board_id = ?', [$in['id']]);
        q('DELETE FROM label WHERE board_id = ?', [$in['id']]);
        q('DELETE FROM notification WHERE board_id = ?', [$in['id']]);
        q('DELETE FROM notification_service WHERE board_id = ?', [$in['id']]);
        $grupos = ids_en('custom_field_group', 'board_id', [$in['id']]);
        borrar_en('custom_field_value', 'custom_field_group_id', $grupos);
        borrar_en('custom_field', 'custom_field_group_id', $grupos);
        borrar_en('custom_field_group', 'id', $grupos);
        q('UPDATE action SET board_id = NULL WHERE board_id = ?', [$in['id']]);
        q('DELETE FROM board WHERE id = ?', [$in['id']]);
    });
    $item = presentar('board', $board);
    emitir_evento('boardDelete', ['item' => $item, 'included' => ['projects' => [presentar('project', $camino['project'])]]], null, $u,
        ['boards' => [$in['id']], 'project' => (string)$camino['project']['id'], 'users' => $relacionados]);
    json(200, ['item' => $item]);
}
