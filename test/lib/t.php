<?php
declare(strict_types=1);

// ============================================================
//  Andamiaje mínimo de pruebas: ok(), igual() y test_db().
//  Lo carga test/run_tests.php; los *_test.php sólo usan estas funciones.
// ============================================================

// Contadores globales: total, fallidas y nombres de las que fallaron.
$GLOBALS['T'] = 0;
$GLOBALS['F'] = 0;
$GLOBALS['fallos'] = [];

/** Registra una prueba booleana e imprime [OK] o [XX]. */
function ok(bool $cond, string $nombre): void {
    $GLOBALS['T']++;
    if ($cond) { echo "  [OK] $nombre\n"; return; }
    $GLOBALS['F']++;
    $GLOBALS['fallos'][] = $nombre;
    echo "  [XX] $nombre\n";
}

/** Igualdad estricta (===); si falla, muestra lo esperado y lo obtenido. */
function igual(mixed $esperado, mixed $real, string $nombre): void {
    $GLOBALS['T']++;
    if ($esperado === $real) { echo "  [OK] $nombre\n"; return; }
    $GLOBALS['F']++;
    $GLOBALS['fallos'][] = $nombre;
    echo "  [XX] $nombre\n";
    echo '       esperado: ' . var_export($esperado, true) . "\n";
    echo '       obtenido: ' . var_export($real, true) . "\n";
}

function test_db_nombre_valido(string $nombre): bool {
    return $nombre === 'tareas_test' || (bool)preg_match('/_(te|test)$/', $nombre);
}

/**
 * Conexión a la base de pruebas `tareas_test` de la MariaDB local
 * (127.0.0.1:3307, root sin clave; ver bin/mariadb-dev.ps1).
 * La recrea vacía en cada llamada y le carga app/db/schema.sql si existe, más las migraciones.
 * Si no hay servidor o falta pdo_mysql NO saltea: tira una excepción clara,
 * así la falla se ve en la corrida y no pasa por verde sin probar nada.
 */
function test_db(): PDO {
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('Falta la extensión pdo_mysql. Corré los tests con bin/test.sh (ver README).');
    }
    $host = getenv('TAREAS_TEST_DB_HOST') ?: '127.0.0.1';
    $port = getenv('TAREAS_TEST_DB_PORT') ?: '3307';
    // Local: root sin clave sobre `tareas_test`, que se recrea entera. En el hosting
    // (no hay root ni CREATE DATABASE) se pasa TAREAS_TEST_DB_USER/PASS/NAME: se usa esa
    // base, que tiene que ser SOLO de pruebas porque se le borran todas las tablas.
    $user = getenv('TAREAS_TEST_DB_USER') ?: 'root';
    $pass = getenv('TAREAS_TEST_DB_PASS') ?: '';
    $nombre = getenv('TAREAS_TEST_DB_NAME') ?: 'tareas_test';
    $propia = $user !== 'root';
    // Guarda: a esta base se le borra TODO. Solo nombres de pruebas, nunca la migrada.
    if (!test_db_nombre_valido($nombre)) {
        throw new RuntimeException("Me niego a vaciar la base «{$nombre}»: el nombre tiene que terminar en _te o _test (o ser tareas_test).");
    }
    try {
        $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4" . ($propia ? ";dbname=$nombre" : ''), $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        throw new RuntimeException("No hay MariaDB en $host:$port. Levantala con: powershell -File bin/mariadb-dev.ps1 start (" . $e->getMessage() . ')');
    }
    if ($propia) {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $t) {
            $pdo->exec(($t[1] === 'VIEW' ? 'DROP VIEW `' : 'DROP TABLE `') . $t[0] . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    } else {
        $pdo->exec("DROP DATABASE IF EXISTS `$nombre`");
        $pdo->exec("CREATE DATABASE `$nombre` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$nombre`");
    }
    $schema = __DIR__ . '/../../app/db/schema.sql';
    if (is_file($schema)) {
        // Sentencia por sentencia: un exec() multi-sentencia ignora errores después de la primera.
        require_once __DIR__ . '/../../app/web/app/db.php';
        db_cargar_script($pdo, (string)file_get_contents($schema));
        // Encima, las migraciones de esquema (app/db/migraciones), igual que en el servidor.
        require_once __DIR__ . '/../../app/web/app/migraciones.php';
        aplicar_migraciones($pdo);
    }
    return $pdo;
}

/**
 * Lee una respuesta grabada del contrato de Planka (test/contrato/grabado/, gitignored).
 * $paso es el prefijo del archivo ('09', '15a'...). Si la carpeta o el archivo no están
 * (p. ej. en el servidor) devuelve null y avisa con [SALTEADA]: el llamador debe saltear
 * esa prueba, no fallarla.
 */
function contrato(string $paso): ?array {
    $dir = __DIR__ . '/../contrato/grabado';
    $f = is_dir($dir) ? (glob("$dir/$paso-*.json") ?: [null])[0] : null;
    if ($f === null) {
        echo "  [SALTEADA] sin contrato grabado ($paso): faltan test/contrato/grabado/ (se graba con bin/grabar_contrato.py)
";
        return null;
    }
    $g = json_decode((string)file_get_contents($f), true);
    if (!is_array($g)) { throw new RuntimeException("Grabación con JSON roto: $f"); }
    return $g;
}
