<?php
declare(strict_types=1);

// ============================================================
//  Batería de tests — tareas-intellihelp
//
//  Corre todos los test/*_test.php en orden alfabético. Los que necesitan base
//  llaman a test_db(), que usa la MariaDB local del puerto 3307
//  (bin/mariadb-dev.ps1 start) y recrea `tareas_test` en cada corrida.
//
//  Cómo se corre (desde la raíz del repo):
//      bin/test.sh            # carga las extensiones que le faltan al PHP local
//      php test/run_tests.php # si tu PHP ya las trae
//
//  Salida: una línea [OK]/[XX] por prueba y el resumen
//  «N pruebas · N correctas · N fallidas». Código 0 si todo pasó, 1 si algo falló.
// ============================================================

error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('America/Argentina/Buenos_Aires');

require __DIR__ . '/lib/t.php';

$archivos = glob(__DIR__ . '/*_test.php') ?: [];
sort($archivos);
// Filtro opcional: `bash bin/test.sh usuarios` corre solo los *usuarios*_test.php.
$filtro = $argv[1] ?? '';
if ($filtro !== '') {
    $archivos = array_values(array_filter($archivos, fn($f) => str_contains(basename($f), $filtro)));
}
foreach ($archivos as $f) {
    echo "\n== " . basename($f) . " ==\n";
    try {
        require $f;
    } catch (Throwable $e) {
        // Una excepción (p. ej. MariaDB caída) cuenta como falla, no se saltea.
        ok(false, basename($f) . ' tiró ' . get_class($e) . ': ' . $e->getMessage());
    }
}

$T = $GLOBALS['T']; $F = $GLOBALS['F'];
echo "\n$T pruebas · " . ($T - $F) . " correctas · $F fallidas\n";
if ($F > 0) {
    echo "Fallaron:\n";
    foreach ($GLOBALS['fallos'] as $n) { echo "  - $n\n"; }
    exit(1);
}
exit(0);
