<?php
declare(strict_types=1);

// ============================================================
//  Manejo de errores PHP para el front controller.
//  Un warning o notice jamás debe imprimirse (rompería el JSON que parsea ITHOS y
//  filtraría rutas del servidor): se apaga display_errors, se manda al log y se
//  convierte en excepción, que index.php atrapa como un 500 JSON limpio.
// ============================================================

/** Niveles que solo van al log: no son bugs del request (p. ej. deprecations de PHP 8.x). */
const ERRORES_SOLO_LOG = E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE;

/** Apaga la salida de errores, activa el log y vuelve ErrorException todo warning/notice. */
function instalar_manejo_errores(): void {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    set_error_handler(function (int $nivel, string $msg, string $archivo, int $linea): bool {
        if (!(error_reporting() & $nivel)) { return false; }   // respeta el operador @ y error_reporting
        if ($nivel & ERRORES_SOLO_LOG) {
            error_log("PHP $msg en $archivo:$linea");
            return true;
        }
        throw new ErrorException($msg, 0, $nivel, $archivo, $linea);
    });
}

/**
 * Si el script muere por un error fatal (redeclarar una función, parse error fuera de un
 * require atrapable, etc.) y todavía no salió nada, responde el 500 JSON de siempre.
 * No depende de ningún otro archivo: se registra antes de cargar el resto.
 */
function instalar_apagado_json(): void {
    register_shutdown_function(function (): void {
        $e = error_get_last();
        if ($e === null || !($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) { return; }
        if (headers_sent()) { return; }
        error_log("PHP fatal {$e['message']} en {$e['file']}:{$e['line']}");
        responder_500_crudo();
    });
}

/** Cabeceras del 500 crudo (pura): JSON, sin caché y sin sniffing, las mismas que el 500 de emitir_respuesta. */
function cabeceras_500_crudo(): array {
    return ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "frame-ancestors 'none'", 'Referrer-Policy' => 'same-origin'];
}

/** 500 JSON escrito a mano, sin depender de ningún otro archivo (fatales y bootstrap que no cargó). */
function responder_500_crudo(): void {
    http_response_code(500);
    foreach (cabeceras_500_crudo() as $k => $v) { header("$k: $v"); }
    echo '{"code":"E_INTERNAL","message":"Internal server error"}';
}
