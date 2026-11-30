<?php
declare(strict_types=1);

// ============================================================
//  Cron de tareas-intellihelp. Se corre cada minuto:
//    php ~/tareas_bin/<destino>/cron.php --app <webroot>/app [--solo <tarea>] [--probar-correo <email>]
//  --app es la carpeta app/ del sitio desplegado: de ahí salen el código y, por ruta_config_de(), la config.
//  --solo: correo, webhooks, avisos, recordatorios, purgas o backup (corre esa tarea aunque no le toque).
//  --probar-correo: manda un correo de prueba ("correo apagado" si falta la clave de aplicación).
//  La lógica está en app/web/app/cron.php (cron_main); este archivo solo la carga.
// ============================================================

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$app = null;
foreach ($argv as $i => $a) {
    if ($a === '--app') { $app = $argv[$i + 1] ?? null; }
}
$app = $app === null ? '' : rtrim($app, '/\\');
if ($app === '' || !is_file("$app/bootstrap.php") || !is_file("$app/cron.php")) {
    fwrite(STDERR, "Uso: php cron.php --app <webroot>/app [--solo <tarea>] [--probar-correo <email>]\n");
    exit(2);
}

require "$app/bootstrap.php";
require "$app/cron.php";
exit(cron_main($argv));
