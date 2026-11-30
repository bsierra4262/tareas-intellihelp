<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/archivos.php';

// ============================================================
//  Backup diario en PHP puro (en Hostinger no hay shell_exec ni mysqldump desde PHP).
//  <backup.dir>/<AAAA-MM-DD>/base.sql.gz   cada tabla: DROP, CREATE y INSERT de a 500 filas (una sentencia por línea)
//                            archivos.zip  todo datos_dir menos cron.lock
//  Se arma en <fecha>.tmp y recién al terminar bien se mueve a <fecha>. Si algo falla queda como
//  <fecha>.incompleto, se anota en el log, no se rota nada y el backup bueno anterior no se toca.
//  Para restaurar: zcat base.sql.gz | mysql <base>   y descomprimir archivos.zip en datos_dir.
// ============================================================

const BACKUP_FILAS_POR_INSERT = 500;
const BACKUP_BYTES_POR_INSERT = 1048576;   // también se vuelca el lote al pasar ~1 MB (filas con textos grandes)
const BACKUP_DIAS_DEFECTO = 14;
const BACKUP_ZIP_REABRIR_CADA = 200;   // ZipArchive mantiene abierto cada archivo hasta close(): se cierra seguido para no pasar el límite de descriptores

/** Carpeta de los backups: backup.dir o, por defecto, ~/tareas_backups/<carpeta del sitio> (fuera del webroot). */
function backup_dir(): string {
    $d = rtrim((string)(config_app()['backup']['dir'] ?? ''), '/\\');
    if ($d !== '') { return $d; }
    $cfg = ruta_config();   // <home>/tareas_config/<carpeta del sitio>.php
    return dirname($cfg, 2) . '/tareas_backups/' . basename($cfg, '.php');
}

/** Días que se guardan los backups (backup.dias, 14 por defecto). */
function backup_dias(): int {
    $n = (int)(config_app()['backup']['dias'] ?? 0);
    return $n > 0 ? $n : BACKUP_DIAS_DEFECTO;
}

/** Fecha de hoy en Buenos Aires (el nombre de la carpeta del día). */
function backup_fecha(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d');
}

/** Ruta absoluta y sin enlaces, aunque el último tramo todavía no exista (se resuelve el ancestro que sí existe). */
function backup_ruta_real(string $ruta): string {
    // Primero se quitan los tramos . y .. (un ".." después de un tramo que no existe no lo resuelve realpath).
    $partes = [];
    foreach (explode('/', str_replace('\\', '/', $ruta)) as $p) {
        if ($p === '.' || ($p === '' && $partes !== [])) { continue; }
        if ($p === '..') { if (count($partes) > 1 || (count($partes) === 1 && $partes[0] !== '')) { array_pop($partes); } continue; }
        $partes[] = $p;
    }
    $ruta = rtrim(implode('/', $partes), '/');
    $resto = [];
    $real = false;
    while ($ruta !== '' && ($real = realpath($ruta)) === false) {
        $resto[] = basename($ruta);
        $siguiente = dirname($ruta);
        if ($siguiente === $ruta) { break; }
        $ruta = $siguiente;
    }
    $raiz = $real !== false ? str_replace('\\', '/', $real) : $ruta;
    $r = rtrim($raiz . '/' . implode('/', array_reverse($resto)), '/');
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($r) : $r;
}

/** Los backups nunca van dentro del webroot (se bajarían por HTTP) ni dentro de datos_dir (entrarían en su propio zip). Tira antes de escribir nada. */
function backup_exigir_dir_privado(string $base): void {
    $real = backup_ruta_real($base) . '/';
    $prohibidos = ['el webroot' => dirname(__DIR__)];
    $datos = rtrim((string)(config_app()['datos_dir'] ?? ''), '/\\');
    if ($datos !== '') { $prohibidos['datos_dir'] = $datos; }
    foreach ($prohibidos as $nombre => $dir) {
        if (str_starts_with($real, backup_ruta_real($dir) . '/')) { throw new RuntimeException("backup.dir no puede estar dentro de $nombre"); }
    }
}

/** Hace el backup de hoy y devuelve su carpeta. Tira RuntimeException si algo falla (queda <fecha>.incompleto). */
function hacer_backup(): string {
    $base = backup_dir();
    $fecha = backup_fecha();
    backup_exigir_dir_privado($base);
    if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) { throw new RuntimeException('backup: no puedo crear ' . $base); }
    @chmod($base, 0700);
    $tmp = "$base/$fecha.tmp";
    borrar_directorio($tmp);
    if (!@mkdir($tmp, 0700)) { throw new RuntimeException('backup: no puedo crear ' . $tmp); }
    try {
        backup_base("$tmp/base.sql.gz");
        backup_archivos("$tmp/archivos.zip");
    } catch (Throwable $e) {
        $marca = "$base/$fecha.incompleto";
        borrar_directorio($marca);
        @rename($tmp, $marca);
        error_log("hacer_backup: backup de $fecha INCOMPLETO (queda en $marca, no se rotó nada): " . $e->getMessage());
        throw new RuntimeException('backup incompleto: ' . $e->getMessage(), 0, $e);
    }
    $final = "$base/$fecha";
    borrar_directorio($final);
    if (!rename($tmp, $final)) { throw new RuntimeException("backup: no puedo mover $tmp a $final"); }
    backup_rotar($base, $fecha);
    return $final;
}

/** Vuelca todas las tablas (no las vistas) a un .sql.gz. */
function backup_base(string $destino): void {
    $gz = @gzopen($destino, 'wb6');
    if ($gz === false) { throw new RuntimeException("no puedo escribir $destino"); }
    $pdo = db();
    $buffer = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    try {
        // Una foto única de la base: todas las tablas salen del mismo instante aunque la app siga escribiendo.
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        backup_escribir($gz, "-- Backup de tareas-intellihelp, " . gmdate('Y-m-d H:i:s') . " UTC\nSET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\n");
        $tablas = [];
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $t) {
            if (strtoupper((string)$t[1]) === 'BASE TABLE') { $tablas[] = (string)$t[0]; }
        }
        foreach ($tablas as $t) {
            $crear = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
            backup_escribir($gz, "\nDROP TABLE IF EXISTS `$t`;\n" . $crear[1] . ";\n");
            // Sin buffer: una tabla grande no entra entera en memoria. Se lee todo antes de pedir otra consulta.
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $st = $pdo->query("SELECT * FROM `$t`");
            try {
                $lote = [];
                $bytes = 0;
                $columnas = '';
                while (($fila = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if ($columnas === '') { $columnas = implode(', ', array_map(fn($c) => "`$c`", array_keys($fila))); }
                    $lote[] = '(' . implode(', ', array_map(fn($v) => backup_valor($pdo, $v), $fila)) . ')';
                    $bytes += strlen($lote[count($lote) - 1]);
                    if (count($lote) >= BACKUP_FILAS_POR_INSERT || $bytes >= BACKUP_BYTES_POR_INSERT) {
                        backup_escribir($gz, "INSERT INTO `$t` ($columnas) VALUES " . implode(', ', $lote) . ";\n");
                        $lote = [];
                        $bytes = 0;
                    }
                }
                if ($lote !== []) { backup_escribir($gz, "INSERT INTO `$t` ($columnas) VALUES " . implode(', ', $lote) . ";\n"); }
            } finally {
                $st->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffer);
            }
        }
        backup_escribir($gz, "\nSET FOREIGN_KEY_CHECKS = 1;\n");
    } finally {
        try { $pdo->exec('COMMIT'); } catch (Throwable) {}
        gzclose($gz);
    }
}

/** Valor SQL de una celda. Las comillas, barras y saltos de línea salen escapados, así cada INSERT es una sola línea. */
function backup_valor(PDO $pdo, mixed $v): string {
    if ($v === null) { return 'NULL'; }
    if (is_int($v)) { return (string)$v; }
    return $pdo->quote((string)$v);
}

function backup_escribir($gz, string $texto): void {
    if (gzwrite($gz, $texto) === false) { throw new RuntimeException('falló la escritura del .sql.gz'); }
}

/** Zip de datos_dir (sin cron.lock). Un archivo que no se puede leer hace fallar el backup. */
function backup_archivos(string $destino): void {
    $raiz = datos_dir();
    if (!is_dir($raiz)) { throw new RuntimeException("datos_dir no existe: $raiz"); }
    $zip = new ZipArchive();
    if ($zip->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { throw new RuntimeException("no puedo crear $destino"); }
    $lote = [];   // rel => ruta de lo agregado desde el último close()
    $n = 0;
    $total = 0;
    $cerrar = function () use ($zip, $destino, &$lote): void {
        if (isset($GLOBALS['_backup_antes_de_cerrar'])) { ($GLOBALS['_backup_antes_de_cerrar'])(array_values($lote)); }   // las pruebas borran un archivo acá
        if (@$zip->close()) { $lote = []; return; }
        // Un archivo que desapareció entre el listado y el cierre (un adjunto borrado justo ahora): tras un close() fallido el objeto
        // queda sin inicializar, así que se reabre el zip (lo ya cerrado sigue en disco) y se rehace el tramo con lo que todavía existe.
        if ($zip->open($destino, ZipArchive::CREATE) !== true) { throw new RuntimeException("no puedo reabrir $destino"); }
        foreach ($lote as $rel => $ruta) {
            if (is_file($ruta)) { $zip->addFile($ruta, $rel); }
        }
        $lote = [];
        if (!$zip->close()) { throw new RuntimeException("no pude cerrar $destino"); }
    };
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
    foreach ($it as $archivo) {
        $ruta = $archivo->getPathname();
        $rel = str_replace('\\', '/', substr($ruta, strlen($raiz) + 1));
        if ($rel === 'cron.lock') { continue; }
        if (!is_file($ruta)) { continue; }   // se borró recién
        if (!is_readable($ruta) || !$zip->addFile($ruta, $rel)) { throw new RuntimeException("no puedo leer $rel"); }
        $lote[$rel] = $ruta;
        $total++;
        if (++$n % BACKUP_ZIP_REABRIR_CADA === 0) {
            $cerrar();
            if ($zip->open($destino) !== true) { throw new RuntimeException("no puedo reabrir $destino"); }
        }
    }
    if ($total === 0) { $zip->addFromString('LEEME.txt', 'datos_dir estaba vacío'); }
    $cerrar();
}

/** Borra las carpetas <fecha> y <fecha>.incompleto con más de backup.dias días. Lo que no tiene forma de fecha no se toca. */
function backup_rotar(string $base, string $hoy): void {
    $limite = (new DateTimeImmutable($hoy))->modify('-' . backup_dias() . ' days')->format('Y-m-d');
    foreach (scandir($base) ?: [] as $n) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(\.incompleto)?$/', $n, $m) && $m[1] < $limite && is_dir("$base/$n")) {
            borrar_directorio("$base/$n");
        }
    }
}
