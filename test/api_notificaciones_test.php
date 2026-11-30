<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/servicios_aviso.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Notificaciones en la app, servicios de notificación y envío de avisos
//  (notifications/*.js, notification-services/*.js de Planka; el envío es propio).
// ============================================================

$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND user_id IS NOT NULL', [$evento]);

fx_usuario(1, 'admin');
fx_usuario(2, 'boardUser');   // dueño de las notificaciones
fx_usuario(3, 'boardUser');   // otro
fx_usuario(4, 'boardUser');   // manager del proyecto
fx_usuario(5, 'boardUser');   // sin relación
fx_proyecto(10, 'P');
fx_manager(91, 10, 4);
fx_board(1, 10, 'A', 65536);
fx_membresia(21, 1, 10, 2, 'editor');
fx_lista(1, 1, 'active', 65536, 'Hacer');
fx_card(1, 1, 1, 'T1', 65536);

/** Notificación de prueba. */
function fx_notif(int $id, int $usuario, int $leida = 0, ?int $creador = 3): void {
    fx_insertar('notification', ['id' => $id, 'user_id' => $usuario, 'creator_user_id' => $creador, 'board_id' => 1, 'card_id' => 1,
        'type' => 'moveCard', 'data' => json_encode(['card' => ['name' => 'T1']]), 'is_read' => $leida,
        'created_at' => '2026-01-01 10:00:00.000']);
}

fx_notif(101, 2, 0); fx_notif(102, 2, 1); fx_notif(103, 2, 0); fx_notif(201, 3, 0);

// ---- test_notifications_solo_mias_no_leidas ----
$r = fx_llamar('GET', '/api/notifications', 2);
igual(200, $r->status, 'test_notifications_solo_mias_no_leidas: 200');
igual(['103', '101'], array_column($r->cuerpo['items'] ?? [], 'id'), 'test_notifications_solo_mias_no_leidas: solo mías no leídas, de la más nueva a la vieja');
igual(['3'], array_column($r->cuerpo['included']['users'] ?? [], 'id'), 'test_notifications_solo_mias_no_leidas: included.users con el creador');
$r = fx_llamar('GET', '/api/notifications/101', 2);
igual(['101', '3'], [$r->cuerpo['item']['id'] ?? null, $r->cuerpo['included']['users'][0]['id'] ?? null], 'test_notifications_solo_mias_no_leidas: show');
igual(401, fx_llamar('GET', '/api/notifications', null)->status, 'test_notifications_solo_mias_no_leidas: sin credenciales 401');

// ---- test_notifications_limite_100 ----
for ($i = 0; $i < 105; $i++) { fx_notif(1000 + $i, 5, 0, null); }
$r = fx_llamar('GET', '/api/notifications', 5);
igual([100, '1104'], [count($r->cuerpo['items'] ?? []), $r->cuerpo['items'][0]['id'] ?? null], 'test_notifications_limite_100: LIMIT 100, la más nueva primero');
igual([], $r->cuerpo['included']['users'] ?? null, 'test_notifications_limite_100: sin creador, included.users vacío');

// ---- test_notification_ajena_404 ----
foreach (['GET' => null, 'PATCH' => ['isRead' => true]] as $metodo => $cuerpo) {
    $r = fx_llamar($metodo, '/api/notifications/201', 2, $cuerpo);
    igual([404, 'Notification not found'], [$r->status, $r->cuerpo['message'] ?? null], "test_notification_ajena_404: $metodo");
}
igual(404, fx_llamar('GET', '/api/notifications/9999', 2)->status, 'test_notification_ajena_404: inexistente');
igual(0, (int)qv('SELECT is_read FROM notification WHERE id = 201'), 'test_notification_ajena_404: la ajena no se tocó');

// ---- test_notification_marcar_leida ----
$r = fx_llamar('PATCH', '/api/notifications/101', 2, ['isRead' => true]);
igual([200, true], [$r->status, $r->cuerpo['item']['isRead'] ?? null], 'test_notification_marcar_leida: respuesta');
igual(1, (int)qv('SELECT is_read FROM notification WHERE id = 101'), 'test_notification_marcar_leida: base');
igual(1, $cambios('notificationUpdate'), 'test_notification_marcar_leida: emite notificationUpdate al usuario');
igual(400, fx_llamar('PATCH', '/api/notifications/103', 2, ['isRead' => 'si'])->status, 'test_notification_marcar_leida: isRead inválido 400');

// ---- test_read_all ----
fx_notif(104, 2, 0); fx_notif(105, 2, 0);
$antes = $cambios('notificationUpdate');
$r = fx_llamar('POST', '/api/notifications/read-all', 2);
igual([200, ['103', '104', '105']], [$r->status, array_column($r->cuerpo['items'] ?? [], 'id')], 'test_read_all: devuelve las que marcó');
igual(0, (int)qv('SELECT COUNT(*) FROM notification WHERE user_id = 2 AND is_read = 0'), 'test_read_all: todas las mías leídas');
igual(0, (int)qv('SELECT is_read FROM notification WHERE id = 201'), 'test_read_all: las de otro no se tocan');
igual(3, $cambios('notificationUpdate') - $antes, 'test_read_all: un notificationUpdate por cada una');
igual([], fx_llamar('POST', '/api/notifications/read-all', 2)->cuerpo['items'] ?? null, 'test_read_all: sin pendientes, items vacío');

// ---- test_servicio_usuario_solo_propio ----
$r = fx_llamar('POST', '/api/users/2/notification-services', 3, ['url' => 'jsons://x.example/hook', 'format' => 'text']);
igual([404, 'User not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_servicio_usuario_solo_propio: ajeno 404');
igual(404, fx_llamar('POST', '/api/users/2/notification-services', 1, ['url' => 'jsons://x.example/hook', 'format' => 'text'])->status, 'test_servicio_usuario_solo_propio: ni el admin');
$r = fx_llamar('POST', '/api/users/2/notification-services', 2, ['url' => 'jsons://x.example/hook', 'format' => 'markdown']);
igual([200, 'markdown', '2'], [$r->status, $r->cuerpo['item']['format'] ?? null, $r->cuerpo['item']['userId'] ?? null], 'test_servicio_usuario_solo_propio: propio ok');
ok(array_key_exists('boardId', $r->cuerpo['item'] ?? []) && $r->cuerpo['item']['boardId'] === null, 'test_servicio_usuario_solo_propio: boardId null');
igual(1, $cambios('notificationServiceCreate'), 'test_servicio_usuario_solo_propio: emite notificationServiceCreate');
igual(400, fx_llamar('POST', '/api/users/2/notification-services', 2, ['url' => 'x', 'format' => 'pdf'])->status, 'test_servicio_usuario_solo_propio: formato inválido 400');
igual(400, fx_llamar('POST', '/api/users/2/notification-services', 2, ['url' => str_repeat('a', 513), 'format' => 'text'])->status, 'test_servicio_usuario_solo_propio: url larga 400');
igual(400, fx_llamar('POST', '/api/users/2/notification-services', 2, ['format' => 'text'])->status, 'test_servicio_usuario_solo_propio: sin url 400');

// ---- test_servicio_limite_409 ----
for ($i = 0; $i < 4; $i++) {
    igual(200, fx_llamar('POST', '/api/users/2/notification-services', 2, ['url' => "jsons://x.example/$i", 'format' => 'text'])->status, "test_servicio_limite_409: alta $i");
}
$r = fx_llamar('POST', '/api/users/2/notification-services', 2, ['url' => 'jsons://x.example/6', 'format' => 'text']);
igual([409, 'Limit reached'], [$r->status, $r->cuerpo['message'] ?? null], 'test_servicio_limite_409: usuario, sexto');
igual(5, (int)qv('SELECT COUNT(*) FROM notification_service WHERE user_id = 2'), 'test_servicio_limite_409: quedan 5');

// ---- servicios de board ----
igual(404, fx_llamar('POST', '/api/boards/1/notification-services', 2, ['url' => 'jsons://b.example/1', 'format' => 'html'])->status, 'test_servicio_board: miembro que no es manager 404');
igual(404, fx_llamar('POST', '/api/boards/1/notification-services', 5, ['url' => 'jsons://b.example/1', 'format' => 'html'])->status, 'test_servicio_board: sin relación 404');
igual('Board not found', fx_llamar('POST', '/api/boards/999/notification-services', 4, ['url' => 'jsons://b.example/1', 'format' => 'html'])->cuerpo['message'] ?? null, 'test_servicio_board: board inexistente');
$r = fx_llamar('POST', '/api/boards/1/notification-services', 4, ['url' => 'jsons://b.example/1', 'format' => 'html']);
igual([200, '1', true], [$r->status, $r->cuerpo['item']['boardId'] ?? null, array_key_exists('userId', $r->cuerpo['item'] ?? []) && $r->cuerpo['item']['userId'] === null], 'test_servicio_board: manager crea');
$idBoard = (string)($r->cuerpo['item']['id'] ?? '');
for ($i = 2; $i <= 5; $i++) { fx_llamar('POST', '/api/boards/1/notification-services', 4, ['url' => "jsons://b.example/$i", 'format' => 'html']); }
$r = fx_llamar('POST', '/api/boards/1/notification-services', 4, ['url' => 'jsons://b.example/6', 'format' => 'html']);
igual([409, 'Limit reached'], [$r->status, $r->cuerpo['message'] ?? null], 'test_servicio_limite_409: board, sexto');
igual(1, (int)qv("SELECT COUNT(*) FROM cambio WHERE evento = 'notificationServiceCreate' AND user_id = 4") > 0 ? 1 : 0, 'test_servicio_board: el aviso llega al manager');

// ---- test_servicio_editar_borrar ----
$idUsuario = (string)qv('SELECT MIN(id) FROM notification_service WHERE user_id = 2');
$r = fx_llamar('PATCH', "/api/notification-services/$idUsuario", 2, ['url' => 'jsons://nuevo.example/h', 'format' => 'text']);
igual([200, 'jsons://nuevo.example/h', 'text'], [$r->status, $r->cuerpo['item']['url'] ?? null, $r->cuerpo['item']['format'] ?? null], 'test_servicio_editar_borrar: PATCH propio');
igual(1, $cambios('notificationServiceUpdate'), 'test_servicio_editar_borrar: emite notificationServiceUpdate');
igual(404, fx_llamar('PATCH', "/api/notification-services/$idUsuario", 3, ['format' => 'text'])->status, 'test_servicio_editar_borrar: ajeno 404');
igual('Notification service not found', fx_llamar('DELETE', "/api/notification-services/$idUsuario", 3)->cuerpo['message'] ?? null, 'test_servicio_editar_borrar: borrar ajeno 404');
igual(400, fx_llamar('PATCH', "/api/notification-services/$idUsuario", 2, ['url' => ''])->status, 'test_servicio_editar_borrar: url vacía 400');
igual(404, fx_llamar('PATCH', "/api/notification-services/$idBoard", 2, ['format' => 'text'])->status, 'test_servicio_editar_borrar: servicio de board por no manager 404');
igual(200, fx_llamar('PATCH', "/api/notification-services/$idBoard", 4, ['format' => 'text'])->status, 'test_servicio_editar_borrar: manager edita el del board');
igual(200, fx_llamar('DELETE', "/api/notification-services/$idBoard", 4)->status, 'test_servicio_editar_borrar: manager borra el del board');
$r = fx_llamar('DELETE', "/api/notification-services/$idUsuario", 2);
igual([200, $idUsuario], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_servicio_editar_borrar: DELETE propio');
igual(0, (int)qv('SELECT COUNT(*) FROM notification_service WHERE id = ?', [$idUsuario]), 'test_servicio_editar_borrar: se fue de la base');
igual(1, $cambios('notificationServiceDelete') > 0 ? 1 : 0, 'test_servicio_editar_borrar: emite notificationServiceDelete');
igual(404, fx_llamar('DELETE', "/api/notification-services/$idUsuario", 2)->status, 'test_servicio_editar_borrar: ya borrado 404');

// ---- test_servicio_prueba ----
$idPrueba = (string)qv('SELECT MIN(id) FROM notification_service WHERE user_id = 2');
q('DELETE FROM servicio_envio');
igual(404, fx_llamar('POST', "/api/notification-services/$idPrueba/test", 3)->status, 'test_servicio_prueba: ajeno 404');
$r = fx_llamar('POST', "/api/notification-services/$idPrueba/test", 2);
igual([200, $idPrueba], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_servicio_prueba: devuelve el servicio');
igual(1, (int)qv("SELECT COUNT(*) FROM servicio_envio WHERE estado = 'pendiente'"), 'test_servicio_prueba: encola un aviso');

// ---- test_servicio_json_envio ----
q('DELETE FROM servicio_envio');
$llamadas = [];
$GLOBALS['_aviso_http'] = function (string $url, string $cuerpo, array $headers) use (&$llamadas): array {
    $llamadas[] = [$url, json_decode($cuerpo, true), $headers];
    return ['status' => 200, 'cuerpo' => 'ok'];
};
encolar_aviso_servicios([['url' => 'jsons://user:clave@hook.example/a/b?x=1', 'format' => 'markdown']], 'Titulo', ['text' => 'texto', 'markdown' => '*md*', 'html' => '<i>h</i>']);
igual(1, enviar_avisos_pendientes(), 'test_servicio_json_envio: devuelve 1 enviado');
igual('https://hook.example/a/b?x=1', $llamadas[0][0] ?? null, 'test_servicio_json_envio: jsons:// -> https:// sin credenciales en la URL');
igual(['title' => 'Titulo', 'body' => '*md*', 'type' => 'info'], $llamadas[0][1] ?? null, 'test_servicio_json_envio: title y body del formato');
ok(in_array('Authorization: Basic ' . base64_encode('user:clave'), $llamadas[0][2] ?? [], true), 'test_servicio_json_envio: autenticación básica');
$fila = q1('SELECT * FROM servicio_envio');
igual(['enviado', 1], [$fila['estado'], (int)$fila['intentos']], 'test_servicio_json_envio: fila enviado');
igual(0, enviar_avisos_pendientes(), 'test_servicio_json_envio: no se manda dos veces');
q('DELETE FROM servicio_envio'); $llamadas = [];
encolar_aviso_servicios([['url' => 'json://plano.example:8080/h', 'format' => 'text']], 'T', ['text' => 'x', 'markdown' => 'x', 'html' => 'x']);
enviar_avisos_pendientes();
igual('http://plano.example:8080/h', $llamadas[0][0] ?? null, 'test_servicio_json_envio: json:// -> http://');

// ---- telegram ----
q('DELETE FROM servicio_envio'); $llamadas = [];
encolar_aviso_servicios([['url' => 'tgram://123:ABC/-100/200', 'format' => 'html']], 'A & B', ['text' => 't', 'markdown' => 'm', 'html' => '<i>h</i>']);
igual(1, enviar_avisos_pendientes(), 'test_servicio_tgram: enviado');
igual(['https://api.telegram.org/bot123:ABC/sendMessage', 'https://api.telegram.org/bot123:ABC/sendMessage'], array_column($llamadas, 0), 'test_servicio_tgram: un sendMessage por chat');
igual(['chat_id' => '-100', 'text' => "<b>A &amp; B</b>\n<i>h</i>", 'parse_mode' => 'HTML'], $llamadas[0][1] ?? null, 'test_servicio_tgram: cuerpo html');
igual('200', $llamadas[1][1]['chat_id'] ?? null, 'test_servicio_tgram: segundo chat');

// ---- test_servicio_esquema_desconocido ----
q('DELETE FROM servicio_envio'); $llamadas = [];
encolar_aviso_servicios([['url' => 'discord://x/y', 'format' => 'text']], 'T', ['text' => 'x', 'markdown' => 'x', 'html' => 'x']);
igual(0, enviar_avisos_pendientes(), 'test_servicio_esquema_desconocido: no sale');
$fila = q1('SELECT * FROM servicio_envio');
igual(['fallido', 'esquema no soportado'], [$fila['estado'], $fila['ultimo_error']], 'test_servicio_esquema_desconocido: fallido sin reintento');
igual([], $llamadas, 'test_servicio_esquema_desconocido: sin llamada HTTP');

// ---- test_servicio_reintentos ----
q('DELETE FROM servicio_envio');
$GLOBALS['_aviso_http'] = fn() => ['status' => 503, 'cuerpo' => 'caído'];
encolar_aviso_servicios([['url' => 'jsons://r.example/h', 'format' => 'text']], 'T', ['text' => 'x', 'markdown' => 'x', 'html' => 'x']);
$minutos = fn() => (int)qv("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(3), proximo) FROM servicio_envio");
enviar_avisos_pendientes();
$fila = q1('SELECT * FROM servicio_envio');
igual(['pendiente', 1], [$fila['estado'], (int)$fila['intentos']], 'test_servicio_reintentos: 5xx vuelve a pendiente');
ok(abs($minutos() - 60) <= 2, 'test_servicio_reintentos: primer reintento en 1 min');
igual(0, enviar_avisos_pendientes(), 'test_servicio_reintentos: todavía no toca');
foreach ([[5, 2], [30, 3]] as [$esperado, $n]) {
    q("UPDATE servicio_envio SET proximo = UTC_TIMESTAMP(3)");
    enviar_avisos_pendientes();
    ok(abs($minutos() - $esperado * 60) <= 2 && (int)qv('SELECT intentos FROM servicio_envio') === $n, "test_servicio_reintentos: reintento $n en $esperado min");
}
q("UPDATE servicio_envio SET proximo = UTC_TIMESTAMP(3)");
enviar_avisos_pendientes();
$fila = q1('SELECT * FROM servicio_envio');
igual(['fallido', 4], [$fila['estado'], (int)$fila['intentos']], 'test_servicio_reintentos: tras el tercer reintento queda fallido');
ok(str_contains((string)$fila['ultimo_error'], '503'), 'test_servicio_reintentos: ultimo_error guarda el motivo');

q('DELETE FROM servicio_envio');
$GLOBALS['_aviso_http'] = fn() => ['status' => 400, 'cuerpo' => 'mal'];
encolar_aviso_servicios([['url' => 'jsons://r.example/h', 'format' => 'text']], 'T', ['text' => 'x', 'markdown' => 'x', 'html' => 'x']);
enviar_avisos_pendientes();
igual(['fallido', 1], [(string)qv('SELECT estado FROM servicio_envio'), (int)qv('SELECT intentos FROM servicio_envio')], 'test_servicio_reintentos: 4xx no se reintenta');

q('DELETE FROM servicio_envio');
$GLOBALS['_aviso_http'] = fn() => ['status' => 0, 'cuerpo' => 'timeout'];
encolar_aviso_servicios([['url' => 'jsons://r.example/h', 'format' => 'text']], 'T', ['text' => 'x', 'markdown' => 'x', 'html' => 'x']);
enviar_avisos_pendientes();
igual('pendiente', (string)qv('SELECT estado FROM servicio_envio'), 'test_servicio_reintentos: error de red se reintenta');

// ---- test_cola_reclamar ----
q('DELETE FROM servicio_envio');
encolar_aviso_servicios([['url' => 'jsons://r.example/h', 'format' => 'text']], 'T', ['text' => 'x', 'markdown' => 'x', 'html' => 'x']);
$id = (int)qv('SELECT id FROM servicio_envio');
q("UPDATE servicio_envio SET proximo = '2020-01-01 00:00:00.000'");
igual(true, cola_reclamar('servicio_envio', $id), 'test_cola_reclamar: la primera reclama');
igual(false, cola_reclamar('servicio_envio', $id), 'test_cola_reclamar: la segunda no');
ok((int)qv("SELECT TIMESTAMPDIFF(SECOND, proximo, UTC_TIMESTAMP(3)) FROM servicio_envio") < 5, 'test_cola_reclamar: proximo = ahora (para poder rescatar enviando)');
igual(['servicio_envio', 'correo_cola', 'webhook_envio'], array_values(array_intersect(['servicio_envio', 'correo_cola', 'webhook_envio'], COLAS)), 'test_cola_reclamar: COLAS lista las tres');
try { cola_reclamar('user_account', 1); ok(false, 'test_cola_reclamar: tabla ajena'); }
catch (InvalidArgumentException $e) { ok(true, 'test_cola_reclamar: tabla ajena rechazada'); }

// ---- aviso_http real: nunca hacia la red interna ----
unset($GLOBALS['_aviso_http']);
foreach (['http://127.0.0.1/x', 'http://10.0.0.5/x', 'http://192.168.1.1/x', 'http://169.254.169.254/x', 'http://[::1]/x'] as $u) {
    igual(403, aviso_http($u, '{}', [])['status'], "test_aviso_http_destino_prohibido: $u");
}
igual(403, aviso_http('ftp://example.com/x', '{}', [])['status'], 'test_aviso_http_destino_prohibido: esquema ftp');
foreach (['[::ffff:127.0.0.1]', '[::ffff:10.0.0.5]', '[::ffff:7f00:1]', '[64:ff9b::7f00:1]', '[2002:7f00:1::]', '[::]', '[::127.0.0.1]', '100.64.0.3', '100.127.255.255'] as $h) {
    igual(403, aviso_http("http://$h/x", '{}', [])['status'], "test_aviso_http_destino_prohibido: $h");
}
foreach (['http://exam ple.com/x', 'http://a.com\@127.0.0.1/', "http://a.com/\x01"] as $u) {
    igual(403, aviso_http($u, '{}', [])['status'], 'test_aviso_http_destino_prohibido: url con caracteres raros');
}
ok(!aviso_ip_prohibida('8.8.8.8') && !aviso_ip_prohibida('::ffff:8.8.8.8') && !aviso_ip_prohibida('100.128.0.1') && !aviso_ip_prohibida('2001:4860:4860::8888'), 'test_aviso_http_destino_prohibido: las públicas pasan');
// Arrastre T24: hosts no canónicos (el resolvedor del sistema los puede leer como IPs) y proxy del entorno.
foreach (['2130706433', '0177.0.0.1', '0x7f.1', '127.1', 'ex_ample.com', 'ejemplo.com.123', 'ñandú.com', 'a..b.com'] as $h) {
    ok(!aviso_host_canonico($h), "test_aviso_host_no_canonico: $h se rechaza");
    igual(403, aviso_http("http://$h/x", '{}', [])['status'], "test_aviso_host_no_canonico: aviso_http a $h da 403");
}
foreach (['ejemplo.com', 'api.telegram.org', 'mi-host.ejemplo.com.ar', 'ejemplo.com.', '8.8.8.8', '2001:4860:4860::8888'] as $h) {
    ok(aviso_host_canonico($h), "test_aviso_host_no_canonico: $h pasa");
}
$opc = aviso_opciones_curl('ejemplo.com', 443, '93.184.216.34', '{}', [], 15);
igual('', $opc[CURLOPT_PROXY] ?? null, 'test_aviso_sin_proxy: CURLOPT_PROXY vacío (ignora http_proxy del entorno)');
igual(['ejemplo.com:443:93.184.216.34'], $opc[CURLOPT_RESOLVE] ?? null, 'test_aviso_sin_proxy: sigue fijando la IP verificada');
igual(false, $opc[CURLOPT_FOLLOWLOCATION] ?? null, 'test_aviso_sin_proxy: sin seguir redirecciones');

// ---- test_cola_ok_solo_enviando ----
q('DELETE FROM servicio_envio');
encolar_aviso_servicios([['url' => 'jsons://r.example/h', 'format' => 'text']], 'T', ['text' => 'x']);
$fila = q1('SELECT * FROM servicio_envio');
cola_ok('servicio_envio', $fila['id']);
igual('pendiente', (string)qv('SELECT estado FROM servicio_envio'), 'test_cola_ok_solo_enviando: ok no pisa una fila no reclamada');
cola_falla('servicio_envio', $fila, 'x', false);
igual('pendiente', (string)qv('SELECT estado FROM servicio_envio'), 'test_cola_ok_solo_enviando: falla tampoco');

// ---- test_notificacion_excedente_leida ----
$n = (int)qv('SELECT COUNT(*) FROM notification WHERE user_id = 5 AND is_read = 0');   // 105 sin leer de antes
$card = q1('SELECT * FROM card WHERE id = 1'); $board = q1('SELECT * FROM board WHERE id = 1');
crear_notificacion(['userId' => '5', 'creatorUser' => q1('SELECT * FROM user_account WHERE id = 3'), 'type' => 'moveCard', 'data' => ['x' => 1]], $card, $board);
igual([100, 106], [(int)qv('SELECT COUNT(*) FROM notification WHERE user_id = 5 AND is_read = 0'), (int)qv('SELECT COUNT(*) FROM notification WHERE user_id = 5')], 'test_notificacion_excedente_leida: quedan 100 sin leer');
igual(0, (int)qv('SELECT COUNT(*) FROM notification WHERE user_id = 5 AND is_read = 1 AND id > 1005'), 'test_notificacion_excedente_leida: las leídas son las más viejas');
igual(6, (int)qv('SELECT COUNT(*) FROM notification WHERE user_id = 5 AND is_read = 1'), 'test_notificacion_excedente_leida: se marcaron las 6 sobrantes');
