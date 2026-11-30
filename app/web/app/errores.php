<?php
declare(strict_types=1);

// ============================================================
//  Manejo de errores PHP para el front controller.
//  Un warning o notice jamás debe imprimirse (rompería el JSON que parsea ITHOS y
//  filtraría rutas del servidor): se apaga display_errors, se manda al log y se
//  convierte en excepción, que index.php atrapa como un 500 JSON limpio.
// ============================================================

/** Apaga la salida de errores, activa el log y vuelve ErrorException todo warning/notice. */
function instalar_manejo_errores(): void {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    set_error_handler(function (int $nivel, string $msg, string $archivo, int $linea): bool {
        if (!(error_reporting() & $nivel)) { return false; }   // respeta el operador @ y error_reporting
        throw new ErrorException($msg, 0, $nivel, $archivo, $linea);
    });
}
