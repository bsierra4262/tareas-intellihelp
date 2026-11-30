<?php
declare(strict_types=1);

// ============================================================
//  Migrador planka.sql (pg_dump plano) -> MariaDB, conservando los IDs.
//
//  Uso:
//    php bin/migrar_planka.php --sql <planka.sql> [--datos <dir data de Planka> --destino-datos <dir>]
//                              [--verificar <tablas-y-filas.txt>] [--forzar]
//
//  Conecta con la config de la app (db()). Se saltea migration, migration_lock y session.
//  Si user_account ya tiene filas se niega a correr, salvo con --forzar.
// ============================================================

require_once __DIR__ . '/../app/web/app/db.php';
require_once __DIR__ . '/../app/web/app/migracion/copy_parser.php';

/** Tablas de Planka que no se migran (control de migraciones de Knex y sesiones vivas). */
const MIGRACION_TABLAS_OMITIDAS = ['migration', 'migration_lock', 'session'];

/** Copia $origen en $destino recursivamente, conservando las rutas relativas. Devuelve cuántos archivos copió. */
function copiar_datos(string $origen, string $destino): int {
    if (!is_dir($origen)) { throw new RuntimeException("No existe la carpeta de datos $origen"); }
    $origen = rtrim(str_replace('\\', '/', $origen), '/');
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($origen, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($origen) + 1);
        $dest = rtrim($destino, '/\\') . '/' . $rel;
        if ($f->isDir()) {
            if (!is_dir($dest) && !mkdir($dest, 0775, true)) { throw new RuntimeException("No pude crear $dest"); }
        } else {
            if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0775, true)) { throw new RuntimeException('No pude crear ' . dirname($dest)); }
            if (!copy($f->getPathname(), $dest)) { throw new RuntimeException("No pude copiar $rel"); }
            $n++;
        }
    }
    return $n;
}

/**
 * Importa el dump en $pdo. Opciones: 'forzar' (bool), 'datos' y 'destino_datos' (carpetas).
 * Devuelve ['tablas' => [tabla => filas], 'archivos' => N].
 */
function migrar_planka(PDO $pdo, string $rutaSql, array $opc = []): array {
    if (!is_file($rutaSql)) { throw new RuntimeException("No existe $rutaSql"); }
    // Protección contra una segunda importación sobre producción.
    $hay = (int)$pdo->query('SELECT COUNT(*) FROM user_account')->fetchColumn();
    if ($hay > 0 && empty($opc['forzar'])) {
        throw new RuntimeException("user_account ya tiene $hay filas: no importo. Usá --forzar si estás seguro.");
    }
    $tipos = leer_tipos($rutaSql);
    $conteos = [];
    $stmt = null; $tablaAbierta = null;
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach (leer_copys($rutaSql) as $r) {
            $t = $r['tabla'];
            if (in_array($t, MIGRACION_TABLAS_OMITIDAS, true)) { continue; }
            if ($t !== $tablaAbierta) {
                // Una transacción por tabla: se cierra la anterior y se abre la nueva.
                if ($tablaAbierta !== null) { $pdo->commit(); }
                $pdo->beginTransaction();
                $tablaAbierta = $t;
                $cols = array_map(fn($c) => "`$c`", $r['columnas']);
                $stmt = $pdo->prepare("INSERT INTO `$t` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
                $conteos[$t] ??= 0;
            }
            $vals = [];
            foreach ($r['columnas'] as $c) {
                $vals[] = convertir_valor($tipos[$t][$c] ?? 'text', $r['fila'][$c] ?? null);
            }
            $stmt->execute($vals);
            $conteos[$t]++;
        }
        if ($tablaAbierta !== null) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        // Con --forzar las tablas anteriores ya quedaron commiteadas: avisar que la base quedó a medias.
        $hechas = array_diff(array_keys($conteos), [$tablaAbierta]);
        if (!empty($opc['forzar']) && $hechas) {
            fwrite(STDERR, 'ADVERTENCIA: la importación falló en `' . $tablaAbierta . '`; ya quedaron commiteadas: ' . implode(', ', $hechas) . ". Revisá la base antes de reintentar.
");
        }
        throw $e;
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }
    $archivos = 0;
    if (!empty($opc['datos']) && !empty($opc['destino_datos'])) {
        $archivos = copiar_datos($opc['datos'], $opc['destino_datos']);
    }
    return ['tablas' => $conteos, 'archivos' => $archivos];
}

/** Compara los conteos de la base con los esperados; devuelve una lista de diferencias (vacía si todo coincide). */
function verificar_conteos(PDO $pdo, array $esperados): array {
    $dif = [];
    foreach ($esperados as $t => $n) {
        if (in_array($t, MIGRACION_TABLAS_OMITIDAS, true)) { continue; }
        $hay = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
        if ($hay !== $n) { $dif[] = "$t: esperado $n, hay $hay"; }
    }
    return $dif;
}

/** Punto de entrada de la línea de comandos. */
function migrar_planka_cli(): int {
    $o = getopt('', ['sql:', 'datos:', 'destino-datos:', 'verificar:', 'forzar']);
    if (empty($o['sql'])) {
        fwrite(STDERR, "Uso: php bin/migrar_planka.php --sql <planka.sql> [--datos <dir> --destino-datos <dir>] [--verificar <tablas-y-filas.txt>] [--forzar]\n");
        return 2;
    }
    try {
        $res = migrar_planka(db(), $o['sql'], [
            'forzar' => isset($o['forzar']),
            'datos' => $o['datos'] ?? null,
            'destino_datos' => $o['destino-datos'] ?? null,
        ]);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        return 1;
    }
    echo "Filas importadas por tabla:\n";
    foreach ($res['tablas'] as $t => $n) { printf("  %-26s %6d\n", $t, $n); }
    echo '  total: ' . array_sum($res['tablas']) . ' filas en ' . count($res['tablas']) . " tablas\n";
    echo "Archivos copiados: {$res['archivos']}\n";
    if (!empty($o['verificar'])) {
        $dif = verificar_conteos(db(), leer_conteos_psql($o['verificar']));
        if ($dif) { echo "DIFERENCIAS:\n  " . implode("\n  ", $dif) . "\n"; return 1; }
        echo "Verificación OK: los conteos coinciden con {$o['verificar']}\n";
    }
    return 0;
}

// Sólo corre como script, no cuando lo incluyen los tests.
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    exit(migrar_planka_cli());
}
