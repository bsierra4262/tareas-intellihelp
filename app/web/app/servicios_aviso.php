<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/colas.php';

// ============================================================
//  Envío de los avisos encolados en servicio_envio. Planka usa Apprise, que en el hosting no existe:
//  acá se mandan json:// y jsons:// (POST JSON {"title","body","type":"info"}) y tgram://<token>/<chat>
//  (sendMessage de Telegram). Cualquier otro esquema queda `fallido` ('esquema no soportado').
//  Las pruebas reemplazan el HTTP con $GLOBALS['_aviso_http'] (callable($url, $cuerpo, $headers)).
// ============================================================

/**
 * ¿Es una IP que no se debe tocar desde el servidor? Privadas, loopback, reservadas, CGNAT (100.64.0.0/10, donde
 * vive la VPN de la oficina) y las IPv6 que llevan una IPv4 adentro (::ffff:a.b.c.d, ::a.b.c.d, 64:ff9b::/96 y
 * 2002::/16): en esas se valida la IPv4 embebida. Algo que no es una IP válida también se prohíbe.
 */
function aviso_ip_prohibida(string $ip): bool {
    $bin = @inet_pton($ip);
    if ($bin === false) { return true; }
    if (strlen($bin) === 16) {
        $hex = bin2hex($bin);
        $embebida = null;
        if (str_starts_with($hex, '00000000000000000000ffff') || str_starts_with($hex, '000000000000000000000000')) {
            $embebida = substr($bin, 12);                       // ::ffff:0:0/96 y ::/96 (incluye :: y ::1)
        } elseif (str_starts_with($hex, '0064ff9b0000000000000000')) {
            $embebida = substr($bin, 12);                       // 64:ff9b::/96 (NAT64)
        } elseif (str_starts_with($hex, '2002')) {
            $embebida = substr($bin, 2, 4);                     // 2002::/16 (6to4)
        }
        if ($embebida !== null) { return aviso_ip_prohibida(inet_ntop($embebida)); }
    } elseif ((unpack('N', $bin)[1] & 0xFFC00000) === 0x64400000) {
        return true;                                            // 100.64.0.0/10
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

/**
 * ¿Es un host en forma canónica? Una IP literal válida, o un nombre con solo [A-Za-z0-9.-], etiquetas no vacías y
 * una letra en la última (el TLD). Así "2130706433", "0177.0.0.1" o "0x7f.1", que el resolvedor del sistema puede
 * leer como 127.0.0.1, nunca llegan al DNS. Un punto final ("ejemplo.com.") se acepta.
 */
function aviso_host_canonico(string $host): bool {
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) { return true; }
    $h = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
    if ($h === '' || !preg_match('/^[A-Za-z0-9.-]+$/D', $h)) { return false; }
    $etiquetas = explode('.', $h);
    foreach ($etiquetas as $e) { if ($e === '') { return false; } }
    return preg_match('/[A-Za-z]/', end($etiquetas)) === 1;
}

/** Opciones de curl de un aviso (pura): sin proxy del entorno, sin redirecciones y conectando a la IP ya verificada. */
function aviso_opciones_curl(string $host, int $puerto, string $ip, string $cuerpo, array $headers, int $timeout): array {
    return [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        // Un http_proxy/https_proxy del entorno mandaría el pedido a otro lado y saltearía la verificación de la IP.
        CURLOPT_PROXY => '',
        // Se conecta a la IP ya verificada (evita que el DNS cambie entre la verificación y el envío).
        CURLOPT_RESOLVE => ["$host:$puerto:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
    ];
}

/**
 * POST de $cuerpo (JSON) a $url. Devuelve ['status' => int, 'cuerpo' => string]; status 0 = error de red
 * (cuerpo = el motivo). Solo http/https y nunca hacia IPs privadas o reservadas (un servicio es una URL que
 * escribe el usuario: no puede apuntar a la red interna del hosting). Destino prohibido = 403 sin reintento.
 * Reemplazable con $GLOBALS['_aviso_http']. $timeout = segundos totales (los webhooks usan 10).
 */
function aviso_http(string $url, string $cuerpo, array $headers, int $timeout = 15): array {
    if (isset($GLOBALS['_aviso_http'])) { return ($GLOBALS['_aviso_http'])($url, $cuerpo, $headers); }
    // parse_url y curl leen distinto las barras invertidas, espacios y controles: no se arriesga.
    if (preg_match('/[\\x00-\\x20\\x7f\\\\]/', $url)) { return ['status' => 403, 'cuerpo' => 'destino no permitido']; }
    $p = parse_url($url);
    $host = trim((string)($p['host'] ?? ''), '[]');
    if (!in_array($p['scheme'] ?? '', ['http', 'https'], true) || $host === '' || !aviso_host_canonico($host)) {
        return ['status' => 403, 'cuerpo' => 'destino no permitido'];
    }
    $puerto = (int)($p['port'] ?? (($p['scheme'] ?? '') === 'https' ? 443 : 80));
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips = [$host];
    } else {
        $ips = array_values(array_filter(array_map(fn($r) => $r['ip'] ?? $r['ipv6'] ?? '', dns_get_record($host, DNS_A | DNS_AAAA) ?: [])));
    }
    if ($ips === []) { return ['status' => 0, 'cuerpo' => "no se resolvió $host"]; }
    foreach ($ips as $ip) {
        if (aviso_ip_prohibida($ip)) { return ['status' => 403, 'cuerpo' => 'destino no permitido']; }
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, aviso_opciones_curl($host, $puerto, $ips[0], $cuerpo, $headers, $timeout));
    $r = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($r === false) { return ['status' => 0, 'cuerpo' => $error !== '' ? $error : 'error de red']; }
    return ['status' => $status, 'cuerpo' => mb_substr((string)$r, 0, 500)];
}

/**
 * Pedidos HTTP para un servicio: [['url', 'cuerpo', 'headers'], ...] o null si el esquema no se soporta.
 * $cuerpos = {text, markdown, html}; se manda el del formato del servicio.
 */
function aviso_pedidos(string $url, string $formato, string $titulo, array $cuerpos): ?array {
    $texto = (string)($cuerpos[$formato] ?? $cuerpos['text'] ?? '');
    $json = fn(array $d) => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $cabeceras = ['Content-Type: application/json'];

    if (preg_match('#^(json|jsons)://#i', $url, $m)) {
        $destino = (strtolower($m[1]) === 'jsons' ? 'https' : 'http') . substr($url, strlen($m[1]));
        $p = parse_url($destino);
        if ($p === false || ($p['host'] ?? '') === '') { return null; }
        if (isset($p['user'])) {   // user:clave@host -> autenticación básica
            $cabeceras[] = 'Authorization: Basic ' . base64_encode(rawurldecode($p['user']) . ':' . rawurldecode($p['pass'] ?? ''));
            $destino = preg_replace('#//[^/@]*@#', '//', $destino, 1);
        }
        return [['url' => $destino, 'cuerpo' => $json(['title' => $titulo, 'body' => $texto, 'type' => 'info']), 'headers' => $cabeceras]];
    }

    if (preg_match('#^tgram://([^/?\#]+)/([^?\#]+)#i', $url, $m)) {
        $token = preg_replace('/^bot/i', '', $m[1]);
        $chats = array_values(array_filter(explode('/', $m[2]), fn($c) => $c !== ''));
        if ($chats === []) { return null; }
        [$mensaje, $modo] = match ($formato) {
            'html' => ['<b>' . htmlspecialchars($titulo, ENT_NOQUOTES) . "</b>\n$texto", 'HTML'],
            'markdown' => ["*$titulo*\n$texto", 'Markdown'],
            default => ["$titulo\n$texto", null],
        };
        $pedidos = [];
        foreach ($chats as $chat) {
            $d = ['chat_id' => rawurldecode($chat), 'text' => $mensaje];
            if ($modo !== null) { $d['parse_mode'] = $modo; }
            $pedidos[] = ['url' => 'https://api.telegram.org/bot' . $token . '/sendMessage', 'cuerpo' => $json($d), 'headers' => $cabeceras];
        }
        return $pedidos;
    }
    return null;
}

/** Manda una fila reclamada de servicio_envio y registra el resultado. Devuelve true si salió. */
function enviar_aviso(array $fila): bool {
    $cuerpos = json_decode((string)$fila['cuerpos'], true);
    $pedidos = aviso_pedidos((string)$fila['url'], (string)$fila['formato'], (string)$fila['titulo'], is_array($cuerpos) ? $cuerpos : []);
    if ($pedidos === null) {
        cola_falla('servicio_envio', $fila, 'esquema no soportado', false);
        return false;
    }
    foreach ($pedidos as $pedido) {
        $r = aviso_http($pedido['url'], $pedido['cuerpo'], $pedido['headers']);
        $status = (int)$r['status'];
        if ($status >= 200 && $status < 300) { continue; }
        // Red caída, 5xx y 429 se reintentan; el resto de los 4xx (URL mala, token inválido) no.
        $reintentable = $status === 0 || $status >= 500 || $status === 429;
        cola_falla('servicio_envio', $fila, "HTTP $status: " . (string)$r['cuerpo'], $reintentable);
        return false;
    }
    cola_ok('servicio_envio', $fila['id']);
    return true;
}

/** Manda hasta $max avisos pendientes cuyo `proximo` ya llegó. Devuelve cuántos salieron. Lo llama el cron.
 * $limite = microtime(true) desde el cual no se arranca otro envío (lo pone el cron para no pasarse del minuto). */
function enviar_avisos_pendientes(int $max = 50, ?float $limite = null): int {
    $ids = q("SELECT id FROM servicio_envio WHERE estado = 'pendiente' AND proximo <= UTC_TIMESTAMP(3) ORDER BY id LIMIT " . max(1, $max))
        ->fetchAll(PDO::FETCH_COLUMN);
    $enviados = 0;
    foreach ($ids as $id) {
        if ($limite !== null && microtime(true) >= $limite) { break; }   // plazo del cron: no se arranca otro envío
        if (!cola_reclamar('servicio_envio', $id)) { continue; }
        $fila = null;
        try {
            $fila = q1('SELECT * FROM servicio_envio WHERE id = ?', [$id]);
            if ($fila !== null && enviar_aviso($fila)) { $enviados++; }
        } catch (Throwable $e) {
            error_log("enviar_avisos_pendientes($id): " . $e->getMessage());
            cola_falla('servicio_envio', $fila ?? ['id' => $id, 'intentos' => 0], $e->getMessage(), true);
        }
    }
    return $enviados;
}
