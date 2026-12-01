<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../archivos.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/imap.php';
require_once __DIR__ . '/interna.php';
require_once __DIR__ . '/comun.php';   // x_cursor_leer / x_cursor_poner
require_once __DIR__ . '/automatizacion/acciones.php';   // x_posicion_en_lista

// ============================================================
//  Correo a tablero (Plan 3, Task 26): un correo a <casilla>+t<token>@<dominio> crea una tarjeta en el tablero
//  de ese token, como el remitente, si el remitente es editor del tablero y el correo viene autenticado.
//  Un correo a las direcciones de dos tableros crea una tarjeta en cada uno.
//
//  APAGADO por defecto (config imap.activo = false): la casilla es la de ITHOS. Con imap.activo = true, el cron
//  (tarea correo_tablero) lee INBOX en sólo lectura, busca sólo los mensajes dirigidos a las direcciones +t<token>
//  de los tableros que lo tienen activado, y nunca marca, mueve ni borra nada (ver x/imap.php). Lo procesado se
//  recuerda en x_correo_procesado (token + Message-ID) y el último UID en x_cursor.
//
//  Seguridad (ruling P21 y revisión de la Task 26):
//    · Remitente: exactamente un From con exactamente una casilla; se quitan las comillas y los comentarios y se toma
//      el addr-spec real (el del <…>, que tiene que ser el último). "<victima>" <atacante> da atacante.
//    · Autenticación: sólo vale lo que escribió Google. Las cabeceras que agrega Gmail al recibir están ARRIBA de su
//      "Received: … by mx.google.com" (ARC-Seal d=google.com y ARC-Authentication-Results de mx.google.com, con el
//      mismo i=), y justo debajo, sin otro Received en el medio, su Authentication-Results. Todo lo que está más
//      abajo lo escribió el remitente. Las dos (ARC-AR y AR) tienen que decir dmarc=pass para el dominio del From
//      (o, si no hay dmarc, spf=pass y dkim=pass alineados); dmarc distinto de pass, dmarc o spf repetidos, o
//      comillas/paréntesis desparejos: se rechaza.
//    · Mensaje venenoso: se leen primero las cabeceras y el tamaño, se hacen todas las comprobaciones, se reclama el
//      mensaje y se avanza el UID ANTES de bajar el cuerpo (a lo sumo una vez); el cuerpo se baja sólo si cabe en
//      correo_max_bytes() y en la memoria que queda.
//  Lo que no pasa se ignora sin contestar (no se rebota spam) y queda anotado con su resultado.
//  El cuerpo se guarda como texto plano: el HTML se convierte a texto y los signos de Markdown se escapan, así una
//  imagen de rastreo, un enlace, una lista o HTML del correo se ven como texto y no se interpretan.
// ============================================================

/** Quién pone la cabecera Authentication-Results en la que se confía (el servidor que recibe, Gmail). */
const CORREO_AUTENTICADOR = 'mx.google.com';
/** Adjuntos por correo (los demás se descartan). Cada uno, además, hasta el límite de subidas de la API. */
const CORREO_MAX_ADJUNTOS = 10;
/** Mensajes por corrida del cron. */
const CORREO_MAX_POR_CORRIDA = 50;
/** La primera vez (o si la casilla se renumera) se mira sólo lo de estos últimos días. */
const CORREO_DIAS_PRIMERA_VEZ = 7;
/** Días que se guardan las filas de x_correo_procesado (las purga cron_purgas). */
const CORREO_DIAS_REGISTRO = 90;
/** Largo máximo de la descripción (caracteres). */
const CORREO_MAX_DESCRIPCION = 100000;
/** Cuántas veces el tamaño del correo hace falta de memoria libre para procesarlo (crudo, partes, base64, temporal). */
const CORREO_FACTOR_MEMORIA = 6;
/** Caracteres que se escapan con "\" para que el texto del correo no se interprete como Markdown ni HTML. */
const CORREO_MARKDOWN_ESPECIALES = '\\`*_[]<>!#|~&';

/** La config `imap` ({activo, host, port, usuario, clave}). */
function correo_cfg(): array {
    return (array)(config_app()['imap'] ?? []);
}

/** ¿Está prendido el correo a tablero en este servidor? (imap.activo = true y una casilla válida) */
function correo_activo(): bool {
    $c = correo_cfg();
    return ($c['activo'] ?? false) === true && (bool)preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+$/i', (string)($c['usuario'] ?? ''));
}

/** Dirección del tablero con ese token: <casilla>+t<token>@<dominio>, o null si el correo a tablero está apagado. */
function correo_direccion(?string $token): ?string {
    if ($token === null || !correo_activo()) { return null; }
    [$local, $dominio] = explode('@', strtolower((string)correo_cfg()['usuario']), 2);
    return $local . '+t' . $token . '@' . $dominio;
}

/** Token nuevo para x_tablero.correo_token (16 hex: lo que va después de "+t"). */
function correo_token_nuevo(): string {
    return bin2hex(random_bytes(8));
}

/** Tamaño máximo de un correo que se baja: el de una subida, en base64 (×1,4), más las cabeceras. */
function correo_max_bytes(): int {
    return (int)(subida_max_bytes() * 1.4) + XIMAP_BYTES_CABECERAS;
}

/** ¿Alcanza la memoria que queda para procesar un correo de $bytes? (sin memory_limit, sí) */
function correo_memoria_alcanza(int $bytes): bool {
    $limite = ini_a_bytes((string)ini_get('memory_limit'));
    return $limite <= 0 || memory_get_usage(true) + $bytes * CORREO_FACTOR_MEMORIA < $limite;
}

// ------------------------------------------------------------
//  Remitente y autenticación
// ------------------------------------------------------------

/**
 * Quita las cadenas entre comillas (quedan como "") y los comentarios entre paréntesis (anidados, con escapes) de una
 * cabecera estructurada. null si hay comillas o paréntesis sin cerrar o un ")" suelto.
 */
function correo_sin_comillas_ni_comentarios(string $v): ?string {
    $out = '';
    $n = strlen($v);
    for ($i = 0; $i < $n; $i++) {
        $c = $v[$i];
        if ($c === '"') {
            for ($i++; $i < $n && $v[$i] !== '"'; $i++) {
                if ($v[$i] === '\\') { $i++; }
            }
            if ($i >= $n) { return null; }
            $out .= '""';
        } elseif ($c === '(') {
            $hondo = 1;
            for ($i++; $i < $n && $hondo > 0; $i++) {
                if ($v[$i] === '\\') { $i++; continue; }
                if ($v[$i] === '(') { $hondo++; } elseif ($v[$i] === ')') { $hondo--; }
            }
            if ($hondo > 0) { return null; }
            $i--;   // el for de afuera vuelve a sumar
            $out .= ' ';
        } elseif ($c === ')') {
            return null;
        } else {
            $out .= $c;
        }
    }
    return $out;
}

/** addr-spec simple (sin comillas), en minúsculas; null si no es una dirección. */
function correo_addr_spec(string $s): ?string {
    $s = strtolower(trim($s));
    $atomo = "[a-z0-9!#$%&'*+\\/=?^_`{|}~-]+";
    $etiqueta = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?';
    return preg_match("/^$atomo(?:\\.$atomo)*@$etiqueta(?:\\.$etiqueta)+$/", $s) ? $s : null;
}

/**
 * La dirección real del remitente: exactamente un From, con exactamente una casilla (sin grupos ni listas). Se quitan
 * comillas y comentarios; si hay <…> tiene que ser uno solo y al final, y es esa. null si algo no cierra.
 */
function correo_remitente(string $cabeceras): ?string {
    $from = array_values(array_filter(ximap_cabeceras_lista($cabeceras), fn($h) => $h[0] === 'from'));
    if (count($from) !== 1) { return null; }
    $v = correo_sin_comillas_ni_comentarios($from[0][1]);
    if ($v === null || strpbrk($v, ',;:') !== false) { return null; }   // varias casillas o un grupo
    if (strpbrk($v, '<>') !== false) {
        if (substr_count($v, '<') !== 1 || substr_count($v, '>') !== 1 || !preg_match('/<([^<>]*)>\s*$/', $v, $m)) { return null; }
        return correo_addr_spec($m[1]);
    }
    return correo_addr_spec($v);
}

/**
 * Los resultados de autenticación que escribió Google al recibir: [ARC-Authentication-Results sin el "i=N;",
 * Authentication-Results], o [] si la estructura no es la de Gmail (ver el comentario de arriba del archivo).
 */
function correo_autenticacion_google(string $cabeceras): array {
    $recibido = false;
    $arcAr = $arcSeal = $ar = null;
    foreach (ximap_cabeceras_lista($cabeceras) as [$nombre, $valor]) {
        if (!$recibido) {
            if ($nombre === 'received' && preg_match('/\bby\s+mx\.google\.com\b/i', $valor)) { $recibido = true; }
            elseif ($nombre === 'arc-authentication-results') { $arcAr ??= $valor; }
            elseif ($nombre === 'arc-seal') { $arcSeal ??= $valor; }
            continue;
        }
        if ($nombre === 'received') { return []; }   // otro Received antes del AR de Google: el AR que siga no es suyo
        if ($nombre === 'authentication-results') { $ar = $valor; break; }
    }
    if ($ar === null || $arcAr === null || $arcSeal === null || !preg_match('/^\s*i\s*=\s*(\d+)\s*;(.*)$/s', $arcAr, $m)) { return []; }
    $sello = [];
    foreach (explode(';', $arcSeal) as $t) {
        $par = explode('=', $t, 2);
        if (count($par) === 2) { $sello[strtolower(trim($par[0]))] ??= strtolower(trim($par[1])); }
    }
    if (($sello['i'] ?? '') !== $m[1] || ($sello['d'] ?? '') !== 'google.com') { return []; }
    return [trim($m[2]), $ar];
}

/**
 * ¿Los resultados $ar (authserv-id; método=resultado propiedades; …) son de CORREO_AUTENTICADOR y prueban que el correo
 * es de $dominio? dmarc=pass con header.from=$dominio, o (sin dmarc) spf=pass (smtp.mailfrom en $dominio) y dkim=pass
 * (header.d o header.i en $dominio). Cierra ante la duda: con comillas o "\" se rechaza; los comentarios se quitan
 * antes de partir por ";",
 * dmarc o spf repetidos, o un dmarc distinto de pass, rechazan (dkim puede repetirse: un correo trae varias firmas).
 */
function correo_autenticado(string $ar, string $dominio): bool {
    $dominio = strtolower(trim($dominio));
    // Gmail pone entre comillas el header.b de DKIM (los primeros caracteres de la firma) cuando traen "/" o "+":
    // header.b="SNc5/Ar4". Sólo ese caso exacto (propiedad suelta, base64 puro, cerrado por ";", espacio o fin) se
    // neutraliza; cualquier otra comilla sigue rechazando. Una parte local entre comillas no puede imitarlo: Gmail la
    // escribe después de "domain of ", nunca pegada a "header.b=".
    $ar = preg_replace('/(?<=\s)header\.b="[A-Za-z0-9+\/=]{1,16}"(?=;|\s|$)/', 'header.b=x', $ar) ?? $ar;
    // Gmail copia el MAIL FROM (que elige el remitente) en un comentario del spf; una parte local entre comillas como
    // "a)b; dmarc=pass header.from=x.com (c"@evil.com descalabra los comentarios. Con comillas o "\" no se confía.
    if (strpbrk($ar, "\"\\") !== false) { return false; }
    $limpio = correo_sin_comillas_ni_comentarios($ar);
    if ($dominio === '' || $limpio === null) { return false; }
    $partes = array_map('trim', explode(';', strtolower($limpio)));
    if (array_shift($partes) !== CORREO_AUTENTICADOR) { return false; }

    $vistos = [];
    $pasa = ['dmarc' => false, 'spf' => false, 'dkim' => false];
    $dominioDe = fn(string $v) => str_contains($v, '@') ? substr($v, strrpos($v, '@') + 1) : $v;
    foreach ($partes as $p) {
        if (!preg_match('/^([a-z0-9-]+)\s*=\s*([a-z]+)(.*)$/s', $p, $m)) { continue; }
        [, $metodo, $resultado, $resto] = $m;
        if ($metodo === 'dmarc' || $metodo === 'spf') {
            if (isset($vistos[$metodo])) { return false; }
            $vistos[$metodo] = true;
        }
        if ($metodo === 'dmarc' && $resultado !== 'pass') { return false; }
        if ($resultado !== 'pass' || !isset($pasa[$metodo])) { continue; }
        preg_match_all('/([a-z.]+)\s*=\s*([^\s]+)/', $resto, $props, PREG_SET_ORDER);
        $prop = [];
        foreach ($props as $x) { $prop[$x[1]] ??= $x[2]; }
        $alineado = match ($metodo) {
            'dmarc' => ($prop['header.from'] ?? '') === $dominio,
            'spf' => $dominioDe($prop['smtp.mailfrom'] ?? '') === $dominio,
            'dkim' => ($prop['header.d'] ?? '') === $dominio || $dominioDe($prop['header.i'] ?? '') === $dominio,
        };
        if ($alineado) { $pasa[$metodo] = true; }
    }
    return $pasa['dmarc'] || (!isset($vistos['dmarc']) && $pasa['spf'] && $pasa['dkim']);
}

// ------------------------------------------------------------
//  Del correo crudo al mensaje
// ------------------------------------------------------------

/** Destinatarios de un bloque de cabeceras: el primer Delivered-To (el de Gmail), To y Cc. En minúsculas. */
function correo_destinatarios(string $cabeceras): array {
    return array_values(array_unique(array_merge(
        ximap_direcciones(ximap_cabecera($cabeceras, 'Delivered-To')),
        ximap_direcciones(ximap_cabecera($cabeceras, 'To')),
        ximap_direcciones(ximap_cabecera($cabeceras, 'Cc')),
    )));
}

/** Message-ID del correo (hasta 255 bytes), o uno derivado de las cabeceras si no trae. */
function correo_message_id(string $cabeceras): string {
    $id = trim(ximap_cabecera($cabeceras, 'Message-ID'));
    return $id !== '' ? mb_strcut($id, 0, 255, 'UTF-8') : 'sin-id:' . hash('sha256', $cabeceras);
}

/**
 * Correo crudo (RFC 822; también sólo sus cabeceras) → {messageId, para: string[], de, asunto, autenticacion: string[],
 * texto, html, adjuntos: [{nombre, tipo, datos}]}. `de` = correo_remitente ('' si no es confiable); `autenticacion` =
 * correo_autenticacion_google; `datos` de un adjunto es null si pasa del límite de subidas.
 */
function correo_tablero_mensaje(string $crudo): array {
    [$cab] = ximap_mime_separar($crudo);
    $partes = ximap_mime_partes($crudo, CORREO_MAX_ADJUNTOS, subida_max_bytes());
    return [
        'messageId' => correo_message_id($cab),
        'para' => correo_destinatarios($cab),
        'de' => correo_remitente($cab) ?? '',
        'asunto' => ximap_texto(ximap_cabecera($cab, 'Subject')),
        'autenticacion' => correo_autenticacion_google($cab),
        'texto' => $partes['texto'],
        'html' => $partes['html'],
        'adjuntos' => $partes['adjuntos'],
    ];
}

/** HTML de un correo → texto plano (sin head, scripts, estilos, comentarios ni citas; párrafos y viñetas como líneas). */
function correo_html_a_texto(string $html): string {
    $html = preg_replace('/<!--.*?-->/s', '', $html) ?? '';
    $html = preg_replace('#<(head|script|style|title|template|noscript)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
    do {   // citas (también anidadas)
        $antes = $html;
        $html = preg_replace('#<blockquote\b[^>]*>(?:(?!<blockquote\b).)*?</blockquote\s*>#is', '', $html) ?? '';
    } while ($html !== $antes);
    $html = preg_replace('#<br\b[^>]*>#i', "\n", $html) ?? '';
    $html = preg_replace('#<li\b[^>]*>#i', "\n- ", $html) ?? '';
    $html = preg_replace('#</?(p|div|tr|h[1-6]|ul|ol|table|section|article|header|footer|pre|hr)\b[^>]*>#i', "\n", $html) ?? '';
    $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return str_replace("\u{00A0}", ' ', $texto);
}

/** Texto prolijo: saltos \n, sin controles, sin espacios de más al final de las líneas, a lo sumo una línea en blanco seguida. */
function correo_texto_prolijo(string $texto): string {
    $texto = str_replace(["\r\n", "\r"], "\n", $texto);
    $texto = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u', '', $texto) ?? '';
    $texto = implode("\n", array_map(fn($l) => rtrim(preg_replace('/[ \t]+/', ' ', $l) ?? $l), explode("\n", $texto)));
    $texto = preg_replace('/^ +/m', '', $texto) ?? $texto;
    return trim(preg_replace('/\n{3,}/', "\n\n", $texto) ?? $texto);
}

/**
 * Escapa con "\" los signos de Markdown/HTML (CORREO_MARKDOWN_ESPECIALES) y, a principio de línea, "-", "+", "=" y el
 * punto o paréntesis de "1." / "1)" (listas y títulos subrayados): el texto se ve tal cual.
 */
function correo_markdown_neutro(string $texto): string {
    $texto = addcslashes($texto, CORREO_MARKDOWN_ESPECIALES);
    $texto = preg_replace('/^([ \t]*)([-+=])/m', '$1\\\\$2', $texto) ?? $texto;
    return preg_replace('/^([ \t]*\d+)([.)])/m', '$1\\\\$2', $texto) ?? $texto;
}

/** Lista donde cae el correo: la elegida (si es activa y de este tablero) o la primera activa; null si no hay. */
function correo_lista_destino(string $boardId): ?string {
    $elegida = qv('SELECT correo_lista_id FROM x_tablero WHERE board_id = ?', [$boardId]);
    if ($elegida !== null && q1("SELECT id FROM list WHERE id = ? AND board_id = ? AND type = 'active'", [$elegida, $boardId]) !== null) {
        return (string)$elegida;
    }
    $primera = qv("SELECT id FROM list WHERE board_id = ? AND type = 'active' ORDER BY position, id LIMIT 1", [$boardId]);
    return $primera === null ? null : (string)$primera;
}

// ------------------------------------------------------------
//  Procesar un mensaje
// ------------------------------------------------------------

/** Tokens de las direcciones <casilla>+t<token>@<dominio> de $para (la casilla de la config), sin repetir. */
function correo_tokens_de(array $para): array {
    $usuario = strtolower((string)(correo_cfg()['usuario'] ?? ''));
    if (!str_contains($usuario, '@')) { return []; }
    [$local, $dominio] = explode('@', $usuario, 2);
    $patron = '/^' . preg_quote($local, '/') . '\+t([0-9a-f]{16})@' . preg_quote($dominio, '/') . '$/';
    $tokens = [];
    foreach ($para as $d) {
        if (preg_match($patron, strtolower((string)$d), $m)) { $tokens[$m[1]] = true; }
    }
    return array_keys($tokens);
}

/** Anota el resultado de un correo reclamado. Devuelve $cardId. */
function correo_anotar(string $clave, string $resultado, ?string $cardId = null): ?string {
    q('UPDATE x_correo_procesado SET resultado = ?, card_id = ? WHERE clave = ?', [$resultado, $cardId, $clave]);
    return $cardId;
}

/**
 * Anota un correo rechazado ANTES de autenticarlo (token inválido, remitente ilegible, no autenticado, cabeceras
 * ilegibles). Con una clave propia, al azar: una copia falsificada con el mismo Message-ID no puede ocupar la clave
 * (token + Message-ID) y bloquear el correo de verdad.
 */
function correo_anotar_rechazo(string $messageId, ?string $boardId, string $de, string $resultado): void {
    q('INSERT INTO x_correo_procesado (clave, message_id, board_id, remitente, resultado, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(3))',
        [hash('sha256', "rechazo\n" . bin2hex(random_bytes(16))), mb_strcut($messageId, 0, 255, 'UTF-8'), $boardId,
         $de === '' ? null : mb_strcut($de, 0, 255, 'UTF-8'), $resultado]);
}

/**
 * Hace las comprobaciones que no necesitan el cuerpo (token de un tablero, remitente, autenticación de Google) y,
 * sólo si el correo está autenticado, lo reclama para el tablero de $token (una fila por token + Message-ID: un
 * correo nunca crea dos tarjetas en el mismo tablero). Después del reclamo: usuario activo y editor.
 * Devuelve {clave, boardId, usuario} o null (ya visto, o rechazado y anotado). Sirve con un mensaje armado sólo con
 * las cabeceras.
 */
function correo_tablero_validar(array $mensaje, string $token): ?array {
    $messageId = (string)($mensaje['messageId'] ?? '');
    if ($messageId === '') { $messageId = 'sin-id:' . hash('sha256', json_encode([$mensaje['de'] ?? '', $mensaje['asunto'] ?? ''])); }
    $clave = hash('sha256', $token . "\n" . $messageId);
    $de = strtolower(trim((string)($mensaje['de'] ?? '')));
    $boardId = qv('SELECT board_id FROM x_tablero WHERE correo_token = ?', [$token]);
    $boardId = $boardId === null ? null : (string)$boardId;

    if ($boardId === null) { correo_anotar_rechazo($messageId, null, $de, 'token_invalido'); return null; }
    if ($de === '') { correo_anotar_rechazo($messageId, $boardId, $de, 'remitente_invalido'); return null; }
    $dominio = substr($de, strrpos($de, '@') + 1);
    $ars = (array)($mensaje['autenticacion'] ?? []);
    if (count($ars) !== 2 || array_filter($ars, fn($ar) => !correo_autenticado((string)$ar, $dominio)) !== []) {
        correo_anotar_rechazo($messageId, $boardId, $de, 'no_autenticado');
        return null;
    }

    $nuevo = q('INSERT IGNORE INTO x_correo_procesado (clave, message_id, board_id, remitente, resultado, created_at)
                VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(3))',
        [$clave, mb_strcut($messageId, 0, 255, 'UTF-8'), $boardId, mb_strcut($de, 0, 255, 'UTF-8'), 'procesando'])->rowCount();
    if ($nuevo !== 1) { return null; }
    $usuario = q1('SELECT * FROM user_account WHERE LOWER(email) = ? AND is_deactivated = 0', [$de]);
    if ($usuario === null) { correo_anotar($clave, 'remitente_ajeno'); return null; }
    if (!puede_editar_board($usuario, $boardId)) { correo_anotar($clave, 'sin_permiso'); return null; }
    return ['clave' => $clave, 'boardId' => $boardId, 'usuario' => $usuario];
}

/**
 * Crea la tarjeta (y sus adjuntos) de un correo ya validado ($ctx de correo_tablero_validar) con api_interna() como el
 * remitente: misma validación, actividad, avisos y webhooks que desde la interfaz. Devuelve su id o null (anotado).
 * No llamar dentro de una transacción.
 */
function correo_tablero_crear(array $ctx, array $mensaje): ?string {
    ['clave' => $clave, 'boardId' => $boardId, 'usuario' => $usuario] = $ctx;
    try {
        $listId = correo_lista_destino($boardId);
        if ($listId === null) { return correo_anotar($clave, 'sin_lista'); }

        $nombre = trim(preg_replace('/[\x00-\x1f\x7f]+|\s+/u', ' ', (string)($mensaje['asunto'] ?? '')) ?? '');
        $nombre = $nombre === '' ? '(sin asunto)' : mb_substr($nombre, 0, 1024);
        $texto = (string)($mensaje['texto'] ?? '');
        if (trim($texto) === '' && (string)($mensaje['html'] ?? '') !== '') { $texto = correo_html_a_texto((string)$mensaje['html']); }
        $texto = correo_texto_prolijo(ximap_partir_cita(correo_texto_prolijo($texto))['limpio']);
        $descripcion = correo_markdown_neutro(mb_substr($texto, 0, CORREO_MAX_DESCRIPCION));

        $r = api_interna('POST', "/api/lists/$listId/cards", [
            'type' => (string)(qv('SELECT default_card_type FROM board WHERE id = ?', [$boardId]) ?? 'project'),
            'name' => $nombre,
            'description' => $descripcion === '' ? null : $descripcion,
            'position' => x_posicion_en_lista($listId, false),
        ], $usuario);
        if ($r->status !== 200) {
            error_log("correo_tablero: no se pudo crear la tarjeta en el tablero $boardId ({$r->status} " . ($r->cuerpo['message'] ?? '') . ')');
            return correo_anotar($clave, 'error');
        }
        $cardId = (string)$r->cuerpo['item']['id'];
        foreach ((array)($mensaje['adjuntos'] ?? []) as $a) { correo_adjuntar($cardId, $a, $usuario); }
        return correo_anotar($clave, 'ok', $cardId);
    } catch (Throwable $e) {
        correo_anotar($clave, 'error');
        throw $e;
    }
}

/**
 * Procesa un correo ya leído entero (ver correo_tablero_mensaje): una tarjeta en el tablero de cada dirección +t<token>
 * a la que va. Devuelve el id de la primera tarjeta creada, o null si no creó ninguna (cada caso queda anotado en
 * x_correo_procesado.resultado; un correo que no va a ninguna dirección +t<token> ni se anota). Nunca se contesta.
 */
function correo_tablero_procesar(array $mensaje): ?string {
    $primera = null;
    foreach (correo_tokens_de((array)($mensaje['para'] ?? [])) as $token) {
        $ctx = correo_tablero_validar($mensaje, $token);
        if ($ctx === null) { continue; }
        $id = correo_tablero_crear($ctx, $mensaje);   // siempre: en cada tablero, no sólo hasta la primera
        $primera ??= $id;
    }
    return $primera;
}

/** Sube un adjunto del correo a la tarjeta como $usuario (la API aplica el límite de subidas). Uno que falla se saltea. */
function correo_adjuntar(string $cardId, array $adjunto, array $usuario): void {
    $datos = $adjunto['datos'] ?? null;
    if (!is_string($datos) || $datos === '' || strlen($datos) > subida_max_bytes()) { return; }
    $nombre = mb_substr(nombre_seguro((string)($adjunto['nombre'] ?? '')), 0, 128);
    $dir = datos_dir() . '/tmp';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) { throw new RuntimeException("no puedo crear $dir"); }
    $tmp = $dir . '/correo_' . bin2hex(random_bytes(8));
    try {
        if (file_put_contents($tmp, $datos) !== strlen($datos)) { throw new RuntimeException('no pude escribir el adjunto'); }
        $r = api_interna('POST', "/api/cards/$cardId/attachments", ['type' => 'file', 'name' => $nombre], $usuario,
            ['file' => ['tmp_name' => $tmp, 'name' => $nombre, 'size' => strlen($datos), 'error' => UPLOAD_ERR_OK]]);
        if ($r->status !== 200) { error_log("correo_tablero: adjunto salteado en la tarjeta $cardId ({$r->status})"); }
    } finally {
        if (is_file($tmp)) { @unlink($tmp); }
    }
}

// ------------------------------------------------------------
//  Lectura de la casilla (cron)
// ------------------------------------------------------------

/**
 * Tarea del cron: lee los correos nuevos dirigidos a los tableros y crea sus tarjetas. Devuelve cuántas creó.
 * No hace nada (ni se conecta) si imap.activo no es true, falta la clave o ningún tablero tiene el correo activado.
 * Por cada mensaje: busca por destinatario (una búsqueda por dirección +t<token>); avanza el UID; baja sólo cabeceras
 * y tamaño (si no se pueden leer, lo saltea y lo anota); exige la dirección exacta; valida (remitente, autenticación, permisos) y reclama; recién entonces,
 * si cabe en correo_max_bytes() y en la memoria, baja el cuerpo. Nunca escribe en la casilla. $abrir(cfg): XimapBuzon.
 * Un error de la casilla corta la corrida (el mensaje en curso ya quedó reclamado: a lo sumo una vez); uno al
 * procesar un mensaje lo saltea.
 */
function correo_tablero_leer(?float $limite = null, ?callable $abrir = null): int {
    $cfg = correo_cfg();
    if (!correo_activo() || (string)($cfg['clave'] ?? '') === '') { return 0; }
    if ($limite !== null && microtime(true) >= $limite) { return 0; }
    $tokens = array_map('strval', q('SELECT correo_token FROM x_tablero WHERE correo_token IS NOT NULL ORDER BY board_id')->fetchAll(PDO::FETCH_COLUMN));
    if ($tokens === []) { return 0; }

    /** @var XimapBuzon $buzon */
    $buzon = ($abrir ?? 'ximap_abrir')($cfg);
    $creadas = 0;
    try {
        $validez = (string)$buzon->uidvalidity();
        if (x_cursor_leer('imap_uidvalidity') !== $validez) {   // primera vez o casilla renumerada: los UID viejos no sirven
            x_cursor_poner('imap_uid', '0');
            x_cursor_poner('imap_uidvalidity', $validez);
        }
        $ultimo = (int)(x_cursor_leer('imap_uid') ?? 0);
        $desde = $ultimo === 0 ? gmdate('d-M-Y', time() - CORREO_DIAS_PRIMERA_VEZ * 86400) : null;
        $uids = [];
        foreach ($tokens as $t) {
            foreach ($buzon->buscar((string)correo_direccion($t), $ultimo + 1, $desde) as $uid) {
                if ($uid > $ultimo) { $uids[$uid] = true; }
            }
        }
        ksort($uids);
        foreach (array_slice(array_keys($uids), 0, CORREO_MAX_POR_CORRIDA) as $uid) {
            if ($limite !== null && microtime(true) >= $limite) { break; }
            x_cursor_poner('imap_uid', (string)$uid);   // antes de leer nada: un mensaje que rompe todo no se reintenta
            $h = $buzon->cabeceras($uid);
            if ($h['ilegible'] ?? false) {   // NO/BAD o cabeceras enormes: se saltea y queda anotado
                correo_anotar_rechazo("uid:$validez:$uid", null, '', 'cabeceras_ilegibles');
                continue;
            }
            ['cabeceras' => $cab, 'tamano' => $tamano] = $h;
            // El servidor busca "parecido"; acá se exige la dirección exacta de un tablero activo.
            $suyos = array_values(array_intersect(correo_tokens_de(correo_destinatarios($cab)), $tokens));
            if ($suyos === []) { continue; }
            try {
                $previo = correo_tablero_mensaje($cab . "\r\n\r\n");
                $validados = array_values(array_filter(array_map(fn($t) => correo_tablero_validar($previo, $t), $suyos)));
                if ($validados === []) { continue; }
                $motivo = $tamano <= 0 || $tamano > correo_max_bytes() ? 'muy_grande' : (correo_memoria_alcanza($tamano) ? null : 'sin_memoria');
                $crudo = $motivo === null ? $buzon->mensaje($uid, correo_max_bytes()) : null;
                if ($crudo === null) {
                    foreach ($validados as $v) { correo_anotar($v['clave'], $motivo ?? 'muy_grande'); }
                    continue;
                }
                $mensaje = correo_tablero_mensaje($crudo);
                unset($crudo);
                foreach ($validados as $v) {
                    if (correo_tablero_crear($v, $mensaje) !== null) { $creadas++; }
                }
            } catch (RuntimeException $e) {
                if (str_starts_with($e->getMessage(), 'IMAP:')) { throw $e; }   // la casilla: se corta la corrida
                error_log("correo_tablero: UID $uid salteado: " . $e->getMessage());
            } catch (Throwable $e) {
                error_log("correo_tablero: UID $uid salteado: " . $e->getMessage());
            }
        }
    } finally {
        $buzon->cerrar();
    }
    return $creadas;
}

/** Borra el registro de correos procesados de más de CORREO_DIAS_REGISTRO días (lo llama cron_purgas). */
function correo_purgar(): int {
    return q('DELETE FROM x_correo_procesado WHERE created_at < UTC_TIMESTAMP(3) - INTERVAL ' . CORREO_DIAS_REGISTRO . ' DAY')->rowCount();
}
