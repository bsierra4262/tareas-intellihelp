<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../eventos.php';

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

// ============================================================
//  POST /api/projects — crea el proyecto; el que lo crea queda de project_manager y, si es privado,
//  también de dueño (owner_project_manager_id). Sólo admin o projectOwner (a los demás Planka les
//  contesta 404 pelado).
// ============================================================

function api_proyecto_crear(array $params): never {
    $u = usuario_api();
    if (!in_array($u['role'], ['admin', 'projectOwner'], true)) { no_encontrado_pelado(); }
    $in = leer_entrada($params, [
        'type' => ['en' => ['private', 'shared'], 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
        'description' => ['noVacio' => true, 'max' => 1024, 'nulo' => true],
    ]);

    $proyectoId = nuevo_id();
    $managerId = nuevo_id();
    $proyecto = en_transaccion(function () use ($in, $u, $proyectoId, $managerId) {
        insertar_fila('project', ['id' => $proyectoId, 'name' => $in['name'], 'description' => $in['description'] ?? null, 'is_hidden' => 0]);
        insertar_fila('project_manager', ['id' => $managerId, 'project_id' => $proyectoId, 'user_id' => $u['id']]);
        if ($in['type'] === 'private') {
            return actualizar_fila('project', $proyectoId, ['owner_project_manager_id' => $managerId]);
        }
        return q1('SELECT * FROM project WHERE id = ?', [$proyectoId]);
    });
    $item = presentar('project', $proyecto);
    emitir_evento('projectCreate', ['item' => $item], null, $u, ['boards' => [], 'project' => $proyectoId, 'users' => []]);
    json(200, [
        'item' => $item,
        'included' => ['projectManagers' => [presentar('project_manager', q1('SELECT * FROM project_manager WHERE id = ?', [$managerId]))]],
    ]);
}

// ============================================================
//  DELETE /api/projects/:id — sólo un manager, y sólo si no tiene boards (422 si tiene).
// ============================================================

function api_proyecto_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['id']]);
    if ($proyecto === null || !es_manager((string)$u['id'], $in['id'])) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
    if ((int)qv('SELECT COUNT(*) FROM board WHERE project_id = ?', [$in['id']]) > 0) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Must not have boards');
    }

    $relacionados = usuarios_relacionados_proyecto($in['id']);   // antes de borrar: después ya no hay a quién avisar
    en_transaccion(function () use ($in) {
        q('DELETE FROM project_favorite WHERE project_id = ?', [$in['id']]);
        q('DELETE FROM project_manager WHERE project_id = ?', [$in['id']]);
        q('DELETE FROM background_image WHERE project_id = ?', [$in['id']]);
        $grupos = ids_en('base_custom_field_group', 'project_id', [$in['id']]);
        borrar_en('custom_field', 'base_custom_field_group_id', $grupos);
        borrar_en('custom_field_group', 'base_custom_field_group_id', $grupos);
        borrar_en('base_custom_field_group', 'id', $grupos);
        q('DELETE FROM project WHERE id = ?', [$in['id']]);
    });
    // Las imágenes de fondo dejan su uploaded_file sin referencia: la limpieza de archivos es de otro plan.
    $item = presentar('project', $proyecto);
    emitir_evento('projectDelete', ['item' => $item], null, $u, ['boards' => [], 'project' => $in['id'], 'users' => $relacionados]);
    json(200, ['item' => $item]);
}
