<?php
declare(strict_types=1);

// ============================================================
//  Genera app/web/app/presentar_meta.php a partir de app/db/schema.sql:
//  por tabla, qué columnas son id (texto), booleanas, fecha, JSON, enteras o decimales.
//  Uso: php bin/generar_meta_presentar.php   (volver a correrlo si cambia el esquema;
//  test/presentar_test.php avisa si quedó desactualizado).
// ============================================================

require_once __DIR__ . '/../app/web/app/presentar.php';

$meta = presentar_meta_desde_esquema((string)file_get_contents(__DIR__ . '/../app/db/schema.sql'));
$php = "<?php\n// GENERADO por bin/generar_meta_presentar.php desde app/db/schema.sql. No editar a mano.\nreturn "
    . var_export($meta, true) . ";\n";
file_put_contents(__DIR__ . '/../app/web/app/presentar_meta.php', $php);
echo "presentar_meta.php generado (" . count($meta) . " tablas)\n";
