<?php
declare(strict_types=1);

// ============================================================
//  Acceso a MariaDB: db(), q(), q1(), qv() y carga de scripts SQL.
// ============================================================

/**
 * Ruta del archivo de config de la app. Orden:
 *  1. $TAREAS_CONFIG (lo usan los tests y los scripts de línea de comandos);
 *  2. app/server-config/config.php (desarrollo local);
 *  3. en Hostinger: <home>/tareas_config/<carpeta del sitio>.php, o config.php
 *     en esa misma carpeta. Así la config vive FUERA de public_html (mismo criterio
 *     que el CRM). El home se saca de la ruta del código (.../<home>/domains/...).
 */
function ruta_config(): string {
    $env = getenv('TAREAS_CONFIG');
    if ($env) { return $env; }
    $local = __DIR__ . '/../../server-config/config.php';
    if (is_file($local)) { return $local; }
    $codigo = str_replace(chr(92), '/', __DIR__);
    if (preg_match('#^(.*?)/domains/.+/public_html/(?:[^/]+/)*?([^/]+)/app$#', $codigo, $m)) {
        foreach ([$m[1] . '/tareas_config/' . $m[2] . '.php', $m[1] . '/tareas_config/config.php'] as $c) {
            if (is_file($c)) { return $c; }
        }
    }
    return $local;   // no existe: quien llama decide qué hacer
}

/** Lee la config de la app (ver ruta_config()). */
function db_config(): array {
    $ruta = ruta_config();
    if (!is_file($ruta)) {
        throw new RuntimeException("No encuentro la config de la app en $ruta");
    }
    $cfg = require $ruta;
    return $cfg['db'];
}

/** Para tests: inyecta una conexión ya armada (o null para volver a la de la config). */
function db_usar(?PDO $pdo): void {
    $GLOBALS['_db_pdo'] = $pdo;
}

/** Conexión PDO única; se crea la primera vez con la config. */
function db(): PDO {
    if (!($GLOBALS['_db_pdo'] ?? null) instanceof PDO) {
        $c = db_config();
        $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4";
        $GLOBALS['_db_pdo'] = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Todo en UTC: la app convierte a hora local sólo al mostrar.
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'",
        ]);
    }
    return $GLOBALS['_db_pdo'];
}

/** Ejecuta una consulta preparada y devuelve el statement. */
function q(string $sql, array $p = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st;
}

/** Primera fila o null. */
function q1(string $sql, array $p = []): ?array {
    $fila = q($sql, $p)->fetch();
    return $fila === false ? null : $fila;
}

/** Primera columna de la primera fila, o null si no hay filas. */
function qv(string $sql, array $p = []): mixed {
    $v = q($sql, $p)->fetchColumn();
    return $v === false ? null : $v;
}

/**
 * Ejecuta un script SQL sentencia por sentencia y tira PDOException ante cualquier falla.
 * (Un exec() multi-sentencia de PDO-mysql ignora en silencio los errores posteriores a la primera.)
 * Supone que cada sentencia termina en ';' al final de línea y que ningún literal lo contiene.
 */
function db_cargar_script(PDO $pdo, string $sql): void {
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);   // comentarios de línea completa
    foreach (preg_split('/;[ \t]*(?:\r?\n|$)/', $sql) as $sentencia) {
        $sentencia = trim($sentencia);
        if ($sentencia !== '') {
            $pdo->exec($sentencia);
        }
    }
}
