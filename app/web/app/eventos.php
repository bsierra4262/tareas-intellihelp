<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/presentar.php';

// ============================================================
//  Bus de eventos: toda escritura, DESPUÉS del commit, llama a emitir_evento(), que
//   1. anota el cambio (tabla `cambio`) para la consulta de cada 4 s, y
//   2. encola los webhooks salientes (tabla `webhook_envio`) que manda el cron.
//  Nunca tira: una cola rota no puede convertir en 500 una escritura que ya se hizo.
// ============================================================

/** Eventos de webhook de Planka (api/models/Webhook.js, Events). */
const EVENTOS_WEBHOOK = [
    'actionCreate',
    'attachmentCreate', 'attachmentUpdate', 'attachmentDelete',
    'backgroundImageCreate', 'backgroundImageDelete',
    'baseCustomFieldGroupCreate', 'baseCustomFieldGroupUpdate', 'baseCustomFieldGroupDelete',
    'boardCreate', 'boardUpdate', 'boardDelete',
    'boardMembershipCreate', 'boardMembershipUpdate', 'boardMembershipDelete',
    'cardCreate', 'cardUpdate', 'cardDelete',
    'cardLabelCreate', 'cardLabelDelete',
    'cardMembershipCreate', 'cardMembershipDelete',
    'commentCreate', 'commentUpdate', 'commentDelete',
    'configUpdate',
    'customFieldCreate', 'customFieldUpdate', 'customFieldDelete',
    'customFieldGroupCreate', 'customFieldGroupUpdate', 'customFieldGroupDelete',
    'customFieldValueUpdate', 'customFieldValueDelete',
    'labelCreate', 'labelUpdate', 'labelDelete',
    'listCreate', 'listUpdate', 'listClear', 'listDelete',
    'notificationCreate', 'notificationUpdate',
    'notificationServiceCreate', 'notificationServiceUpdate', 'notificationServiceDelete',
    'projectCreate', 'projectUpdate', 'projectDelete',
    'projectManagerCreate', 'projectManagerDelete',
    'taskCreate', 'taskUpdate', 'taskDelete',
    'taskListCreate', 'taskListUpdate', 'taskListDelete',
    'userCreate', 'userUpdate', 'userDelete',
    'webhookCreate', 'webhookUpdate', 'webhookDelete',
];

/** JSON de lo que se guarda o se manda (mismas opciones que las respuestas de la API). */
function json_evento(mixed $v): string {
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/**
 * Publica un evento ya ocurrido. Llamarla después del commit.
 *  $data     = ['item' => ..., 'included' => [...]] ya presentado (lo que va al webhook y al registro de cambios).
 *  $prevData = lo mismo con el estado anterior (solo en las actualizaciones), o null (entonces el cuerpo
 *              del webhook no lleva la clave, como JSON.stringify con undefined en Planka).
 *  $actor    = fila de user_account de quien hizo el cambio.
 *  $alcance  = ['boards' => string[], 'project' => ?string, 'users' => string[]]: a quién le llega el cambio.
 * Cualquier error va a error_log y no sale de acá.
 */
function emitir_evento(string $evento, array $data, ?array $prevData, array $actor, array $alcance): void {
    emitir_cambio($evento, $data, $alcance);
    try {
        encolar_webhooks($evento, $data, $prevData, $actor);
    } catch (Throwable $e) {
        error_log("emitir_evento($evento): no se encolaron los webhooks: " . $e->getMessage());
    }
}

/**
 * Solo el registro de cambios, sin webhooks: para los avisos que Planka manda por socket con otra forma
 * que el webhook (p. ej. al board viejo de una tarjeta movida, {item: {id, boardId: null}}). No tira.
 */
function emitir_cambio(string $evento, array $data, array $alcance): void {
    try {
        anotar_cambio($evento, $data, $alcance);
    } catch (Throwable $e) {
        error_log("emitir_evento($evento): no se anotó el cambio: " . $e->getMessage());
    }
}

/** Usuarios relacionados con un proyecto (sus managers y los miembros de sus boards), para avisarles un borrado. */
function usuarios_relacionados_proyecto(string $proyectoId): array {
    return array_values(array_unique(array_map('strval', array_merge(
        q('SELECT user_id FROM project_manager WHERE project_id = ?', [$proyectoId])->fetchAll(PDO::FETCH_COLUMN),
        q('SELECT user_id FROM board_membership WHERE project_id = ?', [$proyectoId])->fetchAll(PDO::FETCH_COLUMN),
    ))));
}

/** Usuarios relacionados con un board (managers del proyecto y miembros del board). */
function usuarios_relacionados_board(string $boardId, string $proyectoId): array {
    return array_values(array_unique(array_map('strval', array_merge(
        q('SELECT user_id FROM project_manager WHERE project_id = ?', [$proyectoId])->fetchAll(PDO::FETCH_COLUMN),
        q('SELECT user_id FROM board_membership WHERE board_id = ?', [$boardId])->fetchAll(PDO::FETCH_COLUMN),
    ))));
}

/**
 * Alcance de un evento de board (boardCreate/Update/Delete): el board y, por usuario, los relacionados con ese
 * board (getBoardRelatedUserIds de Planka) más los admins si el proyecto es compartido (lo ven en la pantalla
 * de proyectos). Nunca por proyecto: el miembro de un board hermano no tiene que enterarse.
 */
function alcance_board(string $boardId, string $proyectoId): array {
    $usuarios = usuarios_relacionados_board($boardId, $proyectoId);
    if (q1('SELECT id FROM project WHERE id = ? AND owner_project_manager_id IS NULL', [$proyectoId]) !== null) {
        $admins = q("SELECT id FROM user_account WHERE role = 'admin' AND is_deactivated = 0")->fetchAll(PDO::FETCH_COLUMN);
        $usuarios = array_values(array_unique([...$usuarios, ...array_map('strval', $admins)]));
    }
    return ['boards' => [$boardId], 'project' => null, 'users' => $usuarios];
}

/** Una fila de `cambio` por board, otra por el proyecto (si hay) y una por usuario (esas solo con user_id). */
function anotar_cambio(string $evento, array $data, array $alcance): void {
    $destinos = [];
    foreach (array_unique(array_map('strval', $alcance['boards'] ?? [])) as $b) { $destinos[] = [$b, null, null]; }
    if (($alcance['project'] ?? null) !== null) { $destinos[] = [null, (string)$alcance['project'], null]; }
    foreach (array_unique(array_map('strval', $alcance['users'] ?? [])) as $u) { $destinos[] = [null, null, $u]; }
    if ($destinos === []) { return; }

    // El feed no lleva lo privado de otros usuarios (el webhook sí): sólo la fila de ese mismo usuario o la de un admin.
    $admins = [];
    $usuariosDestino = array_values(array_filter(array_column($destinos, 2), fn($u) => $u !== null));
    if ($usuariosDestino !== [] && cambio_lleva_usuarios($evento, $data)) {
        $marcas = implode(', ', array_fill(0, count($usuariosDestino), '?'));
        $admins = array_map('strval', q("SELECT id FROM user_account WHERE role = 'admin' AND id IN ($marcas)", $usuariosDestino)
            ->fetchAll(PDO::FETCH_COLUMN));
    }
    $publico = json_evento(cambio_sin_privados($evento, $data, null));
    $filas = implode(', ', array_fill(0, count($destinos), '(?, ?, ?, ?, ?, UTC_TIMESTAMP(3))'));
    $valores = [];
    foreach ($destinos as [$b, $p, $u]) {
        $datos = $u === null || !cambio_lleva_usuarios($evento, $data) ? $publico
            : (in_array($u, $admins, true) ? json_evento($data) : json_evento(cambio_sin_privados($evento, $data, $u)));
        array_push($valores, $b, $p, $u, $evento, $datos);
    }
    q("INSERT INTO cambio (board_id, project_id, user_id, evento, datos, creado) VALUES $filas", $valores);
}

/** Campos de un usuario que sólo ven él mismo y los admins (presentar_usuario con un usuario actual ajeno). */
function campos_privados_usuario(): array {
    return array_merge(['email', 'apiKeyPrefix', 'isSsoUser', 'isDefaultAdmin', 'lockedFieldNames'], PRESENTAR_PERSONALES);
}

/** ¿El evento trae usuarios presentados (item de un user* o included.users)? */
function cambio_lleva_usuarios(string $evento, array $data): bool {
    return str_starts_with($evento, 'user') || !empty($data['included']['users']);
}

/** $data sin los campos privados de los usuarios que trae, salvo los de $dueno (el destinatario de esa fila). */
function cambio_sin_privados(string $evento, array $data, ?string $dueno): array {
    $recortar = function ($usuario) use ($dueno) {
        if (!is_array($usuario) || ($dueno !== null && (string)($usuario['id'] ?? '') === $dueno)) { return $usuario; }
        return array_diff_key($usuario, array_flip(campos_privados_usuario()));
    };
    if (str_starts_with($evento, 'user') && isset($data['item'])) { $data['item'] = $recortar($data['item']); }
    if (isset($data['included']['users']) && is_array($data['included']['users'])) {
        $data['included']['users'] = array_map($recortar, $data['included']['users']);
    }
    return $data;
}

/** ¿Este webhook quiere el evento? Mismo filtro que Planka (sin url, excludedEvents, events). */
function webhook_quiere(array $webhook, string $evento): bool {
    if ((string)($webhook['url'] ?? '') === '') { return false; }
    $excluidos = presentar_valor($webhook['excluded_events'] ?? null, 'json');
    if (is_array($excluidos) && in_array($evento, $excluidos, true)) { return false; }
    $eventos = presentar_valor($webhook['events'] ?? null, 'json');
    if (is_array($eventos) && !in_array($evento, $eventos, true)) { return false; }
    return true;
}

/** Una fila de `webhook_envio` por cada webhook que quiere el evento, con el cuerpo tal cual se va a mandar. */
function encolar_webhooks(string $evento, array $data, ?array $prevData, array $actor): void {
    $webhooks = array_values(array_filter(q('SELECT id, url, events, excluded_events FROM webhook ORDER BY id')->fetchAll(),
        fn($w) => webhook_quiere($w, $evento)));
    if ($webhooks === []) { return; }

    $cuerpo = ['event' => $evento, 'data' => $data];
    if ($prevData !== null) { $cuerpo['prevData'] = $prevData; }
    $cuerpo['user'] = presentar('user_account', $actor);
    $cuerpo = json_evento($cuerpo);
    $filas = implode(', ', array_fill(0, count($webhooks), "(?, ?, 0, UTC_TIMESTAMP(3), 'pendiente', UTC_TIMESTAMP(3))"));
    $valores = [];
    foreach ($webhooks as $w) { array_push($valores, $w['id'], $cuerpo); }
    q("INSERT INTO webhook_envio (webhook_id, cuerpo, intentos, proximo, estado, creado) VALUES $filas", $valores);
}
