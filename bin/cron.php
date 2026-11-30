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

// Log propio: el cron de Hostinger tira la salida (>/dev/null 2>&1), así que todo error_log va a
// ~/tareas_logs/cron-<destino>-AAAA-MM.log (uno por mes, fuera del webroot, carpeta 0700). Se guardan 12 meses.
$logs = rtrim((string)(getenv('HOME') ?: dirname(__DIR__, 2)), '/\\');   // sin HOME: ~/tareas_bin/<destino>/ está dos niveles abajo
if ($logs !== '') {
    $logs .= '/tareas_logs';
    if (!is_dir($logs)) { @mkdir($logs, 0700, true); }
    @chmod($logs, 0700);
    $prefijo = 'cron-' . basename(__DIR__) . '-';
    $mes = new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires'));
    ini_set('log_errors', '1');
    ini_set('error_log', $logs . '/' . $prefijo . $mes->format('Y-m') . '.log');
    $viejo = $mes->modify('first day of this month')->modify('-12 months')->format('Y-m');
    foreach (glob($logs . '/' . $prefijo . '*.log') ?: [] as $f) {
        if (preg_match('/-(\d{4}-\d{2})\.log$/', $f, $m) && $m[1] < $viejo) { @unlink($f); }
    }
}

$app = null;
foreach ($argv as $i => $a) {
    if ($a === '--app') { $app = $argv[$i + 1] ?? null; }
}
$app = $app === null ? '' : rtrim($app, '/\\');
if ($app === '' || !is_file("$app/bootstrap.php") || !is_file("$app/cron.php")) {
    error_log('cron: --app inválido (' . $app . ')');
    fwrite(STDERR, "Uso: php cron.php --app <webroot>/app [--solo <tarea>] [--probar-correo <email>]\n");
    exit(2);
}

require "$app/bootstrap.php";
require "$app/cron.php";
exit(cron_main($argv));
