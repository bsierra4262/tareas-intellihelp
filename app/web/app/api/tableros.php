<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';

// ============================================================
//  GET /api/boards/:id — el board con todo lo que cuelga (api/controllers/boards/show.js de Planka).
//  Sin acceso responde igual que si no existiera (404 "Board not found"), para no filtrar su existencia.
//  Sólo trae tarjetas de listas finitas (active/closed); las de archive/trash no.
// ============================================================

const LISTAS_FINITAS = ['active', 'closed'];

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
