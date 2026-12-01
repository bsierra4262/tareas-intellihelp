<?php
declare(strict_types=1);

// ============================================================
//  Genera un par de claves VAPID (P-256) para las notificaciones push del navegador y lo imprime.
//
//  Uso:  php bin/generar_vapid.php
//
//  No escribe nada en disco: las dos líneas se copian a la config del servidor (~/tareas_config/<carpeta>.php)
//  y al repo privado -claves. NUNCA a este repo. Cambiar el par invalida las suscripciones ya hechas (cada
//  navegador tiene que volver a activar push).
// ============================================================

require_once __DIR__ . '/../app/web/app/x/webpush.php';

if (PHP_SAPI !== 'cli') { exit(1); }

try {
    $par = webpush_generar_par();
} catch (Throwable $e) {
    fwrite(STDERR, 'No se pudo generar el par: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "// Notificaciones push (VAPID). Sólo en la config del servidor y en el repo -claves.\n";
echo "'vapid_publica' => '" . $par['publica'] . "',\n";
echo "'vapid_privada' => '" . $par['privada'] . "',\n";
exit(0);
