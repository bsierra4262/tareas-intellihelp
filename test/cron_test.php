<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/cron.php';
require_once __DIR__ . '/../app/web/app/backup.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());
$logPrevio = ini_get('error_log');
ini_set('error_log', sys_get_temp_dir() . '/cron_test_errores.log');   // los fallos esperados no ensucian la salida

// ============================================================
//  Cron por minuto (cron.php) y backup diario (backup.php).
//  Nada abre sockets: SMTP y webhooks van por los puntos de inyección ($GLOBALS['_smtp_conexion'], ['_webhook_http']).
// ============================================================

/** SMTP falso mínimo: contesta lo justo para que smtp_enviar termine bien. */
final class CronSmtpFalso {
    private array $salida = ["220 falso\r\n"];
    private bool $enDatos = false;
    private int $auth = 0;
    public function leer_linea(): ?string {
        if ($this->salida === []) { return null; }
        $todo = array_shift($this->salida);
        $fin = strpos($todo, "\r\n") + 2;
        if ($fin < strlen($todo)) { array_unshift($this->salida, substr($todo, $fin)); }
        return substr($todo, 0, $fin);
    }
    public function cifrar(): bool { return true; }
    public function escribir(string $s): void {
        if ($this->enDatos) {
            if (str_ends_with($s, "\r\n.\r\n")) { $this->enDatos = false; $this->salida[] = "250 OK\r\n"; }
            return;
        }
        $cmd = rtrim($s, "\r\n");
        if ($this->auth === 1) { $this->auth = 2; $this->salida[] = "334 UGFzc3dvcmQ6\r\n"; return; }
        if ($this->auth === 2) { $this->auth = 0; $this->salida[] = "235 OK\r\n"; return; }
        $this->salida[] = match (true) {
            str_starts_with($cmd, 'EHLO') => "250-falso\r\n250-STARTTLS\r\n250 AUTH LOGIN\r\n",
            $cmd === 'STARTTLS' => "220 Ready\r\n",
            $cmd === 'AUTH LOGIN' => (function () { $this->auth = 1; return "334 VXNlcm5hbWU6\r\n"; })(),
            $cmd === 'DATA' => (function () { $this->enDatos = true; return "354 Go\r\n"; })(),
            $cmd === 'QUIT' => "221 Bye\r\n",
            default => "250 OK\r\n",
        };
    }
}

function borrar_arbol(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $n) {
        if ($n === '.' || $n === '..') { continue; }
        is_dir("$d/$n") && !is_link("$d/$n") ? borrar_arbol("$d/$n") : @unlink("$d/$n");
    }
    @rmdir($d);
}

$DATOS = sys_get_temp_dir() . '/cron_test_datos_' . getmypid();
$BACKUPS = sys_get_temp_dir() . '/cron_test_backups_' . getmypid();
borrar_arbol($DATOS); borrar_arbol($BACKUPS);
mkdir($DATOS, 0777, true);
$CORREO = ['host' => 'smtp.falso.test', 'puerto' => 2525, 'usuario' => 'a@x.test', 'remitente' => 'a@x.test',
           'nombre_remitente' => 'T', 'clave_app' => 'clave-xyz', 'solo_a' => ''];
$cfg = fn(array $extra = []) => $extra + ['datos_dir' => $DATOS, 'backup' => ['dir' => $BACKUPS, 'dias' => 14], 'base_url' => 'https://t.test',
    'recordatorios' => ['horas_antes' => 24], 'correo' => $CORREO];
$GLOBALS['_config_app'] = $cfg();
$BA = new DateTimeZone('America/Argentina/Buenos_Aires');
$hora = fn(string $s) => new DateTimeImmutable($s, $BA);

function cr_base(): void {
    foreach (['recordatorio_enviado', 'notification', 'action', 'card_subscription', 'card_membership', 'card', 'list', 'board_membership',
              'board', 'project', 'user_account', 'correo_cola', 'webhook_envio', 'webhook', 'servicio_envio', 'cambio', 'cron_estado',
              'api_uso', 'api_falla', 'session', 'uploaded_file'] as $t) { q("DELETE FROM `$t`"); }
    unset($GLOBALS['_smtp_conexion'], $GLOBALS['_webhook_http']);
    fx_usuario(1, 'admin'); fx_usuario(2);
    fx_proyecto(1); fx_board(1, 1); fx_membresia(1, 1, 1, 1); fx_membresia(2, 1, 1, 2);
    fx_lista(1, 1, 'active', 65536, 'Pendiente');
    fx_card(1, 1, 1, 'Tarjeta uno', 65536, 1);
}
function cr_webhook(): void {
    fx_insertar('webhook', ['id' => 500, 'name' => 'o', 'url' => 'https://o.example/h', 'created_at' => '2026-01-01 10:00:00.000']);
}
function cr_cola(string $tabla, string $estado = 'pendiente', string $proximo = 'UTC_TIMESTAMP(3)', string $creado = 'UTC_TIMESTAMP(3)'): int {
    if ($tabla === 'correo_cola') {
        q("INSERT INTO correo_cola (para, asunto, html, texto, intentos, proximo, estado, creado) VALUES ('d@y.com', 'A', '<p>h</p>', 't', 0, $proximo, ?, $creado)", [$estado]);
    } elseif ($tabla === 'webhook_envio') {
        q("INSERT INTO webhook_envio (webhook_id, cuerpo, intentos, proximo, estado, creado) VALUES (500, '{}', 0, $proximo, ?, $creado)", [$estado]);
    } else {
        q("INSERT INTO servicio_envio (url, formato, titulo, cuerpos, intentos, proximo, estado, creado) VALUES ('https://s.example/h', 'generic', 't', '[]', 0, $proximo, ?, $creado)", [$estado]);
    }
    return (int)db()->lastInsertId();
}

// --- test_cron_lock ---
cr_base();
$h = fopen($DATOS . '/cron.lock', 'c');
igual(true, flock($h, LOCK_EX | LOCK_NB), 'test_cron_lock: otro handle toma el lock');
igual(['bloqueado' => 1], cron_correr($hora('2026-12-01 10:00')), 'test_cron_lock: con el lock tomado devuelve bloqueado');
igual(0, (int)qv('SELECT COUNT(*) FROM cron_estado'), 'test_cron_lock: no hizo nada');
flock($h, LOCK_UN); fclose($h);
$r = cron_correr($hora('2026-12-01 10:00'));
ok(!isset($r['bloqueado']), 'test_cron_lock: liberado el lock, corre');

// --- test_cron_no_duplica (Review Focus 5) ---
cr_base(); cr_webhook();
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
q('UPDATE card SET due_date = ? WHERE id = 1', [gmdate('Y-m-d H:i:s', time() + 5 * 3600) . '.000']);
cr_cola('correo_cola'); cr_cola('webhook_envio');
$smtp = 0; $hooks = 0;
$GLOBALS['_smtp_conexion'] = function () use (&$smtp) { $smtp++; return new CronSmtpFalso(); };
$GLOBALS['_webhook_http'] = function () use (&$hooks) { $hooks++; return ['status' => 200, 'cuerpo' => 'ok']; };
$r1 = cron_correr($hora('2026-12-01 10:00'));
$r2 = cron_correr($hora('2026-12-01 10:01'));
igual(1, $hooks, 'test_cron_no_duplica: el webhook sale una vez en dos corridas');
igual(1, $r1['correo'], 'test_cron_no_duplica: la primera corrida manda el correo encolado');
igual(2, $smtp, 'test_cron_no_duplica: dos correos en total (el manual y el recordatorio), ninguno repetido');
igual(1, (int)qv("SELECT COUNT(*) FROM correo_cola WHERE asunto <> 'A'"), 'test_cron_no_duplica: el recordatorio se encoló una sola vez');
igual(1, (int)qv('SELECT COUNT(*) FROM recordatorio_enviado'), 'test_cron_no_duplica: una fila en recordatorio_enviado');
igual(0, (int)qv("SELECT COUNT(*) FROM correo_cola WHERE estado <> 'enviado'"), 'test_cron_no_duplica: todo quedó enviado');
ok(isset($r1['webhooks'], $r1['avisos'], $r1['recordatorios'], $r1['purgas']), 'test_cron_no_duplica: el resultado trae una clave por tarea');
ok(qv("SELECT ultima FROM cron_estado WHERE tarea = 'correo'") !== null, 'test_cron_no_duplica: cron_estado anota la tarea');

// --- test_cron_rescata_enviando ---
cr_base(); cr_webhook();
$viejas = []; $frescas = [];
foreach (COLAS as $t) {
    $viejas[$t] = cr_cola($t, 'enviando', 'UTC_TIMESTAMP(3) - INTERVAL 11 MINUTE');
    $frescas[$t] = cr_cola($t, 'enviando', 'UTC_TIMESTAMP(3) - INTERVAL 5 MINUTE');
}
igual(3, colas_rescatar(), 'test_cron_rescata_enviando: rescata las 3 filas de más de 10 min');
foreach (COLAS as $t) {
    igual('pendiente', qv("SELECT estado FROM `$t` WHERE id = ?", [$viejas[$t]]), "test_cron_rescata_enviando: $t vuelve a pendiente");
    igual('enviando', qv("SELECT estado FROM `$t` WHERE id = ?", [$frescas[$t]]), "test_cron_rescata_enviando: $t de hace 5 min sigue enviando");
}
// Dentro de cron_correr: una fila colgada de webhook se rescata y sale en la misma corrida.
cr_base(); cr_webhook();
$id = cr_cola('webhook_envio', 'enviando', 'UTC_TIMESTAMP(3) - INTERVAL 20 MINUTE');
$hooks = 0;
$GLOBALS['_webhook_http'] = function () use (&$hooks) { $hooks++; return ['status' => 200, 'cuerpo' => 'ok']; };
cron_correr($hora('2026-12-01 10:00'));
igual(['enviado', 1], [qv('SELECT estado FROM webhook_envio WHERE id = ?', [$id]), $hooks], 'test_cron_rescata_enviando: cron_correr rescata y manda la fila colgada');

// --- correo apagado: no se acumula ---
cr_base();
$GLOBALS['_config_app'] = $cfg(['correo' => ['clave_app' => ''] + $CORREO]);
$vieja = cr_cola('correo_cola', 'pendiente', 'UTC_TIMESTAMP(3)', 'UTC_TIMESTAMP(3) - INTERVAL 8 DAY');
$nueva = cr_cola('correo_cola', 'pendiente', 'UTC_TIMESTAMP(3)', 'UTC_TIMESTAMP(3) - INTERVAL 2 DAY');
cron_correr($hora('2026-12-01 10:00'));
igual('descartado', qv('SELECT estado FROM correo_cola WHERE id = ?', [$vieja]), 'test_correo_apagado_expira: la de 8 días se descarta (default 7)');
igual('pendiente', qv('SELECT estado FROM correo_cola WHERE id = ?', [$nueva]), 'test_correo_apagado_expira: la de 2 días espera');
$GLOBALS['_config_app'] = $cfg(['correo' => ['clave_app' => '', 'descartar_dias' => 1] + $CORREO]);
cron_correr($hora('2026-12-01 10:01'));
igual('descartado', qv('SELECT estado FROM correo_cola WHERE id = ?', [$nueva]), 'test_correo_apagado_expira: correo.descartar_dias manda');
// Con el correo prendido no se descarta nada.
cr_base();
$GLOBALS['_config_app'] = $cfg();
$GLOBALS['_smtp_conexion'] = fn() => throw new RuntimeException('caído', 0);
$vieja = cr_cola('correo_cola', 'pendiente', 'UTC_TIMESTAMP(3) + INTERVAL 1 DAY', 'UTC_TIMESTAMP(3) - INTERVAL 20 DAY');
cron_correr($hora('2026-12-01 10:00'));
igual('pendiente', qv('SELECT estado FROM correo_cola WHERE id = ?', [$vieja]), 'test_correo_apagado_expira: con correo prendido no descarta');
unset($GLOBALS['_smtp_conexion']);

// --- tiempo acotado por corrida ---
cr_base(); cr_webhook();
for ($i = 0; $i < 5; $i++) { cr_cola('webhook_envio'); cr_cola('servicio_envio'); }
$hooks = 0;
$GLOBALS['_webhook_http'] = function () use (&$hooks) { $hooks++; return ['status' => 200, 'cuerpo' => 'ok']; };
igual(0, enviar_webhooks_pendientes(50, microtime(true) - 1), 'test_cron_limite_tiempo: con el plazo vencido no arranca ningún webhook');
igual(0, enviar_avisos_pendientes(50, microtime(true) - 1), 'test_cron_limite_tiempo: ni ningún aviso');
igual(5, (int)qv("SELECT COUNT(*) FROM webhook_envio WHERE estado = 'pendiente'"), 'test_cron_limite_tiempo: las filas siguen pendientes');
igual(5, enviar_webhooks_pendientes(50, microtime(true) + 40), 'test_cron_limite_tiempo: con plazo de sobra salen todos');
igual(40, CRON_LIMITE_ENVIOS_SEG, 'test_cron_limite_tiempo: tope de 40 s');

// --- test_purga_horaria_una_vez ---
cr_base();
$GLOBALS['_config_app'] = $cfg();
$viejo = 'UTC_TIMESTAMP(3) - INTERVAL 10 DAY';
q("INSERT INTO cambio (evento, datos, creado) VALUES ('x', '{}', $viejo)");
$r = cron_correr($hora('2026-12-01 10:00'));
ok(isset($r['purgas']), 'test_purga_horaria_una_vez: a las 10:00 corre');
igual(0, (int)qv('SELECT COUNT(*) FROM cambio'), 'test_purga_horaria_una_vez: borró el cambio viejo');
q("INSERT INTO cambio (evento, datos, creado) VALUES ('x', '{}', $viejo)");
$r = cron_correr($hora('2026-12-01 10:30'));
ok(!isset($r['purgas']), 'test_purga_horaria_una_vez: a las 10:30 no corre');
igual(1, (int)qv('SELECT COUNT(*) FROM cambio'), 'test_purga_horaria_una_vez: la fila vieja sigue');
$r = cron_correr($hora('2026-12-01 11:00'));
ok(isset($r['purgas']), 'test_purga_horaria_una_vez: a las 11:00 vuelve a correr');
igual(0, (int)qv('SELECT COUNT(*) FROM cambio'), 'test_purga_horaria_una_vez: y limpia');
// --solo fuerza la tarea aunque no le toque.
q("INSERT INTO cambio (evento, datos, creado) VALUES ('x', '{}', $viejo)");
$r = cron_correr($hora('2026-12-01 11:05'), 'purgas');
igual(['purgas'], array_keys(array_diff_key($r, ['rescatadas' => 1])), 'test_cron_solo: --solo purgas corre solo esa tarea');
igual(0, (int)qv('SELECT COUNT(*) FROM cambio'), 'test_cron_solo: y la fuerza');
try { cron_correr($hora('2026-12-01 11:06'), 'inexistente'); ok(false, 'test_cron_solo: nombre desconocido tira'); }
catch (InvalidArgumentException $e) { ok(true, 'test_cron_solo: nombre desconocido tira'); }

// --- una tarea que tira no corta el ciclo (F16) ---
cr_base();
q('DROP TABLE api_falla');
try {
    $r = cron_correr($hora('2026-12-02 10:00'));
    igual(-1, $r['purgas'] ?? null, 'test_cron_tarea_tira: la purga que tira queda en -1');
    ok(qv("SELECT ultima FROM cron_estado WHERE tarea = 'purgas'") === null, 'test_cron_tarea_tira: cron_estado no se actualiza si tiró');
    ok(qv("SELECT ultima FROM cron_estado WHERE tarea = 'correo'") !== null, 'test_cron_tarea_tira: las otras tareas siguieron');
} finally {
    db_cargar_script(db(), "CREATE TABLE `api_falla` (`ip` VARCHAR(45) NOT NULL, `ts` DATETIME(3) NOT NULL, KEY `api_falla_ip_ts_index` (`ip`, `ts`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
}

// --- qué borra la purga ---
// (la condición de la fila manda: un archivo que se volvió a referenciar no pierde su carpeta)
cr_base();
fx_insertar('uploaded_file', ['id' => 'reenganchado', 'references_total' => 1, 'created_at' => '2026-01-01 10:00:00.000', 'type' => 'attachment', 'size' => 3]);
mkdir(dir_uploaded_file('attachment', 'reenganchado'), 0777, true);
file_put_contents(dir_uploaded_file('attachment', 'reenganchado') . '/a.txt', 'abc');
igual(false, cron_purgar_archivo(['id' => 'reenganchado', 'type' => 'attachment']), 'test_purga: un archivo que volvió a tener referencias no se borra');
ok(is_file(dir_uploaded_file('attachment', 'reenganchado') . '/a.txt') && qv("SELECT COUNT(*) FROM uploaded_file WHERE id = 'reenganchado'") == 1, 'test_purga: conserva su carpeta y su fila');
cr_base();
foreach (COLAS as $t) {
    cr_cola($t, 'enviado', 'UTC_TIMESTAMP(3)', 'UTC_TIMESTAMP(3) - INTERVAL 31 DAY');
    cr_cola($t, 'fallido', 'UTC_TIMESTAMP(3)', 'UTC_TIMESTAMP(3) - INTERVAL 31 DAY');
    cr_cola($t, 'enviado', 'UTC_TIMESTAMP(3)', 'UTC_TIMESTAMP(3) - INTERVAL 5 DAY');
    cr_cola($t, 'pendiente', 'UTC_TIMESTAMP(3)', 'UTC_TIMESTAMP(3) - INTERVAL 40 DAY');
}
q("INSERT INTO api_falla (ip, ts) VALUES ('1.1.1.1', UTC_TIMESTAMP(3) - INTERVAL 2 HOUR), ('1.1.1.1', UTC_TIMESTAMP(3))");
q("INSERT INTO api_uso (user_id, ip, ruta, ts) VALUES (1, '1.1.1.1', '/x', UTC_TIMESTAMP(3) - INTERVAL 100 DAY), (1, '1.1.1.1', '/x', UTC_TIMESTAMP(3))");
$ts = fn(int $seg) => gmdate('Y-m-d H:i:s', time() - $seg) . '.000';
fx_insertar('session', ['id' => 1, 'user_id' => 1, 'access_token' => 'a', 'remote_address' => 'x', 'created_at' => $ts(40 * 86400)]);
fx_insertar('session', ['id' => 2, 'user_id' => 1, 'access_token' => 'b', 'remote_address' => 'x', 'created_at' => $ts(3600)]);
fx_insertar('session', ['id' => 3, 'user_id' => 1, 'access_token' => 'c', 'remote_address' => 'x', 'created_at' => $ts(3600), 'deleted_at' => $ts(31 * 86400)]);
fx_insertar('session', ['id' => 4, 'user_id' => 1, 'access_token' => 'd', 'remote_address' => 'x', 'created_at' => $ts(3600), 'deleted_at' => $ts(3600)]);
foreach ([['huerfano', 0, $ts(5 * 3600)], ['usado', 1, $ts(5 * 3600)], ['reciente', 0, $ts(0)]] as [$uid, $refs, $f]) {
    fx_insertar('uploaded_file', ['id' => $uid, 'references_total' => $refs, 'created_at' => $f, 'type' => 'attachment', 'size' => 3]);
    mkdir(dir_uploaded_file('attachment', $uid), 0777, true);
    file_put_contents(dir_uploaded_file('attachment', $uid) . '/a.txt', 'abc');
}
cron_correr($hora('2026-12-03 10:00'), 'purgas');
foreach (COLAS as $t) {
    igual(['pendiente', 'enviado'], q("SELECT estado FROM `$t` ORDER BY estado DESC")->fetchAll(PDO::FETCH_COLUMN),
        "test_purga: $t borra enviado/fallido de más de 30 días y deja el resto");
}
igual(1, (int)qv('SELECT COUNT(*) FROM api_falla'), 'test_purga: api_falla vencida se borra');
igual(1, (int)qv('SELECT COUNT(*) FROM api_uso'), 'test_purga: api_uso de más de 90 días se borra');
igual([2, 4], array_map('intval', q('SELECT id FROM session ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)), 'test_purga: session vencida o borrada hace más de 30 días se borra');
igual(['reciente', 'usado'], q('SELECT id FROM uploaded_file ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'test_purga: uploaded_file con references_total 0 (y no reciente) se borra');
ok(!is_dir(dir_uploaded_file('attachment', 'huerfano')) && is_dir(dir_uploaded_file('attachment', 'usado')) && is_dir(dir_uploaded_file('attachment', 'reciente')),
    'test_purga: la carpeta del huérfano se borra y las otras quedan');

// --- test_backup_restaurable ---
cr_base();
borrar_arbol($BACKUPS);   // sin zips de corridas anteriores: el primer backup lleva archivos.zip
$GLOBALS['_config_app'] = $cfg();
fx_usuario(3); fx_card(2, 1, 1, "Con 'comilla' y \\ y\nsalto; y -- guiones", 131072, 1);
q("INSERT INTO cambio (evento, datos, creado) VALUES ('x', ?, UTC_TIMESTAMP(3))", ["a;\nb"]);
file_put_contents($DATOS . '/protected_prueba.txt', 'hola');
mkdir($DATOS . '/private/attachments/abc', 0777, true);
file_put_contents($DATOS . '/private/attachments/abc/f.txt', 'adjunto');
file_put_contents($DATOS . '/cron.lock', '');
$dir = hacer_backup();
ok(is_dir($dir) && str_starts_with(str_replace('\\', '/', $dir), str_replace('\\', '/', $BACKUPS) . '/'), 'test_backup_restaurable: devuelve la carpeta del día dentro de backup.dir');
ok(is_file("$dir/base.sql.gz") && is_file("$dir/archivos.zip"), 'test_backup_restaurable: base.sql.gz y archivos.zip');
$zip = new ZipArchive();
igual(true, $zip->open("$dir/archivos.zip"), 'test_backup_restaurable: el zip abre');
$nombres = [];
for ($i = 0; $i < $zip->numFiles; $i++) { $nombres[] = $zip->getNameIndex($i); }
$zip->close();
ok(in_array('private/attachments/abc/f.txt', $nombres, true) && in_array('protected_prueba.txt', $nombres, true), 'test_backup_restaurable: el zip lleva los archivos de datos_dir');
ok(!in_array('cron.lock', $nombres, true), 'test_backup_restaurable: el zip no lleva cron.lock');
$host = getenv('TAREAS_TEST_DB_HOST') ?: '127.0.0.1'; $port = getenv('TAREAS_TEST_DB_PORT') ?: '3307';
$bk = null;
if ((getenv('TAREAS_TEST_DB_USER') ?: 'root') === 'root') {
    $bk = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", 'root', getenv('TAREAS_TEST_DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $bk->exec('DROP DATABASE IF EXISTS `tareas_bk_test`');
    $bk->exec('CREATE DATABASE `tareas_bk_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $bk->exec('USE `tareas_bk_test`');
    db_cargar_script($bk, (string)file_get_contents('compress.zlib://' . "$dir/base.sql.gz"));
    foreach (['user_account', 'card', 'cambio'] as $t) {
        igual((int)qv("SELECT COUNT(*) FROM `$t`"), (int)$bk->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(), "test_backup_restaurable: $t tiene las mismas filas al restaurar");
    }
    igual(qv('SELECT name FROM card WHERE id = 2'), $bk->query('SELECT name FROM card WHERE id = 2')->fetchColumn(), 'test_backup_restaurable: el texto con comillas, barras y saltos vuelve igual');
    igual(qv('SELECT datos FROM cambio'), $bk->query('SELECT datos FROM cambio')->fetchColumn(), 'test_backup_restaurable: un ";\n" dentro de un dato no corta el script');
    $sqlTablas = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()';
    igual(qv($sqlTablas), $bk->query($sqlTablas)->fetchColumn(), 'test_backup_restaurable: la copia tiene todas las tablas');
    $bk->exec('DROP DATABASE `tareas_bk_test`');
} else {
    echo "  [SALTEADA] test_backup_restaurable: sin root no se puede crear tareas_bk_test\n";
}
// Más de 500 filas: se parte en INSERT de a 500.
q('DELETE FROM api_uso');
for ($i = 1; $i <= 1203; $i++) { q('INSERT INTO api_uso (user_id, ip, ruta, ts) VALUES (1, ?, ?, UTC_TIMESTAMP(3))', ['9.9.9.9', "/r$i"]); }
$dir = hacer_backup();
$sql = (string)file_get_contents('compress.zlib://' . "$dir/base.sql.gz");
igual(3, preg_match_all('/^INSERT INTO `api_uso` /m', $sql), 'test_backup_restaurable: 1203 filas salen en 3 INSERT de a 500');

// Un lote se vuelca también al pasar ~1 MB: 3 filas de 600 KB salen en 2 INSERT.
q('DELETE FROM cambio');
for ($i = 0; $i < 3; $i++) { q("INSERT INTO cambio (evento, datos, creado) VALUES ('x', ?, UTC_TIMESTAMP(3))", [str_repeat('a', 600000)]); }
$dir = hacer_backup();
$sql = (string)file_get_contents('compress.zlib://' . "$dir/base.sql.gz");
igual(2, preg_match_all('/^INSERT INTO `cambio` /m', $sql), 'test_backup_restaurable: el lote también se corta por tamaño (~1 MB)');
q('DELETE FROM cambio');

// --- un archivo que desaparece entre addFile y close() no tumba el backup ---
$GLOBALS['_config_app'] = $cfg();
file_put_contents($DATOS . '/efimero.txt', 'se va');
$GLOBALS['_backup_antes_de_cerrar'] = function (array $rutas) use ($DATOS) { @unlink($DATOS . '/efimero.txt'); };
try {
    $dir = hacer_backup();
    $zip = new ZipArchive();
    $zip->open("$dir/archivos.zip");
    $nombres = [];
    for ($i = 0; $i < $zip->numFiles; $i++) { $nombres[] = $zip->getNameIndex($i); }
    $zip->close();
    ok(in_array('private/attachments/abc/f.txt', $nombres, true) && !in_array('efimero.txt', $nombres, true), 'test_backup_archivo_desaparece: el backup termina sin el archivo que se fue');
    ok(!glob($BACKUPS . '/*.incompleto'), 'test_backup_archivo_desaparece: no queda marcado incompleto');
} catch (Throwable $e) {
    ok(false, 'test_backup_archivo_desaparece: tiró ' . $e->getMessage());
}
unset($GLOBALS['_backup_antes_de_cerrar']);

// --- el backup no puede ir en el webroot ni en datos_dir ---
borrar_arbol($BACKUPS);
$webroot = dirname(__DIR__) . '/app/web';
foreach (['dentro de datos_dir' => $DATOS . '/bk', 'dentro del webroot' => $webroot . '/bk_prueba_cron', 'el propio webroot' => $webroot,
    'datos_dir vía .. tras un tramo inexistente' => $BACKUPS . '/nada/../../' . basename($DATOS) . '/bk',
    'datos_dir con .' => $DATOS . '/./a/../bk'] as $que => $malo) {
    $GLOBALS['_config_app'] = $cfg(['backup' => ['dir' => $malo, 'dias' => 14]]);
    try { hacer_backup(); ok(false, "test_backup_dir_prohibido: $que se rechaza"); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'no puede estar dentro'), "test_backup_dir_prohibido: $que se rechaza"); }
}
ok(!is_dir($DATOS . '/bk') && !is_dir($webroot . '/bk_prueba_cron'), 'test_backup_dir_prohibido: no creó nada antes de rechazar');
$GLOBALS['_config_app'] = $cfg();
ok(is_dir(hacer_backup()), 'test_backup_dir_prohibido: un dir fuera de ambos sí sirve');

// --- test_backup_rota_viejos ---
borrar_arbol($BACKUPS);
$GLOBALS['_config_app'] = $cfg(['backup' => ['dir' => $BACKUPS, 'dias' => 2]]);
$hoyBA = new DateTimeImmutable('now', $BA);
$fecha = fn(int $d) => $hoyBA->modify("-$d days")->format('Y-m-d');
foreach ([3, 1] as $d) { mkdir($BACKUPS . '/' . $fecha($d), 0777, true); }
file_put_contents($BACKUPS . '/' . $fecha(3) . '/base.sql.gz', 'x');
file_put_contents($BACKUPS . '/' . $fecha(1) . '/base.sql.gz', 'x');
mkdir($BACKUPS . '/otra-cosa', 0777, true);
hacer_backup();
ok(!is_dir($BACKUPS . '/' . $fecha(3)), 'test_backup_rota_viejos: con dias=2 la carpeta de hace 3 días desaparece');
ok(is_dir($BACKUPS . '/' . $fecha(1)), 'test_backup_rota_viejos: la de ayer queda');
ok(is_dir($BACKUPS . '/otra-cosa'), 'test_backup_rota_viejos: lo que no es una carpeta de fecha no se toca');
ok(is_file($BACKUPS . '/' . $fecha(0) . '/base.sql.gz'), 'test_backup_rota_viejos: el de hoy está');

// --- backup que falla no borra el anterior ---
mkdir($BACKUPS . '/' . $fecha(5), 0777, true);   // vieja: no debe rotarse si el backup de hoy falla
$GLOBALS['_config_app'] = $cfg(['backup' => ['dir' => $BACKUPS, 'dias' => 2], 'datos_dir' => $DATOS . '/no-existe']);
try { hacer_backup(); ok(false, 'test_backup_incompleto: tira si no puede leer datos_dir'); }
catch (RuntimeException $e) { ok(true, 'test_backup_incompleto: tira si no puede leer datos_dir'); }
ok(is_dir($BACKUPS . '/' . $fecha(1)) && is_dir($BACKUPS . '/' . $fecha(5)), 'test_backup_incompleto: no borra ningún backup anterior');
ok(is_file($BACKUPS . '/' . $fecha(0) . '/base.sql.gz'), 'test_backup_incompleto: no pisa el backup bueno de hoy');
ok(glob($BACKUPS . '/*.incompleto') !== [], 'test_backup_incompleto: deja la carpeta marcada como incompleta');
$GLOBALS['_config_app'] = $cfg();

/** Lo escrito en el log de errores de la prueba a partir del byte $desde (para contar avisos nuevos). */
$logDesde = function (int $desde): string {
    clearstatcache();
    $f = (string)ini_get('error_log');
    return is_file($f) ? (string)file_get_contents($f, false, null, $desde) : '';
};
$logTam = function (): int { clearstatcache(); $f = (string)ini_get('error_log'); return is_file($f) ? (int)filesize($f) : 0; };
$dia = fn(string $f) => new DateTimeImmutable("$f 04:00", $BA);

// --- test_backup_semanal: la base todos los días, archivos.zip el domingo (o si no hay ninguno) ---
borrar_arbol($BACKUPS);
$GLOBALS['_config_app'] = $cfg(['backup' => ['dir' => $BACKUPS, 'dias' => 2, 'copias_archivos' => 2]]);
$d = hacer_backup($dia('2026-12-01'));   // martes, sin ningún zip guardado
ok(is_file("$d/base.sql.gz") && is_file("$d/archivos.zip"), 'test_backup_semanal: el primer backup lleva zip aunque no sea domingo');
$d = hacer_backup($dia('2026-12-02'));   // miércoles
ok(is_file("$d/base.sql.gz") && !is_file("$d/archivos.zip"), 'test_backup_semanal: un día de semana con zip guardado lleva solo la base');
$d = hacer_backup($dia('2026-12-06'));   // domingo
ok(is_file("$d/archivos.zip"), 'test_backup_semanal: el domingo lleva zip');
$d = hacer_backup($dia('2026-12-06'), false);   // segunda corrida del mismo día, sin zip
ok(is_file("$d/archivos.zip"), 'test_backup_semanal: rehacer el día sin zip conserva el zip que tenía');
mkdir("$BACKUPS/2026-12-10.incompleto", 0777, true);
foreach (['2026-12-07', '2026-12-13', '2026-12-14'] as $f) { hacer_backup($dia($f)); }
$quedan = array_values(array_filter(scandir($BACKUPS), fn($n) => $n[0] !== '.'));
igual(['2026-12-06', '2026-12-13', '2026-12-14'], $quedan, 'test_backup_rota_copias: quedan las carpetas con alguna de las 2 bases o de los 2 zips');
$conBase = array_values(array_filter($quedan, fn($n) => is_file("$BACKUPS/$n/base.sql.gz")));
$conZip = array_values(array_filter($quedan, fn($n) => is_file("$BACKUPS/$n/archivos.zip")));
igual([['2026-12-13', '2026-12-14'], ['2026-12-06', '2026-12-13']], [$conBase, $conZip],
    'test_backup_rota_copias: backup.dias=2 bases y backup.copias_archivos=2 zips (al 06 le queda solo el zip)');
ok(!is_dir("$BACKUPS/2026-12-10.incompleto"), 'test_backup_rota_copias: un backup bueno posterior borra el .incompleto');
$GLOBALS['_config_app'] = $cfg(['backup' => ['dir' => $BACKUPS]]);
igual([14, 4], [backup_dias(), backup_copias_archivos()], 'test_backup_rota_copias: por defecto 14 bases y 4 zips');

// --- test_backup_sin_espacio: con menos del doble del backup anterior libre, no escribe y lo anota ---
cr_base();
$GLOBALS['_config_app'] = $cfg(['backup' => ['dir' => $BACKUPS, 'dias' => 2, 'copias_archivos' => 2]]);
$pedido = null;
$GLOBALS['_backup_espacio_libre'] = function (string $dir) use (&$pedido) { $pedido = $dir; return 10.0; };
$tam = $logTam();
igual(null, hacer_backup($dia('2026-12-15')), 'test_backup_sin_espacio: devuelve null');
ok(!is_dir("$BACKUPS/2026-12-15") && !is_dir("$BACKUPS/2026-12-15.tmp") && !is_dir("$BACKUPS/2026-12-15.incompleto"), 'test_backup_sin_espacio: no escribe nada');
igual($BACKUPS, $pedido, 'test_backup_sin_espacio: mide el espacio de backup.dir');
ok(str_contains($logDesde($tam), 'falta de espacio'), 'test_backup_sin_espacio: lo deja en el log');
ok(qv('SELECT ultima FROM cron_estado WHERE tarea = ?', ['backup_sin_espacio']) !== null, 'test_backup_sin_espacio: lo anota para el chequeo de salud');
$prev = (float)filesize("$BACKUPS/2026-12-14/base.sql.gz");
$GLOBALS['_backup_espacio_libre'] = fn() => 2 * $prev + 1;   // alcanza para el doble de la base (el martes no va zip)
ok(is_dir((string)hacer_backup($dia('2026-12-15'))), 'test_backup_sin_espacio: con el doble libre sí lo hace');
unset($GLOBALS['_backup_espacio_libre']);
$GLOBALS['_config_app'] = $cfg();

// --- test_cron_salud: avisa por correo (una vez por día) si el backup es viejo, quedó incompleto o no hubo espacio ---
cr_base();
borrar_arbol($BACKUPS);
$GLOBALS['_config_app'] = $cfg(['admin_defecto_email' => 'admin@x.test']);
$ahora = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$avisos = fn() => q('SELECT para, asunto, texto FROM correo_cola ORDER BY id')->fetchAll();
igual(1, cron_salud($ahora), 'test_cron_salud: sin ningún backup avisa');
q('DELETE FROM correo_cola'); q('DELETE FROM cron_estado');
$d = hacer_backup($ahora);
igual([0, []], [cron_salud($ahora), $avisos()], 'test_cron_salud: con un backup reciente no avisa');
touch("$d/base.sql.gz", $ahora->getTimestamp() - 37 * 3600);
igual(1, cron_salud($ahora), 'test_cron_salud: backup de hace más de 36 h avisa');
$a = $avisos();
igual(['admin@x.test', 'Tareas IntelliHelp: revisar los backups'], [$a[0]['para'] ?? null, $a[0]['asunto'] ?? null], 'test_cron_salud: el correo va a admin_defecto_email');
ok(str_contains($a[0]['texto'] ?? '', '37 horas'), 'test_cron_salud: dice cuántas horas tiene');
igual([0, 1], [cron_salud($ahora), count($avisos())], 'test_cron_salud: un solo correo por día');
igual([1, 2], [cron_salud($ahora->modify('+1 day')), count($avisos())], 'test_cron_salud: al otro día vuelve a avisar');
touch("$d/base.sql.gz", $ahora->getTimestamp() + 2 * 86400);
mkdir("$BACKUPS/2000-01-01.incompleto", 0777, true);
igual(1, cron_salud($ahora->modify('+2 days')), 'test_cron_salud: un .incompleto avisa');
ok(str_contains($avisos()[2]['texto'] ?? '', '2000-01-01.incompleto'), 'test_cron_salud: nombra la carpeta incompleta');
borrar_arbol("$BACKUPS/2000-01-01.incompleto");
igual(0, cron_salud($ahora->modify('+3 days')), 'test_cron_salud: sin problemas no avisa');
touch("$d/base.sql.gz", $ahora->getTimestamp() + 4 * 86400);
q('INSERT INTO cron_estado (tarea, ultima) VALUES (?, ?)', ['backup_sin_espacio', $ahora->modify('+4 days')->format('Y-m-d H:i:s.v')]);
igual(1, cron_salud($ahora->modify('+4 days')->modify('+1 hour')), 'test_cron_salud: un backup salteado por falta de espacio avisa');
ok(str_contains($avisos()[3]['texto'] ?? '', 'falta de espacio'), 'test_cron_salud: dice que faltó espacio');
$GLOBALS['_config_app'] = $cfg();

// --- test_correo_tope_diario: correo.max_dia frena los envíos hasta el día siguiente y avisa una vez en el log ---
cr_base();
$GLOBALS['_config_app'] = $cfg(['correo' => ['max_dia' => 2] + $CORREO]);
$smtp = 0;
$GLOBALS['_smtp_conexion'] = function () use (&$smtp) { $smtp++; return new CronSmtpFalso(); };
for ($i = 0; $i < 3; $i++) { cr_cola('correo_cola'); }
$tam = $logTam();
igual(2, enviar_correos_pendientes(20), 'test_correo_tope_diario: con max_dia=2 salen 2');
igual(0, enviar_correos_pendientes(20), 'test_correo_tope_diario: llegado el tope no sale ninguno más');
igual(0, enviar_correos_pendientes(20), 'test_correo_tope_diario: ni en la corrida siguiente');
igual([2, 1], [$smtp, (int)qv("SELECT COUNT(*) FROM correo_cola WHERE estado = 'pendiente'")], 'test_correo_tope_diario: el tercero queda pendiente');
igual(1, substr_count($logDesde($tam), 'tope diario'), 'test_correo_tope_diario: un solo aviso en el log');
q("UPDATE correo_cola SET proximo = proximo - INTERVAL 1 DAY WHERE estado = 'enviado'");   // los envíos pasan a ser de ayer
q("UPDATE cron_estado SET ultima = ultima - INTERVAL 1 DAY WHERE tarea = 'correo_tope'");
igual(1, enviar_correos_pendientes(20), 'test_correo_tope_diario: al otro día sale el pendiente');
igual(300, correo_tope_dia([]), 'test_correo_tope_diario: por defecto 300 por día');
unset($GLOBALS['_smtp_conexion']);
$GLOBALS['_config_app'] = $cfg();

// --- test_cron_log: bin/cron.php escribe su log en ~/tareas_logs/cron-<destino>-AAAA-MM.log ---
$home = sys_get_temp_dir() . '/cron_test_home_' . getmypid();
if (!function_exists('proc_open')) {   // Hostinger la tiene deshabilitada: ahí se mira ~/tareas_logs a mano tras el deploy
    echo "  [SALTEADA] test_cron_log: sin proc_open no se puede correr bin/cron.php aparte
";
} else {
borrar_arbol($home);
mkdir("$home/tareas_logs", 0777, true);
file_put_contents("$home/tareas_logs/cron-bin-2000-01.log", 'viejo');
$env = getenv();
$env['HOME'] = $home;
$p = proc_open([PHP_BINARY, '-n', dirname(__DIR__) . '/bin/cron.php', '--app', $home . '/no-existe'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]);
$rc = proc_close($p);
$mes = (new DateTimeImmutable('now', $BA))->format('Y-m');
igual(2, $rc, 'test_cron_log: --app inválido sale con 2');
ok(str_contains((string)@file_get_contents("$home/tareas_logs/cron-bin-$mes.log"), '--app inválido'), 'test_cron_log: el error queda en el log del mes');
ok(!is_file("$home/tareas_logs/cron-bin-2000-01.log"), 'test_cron_log: borra los logs de más de 12 meses');
borrar_arbol($home);
}

// --- backup diario en el cron (después de las 03:00 BA, una vez por día) ---
cr_base();
borrar_arbol($BACKUPS);
$r = cron_correr($hora('2026-12-04 02:59'));
ok(!isset($r['backup']), 'test_cron_backup_diario: antes de las 03:00 no corre');
$r = cron_correr($hora('2026-12-04 03:00'));
ok(isset($r['backup']), 'test_cron_backup_diario: a las 03:00 corre');
ok(isset($r['salud']), 'test_cron_backup_diario: y después el chequeo de salud');
$r = cron_correr($hora('2026-12-04 15:00'));
ok(!isset($r['backup']), 'test_cron_backup_diario: ya corrió hoy, no repite');
$r = cron_correr($hora('2026-12-05 03:01'));
ok(isset($r['backup']), 'test_cron_backup_diario: al otro día vuelve');

// --- test_cron_solo_cli y argumentos ---
cr_base();
ob_start(); $rc = cron_main(['cron.php', '--app', '/x'], 'cgi-fcgi'); $sal = ob_get_clean();
igual(1, $rc, 'test_cron_solo_cli: fuera de CLI se niega');
igual('', $sal, 'test_cron_solo_cli: y no imprime nada');
igual(0, (int)qv('SELECT COUNT(*) FROM cron_estado'), 'test_cron_solo_cli: ni hace nada');
$GLOBALS['_config_app'] = $cfg(['correo' => ['clave_app' => ''] + $CORREO]);
ob_start(); $rc = cron_main(['cron.php', '--app', '/x', '--probar-correo', 'a@b.com'], 'cli'); $sal = ob_get_clean();
igual([0, "correo apagado\n"], [$rc, $sal], 'test_probar_correo: sin clave_app imprime "correo apagado"');
$GLOBALS['_config_app'] = $cfg();
$conex = 0;
$GLOBALS['_smtp_conexion'] = function () use (&$conex) { $conex++; return new CronSmtpFalso(); };
ob_start(); $rc = cron_main(['cron.php', '--app', '/x', '--probar-correo', 'a@b.com'], 'cli'); $sal = ob_get_clean();
igual([0, 1], [$rc, $conex], 'test_probar_correo: con clave manda 1 correo de prueba');
ok(str_contains($sal, 'a@b.com') && !str_contains($sal, 'clave-xyz'), 'test_probar_correo: avisa el destino y no imprime la clave');
unset($GLOBALS['_smtp_conexion']);
$conex = 0;
$GLOBALS['_smtp_conexion'] = function () use (&$conex) { $conex++; return new CronSmtpFalso(); };
foreach (['', 'no-es-mail', 'a@b.com, c@d.com'] as $malo) {
    ob_start(); $rc = cron_main(['cron.php', '--app', '/x', '--probar-correo', $malo], 'cli'); $sal = ob_get_clean();
    igual([1, 0], [$rc, $conex], 'test_probar_correo: dirección ' . json_encode($malo) . ' da error y no conecta');
}
unset($GLOBALS['_smtp_conexion']);
ob_start(); $rc = cron_main(['cron.php', '--app', '/x', '--solo', 'nada'], 'cli'); $sal = ob_get_clean();
igual(2, $rc, 'test_cron_solo: --solo con nombre desconocido sale con 2');
ob_start(); $rc = cron_main(['cron.php', '--app', '/x', '--solo', 'recordatorios'], 'cli'); $sal = ob_get_clean();
igual(0, $rc, 'test_cron_solo: --solo recordatorios corre');
ok(str_contains($sal, 'recordatorios'), 'test_cron_solo: imprime el resumen');

unset($GLOBALS['_config_app']);
borrar_arbol($DATOS); borrar_arbol($BACKUPS);
ini_set('error_log', (string)$logPrevio);
