<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../acciones.php';
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  Membresías: de proyecto (project-managers), de board (board-memberships) y de tarjeta
//  (card-memberships). Reglas y mensajes de los controladores de Planka.
// ============================================================

/** POST /api/projects/:projectId/project-managers */
function api_project_manager_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['projectId' => ['tipo' => 'id', 'requerido' => true], 'userId' => ['tipo' => 'id', 'requerido' => true]]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['projectId']]);
    if ($proyecto === null) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
    // El admin puede sumar managers aunque no maneje el proyecto; los demás tienen que ser managers.
    if (!es_admin($u) && !es_manager((string)$u['id'], $in['projectId'])) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
    // Un proyecto privado tiene dueño y no admite más managers (es lo que contesta Planka con la key de ITHOS).
    if ($proyecto['owner_project_manager_id'] !== null) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    $usuario = usuario_activo($in['userId']);
    if ($usuario === null) { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    if (!in_array($usuario['role'], ['admin', 'projectOwner'], true)) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'User must be admin or project owner');
    }
    if (es_manager($in['userId'], $in['projectId'])) { error_api(409, 'E_CONFLICT', 'User already project manager'); }

    $id = nuevo_id();
    o_409_si_duplicado(fn() => insertar_fila('project_manager', ['id' => $id, 'project_id' => $in['projectId'], 'user_id' => $in['userId']]),
        'User already project manager');
    $item = presentar('project_manager', q1('SELECT * FROM project_manager WHERE id = ?', [$id]));
    emitir_evento('projectManagerCreate', ['item' => $item, 'included' => [
        'users' => [presentar('user_account', $usuario)], 'projects' => [presentar('project', $proyecto)],
    ]], null, $u, ['boards' => [], 'project' => $in['projectId'], 'users' => []]);
    json(200, ['item' => $item]);
}

/** DELETE /api/project-managers/:id */
function api_project_manager_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $manager = q1('SELECT * FROM project_manager WHERE id = ?', [$in['id']]);
    $proyecto = $manager === null ? null : q1('SELECT * FROM project WHERE id = ?', [$manager['project_id']]);
    if ($proyecto === null) { error_api(404, 'E_NOT_FOUND', 'Project manager not found'); }
    if (!es_admin($u) && !es_manager((string)$u['id'], (string)$proyecto['id'])) { error_api(404, 'E_NOT_FOUND', 'Project manager not found'); }
    if ($proyecto['owner_project_manager_id'] !== null) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    if ((int)qv('SELECT COUNT(*) FROM project_manager WHERE project_id = ? AND id <> ?', [$proyecto['id'], $in['id']]) === 0) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Must not be last');
    }

    $usuario = q1('SELECT * FROM user_account WHERE id = ?', [$manager['user_id']]);
    $relacionados = usuarios_relacionados_proyecto((string)$proyecto['id']);   // incluye al que se va: también tiene que enterarse
    en_transaccion(function () use ($in, $proyecto) {
        q('DELETE FROM project_manager WHERE id = ?', [$in['id']]);
        // Defensivo: con dueño se contesta 403 arriba, pero nunca queda un dueño sin fila.
        q('UPDATE project SET owner_project_manager_id = NULL WHERE id = ? AND owner_project_manager_id = ?', [$proyecto['id'], $in['id']]);
    });
    $item = presentar('project_manager', $manager);
    emitir_evento('projectManagerDelete', ['item' => $item, 'included' => [
        'users' => $usuario === null ? [] : [presentar('user_account', $usuario)], 'projects' => [presentar('project', $proyecto)],
    ]], null, $u, ['boards' => [], 'project' => (string)$proyecto['id'], 'users' => $relacionados]);
    json(200, ['item' => $item]);
}

/** POST /api/boards/:boardId/board-memberships */
function api_board_membership_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'userId' => ['tipo' => 'id', 'requerido' => true],
        'role' => ['en' => ['editor', 'viewer'], 'requerido' => true],
        'canComment' => ['tipo' => 'boolean', 'nulo' => true],
    ]);
    $camino = camino_board($in['boardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    ['board' => $board, 'project' => $proyecto] = $camino;
    if (!es_manager((string)$u['id'], (string)$proyecto['id'])) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    // Un manager que no es admin ni projectOwner sólo puede sumarse a sí mismo.
    if (!in_array($u['role'], ['admin', 'projectOwner'], true) && $in['userId'] !== (string)$u['id']) {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }
    $usuario = usuario_activo($in['userId']);
    if ($usuario === null) { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    if (membresia_board($in['userId'], $in['boardId']) !== null) { error_api(409, 'E_CONFLICT', 'User already board member'); }

    // editor: canComment siempre null; viewer: false salvo que lo pidan
    $puedeComentar = $in['role'] === 'editor' ? null : (bool)($in['canComment'] ?? false);
    $id = nuevo_id();
    o_409_si_duplicado(fn() => insertar_fila('board_membership', ['id' => $id, 'project_id' => $board['project_id'], 'board_id' => $board['id'],
        'user_id' => $in['userId'], 'role' => $in['role'], 'can_comment' => $puedeComentar]), 'User already board member');
    $item = presentar('board_membership', q1('SELECT * FROM board_membership WHERE id = ?', [$id]));
    emitir_evento('boardMembershipCreate', ['item' => $item, 'included' => [
        'users' => [presentar('user_account', $usuario)], 'projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)],
    ]], null, $u, ['boards' => [(string)$board['id']], 'project' => null,
        'users' => array_values(array_unique([$in['userId'], ...array_map('strval', q('SELECT user_id FROM project_manager WHERE project_id = ?',
            [$proyecto['id']])->fetchAll(PDO::FETCH_COLUMN))]))]);
    json(200, ['item' => $item]);
}

/** PATCH /api/board-memberships/:id — sólo un manager del proyecto. */
function api_board_membership_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'role' => ['en' => ['editor', 'viewer']],
        'canComment' => ['tipo' => 'boolean', 'nulo' => true],
    ]);
    $membresia = q1('SELECT * FROM board_membership WHERE id = ?', [$in['id']]);
    $camino = $membresia === null ? null : camino_board((string)$membresia['board_id']);
    if ($camino === null || !es_manager((string)$u['id'], (string)$camino['project']['id'])) {
        error_api(404, 'E_NOT_FOUND', 'Board membership not found');
    }
    ['board' => $board, 'project' => $proyecto] = $camino;

    // normalizeValues de Planka: editor => canComment null; viewer => false si queda sin valor.
    $rol = $in['role'] ?? $membresia['role'];
    $puedeComentar = array_key_exists('canComment', $in) ? $in['canComment'] : $membresia['can_comment'];
    $puedeComentar = $rol === 'editor' ? null : ($puedeComentar === null ? false : (bool)$puedeComentar);
    $valores = [];
    if ($rol !== $membresia['role']) { $valores['role'] = $rol; }
    if ($puedeComentar !== ($membresia['can_comment'] === null ? null : (bool)$membresia['can_comment'])) { $valores['can_comment'] = $puedeComentar; }

    $nueva = $valores === [] ? $membresia : actualizar_fila('board_membership', $in['id'], $valores);
    emitir_evento('boardMembershipUpdate', ['item' => presentar('board_membership', $nueva), 'included' => [
        'projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)],
    ]], ['item' => presentar('board_membership', $membresia)], $u,
        ['boards' => [(string)$board['id']], 'project' => null, 'users' => [(string)$membresia['user_id']]]);
    json(200, ['item' => presentar('board_membership', $nueva)]);
}

/** DELETE /api/board-memberships/:id — un manager del proyecto o el propio miembro (salir del board). */
function api_board_membership_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $membresia = q1('SELECT * FROM board_membership WHERE id = ?', [$in['id']]);
    $camino = $membresia === null ? null : camino_board((string)$membresia['board_id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Board membership not found'); }
    ['board' => $board, 'project' => $proyecto] = $camino;
    if ((string)$membresia['user_id'] !== (string)$u['id'] && !es_manager((string)$u['id'], (string)$proyecto['id'])) {
        error_api(404, 'E_NOT_FOUND', 'Board membership not found');
    }

    $usuarioId = (string)$membresia['user_id'];
    $usuario = q1('SELECT * FROM user_account WHERE id = ?', [$usuarioId]);
    en_transaccion(function () use ($board, $usuarioId, $in) {
        $tarjetas = ids_en('card', 'board_id', [$board['id']]);
        q('DELETE FROM board_subscription WHERE board_id = ? AND user_id = ?', [$board['id'], $usuarioId]);
        if ($tarjetas !== []) {
            $marcas = marcas(count($tarjetas));
            q("DELETE FROM card_subscription WHERE user_id = ? AND card_id IN ($marcas)", [$usuarioId, ...$tarjetas]);
            q("DELETE FROM card_membership WHERE user_id = ? AND card_id IN ($marcas)", [$usuarioId, ...$tarjetas]);
            q("UPDATE task SET assignee_user_id = NULL WHERE assignee_user_id = ? AND task_list_id IN
               (SELECT id FROM task_list WHERE card_id IN ($marcas))", [$usuarioId, ...$tarjetas]);
        }
        q('DELETE FROM board_membership WHERE id = ?', [$in['id']]);
    });
    $item = presentar('board_membership', $membresia);
    emitir_evento('boardMembershipDelete', ['item' => $item, 'included' => [
        'users' => $usuario === null ? [] : [presentar('user_account', $usuario)],
        'projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)],
    ]], null, $u, ['boards' => [(string)$board['id']], 'project' => null, 'users' => [$usuarioId]]);
    json(200, ['item' => $item]);
}

/** POST /api/cards/:cardId/card-memberships */
function api_card_membership_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['cardId' => ['tipo' => 'id', 'requerido' => true], 'userId' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'list' => $lista, 'board' => $board, 'project' => $proyecto] = $camino;
    exigir_editor($u, (string)$board['id'], 'Card not found');

    // Sólo se asigna a miembros del board: cualquier otro es "User not found" (así lo espera ITHOS).
    $usuario = q1('SELECT * FROM user_account WHERE id = ?', [$in['userId']]);
    if ($usuario === null || membresia_board($in['userId'], (string)$board['id']) === null) {
        error_api(404, 'E_NOT_FOUND', 'User not found');
    }
    if (q1('SELECT id FROM card_membership WHERE card_id = ? AND user_id = ?', [$in['cardId'], $in['userId']]) !== null) {
        error_api(409, 'E_CONFLICT', 'User already card member');
    }

    $id = nuevo_id();
    $subId = nuevo_id();
    o_409_si_duplicado(fn() => en_transaccion(function () use ($id, $subId, $in) {
        insertar_fila('card_membership', ['id' => $id, 'card_id' => $in['cardId'], 'user_id' => $in['userId']]);
        // El asignado queda suscripto a la tarjeta (si ya lo estaba, no se toca)
        if (q1('SELECT id FROM card_subscription WHERE card_id = ? AND user_id = ?', [$in['cardId'], $in['userId']]) === null) {
            insertar_fila('card_subscription', ['id' => $subId, 'card_id' => $in['cardId'], 'user_id' => $in['userId'], 'is_permanent' => 0]);
        }
    }), 'User already card member');
    $item = presentar('card_membership', q1('SELECT * FROM card_membership WHERE id = ?', [$id]));
    emitir_evento('cardMembershipCreate', ['item' => $item, 'included' => [
        'users' => [presentar('user_account', $usuario)], 'projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)],
        'lists' => [presentar('list', $lista)], 'cards' => [presentar('card', $tarjeta)],
    ]], null, $u, ['boards' => [(string)$board['id']], 'project' => null, 'users' => []]);
    registrar_accion($in['cardId'], (string)$u['id'], 'addMemberToCard', [
        'user' => ['id' => (string)$usuario['id'], 'name' => $usuario['name']],
        'card' => ['name' => $tarjeta['name']],
    ], (string)$board['id']);
    json(200, ['item' => $item]);
}

/** DELETE /api/cards/:cardId/card-memberships/userId::userId — saca a un miembro de la tarjeta (solo un editor). */
function api_card_membership_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['cardId' => ['tipo' => 'id', 'requerido' => true], 'userId' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'list' => $lista, 'board' => $board, 'project' => $proyecto] = $camino;
    exigir_editor($u, (string)$board['id'], 'Card not found');

    $membresia = q1('SELECT * FROM card_membership WHERE card_id = ? AND user_id = ?', [$in['cardId'], $in['userId']]);
    if ($membresia === null) { error_api(404, 'E_NOT_FOUND', 'User not card member'); }
    $usuario = q1('SELECT * FROM user_account WHERE id = ?', [$in['userId']]);

    // La suscripción que se creó al asignarlo (no permanente) se va con él
    $desuscripto = en_transaccion(function () use ($membresia, $in) {
        q('DELETE FROM card_membership WHERE id = ?', [$membresia['id']]);
        return q('DELETE FROM card_subscription WHERE card_id = ? AND user_id = ? AND is_permanent = 0', [$in['cardId'], $in['userId']])->rowCount() > 0;
    });
    $item = presentar('card_membership', $membresia);
    emitir_evento('cardMembershipDelete', ['item' => $item, 'included' => [
        'users' => $usuario === null ? [] : [presentar('user_account', $usuario)], 'projects' => [presentar('project', $proyecto)],
        'boards' => [presentar('board', $board)], 'lists' => [presentar('list', $lista)], 'cards' => [presentar('card', $tarjeta)],
    ]], null, $u, ['boards' => [(string)$board['id']], 'project' => null, 'users' => []]);
    if ($desuscripto) {
        emitir_cambio('cardUpdate', ['item' => ['id' => (string)$tarjeta['id'], 'isSubscribed' => false]],
            ['boards' => [], 'project' => null, 'users' => [(string)$in['userId']]]);
    }
    // removeMemberFromCard no está entre las acciones que notifican: solo queda en el historial
    registrar_accion((string)$tarjeta['id'], (string)$u['id'], 'removeMemberFromCard', [
        'user' => ['id' => (string)$in['userId'], 'name' => $usuario['name'] ?? ''],
        'card' => ['name' => $tarjeta['name']],
    ], (string)$board['id']);
    json(200, ['item' => $item]);
}
