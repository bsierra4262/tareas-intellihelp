<?php
declare(strict_types=1);

// ============================================================
//  Cliente SMTP propio (sin PHPMailer: es LGPL). Habla con el SMTP de Google:
//  conexión -> EHLO -> STARTTLS (con verificación del certificado) -> EHLO -> AUTH LOGIN
//  -> MAIL FROM / RCPT TO / DATA -> QUIT. Cada respuesta se verifica por su código.
//  Un error nunca lleva la clave. Ninguna cabecera se arma con texto del usuario sin pasar
//  por smtp_limpiar_cabecera() / smtp_direccion() o por la codificación =?UTF-8?B?...?= (no hay inyección de cabeceras).
// ============================================================

/** Segundos de espera de cada lectura del servidor. */
const SMTP_TIMEOUT = 20;

/** Conexión real: un socket TCP al que se le puede subir TLS. Las pruebas la reemplazan por un objeto con los mismos 3 métodos. */
final class SmtpSocket {
    /** @var resource */
    private $fp;

    public function __construct(string $host, int $puerto) {
        $contexto = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $fp = @stream_socket_client("tcp://$host:$puerto", $errno, $errstr, SMTP_TIMEOUT, STREAM_CLIENT_CONNECT, $contexto);
        if ($fp === false) { throw new RuntimeException("SMTP: no se pudo conectar a $host:$puerto ($errstr)"); }
        stream_set_timeout($fp, SMTP_TIMEOUT);
        $this->fp = $fp;
    }

    /** Una línea del servidor (con su fin de línea), o null si se cerró o venció el tiempo. */
    public function leer_linea(): ?string {
        $l = fgets($this->fp, 4096);
        return $l === false ? null : $l;
    }

    public function escribir(string $datos): void {
        $total = strlen($datos);
        for ($i = 0; $i < $total;) {
            $n = @fwrite($this->fp, substr($datos, $i));
            if ($n === false || $n === 0) { throw new RuntimeException('SMTP: se cortó la conexión al escribir'); }
            $i += $n;
        }
    }

    /** Sube la conexión a TLS 1.2 o 1.3 verificando el certificado. */
    public function cifrar(): bool {
        $metodo = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        return @stream_socket_enable_crypto($this->fp, true, $metodo) === true;
    }

    public function __destruct() { if (is_resource($this->fp)) { @fclose($this->fp); } }
}

/** Saca CR, LF y NUL de un texto que va en una cabecera. */
function smtp_limpiar_cabecera(string $s): string {
    return trim(str_replace(["\r", "\n", "\0"], ' ', $s));
}

/** Dirección válida para MAIL FROM / RCPT TO / cabeceras: sin espacios, <>, comillas ni saltos de línea. Tira InvalidArgumentException si no. */
function smtp_direccion(string $d): string {
    if (!preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/D', $d) || strlen($d) > 254) {
        throw new InvalidArgumentException('SMTP: dirección de correo inválida');
    }
    return $d;
}

/** Texto como palabras codificadas =?UTF-8?B?...?= de hasta 75 caracteres, plegadas con CRLF + espacio (RFC 2047). */
function smtp_texto_cabecera(string $s): string {
    $s = smtp_limpiar_cabecera($s);
    if ($s === '') { return ''; }
    $palabras = [];
    $actual = '';
    foreach (mb_str_split($s, 1, 'UTF-8') as $c) {
        if (strlen($actual . $c) > 42) { $palabras[] = $actual; $actual = ''; }   // 42 bytes -> 56 de base64 + 12 del envoltorio: con "Subject: " no pasa de 78
        $actual .= $c;
    }
    $palabras[] = $actual;
    return implode("\r\n ", array_map(fn($p) => '=?UTF-8?B?' . base64_encode($p) . '?=', $palabras));
}

/** Duplica el punto al inicio de cada línea (transparencia de DATA, RFC 5321 4.5.2). Espera CRLF. */
function smtp_puntos_dobles(string $mensaje): string {
    return preg_replace('/^\./m', '..', $mensaje) ?? $mensaje;
}

/** Mensaje MIME multipart/alternative (texto y HTML, UTF-8, base64), con CRLF. Las direcciones ya vienen validadas. */
function smtp_mensaje(string $de, string $nombreDe, string $para, string $asunto, string $html, string $texto): string {
    $dominio = substr($de, (int)strrpos($de, '@') + 1);
    $limite = '=_' . bin2hex(random_bytes(12));
    $cab = [
        'From: ' . ($nombreDe !== '' ? smtp_texto_cabecera($nombreDe) . " <$de>" : $de),
        "To: <$para>",
        'Subject: ' . smtp_texto_cabecera($asunto),
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'Message-ID: <' . bin2hex(random_bytes(16)) . "@$dominio>",
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$limite\"",
    ];
    $parte = fn(string $tipo, string $cuerpo) => "--$limite\r\nContent-Type: $tipo; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($cuerpo), 76, "\r\n");
    return implode("\r\n", $cab) . "\r\n\r\n" . $parte('text/plain', $texto) . $parte('text/html', $html) . "--$limite--\r\n";
}

/** Lee una respuesta completa (puede tener varias líneas "250-..."). Devuelve [código, líneas]. */
function smtp_respuesta(object $con): array {
    $lineas = [];
    while (true) {
        $l = $con->leer_linea();
        if ($l === null) { throw new RuntimeException('SMTP: el servidor cerró la conexión o no contestó', 0); }
        $l = rtrim($l, "\r\n");
        $lineas[] = $l;
        if (preg_match('/^(\d{3})(?: |$)/', $l, $m)) { return [(int)$m[1], $lineas]; }
        if (!preg_match('/^\d{3}-/', $l)) { throw new RuntimeException('SMTP: respuesta ilegible del servidor', 0); }
    }
}

/**
 * Manda un comando (o nada si $comando es null) y exige que la respuesta tenga uno de los códigos $esperados.
 * El error lleva el código SMTP como code() y la línea del servidor, sin $secreto.
 */
function smtp_paso(object $con, ?string $comando, array $esperados, string $secreto = ''): array {
    if ($comando !== null) { $con->escribir($comando . "\r\n"); }
    [$codigo, $lineas] = smtp_respuesta($con);
    if (!in_array($codigo, $esperados, true)) {
        $linea = end($lineas);
        if ($secreto !== '') { $linea = str_replace([$secreto, base64_encode($secreto)], '***', $linea); }
        throw new RuntimeException('SMTP: ' . mb_substr($linea, 0, 300), $codigo);
    }
    return $lineas;
}

/**
 * Manda un correo por SMTP con STARTTLS y AUTH LOGIN. $cfg = config correo (host, puerto, usuario, remitente,
 * nombre_remitente, clave_app, solo_a). $conexion(host, puerto) devuelve el objeto de conexión: las pruebas pasan un
 * servidor falso; si es null se usa $GLOBALS['_smtp_conexion'] (pruebas) o el socket real.
 * Tira RuntimeException (code = código SMTP, 0 si fue de red) o InvalidArgumentException (dirección inválida).
 */
function smtp_enviar(array $cfg, string $para, string $asunto, string $html, string $texto, ?callable $conexion = null): void {
    // correo.solo_a (instalaciones de prueba): todo va a esa dirección, con el destinatario real en el asunto. Vive acá,
    // por donde pasa todo envío (cola, --probar-correo), para que ningún llamador lo saltee.
    $soloA = trim((string)($cfg['solo_a'] ?? ''));
    if ($soloA !== '') {
        $asunto = '[para: ' . smtp_limpiar_cabecera($para) . '] ' . $asunto;
        $para = $soloA;
    }
    $host = (string)($cfg['host'] ?? '') ?: 'smtp.gmail.com';
    $puerto = (int)($cfg['puerto'] ?? 0) ?: 587;
    $de = smtp_direccion((string)($cfg['remitente'] ?? ''));
    $para = smtp_direccion($para);
    $usuario = smtp_limpiar_cabecera((string)($cfg['usuario'] ?? '')) ?: $de;
    $clave = (string)($cfg['clave_app'] ?? '');
    if ($clave === '') { throw new InvalidArgumentException('SMTP: falta la clave de aplicación'); }
    $mensaje = smtp_puntos_dobles(smtp_mensaje($de, (string)($cfg['nombre_remitente'] ?? ''), $para, $asunto, $html, $texto));

    $conexion ??= $GLOBALS['_smtp_conexion'] ?? null;
    $con = $conexion !== null ? $conexion($host, $puerto) : new SmtpSocket($host, $puerto);
    $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', substr($de, (int)strrpos($de, '@') + 1)) ?: 'localhost');

    smtp_paso($con, null, [220]);
    $caps = smtp_paso($con, $ehlo, [250]);
    if (!preg_grep('/STARTTLS/i', $caps)) { throw new RuntimeException('SMTP: el servidor no ofrece STARTTLS', 0); }
    smtp_paso($con, 'STARTTLS', [220]);
    if (!$con->cifrar()) { throw new RuntimeException('SMTP: no se pudo establecer TLS con certificado válido', 0); }
    smtp_paso($con, $ehlo, [250]);
    smtp_paso($con, 'AUTH LOGIN', [334]);
    smtp_paso($con, base64_encode($usuario), [334], $clave);
    smtp_paso($con, base64_encode($clave), [235], $clave);
    smtp_paso($con, "MAIL FROM:<$de>", [250]);
    smtp_paso($con, "RCPT TO:<$para>", [250, 251]);
    smtp_paso($con, 'DATA', [354]);
    smtp_paso($con, $mensaje . '.', [250]);   // el mensaje termina en CRLF: con "." + CRLF queda el terminador CRLF.CRLF
    try { smtp_paso($con, 'QUIT', [221]); } catch (RuntimeException) { /* el mensaje ya se aceptó */ }
}
