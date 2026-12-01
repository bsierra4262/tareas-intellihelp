<?php
declare(strict_types=1);

// ============================================================
//  Cliente IMAP mínimo por sockets para el correo a tablero (Plan 3, Task 26).
//
//  Portado del CRM (CMR/app/web/app/imap.php) con prefijo `ximap_` para no chocar con la extensión `imap` de PHP.
//  ¿Por qué sockets y no la extensión? c-client no manda SNI: Gmail contesta con un certificado de descarte y la única
//  salida sería /novalidate-cert (sin verificar el certificado). Acá se habla IMAPS (TLS desde el primer byte, 993)
//  con SNI y verificación completa.
//
//  La casilla es la MISMA que usa ITHOS (ithos@intellihelp.tech). Por eso este cliente es de sólo lectura a propósito:
//    · abre INBOX con EXAMINE (sólo lectura: el servidor no deja cambiar flags) y lee siempre con BODY.PEEK;
//    · no tiene ningún método que mande STORE, COPY, MOVE, EXPUNGE ni SELECT: no puede marcar, mover ni borrar nada;
//    · busca por destinatario (la dirección +t<token> exacta), así ni siquiera ve los mensajes de ITHOS.
//  Lo procesado se recuerda en la base (x_correo_procesado y x_cursor), no en la casilla.
// ============================================================

/** Lo máximo que se lee del socket para UNA respuesta: un servidor que manda sin parar no llena la memoria. */
const XIMAP_TOPE_ABSOLUTO = 67108864;
/** Tope de las cabeceras de un mensaje. */
const XIMAP_BYTES_CABECERAS = 262144;
/** Partes MIME que se recorren por mensaje (contando las anidadas): un correo con miles de partes no traba el cron. */
const XIMAP_MAX_PARTES = 100;

/** La casilla de donde sale el correo a tablero. La implementa XimapSocket; los tests, un doble. */
interface XimapBuzon {
    /** UIDVALIDITY de INBOX: si cambia, los UID guardados ya no sirven. */
    public function uidvalidity(): int;
    /** UIDs (ascendentes, >= $desdeUid) de los mensajes de INBOX dirigidos a $direccion; $desde = 'd-M-Y' (SINCE) o null. */
    public function buscar(string $direccion, int $desdeUid, ?string $desde): array;
    /**
     * Cabeceras crudas y tamaño (RFC822.SIZE) del mensaje, sin bajar el cuerpo: {cabeceras, tamano, ilegible}.
     * ilegible = true si el servidor dijo NO/BAD o las cabeceras pasan de XIMAP_BYTES_CABECERAS (la conexión sigue
     * sirviendo); tira RuntimeException("IMAP: …") sólo si la conexión quedó inservible.
     */
    public function cabeceras(int $uid): array;
    /** El mensaje entero, o null si pasa de $maxBytes o no se pudo leer entero. */
    public function mensaje(int $uid, int $maxBytes): ?string;
    public function cerrar(): void;
}

/** Sesión IMAP real sobre un socket ya abierto (TLS en producción; un stream de prueba en los tests). */
final class XimapSocket implements XimapBuzon {
    /** @var resource */
    private $fp;
    private bool $gmail;
    private int $validez;

    /**
     * Lee el saludo, entra con LOGIN y abre INBOX con EXAMINE (sólo lectura). Tira RuntimeException si algo falla
     * (sin la clave en el mensaje).
     * @param resource $fp
     */
    public function __construct($fp, string $usuario, string $clave) {
        $this->fp = $fp;
        $saludo = fgets($fp, 2048);
        if (!is_string($saludo) || !str_starts_with(ltrim($saludo), '* OK')) {
            $this->cerrar();
            throw new RuntimeException('IMAP: el servidor no saludó como se esperaba');
        }
        $r = ximap_cmd($fp, 'LOGIN ' . ximap_cita($usuario) . ' ' . ximap_cita($clave));
        if (!$r['ok']) {
            $this->cerrar();
            throw new RuntimeException('IMAP: no se pudo iniciar sesión (' . mb_substr($r['texto'], 0, 200) . ')');
        }
        $c = ximap_cmd($fp, 'CAPABILITY');
        $this->gmail = $c['ok'] && str_contains(strtoupper($c['crudo']), 'X-GM-EXT-1');
        $e = ximap_cmd($fp, 'EXAMINE "INBOX"');
        if (!$e['ok']) {
            $this->cerrar();
            throw new RuntimeException('IMAP: no se pudo abrir INBOX (' . mb_substr($e['texto'], 0, 200) . ')');
        }
        $this->validez = preg_match('/\[UIDVALIDITY (\d+)\]/i', $e['crudo'], $m) ? (int)$m[1] : 0;
    }

    public function uidvalidity(): int { return $this->validez; }

    public function buscar(string $direccion, int $desdeUid, ?string $desde): array {
        if (!preg_match('/^[a-z0-9.+_-]+@[a-z0-9.-]+$/i', $direccion)) {
            throw new InvalidArgumentException('IMAP: dirección inválida para buscar');
        }
        $desdeUid = max(1, $desdeUid);
        $a = ximap_cita($direccion);
        // Gmail: además del To/Cc, la dirección por la que llegó (cubre la copia oculta).
        $quien = $this->gmail ? "OR OR TO $a CC $a X-GM-RAW " . ximap_cita('deliveredto:' . $direccion) : "OR TO $a CC $a";
        $cmd = "UID SEARCH UID $desdeUid:* " . ($desde !== null ? 'SINCE ' . $desde . ' ' : '') . $quien;
        $r = ximap_cmd($this->fp, $cmd, 1048576);
        if (!$r['ok']) { throw new RuntimeException('IMAP: falló la búsqueda (' . mb_substr($r['texto'], 0, 200) . ')'); }
        $uids = [];
        foreach ($r['lineas'] as $l) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $l, $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $n) {
                    // "n:*" devuelve el último aunque sea menor que n: se filtra acá.
                    if (ctype_digit($n) && (int)$n >= $desdeUid) { $uids[(int)$n] = true; }
                }
            }
        }
        $uids = array_keys($uids);
        sort($uids);
        return $uids;
    }

    public function cabeceras(int $uid): array {
        $r = ximap_cmd($this->fp, "UID FETCH $uid (RFC822.SIZE BODY.PEEK[HEADER])", XIMAP_BYTES_CABECERAS);
        if ($r['sucio']) { throw new RuntimeException('IMAP: no se pudieron leer las cabeceras'); }
        $ilegible = !$r['ok'] || $r['truncado'];
        return ['cabeceras' => $ilegible ? '' : $r['literal'], 'ilegible' => $ilegible,
                'tamano' => preg_match('/RFC822\.SIZE (\d+)/i', $r['crudo'], $m) ? (int)$m[1] : 0];
    }

    public function mensaje(int $uid, int $maxBytes): ?string {
        $t = ximap_cmd($this->fp, "UID FETCH $uid (RFC822.SIZE)");
        if (!$t['ok']) { throw new RuntimeException('IMAP: no se pudo leer el tamaño'); }
        if (!preg_match('/RFC822\.SIZE (\d+)/i', $t['crudo'], $m) || (int)$m[1] > $maxBytes) { return null; }
        $r = ximap_cmd($this->fp, "UID FETCH $uid (BODY.PEEK[])", $maxBytes + 65536);
        if (!$r['ok']) { throw new RuntimeException('IMAP: no se pudo leer el mensaje'); }
        return $r['truncado'] || $r['literal'] === '' ? null : $r['literal'];
    }

    public function cerrar(): void {
        if (is_resource($this->fp)) {
            @ximap_cmd($this->fp, 'LOGOUT');
            @fclose($this->fp);
        }
    }
}

/**
 * Abre la casilla de la config `imap` ({host, port, usuario, clave}): TLS con SNI y verificación del certificado.
 * Tira RuntimeException si no puede.
 */
function ximap_abrir(array $cfg): XimapSocket {
    $host = (string)(($cfg['host'] ?? '') ?: 'imap.gmail.com');
    $port = (int)(($cfg['port'] ?? '') ?: 993);
    $usuario = (string)($cfg['usuario'] ?? '');
    $clave = (string)($cfg['clave'] ?? '');
    if ($usuario === '' || $clave === '') { throw new RuntimeException('IMAP: falta usuario o clave en la config'); }
    $ctx = stream_context_create(['ssl' => [
        'peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
    ]]);
    // En texto plano y después a TLS a mano: así el contexto con SNI se aplica bien.
    $fp = @stream_socket_client("tcp://$host:$port", $en, $es, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { throw new RuntimeException("IMAP: no se pudo conectar a $host:$port ($es)"); }
    stream_set_timeout($fp, 30);
    // Sólo TLS 1.2 o 1.3.
    if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
        fclose($fp);
        throw new RuntimeException("IMAP: no se pudo establecer TLS con $host");
    }
    return new XimapSocket($fp, $usuario, $clave);
}

/** Entrecomilla un valor para IMAP (sin saltos de línea ni controles: esos se quitan). */
function ximap_cita(string $v): string {
    $v = preg_replace('/[\x00-\x1f\x7f]/', '', $v) ?? '';
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
}

/**
 * Manda un comando y lee la respuesta entera (líneas y literales {n}) hasta la línea con su etiqueta.
 * Lo que pasa de $limiteBytes se lee y se descarta (truncado=true) para no desfasar la conexión; pasado
 * XIMAP_TOPE_ABSOLUTO se abandona (sucio=true). Cada literal se guarda una sola vez (en `literales`): `crudo` y
 * `lineas` sólo tienen las líneas de protocolo (con la marca {n}), no otra copia del mensaje.
 * @param resource $fp
 * @return array{ok:bool, texto:string, lineas:array<int,string>, crudo:string, literal:string, literales:array<int,string>, truncado:bool, sucio:bool}
 */
function ximap_cmd($fp, string $comando, int $limiteBytes = 8388608): array {
    static $n = 0;
    $tag = sprintf('x%04d', ++$n);
    fwrite($fp, $tag . ' ' . $comando . "\r\n");

    $lineas = [];
    $literales = [];
    $crudo = '';
    $ok = false;
    $texto = '';
    $leidos = 0;
    $guardados = 0;
    $truncado = false;
    $sucio = true;

    while (true) {
        $linea = fgets($fp, 8192);
        if ($linea === false || $linea === '') { break; }
        $leidos += strlen($linea);
        if ($leidos > XIMAP_TOPE_ABSOLUTO) { break; }
        if ($guardados < $limiteBytes) { $crudo .= $linea; $guardados += strlen($linea); }
        else { $truncado = true; }

        if (preg_match('/\{(\d+)\}\r?\n$/', $linea, $m)) {
            $faltan = (int)$m[1];
            $buf = '';
            while ($faltan > 0) {
                $trozo = fread($fp, min($faltan, 65536));
                if ($trozo === false || $trozo === '') { break 2; }
                $faltan -= strlen($trozo);
                $leidos += strlen($trozo);
                if ($leidos > XIMAP_TOPE_ABSOLUTO) { break 2; }
                $lugar = $limiteBytes - $guardados - strlen($buf);
                if ($lugar > 0) { $buf .= strlen($trozo) <= $lugar ? $trozo : substr($trozo, 0, $lugar); }
                if (strlen($trozo) > max(0, $lugar)) { $truncado = true; }
            }
            $guardados += strlen($buf);
            $literales[] = $buf;
            $lineas[] = rtrim($linea, "\r\n");
            continue;
        }
        $lineas[] = rtrim($linea, "\r\n");
        if (str_starts_with($linea, $tag . ' ')) {
            $resto = trim(substr($linea, strlen($tag) + 1));
            $ok = str_starts_with($resto, 'OK');
            $texto = $resto;
            $sucio = false;
            break;
        }
    }
    return ['ok' => $ok && !$sucio, 'texto' => $texto, 'lineas' => $lineas, 'crudo' => $crudo,
            'literal' => $literales[0] ?? '', 'literales' => $literales, 'truncado' => $truncado, 'sucio' => $sucio];
}

// ------------------------------------------------------------
//  Cabeceras y MIME
// ------------------------------------------------------------

/**
 * Decodifica un encabezado MIME (RFC 2047, B y Q) a UTF-8. El espacio entre palabras codificadas seguidas no es texto,
 * y los bytes de palabras seguidas con el mismo juego se juntan antes de convertir (Outlook parte letras de dos bytes).
 */
function ximap_texto(?string $s): string {
    $s = trim((string)$s);
    if ($s === '') { return ''; }
    $palabra = '=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=';
    $s = preg_replace('/(' . $palabra . ')\s+(?=' . $palabra . ')/', '$1', $s) ?? $s;
    $trozos = preg_split('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($trozos === false) { return ximap_a_utf8($s, 'UTF-8'); }
    $out = '';
    $juegoPend = null;
    $bytesPend = '';
    $volcar = static function () use (&$out, &$juegoPend, &$bytesPend): void {
        if ($juegoPend !== null) { $out .= ximap_a_utf8($bytesPend, $juegoPend); }
        $juegoPend = null;
        $bytesPend = '';
    };
    for ($i = 0, $n = count($trozos); $i < $n; $i += 4) {
        $texto = $trozos[$i];
        if ($texto !== '') { $volcar(); $out .= ximap_a_utf8($texto, 'UTF-8'); }
        if (!isset($trozos[$i + 3])) { break; }
        $juego = strtoupper((string)preg_replace('/\*.*$/', '', $trozos[$i + 1]));
        $datos = $trozos[$i + 3];
        $bytes = strtoupper($trozos[$i + 2]) === 'B'
            ? (string)base64_decode($datos, false)
            : quoted_printable_decode(str_replace('_', ' ', $datos));
        if ($juegoPend !== null && $juegoPend !== $juego) { $volcar(); }
        $juegoPend = $juego;
        $bytesPend .= $bytes;
    }
    $volcar();
    return trim($out);
}

/** Texto a UTF-8 desde el juego declarado. Nunca tira (un juego desconocido cae a UTF-8 válido o Windows-1252). */
function ximap_a_utf8(string $texto, string $juego): string {
    if ($texto === '') { return ''; }
    $juego = strtoupper(trim($juego, " \t\"'"));
    $alias = [
        'UTF8' => 'UTF-8', 'LATIN1' => 'ISO-8859-1', 'ASCII' => 'US-ASCII', 'ANSI_X3.4-1968' => 'US-ASCII',
        'ISO-8859-8-I' => 'ISO-8859-8', 'ISO-8859-6-I' => 'ISO-8859-6',
        'KS_C_5601-1987' => 'UHC', 'GB2312' => 'CP936', 'GBK' => 'CP936', 'X-GBK' => 'CP936',
        'X-SJIS' => 'SJIS', 'SHIFT-JIS' => 'SJIS', 'WINDOWS-1252' => 'Windows-1252', 'CP-1252' => 'Windows-1252',
        'UNKNOWN-8BIT' => '', 'X-UNKNOWN' => '', 'X-USER-DEFINED' => '', 'DEFAULT' => '', 'UNKNOWN' => '',
    ];
    $juego = $alias[$juego] ?? $juego;
    if ($juego !== '' && $juego !== 'UTF-8' && $juego !== 'US-ASCII') {
        try {
            $conv = mb_convert_encoding($texto, 'UTF-8', $juego);
            if (is_string($conv) && mb_check_encoding($conv, 'UTF-8')) { return $conv; }
        } catch (ValueError) {
            // juego desconocido para mbstring: se prueba con iconv
        }
        if (function_exists('iconv')) {
            $conv = @iconv($juego, 'UTF-8//IGNORE', $texto);
            if (is_string($conv) && $conv !== '' && mb_check_encoding($conv, 'UTF-8')) { return $conv; }
        }
    }
    if (mb_check_encoding($texto, 'UTF-8')) { return $texto; }
    return (string)mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
}

/** El PRIMER encabezado $nombre (el de más arriba), con las continuaciones plegadas unidas; '' si no está. */
function ximap_cabecera(string $cabeceras, string $nombre): string {
    if (preg_match('/^' . preg_quote($nombre, '/') . ':[ \t]*(.*(?:\r?\n[ \t].*)*)/mi', $cabeceras, $m)) {
        return trim(preg_replace('/\r?\n[ \t]+/', ' ', $m[1]) ?? $m[1]);
    }
    return '';
}

/** Las cabeceras en orden, de arriba hacia abajo, con las continuaciones unidas: list<[nombre en minúsculas, valor]>. */
function ximap_cabeceras_lista(string $cabeceras): array {
    $out = [];
    foreach (preg_split('/\r?\n/', $cabeceras) ?: [] as $l) {
        if ($l === '') { continue; }
        if (($l[0] === ' ' || $l[0] === "\t") && $out !== []) { $out[count($out) - 1][1] .= ' ' . trim($l); continue; }
        $dos = strpos($l, ':');
        if ($dos === false || $dos === 0) { continue; }
        $out[] = [strtolower(rtrim(substr($l, 0, $dos))), trim(substr($l, $dos + 1))];
    }
    return $out;
}

/** Todas las direcciones de un encabezado de direcciones (To, Cc, Delivered-To), en minúsculas y sin repetir. */
function ximap_direcciones(string $cabecera): array {
    preg_match_all('/[a-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+/i', ximap_texto($cabecera), $m);
    return array_values(array_unique(array_map('strtolower', $m[0])));
}

/** La dirección de un encabezado tipo `Nombre <x@y.com>` (la de <…>, o la primera que aparezca), en minúsculas; ''. */
function ximap_direccion(string $cabecera): string {
    if (preg_match('/<([^<>@\s]+@[^<>\s]+)>/', $cabecera, $m)) { return strtolower(trim($m[1])); }
    return ximap_direcciones($cabecera)[0] ?? '';
}

/** Deshace base64 o quoted-printable (7bit, 8bit y binary pasan tal cual). */
function ximap_mime_decodificar(string $cuerpo, string $codificacion): string {
    return match (strtolower(trim($codificacion))) {
        'base64' => (string)base64_decode(preg_replace('/\s+/', '', $cuerpo) ?? '', false),
        'quoted-printable' => quoted_printable_decode($cuerpo),
        default => $cuerpo,
    };
}

/** Un parámetro de un encabezado MIME (boundary, charset, name, filename…), respetando mayúsculas del valor; ''. */
function ximap_mime_parametro(string $cabecera, string $nombre): string {
    if (preg_match('/(?:^|;)\s*' . preg_quote($nombre, '/') . '\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]+))/i', $cabecera, $m)) {
        return ($m[1] ?? '') !== '' ? (string)preg_replace('/\\\\(.)/s', '$1', $m[1]) : (string)($m[2] ?? '');
    }
    return '';
}

/** Separa cabeceras y cuerpo en la primera línea en blanco. */
function ximap_mime_separar(string $crudo): array {
    if (preg_match('/^\r?\n/', $crudo)) { return ['', (string)preg_replace('/^\r?\n/', '', $crudo)]; }
    $corte = preg_split("/\r?\n\r?\n/", $crudo, 2) ?: [$crudo];
    return [$corte[0], $corte[1] ?? ''];
}

/**
 * Recorre las partes de un correo (también anidadas, hasta 7 niveles) y devuelve el primer text/plain, el primer
 * text/html y los adjuntos: toda parte que no es texto para leer (Content-Disposition attachment, o con nombre de
 * archivo, o de otro tipo que text/*). A lo sumo XIMAP_MAX_PARTES partes en total. Los adjuntos que pasan de $maxAdjuntos se descartan; los de más de $maxBytes se
 * anotan con datos null (para que quien llama sepa que hubo uno y lo saltee).
 * @return array{texto:string, html:string, adjuntos:list<array{nombre:string, tipo:string, datos:?string}>}
 */
function ximap_mime_partes(string $crudo, int $maxAdjuntos = 10, int $maxBytes = PHP_INT_MAX): array {
    $partes = 0;
    return ximap_mime_recorrer($crudo, $maxAdjuntos, $maxBytes, 0, $partes);
}

/** Recorrido de ximap_mime_partes; $partes cuenta las partes de todo el mensaje (tope XIMAP_MAX_PARTES). */
function ximap_mime_recorrer(string $crudo, int $maxAdjuntos, int $maxBytes, int $profundidad, int &$partes): array {
    $out = ['texto' => '', 'html' => '', 'adjuntos' => []];
    if ($profundidad > 6 || ++$partes > XIMAP_MAX_PARTES) { return $out; }
    [$cab, $cuerpo] = ximap_mime_separar($crudo);
    $tipoCrudo = ximap_cabecera($cab, 'Content-Type');
    $tipo = strtolower(trim(explode(';', $tipoCrudo, 2)[0])) ?: 'text/plain';
    $codif = ximap_cabecera($cab, 'Content-Transfer-Encoding');

    $limite = str_starts_with($tipo, 'multipart/') ? ximap_mime_parametro($tipoCrudo, 'boundary') : '';
    if ($limite !== '') {
        $trozos = explode("\n--" . $limite, "\n" . $cuerpo);
        array_shift($trozos);   // el preámbulo
        foreach ($trozos as $t) {
            if (str_starts_with($t, '--')) { break; }
            $t = (string)preg_replace('/^[ \t]*\r?\n/', '', $t, 1);
            if (str_ends_with($t, "\r")) { $t = substr($t, 0, -1); }
            if ($partes >= XIMAP_MAX_PARTES) { break; }
            $p = ximap_mime_recorrer($t, $maxAdjuntos - count($out['adjuntos']), $maxBytes, $profundidad + 1, $partes);
            if ($out['texto'] === '' && $p['texto'] !== '') { $out['texto'] = $p['texto']; }
            if ($out['html'] === '' && $p['html'] !== '') { $out['html'] = $p['html']; }
            foreach ($p['adjuntos'] as $a) {
                if (count($out['adjuntos']) < $maxAdjuntos) { $out['adjuntos'][] = $a; }
            }
        }
        return $out;
    }

    $disposicion = ximap_cabecera($cab, 'Content-Disposition');
    $nombre = ximap_texto(ximap_mime_parametro($disposicion, 'filename') ?: ximap_mime_parametro($tipoCrudo, 'name'));
    $esAdjunto = stripos(ltrim($disposicion), 'attachment') === 0 || $nombre !== ''
        || !(str_starts_with($tipo, 'text/plain') || str_starts_with($tipo, 'text/html'));
    if ($esAdjunto) {
        if ($maxAdjuntos <= 0 || $tipo === 'message/delivery-status') { return $out; }
        $datos = ximap_mime_decodificar($cuerpo, $codif);
        $out['adjuntos'][] = [
            'nombre' => $nombre !== '' ? $nombre : 'adjunto',
            'tipo' => $tipo,
            'datos' => strlen($datos) > $maxBytes ? null : $datos,
        ];
        return $out;
    }
    $texto = ximap_a_utf8(ximap_mime_decodificar($cuerpo, $codif), ximap_mime_parametro($tipoCrudo, 'charset') ?: 'UTF-8');
    if (str_starts_with($tipo, 'text/html')) { $out['html'] = $texto; }
    else { $out['texto'] = $texto; }
    return $out;
}

/**
 * Corta la parte citada de una respuesta (texto plano): separadores de Outlook/Thunderbird/reenvíos, la primera línea
 * con ">" y la atribución de arriba ("El lun… escribió:", que Gmail parte en varias líneas). Si arriba no queda nada,
 * el mensaje ES la cita y se devuelve entero.
 * @return array{limpio:string, citado:string}
 */
function ximap_partir_cita(string $texto): array {
    $lineas = preg_split("/\r?\n/", $texto) ?: [];
    $corte = null;
    foreach ($lineas as $i => $l) {
        $t = trim($l);
        if (preg_match('/^-{2,}\s*(Mensaje original|Original Message|Forwarded message|Mensaje reenviado)/iu', $t)
            || preg_match('/^_{10,}$/', $t)) {
            $corte = $i;
            break;
        }
        if (str_starts_with($t, '>')) {
            $corte = $i;
            $bloque = '';
            for ($j = $i - 1; $j >= max(0, $i - 5); $j--) {
                $prev = trim($lineas[$j]);
                if ($prev === '') { continue; }
                $bloque = $prev . ' ' . $bloque;
                if (preg_match('/^(El|On|De|From)\b/u', $prev)) {
                    if (preg_match('/(escribi[óo]|wrote|sent):?\s*$/iu', trim($bloque))) { $corte = $j; }
                    break;
                }
            }
            break;
        }
        if (preg_match('/^(El|On)\b.*(escribi[óo]|wrote):?\s*$/iu', $t)) { $corte = $i; break; }
    }
    if ($corte === null) { return ['limpio' => trim($texto), 'citado' => '']; }
    $limpio = rtrim(implode("\n", array_slice($lineas, 0, $corte)));
    $citado = trim(implode("\n", array_slice($lineas, $corte)));
    if (trim($limpio) === '') { return ['limpio' => trim($texto), 'citado' => '']; }
    return ['limpio' => trim($limpio), 'citado' => $citado];
}
