<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../x/automatizacion/motor.php';

// ============================================================
//  Etiquetas del board (labels/*.js de Planka) y etiquetas de tarjeta (card-labels/*.js).
// ============================================================

// Label.COLORS de Planka
const COLORES_ETIQUETA = ['muddy-grey', 'autumn-leafs', 'morning-sky', 'antique-blue', 'egg-yellow', 'desert-sand',
    'dark-granite', 'fresh-salad', 'lagoon-blue', 'midnight-blue', 'light-orange', 'pumpkin-orange', 'light-concrete',
    'sunny-grass', 'navy-blue', 'lilac-eyes', 'apricot-red', 'orange-peel', 'silver-glint', 'bright-moss', 'deep-ocean',
    'summer-sky', 'berry-red', 'light-cocoa', 'grey-stone', 'tank-green', 'coral-green', 'sugar-plum', 'pink-tulip',
    'shady-rust', 'wet-rock', 'wet-moss', 'turquoise-sea', 'lavender-fields', 'piggy-red', 'light-mud', 'gun-metal',
    'modern-green', 'french-coast', 'sweet-lilac', 'red-burgundy', 'pirate-gold'];

/** ['label', 'board', 'project'] de una etiqueta, o null. */
function camino_etiqueta(string $labelId): ?array {
    $l = q1('SELECT * FROM label WHERE id = ?', [$labelId]);
    $c = $l === null ? null : camino_board((string)$l['board_id']);
    return $c === null ? null : ['label' => $l, ...$c];
}

/** Alcance de los eventos: los suscriptos al board. */
function alcance_board_etiqueta(string $boardId): array {
    return ['boards' => [$boardId], 'project' => null, 'users' => []];
}

/** Avisa (sin webhooks, como Planka) las etiquetas que se corrieron para hacer lugar. */
function emitir_etiquetas_reposicionadas(array $reposiciones, array $alcance): void {
    foreach ($reposiciones as $r) {
        emitir_cambio('labelUpdate', ['item' => ['id' => (string)$r['id'], 'position' => $r['position']]], $alcance);
    }
}

/** POST /api/boards/:boardId/labels {position, name?, color} */
function api_etiqueta_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0, 'requerido' => true],
        'name' => ['max' => 128, 'noVacio' => true, 'nulo' => true],
        'color' => ['en' => COLORES_ETIQUETA, 'requerido' => true],
    ]);
    $camino = camino_board($in['boardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    exigir_editor($u, $in['boardId'], 'Board not found');
    $alcance = alcance_board_etiqueta($in['boardId']);

    $id = nuevo_id();
    $reposiciones = [];
    en_transaccion(function () use ($in, $id, &$reposiciones) {
        $lugar = insertar_en_posicion((float)$in['position'], filas_en('label', 'board_id', [$in['boardId']], 'position, id'));
        aplicar_reposiciones('label', $lugar['repositions']);
        $reposiciones = $lugar['repositions'];
        insertar_fila('label', ['id' => $id, 'board_id' => $in['boardId'], 'position' => $lugar['position'],
            'name' => $in['name'] ?? null, 'color' => $in['color']]);
    });
    emitir_etiquetas_reposicionadas($reposiciones, $alcance);
    $item = presentar('label', q1('SELECT * FROM label WHERE id = ?', [$id]));
    emitir_evento('labelCreate', ['item' => $item, 'included' => ['projects' => [presentar('project', $camino['project'])],
        'boards' => [presentar('board', $camino['board'])]]], null, $u, $alcance);
    json(200, ['item' => $item]);
}

/** PATCH /api/labels/:id {position?, name?, color?} */
function api_etiqueta_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'min' => 0],
        'name' => ['max' => 128, 'noVacio' => true, 'nulo' => true],
        'color' => ['en' => COLORES_ETIQUETA],
    ]);
    $camino = camino_etiqueta($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Label not found'); }
    $etiqueta = $camino['label'];
    exigir_editor($u, (string)$etiqueta['board_id'], 'Label not found');
    $alcance = alcance_board_etiqueta((string)$etiqueta['board_id']);

    $valores = array_intersect_key($in, array_flip(['position', 'name', 'color']));
    $reposiciones = [];
    $fila = en_transaccion(function () use ($in, $etiqueta, &$valores, &$reposiciones) {
        if (isset($valores['position'])) {
            $otras = array_values(array_filter(filas_en('label', 'board_id', [(string)$etiqueta['board_id']], 'position, id'),
                fn($l) => (string)$l['id'] !== (string)$etiqueta['id']));
            $lugar = insertar_en_posicion((float)$valores['position'], $otras);
            aplicar_reposiciones('label', $lugar['repositions']);
            $reposiciones = $lugar['repositions'];
            $valores['position'] = $lugar['position'];
        }
        return actualizar_fila('label', $in['id'], $valores);
    });
    emitir_etiquetas_reposicionadas($reposiciones, $alcance);
    $item = presentar('label', $fila);
    emitir_evento('labelUpdate', ['item' => $item, 'included' => ['projects' => [presentar('project', $camino['project'])],
        'boards' => [presentar('board', $camino['board'])]]], ['item' => presentar('label', $etiqueta)], $u, $alcance);
    json(200, ['item' => $item]);
}

/** DELETE /api/labels/:id — también la saca de todas las tarjetas (card_label), sin un evento por cada una, como Planka. */
function api_etiqueta_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_etiqueta($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Label not found'); }
    $etiqueta = $camino['label'];
    exigir_editor($u, (string)$etiqueta['board_id'], 'Label not found');

    en_transaccion(function () use ($etiqueta) {
        q('DELETE FROM card_label WHERE label_id = ?', [$etiqueta['id']]);
        q('DELETE FROM label WHERE id = ?', [$etiqueta['id']]);
    });
    $item = presentar('label', $etiqueta);
    emitir_evento('labelDelete', ['item' => $item, 'included' => ['projects' => [presentar('project', $camino['project'])],
        'boards' => [presentar('board', $camino['board'])]]], null, $u, alcance_board_etiqueta((string)$etiqueta['board_id']));
    json(200, ['item' => $item]);
}

/** POST /api/cards/:cardId/card-labels {labelId} — la etiqueta tiene que ser del mismo board que la tarjeta. */
function api_card_label_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['cardId' => ['tipo' => 'id', 'requerido' => true], 'labelId' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'list' => $lista, 'board' => $board, 'project' => $proyecto] = $camino;
    exigir_editor($u, (string)$board['id'], 'Card not found');
    $etiqueta = q1('SELECT * FROM label WHERE id = ? AND board_id = ?', [$in['labelId'], $board['id']]);
    if ($etiqueta === null) { error_api(404, 'E_NOT_FOUND', 'Label not found'); }

    $id = nuevo_id();
    o_409_si_duplicado(fn() => insertar_fila('card_label', ['id' => $id, 'card_id' => $in['cardId'], 'label_id' => $in['labelId']]),
        'Label already in card');
    $item = presentar('card_label', q1('SELECT * FROM card_label WHERE id = ?', [$id]));
    emitir_evento('cardLabelCreate', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)],
        'boards' => [presentar('board', $board)], 'labels' => [presentar('label', $etiqueta)],
        'lists' => [presentar('list', $lista)], 'cards' => [presentar('card', $tarjeta)]]],
        null, $u, alcance_board_etiqueta((string)$board['id']));
    x_evento('etiqueta_agregada', (string)$board['id'], $in['cardId'], ['labelId' => $in['labelId']], (string)$u['id']);   // automatización (T24)
    json(200, ['item' => $item]);
}

/** DELETE /api/cards/:cardId/card-labels/labelId::labelId */
function api_card_label_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['cardId' => ['tipo' => 'id', 'requerido' => true], 'labelId' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'list' => $lista, 'board' => $board, 'project' => $proyecto] = $camino;
    exigir_editor($u, (string)$board['id'], 'Card not found');
    $fila = q1('SELECT * FROM card_label WHERE card_id = ? AND label_id = ?', [$in['cardId'], $in['labelId']]);
    if ($fila === null) { error_api(404, 'E_NOT_FOUND', 'Label not in card'); }

    q('DELETE FROM card_label WHERE id = ?', [$fila['id']]);
    $item = presentar('card_label', $fila);
    emitir_evento('cardLabelDelete', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)],
        'boards' => [presentar('board', $board)], 'lists' => [presentar('list', $lista)], 'cards' => [presentar('card', $tarjeta)]]],
        null, $u, alcance_board_etiqueta((string)$board['id']));
    json(200, ['item' => $item]);
}
