<?php
declare(strict_types=1);

// ============================================================
//  Acceso a MariaDB: db(), q(), q1(), qv() y carga de scripts SQL.
// ============================================================

/**
 * Ruta del archivo de config de la app. Orden:
 *  1. $TAREAS_CONFIG (lo usan los tests y los scripts de línea de comandos);
 *  2. en Hostinger (el código está bajo .../domains/...): <home>/tareas_config/<carpeta del sitio>.php,
 *     FUERA de public_html (mismo criterio que el CRM); no hay otro respaldo compartido;
 *  3. fuera de Hostinger: app/server-config/config.php (desarrollo local).
 */
function ruta_config(): string {
    $env = getenv('TAREAS_CONFIG');
    return $env ? $env : ruta_config_de(__DIR__);
}

/** Parte pura de ruta_config(): la config que corresponde al código ubicado en $dir (app/web/app). */
function ruta_config_de(string $dir): string {
    // En Hostinger (.../domains/...) manda la config de FUERA de public_html, una por carpeta del sitio
    // (así pruebas y producción no se pisan y nunca se cae a una config ajena).
    $codigo = str_replace(chr(92), '/', $dir);
    if (preg_match('#^(.*?)/domains/.+/public_html/(?:[^/]+/)*?([^/]+)/app$#', $codigo, $m)) {
        return $m[1] . '/tareas_config/' . $m[2] . '.php';   // si no existe, quien llama decide
    }
    return $dir . '/../../server-config/config.php';   // desarrollo local (puede no existir)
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
        $GLOBALS['_db_pdo'] = db_conectar(fn() => new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Todo en UTC: la app convierte a hora local sólo al mostrar.
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'",
        ]));
    }
    return $GLOBALS['_db_pdo'];
}

/**
 * Abre la conexión con $crear y, si el servidor la rechaza por un motivo pasajero, reintenta tras cada
 * espera de $esperasMs (más hasta un 50% de azar, para que los pedidos simultáneos no vuelvan juntos).
 * Hostinger corta las conexiones nuevas que pasan de 20 por segundo por cuenta con
 * «SQLSTATE[HY000] [2002] Operation not permitted»; 1040/1203 son «demasiadas conexiones».
 * Cualquier otro error (clave, base inexistente) sale en el acto. $dormir recibe milisegundos (tests).
 */
function db_conectar(callable $crear, array $esperasMs = [150, 400, 900], ?callable $dormir = null): PDO {
    $dormir ??= fn(int $ms) => usleep($ms * 1000);
    foreach ([...$esperasMs, null] as $espera) {
        try {
            return $crear();
        } catch (PDOException $e) {
            if ($espera === null || !preg_match('/\[(2002|1040|1203)\]/', $e->getMessage())) { throw $e; }
            $dormir($espera + random_int(0, intdiv($espera, 2)));
        }
    }
    throw new LogicException('inalcanzable');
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

/**
 * Corre $f dentro de una transacción (commit si termina, rollback si tira). Los ids se generan ANTES de llamar.
 * Lo que $f deje en cola con tras_commit() corre después del commit y se descarta si hay rollback.
 */
function en_transaccion(callable $f): mixed {
    $GLOBALS['_tras_commit'] = [];
    db()->beginTransaction();
    try {
        $r = $f();
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) { db()->rollBack(); }
        $GLOBALS['_tras_commit'] = [];
        throw $e;
    }
    $pendientes = $GLOBALS['_tras_commit'];
    $GLOBALS['_tras_commit'] = [];
    foreach ($pendientes as $pendiente) {
        try { $pendiente(); } catch (Throwable $e) { error_log('tras_commit: ' . $e->getMessage()); }   // la escritura ya se hizo
    }
    return $r;
}

/**
 * Efectos que no se pueden deshacer (borrar archivos del disco): dentro de una transacción esperan al commit;
 * si se revierte, no corren. Fuera de una transacción corren en el momento.
 */
function tras_commit(callable $f): void {
    if (db()->inTransaction()) { $GLOBALS['_tras_commit'][] = $f; }
    else { $f(); }
}
