<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/webhooks_envio.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Webhooks: CRUD (webhooks/*.js de Planka, solo admin) y entrega desde la cola (send-webhooks.js).
// ============================================================

fx_usuario(1, 'admin');
fx_usuario(2, 'boardUser');

/** Fila pendiente en la cola para el webhook $webhook. */
function fx_envio(int $webhook, string $cuerpo = '{}'): void {
    q("INSERT INTO webhook_envio (webhook_id, cuerpo, intentos, proximo, estado, creado) VALUES (?, ?, 0, UTC_TIMESTAMP(3), 'pendiente', UTC_TIMESTAMP(3))", [$webhook, $cuerpo]);
}

// ---- test_webhooks_no_admin_404 ----
foreach ([['GET', '/api/webhooks', null], ['POST', '/api/webhooks', ['name' => 'a', 'url' => 'https://a.example/h']],
          ['PATCH', '/api/webhooks/1', ['name' => 'b']], ['DELETE', '/api/webhooks/1', null]] as [$m, $p, $c]) {
    $r = fx_llamar($m, $p, 2, $c);
    igual([404, ['code' => 'E_NOT_FOUND']], [$r->status, $r->cuerpo], "test_webhooks_no_admin_404: $m");
}
igual(401, fx_llamar('GET', '/api/webhooks', null)->status, 'test_webhooks_no_admin_404: sin credenciales 401');
igual(0, (int)qv('SELECT COUNT(*) FROM webhook'), 'test_webhooks_no_admin_404: no se creó nada');

// ---- test_webhook_crear_filtra_eventos ----
$r = fx_llamar('POST', '/api/webhooks', 1, ['name' => 'W1', 'url' => 'https://a.example/h', 'accessToken' => 'tok', 'events' => 'cardCreate,inventado']);
igual(200, $r->status, 'test_webhook_crear_filtra_eventos: 200');
$w = $r->cuerpo['item'] ?? [];
igual(['cardCreate'], $w['events'] ?? null, 'test_webhook_crear_filtra_eventos: events filtrado');
igual([null, 'tok', 'W1'], [$w['excludedEvents'] ?? null, $w['accessToken'] ?? null, $w['name'] ?? null], 'test_webhook_crear_filtra_eventos: resto de campos');
ok(is_string($w['id'] ?? null) && is_string($w['createdAt'] ?? null), 'test_webhook_crear_filtra_eventos: id texto y createdAt');
$r = fx_llamar('POST', '/api/webhooks', 1, ['name' => 'W2', 'url' => 'http://b.example', 'events' => 'cardUpdate', 'excludedEvents' => 'cardCreate']);
igual([['cardUpdate'], null], [$r->cuerpo['item']['events'] ?? null, $r->cuerpo['item']['excludedEvents'] ?? null], 'test_webhook_crear_filtra_eventos: si vienen los dos gana events');
$r = fx_llamar('POST', '/api/webhooks', 1, ['name' => 'W3', 'url' => 'http://c.example', 'excludedEvents' => 'cardCreate,zzz']);
igual([null, ['cardCreate']], [$r->cuerpo['item']['events'] ?? null, $r->cuerpo['item']['excludedEvents'] ?? null], 'test_webhook_crear_filtra_eventos: solo excludedEvents');
foreach ([['name' => 'x', 'url' => 'ftp://a.example'], ['name' => 'x', 'url' => 'no-es-url'], ['url' => 'https://a.example'], ['name' => 'x', 'url' => 'https://a.example', 'events' => '']] as $i => $malo) {
    igual(400, fx_llamar('POST', '/api/webhooks', 1, $malo)->status, "test_webhook_crear_filtra_eventos: entrada inválida $i -> 400");
}
$r = fx_llamar('GET', '/api/webhooks', 1);
igual([200, 3], [$r->status, count($r->cuerpo['items'] ?? [])], 'test_webhook_crear_filtra_eventos: GET lista');

// ---- actualizar y borrar ----
$id = $w['id'];
$r = fx_llamar('PATCH', "/api/webhooks/$id", 1, ['name' => 'W1b', 'excludedEvents' => 'cardDelete,xx']);
igual([200, 'W1b', null, ['cardDelete']], [$r->status, $r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['events'] ?? null, $r->cuerpo['item']['excludedEvents'] ?? null], 'test_webhook_actualizar: excluded pisa events');
$r = fx_llamar('PATCH', '/api/webhooks/999', 1, ['name' => 'z']);
igual([404, 'Webhook not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_webhook_actualizar: inexistente 404');
$r = fx_llamar('DELETE', "/api/webhooks/$id", 1);
igual([200, $id], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_webhook_borrar: devuelve el item');
igual(404, fx_llamar('DELETE', "/api/webhooks/$id", 1)->status, 'test_webhook_borrar: segunda vez 404');

// Los eventos del propio ABM llegan a los webhooks que los quieren.
q('DELETE FROM webhook'); q('DELETE FROM webhook_envio');
fx_insertar('webhook', ['id' => 500, 'name' => 'oyente', 'url' => 'https://o.example/h', 'created_at' => '2026-01-01 10:00:00.000']);
fx_llamar('POST', '/api/webhooks', 1, ['name' => 'N', 'url' => 'https://n.example']);
$cuerpo = json_decode((string)qv('SELECT cuerpo FROM webhook_envio WHERE webhook_id = 500 ORDER BY id LIMIT 1'), true);
igual('webhookCreate', $cuerpo['event'] ?? null, 'test_webhook_eventos: webhookCreate encolado');
q('DELETE FROM webhook_envio');
fx_llamar('DELETE', '/api/webhooks/500', 1);
igual(0, (int)qv('SELECT COUNT(*) FROM webhook_envio WHERE webhook_id = 500'), 'test_webhook_eventos: borrar deja sin filas pendientes al webhook borrado');

// ---- test_webhook_limite_10 ----
q('DELETE FROM webhook');
for ($i = 1; $i <= 10; $i++) { fx_insertar('webhook', ['id' => 600 + $i, 'name' => "w$i", 'url' => 'https://x.example/h', 'created_at' => '2026-01-01 10:00:00.000']); }
$r = fx_llamar('POST', '/api/webhooks', 1, ['name' => 'once', 'url' => 'https://x.example/11']);
igual([409, 'Limit reached'], [$r->status, $r->cuerpo['message'] ?? null], 'test_webhook_limite_10: 409 Limit reached');
igual(10, (int)qv('SELECT COUNT(*) FROM webhook'), 'test_webhook_limite_10: no se creó la 11');

// ============================================================
//  Entrega
// ============================================================
q('DELETE FROM webhook'); q('DELETE FROM webhook_envio');
$GLOBALS['_config_app'] = array_merge(config_app(), ['base_url' => 'https://tareas.example']);
fx_insertar('webhook', ['id' => 700, 'name' => 'conToken', 'url' => 'https://r.example/hook', 'access_token' => 'sekreto', 'events' => json_encode(['cardCreate', 'cardUpdate']), 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('webhook', ['id' => 701, 'name' => 'sinToken', 'url' => 'https://s.example/hook', 'events' => json_encode(['cardUpdate']), 'created_at' => '2026-01-01 10:00:00.000']);
$actor = q1('SELECT * FROM user_account WHERE id = 1');
encolar_webhooks('cardCreate', ['item' => ['id' => '5', 'name' => 'T']], ['item' => ['id' => '5', 'name' => 'viejo']], $actor);
igual(1, (int)qv('SELECT COUNT(*) FROM webhook_envio'), 'test_entrega_ok: solo el webhook que quiere el evento tiene fila');

// ---- test_entrega_ok ----
$llamadas = [];
$GLOBALS['_webhook_http'] = function (string $url, string $cuerpo, array $headers) use (&$llamadas): array {
    $llamadas[] = [$url, json_decode($cuerpo, true), $headers];
    return ['status' => 204, 'cuerpo' => ''];
};
igual(1, enviar_webhooks_pendientes(), 'test_entrega_ok: devuelve 1');
igual('https://r.example/hook', $llamadas[0][0] ?? null, 'test_entrega_ok: url del webhook');
igual(['Content-Type: application/json', 'User-Agent: planka (+https://tareas.example)', 'Authorization: Bearer sekreto'], $llamadas[0][2] ?? null, 'test_entrega_ok: headers exactos');
igual(['event', 'data', 'prevData', 'user'], array_keys($llamadas[0][1] ?? []), 'test_entrega_ok: claves del cuerpo');
igual(['id' => '5', 'name' => 'T'], $llamadas[0][1]['data']['item'] ?? null, 'test_entrega_ok: data');
igual('1', $llamadas[0][1]['user']['id'] ?? null, 'test_entrega_ok: user');
$fila = q1('SELECT * FROM webhook_envio');
igual(['enviado', 1], [$fila['estado'], (int)$fila['intentos']], 'test_entrega_ok: fila enviado');

// Sin token no va Authorization.
q('DELETE FROM webhook_envio'); $llamadas = [];
encolar_webhooks('cardUpdate', ['item' => ['id' => '5']], null, $actor);
igual(2, (int)qv('SELECT COUNT(*) FROM webhook_envio'), 'test_entrega_ok: dos webhooks quieren cardUpdate');
igual(2, enviar_webhooks_pendientes(), 'test_entrega_ok: manda los dos');
$sinToken = array_values(array_filter($llamadas, fn($l) => $l[0] === 'https://s.example/hook'))[0] ?? [];
igual(['Content-Type: application/json', 'User-Agent: planka (+https://tareas.example)'], $sinToken[2] ?? null, 'test_entrega_ok: sin token no hay Authorization');
ok(is_array($sinToken[1] ?? null) && !array_key_exists('prevData', $sinToken[1]), 'test_entrega_ok: sin prevData la clave no va');

// ---- test_entrega_reintento_5xx ----
q('DELETE FROM webhook_envio');
$GLOBALS['_webhook_http'] = fn() => ['status' => 503, 'cuerpo' => 'caído'];
fx_envio(700);
igual(0, enviar_webhooks_pendientes(), 'test_entrega_reintento_5xx: no salió');
$fila = q1('SELECT *, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(3), proximo) AS en FROM webhook_envio');
igual(['pendiente', 1], [$fila['estado'], (int)$fila['intentos']], 'test_entrega_reintento_5xx: intentos=1, pendiente');
ok((int)$fila['en'] >= 55 && (int)$fila['en'] <= 61, 'test_entrega_reintento_5xx: proximo a 1 minuto');
igual(0, enviar_webhooks_pendientes(), 'test_entrega_reintento_5xx: todavía no toca');
foreach ([[5, 2], [30, 3]] as [$min, $n]) {
    q('UPDATE webhook_envio SET proximo = UTC_TIMESTAMP(3)');
    enviar_webhooks_pendientes();
    $fila = q1('SELECT *, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(3), proximo) AS en FROM webhook_envio');
    ok((int)$fila['intentos'] === $n && abs((int)$fila['en'] - $min * 60) <= 3, "test_entrega_reintento_5xx: reintento $n a $min min");
}
q('UPDATE webhook_envio SET proximo = UTC_TIMESTAMP(3)'); enviar_webhooks_pendientes();
$fila = q1('SELECT * FROM webhook_envio');
igual(['fallido', 4], [$fila['estado'], (int)$fila['intentos']], 'test_entrega_reintento_5xx: al cuarto fallo, fallido');

// Red caída = reintenta; 4xx = fallido sin reintento.
q('DELETE FROM webhook_envio');
fx_envio(700);
$GLOBALS['_webhook_http'] = fn() => ['status' => 0, 'cuerpo' => 'timeout'];
enviar_webhooks_pendientes();
$fila = q1('SELECT * FROM webhook_envio');
igual(['pendiente', 1], [$fila['estado'], (int)$fila['intentos']], 'test_entrega_red_caida: reintenta');
q('DELETE FROM webhook_envio');
fx_envio(700);
$GLOBALS['_webhook_http'] = fn() => ['status' => 404, 'cuerpo' => 'no'];
enviar_webhooks_pendientes();
$fila = q1('SELECT * FROM webhook_envio');
igual(['fallido', 1], [$fila['estado'], (int)$fila['intentos']], 'test_entrega_4xx: fallido sin reintento');

// Webhook borrado: la fila no tiene a dónde ir.
q('DELETE FROM webhook_envio');
fx_envio(9999);
$llamadas = [];
$GLOBALS['_webhook_http'] = function () use (&$llamadas): array { $llamadas[] = 1; return ['status' => 200, 'cuerpo' => '']; };
igual(0, enviar_webhooks_pendientes(), 'test_entrega_webhook_borrado: no sale');
igual([[], 'fallido'], [$llamadas, q1('SELECT estado FROM webhook_envio')['estado']], 'test_entrega_webhook_borrado: fallido sin llamar');

// ---- test_entrega_no_duplica ----
q('DELETE FROM webhook_envio'); $llamadas = [];
for ($i = 0; $i < 3; $i++) { fx_envio(700, '{"n":' . $i . '}'); }
igual(3, enviar_webhooks_pendientes(), 'test_entrega_no_duplica: primera llamada manda las 3');
igual(0, enviar_webhooks_pendientes(), 'test_entrega_no_duplica: la segunda no manda nada');
igual(3, count($llamadas), 'test_entrega_no_duplica: cada fila una sola vez');
q("UPDATE webhook_envio SET estado = 'enviando'");
igual(0, enviar_webhooks_pendientes(), 'test_entrega_no_duplica: fila ya reclamada no se retoma');

// ---- test_entrega_tope ----
q('DELETE FROM webhook_envio'); $llamadas = [];
for ($i = 0; $i < 5; $i++) { fx_envio(700); }
igual(2, enviar_webhooks_pendientes(2), 'test_entrega_tope: respeta $max');

unset($GLOBALS['_webhook_http'], $GLOBALS['_config_app']);
