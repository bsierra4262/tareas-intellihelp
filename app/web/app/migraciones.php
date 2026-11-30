<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

// ============================================================
//  Migraciones de esquema: app/db/migraciones/NNN_<nombre>.sql, encima de schema.sql.
//  Cada una se aplica una sola vez, en orden de número, y queda anotada en esquema_version
//  (la tabla la crea la migración 001).
// ============================================================

/** Carpeta de las migraciones (en el repo y en el servidor: app/db/migraciones). */
function carpeta_migraciones(): string {
    return __DIR__ . '/../../db/migraciones';
}

/** Versiones ya aplicadas en la base de $pdo ([] si todavía no existe esquema_version). */
function migraciones_aplicadas(PDO $pdo): array {
    $hay = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'esquema_version'")->fetchColumn();
    if ((int)$hay === 0) { return []; }
    return array_map('intval', $pdo->query('SELECT version FROM esquema_version')->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Aplica en orden las migraciones que faltan y devuelve sus versiones (por ejemplo [1], o [] si
 * no faltaba ninguna). Ante una falla tira la PDOException y no anota esa versión.
 */
function aplicar_migraciones(PDO $pdo): array {
    $aplicadas = array_flip(migraciones_aplicadas($pdo));
    $archivos = [];
    foreach (glob(carpeta_migraciones() . '/*.sql') ?: [] as $f) {
        if (preg_match('/^(\d{3})_[\w-]+\.sql$/', basename($f), $m)) { $archivos[(int)$m[1]] = $f; }
    }
    ksort($archivos);

    $nuevas = [];
    foreach ($archivos as $version => $f) {
        if (isset($aplicadas[$version])) { continue; }
        db_cargar_script($pdo, (string)file_get_contents($f));
        $pdo->prepare('INSERT INTO esquema_version (version, aplicada) VALUES (?, UTC_TIMESTAMP(3))')->execute([$version]);
        $nuevas[] = $version;
    }
    return $nuevas;
}
