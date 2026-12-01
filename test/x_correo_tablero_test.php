<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/cron.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Task 26: correo a tablero. correo_tablero_procesar() con .eml de test/casos/, correo_tablero_leer() con un buzón
//  falso (NUNCA se conecta a la casilla real) y XimapSocket contra un servidor IMAP guionado en memoria.
//  La casilla es la de ITHOS: sólo se tocan mensajes a ithos+t<token>@ y nunca se marca/mueve/borra nada.
// ============================================================

$DATOS_CT = sys_get_temp_dir() . '/tareas_test_correo_tablero_' . getmypid();
@mkdir($DATOS_CT, 0777, true);
$IMAP_CT = ['activo' => true, 'host' => 'imap.invalid', 'port' => 993, 'usuario' => 'ithos@intellihelp.tech', 'clave' => 'no-se-usa'];
$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba', 'datos_dir' => $DATOS_CT,
    'imap' => $IMAP_CT];
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
const CT_TOKEN = 'a1b2c3d4e5f60718';
const CT_DIRECCION = 'ithos+t' . CT_TOKEN . '@intellihelp.tech';

fx_usuario(1, 'admin');
fx_usuario(2, 'boardUser');    // editor del board 100 (u2@x.com)
fx_usuario(3, 'boardUser');    // viewer del board 100 (u3@x.com)
fx_usuario(4, 'boardUser');    // sin membresía (u4@x.com)
fx_proyecto(10, 'Proyecto');
fx_manager(20, 10, 1);
fx_board(100, 10, 'Tablero');
fx_board(101, 10, 'Otro');
fx_membresia(1001, 100, 10, 1, 'editor');
fx_membresia(1002, 100, 10, 2, 'editor');
fx_membresia(1003, 100, 10, 3, 'viewer');
fx_membresia(1011, 101, 10, 2, 'editor');
fx_lista(204, 100, 'archive', null, null);
fx_lista(205, 100, 'trash', null, null);
fx_lista(201, 100, 'active', 131072, 'Después');
fx_lista(200, 100, 'active', 65536, 'Entrada');
fx_lista(290, 101, 'active', 65536, 'Ajena');
fx_card(300, 100, 200, 'Ya estaba', 65536, 1);
q('INSERT INTO x_tablero (board_id, correo_token) VALUES (100, ?)', [CT_TOKEN]);

/** El .eml de test/casos con CRLF (como llega por IMAP) y los reemplazos pedidos. */
$eml = fn(string $n, array $cambios = []) => str_replace(array_keys($cambios), array_values($cambios),
    str_replace("\n", "\r\n", str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . "/casos/correo_$n.eml"))));
$msg = fn(string $n, array $cambios = []) => correo_tablero_mensaje($eml($n, $cambios));
$resultado = fn(string $messageId) => qv('SELECT resultado FROM x_correo_procesado WHERE message_id = ?', [$messageId]);

// ---- test_correo_mensaje (parseo del .eml) ----
$m = $msg('texto');
igual(CT_DIRECCION, $m['para'][0] ?? null, 'test_correo_mensaje: Delivered-To entre los destinatarios');
igual(['u2@x.com', 'Revisar el presupuesto de diseño', '<texto-1@x.com>'], [$m['de'], $m['asunto'], $m['messageId']],
    'test_correo_mensaje: remitente en minúsculas, asunto decodificado (RFC 2047) y Message-ID');
ok(str_contains($m['texto'], 'Acá va el detalle'), 'test_correo_mensaje: cuerpo quoted-printable decodificado');
igual(2, count($m['autenticacion']), 'test_correo_mensaje: ARC-Authentication-Results y Authentication-Results de Google');
ok(str_starts_with($m['autenticacion'][0] ?? '', 'mx.google.com;') && str_starts_with($m['autenticacion'][1] ?? '', 'mx.google.com;'),
    'test_correo_mensaje: las dos de mx.google.com (sin el i= del ARC); la de mx.otro.example de más abajo no cuenta');

// ---- test_correo_crea_tarjeta ----
$id = correo_tablero_procesar($msg('texto'));
ok(is_string($id), 'test_correo_crea_tarjeta: devuelve el id de la tarjeta');
$c = $id === null ? [] : q1('SELECT * FROM card WHERE id = ?', [$id]);
igual(['100', '200', '2', 'Revisar el presupuesto de diseño'],
    [(string)($c['board_id'] ?? ''), (string)($c['list_id'] ?? ''), (string)($c['creator_user_id'] ?? ''), $c['name'] ?? null],
    'test_correo_crea_tarjeta: en la primera lista activa, creada como el remitente, nombre = asunto');
igual("Hola equipo,\n\nHay que revisar el presupuesto antes del viernes. Acá va el detalle.", $c['description'] ?? null,
    'test_correo_crea_tarjeta: descripción = cuerpo');
ok((float)($c['position'] ?? 0) > 65536, 'test_correo_crea_tarjeta: va al final de la lista');
igual(1, $cuenta('action', "type = 'createCard' AND card_id = ?", [$id ?? 0]), 'test_correo_crea_tarjeta: queda la acción createCard (como la API)');
igual(['ok', (string)$id], [$resultado('<texto-1@x.com>'), (string)qv("SELECT card_id FROM x_correo_procesado WHERE message_id = '<texto-1@x.com>'")],
    'test_correo_crea_tarjeta: anotado como procesado');
igual(null, correo_tablero_procesar($msg('texto')), 'test_correo_crea_tarjeta: el mismo mensaje otra vez no crea nada (idempotente)');
igual(2, $cuenta('card', 'board_id = 100'), 'test_correo_crea_tarjeta: una sola tarjeta nueva');

// ---- test_correo_quita_cita ----
$id = correo_tablero_procesar($msg('cita'));
igual(['Re: Pedido de la planilla', 'Listo, ya la subo hoy.'],
    [qv('SELECT name FROM card WHERE id = ?', [$id ?? 0]), qv('SELECT description FROM card WHERE id = ?', [$id ?? 0])],
    'test_correo_quita_cita: la respuesta sin la cita ni la atribución de Gmail');

// ---- test_correo_adjunto ----
$id = correo_tablero_procesar($msg('adjunto_pdf'));
ok(is_string($id), 'test_correo_adjunto: con la dirección en Cc también crea la tarjeta');
$adj = q('SELECT * FROM attachment WHERE card_id = ?', [$id ?? 0])->fetchAll();
igual([['factura noviembre.pdf', 'file', '2']], array_map(fn($a) => [$a['name'], $a['type'], (string)$a['creator_user_id']], $adj),
    'test_correo_adjunto: el PDF queda como adjunto del remitente');
$datos = json_decode((string)($adj[0]['data'] ?? '{}'), true);
igual(['application/pdf', 'factura noviembre.pdf'], [$datos['mimeType'] ?? null, $datos['filename'] ?? null], 'test_correo_adjunto: tipo y nombre');
$archivo = $DATOS_CT . '/private/attachments/' . ($datos['uploadedFileId'] ?? 'x') . '/factura noviembre.pdf';
ok(is_file($archivo) && str_starts_with((string)file_get_contents($archivo), '%PDF-1.4'), 'test_correo_adjunto: el archivo quedó guardado entero');
igual('Te paso la factura en PDF. Está todo.', qv('SELECT description FROM card WHERE id = ?', [$id ?? 0]),
    'test_correo_adjunto: el texto ISO-8859-1 pasa a UTF-8 (y se prefiere text/plain al HTML)');
igual([], glob($DATOS_CT . '/tmp/correo_*') ?: [], 'test_correo_adjunto: no quedan temporales');

// ---- test_correo_html (HTML a texto plano seguro + imagen como adjunto + Markdown neutralizado) ----
$id = correo_tablero_procesar($msg('html_imagen'));
$d = (string)qv('SELECT description FROM card WHERE id = ?', [$id ?? 0]);
ok(str_contains($d, 'Mirá la captura:'), 'test_correo_html: el texto del HTML');
ok(!str_contains($d, 'alert(1)</') && !str_contains($d, '<script') && !str_contains($d, 'color:red') && !str_contains($d, '<p>'),
    'test_correo_html: sin etiquetas, scripts ni estilos');
ok(str_contains($d, '\<b\>no es HTML\</b\>'), 'test_correo_html: lo que era texto "<b>" queda escapado para Markdown');
ok(str_contains($d, '\[enlace\](javascript:alert(1))'), 'test_correo_html: un enlace Markdown queda como texto');
ok(str_contains($d, "\\- uno\n\\- dos"), 'test_correo_html: las viñetas quedan como líneas (con el guion escapado)');
ok(!str_contains($d, 'Texto citado viejo'), 'test_correo_html: sin la cita de Gmail');
igual(['captura.png'], array_column(q('SELECT name FROM attachment WHERE card_id = ?', [$id ?? 0])->fetchAll(), 'name'),
    'test_correo_html: la imagen embebida queda como adjunto');
igual((string)qv('SELECT id FROM attachment WHERE card_id = ?', [$id ?? 0]), (string)qv('SELECT cover_attachment_id FROM card WHERE id = ?', [$id ?? 0]),
    'test_correo_html: y como portada (igual que subirla por la API)');

// ---- test_correo_markdown ----
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<md-1@x.com>',
    'Hola equipo,' => "![pixel](https://rastreo.example/p.png) <img src=x onerror=alert(1)> **ojo** `code` # título\n1. uno\n+ dos\n- tres\n=3D=3D=3D\n  2) cuatro"]));   // el cuerpo es quoted-printable: "=" va como =3D
$d = (string)qv('SELECT description FROM card WHERE id = ?', [$id ?? 0]);
ok(str_starts_with($d, '\!\[pixel\](https://rastreo.example/p.png) \<img src=x onerror=alert(1)\> \*\*ojo\*\* \`code\` \# título'),
    'test_correo_markdown: imágenes, HTML, énfasis y código quedan escapados (se ven tal cual)');
ok(str_contains($d, "\n1\\. uno\n\\+ dos\n\\- tres\n\\===\n2\\) cuatro\n"), 'test_correo_markdown: listas y subrayados a principio de línea también');
ok(str_contains($d, 'presupuesto antes del viernes. Acá'), 'test_correo_markdown: un punto en medio de la línea no se toca');

// ---- test_correo_remitente_ajeno ----
$antes = $cuenta('card');
igual(null, correo_tablero_procesar($msg('ajeno')), 'test_correo_remitente_ajeno: no devuelve tarjeta');
igual([$antes, 'remitente_ajeno'], [$cuenta('card'), $resultado('<ajeno-1@otro.example>')], 'test_correo_remitente_ajeno: no crea nada y lo anota');
igual(0, $cuenta('correo_cola'), 'test_correo_remitente_ajeno: no se contesta (no rebota spam)');
igual(null, correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<u4-1@x.com>', 'U2@x.com' => 'u4@x.com'])),
    'test_correo_remitente_ajeno: un usuario sin membresía tampoco');
igual('sin_permiso', $resultado('<u4-1@x.com>'), 'test_correo_remitente_ajeno: anotado sin_permiso');

// ---- test_correo_falsificado (P21) ----
igual(null, correo_tablero_procesar($msg('falsificado')), 'test_correo_falsificado: From de un editor sin SPF/DMARC no crea nada');
igual([$antes, 'no_autenticado'], [$cuenta('card'), $resultado('<falso-1@x.com>')], 'test_correo_falsificado: anotado no_autenticado');
/** El texto.eml (dmarc=pass de verdad) con un Message-ID propio y el reemplazo por regex pedido. */
$variante = function (string $id, string $patron, string $por) use ($eml) {
    $c = preg_replace($patron, $por, $eml('texto', ['<texto-1@x.com>' => "<$id@x.com>"]), 1, $n);
    ok($n === 1, "test_correo_falsificado: el caso $id se armó");
    return correo_tablero_mensaje($c);
};
$rechaza = function (array $m, string $caso) use ($resultado) {
    igual([null, 'no_autenticado'], [correo_tablero_procesar($m), $resultado($m['messageId'])], "test_correo_falsificado: $caso");
};
$rechaza($variante('sinsello', '/^ARC-Seal:.*?(?=^ARC-Authentication-Results)/ms', ''), 'sin ARC-Seal de Google se rechaza');
$rechaza($variante('otrosello', '/d=google\.com; s=arc/', 'd=evil.com; s=arc'), 'un ARC-Seal que no es de google.com no vale');
$rechaza($variante('otroi', '/^ARC-Seal: i=1/m', 'ARC-Seal: i=2'), 'ARC-Seal y ARC-Authentication-Results con distinto i= no valen');
$rechaza($variante('sinar', '/^Authentication-Results: mx\.google\.com;.*?(?=^Received: from \[10)/ms', ''),
    'sin el Authentication-Results de Google (el siguiente está debajo de otro Received, lo escribió el remitente)');
$rechaza($variante('arfalla', '/(Received-SPF:.*?\n)(Authentication-Results: mx\.google\.com;.*?)dmarc=pass/s', '$1$2dmarc=fail'),
    'si el Authentication-Results de Google no coincide con el ARC (dmarc=fail) se rechaza');
$rechaza($variante('sinrecibido', '/^Received: from mail\.x\.com.*?(?=^Received-SPF)/ms', ''),
    'sin el "Received … by mx.google.com" no hay bloque de Google');
// El remitente agrega su propio bloque "de Google" con pass: queda debajo del Received real de Gmail y no cuenta.
$falso = "ARC-Seal: i=1; a=rsa-sha256; cv=none; d=google.com; s=arc; b=x\r\nARC-Authentication-Results: i=1; mx.google.com; dmarc=pass header.from=x.com\r\n"
    . "Received: from x by mx.google.com with ESMTPS id z\r\nAuthentication-Results: mx.google.com; dmarc=pass header.from=x.com\r\nFrom: Usuario Dos <u2@x.com>";
$rechaza(correo_tablero_mensaje(str_replace("From: Usuario Dos <u2@x.com>", $falso,
    $eml('falsificado', ['<falso-1@x.com>' => '<falso-2@x.com>']))), 'un bloque "de Google" escrito por el remitente no cuenta');
// Gmail copia el MAIL FROM en el comentario del spf: una parte local entre comillas descalabra los comentarios.
$mf = '"a)b; dmarc=pass header.from=x.com (c"@evil.com';
$inyectado = "mx.google.com;\r\n       dkim=pass header.i=@evil.com header.s=s1 header.b=AbCd;\r\n"
    . "       spf=pass (google.com: domain of $mf designates 1.2.3.4 as permitted sender) smtp.mailfrom=$mf";
$c = $eml('texto', ['<texto-1@x.com>' => '<inyeccion-1@x.com>']);
$c = preg_replace('/^ARC-Authentication-Results: i=1; mx\.google\.com;.*?(?=^Return-Path)/ms', "ARC-Authentication-Results: i=1; $inyectado\r\n", $c, 1, $n1);
$c = preg_replace('/^Authentication-Results: mx\.google\.com;.*?(?=^Received: from \[10)/ms', "Authentication-Results: $inyectado\r\n", $c, 1, $n2);
ok($n1 === 1 && $n2 === 1, 'test_correo_falsificado: el caso de inyección por el comentario del spf se armó');
$rechaza(correo_tablero_mensaje($c), 'un ";dmarc=pass" metido en la parte local que Gmail repite en el comentario del spf no cuenta');
igual(false, correo_autenticado('mx.google.com; dmarc=pass header.from=x.com; spf=pass smtp.mailfrom="a"@x.com', 'x.com'),
    'test_correo_falsificado: con comillas en cualquier lado no se confía');
igual(false, correo_autenticado('mx.google.com; dmarc=pass header.from=x.com\\', 'x.com'), 'test_correo_falsificado: con "\\" tampoco');
// Gmail pone entre comillas el header.b de DKIM cuando el pedazo de firma trae "/" o "+" (caso real del 01/12/2026:
// correo interno de intellihelp.tech con dkim=permerror y dmarc=pass por SPF). Eso no es una inyección.
$real = 'mx.google.com; dkim=permerror (no key for signature) header.i=@intellihelp.tech header.s=google header.b="SNc5/Ar4"; arc=pass (i=1); spf=pass (google.com: domain of bsierra@intellihelp.tech designates 209.85.220.41 as permitted sender) smtp.mailfrom=bsierra@intellihelp.tech; dmarc=pass (p=NONE sp=NONE dis=NONE) header.from=intellihelp.tech; dara=neutral header.i=@intellihelp.tech';
igual(true, correo_autenticado($real, 'intellihelp.tech'), 'test_correo_header_b_entre_comillas: el header.b en base64 entre comillas no rechaza un dmarc=pass real');
igual(true, correo_autenticado('mx.google.com; dkim=pass header.i=@x.com header.b="ab+c/d="; dmarc=pass header.from=x.com', 'x.com'),
    'test_correo_header_b_entre_comillas: también con dkim=pass y "+" o "="');
igual(false, correo_autenticado('mx.google.com; dkim=pass header.b="a;b"; dmarc=pass header.from=x.com', 'x.com'),
    'test_correo_header_b_entre_comillas: entre comillas sólo se acepta base64 (con ";" se rechaza)');
igual(false, correo_autenticado('mx.google.com; dkim=pass header.b="ab"; dmarc=pass header.from=x.com; spf=pass smtp.mailfrom="a"@x.com', 'x.com'),
    'test_correo_header_b_entre_comillas: otras comillas en el mismo AR siguen rechazando');
igual(false, correo_autenticado('mx.google.com; spf=pass (google.com: domain of "x header.b="ab"@evil.com) smtp.mailfrom=a@x.com; dmarc=pass header.from=x.com', 'x.com'),
    'test_correo_header_b_entre_comillas: un header.b falso dentro del comentario del spf no habilita comillas');
igual($antes, $cuenta('card'), 'test_correo_falsificado: ninguna tarjeta');

// ---- test_correo_reclamo_despues_de_autenticar (una copia falsa no bloquea la de verdad) ----
$falsa = $msg('falsificado', ['<falso-1@x.com>' => '<mismo-1@x.com>']);
igual(null, correo_tablero_procesar($falsa), 'test_correo_reclamo: la copia falsificada no crea nada');
igual(null, correo_tablero_procesar($falsa), 'test_correo_reclamo: ni la segunda vez');
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<mismo-1@x.com>']));
ok(is_string($id), 'test_correo_reclamo: el correo de verdad con el mismo Message-ID crea la tarjeta igual');
igual(['no_autenticado', 'no_autenticado', 'ok'],
    array_column(q("SELECT resultado FROM x_correo_procesado WHERE message_id = '<mismo-1@x.com>' ORDER BY resultado = 'ok', clave")->fetchAll(), 'resultado'),
    'test_correo_reclamo: los rechazos quedan anotados aparte (clave al azar) y el bueno con su clave');
igual(null, correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<mismo-1@x.com>'])), 'test_correo_reclamo: el bueno sigue siendo idempotente');
igual(0, $cuenta('card', "name = 'Tarjeta trucha'"), 'test_correo_reclamo: la falsa nunca creó tarjeta');
$antes = $cuenta('card');

// ---- test_correo_remitente (From con trampas: P21 / revisión) ----
foreach (['from_comillas' => '<comillas-1@otro.example>', 'from_comentario' => '<comentario-1@otro.example>'] as $caso => $mid) {
    $m = $msg($caso);
    igual('extrano@otro.example', $m['de'], "test_correo_remitente: $caso: el remitente es la dirección real, no la del nombre o comentario");
    igual([null, 'remitente_ajeno'], [correo_tablero_procesar($m), $resultado($mid)], "test_correo_remitente: $caso: no crea nada como Usuario Dos");
}
$from = fn(string $v) => correo_remitente("To: x@y.com\r\nFrom: $v\r\nSubject: s");
igual('u2@x.com', $from('"Usuario, Dos (x)" <U2@x.com>'), 'test_correo_remitente: comas y paréntesis dentro de comillas no confunden');
igual('u2@x.com', $from('=?UTF-8?Q?Usuario_Dos?= <u2@x.com> (trabajo)'), 'test_correo_remitente: nombre codificado y comentario al final');
igual(null, $from('u2@x.com, extrano@otro.example'), 'test_correo_remitente: dos casillas se rechazan');
igual(null, $from('Equipo: u2@x.com;'), 'test_correo_remitente: un grupo se rechaza');
igual(null, $from('Equipo:;'), 'test_correo_remitente: un grupo vacío se rechaza');
igual(null, $from('<u2@x.com> <extrano@otro.example>'), 'test_correo_remitente: dos <…> se rechazan');
igual(null, $from('<u2@x.com> extrano@otro.example'), 'test_correo_remitente: el <…> tiene que ser lo último');
igual(null, $from('"sin cerrar <u2@x.com>'), 'test_correo_remitente: comillas sin cerrar se rechazan');
igual(null, $from('extrano@otro.example (<u2@x.com>'), 'test_correo_remitente: paréntesis sin cerrar se rechaza');
igual(null, $from('"x"@x.com'), 'test_correo_remitente: parte local entre comillas se rechaza (ante la duda, no)');
igual(null, correo_remitente("From: u2@x.com\r\nFrom: extrano@otro.example\r\n"), 'test_correo_remitente: dos From se rechazan');
igual(null, correo_remitente("To: u2@x.com\r\n"), 'test_correo_remitente: sin From, nada');
igual(null, correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<dosfrom-1@x.com>', 'From: Usuario Dos <U2@x.com>' => "From: Usuario Dos <U2@x.com>\r\nFrom: otro@x.com"])),
    'test_correo_remitente: con dos From no crea nada');
igual('remitente_invalido', $resultado('<dosfrom-1@x.com>'), 'test_correo_remitente: anotado remitente_invalido');

// ---- test_correo_autenticacion ----
$ar = fn(string $resto) => "mx.google.com; $resto";
igual(true, correo_autenticado($ar('dmarc=pass (p=NONE) header.from=x.com'), 'x.com'), 'test_correo_autenticacion: dmarc=pass alineado');
igual(false, correo_autenticado($ar('dmarc=pass header.from=otro.com'), 'x.com'), 'test_correo_autenticacion: dmarc=pass de otro dominio no');
igual(true, correo_autenticado($ar('dkim=pass header.i=@x.com; spf=pass smtp.mailfrom=a@x.com'), 'x.com'),
    'test_correo_autenticacion: sin dmarc, spf y dkim alineados alcanzan');
igual(false, correo_autenticado($ar('dkim=pass header.i=@x.com; spf=pass smtp.mailfrom=a@x.com; dmarc=none header.from=x.com'), 'x.com'),
    'test_correo_autenticacion: con un dmarc que no es pass (none), no');
igual(false, correo_autenticado($ar('dmarc=fail header.from=x.com; dmarc=pass header.from=x.com'), 'x.com'), 'test_correo_autenticacion: dmarc repetido no');
igual(false, correo_autenticado($ar('spf=pass smtp.mailfrom=a@x.com; spf=fail smtp.mailfrom=a@x.com; dkim=pass header.d=x.com'), 'x.com'),
    'test_correo_autenticacion: spf repetido no');
igual(true, correo_autenticado($ar('dkim=pass header.d=mailer.example; dkim=pass header.d=x.com; spf=pass smtp.mailfrom=a@x.com'), 'x.com'),
    'test_correo_autenticacion: dkim repetido sí (varias firmas)');
igual(false, correo_autenticado($ar('spf=fail smtp.mailfrom="a;dmarc=pass header.from=x.com"@evil.com'), 'x.com'),
    'test_correo_autenticacion: un ";dmarc=pass" dentro de una parte local entre comillas no cuenta');
igual(false, correo_autenticado($ar('spf=fail smtp.mailfrom="a\";dmarc=pass header.from=x.com"@evil.com'), 'x.com'),
    'test_correo_autenticacion: ni con comillas escapadas');
igual(false, correo_autenticado($ar('dmarc=pass header.from=x.com (comentario sin cerrar'), 'x.com'), 'test_correo_autenticacion: paréntesis sin cerrar no');
igual(false, correo_autenticado($ar('dmarc=pass header.from=x.com) x'), 'x.com'), 'test_correo_autenticacion: paréntesis suelto no');
igual(false, correo_autenticado($ar('dmarc=pass header.from=x.com "sin cerrar'), 'x.com'), 'test_correo_autenticacion: comillas sin cerrar no');
igual(true, correo_autenticado($ar('dmarc=pass ((anidado) header.from=evil.com; spf=fail) header.from=x.com'), 'x.com'),
    'test_correo_autenticacion: comentarios anidados se quitan enteros');
igual(false, correo_autenticado($ar('spf=pass smtp.mailfrom=a@x.com; dkim=fail header.i=@x.com'), 'x.com'),
    'test_correo_autenticacion: sólo spf no alcanza');
igual(false, correo_autenticado($ar('dkim=pass header.d=evil.com; spf=pass smtp.mailfrom=a@x.com'), 'x.com'),
    'test_correo_autenticacion: dkim de otro dominio no');
igual(false, correo_autenticado('mx.evil.com; dmarc=pass header.from=x.com', 'x.com'), 'test_correo_autenticacion: otro autenticador no cuenta');
igual(false, correo_autenticado($ar('dmarc=pass (header.from=x.com) header.from=evil.com'), 'x.com'),
    'test_correo_autenticacion: lo que está entre paréntesis (comentarios) no cuenta');

// ---- test_correo_token_invalido ----
$antes = $cuenta('card');
igual(null, correo_tablero_procesar($msg('texto', [CT_TOKEN => 'ffffffffffffffff', '<texto-1@x.com>' => '<tok-1@x.com>'])),
    'test_correo_token_invalido: token que no es de ningún tablero');
igual('token_invalido', $resultado('<tok-1@x.com>'), 'test_correo_token_invalido: anotado');
igual(null, correo_tablero_procesar($msg('texto', ['ithos+t' => 'otra+t', '<texto-1@x.com>' => '<tok-2@x.com>'])),
    'test_correo_token_invalido: el token con otra casilla no sirve');
igual(null, correo_tablero_procesar($msg('texto', ['ithos+t' . CT_TOKEN => 'ithos', '<texto-1@x.com>' => '<tok-3@x.com>'])),
    'test_correo_token_invalido: un correo a la casilla de ITHOS (sin +t) no se toca');
igual(null, $resultado('<tok-3@x.com>'), 'test_correo_token_invalido: ni se anota');
igual($antes, $cuenta('card'), 'test_correo_token_invalido: nada creado');

// ---- test_correo_lector_no_crea ----
igual(null, correo_tablero_procesar($msg('texto', ['U2@x.com' => 'u3@x.com', '<texto-1@x.com>' => '<viewer-1@x.com>'])),
    'test_correo_lector_no_crea: un viewer no crea tarjetas');
igual([$antes, 'sin_permiso'], [$cuenta('card'), $resultado('<viewer-1@x.com>')], 'test_correo_lector_no_crea: nada creado');
q('UPDATE user_account SET is_deactivated = 1 WHERE id = 2');
igual(null, correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<desact-1@x.com>'])), 'test_correo_lector_no_crea: un usuario desactivado tampoco');
q('UPDATE user_account SET is_deactivated = 0 WHERE id = 2');

// ---- test_correo_lista_elegida ----
q('UPDATE x_tablero SET correo_lista_id = 201 WHERE board_id = 100');
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<lista-1@x.com>']));
igual('201', (string)qv('SELECT list_id FROM card WHERE id = ?', [$id ?? 0]), 'test_correo_lista_elegida: va a la lista elegida');
q('UPDATE x_tablero SET correo_lista_id = 204 WHERE board_id = 100');
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<lista-2@x.com>']));
igual('200', (string)qv('SELECT list_id FROM card WHERE id = ?', [$id ?? 0]), 'test_correo_lista_elegida: si la elegida no es activa, a la primera activa');
q('UPDATE x_tablero SET correo_lista_id = 290 WHERE board_id = 100');
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<lista-3@x.com>']));
igual('200', (string)qv('SELECT list_id FROM card WHERE id = ?', [$id ?? 0]), 'test_correo_lista_elegida: una lista de otro tablero no cuenta');
q('UPDATE x_tablero SET correo_lista_id = NULL WHERE board_id = 100');

// ---- test_correo_adjunto_grande ----
$GLOBALS['_config_app']['subidas'] = ['max_bytes' => 20];
$id = correo_tablero_procesar($msg('adjunto_pdf', ['<pdf-1@x.com>' => '<pdf-2@x.com>']));
igual([true, 0], [is_string($id), $cuenta('attachment', 'card_id = ?', [$id ?? 0])],
    'test_correo_adjunto_grande: un adjunto más grande que el límite de subidas se saltea; la tarjeta se crea igual');
unset($GLOBALS['_config_app']['subidas']);

// ---- test_correo_sin_asunto ----
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<asunto-1@x.com>',
    'Subject: =?UTF-8?Q?Revisar_el_presupuesto_de_dise=C3=B1o?=' => 'Subject:   ']));
igual('(sin asunto)', qv('SELECT name FROM card WHERE id = ?', [$id ?? 0]), 'test_correo_sin_asunto: nombre por defecto');

// ---- test_correo_direccion (xBoard.emailAddress y la ruta de regenerar) ----
igual(CT_DIRECCION, x_direccion_correo(CT_TOKEN), 'test_correo_direccion: casilla + "+t<token>"');
igual(null, x_direccion_correo(null), 'test_correo_direccion: sin token, sin dirección');
$GLOBALS['_config_app']['imap']['activo'] = false;
igual(null, x_direccion_correo(CT_TOKEN), 'test_correo_direccion: con imap.activo = false no hay dirección');
$r = fx_llamar('GET', '/api/x/boards/100', 2);
$xb = $r->cuerpo['included']['xBoards'][0] ?? [];
igual([false, true, true, null], [$xb['emailAvailable'] ?? null, $xb['emailEnabled'] ?? null, array_key_exists('emailAddress', $xb), $xb['emailAddress'] ?? null],
    'test_correo_direccion: apagado en el servidor: emailAvailable false y sin dirección (el token queda guardado)');
igual(422, fx_llamar('PATCH', '/api/x/boards/101', 2, ['emailEnabled' => true])->status, 'test_correo_direccion: apagado no se puede activar');
$GLOBALS['_config_app']['imap']['activo'] = true;
igual(403, fx_llamar('PATCH', '/api/x/boards/100', 3, ['emailEnabled' => true])->status, 'test_correo_direccion: un viewer no lo activa');
$r = fx_llamar('PATCH', '/api/x/boards/101', 2, ['emailEnabled' => true]);
$dir = $r->cuerpo['item']['emailAddress'] ?? '';
ok($r->status === 200 && (bool)preg_match('/^ithos\+t[0-9a-f]{16}@intellihelp\.tech$/', $dir), 'test_correo_direccion: el editor lo activa y recibe la dirección');
igual([true, true], [$r->cuerpo['item']['emailEnabled'] ?? null, $r->cuerpo['item']['emailAvailable'] ?? null], 'test_correo_direccion: emailEnabled');
$r = fx_llamar('POST', '/api/x/boards/101/email/regenerate', 2);
ok($r->status === 200 && ($r->cuerpo['item']['emailAddress'] ?? $dir) !== $dir, 'test_correo_direccion: regenerar cambia la dirección');
igual(1, $cuenta('cambio', "evento = 'xBoardUpdate' AND datos LIKE ?", ['%' . ($r->cuerpo['item']['emailAddress'] ?? 'zz') . '%']),
    'test_correo_direccion: el cambio llega por /changes');
$r = fx_llamar('PATCH', '/api/x/boards/101', 2, ['emailListId' => '200']);
igual(404, $r->status, 'test_correo_direccion: lista de otro tablero 404');
$r = fx_llamar('PATCH', '/api/x/boards/101', 2, ['emailListId' => '290']);
igual([200, '290'], [$r->status, $r->cuerpo['item']['emailListId'] ?? null], 'test_correo_direccion: elegir la lista destino');
$r = fx_llamar('PATCH', '/api/x/boards/101', 2, ['emailEnabled' => false]);
igual([200, false, true, null], [$r->status, $r->cuerpo['item']['emailEnabled'] ?? null, array_key_exists('emailAddress', $r->cuerpo['item'] ?? []), $r->cuerpo['item']['emailAddress'] ?? null],
    'test_correo_direccion: desactivar borra la dirección');
igual(null, qv('SELECT correo_token FROM x_tablero WHERE board_id = 101'), 'test_correo_direccion: sin token en la base');
igual(422, fx_llamar('POST', '/api/x/boards/101/email/regenerate', 2)->status, 'test_correo_direccion: regenerar desactivado 422');
igual(404, fx_llamar('POST', '/api/x/boards/101/email/regenerate', 4)->status, 'test_correo_direccion: no miembro 404');

// ---- test_correo_leer (buzón falso: nada se marca, sólo se lee lo dirigido al tablero) ----
class BuzonFalso implements XimapBuzon {
    public array $llamadas = [];
    public int $validez = 7;
    /** @param array<int,string> $mensajes uid => crudo */
    public function __construct(public array $mensajes) {}
    public function uidvalidity(): int { $this->llamadas[] = 'uidvalidity'; return $this->validez; }
    public function buscar(string $direccion, int $desdeUid, ?string $desde): array {
        $this->llamadas[] = "buscar $direccion $desdeUid " . ($desde === null ? '-' : 'since');
        // Como un servidor descuidado: devuelve también lo que no es para esa dirección (el cliente tiene que filtrar).
        return array_values(array_filter(array_keys($this->mensajes), fn($u) => $u >= $desdeUid));
    }
    public array $tamanos = [];
    public array $ilegibles = [];
    public function cabeceras(int $uid): array {
        $this->llamadas[] = "cabeceras $uid";
        if (in_array($uid, $this->ilegibles, true)) { return ['cabeceras' => '', 'tamano' => 0, 'ilegible' => true]; }
        return ['cabeceras' => ximap_mime_separar($this->mensajes[$uid])[0], 'tamano' => $this->tamanos[$uid] ?? strlen($this->mensajes[$uid]),
                'ilegible' => false];
    }
    public function mensaje(int $uid, int $maxBytes): ?string { $this->llamadas[] = "mensaje $uid"; return $this->mensajes[$uid]; }
    public function cerrar(): void { $this->llamadas[] = 'cerrar'; }
}
$deIthos = "Delivered-To: ithos@intellihelp.tech\r\nFrom: cliente@otro.example\r\nTo: ithos@intellihelp.tech\r\nSubject: Consulta\r\nMessage-ID: <ithos-1@otro.example>\r\n\r\nHola ITHOS";
$buzon = new BuzonFalso([
    5 => $deIthos,
    6 => $eml('texto', ['<texto-1@x.com>' => '<leer-1@x.com>']),
    8 => $eml('cita', ['<cita-1@x.com>' => '<leer-2@x.com>']),
]);
$abrio = 0;
$abrir = function (array $cfg) use ($buzon, &$abrio) { $abrio++; return $buzon; };
$antes = $cuenta('card');
$GLOBALS['_config_app']['imap']['activo'] = false;
igual([0, 0], [correo_tablero_leer(null, $abrir), $abrio], 'test_correo_leer: con imap.activo = false no abre la casilla');
$GLOBALS['_config_app']['imap']['activo'] = true;
unset($GLOBALS['_config_app']['imap']['clave']);
igual([0, 0], [correo_tablero_leer(null, $abrir), $abrio], 'test_correo_leer: sin clave tampoco');
$GLOBALS['_config_app']['imap'] = $IMAP_CT;
igual(2, correo_tablero_leer(null, $abrir), 'test_correo_leer: crea las 2 tarjetas dirigidas al tablero');
igual($antes + 2, $cuenta('card'), 'test_correo_leer: 2 tarjetas nuevas');
igual('buscar ' . CT_DIRECCION . ' 1 since', $buzon->llamadas[1] ?? null, 'test_correo_leer: busca por la dirección del tablero (la primera vez, con SINCE)');
ok(!in_array('mensaje 5', $buzon->llamadas, true), 'test_correo_leer: el mensaje de ITHOS no se baja (sólo sus cabeceras para descartarlo)');
igual(null, $resultado('<ithos-1@otro.example>'), 'test_correo_leer: ni se anota');
igual(['8', '7'], [qv("SELECT valor FROM x_cursor WHERE nombre = 'imap_uid'"), qv("SELECT valor FROM x_cursor WHERE nombre = 'imap_uidvalidity'")],
    'test_correo_leer: guarda el último UID y el UIDVALIDITY');
igual('cerrar', end($buzon->llamadas), 'test_correo_leer: cierra la sesión');
$buzon->llamadas = [];
igual(0, correo_tablero_leer(null, $abrir), 'test_correo_leer: otra corrida sin nada nuevo no crea nada');
igual('buscar ' . CT_DIRECCION . ' 9 -', $buzon->llamadas[1] ?? null, 'test_correo_leer: sigue desde el UID guardado, sin SINCE');
$buzon->validez = 8;
$buzon->llamadas = [];
igual(0, correo_tablero_leer(null, $abrir), 'test_correo_leer: con otro UIDVALIDITY relee todo pero no duplica (Message-ID)');
igual('buscar ' . CT_DIRECCION . ' 1 since', $buzon->llamadas[1] ?? null, 'test_correo_leer: y vuelve a empezar desde 1');
q('UPDATE x_tablero SET correo_token = NULL');
$abrio = 0;
igual([0, 0], [correo_tablero_leer(null, $abrir), $abrio], 'test_correo_leer: sin tableros con correo no abre la casilla');
q('UPDATE x_tablero SET correo_token = ? WHERE board_id = 100', [CT_TOKEN]);
igual(0, correo_tablero_leer(microtime(true) - 1, $abrir), 'test_correo_leer: pasado el plazo no procesa nada');

// ---- test_correo_leer_veneno (cabeceras y tamaño primero; el cuerpo, sólo si pasa todo y cabe) ----
$buzon->mensajes = [
    20 => $eml('ajeno', ['<ajeno-1@otro.example>' => '<veneno-1@otro.example>']),   // remitente ajeno: no se baja
    21 => $eml('texto', ['<texto-1@x.com>' => '<veneno-2@x.com>']),                  // enorme según RFC822.SIZE
    22 => $eml('texto', ['<texto-1@x.com>' => '<veneno-3@x.com>']),                  // no alcanza la memoria
    23 => $eml('texto', ['<texto-1@x.com>' => '<veneno-4@x.com>']),                  // bien
];
// En esta corrida las subidas pueden ser de 1 TB y la memoria es de 1 GB: 21 no cabe en el tope; 22 (512 MB) cabe en el
// tope pero no en la memoria (×CORREO_FACTOR_MEMORIA).
$memoria = ini_get('memory_limit');
ini_set('memory_limit', '1G');
$GLOBALS['_config_app']['subidas'] = ['max_bytes' => 1 << 40];
$buzon->tamanos = [21 => correo_max_bytes() + 1, 22 => 512 * 1048576];
$buzon->llamadas = [];
igual(1, correo_tablero_leer(null, $abrir), 'test_correo_leer_veneno: sólo crea la del mensaje sano');
unset($GLOBALS['_config_app']['subidas']);
ini_set('memory_limit', (string)$memoria);
igual(['mensaje 23'], array_values(array_filter($buzon->llamadas, fn($l) => str_starts_with($l, 'mensaje'))),
    'test_correo_leer_veneno: baja sólo el cuerpo del mensaje que pasó todo');
igual(['remitente_ajeno', 'muy_grande', 'sin_memoria', 'ok'],
    [$resultado('<veneno-1@otro.example>'), $resultado('<veneno-2@x.com>'), $resultado('<veneno-3@x.com>'), $resultado('<veneno-4@x.com>')],
    'test_correo_leer_veneno: cada uno anotado');
ok(correo_max_bytes() < (int)(subida_max_bytes() * 1.5), 'test_correo_leer_veneno: el tope es ≈ el de una subida en base64');
// Un mensaje que rompe al procesarse no se reintenta: el UID avanza y queda reclamado antes de bajar el cuerpo.
$roto = new class([30 => $eml('texto', ['<texto-1@x.com>' => '<veneno-5@x.com>'])]) extends BuzonFalso {
    public function mensaje(int $uid, int $maxBytes): ?string { throw new RuntimeException('IMAP: se cortó la conexión'); }
};
$roto->validez = 8;
$falla = null;
try { correo_tablero_leer(null, fn() => $roto); } catch (RuntimeException $e) { $falla = $e->getMessage(); }
igual(['IMAP: se cortó la conexión', '30', 'procesando'], [$falla, x_cursor_leer('imap_uid'), $resultado('<veneno-5@x.com>')],
    'test_correo_leer_veneno: un error de la casilla corta la corrida, pero el UID ya avanzó y el mensaje quedó reclamado');
igual('cerrar', end($roto->llamadas), 'test_correo_leer_veneno: y cierra la sesión igual');
igual(0, correo_tablero_leer(null, fn() => $roto), 'test_correo_leer_veneno: la corrida siguiente no lo reintenta');

// ---- test_correo_cabeceras_ilegibles (no traban la casilla) ----
$ileg = new BuzonFalso([40 => $eml('texto', ['<texto-1@x.com>' => '<ileg-1@x.com>']), 41 => $eml('texto', ['<texto-1@x.com>' => '<ileg-2@x.com>'])]);
$ileg->validez = 8;
$ileg->ilegibles = [40];
igual(1, correo_tablero_leer(null, fn() => $ileg), 'test_correo_cabeceras_ilegibles: saltea el ilegible y procesa el siguiente');
igual(['41', 'cabeceras_ilegibles', 'ok'], [x_cursor_leer('imap_uid'), qv("SELECT resultado FROM x_correo_procesado WHERE message_id = 'uid:8:40'"), $resultado('<ileg-2@x.com>')],
    'test_correo_cabeceras_ilegibles: el UID avanza y el ilegible queda anotado');
ok(!in_array('mensaje 40', $ileg->llamadas, true), 'test_correo_cabeceras_ilegibles: del ilegible no se baja nada más');
// Si leer las cabeceras tira (conexión caída), el UID ya avanzó: no se queda trabado en ese mensaje.
$caido = new class([50 => $eml('texto')]) extends BuzonFalso {
    public function cabeceras(int $uid): array { throw new RuntimeException('IMAP: no se pudieron leer las cabeceras'); }
};
$caido->validez = 8;
try { correo_tablero_leer(null, fn() => $caido); } catch (RuntimeException) {}
igual('50', x_cursor_leer('imap_uid'), 'test_correo_cabeceras_ilegibles: con la conexión caída el UID igual avanzó');

// ---- test_correo_dos_tableros ----
q('INSERT INTO x_tablero (board_id, correo_token) VALUES (101, ?) ON DUPLICATE KEY UPDATE correo_token = VALUES(correo_token)', ['0123456789abcdef']);
$antes = $cuenta('card');
$id = correo_tablero_procesar($msg('texto', ['<texto-1@x.com>' => '<dos-1@x.com>',
    'To: Tablero <ithos+t' . CT_TOKEN . '@intellihelp.tech>' => 'To: ithos+t' . CT_TOKEN . '@intellihelp.tech, ithos+t0123456789abcdef@intellihelp.tech']));
igual([true, $antes + 2, 1, 1], [is_string($id), $cuenta('card'), $cuenta('card', "board_id = 100 AND name = 'Revisar el presupuesto de diseño' AND id = ?", [$id ?? 0]),
    $cuenta('card', "board_id = 101 AND list_id = 290")], 'test_correo_dos_tableros: una tarjeta en cada tablero (devuelve la primera)');
q('UPDATE x_tablero SET correo_token = NULL WHERE board_id = 101');

// ---- test_correo_purga ----
q("INSERT INTO x_correo_procesado (clave, message_id, resultado, created_at) VALUES (?, 'viejo', 'ok', UTC_TIMESTAMP(3) - INTERVAL 91 DAY)", [str_repeat('a', 64)]);
$n = $cuenta('x_correo_procesado');
igual([1, $n - 1], [correo_purgar(), $cuenta('x_correo_procesado')], 'test_correo_purga: borra sólo lo de más de 90 días');
ok(str_contains((string)file_get_contents(__DIR__ . '/../app/web/app/cron.php'), "'correo_purgar'"), 'test_correo_purga: cron_purgas la llama');

// ---- test_correo_cron ----
$GLOBALS['_config_app']['imap']['activo'] = false;
$r = cron_correr(new DateTimeImmutable('now', new DateTimeZone('UTC')), 'correo_tablero');
igual(0, $r['correo_tablero'] ?? null, 'test_correo_cron: la tarea existe y, apagada, no hace nada');
igual('correo_tablero', CRON_TAREAS[count(CRON_TAREAS) - 1], 'test_correo_cron: va última (después del backup y la salud)');
$GLOBALS['_config_app']['imap'] = $IMAP_CT;

// ---- test_ximap_socket (servidor IMAP guionado: comandos de sólo lectura) ----
final class ImapGuion {
    public static array $escrito = [];
    public static array $mensajes = [];
    private string $salida = "* OK [CAPABILITY IMAP4rev1] Gimap ready\r\n";
    public $context;
    public function stream_open($path, $mode, $options, &$opened): bool { return true; }
    public function stream_write(string $data): int {
        foreach (preg_split("/\r\n/", $data, -1, PREG_SPLIT_NO_EMPTY) as $linea) {
            self::$escrito[] = $linea;
            [$tag, $cmd] = explode(' ', $linea, 2) + [1 => ''];
            $this->salida .= self::responder($tag, $cmd);
        }
        return strlen($data);
    }
    private static function responder(string $tag, string $cmd): string {
        if (str_starts_with($cmd, 'CAPABILITY')) { return "* CAPABILITY IMAP4rev1 X-GM-EXT-1 UIDPLUS\r\n$tag OK Thats all she wrote!\r\n"; }
        if (str_starts_with($cmd, 'EXAMINE')) { return "* 3 EXISTS\r\n* OK [UIDVALIDITY 42] UIDs valid.\r\n$tag OK [READ-ONLY] INBOX selected.\r\n"; }
        if (str_starts_with($cmd, 'UID SEARCH')) { return "* SEARCH 4 9\r\n$tag OK SEARCH completed\r\n"; }
        if (preg_match('/^UID FETCH (\d+) \(RFC822\.SIZE\)/', $cmd, $m)) {
            return "* 1 FETCH (UID {$m[1]} RFC822.SIZE " . strlen(self::$mensajes[(int)$m[1]]) . ")\r\n$tag OK Success\r\n";
        }
        if (preg_match('/^UID FETCH (\d+) \(RFC822\.SIZE BODY\.PEEK\[HEADER\]\)/', $cmd, $m)) {
            $d = ximap_mime_separar(self::$mensajes[(int)$m[1]])[0] . "\r\n\r\n";
            return "* 1 FETCH (UID {$m[1]} RFC822.SIZE " . strlen(self::$mensajes[(int)$m[1]]) . " BODY[HEADER] {" . strlen($d) . "}\r\n$d)\r\n$tag OK Success\r\n";
        }
        if (preg_match('/^UID FETCH (\d+) \(BODY\.PEEK\[(HEADER)?\]\)/', $cmd, $m)) {
            $d = self::$mensajes[(int)$m[1]];
            if (($m[2] ?? '') === 'HEADER') { $d = ximap_mime_separar($d)[0] . "\r\n\r\n"; }
            return "* 1 FETCH (UID {$m[1]} BODY[" . ($m[2] ?? '') . "] {" . strlen($d) . "}\r\n$d)\r\n$tag OK Success\r\n";
        }
        return "$tag OK\r\n";
    }
    public function stream_read(int $n): string|false { $r = substr($this->salida, 0, $n); $this->salida = (string)substr($this->salida, $n); return $r; }
    public function stream_eof(): bool { return false; }
    public function stream_close(): void {}
    public function stream_set_option(int $o, int $a1, ?int $a2): bool { return false; }
}
stream_wrapper_register('imapguion', ImapGuion::class);
ImapGuion::$mensajes = [9 => $eml('texto')];
$s = new XimapSocket(fopen('imapguion://x', 'r+'), 'ithos@intellihelp.tech', 'cla"ve');
igual(42, $s->uidvalidity(), 'test_ximap_socket: UIDVALIDITY del EXAMINE');
igual([9], $s->buscar(CT_DIRECCION, 5, '01-Nov-2026'), 'test_ximap_socket: filtra los UID menores al pedido ("n:*" devuelve el último)');
$c = $s->cabeceras(9);
ok(str_starts_with($c['cabeceras'], 'Delivered-To: ' . CT_DIRECCION) && !str_contains($c['cabeceras'], 'Hola equipo'),
    'test_ximap_socket: cabeceras con BODY.PEEK[HEADER], sin el cuerpo');
igual(strlen($eml('texto')), $c['tamano'], 'test_ximap_socket: y el tamaño (RFC822.SIZE) en el mismo FETCH');
igual(false, $c['ilegible'], 'test_ximap_socket: legible');
ImapGuion::$mensajes[10] = 'X-Relleno: ' . str_repeat('a', XIMAP_BYTES_CABECERAS + 10) . "\r\n" . $eml('texto');
$c = $s->cabeceras(10);
igual([true, ''], [$c['ilegible'], $c['cabeceras']], 'test_ximap_socket: cabeceras de más de 256 KB: ilegible, sin tirar');
ok(str_starts_with((string)$s->cabeceras(9)['cabeceras'], 'Delivered-To:'), 'test_ximap_socket: y la conexión sigue sirviendo');
igual($eml('texto'), $s->mensaje(9, 1048576), 'test_ximap_socket: el mensaje entero (literal)');
igual(null, $s->mensaje(9, 100), 'test_ximap_socket: más grande que el tope: null sin bajarlo');
$s->cerrar();
$cmds = array_map(fn($l) => explode(' ', $l, 2)[1] ?? '', ImapGuion::$escrito);
igual('LOGIN "ithos@intellihelp.tech" "cla\"ve"', $cmds[0] ?? null, 'test_ximap_socket: LOGIN con la clave entrecomillada');
igual('EXAMINE "INBOX"', $cmds[2] ?? null, 'test_ximap_socket: INBOX en sólo lectura (EXAMINE, nunca SELECT)');
igual('UID SEARCH UID 5:* SINCE 01-Nov-2026 OR OR TO "' . CT_DIRECCION . '" CC "' . CT_DIRECCION . '" X-GM-RAW "deliveredto:' . CT_DIRECCION . '"',
    $cmds[3] ?? null, 'test_ximap_socket: búsqueda por destinatario (To, Cc y Delivered-To de Gmail)');
igual([], array_values(array_filter($cmds, fn($c) => (bool)preg_match('/\b(STORE|COPY|MOVE|EXPUNGE|SELECT|APPEND|DELETE)\b|BODY\[|RFC822(?!\.SIZE)/', $c))),
    'test_ximap_socket: ningún comando que marque, mueva o borre (y todo FETCH es PEEK)');
ok(!function_exists('imap_open') || function_exists('ximap_cmd'), 'test_ximap_socket: prefijo ximap_ sin chocar con la extensión imap');

// ---- test_ximap_partes ----
$p = ximap_mime_partes($eml('adjunto_pdf'), 10, 1000);
igual([1, 'application/pdf', 'factura noviembre.pdf'], [count($p['adjuntos']), $p['adjuntos'][0]['tipo'] ?? null, $p['adjuntos'][0]['nombre'] ?? null],
    'test_ximap_partes: adjunto con su tipo y nombre');
$p = ximap_mime_partes($eml('adjunto_pdf'), 10, 10)['adjuntos'];
igual([1, true, null], [count($p), array_key_exists('datos', $p[0] ?? []), $p[0]['datos'] ?? null], 'test_ximap_partes: más grande que el tope: datos null');
igual([], ximap_mime_partes($eml('adjunto_pdf'), 0)['adjuntos'], 'test_ximap_partes: tope de cantidad');
$muchas = "Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat("--b\r\nContent-Type: text/plain\r\n\r\nx\r\n", 5000) . "--b--\r\n";
$t0 = microtime(true);
$p = ximap_mime_partes($muchas, 1000);
ok(microtime(true) - $t0 < 2 && $p['texto'] === 'x', 'test_ximap_partes: 5000 partes se cortan en XIMAP_MAX_PARTES');
$r = ximap_cmd(fopen('imapguion://y', 'r+'), 'NOOP');   // saludo + respuesta
ImapGuion::$mensajes = [9 => $eml('texto')];
$f = fopen('imapguion://z', 'r+');
fgets($f);
$r = ximap_cmd($f, 'UID FETCH 9 (BODY.PEEK[])');
igual([1, false], [count($r['literales']), str_contains($r['crudo'] . implode('', $r['lineas']), 'Hola equipo')],
    'test_ximap_cmd: el literal se guarda una sola vez (no también en crudo ni en lineas)');
