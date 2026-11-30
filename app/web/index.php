<?php
declare(strict_types=1);

// ============================================================
//  Front controller: todo request que no es un archivo real llega acá (.htaccess).
//  Atrapa las RespuestaApi que tiran json()/error_api() y las emite.
//  Las rutas se registran desde app/web/app/rutas.php (se arma en tareas siguientes).
// ============================================================

// Antes que nada: ni un warning puede imprimirse antes del JSON (ver errores.php).
require __DIR__ . '/app/errores.php';
instalar_manejo_errores();
instalar_apagado_json();   // fatales (no atrapables) también responden JSON

try {
    require __DIR__ . '/app/bootstrap.php';

    $rutas = __DIR__ . '/app/rutas.php';
    if (is_file($rutas)) { require $rutas; }

    despachar($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
    error_api(500, 'E_INTERNAL', 'El handler no respondió');
} catch (RespuestaApi $r) {
    emitir_respuesta($r);
} catch (RespuestaWeb $r) {
    emitir_web($r);
} catch (RespuestaArchivo $r) {
    emitir_archivo($r);
} catch (Throwable $e) {
    error_log((string)$e);   // el detalle va al log, nunca al cliente
    if (class_exists('RespuestaApi', false)) {
        emitir_respuesta(new RespuestaApi(500, ['code' => 'E_INTERNAL', 'message' => 'Internal server error']));
    } else {
        // El bootstrap ni cargó: se responde a mano (con no-store y nosniff, igual que el apagado de errores.php).
        responder_500_crudo();
    }
}

// Ya emitida la respuesta: las reglas de automatización que dispararon los eventos de este request (Plan 3, Task 24).
// Nada de lo que pase acá llega al cliente ni puede cambiar la respuesta (ruling P24).
try { if (function_exists('x_procesar_al_terminar')) { x_procesar_al_terminar(); } } catch (Throwable $e) { error_log('automatizacion: ' . $e->getMessage()); }
