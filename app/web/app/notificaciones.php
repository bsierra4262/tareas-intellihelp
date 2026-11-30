<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/presentar.php';
require_once __DIR__ . '/eventos.php';
require_once __DIR__ . '/api/escritura.php';
require_once __DIR__ . '/correo/plantillas.php';

// ============================================================
//  Notificaciones en la app y colas de avisos (helpers notifications/create-one.js y
//  actions/create-one.js de Planka). Lo que va afuera de la app (correo y servicios) se ENCOLA
//  (correo_cola, servicio_envio) y lo manda el cron; si la cola falla, no tira: va a error_log,
//  porque la escritura que lo originó ya está hecha.
// ============================================================

/** Tipos de acción que generan notificación en la app (los demás son solo historial). */
const ACCIONES_NOTIFICABLES_INTERNAS = ['moveCard', 'addMemberToCard'];
/** De las anteriores, las que van solo a una persona (la agregada). */
const ACCIONES_NOTIFICABLES_PERSONALES = ['addMemberToCard'];
/** Tipos de acción que se avisan a los servicios del board. */
const ACCIONES_NOTIFICABLES_EXTERNAS = ['createCard', 'moveCard'];

/** Ids (texto) de los suscriptos a la tarjeta, sin $excepto. */
function suscriptores_tarjeta(string $cardId, ?string $excepto): array {
    $filas = q('SELECT user_id FROM card_subscription WHERE card_id = ? ORDER BY id', [$cardId])->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map('strval', $filas), fn($id) => $id !== $excepto));
}

/** Ids (texto) de los suscriptos al board, sin $excepto. */
function suscriptores_board(string $boardId, ?string $excepto): array {
    $filas = q('SELECT user_id FROM board_subscription WHERE board_id = ? ORDER BY id', [$boardId])->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map('strval', $filas), fn($id) => $id !== $excepto));
}

/** Idioma del usuario, o el de la instalación si no eligió. */
function idioma_de(?array $usuario): string {
    return (string)(($usuario['language'] ?? null) ?: ((config_app()['idioma_defecto'] ?? '') ?: 'es-ES'));
}

/**
 * ¿Esta persona acepta correos? Su preferencia (x_preferencia.correo) es 'nunca' => false. Sin fila, o si la
 * consulta falla (tabla ausente), true: ante la duda, el comportamiento de siempre.
 */
function correo_permitido(string $userId): bool {
    try {
        return qv('SELECT correo FROM x_preferencia WHERE user_id = ?', [$userId]) !== 'nunca';
    } catch (Throwable $e) {
        error_log('correo_permitido: ' . $e->getMessage());
        return true;
    }
}

/** Encola un correo. No tira: si falla, error_log. */
function encolar_correo(string $para, string $asunto, string $html, string $texto): void {
    try {
        q("INSERT INTO correo_cola (para, asunto, html, texto, intentos, proximo, estado, creado)
           VALUES (?, ?, ?, ?, 0, UTC_TIMESTAMP(3), 'pendiente', UTC_TIMESTAMP(3))", [$para, $asunto, $html, $texto]);
    } catch (Throwable $e) {
        error_log('encolar_correo: no se encoló el correo a ' . $para . ': ' . $e->getMessage());
    }
}

/**
 * Encola un aviso por servicio ($servicios = [{url, format}]). $cuerpos = {text, markdown, html}:
 * el cron manda el del formato de cada servicio. No tira: si falla, error_log.
 */
function encolar_aviso_servicios(array $servicios, string $titulo, array $cuerpos): void {
    try {
        $json = json_evento($cuerpos);
        foreach ($servicios as $s) {
            q("INSERT INTO servicio_envio (url, formato, titulo, cuerpos, intentos, proximo, estado, creado)
               VALUES (?, ?, ?, ?, 0, UTC_TIMESTAMP(3), 'pendiente', UTC_TIMESTAMP(3))", [$s['url'], $s['format'], $titulo, $json]);
        }
    } catch (Throwable $e) {
        error_log('encolar_aviso_servicios: no se encolaron los avisos: ' . $e->getMessage());
    }
}

/** [{url, format}] de los notification_service que cumplen $donde (user_id o board_id). */
function servicios_de(string $columna, string $id): array {
    return array_map(fn($s) => ['url' => $s['url'], 'format' => $s['format']],
        q("SELECT url, format FROM notification_service WHERE `$columna` = ? ORDER BY id", [$id])->fetchAll());
}

/** Usuario de datos públicos: lo que ve otro usuario (el "included.users" de las notificaciones). */
function usuario_publico(array $fila): array {
    return presentar('user_account', $fila, ['id' => '0', 'role' => 'boardUser']);
}

/**
 * Crea una notificación en la app para $v['userId'] y, si esa persona está activa, encola su correo
 * y los avisos a sus servicios. $v = {userId, creatorUser (fila), type, data, actionId?, commentId?}.
 * Devuelve la fila de `notification`. Solo el INSERT puede tirar; lo demás se traga y va al log.
 */
function crear_notificacion(array $v, array $card, array $board): array {
    $id = nuevo_id();
    insertar_fila('notification', [
        'id' => $id, 'user_id' => $v['userId'], 'creator_user_id' => $v['creatorUser']['id'],
        'board_id' => $card['board_id'], 'card_id' => $card['id'],
        'comment_id' => $v['commentId'] ?? null, 'action_id' => $v['actionId'] ?? null,
        'type' => $v['type'], 'data' => $v['data'], 'is_read' => 0,
    ]);
    // Como Notification.createOne de Planka: las sin leer más allá de las 100 más nuevas quedan leídas.
    try {
        q('UPDATE notification SET is_read = 1 WHERE user_id = ? AND is_read = 0 AND id NOT IN
           (SELECT id FROM (SELECT id FROM notification WHERE user_id = ? AND is_read = 0 ORDER BY id DESC LIMIT 100) AS recientes)',
            [$v['userId'], $v['userId']]);
    } catch (Throwable $e) {
        error_log('crear_notificacion: no se marcaron las notificaciones excedentes: ' . $e->getMessage());
    }
    $notif = q1('SELECT * FROM notification WHERE id = ?', [$id]);
    $creador = $v['creatorUser'];

    try {
        $item = presentar('notification', $notif);
        // Al usuario: solo el creador en included (como el socket de Planka).
        emitir_cambio('notificationCreate', ['item' => $item, 'included' => ['users' => [usuario_publico($creador)]]],
            ['boards' => [], 'project' => null, 'users' => [(string)$v['userId']]]);
        // Al webhook: con todo el contexto.
        $proyecto = q1('SELECT * FROM project WHERE id = ?', [$board['project_id']]);
        $lista = q1('SELECT * FROM list WHERE id = ?', [$card['list_id']]);
        $incluido = ['projects' => [presentar('project', $proyecto)], 'boards' => [presentar('board', $board)],
            'lists' => [presentar('list', $lista)], 'cards' => [presentar('card', $card)]];
        if (isset($v['comment'])) { $incluido['comments'] = [presentar('comment', $v['comment'])]; }
        if (isset($v['action'])) { $incluido['actions'] = [presentar('action', $v['action'])]; }
        encolar_webhooks('notificationCreate', ['item' => $item, 'included' => $incluido], null, $creador);
    } catch (Throwable $e) {
        error_log('crear_notificacion: no se emitió notificationCreate: ' . $e->getMessage());
    }

    try {
        $destinatario = q1('SELECT * FROM user_account WHERE id = ? AND is_deactivated = 0', [$v['userId']]);
        if ($destinatario !== null) {
            $idioma = idioma_de($destinatario);
            $servicios = servicios_de('user_id', (string)$destinatario['id']);
            if ($servicios !== []) {
                $aviso = aviso_notificacion($notif, $creador, $card, $board, $idioma);
                if ($aviso !== null) { encolar_aviso_servicios($servicios, $aviso['titulo'], $aviso['cuerpos']); }
            }
            if ((string)$destinatario['email'] !== '' && correo_permitido((string)$destinatario['id'])) {
                $correo = correo_notificacion($notif, $creador, $card, $board, $idioma);
                if ($correo['asunto'] !== '') { encolar_correo((string)$destinatario['email'], $correo['asunto'], $correo['html'], $correo['texto']); }
            }
        }
    } catch (Throwable $e) {
        error_log('crear_notificacion: no se encolaron los avisos: ' . $e->getMessage());
    }
    return $notif;
}

/**
 * Lo que sigue a una acción ya anotada: aviso a los suscriptores o al agregado (en la app, por correo y a sus
 * servicios) y aviso a los servicios del board. Cada parte se traga sus errores: no rompe la escritura.
 */
function notificar_accion(array $accion, array $actor, array $card, array $board): void {
    $tipo = (string)$accion['type'];
    $datos = is_string($accion['data']) ? json_decode($accion['data'], true) : $accion['data'];
    $actorId = (string)$actor['id'];

    if (in_array($tipo, ACCIONES_NOTIFICABLES_INTERNAS, true)) {
        try {
            if (in_array($tipo, ACCIONES_NOTIFICABLES_PERSONALES, true)) {
                $destinos = (string)($datos['user']['id'] ?? '') !== $actorId && isset($datos['user']['id']) ? [(string)$datos['user']['id']] : [];
            } else {
                $destinos = array_values(array_unique(array_merge(
                    suscriptores_tarjeta((string)$card['id'], $actorId), suscriptores_board((string)$board['id'], $actorId))));
            }
            foreach ($destinos as $userId) {
                try {
                    crear_notificacion(['userId' => $userId, 'creatorUser' => $actor, 'type' => $tipo, 'data' => $datos,
                        'actionId' => (string)$accion['id'], 'action' => $accion], $card, $board);
                } catch (Throwable $e) {
                    error_log("notificar_accion: no se creó la notificación para $userId: " . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('notificar_accion: no se pudo avisar a los suscriptores: ' . $e->getMessage());
        }
    }

    if (in_array($tipo, ACCIONES_NOTIFICABLES_EXTERNAS, true)) {
        try {
            $servicios = servicios_de('board_id', (string)$board['id']);
            if ($servicios !== []) {
                $aviso = aviso_notificacion(['type' => $tipo, 'data' => $datos], $actor, $card, $board, idioma_de(null));
                if ($aviso !== null) { encolar_aviso_servicios($servicios, $aviso['titulo'], $aviso['cuerpos']); }
            }
        } catch (Throwable $e) {
            error_log('notificar_accion: no se avisó a los servicios del board: ' . $e->getMessage());
        }
    }
}
