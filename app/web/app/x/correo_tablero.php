<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../archivos.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/imap.php';
require_once __DIR__ . '/interna.php';
require_once __DIR__ . '/automatizacion/acciones.php';   // x_posicion_en_lista

// ============================================================
//  Correo a tablero (Plan 3, Task 26): un correo a <casilla>+t<token>@<dominio> crea una tarjeta en el tablero
//  de ese token, como el remitente, si el remitente es editor del tablero y el correo viene autenticado.
//
//  APAGADO por defecto (config imap.activo = false): la casilla es la de ITHOS. Con imap.activo = true, el cron
//  (tarea correo_tablero) lee INBOX en sólo lectura, busca sólo los mensajes dirigidos a las direcciones +t<token>
//  de los tableros que lo tienen activado, y nunca marca, mueve ni borra nada (ver x/imap.php). Lo procesado se
//  recuerda en x_correo_procesado (token + Message-ID) y el último UID en x_cursor.
//
//  Seguridad (ruling P21): el From se falsifica fácil. Se exige que la PRIMERA cabecera Authentication-Results (la que
//  pone Google al recibir, mx.google.com) diga dmarc=pass para el dominio del From, o spf=pass y dkim=pass alineados
//  con ese dominio. Lo que no pasa se ignora sin contestar (no se rebota spam) y queda anotado con su resultado.
//  El cuerpo se guarda como texto plano: el HTML se convierte a texto y todo signo de Markdown se escapa, así una
//  imagen de rastreo, un enlace o HTML del correo se ven como texto y no se interpretan.
// ============================================================

/** Quién pone la cabecera Authentication-Results en la que se confía (el servidor que recibe, Gmail). */
const CORREO_AUTENTICADOR = 'mx.google.com';
/** Adjuntos por correo (los demás se descartan). Cada uno, además, hasta el límite de subidas de la API. */
const CORREO_MAX_ADJUNTOS = 10;
/** Un correo más grande que esto no se baja (queda anotado como muy_grande). */
const CORREO_MAX_BYTES = 41943040;
/** Mensajes por corrida del cron. */
const CORREO_MAX_POR_CORRIDA = 50;
/** La primera vez (o si la casilla se renumera) se mira sólo lo de estos últimos días. */
const CORREO_DIAS_PRIMERA_VEZ = 7;
/** Largo máximo de la descripción (caracteres). */
const CORREO_MAX_DESCRIPCION = 100000;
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

/** Valor de x_cursor (null si no está). */
function x_cursor_leer(string $nombre): ?string {
    $v = qv('SELECT valor FROM x_cursor WHERE nombre = ?', [$nombre]);
    return $v === null ? null : (string)$v;
}

function x_cursor_poner(string $nombre, string $valor): void {
    q('INSERT INTO x_cursor (nombre, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)', [$nombre, $valor]);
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
 * Correo crudo (RFC 822) → {messageId, para: string[], de, asunto, autenticacion, texto, html, adjuntos: [{nombre, tipo, datos}]}.
 * `autenticacion` es la primera cabecera Authentication-Results; `datos` de un adjunto es null si pasa del límite de subidas.
 */
function correo_tablero_mensaje(string $crudo): array {
    [$cab] = ximap_mime_separar($crudo);
    $partes = ximap_mime_partes($crudo, CORREO_MAX_ADJUNTOS, subida_max_bytes());
    return [
        'messageId' => correo_message_id($cab),
        'para' => correo_destinatarios($cab),
        'de' => ximap_direccion(ximap_cabecera($cab, 'From')),
        'asunto' => ximap_texto(ximap_cabecera($cab, 'Subject')),
        'autenticacion' => ximap_cabecera($cab, 'Authentication-Results'),
        'texto' => $partes['texto'],
        'html' => $partes['html'],
        'adjuntos' => $partes['adjuntos'],
    ];
}

/**
 * ¿La cabecera Authentication-Results ($ar, la primera) es de CORREO_AUTENTICADOR y dice que el correo es de verdad de
 * $dominio? dmarc=pass con header.from=$dominio, o spf=pass (smtp.mailfrom en $dominio) y dkim=pass (header.d o
 * header.i en $dominio). Los comentarios entre paréntesis no cuentan.
 */
function correo_autenticado(string $ar, string $dominio): bool {
    $dominio = strtolower(trim($dominio));
    if ($dominio === '') { return false; }
    do {   // comentarios (pueden anidarse)
        $antes = $ar;
        $ar = preg_replace('/\([^()]*\)/', ' ', $ar) ?? '';
    } while ($ar !== $antes);
    $partes = array_map('trim', explode(';', strtolower($ar)));
    if (array_shift($partes) !== CORREO_AUTENTICADOR) { return false; }

    $pasa = ['dmarc' => false, 'spf' => false, 'dkim' => false];
    $dominioDe = fn(string $v) => str_contains($v, '@') ? substr($v, strrpos($v, '@') + 1) : $v;
    foreach ($partes as $p) {
        if (!preg_match('/^(dmarc|spf|dkim)\s*=\s*pass\b(.*)$/s', $p, $m)) { continue; }
        preg_match_all('/([a-z.]+)\s*=\s*([^\s;]+)/', $m[2], $props, PREG_SET_ORDER);
        $prop = [];
        foreach ($props as $x) { $prop[$x[1]] ??= trim($x[2], '"'); }
        $alineado = match ($m[1]) {
            'dmarc' => ($prop['header.from'] ?? '') === $dominio,
            'spf' => $dominioDe($prop['smtp.mailfrom'] ?? '') === $dominio,
            'dkim' => ($prop['header.d'] ?? '') === $dominio || $dominioDe($prop['header.i'] ?? '') === $dominio,
        };
        if ($alineado) { $pasa[$m[1]] = true; }
    }
    return $pasa['dmarc'] || ($pasa['spf'] && $pasa['dkim']);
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

/** Escapa con "\" los signos de Markdown/HTML (CORREO_MARKDOWN_ESPECIALES): el texto se ve tal cual. */
function correo_markdown_neutro(string $texto): string {
    return addcslashes($texto, CORREO_MARKDOWN_ESPECIALES);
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

/** Token de la primera dirección de $para que es <casilla>+t<token>@<dominio> (la casilla de la config); null. */
function correo_token_de(array $para): ?string {
    $usuario = strtolower((string)(correo_cfg()['usuario'] ?? ''));
    if (!str_contains($usuario, '@')) { return null; }
    [$local, $dominio] = explode('@', $usuario, 2);
    $patron = '/^' . preg_quote($local, '/') . '\+t([0-9a-f]{16})@' . preg_quote($dominio, '/') . '$/';
    foreach ($para as $d) {
        if (preg_match($patron, strtolower((string)$d), $m)) { return $m[1]; }
    }
    return null;
}

/**
 * Crea la tarjeta de un correo ya leído (ver correo_tablero_mensaje) y devuelve su id, o null si no corresponde:
 * no va a ninguna dirección +t<token> de la casilla (ni se anota), ya se procesó (mismo token y Message-ID), el token
 * no es de ningún tablero, no está autenticado, el remitente no es un usuario activo o no es editor del tablero, o el
 * tablero no tiene listas activas. Cada caso queda anotado en x_correo_procesado.resultado; nunca se contesta.
 * La tarjeta (y sus adjuntos) se crean con api_interna() como el remitente: misma validación, actividad, avisos y
 * webhooks que si la creara desde la interfaz. No llamar dentro de una transacción.
 */
function correo_tablero_procesar(array $mensaje): ?string {
    $token = correo_token_de((array)($mensaje['para'] ?? []));
    if ($token === null) { return null; }
    $messageId = (string)($mensaje['messageId'] ?? '');
    if ($messageId === '') { $messageId = 'sin-id:' . hash('sha256', json_encode([$mensaje['de'] ?? '', $mensaje['asunto'] ?? '', $mensaje['texto'] ?? ''])); }
    $clave = hash('sha256', $token . "\n" . $messageId);
    $de = strtolower(trim((string)($mensaje['de'] ?? '')));
    $boardId = qv('SELECT board_id FROM x_tablero WHERE correo_token = ?', [$token]);
    $boardId = $boardId === null ? null : (string)$boardId;

    // Se reclama antes de crear nada: dos corridas (o el mismo correo dos veces) nunca crean dos tarjetas.
    $nuevo = q('INSERT IGNORE INTO x_correo_procesado (clave, message_id, board_id, remitente, resultado, created_at)
                VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(3))',
        [$clave, mb_strcut($messageId, 0, 255, 'UTF-8'), $boardId, mb_strcut($de, 0, 255, 'UTF-8'), 'procesando'])->rowCount();
    if ($nuevo !== 1) { return null; }
    $anotar = function (string $resultado, ?string $cardId = null) use ($clave): ?string {
        q('UPDATE x_correo_procesado SET resultado = ?, card_id = ? WHERE clave = ?', [$resultado, $cardId, $clave]);
        return $cardId;
    };

    try {
        if ($boardId === null) { return $anotar('token_invalido'); }
        $dominio = str_contains($de, '@') ? substr($de, strrpos($de, '@') + 1) : '';
        if (!correo_autenticado((string)($mensaje['autenticacion'] ?? ''), $dominio)) { return $anotar('no_autenticado'); }
        $usuario = q1('SELECT * FROM user_account WHERE LOWER(email) = ? AND is_deactivated = 0', [$de]);
        if ($usuario === null) { return $anotar('remitente_ajeno'); }
        if (!puede_editar_board($usuario, $boardId)) { return $anotar('sin_permiso'); }
        $listId = correo_lista_destino($boardId);
        if ($listId === null) { return $anotar('sin_lista'); }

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
            return $anotar('error');
        }
        $cardId = (string)$r->cuerpo['item']['id'];
        foreach ((array)($mensaje['adjuntos'] ?? []) as $a) { correo_adjuntar($cardId, $a, $usuario); }
        return $anotar('ok', $cardId);
    } catch (Throwable $e) {
        $anotar('error');
        throw $e;
    }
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
 * Busca por destinatario (una búsqueda por dirección +t<token>), vuelve a mirar los destinatarios en las cabeceras
 * antes de bajar un mensaje y nunca escribe en la casilla. $abrir(cfg): XimapBuzon (los tests pasan un doble).
 * Un error de la casilla corta la corrida sin avanzar el UID; uno al procesar un mensaje lo saltea (queda anotado).
 */
function correo_tablero_leer(?float $limite = null, ?callable $abrir = null): int {
    $cfg = correo_cfg();
    if (!correo_activo() || (string)($cfg['clave'] ?? '') === '') { return 0; }
    if ($limite !== null && microtime(true) >= $limite) { return 0; }
    $direcciones = [];
    foreach (q('SELECT correo_token FROM x_tablero WHERE correo_token IS NOT NULL ORDER BY board_id')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $d = correo_direccion((string)$t);
        if ($d !== null) { $direcciones[$d] = true; }
    }
    if ($direcciones === []) { return 0; }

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
        foreach (array_keys($direcciones) as $d) {
            foreach ($buzon->buscar($d, $ultimo + 1, $desde) as $uid) {
                if ($uid > $ultimo) { $uids[$uid] = true; }
            }
        }
        ksort($uids);
        foreach (array_slice(array_keys($uids), 0, CORREO_MAX_POR_CORRIDA) as $uid) {
            if ($limite !== null && microtime(true) >= $limite) { break; }
            $cab = $buzon->cabeceras($uid);
            // El servidor busca "parecido"; acá se exige la dirección exacta antes de bajar el mensaje.
            if (array_intersect(correo_destinatarios($cab), array_keys($direcciones)) !== []) {
                $crudo = $buzon->mensaje($uid, CORREO_MAX_BYTES);
                if ($crudo === null) {
                    correo_anotar_salteado($cab, 'muy_grande');
                } else {
                    try {
                        if (correo_tablero_procesar(correo_tablero_mensaje($crudo)) !== null) { $creadas++; }
                    } catch (Throwable $e) {
                        error_log("correo_tablero: UID $uid salteado: " . $e->getMessage());
                    }
                }
            }
            x_cursor_poner('imap_uid', (string)$uid);
        }
    } finally {
        $buzon->cerrar();
    }
    return $creadas;
}

/** Anota un correo que no se procesa entero (por ejemplo, muy grande) para que quede registro. */
function correo_anotar_salteado(string $cabeceras, string $resultado): void {
    $token = correo_token_de(correo_destinatarios($cabeceras));
    if ($token === null) { return; }
    $messageId = correo_message_id($cabeceras);
    q('INSERT IGNORE INTO x_correo_procesado (clave, message_id, board_id, remitente, resultado, created_at)
       VALUES (?, ?, (SELECT board_id FROM x_tablero WHERE correo_token = ?), ?, ?, UTC_TIMESTAMP(3))',
        [hash('sha256', $token . "\n" . $messageId), $messageId, $token,
         mb_strcut(ximap_direccion(ximap_cabecera($cabeceras, 'From')), 0, 255, 'UTF-8'), $resultado]);
}
