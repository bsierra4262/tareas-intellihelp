<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/usuarios.php';
require_once __DIR__ . '/adjuntos.php';   // es_url_http
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  Webhooks (webhooks/*.js y helpers/webhooks/*.js de Planka). Solo admin (is-admin): a los demás,
//  404 pelado. La entrega la hace el cron (webhooks_envio.php).
// ============================================================

/** Tope de webhooks (create-one.js). */
const MAX_WEBHOOKS = 10;

/** Admin que hace el pedido; a cualquier otro, 404 pelado. */
function admin_webhooks(): array {
    $u = usuario_api();
    if (!es_admin($u)) { no_encontrado_pelado(); }
    return $u;
}

/** Reglas de entrada comunes de alta y edición (events y excludedEvents llegan como texto separado por comas). */
function reglas_webhook(bool $alta): array {
    $nulo = ['max' => 2048, 'noVacio' => true, 'nulo' => true];
    return [
        'name' => ['max' => 128, 'requerido' => $alta, 'noVacio' => !$alta],
        'url' => ['max' => 2048, 'requerido' => $alta, 'custom' => 'es_url_http'],
        'accessToken' => ['max' => 512, 'noVacio' => true, 'nulo' => true],
        'events' => $nulo,
        'excludedEvents' => $nulo,
    ];
}

/** "a,b,c" -> eventos de EVENTOS_WEBHOOK, sin repetir y en el orden en que vinieron (_.intersection). */
function eventos_validos(string $lista): array {
    return array_values(array_unique(array_intersect(explode(',', $lista), EVENTOS_WEBHOOK)));
}

/** Alcance de los eventos de webhook: los admins. */
function alcance_webhook(): array {
    return ['boards' => [], 'project' => null, 'users' => ids_admins()];
}

/** GET /api/webhooks */
function api_webhooks_index(array $params): never {
    admin_webhooks();
    json(200, ['items' => array_map(fn($w) => presentar('webhook', $w), q('SELECT * FROM webhook ORDER BY id')->fetchAll())]);
}

/** POST /api/webhooks {name, url, accessToken?, events?, excludedEvents?} */
function api_webhook_crear(array $params): never {
    $u = admin_webhooks();
    $in = leer_entrada($params, reglas_webhook(true));
    $campos = ['name' => $in['name'], 'url' => $in['url'], 'access_token' => $in['accessToken'] ?? null, 'events' => null, 'excluded_events' => null];
    if (isset($in['events'])) { $campos['events'] = eventos_validos($in['events']); }   // si vienen los dos, gana events
    elseif (isset($in['excludedEvents'])) { $campos['excluded_events'] = eventos_validos($in['excludedEvents']); }

    $id = nuevo_id();
    $creado = en_transaccion(function () use ($id, $campos) {
        q('SELECT id FROM user_account WHERE role = ? FOR UPDATE', ['admin']);   // serializa altas simultáneas para el tope
        if ((int)qv('SELECT COUNT(*) FROM webhook') >= MAX_WEBHOOKS) { return false; }
        insertar_fila('webhook', ['id' => $id] + $campos);
        return true;
    });
    if (!$creado) { error_api(409, 'E_CONFLICT', 'Limit reached'); }
    $item = presentar('webhook', q1('SELECT * FROM webhook WHERE id = ?', [$id]));
    emitir_evento('webhookCreate', ['item' => $item], null, $u, alcance_webhook());
    json(200, ['item' => $item]);
}

/** PATCH /api/webhooks/:id */
function api_webhook_actualizar(array $params): never {
    $u = admin_webhooks();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]] + reglas_webhook(false));
    $previo = q1('SELECT * FROM webhook WHERE id = ?', [$in['id']]);
    if ($previo === null) { error_api(404, 'E_NOT_FOUND', 'Webhook not found'); }

    $campos = [];
    foreach (['name', 'url'] as $c) { if (array_key_exists($c, $in)) { $campos[$c] = $in[$c]; } }
    if (array_key_exists('accessToken', $in)) { $campos['access_token'] = $in['accessToken']; }
    if (isset($in['events'])) { $campos += ['events' => eventos_validos($in['events']), 'excluded_events' => null]; }
    elseif (isset($in['excludedEvents'])) { $campos += ['events' => null, 'excluded_events' => eventos_validos($in['excludedEvents'])]; }
    else {   // null explícito: Planka lo guarda tal cual
        if (array_key_exists('events', $in)) { $campos['events'] = null; }
        if (array_key_exists('excludedEvents', $in)) { $campos['excluded_events'] = null; }
    }
    $fila = actualizar_fila('webhook', $in['id'], $campos);
    emitir_evento('webhookUpdate', ['item' => presentar('webhook', $fila)], ['item' => presentar('webhook', $previo)], $u, alcance_webhook());
    json(200, ['item' => presentar('webhook', $fila)]);
}

/** DELETE /api/webhooks/:id */
function api_webhook_borrar(array $params): never {
    $u = admin_webhooks();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $fila = q1('SELECT * FROM webhook WHERE id = ?', [$in['id']]);
    if ($fila === null) { error_api(404, 'E_NOT_FOUND', 'Webhook not found'); }
    q('DELETE FROM webhook WHERE id = ?', [$in['id']]);
    q('DELETE FROM webhook_envio WHERE webhook_id = ?', [$in['id']]);   // lo que le quedaba pendiente ya no tiene a dónde ir
    $item = presentar('webhook', $fila);
    emitir_evento('webhookDelete', ['item' => $item], null, $u, alcance_webhook());
    json(200, ['item' => $item]);
}
