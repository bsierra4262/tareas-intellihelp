<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../notificaciones.php';
require_once __DIR__ . '/../x/automatizacion/motor.php';

// ============================================================
//  Comentarios (api/controllers/comments/*.js de Planka) y registro de actividad
//  (api/controllers/actions/*.js). El texto se guarda crudo: el Markdown se dibuja en el cliente.
// ============================================================

const LIMITE_PAGINA_COMENTARIOS = 50;

/** ['comment', 'card', 'list', 'board', 'project'] de un comentario, o null. */
function camino_comentario(string $commentId): ?array {
    $c = q1('SELECT * FROM comment WHERE id = ?', [$commentId]);
    $camino = $c === null ? null : camino_tarjeta((string)$c['card_id']);
    return $camino === null ? null : ['comment' => $c, ...$camino];
}

/** Alcance de los eventos de comentarios: los suscriptos al board. */
function alcance_board_comentario(string $boardId): array {
    return ['boards' => [$boardId], 'project' => null, 'users' => []];
}

/** `included` que lleva el webhook de un comentario: proyecto, board, lista y tarjeta. */
function incluidos_webhook_comentario(array $camino): array {
    return ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])],
        'lists' => [presentar('list', $camino['list'])], 'cards' => [presentar('card', $camino['card'])]];
}

/** Anota el cambio (lo que llega por socket) y encola los webhooks, que llevan otro `included`. No tira. */
function emitir_evento_comentario(string $evento, array $camino, array $actor, array $itemSocket, array $incluidoSocket, ?array $prev): void {
    $alcance = alcance_board_comentario((string)$camino['board']['id']);
    $dato = ['item' => $itemSocket];
    if ($incluidoSocket !== []) { $dato['included'] = $incluidoSocket; }
    emitir_cambio($evento, $dato, $alcance);
    try {
        encolar_webhooks($evento, ['item' => $itemSocket, 'included' => incluidos_webhook_comentario($camino)], $prev, $actor);
    } catch (Throwable $e) {
        error_log("emitir_evento_comentario($evento): no se encolaron los webhooks: " . $e->getMessage());
    }
}

/**
 * Comentar exige membresía: editor, o viewer con can_comment. Sin membresía -> 404 $noEncontrado
 * (el "forbidden" de Planka); viewer sin can_comment -> 403 "Not enough rights".
 */
function exigir_puede_comentar(array $u, string $boardId, string $noEncontrado): void {
    $m = membresia_board((string)$u['id'], $boardId);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', $noEncontrado); }
    if ($m['role'] !== 'editor' && !(int)$m['can_comment']) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
}

/** Ids de usuario mencionados con @[nombre](userId), sin repetir. */
function ids_mencionados(string $texto): array {
    preg_match_all('/@\[.*?\]\((.*?)\)/', $texto, $m);
    return array_values(array_unique($m[1]));
}

/** Avisos de un comentario nuevo: menciones y suscriptores (en la app, correo y servicios) y servicios del board. */
function notificar_comentario(array $comentario, array $camino, array $autor): void {
    $card = $camino['card'];
    $board = $camino['board'];
    $autorId = (string)$autor['id'];
    try {
        $mencionados = ids_mencionados((string)$comentario['text']);
        if ($mencionados !== []) {
            $miembros = array_map('strval', q('SELECT user_id FROM board_membership WHERE board_id = ?', [$board['id']])->fetchAll(PDO::FETCH_COLUMN));
            $mencionados = array_values(array_diff(array_intersect($mencionados, $miembros), [$autorId]));
        }
        $suscriptores = array_merge(suscriptores_tarjeta((string)$card['id'], $autorId), suscriptores_board((string)$board['id'], $autorId));
        $destinos = array_values(array_unique(array_merge($mencionados, array_map('strval', $suscriptores))));
        foreach ($destinos as $userId) {
            try {
                crear_notificacion(['userId' => $userId, 'creatorUser' => $autor, 'commentId' => (string)$comentario['id'],
                    'comment' => $comentario, 'data' => ['card' => ['name' => $card['name']], 'text' => $comentario['text']],
                    'type' => in_array($userId, $mencionados, true) ? 'mentionInComment' : 'commentCard'], $card, $board);
            } catch (Throwable $e) {
                error_log("notificar_comentario: no se creó la notificación para $userId: " . $e->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('notificar_comentario: no se pudo avisar a los usuarios: ' . $e->getMessage());
    }
    try {
        $servicios = servicios_de('board_id', (string)$board['id']);
        if ($servicios !== []) {
            $aviso = aviso_notificacion(['type' => 'commentCard', 'data' => ['card' => ['name' => $card['name']], 'text' => $comentario['text']]],
                $autor, $card, $board, idioma_de(null));
            if ($aviso !== null) { encolar_aviso_servicios($servicios, $aviso['titulo'], $aviso['cuerpos']); }
        }
    } catch (Throwable $e) {
        error_log('notificar_comentario: no se avisó a los servicios del board: ' . $e->getMessage());
    }
}

/** GET /api/cards/:cardId/comments?beforeId= → {items, included: {users}}, del más nuevo al más viejo. */
function api_comentarios_listar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([...$_GET, ...$params], ['cardId' => ['tipo' => 'id', 'requerido' => true], 'beforeId' => ['tipo' => 'id']]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['board']['id'])) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    json(200, pagina_con_usuarios($u, 'comment', 'card_id', $in['cardId'], $in['beforeId'] ?? null));
}

/** Una página (50, del id más nuevo al más viejo) de $tabla filtrada por $columna, con los usuarios autores. */
function pagina_con_usuarios(array $u, string $tabla, string $columna, string $valor, ?string $antesDe): array {
    $sql = "SELECT * FROM `$tabla` WHERE `$columna` = ?";
    $p = [$valor];
    if ($antesDe !== null) { $sql .= ' AND id < ?'; $p[] = $antesDe; }
    $filas = q($sql . ' ORDER BY id DESC LIMIT ' . LIMITE_PAGINA_COMENTARIOS, $p)->fetchAll();
    $ids = array_filter(array_column($filas, 'user_id'), fn($x) => $x !== null);
    return ['items' => presentar_filas($tabla, $filas), 'included' => ['users' => usuarios_presentados($ids, $u)]];
}

/** POST /api/cards/:cardId/comments {text} */
function api_comentario_crear(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['cardId' => ['tipo' => 'id', 'requerido' => true], 'text' => ['max' => 1048576, 'requerido' => true]]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    exigir_puede_comentar($u, (string)$camino['board']['id'], 'Card not found');

    $id = nuevo_id();
    $subId = nuevo_id();
    $suscribio = false;
    en_transaccion(function () use ($in, $id, $subId, $u, &$suscribio) {
        insertar_fila('comment', ['id' => $id, 'card_id' => $in['cardId'], 'user_id' => $u['id'], 'text' => $in['text']]);
        q('UPDATE card SET comments_total = comments_total + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$in['cardId']]);
        if ((int)$u['subscribe_to_card_when_commenting'] === 1
            && q1('SELECT id FROM card_subscription WHERE card_id = ? AND user_id = ?', [$in['cardId'], $u['id']]) === null) {
            insertar_fila('card_subscription', ['id' => $subId, 'card_id' => $in['cardId'], 'user_id' => $u['id'], 'is_permanent' => 1]);
            $suscribio = true;
        }
    });
    $fila = q1('SELECT * FROM comment WHERE id = ?', [$id]);
    $item = presentar('comment', $fila);
    emitir_evento_comentario('commentCreate', $camino, $u, $item, ['users' => [usuario_publico($u)]], null);
    notificar_comentario($fila, $camino, $u);
    x_evento('comentario', (string)$camino['board']['id'], $in['cardId'], ['texto' => mb_substr($in['text'], 0, 5000)], (string)$u['id']);   // automatización (T24)
    if ($suscribio) {
        emitir_cambio('cardUpdate', ['item' => ['id' => (string)$in['cardId'], 'isSubscribed' => true]],
            ['boards' => [], 'project' => null, 'users' => [(string)$u['id']]]);
    }
    json(200, ['item' => $item]);
}

/** PATCH /api/comments/:id {text?} — solo el autor. */
function api_comentario_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true], 'text' => ['max' => 1048576, 'noVacio' => true]]);
    $camino = camino_comentario($in['id']);
    if ($camino === null || (string)$camino['comment']['user_id'] !== (string)$u['id']) { error_api(404, 'E_NOT_FOUND', 'Comment not found'); }
    exigir_puede_comentar($u, (string)$camino['board']['id'], 'Comment not found');

    $fila = en_transaccion(fn() => actualizar_fila('comment', $in['id'], array_key_exists('text', $in) ? ['text' => $in['text']] : []));
    $item = presentar('comment', $fila);
    emitir_evento_comentario('commentUpdate', $camino, $u, $item, [], ['item' => presentar('comment', $camino['comment'])]);
    json(200, ['item' => $item]);
}

/** DELETE /api/comments/:id — el autor (con permiso de comentar) o un manager del proyecto. */
function api_comentario_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_comentario($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Comment not found'); }
    if (!es_manager((string)$u['id'], (string)$camino['project']['id'])) {
        if ((string)$camino['comment']['user_id'] !== (string)$u['id']) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
        exigir_puede_comentar($u, (string)$camino['board']['id'], 'Comment not found');
    }

    en_transaccion(function () use ($in, $camino) {
        q('DELETE FROM comment WHERE id = ?', [$in['id']]);
        q('UPDATE card SET comments_total = comments_total - 1, updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$camino['card']['id']]);
    });
    $item = presentar('comment', $camino['comment']);
    emitir_evento_comentario('commentDelete', $camino, $u, $item, [], null);
    json(200, ['item' => $item]);
}

/** GET /api/boards/:boardId/actions?beforeId= → {items, included: {users}} */
function api_acciones_board(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([...$_GET, ...$params], ['boardId' => ['tipo' => 'id', 'requerido' => true], 'beforeId' => ['tipo' => 'id']]);
    if (!puede_ver_board($u, $in['boardId'])) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
    json(200, pagina_con_usuarios($u, 'action', 'board_id', $in['boardId'], $in['beforeId'] ?? null));
}

/** GET /api/cards/:cardId/actions?beforeId= → {items, included: {users}} */
function api_acciones_tarjeta(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([...$_GET, ...$params], ['cardId' => ['tipo' => 'id', 'requerido' => true], 'beforeId' => ['tipo' => 'id']]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null || !puede_ver_board($u, (string)$camino['board']['id'])) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    json(200, pagina_con_usuarios($u, 'action', 'card_id', $in['cardId'], $in['beforeId'] ?? null));
}
