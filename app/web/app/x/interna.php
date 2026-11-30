<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../respuesta.php';
require_once __DIR__ . '/../router.php';

// ============================================================
//  Llamada interna a la API (automatizaciones, correo a tablero, invitaciones): corre la misma ruta que un
//  request HTTP, como $usuario, así hereda permisos, actividad, notificaciones, webhooks y /changes.
// ============================================================

/** Globals de request que api_interna() pisa y después deja como estaban. */
const X_INTERNA_GLOBALS = ['_cuerpo_request', '_archivos_request', '_usuario_forzado'];

/**
 * Llama a $metodo $path como $usuario (fila de user_account) y devuelve la RespuestaApi (cualquier status).
 * $cuerpo = el JSON del request (null = sin cuerpo); $archivos = forma de $_FILES (adjuntos del correo).
 * Guarda y restaura $_SERVER, $_GET y los globals de request, también si el handler tira; el usuario forzado
 * nunca queda puesto para el código que sigue en el mismo proceso (cron).
 * No se puede llamar dentro de una transacción (en_transaccion no anida): LogicException.
 * En el cron no está cargada la tabla de rutas: se carga acá (require, no _once: fx_llamar la limpia y re-requiere).
 */
function api_interna(string $metodo, string $path, ?array $cuerpo, array $usuario, ?array $archivos = null): RespuestaApi {
    if (db()->inTransaction()) {
        throw new LogicException("api_interna($metodo $path): no se puede llamar dentro de una transacción");
    }
    if (empty($GLOBALS['_rutas'])) { require __DIR__ . '/../rutas.php'; }

    $server = $_SERVER;
    $get = $_GET;
    $previos = [];
    foreach (X_INTERNA_GLOBALS as $g) {
        if (array_key_exists($g, $GLOBALS)) { $previos[$g] = $GLOBALS[$g]; }
    }
    try {
        $metodo = strtoupper($metodo);
        // Sin credenciales del request de afuera: el usuario es el forzado.
        $_SERVER = ['REMOTE_ADDR' => (string)($server['REMOTE_ADDR'] ?? '127.0.0.1'), 'REQUEST_METHOD' => $metodo, 'REQUEST_URI' => $path];
        if (isset($server['HTTPS'])) { $_SERVER['HTTPS'] = $server['HTTPS']; }
        $_GET = [];
        $consulta = explode('?', $path, 2)[1] ?? '';
        if ($consulta !== '') { parse_str(explode('#', $consulta, 2)[0], $_GET); }
        // [] y no null: con null, cuerpo_request() y recibir_subida() leerían el cuerpo y los archivos del request real.
        $GLOBALS['_cuerpo_request'] = $cuerpo ?? [];
        $GLOBALS['_archivos_request'] = $archivos ?? [];
        $GLOBALS['_usuario_forzado'] = $usuario;
        try {
            despachar($metodo, $path);
        } catch (RespuestaApi $r) {
            return $r;
        }
        throw new LogicException("api_interna($metodo $path): el handler no respondió");
    } finally {
        $_SERVER = $server;
        $_GET = $get;
        foreach (X_INTERNA_GLOBALS as $g) {
            if (array_key_exists($g, $previos)) { $GLOBALS[$g] = $previos[$g]; }
            else { unset($GLOBALS[$g]); }
        }
    }
}
