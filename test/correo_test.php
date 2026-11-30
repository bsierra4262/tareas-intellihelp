<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/correo/smtp.php';
require_once __DIR__ . '/../app/web/app/correo/enviar.php';
require_once __DIR__ . '/../app/web/app/recordatorios.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());
$logPrevio = ini_get('error_log');
ini_set('error_log', sys_get_temp_dir() . '/correo_test_errores.log');   // los fallos esperados de la cola no ensucian la salida

// ============================================================
//  Correo por SMTP (smtp.php, enviar.php) y recordatorios de vencimiento (recordatorios.php).
//  Ninguna prueba abre un socket: el servidor es un objeto falso que guarda lo que recibe.
// ============================================================

/** Servidor SMTP falso. $falla = [comando(prefijo) => respuesta] para forzar errores (p. ej. la clave: 'PASS' => '535 ...'). */
final class SmtpFalso {
    public array $comandos = [];      // líneas recibidas fuera de DATA
    public string $datos = '';        // lo que se recibió en DATA, con el terminador
    public bool $cifrado = false;
    private array $salida = ["220 falso ESMTP\r\n"];
    private bool $enDatos = false;
    private int $authPaso = 0;

    public function __construct(private array $falla = [], public string $tlsOk = 'si') {}

    public function leer_linea(): ?string {
        if ($this->salida === []) { return null; }
        $todo = array_shift($this->salida);   // una respuesta puede traer varias líneas
        $fin = strpos($todo, "\r\n") + 2;
        if ($fin < strlen($todo)) { array_unshift($this->salida, substr($todo, $fin)); }
        return substr($todo, 0, $fin);
    }
    public function cifrar(): bool { $this->cifrado = $this->tlsOk === 'si'; return $this->cifrado; }

    public function escribir(string $s): void {
        if ($this->enDatos) {
            $this->datos .= $s;
            if (str_ends_with($this->datos, "\r\n.\r\n")) { $this->enDatos = false; $this->salida[] = "250 2.0.0 OK\r\n"; }
            return;
        }
        $cmd = rtrim($s, "\r\n");
        $this->comandos[] = $cmd;
        foreach ($this->falla as $prefijo => $resp) {
            if (str_starts_with($cmd, $prefijo)) { $this->salida[] = $resp . "\r\n"; return; }
        }
        if ($this->authPaso === 1) { $this->authPaso = 2; $this->salida[] = "334 UGFzc3dvcmQ6\r\n"; return; }
        if ($this->authPaso === 2) { $this->authPaso = 0; $this->salida[] = "235 2.7.0 Accepted\r\n"; return; }
        $this->salida[] = match (true) {
            str_starts_with($cmd, 'EHLO') => "250-falso\r\n250-SIZE 35882577\r\n250-STARTTLS\r\n250 AUTH LOGIN PLAIN\r\n",
            $cmd === 'STARTTLS' => "220 2.0.0 Ready\r\n",
            $cmd === 'AUTH LOGIN' => (function () { $this->authPaso = 1; return "334 VXNlcm5hbWU6\r\n"; })(),
            $cmd === 'DATA' => (function () { $this->enDatos = true; return "354 Go ahead\r\n"; })(),
            $cmd === 'QUIT' => "221 Bye\r\n",
            default => "250 OK\r\n",
        };
    }
}

$CFG = ['host' => 'smtp.falso.test', 'puerto' => 2525, 'usuario' => 'ithos@intellihelp.test', 'remitente' => 'ithos@intellihelp.test',
        'nombre_remitente' => 'Tareas IntelliHelp', 'clave_app' => 'clave-super-secreta-xyz', 'solo_a' => ''];

/** Corre smtp_enviar contra un falso; devuelve [falso, host, puerto]. */
function ce_enviar(array $cfg, string $para, string $asunto, SmtpFalso $sv, string $html = '<p>Hola</p>', string $texto = 'Hola'): array {
    $visto = [];
    smtp_enviar($cfg, $para, $asunto, $html, $texto, function ($h, $p) use ($sv, &$visto) { $visto = [$h, $p]; return $sv; });
    return $visto;
}

// --- test_smtp_conversacion ---
$sv = new SmtpFalso();
$visto = ce_enviar($CFG, 'x@y.com', 'Hola', $sv);
igual(['smtp.falso.test', 2525], $visto, 'test_smtp_conversacion: usa host y puerto de la config');
$ordenEsperado = ['EHLO', 'STARTTLS', 'EHLO', 'AUTH LOGIN', base64_encode('ithos@intellihelp.test'), base64_encode('clave-super-secreta-xyz'),
    'MAIL FROM:<ithos@intellihelp.test>', 'RCPT TO:<x@y.com>', 'DATA', 'QUIT'];
$real = array_map(fn($c) => str_starts_with($c, 'EHLO') ? 'EHLO' : $c, $sv->comandos);
igual($ordenEsperado, $real, 'test_smtp_conversacion: EHLO, STARTTLS, EHLO, AUTH LOGIN, MAIL FROM, RCPT TO, DATA, QUIT en orden');
ok($sv->cifrado, 'test_smtp_conversacion: subió a TLS antes de autenticar');
ok(str_contains($sv->datos, 'multipart/alternative') && str_contains($sv->datos, 'text/html') && str_contains($sv->datos, 'text/plain'),
    'test_smtp_conversacion: mensaje multipart/alternative con texto y HTML');
ok(str_contains($sv->datos, 'Message-ID: <') && str_contains($sv->datos, "\r\nDate: "), 'test_smtp_conversacion: lleva Message-ID y Date');
ok(str_ends_with($sv->datos, "\r\n.\r\n"), 'test_smtp_conversacion: DATA termina con CRLF.CRLF');
$cuerpo64 = preg_replace('/\s+/', '', substr($sv->datos, strpos($sv->datos, 'text/html')));
ok(str_contains($cuerpo64, base64_encode('<p>Hola</p>')) || str_contains($sv->datos, chunk_split(base64_encode('<p>Hola</p>'), 76, "\r\n")),
    'test_smtp_conversacion: el HTML va en base64');

// Sin TLS no se autentica.
$sv = new SmtpFalso([], 'no');
try { ce_enviar($CFG, 'x@y.com', 'Hola', $sv); ok(false, 'sin TLS tira'); } catch (RuntimeException $e) {
    ok(!in_array('AUTH LOGIN', $sv->comandos, true), 'test_smtp_sin_tls: si TLS falla no se manda AUTH ni la clave');
}

// --- test_smtp_error_535 ---
$sv = new SmtpFalso(['Y2xhdmU' => "535 5.7.8 Username and Password not accepted. clave-super-secreta-xyz"]);
try {
    ce_enviar($CFG, 'x@y.com', 'Hola', $sv);
    ok(false, 'test_smtp_error_535: tira');
} catch (RuntimeException $e) {
    ok(str_contains($e->getMessage(), '535'), 'test_smtp_error_535: el error lleva el 535');
    igual(535, $e->getCode(), 'test_smtp_error_535: code() = 535');
    ok(!str_contains($e->getMessage(), 'clave-super-secreta-xyz') && !str_contains($e->getMessage(), base64_encode('clave-super-secreta-xyz')),
        'test_smtp_error_535: el mensaje de error no lleva la clave (ni aunque el servidor la repita)');
    ok(!in_array('MAIL FROM:<ithos@intellihelp.test>', $sv->comandos, true), 'test_smtp_error_535: no sigue después del error');
}

// --- test_mime_utf8 ---
$sv = new SmtpFalso();
ce_enviar($CFG + [], 'x@y.com', 'Reunión de diseño ñandú', $sv);
ok(preg_match('/^Subject: =\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=/m', $sv->datos) === 1, 'test_mime_utf8: Subject con ñ sale como =?UTF-8?B?');
ok(!str_contains(substr($sv->datos, 0, (int)strpos($sv->datos, "\r\n\r\n")), 'ñ'), 'test_mime_utf8: las cabeceras no llevan bytes crudos no ASCII');
$cab = substr($sv->datos, 0, (int)strpos($sv->datos, "\r\n\r\n"));
ok(preg_match('/^From: =\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?= <ithos@intellihelp\.test>/m', $cab) === 1, 'test_mime_utf8: nombre del remitente codificado');
// Asunto largo: palabras de 75 caracteres como máximo.
$sv = new SmtpFalso();
ce_enviar($CFG, 'x@y.com', str_repeat('ñandú ', 40), $sv);
$cab = substr($sv->datos, 0, (int)strpos($sv->datos, "\r\n\r\n"));
$maxLinea = max(array_map('strlen', explode("\r\n", $cab)));
ok($maxLinea <= 78, "test_mime_utf8: ninguna línea de cabecera pasa 78 caracteres (máx $maxLinea)");
preg_match('/Subject:(.*?)\r\nDate:/s', $cab, $m);
$decod = '';
preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $m[1], $ps);
foreach ($ps[1] as $p) { $decod .= base64_decode($p); }
igual(str_repeat('ñandú ', 40) === $decod || rtrim(str_repeat('ñandú ', 40)) === $decod, true, 'test_mime_utf8: el asunto largo se reconstruye entero');

// --- test_punto_al_inicio ---
igual("a\r\n..\r\n...b\r\nc.d\r\n", smtp_puntos_dobles("a\r\n.\r\n..b\r\nc.d\r\n"), 'test_punto_al_inicio: smtp_puntos_dobles duplica el punto inicial de línea');
$sv = new SmtpFalso();
ce_enviar($CFG, 'x@y.com', 'Hola', $sv, "<p>.</p>\n.\n.hola\n", "uno\n.\n.dos\n..\n");
$lineas = explode("\r\n", substr($sv->datos, 0, -5));   // sin el CRLF.CRLF final
ok(!in_array('.', $lineas, true), 'test_punto_al_inicio: ninguna línea es solo "." antes del terminador');
ok(str_ends_with($sv->datos, "\r\n.\r\n") && substr_count($sv->datos, "\r\n.\r\n") === 1, 'test_punto_al_inicio: un solo terminador, al final');

// --- header injection ---
$sv = new SmtpFalso();
ce_enviar($CFG, 'x@y.com', "Hola\r\nBcc: robo@malo.com\r\nX-Y: 1", $sv);
$cab = substr($sv->datos, 0, (int)strpos($sv->datos, "\r\n\r\n"));
ok(!preg_match('/^Bcc:/mi', $cab) && !preg_match('/^X-Y:/mi', $cab), 'test_inyeccion_asunto: CR/LF en el asunto no crea cabeceras');
$cfgNombre = ['nombre_remitente' => "Fulano\r\nBcc: robo@malo.com"] + $CFG;
$sv = new SmtpFalso();
ce_enviar($cfgNombre, 'x@y.com', 'Hola', $sv);
$cab = substr($sv->datos, 0, (int)strpos($sv->datos, "\r\n\r\n"));
ok(!preg_match('/^Bcc:/mi', $cab), 'test_inyeccion_nombre: CR/LF en el nombre del remitente no crea cabeceras');
foreach (["x@y.com\r\nBcc: robo@malo.com", "x@y.com>\r\nRCPT TO:<robo@malo.com", "x@y.com\nBcc: a@b.com", 'a b@y.com', '<x@y.com>', ''] as $malo) {
    $sv = new SmtpFalso();
    try { ce_enviar($CFG, $malo, 'Hola', $sv); ok(false, 'test_inyeccion_direccion: tira con ' . json_encode($malo)); }
    catch (InvalidArgumentException $e) {
        ok($sv->comandos === [], 'test_inyeccion_direccion: dirección ' . json_encode($malo) . ' rechazada antes de abrir la conexión o mandar comandos');
    }
}
$sv = new SmtpFalso();
try { ce_enviar(['remitente' => "ithos@x.com\r\nBcc: a@b.com"] + $CFG, 'x@y.com', 'Hola', $sv); ok(false, 'remitente con CRLF tira'); }
catch (InvalidArgumentException $e) { ok($sv->comandos === [], 'test_inyeccion_remitente: remitente con CRLF rechazado'); }

// --- Cola: base ---
function ce_base(): void {
    foreach (['recordatorio_enviado', 'notification', 'action', 'card_subscription', 'board_subscription', 'card_membership',
              'card', 'list', 'board_membership', 'board', 'project', 'user_account', 'correo_cola', 'cambio'] as $t) { q("DELETE FROM `$t`"); }
    unset($GLOBALS['_smtp_conexion']);
    fx_usuario(1, 'admin'); fx_usuario(2); fx_usuario(3);
    fx_proyecto(1); fx_board(1, 1);
    fx_membresia(1, 1, 1, 1); fx_membresia(2, 1, 1, 2); fx_membresia(3, 1, 1, 3);
    fx_lista(1, 1, 'active', 65536, 'Pendiente'); fx_lista(2, 1, 'archive', null, null);
    fx_card(1, 1, 1, 'Tarjeta uno', 65536, 1);
}
function ce_cola(string $para = 'dest@y.com', string $asunto = 'Asunto ñ'): void {
    q("INSERT INTO correo_cola (para, asunto, html, texto, intentos, proximo, estado, creado)
       VALUES (?, ?, '<p>h</p>', 't', 0, UTC_TIMESTAMP(3), 'pendiente', UTC_TIMESTAMP(3))", [$para, $asunto]);
}
$cuenta = fn(string $donde, array $p = []) => (int)qv("SELECT COUNT(*) FROM correo_cola WHERE $donde", $p);

// --- test_solo_a_redirige ---
ce_base();
ce_cola('real@cliente.com', 'Hola ñ');
$sv = new SmtpFalso();
$GLOBALS['_config_app'] = ['correo' => ['solo_a' => 'prueba@intellihelp.test'] + $CFG, 'base_url' => 'https://t.test'];
$GLOBALS['_smtp_conexion'] = fn($h, $p) => $sv;
igual(1, enviar_correos_pendientes(), 'test_solo_a_redirige: salió 1');
ok(in_array('RCPT TO:<prueba@intellihelp.test>', $sv->comandos, true) && !in_array('RCPT TO:<real@cliente.com>', $sv->comandos, true),
    'test_solo_a_redirige: RCPT TO es solo_a, nunca el destinatario real');
ok(!str_contains($sv->datos, 'real@cliente.com') || preg_match('/^To: <prueba@intellihelp\.test>/m', $sv->datos) === 1,
    'test_solo_a_redirige: el To es solo_a');
preg_match('/Subject:(.*?)\r\nDate:/s', $sv->datos, $m);
preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $m[1], $ps);
igual('[para: real@cliente.com] Hola ñ', implode('', array_map('base64_decode', $ps[1])), 'test_solo_a_redirige: asunto "[para: original] asunto"');
igual('enviado', qv('SELECT estado FROM correo_cola'), 'test_solo_a_redirige: fila enviada');

// --- sin solo_a va al destinatario ---
ce_base(); ce_cola('real@cliente.com');
$sv = new SmtpFalso();
$GLOBALS['_config_app'] = ['correo' => $CFG, 'base_url' => 'https://t.test'];
$GLOBALS['_smtp_conexion'] = fn($h, $p) => $sv;
igual(1, enviar_correos_pendientes(), 'sin solo_a: salió 1');
ok(in_array('RCPT TO:<real@cliente.com>', $sv->comandos, true), 'sin solo_a: va al destinatario real');

// --- test_correo_apagado ---
ce_base(); ce_cola();
$llamado = false;
$GLOBALS['_config_app'] = ['correo' => ['clave_app' => ''] + $CFG, 'base_url' => 'https://t.test'];
$GLOBALS['_smtp_conexion'] = function () use (&$llamado) { $llamado = true; return new SmtpFalso(); };
igual(0, enviar_correos_pendientes(), 'test_correo_apagado: devuelve 0');
ok(!$llamado, 'test_correo_apagado: no abre conexión');
igual('pendiente', qv('SELECT estado FROM correo_cola'), 'test_correo_apagado: la fila sigue pendiente');
$GLOBALS['_config_app'] = ['base_url' => 'https://t.test'];
igual(0, enviar_correos_pendientes(), 'test_correo_apagado: sin sección correo también devuelve 0');

// --- reintentos y fallos permanentes ---
ce_base(); ce_cola();
$GLOBALS['_config_app'] = ['correo' => $CFG, 'base_url' => 'https://t.test'];
$GLOBALS['_smtp_conexion'] = fn($h, $p) => new SmtpFalso(['RCPT TO' => '451 4.3.0 intente luego']);
igual(0, enviar_correos_pendientes(), 'test_cola_4xx: no salió');
$fila = q1('SELECT * FROM correo_cola');
igual(['pendiente', 1], [$fila['estado'], (int)$fila['intentos']], 'test_cola_4xx: 451 se reintenta (pendiente, intentos 1)');
ok(str_contains((string)$fila['ultimo_error'], '451'), 'test_cola_4xx: guarda el error');
ce_base(); ce_cola();
$GLOBALS['_smtp_conexion'] = fn($h, $p) => new SmtpFalso(['Y2xhdmU' => '535 5.7.8 mala']);
enviar_correos_pendientes();
$fila = q1('SELECT * FROM correo_cola');
igual('fallido', $fila['estado'], 'test_cola_5xx: 535 no se reintenta (fallido)');
ok(!str_contains((string)$fila['ultimo_error'], 'clave-super-secreta-xyz'), 'test_cola_5xx: ultimo_error sin la clave');
ce_base(); ce_cola("malo@y.com\r\nBcc: a@b.com");
$GLOBALS['_smtp_conexion'] = fn($h, $p) => new SmtpFalso();
enviar_correos_pendientes();
igual('fallido', qv('SELECT estado FROM correo_cola'), 'test_cola_direccion_mala: dirección con CRLF queda fallido, sin mandar');
// Dos corridas no mandan dos veces.
ce_base(); ce_cola();
$n = 0;
$GLOBALS['_smtp_conexion'] = function () use (&$n) { $n++; return new SmtpFalso(); };
enviar_correos_pendientes(); enviar_correos_pendientes();
igual(1, $n, 'test_cola_una_vez: dos corridas mandan una sola vez');

// --- Recordatorios ---
/** Pone due_date a "ahora + $horas" y deja a los usuarios 2 y 3 como miembros de la tarjeta 1. */
function ce_vence(float $horas, int $card = 1): string {
    $d = gmdate('Y-m-d H:i:s', (int)(time() + $horas * 3600)) . '.000';
    q('UPDATE card SET due_date = ? WHERE id = ?', [$d, $card]);
    return $d;
}
$GLOBALS['_config_app'] = ['correo' => $CFG, 'recordatorios' => ['horas_antes' => 24], 'base_url' => 'https://t.test'];

// --- test_recordatorio_una_vez ---
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(5);
igual(1, encolar_recordatorios(), 'test_recordatorio_una_vez: primera corrida encola 1');
igual(0, encolar_recordatorios(), 'test_recordatorio_una_vez: segunda corrida encola 0');
igual(1, $cuenta('1=1'), 'test_recordatorio_una_vez: una sola fila en correo_cola');
$c = q1('SELECT * FROM correo_cola');
igual('u2@x.com', $c['para'], 'test_recordatorio_una_vez: va al miembro');
ok(str_starts_with((string)$c['asunto'], 'Vence pronto: Tarjeta uno'), 'test_recordatorio_una_vez: asunto en es (idioma del usuario)');
ok(str_contains((string)$c['html'], 'https://t.test/cards/1'), 'test_recordatorio_una_vez: el HTML enlaza la tarjeta');
igual(0, (int)qv('SELECT COUNT(*) FROM notification'), 'test_recordatorio_una_vez: sin fila en notification');
igual(1, (int)qv('SELECT COUNT(*) FROM recordatorio_enviado'), 'test_recordatorio_una_vez: una fila en recordatorio_enviado');

// --- idioma en ---
ce_base();
q("UPDATE user_account SET language = 'en-US' WHERE id = 2");
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(5);
encolar_recordatorios();
ok(str_starts_with((string)qv('SELECT asunto FROM correo_cola'), 'Due soon: '), 'test_recordatorio_en: asunto en inglés');

// --- test_recordatorio_vuelve_si_cambia_fecha ---
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(5);
encolar_recordatorios();
ce_vence(8);
igual(1, encolar_recordatorios(), 'test_recordatorio_vuelve_si_cambia_fecha: con otro due_date avisa de nuevo');
igual(2, $cuenta('1=1'), 'test_recordatorio_vuelve_si_cambia_fecha: 2 correos en total');

// --- test_recordatorio_no_cerrada ---
foreach ([
    'tarjeta cerrada' => fn() => q('UPDATE card SET is_closed = 1 WHERE id = 1'),
    'vencimiento completado' => fn() => q('UPDATE card SET is_due_completed = 1 WHERE id = 1'),
    'lista archivo' => fn() => q('UPDATE card SET list_id = 2 WHERE id = 1'),
    'sin due_date' => fn() => q('UPDATE card SET due_date = NULL WHERE id = 1'),
    'vence en 30 h (fuera de la ventana)' => fn() => ce_vence(30),
    'venció hace 2 días' => fn() => ce_vence(-48),
    'usuario desactivado' => fn() => q('UPDATE user_account SET is_deactivated = 1 WHERE id = 2'),
] as $caso => $preparar) {
    ce_base();
    fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
    ce_vence(5);
    $preparar();
    igual(0, encolar_recordatorios(), "test_recordatorio_no_cerrada: $caso no encola");
}

// --- vencida ---
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(-3);
igual(1, encolar_recordatorios(), 'test_recordatorio_vencida: venció hace 3 h avisa');
ok(str_starts_with((string)qv('SELECT asunto FROM correo_cola'), 'Venció: '), 'test_recordatorio_vencida: asunto de vencida');
igual('vencida', qv('SELECT tipo FROM recordatorio_enviado'), 'test_recordatorio_vencida: tipo vencida');
// Una tarjeta que ya avisó "antes" también avisa "vencida" después (otro tipo).
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
q('INSERT INTO recordatorio_enviado (card_id, user_id, tipo, due_date, enviado) VALUES (1, 2, ?, ?, UTC_TIMESTAMP(3))', ['antes', ce_vence(-1)]);
igual(1, encolar_recordatorios(), 'test_recordatorio_vencida: haber avisado "antes" no impide el aviso de "vencida"');

// --- destinatarios: miembros, o suscriptores si no hay ---
ce_base();
fx_insertar('card_subscription', ['id' => 1, 'card_id' => 1, 'user_id' => 3, 'is_permanent' => 0]);
ce_vence(5);
encolar_recordatorios();
igual(['u3@x.com'], q('SELECT para FROM correo_cola')->fetchAll(PDO::FETCH_COLUMN), 'test_recordatorio_destinatarios: sin miembros avisa a los suscriptores');
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('card_subscription', ['id' => 1, 'card_id' => 1, 'user_id' => 3, 'is_permanent' => 0]);
ce_vence(5);
encolar_recordatorios();
igual(['u2@x.com'], q('SELECT para FROM correo_cola')->fetchAll(PDO::FETCH_COLUMN), 'test_recordatorio_destinatarios: con miembros avisa solo a los miembros');

// --- horas_antes de la config ---
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(30);
$GLOBALS['_config_app']['recordatorios']['horas_antes'] = 48;
igual(1, encolar_recordatorios(), 'test_recordatorio_horas_antes: con horas_antes=48 avisa una tarjeta que vence en 30 h');

// --- HTML escapado ---
ce_base();
q("UPDATE card SET name = '<script>x</script>' WHERE id = 1");
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(5);
encolar_recordatorios();
ok(!str_contains((string)qv('SELECT html FROM correo_cola'), '<script>'), 'test_recordatorio_escapa: el nombre de la tarjeta va escapado en el HTML');


// ---- arrastre T24: solo_a vive en smtp_enviar (ningún llamador directo lo saltea) ----
$sv = new SmtpFalso();
ce_enviar(['solo_a' => 'prueba@intellihelp.test'] + $CFG, 'real@cliente.com', 'Directo', $sv);
ok(in_array('RCPT TO:<prueba@intellihelp.test>', $sv->comandos, true) && !in_array('RCPT TO:<real@cliente.com>', $sv->comandos, true),
    'test_solo_a_en_smtp_enviar: un llamador directo también va a solo_a');
preg_match('/Subject:(.*?)\r\nDate:/s', $sv->datos, $m);
preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $m[1] ?? '', $ps);
$asuntoVisto = $ps[1] !== [] ? implode('', array_map('base64_decode', $ps[1])) : trim($m[1] ?? '');
igual('[para: real@cliente.com] Directo', $asuntoVisto, 'test_solo_a_en_smtp_enviar: asunto con el destinatario real');
$src = (string)file_get_contents(__DIR__ . '/../app/web/app/correo/enviar.php');
ok(!str_contains($src, 'solo_a\''), 'test_solo_a_en_smtp_enviar: enviar.php ya no redirige por su cuenta (no hay redirección doble)');

// ---- arrastre T24: sin clave_app no se encolan recordatorios ----
ce_base();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
ce_vence(5);
$GLOBALS['_config_app'] = ['correo' => ['clave_app' => ''] + $CFG, 'recordatorios' => ['horas_antes' => 24], 'base_url' => 'https://t.test'];
igual(0, encolar_recordatorios(), 'test_recordatorio_correo_apagado: no encola');
igual(0, $cuenta('1=1'), 'test_recordatorio_correo_apagado: correo_cola vacía');
igual(0, (int)qv('SELECT COUNT(*) FROM recordatorio_enviado'), 'test_recordatorio_correo_apagado: tampoco lo marca como avisado');

unset($GLOBALS['_config_app'], $GLOBALS['_smtp_conexion']);
ini_set('error_log', (string)$logPrevio);
