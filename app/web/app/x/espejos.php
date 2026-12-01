<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/extras.php';

// ============================================================
//  Tarjetas espejo (tabla x_espejo): una tarjeta (el origen) que se muestra también en una lista de otro tablero.
//  El espejo es del tablero que lo MUESTRA (el de su lista): ahí se arrastra, se mueve y se borra (editor de ese
//  tablero). Lo que se sabe del origen (`source`) depende de quién mira: sólo quien ve el tablero de la tarjeta lo
//  recibe; el resto, source:null y cardId:null ("Tarjeta espejo sin acceso", ni el id). Por eso el aviso de /changes,
//  que ven todos los del tablero, nunca lleva source ni cardId: la interfaz los completa con GET /api/x/boards/:id.
//  Un espejo por tarjeta y lista (migración 006); sólo se espejan tarjetas de listas active/closed. Los espejos que
//  se van en cascada (tarjeta, lista o tablero borrados) se avisan con x/espejos_aviso.php.
//  xMirror {id, cardId, boardId, listId, position, creatorUserId, createdAt, source?}
// ============================================================

/** Tipos de lista que reciben espejos (como las tarjetas: no archivo ni papelera). */
const X_ESPEJO_TIPOS_LISTA = ['active', 'closed'];

/** Fila del espejo con el tablero real de su lista (`tablero`), o null. */
function x_espejo_fila(string $id): ?array {
    return q1('SELECT e.*, l.board_id AS tablero FROM x_espejo e JOIN list l ON l.id = e.list_id WHERE e.id = ?', [$id]);
}

/**
 * Lo que se ve del origen: {card, labels, users, boardName, listName} o null si $u no ve el tablero de la tarjeta.
 * $vistos: caché board => puede ver (para varios espejos del mismo origen).
 */
function x_espejo_origen(string $cardId, array $u, array &$vistos = []): ?array {
    $card = q1('SELECT * FROM card WHERE id = ?', [$cardId]);
    if ($card === null) { return null; }
    $b = (string)$card['board_id'];
    $vistos[$b] ??= puede_ver_board($u, $b);
    if (!$vistos[$b]) { return null; }
    $etiquetas = q('SELECT l.* FROM card_label cl JOIN label l ON l.id = cl.label_id WHERE cl.card_id = ?
                    ORDER BY l.position IS NULL, l.position, l.id', [$cardId])->fetchAll();
    $usuarios = array_map('strval', q('SELECT user_id FROM card_membership WHERE card_id = ? ORDER BY id', [$cardId])->fetchAll(PDO::FETCH_COLUMN));
    return [
        'card' => presentar('card', $card),
        'labels' => presentar_filas('label', $etiquetas),
        'users' => usuarios_presentados($usuarios, $u),
        'boardName' => (string)qv('SELECT name FROM board WHERE id = ?', [$b]),
        'listName' => qv('SELECT name FROM list WHERE id = ?', [(string)$card['list_id']]),
    ];
}

/** xMirror de una fila de x_espejo_fila. Con $u, también `source` (lo que ese usuario ve del origen). */
function x_presentar_espejo(array $f, ?array $u = null, array &$vistos = []): array {
    $item = [
        'id' => (string)$f['id'], 'cardId' => (string)$f['card_id'], 'boardId' => (string)$f['tablero'],
        'listId' => (string)$f['list_id'], 'position' => (float)$f['posicion'] == (int)$f['posicion'] ? (int)$f['posicion'] : (float)$f['posicion'],
        'creatorUserId' => $f['creador_user_id'] === null ? null : (string)$f['creador_user_id'],
        'createdAt' => fecha_iso($f['created_at']),
    ];
    if ($u !== null) {
        $item['source'] = x_espejo_origen($item['cardId'], $u, $vistos);
        if ($item['source'] === null) { $item['cardId'] = null; }   // sin acceso: ni el id de la tarjeta
    }
    return $item;
}

/** Espejos que se muestran en el tablero (por la lista, que es la que manda si se movió de tablero). */
function x_espejos_de_tablero(string $boardId, array $u): array {
    $filas = q('SELECT e.*, l.board_id AS tablero FROM x_espejo e JOIN list l ON l.id = e.list_id
                WHERE l.board_id = ? ORDER BY e.posicion, e.id', [$boardId])->fetchAll();
    $vistos = [];
    return array_map(function ($f) use ($u, &$vistos) { return x_presentar_espejo($f, $u, $vistos); }, $filas);
}

x_extras_registrar('mirrors', fn(string $boardId, array $u) => x_espejos_de_tablero($boardId, $u));

/** Lista de $boardId que recibe espejos, o 404. */
function x_espejo_exigir_lista(string $listId, string $boardId): void {
    $l = q1('SELECT board_id, type FROM list WHERE id = ?', [$listId]);
    if ($l === null || (string)$l['board_id'] !== $boardId || !in_array($l['type'], X_ESPEJO_TIPOS_LISTA, true)) {
        error_api(404, 'E_NOT_FOUND', 'List not found');
    }
}

/** El aviso de /changes: sin source ni cardId (lo reciben todos los del tablero, vean o no el origen). */
function x_espejo_avisar(string $boardId, string $id, ?array $item): void {
    if ($item !== null) { unset($item['source'], $item['cardId']); }
    x_registrar_cambio($boardId, 'mirror', $id, $item);
}

/** POST /api/x/cards/:id/mirrors {boardId, listId, position} — ver el origen y editar el destino. */
function api_x_espejo_crear(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    $origen = x_board_de('card', $id);
    if ($origen === null || !puede_ver_board($u, $origen)) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    $in = leer_entrada([], [
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'listId' => ['tipo' => 'id', 'requerido' => true],
        'position' => ['tipo' => 'number', 'requerido' => true, 'min' => 0],
    ]);
    $destino = (string)$in['boardId'];
    x_exigir_editar($u, $destino);
    x_espejo_exigir_lista((string)$in['listId'], $destino);
    // Sólo tarjetas de listas active/closed: una archivada o en la papelera no se espeja.
    if (!in_array(qv('SELECT l.type FROM card c JOIN list l ON l.id = c.list_id WHERE c.id = ?', [$id]), X_ESPEJO_TIPOS_LISTA, true)) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Card is archived or in trash');
    }
    // Un espejo por tarjeta y lista (migración 006): si ya está, se devuelve ése (idempotente, sin aviso).
    $ya = x_espejo_de((string)$id, (string)$in['listId']);
    if ($ya !== null) { json(200, ['item' => x_presentar_espejo($ya, $u)]); }

    [$fila, $nuevo] = x_espejo_insertar((string)$id, $destino, (string)$in['listId'], $in['position'], (string)$u['id']);
    $item = x_presentar_espejo($fila, $u);
    if ($nuevo) { x_espejo_avisar($destino, (string)$fila['id'], $item); }
    json(200, ['item' => $item]);
}

/** Espejo de la tarjeta en la lista (fila de x_espejo_fila), o null. */
function x_espejo_de(string $cardId, string $listId): ?array {
    return q1('SELECT e.*, l.board_id AS tablero FROM x_espejo e JOIN list l ON l.id = e.list_id WHERE e.card_id = ? AND e.list_id = ?',
        [$cardId, $listId]);
}

/**
 * INSERT del espejo. Si otro pedido lo creó entre la consulta previa y este INSERT (UNIQUE card_id+list_id, errno
 * 1062), devuelve ése: [fila, false]. Si no, [fila nueva, true].
 */
function x_espejo_insertar(string $cardId, string $boardId, string $listId, int|float $posicion, string $creador): array {
    $eid = nuevo_id();
    try {
        q('INSERT INTO x_espejo (id, card_id, board_id, list_id, posicion, creador_user_id, created_at)
           VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(3))', [$eid, $cardId, $boardId, $listId, $posicion, $creador]);
    } catch (PDOException $e) {
        $ya = (int)($e->errorInfo[1] ?? 0) === 1062 ? x_espejo_de($cardId, $listId) : null;
        if ($ya === null) { throw $e; }
        return [$ya, false];
    }
    return [x_espejo_fila($eid), true];
}

/** Espejo de la ruta, con el usuario editor de su tablero (no lo ve: 404; lector: 403). Devuelve [u, fila]. */
function x_espejo_exigir_editar(array $params): array {
    $u = usuario_api();
    $id = x_id($params);
    $f = x_espejo_fila($id);
    if ($f === null || !puede_ver_board($u, (string)$f['tablero'])) { error_api(404, 'E_NOT_FOUND', 'Mirror not found'); }
    x_exigir_editar($u, (string)$f['tablero']);
    return [$u, $f];
}

/** PATCH /api/x/mirrors/:id {listId?, position?} — se mueve dentro del tablero que lo muestra. */
function api_x_espejo_actualizar(array $params): never {
    [$u, $f] = x_espejo_exigir_editar($params);
    $tablero = (string)$f['tablero'];
    $in = leer_entrada([], [
        'listId' => ['tipo' => 'id'],
        'position' => ['tipo' => 'number', 'min' => 0],
    ]);
    if (isset($in['listId'])) {
        x_espejo_exigir_lista((string)$in['listId'], $tablero);
        if (q1('SELECT id FROM x_espejo WHERE card_id = ? AND list_id = ? AND id <> ?', [$f['card_id'], $in['listId'], $f['id']]) !== null) {
            error_api(409, 'E_CONFLICT', 'The card already has a mirror in that list');
        }
    }
    if ($in !== []) {
        q('UPDATE x_espejo SET list_id = ?, posicion = ?, board_id = ? WHERE id = ?',
            [$in['listId'] ?? $f['list_id'], $in['position'] ?? $f['posicion'], $tablero, $f['id']]);
    }
    $item = x_presentar_espejo(x_espejo_fila((string)$f['id']), $u);
    if ($in !== []) { x_espejo_avisar($tablero, (string)$f['id'], $item); }
    json(200, ['item' => $item]);
}

/** DELETE /api/x/mirrors/:id — borra el espejo (la tarjeta original no cambia). */
function api_x_espejo_borrar(array $params): never {
    [$u, $f] = x_espejo_exigir_editar($params);
    $item = x_presentar_espejo($f, $u);
    q('DELETE FROM x_espejo WHERE id = ?', [$f['id']]);
    x_espejo_avisar((string)$f['tablero'], (string)$f['id'], null);
    json(200, ['item' => $item]);
}
