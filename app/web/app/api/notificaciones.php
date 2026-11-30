<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../notificaciones.php';
require_once __DIR__ . '/../servicios_aviso.php';

// ============================================================
//  Notificaciones en la app (notifications/*.js de Planka) y servicios de notificación
//  (notification-services/*.js). El envío de los avisos lo hace el cron (servicios_aviso.php).
// ============================================================

const FORMATOS_SERVICIO = ['text', 'markdown', 'html'];
/** Tope de servicios por usuario y por board (create-one-in-*.js de Planka). */
const MAX_SERVICIOS = 5;
/** Tope de notificaciones sin leer que devuelve GET /api/notifications. */
const MAX_NOTIFICACIONES = 100;

/** Alcance de los eventos de una notificación: solo su dueño. */
function alcance_notificacion(array $notif): array {
    return ['boards' => [], 'project' => null, 'users' => [(string)$notif['user_id']]];
}

/** Usuarios (presentados para $u) que crearon las notificaciones $notifs. */
function creadores_presentados(array $notifs, array $u): array {
    $ids = array_values(array_filter(array_map(fn($n) => $n['creator_user_id'] === null ? null : (string)$n['creator_user_id'], $notifs)));
    return usuarios_presentados($ids, $u);
}

/** GET /api/notifications — mis no leídas, de la más nueva a la más vieja (hasta 100). */
function api_notificaciones_index(array $params): never {
    $u = usuario_api();
    $filas = q('SELECT * FROM notification WHERE user_id = ? AND is_read = 0 ORDER BY id DESC LIMIT ' . MAX_NOTIFICACIONES, [$u['id']])->fetchAll();
    json(200, ['items' => presentar_filas('notification', $filas), 'included' => ['users' => creadores_presentados($filas, $u)]]);
}

/** Notificación mía o 404 'Notification not found'. */
function notificacion_mia(string $id, array $u): array {
    $n = q1('SELECT * FROM notification WHERE id = ? AND user_id = ?', [$id, $u['id']]);
    if ($n === null) { error_api(404, 'E_NOT_FOUND', 'Notification not found'); }
    return $n;
}

/** GET /api/notifications/:id */
function api_notificacion_ver(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $n = notificacion_mia($in['id'], $u);
    json(200, ['item' => presentar('notification', $n), 'included' => ['users' => creadores_presentados([$n], $u)]]);
}

/** PATCH /api/notifications/:id {isRead?} */
function api_notificacion_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true], 'isRead' => ['tipo' => 'boolean']]);
    $previa = notificacion_mia($in['id'], $u);
    $valores = isset($in['isRead']) ? ['is_read' => $in['isRead']] : [];
    $fila = actualizar_fila('notification', $in['id'], $valores);
    emitir_evento('notificationUpdate', ['item' => presentar('notification', $fila)], ['item' => presentar('notification', $previa)],
        $u, alcance_notificacion($fila));
    json(200, ['item' => presentar('notification', $fila)]);
}

/** POST /api/notifications/read-all — marca todas mis no leídas; devuelve las que cambió. */
function api_notificaciones_leer_todas(array $params): never {
    $u = usuario_api();
    $filas = en_transaccion(function () use ($u) {
        $ids = q('SELECT id FROM notification WHERE user_id = ? AND is_read = 0 ORDER BY id FOR UPDATE', [$u['id']])->fetchAll(PDO::FETCH_COLUMN);
        $nuevas = [];
        foreach ($ids as $id) { $nuevas[] = actualizar_fila('notification', (string)$id, ['is_read' => true]); }
        return $nuevas;
    });
    // Sin prevData, como Planka (read-all-for-user.js).
    foreach ($filas as $fila) {
        emitir_evento('notificationUpdate', ['item' => presentar('notification', $fila)], null, $u, alcance_notificacion($fila));
    }
    json(200, ['items' => presentar_filas('notification', $filas)]);
}

// ---------------- Servicios de notificación ----------------

/** Alcance de los eventos de un servicio: su dueño, o los managers del proyecto si es de un board. */
function alcance_servicio(array $servicio, ?array $proyecto): array {
    $usuarios = $servicio['user_id'] !== null ? [(string)$servicio['user_id']]
        : array_map('strval', q('SELECT user_id FROM project_manager WHERE project_id = ? ORDER BY id', [$proyecto['id']])->fetchAll(PDO::FETCH_COLUMN));
    return ['boards' => [], 'project' => null, 'users' => $usuarios];
}

/** Lo que va en `included` del webhook: el usuario dueño, o el proyecto y el board. */
function incluidos_servicio(array $camino, array $u): array {
    return isset($camino['user'])
        ? ['users' => [presentar('user_account', $camino['user'], $u)]]
        : ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])]];
}

/**
 * Camino de un servicio ['servicio', 'user'] o ['servicio', 'board', 'project']; null si el servicio
 * no existe o su usuario/board ya no existe (getPathToUserById).
 */
function camino_servicio(string $id): ?array {
    $s = q1('SELECT * FROM notification_service WHERE id = ?', [$id]);
    if ($s === null) { return null; }
    if ($s['user_id'] !== null) {
        $user = q1('SELECT * FROM user_account WHERE id = ?', [$s['user_id']]);
        return $user === null ? null : ['servicio' => $s, 'user' => $user];
    }
    $c = $s['board_id'] === null ? null : camino_board((string)$s['board_id']);
    return $c === null ? null : ['servicio' => $s, ...$c];
}

/** Camino del servicio si $u puede tocarlo (dueño, o manager del proyecto del board); si no, 404. */
function servicio_propio(string $id, array $u): array {
    $nf = 'Notification service not found';
    $c = camino_servicio($id);
    if ($c === null) { error_api(404, 'E_NOT_FOUND', $nf); }
    if (isset($c['user'])) {
        if ((string)$c['user']['id'] !== (string)$u['id']) { error_api(404, 'E_NOT_FOUND', $nf); }   // Forbidden
    } elseif (!es_manager((string)$u['id'], (string)$c['project']['id'])) {
        error_api(404, 'E_NOT_FOUND', $nf);   // Forbidden
    }
    return $c;
}

/**
 * Alta de un servicio con el tope de MAX_SERVICIOS por dueño ($columna = user_id|board_id). Bloquea la fila del
 * dueño para que dos altas simultáneas no pasen el tope juntas. Devuelve la fila o null si se alcanzó el límite.
 */
function crear_servicio(string $columna, string $dueno, array $in): ?array {
    $id = nuevo_id();
    $tabla = $columna === 'user_id' ? 'user_account' : 'board';
    $creada = en_transaccion(function () use ($columna, $dueno, $in, $id, $tabla) {
        q("SELECT id FROM `$tabla` WHERE id = ? FOR UPDATE", [$dueno]);
        $total = (int)qv("SELECT COUNT(*) FROM notification_service WHERE `$columna` = ?", [$dueno]);
        if ($total >= MAX_SERVICIOS) { return false; }
        insertar_fila('notification_service', ['id' => $id, $columna => $dueno, 'url' => $in['url'], 'format' => $in['format']]);
        return true;
    });
    return $creada ? q1('SELECT * FROM notification_service WHERE id = ?', [$id]) : null;
}

/** POST /api/users/:userId/notification-services {url, format} — solo para mí. */
function api_servicio_crear_en_usuario(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'userId' => ['tipo' => 'id', 'requerido' => true],
        'url' => ['max' => 512, 'requerido' => true],
        'format' => ['en' => FORMATOS_SERVICIO, 'requerido' => true],
    ]);
    if ($in['userId'] !== (string)$u['id']) { error_api(404, 'E_NOT_FOUND', 'User not found'); }   // Forbidden
    $fila = crear_servicio('user_id', $in['userId'], $in);
    if ($fila === null) { error_api(409, 'E_CONFLICT', 'Limit reached'); }
    $item = presentar('notification_service', $fila);
    emitir_evento('notificationServiceCreate', ['item' => $item, 'included' => incluidos_servicio(['user' => $u], $u)], null, $u, alcance_servicio($fila, null));
    json(200, ['item' => $item]);
}

/** POST /api/boards/:boardId/notification-services {url, format} — manager del proyecto. */
function api_servicio_crear_en_board(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'url' => ['max' => 512, 'requerido' => true],
        'format' => ['en' => FORMATOS_SERVICIO, 'requerido' => true],
    ]);
    $camino = camino_board($in['boardId']);
    if ($camino === null || !es_manager((string)$u['id'], (string)$camino['project']['id'])) {
        error_api(404, 'E_NOT_FOUND', 'Board not found');   // inexistente o Forbidden
    }
    $fila = crear_servicio('board_id', $in['boardId'], $in);
    if ($fila === null) { error_api(409, 'E_CONFLICT', 'Limit reached'); }
    $item = presentar('notification_service', $fila);
    emitir_evento('notificationServiceCreate', ['item' => $item, 'included' => incluidos_servicio($camino, $u)], null, $u, alcance_servicio($fila, $camino['project']));
    json(200, ['item' => $item]);
}

/** PATCH /api/notification-services/:id {url?, format?} */
function api_servicio_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'url' => ['max' => 512, 'noVacio' => true],
        'format' => ['en' => FORMATOS_SERVICIO],
    ]);
    $camino = servicio_propio($in['id'], $u);
    $fila = actualizar_fila('notification_service', $in['id'], array_intersect_key($in, array_flip(['url', 'format'])));
    emitir_evento('notificationServiceUpdate', ['item' => presentar('notification_service', $fila), 'included' => incluidos_servicio($camino, $u)],
        ['item' => presentar('notification_service', $camino['servicio'])], $u, alcance_servicio($fila, $camino['project'] ?? null));
    json(200, ['item' => presentar('notification_service', $fila)]);
}

/** DELETE /api/notification-services/:id */
function api_servicio_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = servicio_propio($in['id'], $u);
    q('DELETE FROM notification_service WHERE id = ?', [$in['id']]);
    $item = presentar('notification_service', $camino['servicio']);
    emitir_evento('notificationServiceDelete', ['item' => $item, 'included' => incluidos_servicio($camino, $u)], null, $u,
        alcance_servicio($camino['servicio'], $camino['project'] ?? null));
    json(200, ['item' => $item]);
}

/** POST /api/notification-services/:id/test — encola un aviso de prueba (lo manda el cron). */
function api_servicio_probar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = servicio_propio($in['id'], $u);
    $s = $camino['servicio'];
    $idioma = idioma_de($u);
    encolar_aviso_servicios([['url' => $s['url'], 'format' => $s['format']]], texto_aviso('prueba.titulo', $idioma), [
        'text' => texto_aviso('prueba.text', $idioma),
        'markdown' => texto_aviso('prueba.markdown', $idioma),
        'html' => texto_aviso('prueba.html', $idioma),
    ]);
    json(200, ['item' => presentar('notification_service', $s)]);
}
