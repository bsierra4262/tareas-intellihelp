<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  /swagger.json y /api/docs: documento OpenAPI generado desde la tabla de rutas.
// ============================================================

$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba'];

/** GET sin credenciales (los dos documentos son públicos). */
function docs_llamar(string $path): RespuestaApi {
    $_SERVER = ['REMOTE_ADDR' => '8.8.8.8', 'REQUEST_URI' => $path, 'REQUEST_METHOD' => 'GET'];
    $_GET = []; $_COOKIE = [];
    $GLOBALS['_cuerpo_request'] = null;
    rutas_limpiar();
    require __DIR__ . '/../app/web/app/rutas.php';
    try { despachar('GET', $path); } catch (RespuestaApi $r) { return $r; }
    throw new RuntimeException("Sin respuesta: GET $path");
}

/** Mismo pasaje de patrón que el generador, escrito aparte para no probar el código con sí mismo. */
function docs_path_esperado(string $patron): string {
    $p = str_replace('[:]', '@@', $patron);
    $p = preg_replace('/::([A-Za-z_]\w*)/', ':{$1}', $p);
    $p = preg_replace('/:([A-Za-z_]\w*)/', '{$1}', $p);
    return str_replace('@@', ':', $p);
}

// ---- test_docs_publico ----
$r = docs_llamar('/swagger.json');
igual(200, $r->status, 'test_docs_publico: /swagger.json 200 sin credenciales');
$doc = $r->cuerpo;
igual('3.0.3', $doc['openapi'] ?? null, 'test_docs_publico: OpenAPI 3.0.3');
igual('https://tareas.test', $doc['servers'][0]['url'] ?? null, 'test_docs_publico: servers = base_url');
$r2 = docs_llamar('/api/docs');
igual(200, $r2->status, 'test_docs_publico: /api/docs 200 sin credenciales');

// ---- test_docs_iguales ----
igual($doc, $r2->cuerpo, 'test_docs_iguales: /swagger.json y /api/docs idénticos');

// ---- test_docs_cubre_todas / test_docs_summary_no_vacio ----
$faltan = []; $sinResumen = []; $sinSeguridad = []; $total = 0;
foreach ($GLOBALS['_rutas'] as [$metodo, , , $patron]) {
    if (!str_starts_with($patron, '/api/') || docs_oculta($patron)) { continue; }
    $total++;
    $op = $doc['paths'][docs_path_esperado($patron)][strtolower($metodo)] ?? null;
    if ($op === null) { $faltan[] = "$metodo $patron"; continue; }
    if (trim((string)($op['summary'] ?? '')) === '') { $sinResumen[] = "$metodo $patron"; }
    $publica = in_array("$metodo $patron", RUTAS_PUBLICAS, true);
    if ($publica === isset($op['security'])) { $sinSeguridad[] = "$metodo $patron"; }
    foreach (['200', '400', '401', '403', '404', '409', '422'] as $c) {
        if (!isset($op['responses'][$c])) { $faltan[] = "$metodo $patron respuesta $c"; }
    }
}
ok($total > 100, "test_docs_cubre_todas: se revisaron $total rutas /api/*");
igual([], $faltan, 'test_docs_cubre_todas: toda ruta /api/* tiene operación y respuestas');
igual([], $sinResumen, 'test_docs_summary_no_vacio');
igual([], $sinSeguridad, 'test_docs_seguridad: security salvo en las públicas');

$op = $doc['paths']['/api/cards/{cardId}/card-memberships/userId:{userId}']['delete'] ?? null;
ok($op !== null, 'test_docs_param_planka: existe .../card-memberships/userId:{userId}');
igual(['cardId', 'userId'], array_column($op['parameters'] ?? [], 'name'), 'test_docs_param_planka: parámetros de ruta');
igual('path', $op['parameters'][0]['in'] ?? null, 'test_docs_param_planka: in=path');
igual(['apiKey' => [], 'bearer' => []], array_merge(...($op['security'] ?? [[]])), 'test_docs_param_planka: security apiKey y bearer');
igual(['cards'], $op['tags'] ?? null, 'test_docs_param_planka: tag = recurso');
ok(isset($doc['paths']['/api/cards/{cardId}/custom-field-values/customFieldGroupId:{customFieldGroupId}:customFieldId:{customFieldId}']),
   'test_docs_param_planka: valores de campos con dos parámetros');
ok(isset($doc['components']['schemas']['Error']['properties']['code'], $doc['components']['schemas']['Error']['properties']['message']),
   'test_docs_error_schema: Error {code, message}');

// ---- operationId único y sin nombres internos; rutas ocultas ----
$ids = [];
foreach ($doc['paths'] as $ops) { foreach ($ops as $o) { $ids[] = $o['operationId'] ?? ''; } }
igual(count($ids), count(array_unique($ids)), 'test_docs_operation_id: todos distintos');
igual([], array_values(array_filter($ids, fn($i) => $i === '' || str_contains($i, 'api_'))), 'test_docs_operation_id: sin nombres de handler');
igual('delete_cards_cardId_card-memberships_userId_userId', $doc['paths']['/api/cards/{cardId}/card-memberships/userId:{userId}']['delete']['operationId'] ?? null, 'test_docs_operation_id: forma método_path');
$ocultas = array_filter(array_keys($doc['paths']), fn($p) => str_starts_with($p, '/api/_internal') || str_starts_with($p, '/api/x/')
    || $p === '/api/access-tokens/debug-oidc');
igual([], array_values($ocultas), 'test_docs_ocultas: _internal, /api/x/* y debug-oidc no aparecen');
ok(in_array('GET /api/x/boards/:id', array_map(fn($r) => "$r[0] $r[3]", $GLOBALS['_rutas']), true),
   'test_docs_ocultas: /api/x/* sigue registrada (sólo no se publica)');
