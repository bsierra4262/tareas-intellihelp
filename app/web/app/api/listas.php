<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/tarjetas.php';

// ============================================================
//  Listas (api/controllers/lists/*.js de Planka): ver, crear, editar (también mover a otro board), ordenar,
//  mover tarjetas, vaciar y borrar.
//  Sólo se crean/editan listas kanban (active y closed); archive y trash las crea el board.
// ============================================================

const COLORES_LISTA = ['berry-red', 'pumpkin-orange', 'lagoon-blue', 'pink-tulip', 'light-mud',
    'orange-peel', 'bright-moss', 'antique-blue', 'dark-granite', 'turquoise-sea'];

/** Listas kanban del board (por position, id), sin la $excepto. */
function listas_kanban(string $boardId, ?string $excepto = null): array {
    $filas = filas_en('list', 'board_id', [$boardId], 'position, id');
    return array_values(array_filter($filas, fn($l) => in_array($l['type'], LISTAS_FINITAS, true) && (string)$l['id'] !== $excepto));
}

/**
 * POST /api/boards/:boardId/lists. A diferencia de Planka 2.1.1 (que ignora el color al crear), acá se guarda:
 * ITHOS crea las columnas de cada semana con su color y, si se perdía, quedaban grises hasta otra pasada.
 */
function api_lista_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'type' => ['en' => LISTAS_FINITAS, 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
        'color' => ['en' => COLORES_LISTA, 'nulo' => true],
    ]);
    $camino = camino_board($in['boardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    exigir_editor($u, $in['boardId'], 'Board not found');

    $id = nuevo_id();
    en_transaccion(function () use ($in, $id) {
        $lugar = insertar_en_posicion((float)$in['position'], listas_kanban($in['boardId']));
        aplicar_reposiciones('list', $lugar['repositions']);
        insertar_fila('list', ['id' => $id, 'board_id' => $in['boardId'], 'type' => $in['type'],
            'position' => $lugar['position'], 'name' => $in['name'], 'color' => $in['color'] ?? null]);
    });
    $item = presentar('list', q1('SELECT * FROM list WHERE id = ?', [$id]));
    emitir_evento('listCreate', ['item' => $item, 'included' => ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])]]],
        null, $u, ['boards' => [$in['boardId']], 'project' => null, 'users' => []]);
    json(200, ['item' => $item]);
}

/**
 * PATCH /api/lists/:id — name, type, position, color y boardId (mover la lista a otro board: hay que ser editor
 * en los dos; Planka no exige el mismo proyecto, así que acá tampoco).
 */
function api_lista_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'boardId' => ['tipo' => 'id'],
        'type' => ['en' => LISTAS_FINITAS],
        'position' => ['tipo' => 'number', 'min' => 0],
        'name' => ['noVacio' => true, 'max' => 128],
        'color' => ['en' => COLORES_LISTA, 'nulo' => true],
    ]);
    $camino = camino_lista($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $lista = $camino['list'];
    $m = membresia_board((string)$u['id'], (string)$lista['board_id']);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    if (!in_array($lista['type'], LISTAS_FINITAS, true) || $m['role'] !== 'editor') {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    // Board destino: editor ahí también (sin membresía, "Board not found"; viewer, 403)
    $boardNuevo = null;
    if (isset($in['boardId'])) {
        $c = camino_board($in['boardId']);
        if ($c === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
        exigir_editor($u, $in['boardId'], 'Board not found');
        if ((string)$c['board']['id'] !== (string)$lista['board_id']) { $boardNuevo = $c['board']; }
    }
    $boardDestinoId = (string)($boardNuevo['id'] ?? $lista['board_id']);

    $valores = array_intersect_key($in, array_flip(['type', 'position', 'name', 'color']));
    if ($boardNuevo !== null) { $valores['board_id'] = $boardNuevo['id']; }
    $tarjetasMovidas = [];
    $cerradas = null;          // active <-> closed: [isClosed, ids de tarjetas, filas de tareas vinculadas]
    $fila = en_transaccion(function () use ($in, $lista, &$valores, $boardNuevo, $camino, $boardDestinoId, &$tarjetasMovidas, &$cerradas) {
        if (isset($valores['position'])) {
            $lugar = insertar_en_posicion((float)$valores['position'], listas_kanban($boardDestinoId, (string)$lista['id']));
            aplicar_reposiciones('list', $lugar['repositions']);
            $valores['position'] = $lugar['position'];
        }
        // Al cambiar de board las tarjetas se mudan con la lista (misma lógica que mover una tarjeta suelta)
        if ($boardNuevo !== null) {
            foreach (filas_en('card', 'list_id', [(string)$lista['id']], 'position, id') as $t) {
                mover_datos_a_otro_board($t, $camino['board'], $boardNuevo);
                q('UPDATE card SET board_id = ?, updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$boardNuevo['id'], $t['id']]);
                $tarjetasMovidas[] = (string)$t['id'];
            }
        }
        $fila = actualizar_fila('list', $in['id'], $valores);
        // active <-> closed: las tarjetas de la lista se cierran/reabren y sus tareas vinculadas se completan/descompletan
        if (isset($valores['type']) && $valores['type'] !== $lista['type']) {
            $cerrada = $valores['type'] === 'closed';
            q('UPDATE card SET is_closed = ?, updated_at = UTC_TIMESTAMP(3) WHERE list_id = ?', [(int)$cerrada, $lista['id']]);
            $tarjetas = ids_en('card', 'list_id', [(string)$lista['id']]);
            $tareas = [];
            if ($tarjetas !== []) {
                q('UPDATE task SET is_completed = ?, updated_at = UTC_TIMESTAMP(3) WHERE linked_card_id IN (' . marcas(count($tarjetas)) . ')', [(int)$cerrada, ...$tarjetas]);
                $tareas = q('SELECT t.*, c.board_id AS _board_id FROM task t JOIN task_list tl ON tl.id = t.task_list_id JOIN card c ON c.id = tl.card_id
                    WHERE t.linked_card_id IN (' . marcas(count($tarjetas)) . ')', $tarjetas)->fetchAll();
            }
            $cerradas = [$cerrada, $tarjetas, $tareas];
        }
        return $fila;
    });
    $item = presentar('list', $fila);
    $viejo = ['boards' => [(string)$lista['board_id']], 'project' => null, 'users' => []];
    $nuevo = ['boards' => [$boardDestinoId], 'project' => null, 'users' => []];
    if ($boardNuevo !== null) {
        // Como en Planka: el board viejo solo se entera de que la lista (y sus tarjetas) se fueron
        emitir_cambio('listUpdate', ['item' => ['id' => (string)$fila['id'], 'boardId' => null]], $viejo);
        foreach ($tarjetasMovidas as $cid) { emitir_cambio('cardUpdate', ['item' => ['id' => $cid, 'boardId' => null]], $viejo); }
    }
    emitir_evento('listUpdate', ['item' => $item, 'included' => ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])]]],
        ['item' => presentar('list', $lista)], $u, $nuevo);
    foreach ($tarjetasMovidas as $cid) {
        emitir_cambio('cardUpdate', ['item' => presentar('card', q1('SELECT * FROM card WHERE id = ?', [$cid]))], $nuevo);
    }
    // Cerrar o reabrir la lista cambia isClosed de sus tarjetas y completa sus tareas vinculadas (que pueden estar en
    // otro board): sólo al feed /changes (Planka no manda webhooks de esto) y la respuesta queda {item} como en Planka.
    if ($cerradas !== null) {
        [$cerrada, $tarjetas, $tareas] = $cerradas;
        foreach ($tarjetas as $cid) {
            emitir_cambio('cardUpdate', ['item' => ['id' => (string)$cid, 'isClosed' => $cerrada]], $nuevo);
        }
        foreach ($tareas as $t) {
            $boardTarea = (string)$t['_board_id'];
            unset($t['_board_id']);
            emitir_cambio('taskUpdate', ['item' => presentar('task', $t)], ['boards' => [$boardTarea], 'project' => null, 'users' => []]);
        }
    }
    json(200, ['item' => $item]);
}

/**
 * Entrada común de las rutas con la lista en el path: la lista, su board y la membresía de quien pide.
 * Sin membresía "List not found" (404). $exigirEditor: un viewer recibe 403 "Not enough rights".
 */
function lista_con_rol(array $u, string $id, bool $exigirEditor = true): array {
    $camino = camino_lista($id);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $m = membresia_board((string)$u['id'], (string)$camino['list']['board_id']);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    if ($exigirEditor && $m['role'] !== 'editor') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    return [...$camino, 'membresia' => $m];
}

/** GET /api/lists/:id — la lista con sus tarjetas y todo lo que cuelga de ellas (lists/show.js). */
function api_lista_ver(array $params): never {
    $u = usuario_api();
    $id = exigir_id('id', (string)($params['id'] ?? ''));
    $camino = camino_lista($id);
    if ($camino === null || !in_array($camino['list']['type'], LISTAS_FINITAS, true) || !puede_ver_board($u, (string)$camino['list']['board_id'])) {
        error_api(404, 'E_NOT_FOUND', 'List not found');
    }
    $cards = filas_en('card', 'list_id', [$id], 'position, id');
    $cardIds = array_column($cards, 'id');
    $taskLists = filas_en('task_list', 'card_id', $cardIds, 'position, id');
    $grupos = filas_en('custom_field_group', 'card_id', $cardIds, 'position, id');
    $suscritas = array_flip(array_column(
        $cardIds === [] ? [] : q('SELECT card_id FROM card_subscription WHERE user_id = ? AND card_id IN (' . marcas(count($cardIds)) . ')',
            [$u['id'], ...$cardIds])->fetchAll(), 'card_id'));
    $cardsPresentadas = array_map(function ($c) use ($suscritas) {
        $x = presentar('card', $c);
        $x['isSubscribed'] = isset($suscritas[$c['id']]);
        return $x;
    }, $cards);
    json(200, [
        'item' => presentar('list', $camino['list']),
        'included' => [
            'cards' => $cardsPresentadas,
            'cardMemberships' => presentar_filas('card_membership', filas_en('card_membership', 'card_id', $cardIds)),
            'cardLabels' => presentar_filas('card_label', filas_en('card_label', 'card_id', $cardIds)),
            'taskLists' => presentar_filas('task_list', $taskLists),
            'tasks' => presentar_filas('task', filas_en('task', 'task_list_id', array_column($taskLists, 'id'), 'position, id')),
            'customFieldGroups' => presentar_filas('custom_field_group', $grupos),
            'customFields' => presentar_filas('custom_field', filas_en('custom_field', 'custom_field_group_id', array_column($grupos, 'id'), 'position, id')),
            'customFieldValues' => presentar_filas('custom_field_value', filas_en('custom_field_value', 'card_id', $cardIds)),
            'users' => usuarios_presentados(array_filter(array_column($cards, 'creator_user_id'), fn($x) => $x !== null), $u),
            'attachments' => array_map('presentar_attachment', filas_en('attachment', 'card_id', $cardIds)),
        ],
    ]);
}

/** Comparador de nombres parecido al localeCompare de JavaScript (sin distinguir mayúsculas; empata con la minúscula primero). */
function comparar_nombres(string $a, string $b): int {
    if (class_exists('Collator')) { return (new Collator('en'))->compare($a, $b); }
    $c = strcmp(mb_strtolower($a), mb_strtolower($b));
    return $c !== 0 ? $c : -strcmp($a, $b);
}

/**
 * cardUpdate (con webhooks) de cada tarjeta ya guardada; $acciones = acciones ya presentadas, que van en `included`
 * de la tarjeta a la que pertenecen.
 */
function emitir_tarjetas_actualizadas(array $ids, array $camino, array $lista, array $u, array $acciones = []): void {
    foreach ($ids as $cid) {
        $item = presentar('card', q1('SELECT * FROM card WHERE id = ?', [$cid]));
        $incluido = ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])], 'lists' => [presentar('list', $lista)]];
        $propias = array_values(array_filter($acciones, fn($a) => $a['cardId'] === $item['id']));
        if ($propias !== []) { $incluido['actions'] = $propias; }
        emitir_evento('cardUpdate', ['item' => $item, 'included' => $incluido], null, $u,
            ['boards' => [(string)$camino['board']['id']], 'project' => null, 'users' => []]);
    }
}

/** POST /api/lists/:id/sort {fieldName, order?} — reasigna las posiciones de las tarjetas (lists/sort-one.js). */
function api_lista_ordenar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'fieldName' => ['en' => ['name', 'dueDate', 'createdAt'], 'requerido' => true],
        'order' => ['en' => ['asc', 'desc']],
    ]);
    $r = lista_con_rol($u, $in['id']);
    $lista = $r['list'];
    if (!in_array($lista['type'], LISTAS_FINITAS, true)) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Cannot be sorted as endless list');
    }
    $tarjetas = filas_en('card', 'list_id', [$in['id']], 'position, id');
    // Mismo criterio que Planka: sin vencimiento al final (y al principio si el orden es descendente)
    usort($tarjetas, match ($in['fieldName']) {
        'name' => fn($a, $b) => comparar_nombres((string)$a['name'], (string)$b['name']),
        'dueDate' => fn($a, $b) => $a['due_date'] === null ? 1 : ($b['due_date'] === null ? -1 : strcmp((string)$a['due_date'], (string)$b['due_date'])),
        'createdAt' => fn($a, $b) => strcmp((string)$a['created_at'], (string)$b['created_at']),
    });
    if (($in['order'] ?? 'asc') === 'desc') { $tarjetas = array_reverse($tarjetas); }

    en_transaccion(function () use ($tarjetas) {
        foreach ($tarjetas as $i => $t) { actualizar_fila('card', (string)$t['id'], ['position' => POSICION_SALTO * ($i + 1)]); }
    });
    $ids = array_map(fn($t) => (string)$t['id'], $tarjetas);
    emitir_tarjetas_actualizadas($ids, $r, $lista, $u);
    json(200, ['item' => presentar('list', $lista),
        'included' => ['cards' => array_map(fn($cid) => presentar('card', q1('SELECT * FROM card WHERE id = ?', [$cid])), $ids)]]);
}

/**
 * POST /api/lists/:id/move-cards {listId} — como Planka, solo de una lista closed a la lista archive del board
 * (lists/move-cards.js). Cada tarjeta queda sin posición, con prev_list_id y una acción moveCard.
 */
function api_lista_mover_tarjetas(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'listId' => ['tipo' => 'id', 'requerido' => true],
    ]);
    $r = lista_con_rol($u, $in['id'], false);
    $lista = $r['list'];
    if ($lista['type'] !== 'closed' || $r['membresia']['role'] !== 'editor') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    $destino = q1('SELECT * FROM list WHERE id = ? AND board_id = ?', [$in['listId'], $lista['board_id']]);
    if ($destino === null || $destino['type'] !== 'archive') { error_api(404, 'E_NOT_FOUND', 'List not found'); }

    $ids = [];
    $accionIds = [];
    en_transaccion(function () use ($lista, $destino, $u, &$ids, &$accionIds) {
        $ids = array_map('strval', array_column(q('SELECT id FROM card WHERE list_id = ? ORDER BY position, id', [$lista['id']])->fetchAll(), 'id'));
        foreach ($ids as $cid) {
            q('UPDATE card SET list_id = ?, prev_list_id = ?, position = NULL, list_changed_at = UTC_TIMESTAMP(3), updated_at = UTC_TIMESTAMP(3) WHERE id = ?',
                [$destino['id'], $lista['id'], $cid]);
            $aid = nuevo_id();
            insertar_fila('action', ['id' => $aid, 'card_id' => $cid, 'user_id' => $u['id'], 'type' => 'moveCard',
                'data' => ['fromList' => lista_para_accion($lista), 'toList' => lista_para_accion($destino)], 'board_id' => $lista['board_id']]);
            $accionIds[] = $aid;
        }
    });
    // Planka no notifica estas acciones (TODO en su código): por eso no pasan por registrar_accion y van en la respuesta
    $acciones = array_map(fn($aid) => presentar('action', q1('SELECT * FROM action WHERE id = ?', [$aid])), $accionIds);
    emitir_tarjetas_actualizadas($ids, $r, $destino, $u, $acciones);
    json(200, ['item' => presentar('list', $lista), 'included' => [
        'cards' => array_map(fn($cid) => presentar('card', q1('SELECT * FROM card WHERE id = ?', [$cid])), $ids),
        'actions' => $acciones,
    ]]);
}

/** POST /api/lists/:id/clear — vacía la papelera (lists/clear.js): borra sus tarjetas para siempre. */
function api_lista_vaciar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_lista($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $lista = $camino['list'];
    // Un manager del proyecto puede aunque no sea miembro; si no, hace falta ser editor
    if (!es_manager((string)$u['id'], (string)$camino['project']['id'])) { lista_con_rol($u, $in['id']); }
    if ($lista['type'] !== 'trash') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    en_transaccion(fn() => borrar_tarjetas(ids_en('card', 'list_id', [(string)$lista['id']])));
    emitir_evento('listClear', ['item' => presentar('list', $lista), 'included' => ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])]]],
        null, $u, ['boards' => [(string)$lista['board_id']], 'project' => null, 'users' => []]);
    json(200, ['item' => presentar('list', $lista)]);
}

/** DELETE /api/lists/:id — solo listas finitas; sus tarjetas pasan a la papelera (lists/delete-one.js). */
function api_lista_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_lista($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $lista = $camino['list'];
    $m = membresia_board((string)$u['id'], (string)$lista['board_id']);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    if (!in_array($lista['type'], LISTAS_FINITAS, true) || $m['role'] !== 'editor') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    $ids = [];
    en_transaccion(function () use ($lista, &$ids) {
        $papelera = q1("SELECT id FROM list WHERE board_id = ? AND type = 'trash'", [$lista['board_id']]);
        $ids = ids_en('card', 'list_id', [(string)$lista['id']]);
        foreach ($ids as $cid) {
            q('UPDATE card SET list_id = ?, position = NULL, list_changed_at = UTC_TIMESTAMP(3), updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$papelera['id'], $cid]);
        }
        x_espejos_avisar_borrado('list_id', [(string)$lista['id']]);   // espejos que se van en cascada (T27)
        q('DELETE FROM list WHERE id = ?', [$lista['id']]);
    });
    $cards = array_map(fn($cid) => presentar('card', q1('SELECT * FROM card WHERE id = ?', [$cid])), $ids);
    emitir_evento('listDelete', ['item' => presentar('list', $lista), 'included' => ['cards' => $cards,
        'projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])]]],
        null, $u, ['boards' => [(string)$lista['board_id']], 'project' => null, 'users' => []]);
    json(200, ['item' => presentar('list', $lista), 'included' => ['cards' => $cards]]);
}
