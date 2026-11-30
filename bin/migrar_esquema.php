<?php
declare(strict_types=1);

// ============================================================
//  Aplica las migraciones de esquema que falten (app/db/migraciones/NNN_*.sql).
//
//  Uso:  php bin/migrar_esquema.php
//
//  Conecta con la config de la app (db(): $TAREAS_CONFIG o la config del sitio).
//  Código de salida 0 si terminó bien (aunque no hubiera nada que aplicar), 1 si falló.
// ============================================================

require_once __DIR__ . '/../app/web/app/db.php';
require_once __DIR__ . '/../app/web/app/migraciones.php';

if (PHP_SAPI !== 'cli') { exit(1); }

try {
    $aplicadas = aplicar_migraciones(db());
} catch (Throwable $e) {
    fwrite(STDERR, 'Falló la migración de esquema: ' . $e->getMessage() . "\n");
    exit(1);
}
echo $aplicadas === [] ? "Esquema al día: no había migraciones pendientes.\n"
    : 'Migraciones aplicadas: ' . implode(', ', $aplicadas) . "\n";
exit(0);
