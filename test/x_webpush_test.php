<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/cron.php';
require_once __DIR__ . '/../app/web/app/pages/app.php';   // arranque_datos
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Task 29: notificaciones push del navegador. Cifrado RFC 8291 (vector del Apéndice A), VAPID RFC 8292 (JWT ES256),
//  rutas /api/x/push/*, envío por aviso_http (falso: nunca se toca un servicio de push real) y el cursor del cron.
// ============================================================

// ---- test_webpush_rfc8291 ----
// RFC 8291, Apéndice A: claves, sal y secreto del ejemplo; el cuerpo tiene que salir byte a byte igual.
$vector = [
    'texto' => 'When I grow up, I want to be a watermelon',
    'as_privada' => 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw',
    'as_publica' => 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8',
    'ua_privada' => 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94',
    'ua_publica' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
    'sal' => 'DGv6ra1nlYgDCS1FRnbzlw',
    'auth' => 'BTBZMqHH6r4Tts7J_aSIgg',
    'cuerpo' => 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
];
$pemEfimera = webpush_pem_privada(b64u_dec($vector['as_privada']), b64u_dec($vector['as_publica']));
$cuerpo = webpush_cifrar($vector['texto'], $vector['ua_publica'], $vector['auth'], $pemEfimera, b64u_dec($vector['sal']));
igual($vector['cuerpo'], b64u_cod($cuerpo), 'test_webpush_rfc8291: el cuerpo aes128gcm es el del Apéndice A');

/** Descifra un cuerpo aes128gcm de un solo registro con la privada del navegador (lo que hace el navegador). */
function wp_descifrar(string $cuerpo, string $uaPrivada, string $uaPublica, string $auth): ?string {
    $sal = substr($cuerpo, 0, 16);
    $largoId = ord($cuerpo[20]);
    $asPublica = substr($cuerpo, 21, $largoId);
    $cifrado = substr($cuerpo, 21 + $largoId);
    $priv = openssl_pkey_get_private(webpush_pem_privada($uaPrivada, $uaPublica));
    $secreto = openssl_pkey_derive(openssl_pkey_get_public(webpush_pem_publica($asPublica)), $priv, 32);
    $ikm = hash_hkdf('sha256', $secreto, 32, "WebPush: info\0" . $uaPublica . $asPublica, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);
    $plano = openssl_decrypt(substr($cifrado, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cifrado, -16));
    if ($plano === false) { return null; }
    return substr(rtrim($plano, "\0"), 0, -1);   // sin el relleno ni el delimitador 0x02
}
igual($vector['texto'], wp_descifrar($cuerpo, b64u_dec($vector['ua_privada']), b64u_dec($vector['ua_publica']), b64u_dec($vector['auth'])),
    'test_webpush_rfc8291: el vector se descifra con la privada del navegador');
// Sin los parámetros de prueba: clave efímera y sal nuevas cada vez, y el navegador lo descifra igual.
$c1 = webpush_cifrar('hola', $vector['ua_publica'], $vector['auth']);
$c2 = webpush_cifrar('hola', $vector['ua_publica'], $vector['auth']);
ok(substr($c1, 0, 16) !== substr($c2, 0, 16) && substr($c1, 21, 65) !== substr($c2, 21, 65), 'test_webpush_rfc8291: sal y clave efímera nuevas en cada envío');
igual('hola', wp_descifrar($c1, b64u_dec($vector['ua_privada']), b64u_dec($vector['ua_publica']), b64u_dec($vector['auth'])),
    'test_webpush_rfc8291: un cuerpo con clave efímera nueva se descifra');
$e = null;
try { webpush_cifrar('x', 'no-es-una-clave', $vector['auth']); } catch (InvalidArgumentException $x) { $e = $x; }
ok($e !== null, 'test_webpush_rfc8291: una p256dh inválida tira InvalidArgumentException');

// ---- test_vapid_jwt ----
$par = webpush_generar_par();
igual([65, 32], [strlen((string)b64u_dec($par['publica'])), strlen((string)b64u_dec($par['privada']))], 'test_vapid_jwt: el par generado es P-256 (65 y 32 bytes)');
$cfgVapid = ['publica' => $par['publica'], 'privada' => $par['privada'], 'sujeto' => 'mailto:sistemas@intellihelp.tech'];
$ahora = 1_800_000_000;
$cab = webpush_vapid('https://fcm.googleapis.com/fcm/send/abc:def', $cfgVapid, $ahora);
ok(preg_match('/^vapid t=([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+), k=([A-Za-z0-9_-]+)$/', $cab, $m) === 1, 'test_vapid_jwt: forma "vapid t=<jwt>, k=<pública>"');
[$h64, $c64, $f64] = explode('.', $m[1] ?? '..');
igual(['typ' => 'JWT', 'alg' => 'ES256'], json_decode((string)b64u_dec($h64), true), 'test_vapid_jwt: cabecera alg ES256');
igual(['aud' => 'https://fcm.googleapis.com', 'exp' => $ahora + 12 * 3600, 'sub' => 'mailto:sistemas@intellihelp.tech'],
    json_decode((string)b64u_dec($c64), true), 'test_vapid_jwt: aud = origen del endpoint, exp = ahora + 12 h, sub');
igual($par['publica'], $m[2] ?? null, 'test_vapid_jwt: k = la pública');
$firma = (string)b64u_dec($f64);
igual(64, strlen($firma), 'test_vapid_jwt: firma R||S de 64 bytes');
igual(1, openssl_verify("$h64.$c64", webpush_rs_a_der($firma), webpush_pem_publica((string)b64u_dec($par['publica'])), OPENSSL_ALGO_SHA256),
    'test_vapid_jwt: la firma verifica con la pública');
ok(str_contains(webpush_vapid('https://updates.push.services.mozilla.com:8443/wpush/v2/x', $cfgVapid, $ahora), '.'),
    'test_vapid_jwt: endpoint con puerto');
$cl = json_decode((string)b64u_dec(explode('.', substr(webpush_vapid('https://push.example.net:8443/x', $cfgVapid, $ahora), 8))[1]), true);
igual('https://push.example.net:8443', $cl['aud'] ?? null, 'test_vapid_jwt: el puerto no estándar va en aud');
// DER <-> R||S con enteros que empiezan con 0x80 (llevan un 0x00 delante en DER) y con ceros a la izquierda.
$rs = str_repeat("\x80", 32) . "\x00\x00" . str_repeat("\x01", 30);
igual($rs, webpush_der_a_rs(webpush_rs_a_der($rs)), 'test_vapid_jwt: DER <-> R||S ida y vuelta');

// ---- mundo ----
$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba',
    'vapid_publica' => $par['publica'], 'vapid_privada' => $par['privada'],
    'datos_dir' => sys_get_temp_dir() . '/tareas_test_push_' . getmypid()];   // el cron toma su lock ahí
fx_usuario(1, 'admin', ['name' => 'Ana Admin']);
fx_usuario(2, 'boardUser', ['name' => 'Beto', 'language' => 'en-US']);
fx_usuario(3, 'boardUser', ['name' => 'Carla']);
fx_proyecto(10, 'Proyecto');
fx_board(100, 10, 'Tablero secreto');
fx_lista(200, 100, 'active', 65536, 'Hacer');
fx_card(300, 100, 200, 'Arreglar la impresora');
$fecha = '2026-01-01 10:00:00.000';

// Claves del "navegador" de cada usuario (para descifrar lo que le llega).
$navegador = function (): array {
    $k = webpush_clave_nueva();
    $d = openssl_pkey_get_details($k)['ec'];
    $pub = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    return ['privada' => str_pad($d['d'], 32, "\0", STR_PAD_LEFT), 'publica' => $pub, 'auth' => random_bytes(16)];
};
$nav2 = $navegador();
$nav3 = $navegador();
$sub = fn(string $endpoint, array $nav) => ['endpoint' => $endpoint, 'keys' => ['p256dh' => b64u_cod($nav['publica']), 'auth' => b64u_cod($nav['auth'])]];

// ---- test_push_rutas ----
$r = fx_llamar('GET', '/api/x/push/key', 2);
igual([200, $par['publica']], [$r->status, $r->cuerpo['item']['publicKey'] ?? null], 'test_push_rutas: GET key devuelve la pública');
$GLOBALS['_config_app']['vapid_publica'] = '';
$r = fx_llamar('GET', '/api/x/push/key', 2);
igual([200, true, null], [$r->status, array_key_exists('publicKey', $r->cuerpo['item'] ?? []), $r->cuerpo['item']['publicKey'] ?? null], 'test_push_rutas: sin claves, publicKey null (push apagado)');
$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/a', $nav2));
igual(409, $r->status, 'test_push_rutas: sin claves no se aceptan suscripciones');
$GLOBALS['_config_app']['vapid_publica'] = $par['publica'];

$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('http://fcm.googleapis.com/fcm/send/a', $nav2));
igual(400, $r->status, 'test_push_rutas: endpoint http:// rechazado (ruling P23)');
foreach (['https://', 'https://user:pw@fcm.googleapis.com/fcm/send/a', 'https://fcm.googleapis.com/fcm/send/' . str_repeat('a', 500), "https://fcm.googleapis.com/fcm/send/a\nb", 'https://fcm.googleapis.com/fcm/send/ñ', 'https://fcm.googleapis.com/fcm/send/a\\b'] as $malo) {
    $r = fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub($malo, $nav2));
    igual(400, $r->status, 'test_push_rutas: endpoint inválido rechazado ' . json_encode(substr($malo, 0, 40)));
}
$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a', 'keys' => ['p256dh' => 'AAAA', 'auth' => b64u_cod($nav2['auth'])]]);
igual(400, $r->status, 'test_push_rutas: p256dh que no es un punto P-256 rechazada');
$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a', 'keys' => ['p256dh' => b64u_cod($nav2['publica']), 'auth' => 'AAAA']]);
igual(400, $r->status, 'test_push_rutas: auth que no son 16 bytes rechazada');
$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/a', $nav2));
igual([200, 'https://fcm.googleapis.com/fcm/send/a'], [$r->status, $r->cuerpo['item']['endpoint'] ?? null], 'test_push_rutas: POST guarda la suscripción');
igual(1, (int)qv('SELECT COUNT(*) FROM x_push WHERE user_id = 2'), 'test_push_rutas: una fila');
$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/a', $nav2));
igual([200, 1], [$r->status, (int)qv('SELECT COUNT(*) FROM x_push')], 'test_push_rutas: repetir no duplica');
// El mismo navegador, otra persona: la suscripción pasa a ser de la última.
$r = fx_llamar('POST', '/api/x/push/subscriptions', 3, $sub('https://fcm.googleapis.com/fcm/send/a', $nav3));
igual([200, '3', b64u_cod($nav3['publica'])], [$r->status, (string)qv('SELECT user_id FROM x_push'), qv('SELECT p256dh FROM x_push')],
    'test_push_rutas: el endpoint de otro usuario pasa al que se suscribe');
$r = fx_llamar('DELETE', '/api/x/push/subscriptions', 2, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a']);
igual([200, 1], [$r->status, (int)qv('SELECT COUNT(*) FROM x_push')], 'test_push_rutas: DELETE de un endpoint ajeno no borra nada');
$r = fx_llamar('DELETE', '/api/x/push/subscriptions', 3, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a']);
igual([200, 0], [$r->status, (int)qv('SELECT COUNT(*) FROM x_push')], 'test_push_rutas: DELETE borra la propia');
$r = fx_llamar('DELETE', '/api/x/push/subscriptions', 3, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a']);
igual(200, $r->status, 'test_push_rutas: DELETE otra vez (ya no está) también da 200');
$r = fx_llamar('DELETE', '/api/x/push/subscriptions', 3, []);
igual(400, $r->status, 'test_push_rutas: DELETE sin endpoint 400');
$r = fx_llamar('DELETE', '/api/x/push/subscriptions', 3, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/ñ']);
igual(400, $r->status, 'test_push_rutas: DELETE con un endpoint no ASCII 400 (no llega a la base)');
// Tope por usuario: la más vieja se va.
for ($i = 0; $i < PUSH_MAX_POR_USUARIO + 2; $i++) {
    fx_llamar('POST', '/api/x/push/subscriptions', 3, $sub("https://fcm.googleapis.com/fcm/send/tope$i", $nav3));
}
igual([PUSH_MAX_POR_USUARIO, 0], [(int)qv('SELECT COUNT(*) FROM x_push WHERE user_id = 3'), (int)qv("SELECT COUNT(*) FROM x_push WHERE endpoint = 'https://fcm.googleapis.com/fcm/send/tope0'")],
    'test_push_rutas: tope de suscripciones por usuario (se borra la más vieja)');
q('DELETE FROM x_push');

// ---- test_push_hosts: sólo servicios de push conocidos, puerto 443 ----
$hostsBien = ['https://fcm.googleapis.com/fcm/send/x', 'https://updates.push.services.mozilla.com/wpush/v2/x',
    'https://otro.push.services.mozilla.com/x', 'https://wns2-par02p.notify.windows.com/w/?token=x', 'https://web.push.apple.com/x',
    'https://api.push.apple.com/x', 'https://FCM.googleapis.com/fcm/send/x', 'https://fcm.googleapis.com:443/fcm/send/x'];
foreach ($hostsBien as $e) { ok(push_endpoint_valido($e), "test_push_hosts: acepta $e"); }
$hostsMal = ['https://push.example.net/x', 'https://fcm.googleapis.com.evil.test/x', 'https://evilfcm.googleapis.com/x',
    'https://evilpush.apple.com/x', 'https://notify.windows.com/x', 'https://push.services.mozilla.com.evil.test/x',
    'https://fcm.googleapis.com:8443/fcm/send/x', 'https://127.0.0.1/x', 'http://fcm.googleapis.com/fcm/send/x'];
foreach ($hostsMal as $e) { ok(!push_endpoint_valido($e), "test_push_hosts: rechaza $e"); }
$r = fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://push.example.net/a', $nav2));
igual([400, 0], [$r->status, (int)qv('SELECT COUNT(*) FROM x_push')], 'test_push_hosts: POST a un host desconocido 400 y no guarda');

// ---- test_push_410_borra ----
$pedidos = [];
$respuesta = 201;
$GLOBALS['_aviso_http'] = function (string $url, string $cuerpo, array $headers) use (&$pedidos, &$respuesta): array {
    $pedidos[] = ['url' => $url, 'cuerpo' => $cuerpo, 'headers' => $headers];
    return ['status' => $respuesta, 'cuerpo' => ''];
};
fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/beto', $nav2));
$fila = q1('SELECT * FROM x_push WHERE user_id = 2');
$st = push_enviar($fila, ['titulo' => 'Hola', 'cuerpo' => 'Algo pasó', 'url' => '/cards/300']);
igual(201, $st, 'test_push_410_borra: 201 del servicio');
igual(1, count($pedidos), 'test_push_410_borra: un POST (por aviso_http, la guarda SSRF del ruling P23)');
$p = $pedidos[0] ?? ['url' => '', 'cuerpo' => '', 'headers' => []];
igual('https://fcm.googleapis.com/fcm/send/beto', $p['url'], 'test_push_410_borra: al endpoint de la suscripción');
$cabs = [];
foreach ($p['headers'] as $hd) { [$k, $v] = array_map('trim', explode(':', $hd, 2)); $cabs[strtolower($k)] = $v; }
igual(['aes128gcm', 'application/octet-stream'], [$cabs['content-encoding'] ?? null, $cabs['content-type'] ?? null], 'test_push_410_borra: cabeceras de RFC 8291');
ok((int)($cabs['ttl'] ?? 0) > 0, 'test_push_410_borra: con TTL');
ok(str_starts_with($cabs['authorization'] ?? '', 'vapid t='), 'test_push_410_borra: con VAPID');
$plano = wp_descifrar($p['cuerpo'], $nav2['privada'], $nav2['publica'], $nav2['auth']);
igual(['title' => 'Hola', 'body' => 'Algo pasó', 'url' => '/cards/300'], json_decode((string)$plano, true), 'test_push_410_borra: el navegador descifra {title, body, url}');
igual(null, qv('SELECT ultimo_error FROM x_push WHERE id = ?', [$fila['id']]), 'test_push_410_borra: sin error');

$respuesta = 500;
igual(500, push_enviar($fila, ['titulo' => 'Hola', 'cuerpo' => 'x', 'url' => '/cards/300']), 'test_push_410_borra: 500 del servicio');
ok(str_contains((string)qv('SELECT ultimo_error FROM x_push WHERE id = ?', [$fila['id']]), '500'), 'test_push_410_borra: 500 queda en ultimo_error y la fila sigue');
$respuesta = 410;
igual(410, push_enviar($fila, ['titulo' => 'Hola', 'cuerpo' => 'x', 'url' => '/cards/300']), 'test_push_410_borra: 410 del servicio');
igual(0, (int)qv('SELECT COUNT(*) FROM x_push WHERE id = ?', [$fila['id']]), 'test_push_410_borra: con 410 la suscripción desaparece');
fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/beto', $nav2));
$respuesta = 404;
push_enviar(q1('SELECT * FROM x_push WHERE user_id = 2'), ['titulo' => 'Hola', 'cuerpo' => 'x', 'url' => '/cards/300']);
igual(0, (int)qv('SELECT COUNT(*) FROM x_push WHERE user_id = 2'), 'test_push_410_borra: con 404 también');

// ---- test_push_cursor ----
$respuesta = 201;
$pedidos = [];
fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/beto', $nav2));
$notif = function (int $id, int $para, string $tipo, array $data, int $leida = 0, string $creada = '') use ($fecha): void {
    fx_insertar('notification', ['id' => $id, 'user_id' => $para, 'creator_user_id' => 1, 'board_id' => 100, 'card_id' => 300,
        'type' => $tipo, 'data' => json_encode($data), 'is_read' => $leida,
        'created_at' => $creada !== '' ? $creada : (string)qv('SELECT UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE')]);
};
$notif(5000, 2, 'commentCard', ['card' => ['name' => 'Arreglar la impresora'], 'text' => 'texto privado del comentario']);
// Primera corrida: el cursor arranca en lo que ya hay (no se manda lo viejo).
igual(0, push_enviar_pendientes(), 'test_push_cursor: la primera corrida sólo fija el cursor');
igual([], $pedidos, 'test_push_cursor: lo anterior al cursor no se manda');
$notif(5001, 2, 'commentCard', ['card' => ['name' => 'Arreglar la impresora'], 'text' => 'texto privado del comentario']);
$notif(5002, 2, 'moveCard', ['card' => ['name' => 'Arreglar la impresora'], 'fromList' => ['name' => 'Hacer'], 'toList' => ['name' => 'Hecho']], 1);   // ya leída
$notif(5003, 3, 'addMemberToCard', ['card' => ['name' => 'Arreglar la impresora']]);   // Carla no tiene suscripción
$notif(5004, 2, 'mentionInComment', ['card' => ['name' => 'Arreglar la impresora'], 'text' => 'x'], 0, '2020-01-01 00:00:00.000');   // vieja
$res = cron_correr(new DateTimeImmutable('now', new DateTimeZone('UTC')), 'push');
igual(1, $res['push'] ?? null, 'test_push_cursor: el cron (tarea push) manda una');
igual(1, count($pedidos), 'test_push_cursor: un solo POST (sin leídas, sin suscripción o viejas)');
$msg = json_decode((string)wp_descifrar($pedidos[0]['cuerpo'] ?? '', $nav2['privada'], $nav2['publica'], $nav2['auth']), true);
igual(['title' => 'New Comment', 'body' => 'Ana Admin commented on “Arreglar la impresora”', 'url' => '/cards/300'], $msg,
    'test_push_cursor: en el idioma del usuario, sólo quién y la tarjeta (sin el comentario ni el tablero)');
$pedidos = [];
igual(0, push_enviar_pendientes(), 'test_push_cursor: la segunda corrida no manda nada');
igual([], $pedidos, 'test_push_cursor: una notificación se manda una sola vez');
// Una que todavía no tiene 5 segundos espera (otra más nueva pudo haberse escrito antes con un id menor).
$notif(5005, 2, 'addMemberToCard', ['card' => ['name' => 'Arreglar la impresora']], 0, (string)qv('SELECT UTC_TIMESTAMP(3)'));
igual(0, push_enviar_pendientes(), 'test_push_cursor: la recién creada espera unos segundos');
q('UPDATE notification SET created_at = UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE WHERE id = 5005');
igual(1, push_enviar_pendientes(), 'test_push_cursor: después sale');
$msg = json_decode((string)wp_descifrar($pedidos[0]['cuerpo'] ?? '', $nav2['privada'], $nav2['publica'], $nav2['auth']), true);
igual('Ana Admin added you to “Arreglar la impresora”', $msg['body'] ?? null, 'test_push_cursor: addMemberToCard');
// Español para quien no eligió idioma.
q('UPDATE user_account SET language = NULL WHERE id = 2');
$pedidos = [];
$notif(5006, 2, 'moveCard', ['card' => ['name' => 'Arreglar la impresora'], 'fromList' => ['name' => 'Hacer'], 'toList' => ['name' => 'Hecho']]);
push_enviar_pendientes();
$msg = json_decode((string)wp_descifrar($pedidos[0]['cuerpo'] ?? '', $nav2['privada'], $nav2['publica'], $nav2['auth']), true);
igual(['title' => 'Tarjeta movida', 'body' => 'Ana Admin movió «Arreglar la impresora»', 'url' => '/cards/300'], $msg, 'test_push_cursor: en español');
// Sin claves VAPID: no se manda nada y el cursor avanza igual (al prenderlo no llega lo viejo).
$GLOBALS['_config_app']['vapid_privada'] = '';
$pedidos = [];
$notif(5007, 2, 'addMemberToCard', ['card' => ['name' => 'Arreglar la impresora']]);
igual(0, push_enviar_pendientes(), 'test_push_cursor: push apagado no manda');
$GLOBALS['_config_app']['vapid_privada'] = $par['privada'];
igual(0, push_enviar_pendientes(), 'test_push_cursor: al prenderlo, lo de mientras tanto no se manda');
igual([], $pedidos, 'test_push_cursor: nada salió');
igual('5007', x_cursor_leer('push_notif'), 'test_push_cursor: el cursor quedó en la última');

// ---- test_push_poda: suscripciones muertas ----
$msgPrueba = ['titulo' => 'Hola', 'cuerpo' => 'x', 'url' => '/cards/300'];
$filaBeto = fn() => q1('SELECT * FROM x_push WHERE user_id = 2');
// 403 de la guarda SSRF de aviso_http (destino que resuelve a una IP interna): se borra en el acto.
$GLOBALS['_aviso_http'] = fn() => ['status' => 403, 'cuerpo' => 'destino no permitido'];
igual(403, push_enviar($filaBeto(), $msgPrueba), 'test_push_poda: 403 de la guarda');
igual(null, $filaBeto(), 'test_push_poda: el 403 de la guarda borra la suscripción en el acto');
// 403 del servicio (p. ej. VAPID que no coincide) cuenta como una falla más, no borra.
fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/beto', $nav2));
$GLOBALS['_aviso_http'] = fn() => ['status' => 403, 'cuerpo' => 'invalid JWT'];
push_enviar($filaBeto(), $msgPrueba);
igual(1, (int)($filaBeto()['fallas_seguidas'] ?? -1), 'test_push_poda: un 403 del servicio suma una falla y la fila sigue');
// Un 2xx corta la racha.
$GLOBALS['_aviso_http'] = fn() => ['status' => 201, 'cuerpo' => ''];
push_enviar($filaBeto(), $msgPrueba);
igual([0, null, null], [(int)$filaBeto()['fallas_seguidas'], $filaBeto()['falla_desde'], $filaBeto()['ultimo_error']], 'test_push_poda: un 2xx pone la racha en 0');
// 5 fallas seguidas (red, 5xx, 429): se borra a la quinta.
$GLOBALS['_aviso_http'] = fn() => ['status' => 0, 'cuerpo' => 'timeout'];
for ($i = 1; $i <= PUSH_MAX_FALLAS - 1; $i++) { push_enviar($filaBeto(), $msgPrueba); }
igual(PUSH_MAX_FALLAS - 1, (int)($filaBeto()['fallas_seguidas'] ?? -1), 'test_push_poda: con 4 fallas seguidas sigue');
ok($filaBeto()['falla_desde'] !== null, 'test_push_poda: anota desde cuándo falla');
push_enviar($filaBeto(), $msgPrueba);
igual(null, $filaBeto(), 'test_push_poda: a la quinta falla seguida se borra');
// Fallando hace más de 7 días: se borra aunque sean pocas fallas.
fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/beto', $nav2));
q('UPDATE x_push SET fallas_seguidas = 1, falla_desde = UTC_TIMESTAMP(3) - INTERVAL 8 DAY WHERE user_id = 2');
$GLOBALS['_aviso_http'] = fn() => ['status' => 503, 'cuerpo' => ''];
push_enviar($filaBeto(), $msgPrueba);
igual(null, $filaBeto(), 'test_push_poda: fallando hace más de 7 días se borra');
fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub('https://fcm.googleapis.com/fcm/send/beto', $nav2));
q('UPDATE x_push SET fallas_seguidas = 1, falla_desde = UTC_TIMESTAMP(3) - INTERVAL 2 DAY WHERE user_id = 2');
push_enviar($filaBeto(), $msgPrueba);
igual(2, (int)($filaBeto()['fallas_seguidas'] ?? -1), 'test_push_poda: fallando hace 2 días con 2 fallas sigue');

// ---- test_push_plazo: el plazo del cron se mira en cada envío ----
q('DELETE FROM x_push');
foreach (['uno', 'dos', 'tres'] as $e) { fx_llamar('POST', '/api/x/push/subscriptions', 2, $sub("https://fcm.googleapis.com/fcm/send/$e", $nav2)); }
$pedidos = [];
$GLOBALS['_aviso_http'] = function (string $url) use (&$pedidos): array { $pedidos[] = $url; usleep(150_000); return ['status' => 201, 'cuerpo' => '']; };
$notif(5008, 2, 'addMemberToCard', ['card' => ['name' => 'Arreglar la impresora']]);
igual(1, push_enviar_pendientes(microtime(true) + 0.1), 'test_push_plazo: con el plazo vencido a mitad, un solo envío');
igual(1, count($pedidos), 'test_push_plazo: no arranca el envío a la segunda suscripción pasado el plazo');
igual('5008', x_cursor_leer('push_notif'), 'test_push_plazo: el cursor igual pasó la notificación (como mucho una vez)');

// ---- test_push_arranque: vapidPublica sólo con el par completo ----
$GLOBALS['_config_app']['vapid_privada'] = '';
igual(null, arranque_datos(q1('SELECT * FROM user_account WHERE id = 2'))['vapidPublica'], 'test_push_arranque: sin privada, vapidPublica null');
$GLOBALS['_config_app']['vapid_privada'] = $par['privada'];
igual($par['publica'], arranque_datos(q1('SELECT * FROM user_account WHERE id = 2'))['vapidPublica'], 'test_push_arranque: con el par, la pública');

unset($GLOBALS['_aviso_http']);
@unlink($GLOBALS['_config_app']['datos_dir'] . '/cron.lock');
@rmdir($GLOBALS['_config_app']['datos_dir']);
