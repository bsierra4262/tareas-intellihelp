<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/listas.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../acciones.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../archivos.php';
require_once __DIR__ . '/../x/espejos_aviso.php';   // x_espejos_avisar_borrado (T27)

// ============================================================
//  Tarjetas (api/controllers/cards/{create,update}.js y helpers cards/* de Planka):
//  crear, editar y mover (de lista y de board), con el registro de actividad; índice de listas sin fin,
//  ver, duplicar, leer notificaciones y borrar.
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

    if (array_key_exists('isDueCompleted', $in) && $fila['is_due_completed'] !== null && (int)$fila['is_due_completed'] !== (int)$tarjeta['is_due_completed']) { x_evento('vencimiento_hecho', (string)$fila['board_id'], (string)$fila['id'], ['valor' => (bool)$fila['is_due_completed']], (string)$u['id']); }   // automatización (T24)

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
    foreach (etiquetas_equivalentes($viejas, (string)$boardNuevo['id']) as $labelId) {
        insertar_fila('card_label', ['id' => nuevo_id(), 'card_id' => $cardId, 'label_id' => $labelId]);
    }

    despegar_campos_personalizados($cardId, (string)$boardViejo['id']);
}

/**
 * Ids de las etiquetas del board destino que equivalen (por nombre) a las $viejas, sin repetir; las que
 * no existen allá se crean (dentro de la transacción de quien llama: son pocas escrituras).
 */
function etiquetas_equivalentes(array $viejas, string $boardDestinoId): array {
    $porNombre = [];
    foreach (filas_en('label', 'board_id', [$boardDestinoId], 'position, id') as $l) { $porNombre[(string)$l['name']] ??= $l; }
    $ids = [];
    foreach ($viejas as $l) {
        $destino = $porNombre[(string)$l['name']] ?? null;
        if ($destino === null) {
            $labelId = nuevo_id();
            insertar_fila('label', ['id' => $labelId, 'board_id' => $boardDestinoId, 'position' => $l['position'], 'name' => $l['name'], 'color' => $l['color']]);
            $destino = ['id' => $labelId];
            $porNombre[(string)$l['name']] = $destino;
        }
        $ids[(string)$destino['id']] = true;
    }
    return array_map('strval', array_keys($ids));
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
 * personalizados, comentarios, acciones y notificaciones. Cada adjunto de archivo suelta su uploaded_file
 * (resta una referencia dentro de la transacción; sin referencias se borra la fila y, tras el commit, la carpeta:
 * un rollback deja los archivos donde estaban). Llamarla dentro de en_transaccion().
 */
function borrar_tarjetas(array $cardIds): void {
    if ($cardIds === []) { return; }
    x_espejos_avisar_borrado('card_id', $cardIds);   // espejos que se van en cascada (T27)
    $archivos = [];
    foreach (filas_en('attachment', 'card_id', $cardIds) as $adj) {
        $subido = $adj['type'] === 'file' ? (json_decode((string)$adj['data'], true)['uploadedFileId'] ?? null) : null;
        if ($subido !== null) { $archivos[] = (string)$subido; }
    }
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
    foreach ($archivos as $archivoId) { soltar_uploaded_file($archivoId); }
}

// ------------------------------------------------------------
//  Índice de listas sin fin, ver, duplicar, leer notificaciones y borrar
// ------------------------------------------------------------

const TARJETAS_POR_PAGINA = 50;

/** Lo que cuelga de unas tarjetas (índice, ver y listas): las claves de `included` de cards/index.js y show.js. */
function incluidos_de_tarjetas(array $tarjetas, array $u): array {
    $cardIds = array_map('strval', array_column($tarjetas, 'id'));
    $taskLists = filas_en('task_list', 'card_id', $cardIds, 'position, id');
    $grupos = filas_en('custom_field_group', 'card_id', $cardIds, 'position, id');
    $creadores = array_filter(array_column($tarjetas, 'creator_user_id'), fn($x) => $x !== null);
    return [
        'cardMemberships' => presentar_filas('card_membership', filas_en('card_membership', 'card_id', $cardIds)),
        'cardLabels' => presentar_filas('card_label', filas_en('card_label', 'card_id', $cardIds)),
        'taskLists' => presentar_filas('task_list', $taskLists),
        'tasks' => presentar_filas('task', filas_en('task', 'task_list_id', array_column($taskLists, 'id'), 'position, id')),
        'customFieldGroups' => presentar_filas('custom_field_group', $grupos),
        'customFields' => presentar_filas('custom_field', filas_en('custom_field', 'custom_field_group_id', array_column($grupos, 'id'), 'position, id')),
        'customFieldValues' => presentar_filas('custom_field_value', filas_en('custom_field_value', 'card_id', $cardIds)),
        'users' => usuarios_presentados($creadores, $u),
        'attachments' => array_map('presentar_attachment', filas_en('attachment', 'card_id', $cardIds)),
    ];
}

/** Ids de las tarjetas a las que $userId está suscripto, como claves. */
function tarjetas_suscriptas(string $userId, array $cardIds): array {
    if ($cardIds === []) { return []; }
    return array_flip(array_column(q('SELECT card_id FROM card_subscription WHERE user_id = ? AND card_id IN (' . marcas(count($cardIds)) . ')',
        [$userId, ...$cardIds])->fetchAll(), 'card_id'));
}

/** La tarjeta presentada, con isSubscribed. */
function presentar_tarjeta_suscripta(array $fila, array $suscriptas): array {
    $x = presentar('card', $fila);
    $x['isSubscribed'] = isset($suscriptas[(string)$fila['id']]);
    return $x;
}

/** `before` como array {listChangedAt, id}: llega en JSON (texto) o ya armado por el query string (before[id]=...). */
function leer_before(mixed $v): ?array {
    if (is_string($v)) { $v = json_decode($v, true); }
    return is_array($v) && count($v) === 2 && is_string($v['listChangedAt'] ?? null) && es_fecha_iso($v['listChangedAt'])
        && is_string($v['id'] ?? null) && id_valido($v['id']) ? ['listChangedAt' => $v['listChangedAt'], 'id' => $v['id']] : null;
}

/** Lista de ids separados por coma ("1,2,3"); cada uno tiene que ser un id válido. */
function es_lista_de_ids(mixed $v): bool {
    if (!is_string($v)) { return false; }
    foreach (explode(',', $v) as $id) { if (!id_valido($id)) { return false; } }
    return true;
}

/** Escapa % _ y el propio escape para un LIKE ... ESCAPE '!'. */
function escapar_like(string $s): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
}

/**
 * Tarjetas de una lista sin fin (getByEndlessListId de Planka): las que llegaron más tarde a la lista primero, de a 50.
 * $filtros: before {listChangedAt, id}, search, userIds (ya filtrados a miembros del board), labelIds (ya filtrados).
 * Planka no ordena cuando hay búsqueda o filtros; acá siempre sale en el mismo orden (así la paginación no repite ni salta).
 */
function tarjetas_de_lista_sin_fin(string $listId, array $filtros): array {
    $donde = ['card.list_id = ?']; $p = [$listId];
    if (isset($filtros['before'])) {
        $donde[] = '(card.list_changed_at < ? OR (card.list_changed_at = ? AND card.id < ?))';
        $fecha = fecha_a_db($filtros['before']['listChangedAt']);
        array_push($p, $fecha, $fecha, $filtros['before']['id']);
    }
    $search = $filtros['search'] ?? null;
    if ($search !== null) {
        if (str_starts_with($search, '/')) {
            $donde[] = '(card.name REGEXP ? OR card.description REGEXP ?)';
            array_push($p, substr($search, 1), substr($search, 1));
        } else {
            // Palabras separadas por espacio, coma o punto y coma: todas tienen que estar en el nombre, o todas en la descripción
            $partes = array_values(array_filter(preg_split('/[ ,;]+/', mb_strtolower($search)), fn($x) => $x !== ''));
            if ($partes !== []) {
                $en = function (string $col) use ($partes, &$p) {
                    $cond = [];
                    foreach ($partes as $parte) { $cond[] = "$col LIKE ? ESCAPE '!'"; $p[] = '%' . escapar_like($parte) . '%'; }
                    return '(' . implode(' AND ', $cond) . ')';
                };
                $condNombre = $en('card.name');
                $condDescripcion = $en('card.description');
                $donde[] = "($condNombre OR $condDescripcion)";
            }
        }
    }
    if (isset($filtros['userIds'])) {
        $m = marcas(count($filtros['userIds']));
        $donde[] = "(EXISTS (SELECT 1 FROM card_membership cm WHERE cm.card_id = card.id AND cm.user_id IN ($m))
            OR EXISTS (SELECT 1 FROM task_list tl JOIN task t ON t.task_list_id = tl.id WHERE tl.card_id = card.id AND t.assignee_user_id IN ($m)))";
        array_push($p, ...$filtros['userIds'], ...$filtros['userIds']);
    }
    if (isset($filtros['labelIds'])) {
        $donde[] = 'EXISTS (SELECT 1 FROM card_label cl WHERE cl.card_id = card.id AND cl.label_id IN (' . marcas(count($filtros['labelIds'])) . '))';
        array_push($p, ...$filtros['labelIds']);
    }
    try {
        return q('SELECT card.* FROM card WHERE ' . implode(' AND ', $donde) . ' ORDER BY card.list_changed_at DESC, card.id DESC LIMIT ' . TARJETAS_POR_PAGINA, $p)->fetchAll();
    } catch (PDOException $e) {
        // Una expresión regular inválida no es un error del servidor: Planka contesta sin tarjetas
        if ((int)($e->errorInfo[1] ?? 0) === 1139) { return []; }
        throw $e;
    }
}

/** GET /api/lists/:listId/cards — tarjetas de una lista sin fin (archive o trash), con filtros y paginación. */
function api_tarjetas_index(array $params): never {
    $u = usuario_api();
    // El query string llega en $_GET; lo del path manda.
    $in = leer_entrada([...$_GET, ...$params], [
        'listId' => ['tipo' => 'id', 'requerido' => true],
        'before' => ['tipo' => 'json', 'custom' => fn($v) => leer_before($v) !== null],
        'search' => ['max' => 128, 'noVacio' => true],
        'userIds' => ['max' => 2000, 'custom' => 'es_lista_de_ids'],
        'labelIds' => ['max' => 2000, 'custom' => 'es_lista_de_ids'],
    ]);
    $camino = camino_lista($in['listId']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['list']['board_id'])) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    $boardId = (string)$camino['list']['board_id'];

    $filtros = [];
    if (isset($in['before'])) { $filtros['before'] = leer_before($in['before']); }
    if (isset($in['search'])) { $filtros['search'] = $in['search']; }
    if (isset($in['userIds'])) {
        $miembros = array_flip(array_map('strval', array_column(q('SELECT user_id FROM board_membership WHERE board_id = ?', [$boardId])->fetchAll(), 'user_id')));
        $filtros['userIds'] = array_values(array_filter(array_unique(explode(',', $in['userIds'])), fn($x) => isset($miembros[$x])));
    }
    if (isset($in['labelIds'])) {
        $etiquetas = array_flip(ids_en('label', 'board_id', [$boardId]));
        $filtros['labelIds'] = array_values(array_filter(array_unique(explode(',', $in['labelIds'])), fn($x) => isset($etiquetas[$x])));
    }
    // Filtro pedido pero sin ningún id válido: no hay tarjetas (Planka)
    $sinNada = ($filtros['userIds'] ?? [1]) === [] || ($filtros['labelIds'] ?? [1]) === [];
    $tarjetas = $sinNada ? [] : tarjetas_de_lista_sin_fin($in['listId'], $filtros);

    $suscriptas = tarjetas_suscriptas((string)$u['id'], array_map('strval', array_column($tarjetas, 'id')));
    json(200, [
        'items' => array_map(fn($c) => presentar_tarjeta_suscripta($c, $suscriptas), $tarjetas),
        'included' => incluidos_de_tarjetas($tarjetas, $u),
    ]);
}

/** GET /api/cards/:id */
function api_tarjeta_ver(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['id']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['board']['id'])) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    $tarjeta = $camino['card'];
    json(200, [
        'item' => presentar_tarjeta_suscripta($tarjeta, tarjetas_suscriptas((string)$u['id'], [(string)$tarjeta['id']])),
        'included' => incluidos_de_tarjetas([$tarjeta], $u),
    ]);
}

/** La palabra "copy" en el idioma del usuario (locales de Planka; sin traducción, en inglés). */
function palabra_copia(?string $idioma): string {
    $porIdioma = ['es' => 'copia', 'en' => 'copy', 'de' => 'Kopie', 'fr' => 'copie', 'it' => 'copia', 'pt' => 'cópia'];
    return $porIdioma[strtolower(substr((string)$idioma, 0, 2))] ?? 'copy';
}

/**
 * copy-custom-fields de Planka: copia a la tarjeta nueva los grupos de campos propios de la original (y los del
 * board si cambia de board), con sus campos y valores. Al cambiar de proyecto los grupos que vienen de un grupo
 * base se "despegan": se copian también los campos del base. Devuelve los ids de las filas nuevas.
 */
function copiar_campos_personalizados(array $origen, string $nuevoId, bool $desprenderBoard, bool $desprenderBase): array {
    $deBoard = $desprenderBoard ? filas_en('custom_field_group', 'board_id', [(string)$origen['board_id']], 'position, id') : [];
    $grupos = [...$deBoard, ...filas_en('custom_field_group', 'card_id', [(string)$origen['id']], 'position, id')];
    $campos = filas_en('custom_field', 'custom_field_group_id', array_column($grupos, 'id'), 'position, id');

    $gruposPorBase = []; $camposDeBase = []; $bases = [];
    if ($desprenderBase) {
        foreach ($grupos as $g) {
            if ($g['base_custom_field_group_id'] !== null) { $gruposPorBase[(string)$g['base_custom_field_group_id']][] = $g; }
        }
        if ($gruposPorBase !== []) {
            foreach (filas_en('base_custom_field_group', 'id', array_keys($gruposPorBase)) as $b) { $bases[(string)$b['id']] = $b; }
            foreach (filas_en('custom_field', 'base_custom_field_group_id', array_keys($gruposPorBase), 'position, id') as $c) {
                $camposDeBase[(string)$c['base_custom_field_group_id']][] = $c;
            }
        }
    }

    $mapaGrupo = []; $mapaCampo = [];
    $idsGrupos = []; $idsCampos = []; $idsValores = [];
    foreach ($grupos as $i => $g) {
        $id = nuevo_id();
        $mapaGrupo[(string)$g['id']] = $id;
        $idsGrupos[] = $id;
        $posicion = $g['board_id'] !== null ? 65536 * ($i + 1) : (float)$g['position'] + 65536 * count($deBoard);   // POSITION_GAP
        if ($desprenderBase) {
            $nombre = ($g['name'] === null || $g['name'] === '') ? ($bases[(string)$g['base_custom_field_group_id']]['name'] ?? null) : $g['name'];
            $base = null;
        } else {
            $nombre = $g['name'];
            $base = $g['base_custom_field_group_id'];
        }
        insertar_fila('custom_field_group', ['id' => $id, 'card_id' => $nuevoId, 'base_custom_field_group_id' => $base, 'position' => $posicion, 'name' => $nombre]);
    }
    foreach ($campos as $c) {
        $id = nuevo_id();
        $mapaCampo[(string)$c['id']] = $id;
        $idsCampos[] = $id;
        insertar_fila('custom_field', ['id' => $id, 'custom_field_group_id' => $mapaGrupo[(string)$c['custom_field_group_id']], 'position' => $c['position'],
            'name' => $c['name'], 'show_on_front_of_card' => $c['show_on_front_of_card']]);
    }
    foreach ($gruposPorBase as $baseId => $deEsteBase) {
        foreach ($deEsteBase as $g) {
            foreach ($camposDeBase[$baseId] ?? [] as $c) {
                $id = nuevo_id();
                $mapaCampo[$g['id'] . ':' . $c['id']] = $id;
                $idsCampos[] = $id;
                insertar_fila('custom_field', ['id' => $id, 'custom_field_group_id' => $mapaGrupo[(string)$g['id']], 'position' => $c['position'],
                    'name' => $c['name'], 'show_on_front_of_card' => $c['show_on_front_of_card']]);
            }
        }
    }
    foreach (filas_en('custom_field_value', 'card_id', [(string)$origen['id']]) as $val) {
        $id = nuevo_id();
        $idsValores[] = $id;
        $grupo = (string)$val['custom_field_group_id']; $campo = (string)$val['custom_field_id'];
        insertar_fila('custom_field_value', ['id' => $id, 'card_id' => $nuevoId, 'content' => $val['content'],
            'custom_field_group_id' => $mapaGrupo[$grupo] ?? $grupo,
            'custom_field_id' => $mapaCampo["$grupo:$campo"] ?? $mapaCampo[$campo] ?? $campo]);
    }
    return ['groups' => $idsGrupos, 'fields' => $idsCampos, 'values' => $idsValores];
}

/**
 * POST /api/cards/:id/duplicate (cards/duplicate.js y helpers/cards/duplicate-one.js de Planka).
 * Copia etiquetas, miembros (solo los del board destino), listas de tareas con sus tareas, adjuntos y campos
 * personalizados; los adjuntos de archivo comparten el uploaded_file (suma una referencia).
 */
function api_tarjeta_duplicar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'boardId' => ['tipo' => 'id'],
        'listId' => ['tipo' => 'id'],
        'position' => ['tipo' => 'number', 'min' => 0, 'nulo' => true],
        'name' => ['max' => 1024, 'nulo' => true],
    ]);
    $camino = camino_tarjeta($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'board' => $board, 'project' => $proyecto, 'list' => $lista] = $camino;

    // Un manager del proyecto pasa la primera revisión aunque no sea miembro, pero la membresía en el board destino se exige igual
    $m = membresia_board((string)$u['id'], (string)$board['id']);
    if (!es_manager((string)$u['id'], (string)$proyecto['id'])) {
        if ($m === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
        if ($m['role'] !== 'editor') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    }
    $boardNuevo = null; $proyectoNuevo = null;
    if (isset($in['boardId'])) {
        $c = camino_board($in['boardId']);
        if ($c === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
        $m = membresia_board((string)$u['id'], $in['boardId']);
        if ($m === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
        if ((string)$c['board']['id'] !== (string)$board['id']) { $boardNuevo = $c['board']; $proyectoNuevo = $c['project']; }
    }
    if ($m === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
    if ($m['role'] !== 'editor') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    $destinoBoard = $boardNuevo ?? $board;
    $listaNueva = null;
    if (isset($in['listId'])) {
        $listaNueva = q1('SELECT * FROM list WHERE id = ? AND board_id = ?', [$in['listId'], $destinoBoard['id']]);
        if ($listaNueva === null) { error_api(404, 'E_NOT_FOUND', 'List not found'); }
        if ((string)$listaNueva['id'] === (string)$lista['id']) { $listaNueva = null; }
    }
    if ($boardNuevo !== null && $listaNueva === null) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'List must be present'); }
    $destinoLista = $listaNueva ?? $lista;
    $destinoProyecto = $proyectoNuevo ?? $proyecto;
    $cambiaProyecto = $proyectoNuevo !== null && (string)$proyectoNuevo['id'] !== (string)$proyecto['id'];
    $finita = in_array($destinoLista['type'], LISTAS_FINITAS, true);
    if ($finita && !array_key_exists('position', $in)) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Position must be present'); }

    // Cerrada o abierta según la lista destino (igual que al mover)
    $cerrada = (bool)$tarjeta['is_closed'];
    if ($listaNueva !== null) {
        if ($cerrada) { if ($listaNueva['type'] === 'active') { $cerrada = false; } }
        elseif ($listaNueva['type'] === 'closed') { $cerrada = true; }
    }
    $nombre = $in['name'] ?? null;
    if ($nombre === null || $nombre === '') { $nombre = $tarjeta['name'] . ' (' . palabra_copia($u['language'] ?? null) . ')'; }

    $cardId = nuevo_id();
    $creada = en_transaccion(function () use ($in, $tarjeta, $boardNuevo, $destinoBoard, $destinoLista, $listaNueva, $finita, $cerrada, $nombre, $cardId, $u, $cambiaProyecto) {
        $posicion = null;
        if ($finita) {
            $lugar = insertar_en_posicion((float)($in['position'] ?? 0), tarjetas_de_lista((string)$destinoLista['id']));
            aplicar_reposiciones('card', $lugar['repositions']);
            $posicion = $lugar['position'];
        }
        insertar_fila('card', [
            'id' => $cardId, 'board_id' => $destinoBoard['id'], 'list_id' => $destinoLista['id'], 'creator_user_id' => $u['id'],
            // prev_list_id apuntaría a una lista de otro board: solo se copia dentro del mismo board (Planka la copia siempre)
            'prev_list_id' => $boardNuevo === null ? $tarjeta['prev_list_id'] : null,
            'type' => $tarjeta['type'], 'position' => $posicion, 'name' => $nombre, 'description' => $tarjeta['description'],
            'due_date' => $tarjeta['due_date'], 'is_due_completed' => $tarjeta['is_due_completed'], 'stopwatch' => $tarjeta['stopwatch'],
            'comments_total' => 0, 'is_closed' => $cerrada,
        ]);
        q('UPDATE card SET list_changed_at = UTC_TIMESTAMP(3) WHERE id = ?', [$cardId]);

        $miembros = array_flip(array_map('strval', array_column(q('SELECT user_id FROM board_membership WHERE board_id = ?', [$destinoBoard['id']])->fetchAll(), 'user_id')));
        $nuevos = ['cardMemberships' => [], 'cardLabels' => [], 'taskLists' => [], 'tasks' => [], 'attachments' => []];
        foreach (filas_en('card_membership', 'card_id', [(string)$tarjeta['id']]) as $cm) {
            if (!isset($miembros[(string)$cm['user_id']])) { continue; }
            $id = nuevo_id();
            insertar_fila('card_membership', ['id' => $id, 'card_id' => $cardId, 'user_id' => $cm['user_id']]);
            $nuevos['cardMemberships'][] = $id;
        }

        if ($boardNuevo !== null) {
            $viejas = q('SELECT l.* FROM label l JOIN card_label cl ON cl.label_id = l.id WHERE cl.card_id = ? ORDER BY cl.id', [$tarjeta['id']])->fetchAll();
            $etiquetas = etiquetas_equivalentes($viejas, (string)$boardNuevo['id']);
        } else {
            $etiquetas = array_map('strval', array_column(filas_en('card_label', 'card_id', [(string)$tarjeta['id']]), 'label_id'));
        }
        foreach ($etiquetas as $labelId) {
            $id = nuevo_id();
            insertar_fila('card_label', ['id' => $id, 'card_id' => $cardId, 'label_id' => $labelId]);
            $nuevos['cardLabels'][] = $id;
        }

        $listasTareas = filas_en('task_list', 'card_id', [(string)$tarjeta['id']], 'position, id');
        $nuevaLista = [];
        foreach ($listasTareas as $tl) {
            $id = nuevo_id();
            $nuevaLista[(string)$tl['id']] = $id;
            insertar_fila('task_list', ['id' => $id, 'card_id' => $cardId, 'position' => $tl['position'], 'name' => $tl['name'],
                'show_on_front_of_card' => $tl['show_on_front_of_card'], 'hide_completed_tasks' => $tl['hide_completed_tasks']]);
            $nuevos['taskLists'][] = $id;
        }
        foreach (filas_en('task', 'task_list_id', array_column($listasTareas, 'id'), 'position, id') as $t) {
            $id = nuevo_id();
            $asignado = $t['assignee_user_id'] !== null && isset($miembros[(string)$t['assignee_user_id']]) ? $t['assignee_user_id'] : null;
            insertar_fila('task', ['id' => $id, 'task_list_id' => $nuevaLista[(string)$t['task_list_id']], 'linked_card_id' => $t['linked_card_id'],
                'assignee_user_id' => $asignado, 'position' => $t['position'], 'name' => $t['name'], 'is_completed' => $t['is_completed']]);
            $nuevos['tasks'][] = $id;
        }

        $nuevoAdjunto = [];
        foreach (filas_en('attachment', 'card_id', [(string)$tarjeta['id']]) as $a) {
            $id = nuevo_id();
            $nuevoAdjunto[(string)$a['id']] = $id;
            insertar_fila('attachment', ['id' => $id, 'card_id' => $cardId, 'creator_user_id' => $u['id'], 'type' => $a['type'], 'data' => $a['data'], 'name' => $a['name']]);
            $subido = $a['type'] === 'file' ? (json_decode((string)$a['data'], true)['uploadedFileId'] ?? null) : null;
            if ($subido !== null) {
                q('UPDATE uploaded_file SET references_total = references_total + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$subido]);
            }
            $nuevos['attachments'][] = $id;
        }
        if ($tarjeta['cover_attachment_id'] !== null && isset($nuevoAdjunto[(string)$tarjeta['cover_attachment_id']])) {
            actualizar_fila('card', $cardId, ['cover_attachment_id' => $nuevoAdjunto[(string)$tarjeta['cover_attachment_id']]]);
        }
        $campos = copiar_campos_personalizados($tarjeta, $cardId, $boardNuevo !== null, $cambiaProyecto);

        if ($u['subscribe_to_own_cards']) {
            insertar_fila('card_subscription', ['id' => nuevo_id(), 'card_id' => $cardId, 'user_id' => $u['id'], 'is_permanent' => 1]);
        }
        return $nuevos + ['groups' => $campos['groups'], 'fields' => $campos['fields'], 'values' => $campos['values']];
    });

    $fila = q1('SELECT * FROM card WHERE id = ?', [$cardId]);
    $incluido = [
        'cardMemberships' => presentar_filas('card_membership', filas_en('card_membership', 'id', $creada['cardMemberships'])),
        'cardLabels' => presentar_filas('card_label', filas_en('card_label', 'id', $creada['cardLabels'])),
        'taskLists' => presentar_filas('task_list', filas_en('task_list', 'id', $creada['taskLists'])),
        'tasks' => presentar_filas('task', filas_en('task', 'id', $creada['tasks'])),
        'customFieldGroups' => presentar_filas('custom_field_group', filas_en('custom_field_group', 'id', $creada['groups'])),
        'customFields' => presentar_filas('custom_field', filas_en('custom_field', 'id', $creada['fields'])),
        'customFieldValues' => presentar_filas('custom_field_value', filas_en('custom_field_value', 'id', $creada['values'])),
        'attachments' => array_map('presentar_attachment', filas_en('attachment', 'id', $creada['attachments'])),
    ];
    $item = presentar('card', $fila);
    emitir_evento('cardCreate', ['item' => $item, 'included' => [
        'projects' => [presentar('project', $destinoProyecto)], 'boards' => [presentar('board', $destinoBoard)], 'lists' => [presentar('list', $destinoLista)],
        ...$incluido,
    ]], null, $u, ['boards' => [(string)$destinoBoard['id']], 'project' => null, 'users' => []]);
    if ($u['subscribe_to_own_cards']) {
        emitir_cambio('cardUpdate', ['item' => ['id' => $cardId, 'isSubscribed' => true]], ['boards' => [], 'project' => null, 'users' => [(string)$u['id']]]);
    }
    registrar_accion($cardId, (string)$u['id'], 'createCard',
        ['card' => ['name' => $fila['name']], 'list' => lista_para_accion($destinoLista)], (string)$destinoBoard['id']);
    json(200, ['item' => $item, 'included' => $incluido]);
}

/** POST /api/cards/:id/read-notifications — marca como leídas mis notificaciones de la tarjeta. */
function api_tarjeta_leer_notificaciones(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['id']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['board']['id'])) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }

    $ids = array_map('strval', array_column(q('SELECT id FROM notification WHERE user_id = ? AND card_id = ? AND is_read = 0 ORDER BY id',
        [$u['id'], $in['id']])->fetchAll(), 'id'));
    if ($ids !== []) {
        q('UPDATE notification SET is_read = 1, updated_at = UTC_TIMESTAMP(3) WHERE id IN (' . marcas(count($ids)) . ')', $ids);
    }
    $notificaciones = [];
    foreach (filas_en('notification', 'id', $ids) as $n) {
        $item = presentar('notification', $n);
        $notificaciones[] = $item;
        emitir_evento('notificationUpdate', ['item' => $item], null, $u, ['boards' => [], 'project' => null, 'users' => [(string)$u['id']]]);
    }
    json(200, ['item' => presentar('card', $camino['card']), 'included' => ['notifications' => $notificaciones]]);
}

/** DELETE /api/cards/:id — solo un editor del board (ni el admin ni el manager sin membresía). */
function api_tarjeta_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'list' => $lista, 'board' => $board, 'project' => $proyecto] = $camino;
    exigir_editor($u, (string)$board['id'], 'Card not found');

    en_transaccion(fn() => borrar_tarjetas([(string)$tarjeta['id']]));
    $item = presentar('card', $tarjeta);
    emitir_evento('cardDelete', ['item' => $item, 'included' => [
        'projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)], 'lists' => [presentar('list', $lista)],
    ]], null, $u, ['boards' => [(string)$board['id']], 'project' => null, 'users' => []]);
    json(200, ['item' => $item]);
}
