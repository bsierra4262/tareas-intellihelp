<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../permisos.php';

// ============================================================
//  GET /api/projects — proyectos accesibles del usuario (api/controllers/projects/index.js de Planka).
//  Manager: proyecto completo. Admin: además los compartidos. Miembro: sólo sus boards.
// ============================================================

function api_proyectos_index(array $params): never {
    $u = usuario_api();
    $uid = (string)$u['id'];

    // Proyectos que maneja (orden por id de project_manager, como Planka)
    $managerIds = array_column(q('SELECT project_id FROM project_manager WHERE user_id = ? ORDER BY id', [$uid])->fetchAll(), 'project_id');
    $totalmenteVisibles = $managerIds;

    $compartidos = [];
    if (es_admin($u)) {
        $sql = 'SELECT * FROM project WHERE owner_project_manager_id IS NULL';
        if ($managerIds !== []) { $sql .= ' AND id NOT IN (' . marcas(count($managerIds)) . ')'; }
        $compartidos = q($sql . ' ORDER BY id', $managerIds)->fetchAll();
        array_push($totalmenteVisibles, ...array_column($compartidos, 'id'));
    }

    // Boards donde es miembro, de proyectos que no ve completos
    $membresias = q('SELECT * FROM board_membership WHERE user_id = ? ORDER BY id', [$uid])->fetchAll();
    $boardsMiembro = filas_en('board', 'id', array_column($membresias, 'board_id'));
    $boardsMiembro = array_values(array_filter($boardsMiembro, fn($b) => !in_array($b['project_id'], $totalmenteVisibles)));

    $proyectoIds = [...$managerIds, ...unicos(array_column($boardsMiembro, 'project_id'))];
    $proyectos = filas_en('project', 'id', $proyectoIds);
    array_push($proyectos, ...$compartidos);
    array_push($proyectoIds, ...array_column($compartidos, 'id'));

    $boards = [...filas_en('board', 'project_id', $totalmenteVisibles, 'position, id'), ...$boardsMiembro];

    $favoritos = array_flip(array_column(
        $proyectoIds === [] ? [] : q('SELECT project_id FROM project_favorite WHERE user_id = ? AND project_id IN (' . marcas(count($proyectoIds)) . ')',
            [$uid, ...$proyectoIds])->fetchAll(), 'project_id'));

    $managers = filas_en('project_manager', 'project_id', $proyectoIds);
    $imagenes = filas_en('background_image', 'project_id', $proyectoIds);
    $grupos = filas_en('base_custom_field_group', 'project_id', $proyectoIds);
    $campos = filas_en('custom_field', 'base_custom_field_group_id', array_column($grupos, 'id'), 'position, id');

    $servicios = [];
    if ($managerIds !== []) {
        $boardsDeManager = array_column(array_filter($boards, fn($b) => in_array($b['project_id'], $managerIds)), 'id');
        $servicios = filas_en('notification_service', 'board_id', $boardsDeManager);
    }

    $items = array_map(function ($p) use ($favoritos) {
        $x = presentar('project', $p);
        $x['isFavorite'] = isset($favoritos[$p['id']]);
        return $x;
    }, $proyectos);

    json(200, [
        'items' => $items,
        'included' => [
            'projectManagers' => presentar_filas('project_manager', $managers),
            'baseCustomFieldGroups' => presentar_filas('base_custom_field_group', $grupos),
            'boards' => presentar_filas('board', $boards),
            'boardMemberships' => presentar_filas('board_membership', $membresias),
            'customFields' => presentar_filas('custom_field', $campos),
            'notificationServices' => presentar_filas('notification_service', $servicios),
            'users' => usuarios_presentados(array_column($managers, 'user_id'), $u),
            'backgroundImages' => array_map('presentar_background_image', $imagenes),
        ],
    ]);
}
