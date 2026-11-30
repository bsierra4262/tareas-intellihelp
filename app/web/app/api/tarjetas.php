<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/listas.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../acciones.php';
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  Tarjetas (api/controllers/cards/{create,update}.js y helpers cards/* de Planka):
//  crear, editar y mover (de lista y de board), con el registro de actividad.
// ============================================================

/** Datos de lista que van dentro de `data` de las acciones. */
function lista_para_accion(array $l): array {
    return ['id' => (string)$l['id'], 'type' => $l['type'], 'name' => $l['name']];
}

/** Tarjetas de la lista (por position, id), sin la $excepto. */
function tarjetas_de_lista(string $listId, ?string $excepto = null): array {
    $filas = filas_en('card', 'list_id', [$listId], 'position, id');
    return array_values(array_filter($filas, fn($c) => $c['position'] !== null && (string)$c['id'] !== $excepto));
}

/** Entrada común de los campos de la tarjeta. */
function reglas_tarjeta(bool $crear): array {
    return [
        'type' => ['en' => ['project', 'story'], 'requerido' => $crear],
        'position' => ['tipo' => 'number', 'min' => 0, 'nulo' => true],
        'name' => ['max' => 1024, 'requerido' => $crear, 'noVacio' => !$crear],
        'description' => ['noVacio' => true, 'max' => 1048576, 'nulo' => true],
        'dueDate' => ['tipo' => 'fecha', 'nulo' => !$crear],
        'isDueCompleted' => ['tipo' => 'boolean', 'nulo' => true],
        'stopwatch' => ['tipo' => 'json', 'custom' => 'es_stopwatch'],
    ];
}

/** POST /api/lists/:listId/cards */
function api_tarjeta_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['listId' => ['tipo' => 'id', 'requerido' => true], ...reglas_tarjeta(true)]);
    $camino = camino_lista($in['listId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    ['list' => $lista, 'board' => $board] = $camino;
    exigir_editor($u, (string)$board['id'], 'List not found');

    $finita = in_array($lista['type'], LISTAS_FINITAS, true);
    if ($finita && !array_key_exists('position', $in)) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Position must be present'); }

    $cardId = nuevo_id();
    $subId = $u['subscribe_to_own_cards'] ? nuevo_id() : null;
    $tarjeta = en_transaccion(function () use ($in, $lista, $board, $u, $cardId, $subId, $finita) {
        $posicion = null;
        if ($finita) {
            $lugar = insertar_en_posicion((float)($in['position'] ?? 0), tarjetas_de_lista((string)$lista['id']));
            aplicar_reposiciones('card', $lugar['repositions']);
            $posicion = $lugar['position'];
        }
        $vence = $in['dueDate'] ?? null;
        insertar_fila('card', [
            'id' => $cardId, 'board_id' => $board['id'], 'list_id' => $lista['id'], 'creator_user_id' => $u['id'],
            'type' => $in['type'], 'position' => $posicion, 'name' => $in['name'],
            'description' => $in['description'] ?? null,
            'due_date' => $vence !== null ? fecha_a_db($vence) : null,
            // Con vencimiento arranca en false si no dicen otra cosa; sin vencimiento no aplica (null).
            'is_due_completed' => $vence !== null ? (bool)($in['isDueCompleted'] ?? false) : null,
            'stopwatch' => $in['stopwatch'] ?? null,
            'comments_total' => 0,
            'is_closed' => $lista['type'] === 'closed',
        ]);
        q('UPDATE card SET list_changed_at = UTC_TIMESTAMP(3) WHERE id = ?', [$cardId]);
        if ($subId !== null) {
            insertar_fila('card_subscription', ['id' => $subId, 'card_id' => $cardId, 'user_id' => $u['id'], 'is_permanent' => 1]);
        }
        return q1('SELECT * FROM card WHERE id = ?', [$cardId]);
    });
    $item = presentar('card', $tarjeta);
    emitir_evento('cardCreate', ['item' => $item, 'included' => [
        'projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $board)], 'lists' => [presentar('list', $lista)],
    ]], null, $u, ['boards' => [(string)$board['id']], 'project' => null, 'users' => []]);
    registrar_accion($cardId, (string)$u['id'], 'createCard',
        ['card' => ['name' => $tarjeta['name']], 'list' => lista_para_accion($lista)], (string)$board['id']);
    json(200, ['item' => $item]);
}

/**
 * PATCH /api/cards/:id — editar, cambiar de lista y mover a otro board.
 * Un viewer sólo puede tocar isSubscribed; cualquier otro campo es 403.
 */
function api_tarjeta_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'boardId' => ['tipo' => 'id'],
        'listId' => ['tipo' => 'id'],
        'coverAttachmentId' => ['tipo' => 'id', 'nulo' => true],
        ...reglas_tarjeta(false),
        'isSubscribed' => ['tipo' => 'boolean'],
    ]);
    $camino = camino_tarjeta($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'list' => $lista, 'board' => $board] = $camino;

    $m = membresia_board((string)$u['id'], (string)$board['id']);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    if ($m['role'] !== 'editor' && array_diff(array_keys($in), ['id', 'isSubscribed']) !== []) {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    // Board destino: hay que ser editor ahí también
    $boardNuevo = null;
    $proyectoNuevo = null;
    if (isset($in['boardId'])) {
        $c = camino_board($in['boardId']);
        if ($c === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
        exigir_editor($u, $in['boardId'], 'Board not found');
        // Entre proyectos Planka además resuelve los grupos de campos base; acá se trata igual que dentro del proyecto (ver informe).
        if ((string)$c['board']['id'] !== (string)$board['id']) { $boardNuevo = $c['board']; $proyectoNuevo = $c['project']; }
    }
    $listaNueva = null;
    if (isset($in['listId'])) {
        $listaNueva = q1('SELECT * FROM list WHERE id = ? AND board_id = ?', [$in['listId'], ($boardNuevo ?? $board)['id']]);
        if ($listaNueva === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
        if ((string)$listaNueva['id'] === (string)$lista['id']) { $listaNueva = null; }
    } elseif ($boardNuevo !== null) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'List must be present');
    }
    if (!empty($in['coverAttachmentId'])) {
        $adj = q1('SELECT * FROM attachment WHERE id = ? AND card_id = ?', [$in['coverAttachmentId'], $tarjeta['id']]);
        if ($adj === null || $adj['type'] !== 'file') { error_api(404, 'E_NOT_FOUND', 'Cover attachment not found'); }
        if (empty(json_decode((string)$adj['data'], true)['image'])) {
            error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Cover attachment must contain image');
        }
    }

    $destino = $listaNueva ?? $lista;
    $finita = in_array($destino['type'], LISTAS_FINITAS, true);
    if ($finita && $listaNueva !== null && !array_key_exists('position', $in)) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Position must be present');
    }

    $v = [];   // columnas a cambiar
    foreach (['type' => 'type', 'name' => 'name', 'description' => 'description', 'stopwatch' => 'stopwatch',
              'coverAttachmentId' => 'cover_attachment_id'] as $campo => $col) {
        if (array_key_exists($campo, $in)) { $v[$col] = $in[$campo]; }
    }
    if (array_key_exists('dueDate', $in)) { $v['due_date'] = $in['dueDate'] !== null ? fecha_a_db($in['dueDate']) : null; }
    if ($boardNuevo !== null) { $v['board_id'] = $boardNuevo['id']; }
    if ($listaNueva !== null) { $v['list_id'] = $listaNueva['id']; }

    // Posición: en listas sin posición (archive/trash) se borra
    if (!$finita) { $v['position'] = null; }
    elseif (array_key_exists('position', $in) && $in['position'] !== null) { $v['position'] = (float)$in['position']; }

    // Vencimiento y su "completado"
    $dueNuevo = array_key_exists('dueDate', $in) ? ($in['dueDate'] ?? null) : $tarjeta['due_date'];
    if ($dueNuevo !== null) {
        $completado = array_key_exists('isDueCompleted', $in) ? $in['isDueCompleted'] : ($tarjeta['is_due_completed'] === null ? null : (bool)$tarjeta['is_due_completed']);
        if ($completado === null) { $completado = false; }
        if (array_key_exists('isDueCompleted', $in) || $tarjeta['is_due_completed'] === null) { $v['is_due_completed'] = $completado; }
    } else {
        $v['is_due_completed'] = null;
    }

    // Cambio de lista: prev_list_id, cierre y list_changed_at
    if ($listaNueva !== null) {
        if ($boardNuevo !== null || $lista['type'] === 'trash') { $v['prev_list_id'] = null; }
        elseif (in_array($listaNueva['type'], ['archive', 'trash'], true)) { $v['prev_list_id'] = $lista['id']; }
        elseif ($lista['type'] === 'archive') { $v['prev_list_id'] = null; }
        $cierra = $listaNueva['type'] === 'closed';
        $abre = $listaNueva['type'] === 'active';
        if ($tarjeta['is_closed']) { if ($abre) { $v['is_closed'] = false; } }
        elseif ($cierra) { $v['is_closed'] = true; }
    }

    $subIdNuevo = (isset($in['isSubscribed']) && $in['isSubscribed']) ? nuevo_id() : null;
    $fila = en_transaccion(function () use ($in, $v, $tarjeta, $destino, $listaNueva, $boardNuevo, $board, $u, $subIdNuevo) {
        if (isset($v['position']) && $v['position'] !== null) {
            $lugar = insertar_en_posicion((float)$v['position'], tarjetas_de_lista((string)$destino['id'], (string)$tarjeta['id']));
            aplicar_reposiciones('card', $lugar['repositions']);
            $v['position'] = $lugar['position'];
        }
        if ($boardNuevo !== null) { mover_datos_a_otro_board($tarjeta, $board, $boardNuevo); }
        $fila = actualizar_fila('card', (string)$tarjeta['id'], $v);
        // Cerrar/reabrir la tarjeta marca igual a las tareas que la tienen vinculada (qm Card.updateOne de Planka)
        if (array_key_exists('is_closed', $v)) {
            q('UPDATE task SET is_completed = ?, updated_at = UTC_TIMESTAMP(3) WHERE linked_card_id = ?', [(int)(bool)$v['is_closed'], $tarjeta['id']]);
        }
        if ($listaNueva !== null) { q('UPDATE card SET list_changed_at = UTC_TIMESTAMP(3) WHERE id = ?', [$tarjeta['id']]); }

        if (isset($in['isSubscribed'])) {
            $ya = q1('SELECT id FROM card_subscription WHERE card_id = ? AND user_id = ?', [$tarjeta['id'], $u['id']]) !== null;
            if ($in['isSubscribed'] && !$ya) {
                insertar_fila('card_subscription', ['id' => $subIdNuevo, 'card_id' => $tarjeta['id'], 'user_id' => $u['id'], 'is_permanent' => 1]);
            } elseif (!$in['isSubscribed'] && $ya) {
                q('DELETE FROM card_subscription WHERE card_id = ? AND user_id = ?', [$tarjeta['id'], $u['id']]);
            }
        }
        return q1('SELECT * FROM card WHERE id = ?', [$tarjeta['id']]);
    });

    // cardUpdate como Planka: solo si cambió algo más que isSubscribed. Al cambiar de board, el viejo recibe solo
    // {item: {id, boardId: null}} (que la saque, sin ver la tarjeta ni el destino) y el nuevo la tarjeta completa.
    $item = presentar('card', $fila);
    if (array_diff(array_keys($in), ['id', 'isSubscribed']) !== []) {
        if ($boardNuevo !== null) {
            emitir_cambio('cardUpdate', ['item' => ['id' => (string)$fila['id'], 'boardId' => null]],
                ['boards' => [(string)$board['id']], 'project' => null, 'users' => []]);
        }
        emitir_evento('cardUpdate', ['item' => $item, 'included' => [
            'projects' => [presentar('project', $proyectoNuevo ?? $camino['project'])],
            'boards' => [presentar('board', $boardNuevo ?? $board)],
            'lists' => [presentar('list', $listaNueva ?? $lista)],
        ]], ['item' => presentar('card', $tarjeta), 'included' => [
            'projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $board)], 'lists' => [presentar('list', $lista)],
        ]], $u, ['boards' => [(string)$fila['board_id']], 'project' => null, 'users' => []]);
    }

    // Igual que Planka: moveCard sólo al cambiar de lista dentro del mismo board (al cambiar de board
    // Planka deja un "TODO: add transfer action" y no registra nada).
    if ($listaNueva !== null && $boardNuevo === null) {
        registrar_accion((string)$fila['id'], (string)$u['id'], 'moveCard', [
            'card' => ['name' => $fila['name']],
            'fromList' => lista_para_accion($lista),
            'toList' => lista_para_accion($listaNueva),
        ], (string)$fila['board_id']);
    }
    json(200, ['item' => $item]);
}

/**
 * Lo que hay que reacomodar al mover la tarjeta a otro board (dentro de la transacción):
 *  - suscripciones y miembros que no son miembros del board destino se van;
 *  - tareas asignadas a no miembros quedan sin asignar;
 *  - las etiquetas se recrean en el destino por nombre (si no existe una igual se crea);
 *  - los campos personalizados del board viejo se "despegan": pasan a ser de la tarjeta.
 */
function mover_datos_a_otro_board(array $tarjeta, array $boardViejo, array $boardNuevo): void {
    $cardId = (string)$tarjeta['id'];
    $miembros = array_column(q('SELECT user_id FROM board_membership WHERE board_id = ?', [$boardNuevo['id']])->fetchAll(), 'user_id');
    $fuera = $miembros === [] ? '' : ' AND user_id NOT IN (' . marcas(count($miembros)) . ')';
    q("DELETE FROM card_subscription WHERE card_id = ?$fuera", [$cardId, ...$miembros]);
    q("DELETE FROM card_membership WHERE card_id = ?$fuera", [$cardId, ...$miembros]);

    $listasTareas = ids_en('task_list', 'card_id', [$cardId]);
    if ($listasTareas !== []) {
        $noMiembro = $miembros === [] ? '' : ' AND assignee_user_id NOT IN (' . marcas(count($miembros)) . ')';
        q('UPDATE task SET assignee_user_id = NULL, updated_at = UTC_TIMESTAMP(3) WHERE task_list_id IN (' . marcas(count($listasTareas)) . ")$noMiembro",
            [...$listasTareas, ...$miembros]);
    }

    // Etiquetas: las del board viejo -> mismas (por nombre) en el nuevo
    $viejas = q('SELECT l.* FROM label l JOIN card_label cl ON cl.label_id = l.id WHERE cl.card_id = ? ORDER BY cl.id', [$cardId])->fetchAll();
    q('DELETE FROM card_label WHERE card_id = ?', [$cardId]);
    $nuevas = filas_en('label', 'board_id', [(string)$boardNuevo['id']], 'position, id');
    $porNombre = [];
    foreach ($nuevas as $l) { $porNombre[(string)$l['name']] ??= $l; }
    $vistas = [];
    foreach ($viejas as $l) {
        $destino = $porNombre[(string)$l['name']] ?? null;
        if ($destino === null) {
            $labelId = nuevo_id();   // dentro de la transacción de la mudanza: es corta y las escrituras son pocas
            insertar_fila('label', ['id' => $labelId, 'board_id' => $boardNuevo['id'], 'position' => $l['position'], 'name' => $l['name'], 'color' => $l['color']]);
            $destino = ['id' => $labelId];
            $porNombre[(string)$l['name']] = $destino;
        }
        if (isset($vistas[(string)$destino['id']])) { continue; }
        $vistas[(string)$destino['id']] = true;
        insertar_fila('card_label', ['id' => nuevo_id(), 'card_id' => $cardId, 'label_id' => $destino['id']]);
    }

    despegar_campos_personalizados($cardId, (string)$boardViejo['id']);
}

/**
 * detachCustomFields de Planka (caso común, sin grupos base): los grupos y campos del board viejo se copian
 * a la tarjeta y sus valores pasan a apuntar a las copias. Los grupos que ya eran de la tarjeta se corren.
 */
function despegar_campos_personalizados(string $cardId, string $boardViejoId): void {
    $grupos = filas_en('custom_field_group', 'board_id', [$boardViejoId], 'position, id');
    if ($grupos === []) { return; }
    $propios = filas_en('custom_field_group', 'card_id', [$cardId], 'position, id');
    $ultima = 65536 * count($grupos);   // POSITION_GAP de Planka
    foreach ($propios as $g) { actualizar_fila('custom_field_group', (string)$g['id'], ['position' => (float)$g['position'] + $ultima]); }

    $mapaGrupo = []; $mapaCampo = [];
    foreach ($grupos as $i => $g) {
        $nuevoG = nuevo_id();
        $mapaGrupo[(string)$g['id']] = $nuevoG;
        insertar_fila('custom_field_group', ['id' => $nuevoG, 'card_id' => $cardId, 'base_custom_field_group_id' => $g['base_custom_field_group_id'],
            'position' => 65536 * ($i + 1), 'name' => $g['name']]);
        foreach (filas_en('custom_field', 'custom_field_group_id', [(string)$g['id']], 'position, id') as $c) {
            $nuevoC = nuevo_id();
            $mapaCampo[(string)$c['id']] = $nuevoC;
            insertar_fila('custom_field', ['id' => $nuevoC, 'custom_field_group_id' => $nuevoG, 'name' => $c['name'],
                'show_on_front_of_card' => $c['show_on_front_of_card'], 'position' => $c['position']]);
        }
    }
    foreach (q('SELECT * FROM custom_field_value WHERE card_id = ? AND custom_field_group_id IN (' . marcas(count($grupos)) . ')',
        [$cardId, ...array_column($grupos, 'id')])->fetchAll() as $val) {
        $campos = ['custom_field_group_id' => $mapaGrupo[(string)$val['custom_field_group_id']]];
        if (isset($mapaCampo[(string)$val['custom_field_id']])) { $campos['custom_field_id'] = $mapaCampo[(string)$val['custom_field_id']]; }
        actualizar_fila('custom_field_value', (string)$val['id'], $campos);
    }
}

/**
 * Borra tarjetas y todo lo que cuelga de ellas (cards/delete-related de Planka, más lo que en Postgres
 * limpian las claves foráneas): suscripciones, miembros, etiquetas, tareas, adjuntos, campos
 * personalizados, comentarios, acciones y notificaciones. Los archivos subidos (uploaded_file) quedan:
 * su limpieza es de otro plan.
 */
function borrar_tarjetas(array $cardIds): void {
    if ($cardIds === []) { return; }
    foreach (['card_subscription', 'card_membership', 'card_label', 'attachment', 'comment', 'action', 'notification'] as $t) {
        borrar_en($t, 'card_id', $cardIds);
    }
    $listasTareas = ids_en('task_list', 'card_id', $cardIds);
    borrar_en('task', 'task_list_id', $listasTareas);
    borrar_en('task_list', 'id', $listasTareas);
    if ($cardIds !== []) {
        q('UPDATE task SET linked_card_id = NULL WHERE linked_card_id IN (' . marcas(count($cardIds)) . ')', array_values($cardIds));
    }
    $grupos = ids_en('custom_field_group', 'card_id', $cardIds);
    borrar_en('custom_field_value', 'card_id', $cardIds);
    borrar_en('custom_field', 'custom_field_group_id', $grupos);
    borrar_en('custom_field_group', 'id', $grupos);
    borrar_en('card', 'id', $cardIds);
}
