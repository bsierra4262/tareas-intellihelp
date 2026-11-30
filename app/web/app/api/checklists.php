<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../acciones.php';
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  Checklists (api/controllers/task-lists/*.js y tasks/*.js de Planka): las listas de tareas de una tarjeta
//  y sus tareas. Una tarea puede estar vinculada a otra tarjeta: toma su nombre y queda completa si la
//  tarjeta está cerrada.
// ============================================================

/** ['task_list', 'card', 'list', 'board', 'project'] de una lista de tareas, o null. */
function camino_lista_tareas(string $taskListId): ?array {
    $tl = q1('SELECT * FROM task_list WHERE id = ?', [$taskListId]);
    $c = $tl === null ? null : camino_tarjeta((string)$tl['card_id']);
    return $c === null ? null : ['task_list' => $tl, ...$c];
}

/** ['task', 'task_list', 'card', 'list', 'board', 'project'] de una tarea, o null. */
function camino_tarea(string $taskId): ?array {
    $t = q1('SELECT * FROM task WHERE id = ?', [$taskId]);
    $c = $t === null ? null : camino_lista_tareas((string)$t['task_list_id']);
    return $c === null ? null : ['task' => $t, ...$c];
}

/** Alcance de los eventos: los suscriptos al board. */
function alcance_board_checklist(string $boardId): array {
    return ['boards' => [$boardId], 'project' => null, 'users' => []];
}

/** `included` común de los eventos de checklist: proyecto, board, lista y tarjeta (más lo que se agregue). */
function incluidos_checklist(array $camino, array $extra = []): array {
    return ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])],
        'lists' => [presentar('list', $camino['list'])], 'cards' => [presentar('card', $camino['card'])], ...$extra];
}

/** Avisa (sin webhooks, como Planka) los registros que se corrieron para hacer lugar. */
function emitir_reposiciones_checklist(string $evento, array $reposiciones, array $alcance): void {
    foreach ($reposiciones as $r) {
        emitir_cambio($evento, ['item' => ['id' => (string)$r['id'], 'position' => $r['position']]], $alcance);
    }
}

/** Campos de la lista de tareas que se copian a la fila (nombre de la API => columna). */
const COLUMNAS_LISTA_TAREAS = ['position' => 'position', 'name' => 'name',
    'showOnFrontOfCard' => 'show_on_front_of_card', 'hideCompletedTasks' => 'hide_completed_tasks'];

/** POST /api/cards/:cardId/task-lists {position, name, showOnFrontOfCard?, hideCompletedTasks?} */
function api_lista_tareas_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'cardId' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
        'showOnFrontOfCard' => ['tipo' => 'boolean'],
        'hideCompletedTasks' => ['tipo' => 'boolean'],
    ]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    exigir_editor($u, (string)$camino['board']['id'], 'Card not found');
    $alcance = alcance_board_checklist((string)$camino['board']['id']);

    $id = nuevo_id();
    $reposiciones = [];
    en_transaccion(function () use ($in, $id, &$reposiciones) {
        $lugar = insertar_en_posicion((float)$in['position'], filas_en('task_list', 'card_id', [$in['cardId']], 'position, id'));
        aplicar_reposiciones('task_list', $lugar['repositions']);
        $reposiciones = $lugar['repositions'];
        insertar_fila('task_list', ['id' => $id, 'card_id' => $in['cardId'], 'position' => $lugar['position'],
            'name' => $in['name'], 'show_on_front_of_card' => $in['showOnFrontOfCard'] ?? true,
            'hide_completed_tasks' => $in['hideCompletedTasks'] ?? false]);
    });
    emitir_reposiciones_checklist('taskListUpdate', $reposiciones, $alcance);
    $item = presentar('task_list', q1('SELECT * FROM task_list WHERE id = ?', [$id]));
    emitir_evento('taskListCreate', ['item' => $item, 'included' => incluidos_checklist($camino)], null, $u, $alcance);
    json(200, ['item' => $item]);
}

/** GET /api/task-lists/:id → {item, included: {tasks}} */
function api_lista_tareas_ver(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_lista_tareas($in['id']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['board']['id'])) {
        error_api(404, 'E_NOT_FOUND', 'Task list not found');
    }
    json(200, ['item' => presentar('task_list', $camino['task_list']),
        'included' => ['tasks' => presentar_filas('task', filas_en('task', 'task_list_id', [$in['id']], 'position, id'))]]);
}

/** PATCH /api/task-lists/:id {position?, name?, showOnFrontOfCard?, hideCompletedTasks?} */
function api_lista_tareas_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0],
        'name' => ['max' => 128, 'noVacio' => true],
        'showOnFrontOfCard' => ['tipo' => 'boolean'],
        'hideCompletedTasks' => ['tipo' => 'boolean'],
    ]);
    $camino = camino_lista_tareas($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Task list not found'); }
    $anterior = $camino['task_list'];
    exigir_editor($u, (string)$camino['board']['id'], 'Task list not found');
    $alcance = alcance_board_checklist((string)$camino['board']['id']);

    $valores = [];
    foreach (COLUMNAS_LISTA_TAREAS as $campo => $columna) {
        if (array_key_exists($campo, $in)) { $valores[$columna] = $in[$campo]; }
    }
    $reposiciones = [];
    $fila = en_transaccion(function () use ($in, $anterior, &$valores, &$reposiciones) {
        if (isset($valores['position'])) {
            $otras = array_values(array_filter(filas_en('task_list', 'card_id', [(string)$anterior['card_id']], 'position, id'),
                fn($l) => (string)$l['id'] !== (string)$anterior['id']));
            $lugar = insertar_en_posicion((float)$valores['position'], $otras);
            aplicar_reposiciones('task_list', $lugar['repositions']);
            $reposiciones = $lugar['repositions'];
            $valores['position'] = $lugar['position'];
        }
        return actualizar_fila('task_list', $in['id'], $valores);
    });
    emitir_reposiciones_checklist('taskListUpdate', $reposiciones, $alcance);
    $item = presentar('task_list', $fila);
    emitir_evento('taskListUpdate', ['item' => $item, 'included' => incluidos_checklist($camino)],
        ['item' => presentar('task_list', $anterior)], $u, $alcance);
    json(200, ['item' => $item]);
}

/** DELETE /api/task-lists/:id — borra también sus tareas. */
function api_lista_tareas_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_lista_tareas($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Task list not found'); }
    exigir_editor($u, (string)$camino['board']['id'], 'Task list not found');

    en_transaccion(function () use ($in) {
        q('DELETE FROM task WHERE task_list_id = ?', [$in['id']]);
        q('DELETE FROM task_list WHERE id = ?', [$in['id']]);
    });
    $item = presentar('task_list', $camino['task_list']);
    emitir_evento('taskListDelete', ['item' => $item, 'included' => incluidos_checklist($camino)], null, $u,
        alcance_board_checklist((string)$camino['board']['id']));
    json(200, ['item' => $item]);
}

/** POST /api/task-lists/:taskListId/tasks {position, name? | linkedCardId?, isCompleted?} */
function api_tarea_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'taskListId' => ['tipo' => 'id', 'requerido' => true],
        'linkedCardId' => ['tipo' => 'id'],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 1024, 'noVacio' => true, 'nulo' => true],
        'isCompleted' => ['tipo' => 'boolean'],
    ]);
    $camino = camino_lista_tareas($in['taskListId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Task list not found'); }
    exigir_editor($u, (string)$camino['board']['id'], 'Task list not found');

    $vinculada = null;
    if (isset($in['linkedCardId'])) {
        $vinculada = q1('SELECT * FROM card WHERE id = ?', [$in['linkedCardId']]);
        $caminoVinculada = $vinculada === null ? null : camino_tarjeta((string)$vinculada['id']);
        if ($caminoVinculada === null || !puede_ver_board($u, (string)$vinculada['board_id'])) {
            error_api(404, 'E_NOT_FOUND', 'Linked card not found');
        }
    }
    $nombre = $vinculada !== null ? (string)$vinculada['name'] : ($in['name'] ?? null);
    if ($nombre === null || $nombre === '') {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Linked card or name must be present');
    }
    $completa = $vinculada !== null && (int)$vinculada['is_closed'] === 1 ? true : ($in['isCompleted'] ?? false);
    $alcance = alcance_board_checklist((string)$camino['board']['id']);

    $id = nuevo_id();
    $reposiciones = [];
    en_transaccion(function () use ($in, $id, $nombre, $completa, $vinculada, &$reposiciones) {
        $lugar = insertar_en_posicion((float)$in['position'], filas_en('task', 'task_list_id', [$in['taskListId']], 'position, id'));
        aplicar_reposiciones('task', $lugar['repositions']);
        $reposiciones = $lugar['repositions'];
        insertar_fila('task', ['id' => $id, 'task_list_id' => $in['taskListId'], 'position' => $lugar['position'],
            'name' => $nombre, 'is_completed' => $completa, 'linked_card_id' => $vinculada['id'] ?? null]);
    });
    emitir_reposiciones_checklist('taskUpdate', $reposiciones, $alcance);
    $item = presentar('task', q1('SELECT * FROM task WHERE id = ?', [$id]));
    emitir_evento('taskCreate', ['item' => $item, 'included' => incluidos_checklist($camino,
        ['taskLists' => [presentar('task_list', $camino['task_list'])]])], null, $u, $alcance);
    json(200, ['item' => $item]);
}

/** PATCH /api/tasks/:id {taskListId?, assigneeUserId?, position?, name?, isCompleted?} */
function api_tarea_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'taskListId' => ['tipo' => 'id'],
        'assigneeUserId' => ['tipo' => 'id', 'nulo' => true],
        'position' => ['tipo' => 'number', 'min' => 0],
        'name' => ['max' => 1024, 'noVacio' => true],
        'isCompleted' => ['tipo' => 'boolean'],
    ]);
    $camino = camino_tarea($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Task not found'); }
    ['task' => $anterior, 'task_list' => $lista, 'card' => $tarjeta, 'board' => $board] = $camino;
    exigir_editor($u, (string)$board['id'], 'Task not found');
    // Una tarea vinculada solo se puede mover
    if ($anterior['linked_card_id'] !== null && array_diff(array_keys($in), ['id', 'taskListId', 'position']) !== []) {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    $nueva = $lista;
    if (isset($in['taskListId'])) {
        $nueva = q1('SELECT * FROM task_list WHERE id = ? AND card_id = ?', [$in['taskListId'], $tarjeta['id']]);
        if ($nueva === null) { error_api(404, 'E_NOT_FOUND', 'Task list not found'); }
    }
    if (!empty($in['assigneeUserId']) && membresia_board($in['assigneeUserId'], (string)$board['id']) === null) {
        error_api(404, 'E_NOT_FOUND', 'User not found');
    }
    $alcance = alcance_board_checklist((string)$board['id']);

    $valores = [];
    foreach (['assigneeUserId' => 'assignee_user_id', 'position' => 'position', 'name' => 'name', 'isCompleted' => 'is_completed'] as $campo => $columna) {
        if (array_key_exists($campo, $in)) { $valores[$columna] = $in[$campo]; }
    }
    if ((string)$nueva['id'] !== (string)$lista['id']) { $valores['task_list_id'] = $nueva['id']; }

    $reposiciones = [];
    $fila = en_transaccion(function () use ($in, $anterior, $nueva, &$valores, &$reposiciones) {
        if (isset($valores['position'])) {
            $otras = array_values(array_filter(filas_en('task', 'task_list_id', [(string)$nueva['id']], 'position, id'),
                fn($t) => (string)$t['id'] !== (string)$anterior['id']));
            $lugar = insertar_en_posicion((float)$valores['position'], $otras);
            aplicar_reposiciones('task', $lugar['repositions']);
            $reposiciones = $lugar['repositions'];
            $valores['position'] = $lugar['position'];
        }
        return actualizar_fila('task', $in['id'], $valores);
    });
    emitir_reposiciones_checklist('taskUpdate', $reposiciones, $alcance);
    $item = presentar('task', $fila);
    emitir_evento('taskUpdate', ['item' => $item, 'included' => incluidos_checklist($camino,
        ['taskLists' => [presentar('task_list', $nueva)]])],
        ['item' => presentar('task', $anterior), 'included' => ['taskLists' => [presentar('task_list', $lista)]]], $u, $alcance);

    // Fuera de la transacción (ruling F19): el aviso sale con la escritura ya confirmada
    if ((int)$anterior['is_completed'] !== (int)$fila['is_completed']) {
        registrar_accion((string)$tarjeta['id'], (string)$u['id'],
            (int)$fila['is_completed'] === 1 ? 'completeTask' : 'uncompleteTask',
            ['card' => ['name' => $tarjeta['name']], 'task' => ['id' => (string)$fila['id'], 'name' => $fila['name']]],
            (string)$board['id']);
    }
    json(200, ['item' => $item]);
}

/** DELETE /api/tasks/:id */
function api_tarea_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarea($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Task not found'); }
    exigir_editor($u, (string)$camino['board']['id'], 'Task not found');

    q('DELETE FROM task WHERE id = ?', [$in['id']]);
    $item = presentar('task', $camino['task']);
    emitir_evento('taskDelete', ['item' => $item, 'included' => incluidos_checklist($camino,
        ['taskLists' => [presentar('task_list', $camino['task_list'])]])], null, $u,
        alcance_board_checklist((string)$camino['board']['id']));
    json(200, ['item' => $item]);
}
