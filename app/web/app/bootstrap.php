<?php
declare(strict_types=1);

// ============================================================
//  Arranque común: carga los módulos y la config.
//  La config sale de $TAREAS_CONFIG o de app/server-config/config.php; si no
//  existe (p. ej. en los tests) se trabaja con un array vacío.
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ids.php';
require_once __DIR__ . '/respuesta.php';
require_once __DIR__ . '/router.php';
require_once __DIR__ . '/presentar.php';
require_once __DIR__ . '/auth_api.php';
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/oidc.php';

/** Config de la app (cacheada). Sin archivo devuelve []. */
function config_app(): array {
    static $cfg = null;
    if (isset($GLOBALS['_config_app'])) { return $GLOBALS['_config_app']; }   // inyectada por los tests
    if ($cfg === null) {
        $ruta = getenv('TAREAS_CONFIG') ?: __DIR__ . '/../../server-config/config.php';
        $cfg = is_file($ruta) ? (require $ruta) : [];
    }
    return $cfg;
}
