<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/archivos.php';

// ============================================================
//  Backup en PHP puro (en Hostinger no hay shell_exec ni mysqldump desde PHP).
//  <backup.dir>/<AAAA-MM-DD>/base.sql.gz   todos los días: cada tabla con DROP, CREATE e INSERT de a 500 filas (una sentencia por línea)
//                            archivos.zip  una vez por semana (domingo de Buenos Aires, o si no hay ningún zip guardado):
//                                          todo datos_dir menos cron.lock
//  Se guardan las últimas backup.dias bases (14) y los últimos backup.copias_archivos zips (4).
//  Antes de escribir se mira el espacio libre: si no alcanza para dos veces el backup anterior, no se hace (queda en el
//  log y en cron_estado 'backup_sin_espacio', que el chequeo de salud del cron avisa por correo).
//  Se arma en <fecha>.tmp y recién al terminar bien se mueve a <fecha>. Si algo falla queda como
//  <fecha>.incompleto, se anota en el log, no se rota nada y el backup bueno anterior no se toca.
//  Para restaurar: zcat base.sql.gz | mysql <base>   y descomprimir en datos_dir el archivos.zip más reciente.
//  Ojo: los adjuntos subidos después de ese zip no están en el backup hasta el domingo siguiente.
// ============================================================

const BACKUP_FILAS_POR_INSERT = 500;
const BACKUP_BYTES_POR_INSERT = 1048576;   // también se vuelca el lote al pasar ~1 MB (filas con textos grandes)
const BACKUP_DIAS_DEFECTO = 14;
const BACKUP_COPIAS_ARCHIVOS_DEFECTO = 4;
const BACKUP_DIA_ARCHIVOS = 0;   // domingo (format('w'))
const BACKUP_MARGEN_ESPACIO = 2;   // hace falta libre al menos el doble del backup anterior
const BACKUP_ZIP_REABRIR_CADA = 200;   // ZipArchive mantiene abierto cada archivo hasta close(): se cierra seguido para no pasar el límite de descriptores

/** Carpeta de los backups: backup.dir o, por defecto, ~/tareas_backups/<carpeta del sitio> (fuera del webroot). */
function backup_dir(): string {
    $d = rtrim((string)(config_app()['backup']['dir'] ?? ''), '/\\');
    if ($d !== '') { return $d; }
    $cfg = ruta_config();   // <home>/tareas_config/<carpeta del sitio>.php
    return dirname($cfg, 2) . '/tareas_backups/' . basename($cfg, '.php');
}

/** Cuántas bases (base.sql.gz, una por día) se guardan: backup.dias, 14 por defecto. */
function backup_dias(): int {
    $n = (int)(config_app()['backup']['dias'] ?? 0);
    return $n > 0 ? $n : BACKUP_DIAS_DEFECTO;
}

/** Cuántos archivos.zip (uno por semana) se guardan: backup.copias_archivos, 4 por defecto. */
function backup_copias_archivos(): int {
    $n = (int)(config_app()['backup']['copias_archivos'] ?? 0);
    return $n > 0 ? $n : BACKUP_COPIAS_ARCHIVOS_DEFECTO;
}

/** Fecha de $ahora (o de hoy) en Buenos Aires: el nombre de la carpeta del día. */
function backup_fecha(?DateTimeImmutable $ahora = null): string {
    return ($ahora ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('America/Argentina/Buenos_Aires'))->format('Y-m-d');
}

/** Carpetas de backups completos (<fecha>, sin sufijo), de la más nueva a la más vieja. */
function backup_completos(string $base): array {
    $sal = [];
    foreach (is_dir($base) ? (scandir($base) ?: []) : [] as $n) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $n) && is_dir("$base/$n")) { $sal[] = $n; }
    }
    rsort($sal);
    return $sal;
}

/** Ruta del $nombre (base.sql.gz o archivos.zip) más reciente entre los backups completos, sin mirar la carpeta $excepto; null si no hay. */
function backup_ultimo(string $base, string $nombre, ?string $excepto = null): ?string {
    foreach (backup_completos($base) as $n) {
        if ($n !== $excepto && is_file("$base/$n/$nombre")) { return "$base/$n/$nombre"; }
    }
    return null;
}

/** ¿El backup de $ahora lleva archivos.zip? El domingo, o si no hay ningún zip guardado (sin contar el de ese día, que se rehace). */
function backup_toca_archivos(string $base, DateTimeImmutable $ahora): bool {
    $ba = $ahora->setTimezone(new DateTimeZone('America/Argentina/Buenos_Aires'));
    return (int)$ba->format('w') === BACKUP_DIA_ARCHIVOS || backup_ultimo($base, 'archivos.zip', $ba->format('Y-m-d')) === null;
}

/** Espacio libre en $dir, en bytes (las pruebas lo reemplazan con $GLOBALS['_backup_espacio_libre']); null si no se puede saber. */
function backup_espacio_libre(string $dir): ?float {
    if (isset($GLOBALS['_backup_espacio_libre'])) { return ($GLOBALS['_backup_espacio_libre'])($dir); }
    $libre = @disk_free_space($dir);
    return $libre === false ? null : (float)$libre;
}

/**
 * Para el chequeo de salud del cron: 'ultimo' = momento (timestamp) del base.sql.gz completo más reciente, null si no hay;
 * 'incompletos' = carpetas <fecha>.incompleto que quedan.
 */
function backup_estado(): array {
    $base = backup_dir();
    $ultimo = backup_ultimo($base, 'base.sql.gz');
    $incompletos = [];
    foreach (is_dir($base) ? (scandir($base) ?: []) : [] as $n) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}\.incompleto$/', $n)) { $incompletos[] = $n; }
    }
    return ['ultimo' => $ultimo === null ? null : (int)filemtime($ultimo), 'incompletos' => $incompletos];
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

/**
 * Hace el backup del día de $ahora (hoy si es null) y devuelve su carpeta. $conArchivos: null = lo decide
 * backup_toca_archivos(). Si no hay espacio libre para dos veces el backup anterior, no escribe nada, lo anota
 * y devuelve null. Tira RuntimeException si algo falla (queda <fecha>.incompleto).
 */
function hacer_backup(?DateTimeImmutable $ahora = null, ?bool $conArchivos = null): ?string {
    $ahora ??= new DateTimeImmutable('now');
    $base = backup_dir();
    $fecha = backup_fecha($ahora);
    backup_exigir_dir_privado($base);
    if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) { throw new RuntimeException('backup: no puedo crear ' . $base); }
    @chmod($base, 0700);
    $conArchivos ??= backup_toca_archivos($base, $ahora);

    // Espacio: lo que ocupó el backup anterior (su base y, si hoy va zip, el último zip) por el margen.
    $previo = 0.0;
    if (($b = backup_ultimo($base, 'base.sql.gz')) !== null) { $previo += (float)filesize($b); }
    if ($conArchivos && ($z = backup_ultimo($base, 'archivos.zip')) !== null) { $previo += (float)filesize($z); }
    $libre = backup_espacio_libre($base);
    if ($previo > 0 && $libre !== null && $libre < BACKUP_MARGEN_ESPACIO * $previo) {
        error_log(sprintf('hacer_backup: backup de %s NO hecho por falta de espacio: quedan %.1f MB libres y el anterior ocupa %.1f MB (hace falta el doble)',
            $fecha, $libre / 1048576, $previo / 1048576));
        try {
            q('INSERT INTO cron_estado (tarea, ultima) VALUES (?, UTC_TIMESTAMP(3)) ON DUPLICATE KEY UPDATE ultima = VALUES(ultima)', ['backup_sin_espacio']);
        } catch (Throwable $e) { error_log('hacer_backup: no pude anotar backup_sin_espacio: ' . $e->getMessage()); }
        return null;
    }

    $tmp = "$base/$fecha.tmp";
    borrar_directorio($tmp);
    if (!@mkdir($tmp, 0700)) { throw new RuntimeException('backup: no puedo crear ' . $tmp); }
    try {
        backup_base("$tmp/base.sql.gz");
        if ($conArchivos) { backup_archivos("$tmp/archivos.zip"); }
    } catch (Throwable $e) {
        $marca = "$base/$fecha.incompleto";
        borrar_directorio($marca);
        @rename($tmp, $marca);
        error_log("hacer_backup: backup de $fecha INCOMPLETO (queda en $marca, no se rotó nada): " . $e->getMessage());
        throw new RuntimeException('backup incompleto: ' . $e->getMessage(), 0, $e);
    }
    $final = "$base/$fecha";
    // Una segunda corrida del mismo día sin zip conserva el zip que ya tenía la carpeta.
    if (!$conArchivos && is_file("$final/archivos.zip")) { @rename("$final/archivos.zip", "$tmp/archivos.zip"); }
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

/**
 * Deja las últimas backup.dias bases y los últimos backup.copias_archivos zips (contando las carpetas completas de la más
 * nueva a la más vieja); una carpeta anterior a $hoy que ya no guarda ninguno de los dos se borra entera. Las
 * <fecha>.incompleto de $hoy o anteriores también se borran: este backup bueno las reemplaza (el detalle quedó en el log).
 * Lo que no tiene forma de fecha no se toca.
 */
function backup_rotar(string $base, string $hoy): void {
    $bases = 0;
    $zips = 0;
    foreach (backup_completos($base) as $n) {
        $d = "$base/$n";
        $tieneBase = is_file("$d/base.sql.gz");
        $tieneZip = is_file("$d/archivos.zip");
        $quedaBase = $tieneBase && ++$bases <= backup_dias();
        $quedaZip = $tieneZip && ++$zips <= backup_copias_archivos();
        if (!$quedaBase && !$quedaZip) {
            if ($n < $hoy) { borrar_directorio($d); }
            continue;
        }
        if ($tieneBase && !$quedaBase) { @unlink("$d/base.sql.gz"); }
        if ($tieneZip && !$quedaZip) { @unlink("$d/archivos.zip"); }
    }
    foreach (scandir($base) ?: [] as $n) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})\.incompleto$/', $n, $m) && $m[1] <= $hoy && is_dir("$base/$n")) {
            borrar_directorio("$base/$n");
        }
    }
}
