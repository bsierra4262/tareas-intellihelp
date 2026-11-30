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
 *  $prevData = lo mismo con el estado anterior (solo en las actualizaciones), o null.
 *  $actor    = fila de user_account de quien hizo el cambio.
 *  $alcance  = ['boards' => string[], 'project' => ?string, 'users' => string[]]: a quién le llega el cambio.
 * Cualquier error va a error_log y no sale de acá.
 */
function emitir_evento(string $evento, array $data, ?array $prevData, array $actor, array $alcance): void {
    try {
        anotar_cambio($evento, $data, $alcance);
    } catch (Throwable $e) {
        error_log("emitir_evento($evento): no se anotó el cambio: " . $e->getMessage());
    }
    try {
        encolar_webhooks($evento, $data, $prevData, $actor);
    } catch (Throwable $e) {
        error_log("emitir_evento($evento): no se encolaron los webhooks: " . $e->getMessage());
    }
}

/** Una fila de `cambio` por board, otra por el proyecto (si hay) y una por usuario (esas solo con user_id). */
function anotar_cambio(string $evento, array $data, array $alcance): void {
    $destinos = [];
    foreach (array_unique(array_map('strval', $alcance['boards'] ?? [])) as $b) { $destinos[] = [$b, null, null]; }
    if (($alcance['project'] ?? null) !== null) { $destinos[] = [null, (string)$alcance['project'], null]; }
    foreach (array_unique(array_map('strval', $alcance['users'] ?? [])) as $u) { $destinos[] = [null, null, $u]; }
    if ($destinos === []) { return; }

    $datos = json_evento($data);
    $filas = implode(', ', array_fill(0, count($destinos), '(?, ?, ?, ?, ?, UTC_TIMESTAMP(3))'));
    $valores = [];
    foreach ($destinos as [$b, $p, $u]) { array_push($valores, $b, $p, $u, $evento, $datos); }
    q("INSERT INTO cambio (board_id, project_id, user_id, evento, datos, creado) VALUES $filas", $valores);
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

    $cuerpo = json_evento(['event' => $evento, 'data' => $data, 'prevData' => $prevData, 'user' => presentar('user_account', $actor)]);
    $filas = implode(', ', array_fill(0, count($webhooks), "(?, ?, 0, UTC_TIMESTAMP(3), 'pendiente', UTC_TIMESTAMP(3))"));
    $valores = [];
    foreach ($webhooks as $w) { array_push($valores, $w['id'], $cuerpo); }
    q("INSERT INTO webhook_envio (webhook_id, cuerpo, intentos, proximo, estado, creado) VALUES $filas", $valores);
}
