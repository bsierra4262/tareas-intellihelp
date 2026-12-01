<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/webpush.php';
require_once __DIR__ . '/../servicios_aviso.php';   // aviso_http: la guarda SSRF (ruling P23)

// ============================================================
//  Notificaciones push del navegador (Plan 3, Task 29).
//  · Rutas personales: GET /api/x/push/key, POST y DELETE /api/x/push/subscriptions (sólo las propias).
//  · Cron (tarea 'push'): cada notificación de Planka nueva (x_cursor 'push_notif') sin leer va a las suscripciones de
//    su destinatario. El mensaje lleva sólo lo que ya dice la notificación: título, "quién hizo qué en qué tarjeta"
//    y la dirección /cards/:id. Ni comentarios, ni listas, ni tablero.
//  · El endpoint tiene que ser https:443 de un servicio de push conocido (PUSH_HOSTS/PUSH_SUFIJOS) y el envío pasa
//    por aviso_http (no se conecta a IPs internas, DNS fijado), con 5 s de tope.
//    404/410 del servicio o 403 de la guarda = se borra; 5 fallas seguidas o más de 7 días fallando, también.
//  · Claves VAPID en la config del servidor (vapid_publica / vapid_privada, base64url; bin/generar_vapid.php).
//    Si falta alguna, push está apagado: la clave pública sale null y no se manda nada.
//  Push es aparte del correo: la preferencia "no mandarme correos" no lo apaga (lo apaga el interruptor de push,
//  que borra la suscripción de ese navegador).
// ============================================================

const PUSH_MAX_POR_USUARIO = 10;    // navegadores por persona; al pasarse, se borra el más viejo
const PUSH_LOTE = 200;              // notificaciones por corrida
const PUSH_ESPERA_SEG = 5;          // una notificación recién creada espera: otra con id menor pudo no estar escrita aún
const PUSH_VIGENCIA_MIN = 60;       // las más viejas que esto (cron caído) no se mandan: llegarían tarde
const PUSH_TTL_SEG = 86400;         // cuánto la guarda el servicio de push si el navegador está apagado
const PUSH_SUJETO = 'mailto:sistemas@intellihelp.tech';
const PUSH_TIMEOUT_SEG = 5;         // por envío: un servicio lento no se come el minuto del cron
const PUSH_MAX_FALLAS = 5;          // envíos fallidos seguidos tras los cuales la suscripción se borra
const PUSH_MAX_DIAS_FALLANDO = 7;   // ... o si lleva fallando más que esto
/** Servicios de push de los navegadores: hosts exactos y sufijos (subdominios). Cualquier otro endpoint se rechaza. */
const PUSH_HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];
const PUSH_SUFIJOS = ['.push.services.mozilla.com', '.notify.windows.com', '.push.apple.com'];

const PUSH_TEXTOS = [
    'es' => [
        'titulo.moveCard' => 'Tarjeta movida', 'titulo.commentCard' => 'Nuevo comentario',
        'titulo.addMemberToCard' => 'Te agregaron a una tarjeta', 'titulo.mentionInComment' => 'Te mencionaron',
        'moveCard' => '%s movió «%s»', 'commentCard' => '%s comentó en «%s»',
        'addMemberToCard' => '%s te agregó a «%s»', 'mentionInComment' => '%s te mencionó en «%s»',
        'alguien' => 'Alguien', 'unaTarjeta' => 'una tarjeta',
    ],
    'en' => [
        'titulo.moveCard' => 'Card Moved', 'titulo.commentCard' => 'New Comment',
        'titulo.addMemberToCard' => 'You Were Added to Card', 'titulo.mentionInComment' => 'You Were Mentioned',
        'moveCard' => '%s moved “%s”', 'commentCard' => '%s commented on “%s”',
        'addMemberToCard' => '%s added you to “%s”', 'mentionInComment' => '%s mentioned you on “%s”',
        'alguien' => 'Someone', 'unaTarjeta' => 'a card',
    ],
];

/** Claves VAPID de la config: ['publica', 'privada', 'sujeto'] o null si push está apagado (falta alguna o no sirve). */
function push_config(): ?array {
    $c = config_app();
    $publica = trim((string)($c['vapid_publica'] ?? ''));
    $privada = trim((string)($c['vapid_privada'] ?? ''));
    $d = b64u_dec($privada);
    if (!webpush_es_punto(b64u_dec($publica)) || $d === null || strlen($d) !== 32) { return null; }
    $sujeto = trim((string)($c['vapid_sujeto'] ?? '')) ?: PUSH_SUJETO;
    return ['publica' => $publica, 'privada' => $privada, 'sujeto' => $sujeto];
}

// ------------------------------------------------------------
//  Rutas

/** ¿Texto ASCII visible de 1 a 500 caracteres? (la columna es ascii: otra cosa ni se busca). */
function push_endpoint_ascii(mixed $v): bool {
    return is_string($v) && strlen($v) <= 500 && preg_match('/^[\x21-\x7e]+$/D', $v) === 1;
}

/** ¿Es el host de un servicio de push de navegador conocido? (Chrome/Edge-FCM, Firefox, Edge-WNS, Safari). */
function push_host_permitido(string $host): bool {
    $host = strtolower($host);
    if (in_array($host, PUSH_HOSTS, true)) { return true; }
    foreach (PUSH_SUFIJOS as $sufijo) {
        if (str_ends_with($host, $sufijo) && strlen($host) > strlen($sufijo)) { return true; }
    }
    return false;
}

/**
 * ¿Endpoint aceptable? https a un servicio de push conocido (PUSH_HOSTS / PUSH_SUFIJOS), puerto 443, ASCII sin
 * espacios ni barra invertida y sin credenciales. Así el cron sólo hace POST a esos servicios (además, aviso_http
 * rechaza IPs internas).
 */
function push_endpoint_valido(mixed $v): bool {
    if (!push_endpoint_ascii($v) || str_contains($v, '\\')) { return false; }
    $p = parse_url($v);
    return is_array($p) && ($p['scheme'] ?? '') === 'https' && push_host_permitido((string)($p['host'] ?? ''))
        && (int)($p['port'] ?? 443) === 443 && !isset($p['user']) && !isset($p['pass']);
}

function push_claves_validas(mixed $v): bool {
    if (!is_array($v) || !is_string($v['p256dh'] ?? null) || !is_string($v['auth'] ?? null)) { return false; }
    if (strlen($v['p256dh']) > 100 || strlen($v['auth']) > 50) { return false; }
    $auth = b64u_dec($v['auth']);
    $punto = b64u_dec($v['p256dh']);
    // El punto tiene que estar en la curva: openssl lo rechaza al leerlo si no.
    return $auth !== null && strlen($auth) === 16 && webpush_es_punto($punto)
        && openssl_pkey_get_public(webpush_pem_publica($punto)) !== false;
}

/** GET /api/x/push/key → {item:{publicKey}} (null = push apagado en este servidor). */
function api_x_push_clave(array $params): never {
    usuario_api();
    json(200, ['item' => ['publicKey' => push_config()['publica'] ?? null]]);
}

/** POST /api/x/push/subscriptions {endpoint, keys:{p256dh, auth}}: guarda (o pasa a quien llama) la suscripción de este navegador. */
function api_x_push_suscribir(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([], [
        'endpoint' => ['requerido' => true, 'custom' => 'push_endpoint_valido'],
        'keys' => ['tipo' => 'json', 'requerido' => true, 'custom' => 'push_claves_validas'],
    ]);
    if (push_config() === null) { error_api(409, 'E_CONFLICT', 'Push notifications are not configured'); }
    q('INSERT INTO x_push (user_id, endpoint, p256dh, auth, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(3))
       ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth),
         created_at = VALUES(created_at), ultimo_error = NULL',
        [$u['id'], $in['endpoint'], $in['keys']['p256dh'], $in['keys']['auth']]);
    // Tope por persona: se van las más viejas.
    $sobran = q('SELECT id FROM x_push WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 1000 OFFSET ' . PUSH_MAX_POR_USUARIO,
        [$u['id']])->fetchAll(PDO::FETCH_COLUMN);
    if ($sobran !== []) {
        q('DELETE FROM x_push WHERE id IN (' . implode(',', array_fill(0, count($sobran), '?')) . ')', $sobran);
    }
    json(200, ['item' => ['endpoint' => $in['endpoint']]]);
}

/** DELETE /api/x/push/subscriptions {endpoint}: borra la suscripción de este navegador si es de quien llama (si no está, igual 200). */
function api_x_push_desuscribir(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([], ['endpoint' => ['requerido' => true, 'custom' => 'push_endpoint_ascii']]);
    q('DELETE FROM x_push WHERE endpoint = ? AND user_id = ?', [$in['endpoint'], $u['id']]);
    json(200, ['item' => ['endpoint' => $in['endpoint']]]);
}

// ------------------------------------------------------------
//  Envío

/**
 * Manda $mensaje = {titulo, cuerpo, url} a la suscripción $sub (fila de x_push). Devuelve el status HTTP
 * (0 = no salió: red, o push apagado). 404/410 borran la suscripción; otro error queda en ultimo_error.
 */
function push_enviar(array $sub, array $mensaje): int {
    $cfg = push_config();
    if ($cfg === null) { return 0; }
    $payload = json_encode(['title' => (string)$mensaje['titulo'], 'body' => (string)$mensaje['cuerpo'], 'url' => (string)$mensaje['url']],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    try {
        $cuerpo = webpush_cifrar((string)$payload, (string)$sub['p256dh'], (string)$sub['auth']);
        $vapid = webpush_vapid((string)$sub['endpoint'], $cfg, time());
    } catch (InvalidArgumentException $e) {   // suscripción que no sirve (no debería pasar: se valida al guardarla)
        q('DELETE FROM x_push WHERE id = ?', [$sub['id']]);
        error_log('push_enviar: suscripción inválida borrada: ' . $e->getMessage());
        return 0;
    }
    $r = aviso_http((string)$sub['endpoint'], $cuerpo, [
        'Content-Type: application/octet-stream',
        'Content-Encoding: aes128gcm',
        'TTL: ' . PUSH_TTL_SEG,
        'Urgency: normal',
        'Authorization: ' . $vapid,
    ], PUSH_TIMEOUT_SEG);
    $status = (int)$r['status'];
    // 404/410: el servicio dice que ya no existe. 403 de la guarda de aviso_http: el destino nunca va a ser válido.
    if ($status === 404 || $status === 410 || ($status === 403 && (string)$r['cuerpo'] === 'destino no permitido')) {
        q('DELETE FROM x_push WHERE id = ?', [$sub['id']]);
    } elseif ($status >= 200 && $status < 300) {
        q('UPDATE x_push SET ultimo_error = NULL, fallas_seguidas = 0, falla_desde = NULL WHERE id = ? AND (fallas_seguidas > 0 OR ultimo_error IS NOT NULL)',
            [$sub['id']]);
    } else {
        push_anotar_falla($sub, mb_substr("HTTP $status: " . (string)$r['cuerpo'], 0, 255));
    }
    return $status;
}

/**
 * Un envío falló (red, 5xx, 429, otro 4xx): suma a la racha y, con PUSH_MAX_FALLAS seguidas o fallando desde hace
 * más de PUSH_MAX_DIAS_FALLANDO días, borra la suscripción (un navegador que nunca más va a contestar).
 */
function push_anotar_falla(array $sub, string $error): void {
    q('UPDATE x_push SET ultimo_error = ?, fallas_seguidas = fallas_seguidas + 1, falla_desde = COALESCE(falla_desde, UTC_TIMESTAMP(3))
       WHERE id = ?', [$error, $sub['id']]);
    q('DELETE FROM x_push WHERE id = ? AND (fallas_seguidas >= ? OR falla_desde < UTC_TIMESTAMP(3) - INTERVAL ' . PUSH_MAX_DIAS_FALLANDO . ' DAY)',
        [$sub['id'], PUSH_MAX_FALLAS]);
}

function push_recortar(string $s, int $max): string {
    $s = trim((string)preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}

/** 'es' | 'en' para un user.language de Planka (en-* -> en; es-*, otro o nulo -> el de la instalación, y si no es). */
function push_idioma(?string $language): string {
    $l = strtolower((string)($language ?: (config_app()['idioma_defecto'] ?? '') ?: 'es'));
    return str_starts_with($l, 'en') ? 'en' : 'es';
}

/** {titulo, cuerpo, url} de una notificación (fila de `notification` con creator_name y card_name); null si el tipo no se avisa. */
function push_mensaje(array $n, string $idioma): ?array {
    $tx = PUSH_TEXTOS[$idioma] ?? PUSH_TEXTOS['es'];
    $tipo = (string)$n['type'];
    if (!isset($tx["titulo.$tipo"])) { return null; }
    $datos = json_decode((string)$n['data'], true);
    $tarjeta = trim((string)($datos['card']['name'] ?? $n['card_name'] ?? '')) ?: $tx['unaTarjeta'];
    $quien = trim((string)($n['creator_name'] ?? '')) ?: $tx['alguien'];
    return [
        'titulo' => $tx["titulo.$tipo"],
        'cuerpo' => sprintf($tx[$tipo], push_recortar($quien, 60), push_recortar($tarjeta, 100)),
        'url' => '/cards/' . rawurlencode((string)$n['card_id']),
    ];
}

/**
 * Tarea 'push' del cron: manda las notificaciones nuevas desde x_cursor('push_notif'). El cursor avanza antes de
 * mandar cada una (como mucho una vez: un servicio caído no repite avisos). La primera vez, o con push apagado,
 * el cursor sólo se pone al día: al prender push no llega lo viejo. Devuelve cuántos envíos salieron bien.
 * $limite = microtime(true) desde el cual no se arranca otro envío (plazo del cron).
 */
function push_enviar_pendientes(?float $limite = null): int {
    $cursor = x_cursor_leer('push_notif');
    if ($cursor === null || push_config() === null) {
        x_cursor_poner('push_notif', (string)(qv('SELECT COALESCE(MAX(id), 0) FROM notification') ?? '0'));
        return 0;
    }
    $filas = q('SELECT n.id, n.user_id, n.card_id, n.type, n.data, n.is_read, n.created_at, c.name AS card_name,
                       a.name AS creator_name, u.language, u.is_deactivated
                FROM notification n
                JOIN user_account u ON u.id = n.user_id
                LEFT JOIN user_account a ON a.id = n.creator_user_id
                LEFT JOIN card c ON c.id = n.card_id
                WHERE n.id > ? AND n.created_at <= UTC_TIMESTAMP(3) - INTERVAL ' . PUSH_ESPERA_SEG . ' SECOND
                ORDER BY n.id LIMIT ' . PUSH_LOTE, [$cursor])->fetchAll();
    $vigencia = (string)qv('SELECT UTC_TIMESTAMP(3) - INTERVAL ' . PUSH_VIGENCIA_MIN . ' MINUTE');
    $enviados = 0;
    foreach ($filas as $n) {
        if ($limite !== null && microtime(true) >= $limite) { break; }
        x_cursor_poner('push_notif', (string)$n['id']);
        if ((int)$n['is_read'] === 1 || (int)$n['is_deactivated'] === 1 || (string)$n['created_at'] < $vigencia) { continue; }
        $subs = q('SELECT * FROM x_push WHERE user_id = ? ORDER BY id', [$n['user_id']])->fetchAll();
        if ($subs === []) { continue; }
        $mensaje = push_mensaje($n, push_idioma($n['language']));
        if ($mensaje === null) { continue; }
        foreach ($subs as $s) {
            // El plazo se mira en cada envío: una persona con varios navegadores lentos no estira la corrida.
            // Las suscripciones que quedan sin mandar se pierden para esta notificación (el cursor ya pasó: como mucho una vez).
            if ($limite !== null && microtime(true) >= $limite) { break 2; }
            try {
                $st = push_enviar($s, $mensaje);
                if ($st >= 200 && $st < 300) { $enviados++; }
            } catch (Throwable $e) {
                error_log('push_enviar_pendientes(' . $n['id'] . '): ' . $e->getMessage());
            }
        }
    }
    return $enviados;
}
