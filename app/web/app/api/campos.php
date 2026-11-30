<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  Grupos de campos personalizados: los base del proyecto (base-custom-field-groups/*.js)
//  y los de un board o una tarjeta (custom-field-groups/*.js de Planka).
// ============================================================

/** Alcance de los eventos de un grupo base: todo el proyecto (sus managers y miembros de sus boards). */
function alcance_proyecto_campos(string $proyectoId): array {
    return ['boards' => [], 'project' => $proyectoId, 'users' => []];
}

/** ['base' => fila, 'project' => fila] de un grupo base, o null. */
function camino_grupo_base(string $id): ?array {
    $b = q1('SELECT * FROM base_custom_field_group WHERE id = ?', [$id]);
    $p = $b === null ? null : q1('SELECT * FROM project WHERE id = ?', [$b['project_id']]);
    return $p === null ? null : ['base' => $b, 'project' => $p];
}

/** Exige ser manager del proyecto; si no, 404 con el mensaje (el "forbidden" de Planka). */
function exigir_manager_campos(array $u, array $proyecto, string $noEncontrado): void {
    if (!es_manager((string)$u['id'], (string)$proyecto['id'])) { error_api(404, 'E_NOT_FOUND', $noEncontrado); }
}

/** POST /api/projects/:projectId/base-custom-field-groups {name} */
function api_grupo_base_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'projectId' => ['tipo' => 'id', 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
    ]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['projectId']]);
    if ($proyecto === null) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
    exigir_manager_campos($u, $proyecto, 'Project not found');

    $id = nuevo_id();
    insertar_fila('base_custom_field_group', ['id' => $id, 'project_id' => $in['projectId'], 'name' => $in['name']]);
    $item = presentar('base_custom_field_group', q1('SELECT * FROM base_custom_field_group WHERE id = ?', [$id]));
    emitir_evento('baseCustomFieldGroupCreate', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)]]],
        null, $u, alcance_proyecto_campos((string)$proyecto['id']));
    json(200, ['item' => $item]);
}

/** PATCH /api/base-custom-field-groups/:id {name?} */
function api_grupo_base_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'name' => ['max' => 128, 'noVacio' => true],
    ]);
    $camino = camino_grupo_base($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Base custom field group not found'); }
    ['base' => $base, 'project' => $proyecto] = $camino;
    exigir_manager_campos($u, $proyecto, 'Base custom field group not found');

    $fila = actualizar_fila('base_custom_field_group', $in['id'], array_intersect_key($in, ['name' => 1]));
    $item = presentar('base_custom_field_group', $fila);
    emitir_evento('baseCustomFieldGroupUpdate', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)]]],
        ['item' => presentar('base_custom_field_group', $base)], $u, alcance_proyecto_campos((string)$proyecto['id']));
    json(200, ['item' => $item]);
}

/**
 * DELETE /api/base-custom-field-groups/:id — como delete-related de Planka: borra sus campos, los grupos de boards
 * y tarjetas que la usan (con sus campos y valores) y la fila. Los grupos borrados no emiten evento propio.
 */
function api_grupo_base_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_grupo_base($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Base custom field group not found'); }
    ['base' => $base, 'project' => $proyecto] = $camino;
    exigir_manager_campos($u, $proyecto, 'Base custom field group not found');

    en_transaccion(function () use ($base) {
        $usan = ids_en('custom_field_group', 'base_custom_field_group_id', [(string)$base['id']]);
        borrar_en('custom_field_value', 'custom_field_group_id', $usan);
        borrar_en('custom_field', 'custom_field_group_id', $usan);
        borrar_en('custom_field_group', 'id', $usan);
        borrar_en('custom_field', 'base_custom_field_group_id', [(string)$base['id']]);
        q('DELETE FROM base_custom_field_group WHERE id = ?', [$base['id']]);
    });
    $item = presentar('base_custom_field_group', $base);
    emitir_evento('baseCustomFieldGroupDelete', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)]]],
        null, $u, alcance_proyecto_campos((string)$proyecto['id']));
    json(200, ['item' => $item]);
}

/** Grupo base del mismo proyecto, o 404; null si no se pidió. */
function grupo_base_del_proyecto(?string $baseId, array $proyecto): ?array {
    if ($baseId === null) { return null; }
    $b = q1('SELECT * FROM base_custom_field_group WHERE id = ? AND project_id = ?', [$baseId, $proyecto['id']]);
    if ($b === null) { error_api(404, 'E_NOT_FOUND', 'Base custom field group not found'); }
    return $b;
}

/** ['group', 'card'?, 'list'?, 'board', 'project'] de un grupo (de board o de tarjeta), o null. */
function camino_grupo_campos(string $id): ?array {
    $g = q1('SELECT * FROM custom_field_group WHERE id = ?', [$id]);
    if ($g === null) { return null; }
    if ($g['board_id'] !== null) {
        $c = camino_board((string)$g['board_id']);
        return $c === null ? null : ['group' => $g, ...$c];
    }
    $c = $g['card_id'] === null ? null : camino_tarjeta((string)$g['card_id']);
    return $c === null ? null : ['group' => $g, ...$c];
}

/** Lo que va en `included` del evento: proyecto y board, y lista y tarjeta si el grupo es de tarjeta. */
function incluidos_grupo_campos(array $camino): array {
    $inc = ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])]];
    if (isset($camino['card'])) {
        $inc['lists'] = [presentar('list', $camino['list'])];
        $inc['cards'] = [presentar('card', $camino['card'])];
    }
    return $inc;
}

/** Alcance de los eventos de un grupo de board o tarjeta: los suscriptos al board. */
function alcance_board_campos(array $camino): array {
    return ['boards' => [(string)$camino['board']['id']], 'project' => null, 'users' => []];
}

/** Crea un grupo de board ($donde='board') o de tarjeta ($donde='card'): comparten todo salvo el dueño. */
function crear_grupo_campos(array $params, string $donde): never {
    $u = usuario_api();
    $clave = $donde === 'board' ? 'boardId' : 'cardId';
    $in = leer_entrada($params, [
        $clave => ['tipo' => 'id', 'requerido' => true],
        'baseCustomFieldGroupId' => ['tipo' => 'id'],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 128, 'noVacio' => true, 'nulo' => true],
    ]);
    $camino = $donde === 'board' ? camino_board($in[$clave]) : camino_tarjeta($in[$clave]);
    $noEncontrado = $donde === 'board' ? 'Board not found' : 'Card not found';
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', $noEncontrado); }
    exigir_editor($u, (string)$camino['board']['id'], $noEncontrado);
    $base = grupo_base_del_proyecto($in['baseCustomFieldGroupId'] ?? null, $camino['project']);
    if ($base === null && ($in['name'] ?? null) === null) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Base custom field group or name must be present');
    }

    $id = nuevo_id();
    $reposiciones = [];
    en_transaccion(function () use ($in, $id, $donde, $clave, $base, &$reposiciones) {
        $lugar = insertar_en_posicion((float)$in['position'],
            filas_en('custom_field_group', "{$donde}_id", [$in[$clave]], 'position, id'));
        aplicar_reposiciones('custom_field_group', $lugar['repositions']);
        $reposiciones = $lugar['repositions'];
        insertar_fila('custom_field_group', ["{$donde}_id" => $in[$clave], 'id' => $id, 'position' => $lugar['position'],
            'base_custom_field_group_id' => $base['id'] ?? null, 'name' => $in['name'] ?? null]);
    });
    $alcance = alcance_board_campos($camino);
    foreach ($reposiciones as $r) {
        emitir_cambio('customFieldGroupUpdate', ['item' => ['id' => (string)$r['id'], 'position' => $r['position']]], $alcance);
    }
    $item = presentar('custom_field_group', q1('SELECT * FROM custom_field_group WHERE id = ?', [$id]));
    emitir_evento('customFieldGroupCreate', ['item' => $item, 'included' => incluidos_grupo_campos($camino)], null, $u, $alcance);
    json(200, ['item' => $item]);
}

/** POST /api/boards/:boardId/custom-field-groups {position, baseCustomFieldGroupId? | name?} */
function api_grupo_campos_crear_en_board(array $params): never { crear_grupo_campos($params, 'board'); }

/** POST /api/cards/:cardId/custom-field-groups {position, baseCustomFieldGroupId? | name?} */
function api_grupo_campos_crear_en_tarjeta(array $params): never { crear_grupo_campos($params, 'card'); }

/** GET /api/custom-field-groups/:id — con sus campos y, si es de tarjeta, sus valores. */
function api_grupo_campos_ver(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_grupo_campos($in['id']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['board']['id'])) {
        error_api(404, 'E_NOT_FOUND', 'Custom field group not found');
    }
    $valores = $camino['group']['card_id'] === null ? []
        : filas_en('custom_field_value', 'custom_field_group_id', [$in['id']]);
    json(200, ['item' => presentar('custom_field_group', $camino['group']), 'included' => [
        'customFields' => presentar_filas('custom_field', filas_en('custom_field', 'custom_field_group_id', [$in['id']], 'position, id')),
        'customFieldValues' => presentar_filas('custom_field_value', $valores),
    ]]);
}

/** PATCH /api/custom-field-groups/:id {position?, name?} — name null solo si el grupo tiene base. */
function api_grupo_campos_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0],
        'name' => ['max' => 128, 'noVacio' => true, 'nulo' => true],
    ]);
    $camino = camino_grupo_campos($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Custom field group not found'); }
    $grupo = $camino['group'];
    exigir_editor($u, (string)$camino['board']['id'], 'Custom field group not found');
    if ($grupo['base_custom_field_group_id'] === null && array_key_exists('name', $in) && $in['name'] === null) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Name must not be null');
    }

    $valores = array_intersect_key($in, array_flip(['position', 'name']));
    $reposiciones = [];
    $fila = en_transaccion(function () use ($grupo, &$valores, &$reposiciones) {
        if (isset($valores['position'])) {
            $col = $grupo['board_id'] !== null ? 'board_id' : 'card_id';
            $otros = array_values(array_filter(filas_en('custom_field_group', $col, [(string)$grupo[$col]], 'position, id'),
                fn($g) => (string)$g['id'] !== (string)$grupo['id']));
            $lugar = insertar_en_posicion((float)$valores['position'], $otros);
            aplicar_reposiciones('custom_field_group', $lugar['repositions']);
            $reposiciones = $lugar['repositions'];
            $valores['position'] = $lugar['position'];
        }
        return actualizar_fila('custom_field_group', (string)$grupo['id'], $valores);
    });
    $alcance = alcance_board_campos($camino);
    foreach ($reposiciones as $r) {
        emitir_cambio('customFieldGroupUpdate', ['item' => ['id' => (string)$r['id'], 'position' => $r['position']]], $alcance);
    }
    emitir_evento('customFieldGroupUpdate', ['item' => presentar('custom_field_group', $fila), 'included' => incluidos_grupo_campos($camino)],
        ['item' => presentar('custom_field_group', $grupo)], $u, $alcance);
    json(200, ['item' => presentar('custom_field_group', $fila)]);
}

/** DELETE /api/custom-field-groups/:id — borra también sus campos y valores. */
function api_grupo_campos_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_grupo_campos($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Custom field group not found'); }
    $grupo = $camino['group'];
    exigir_editor($u, (string)$camino['board']['id'], 'Custom field group not found');

    en_transaccion(function () use ($grupo) {
        borrar_en('custom_field_value', 'custom_field_group_id', [(string)$grupo['id']]);
        borrar_en('custom_field', 'custom_field_group_id', [(string)$grupo['id']]);
        q('DELETE FROM custom_field_group WHERE id = ?', [$grupo['id']]);
    });
    $item = presentar('custom_field_group', $grupo);
    emitir_evento('customFieldGroupDelete', ['item' => $item, 'included' => incluidos_grupo_campos($camino)], null, $u, alcance_board_campos($camino));
    json(200, ['item' => $item]);
}
