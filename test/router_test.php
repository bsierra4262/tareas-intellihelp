<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';

/** Despacha y devuelve la RespuestaApi que salió (o null si el handler no respondió). */
function despachar_capturando(string $m, string $p): ?RespuestaApi {
    try { despachar($m, $p); } catch (RespuestaApi $r) { return $r; }
    return null;
}

// Parámetro con dos puntos literal (card-memberships/userId::userId)
rutas_limpiar();
$visto = null;
ruta('DELETE', '/api/cards/:cardId/card-memberships/userId::userId', function (array $p) use (&$visto) {
    $visto = $p; json(200, ['ok' => true]);
});
$r = despachar_capturando('DELETE', '/api/cards/5/card-memberships/userId:7');
igual(['cardId' => '5', 'userId' => '7'], $visto, 'router: parámetros con userId::userId');
igual(200, $r?->status, 'router: el handler responde con json()');

// Segunda forma de Planka con [:] (custom-field-values)
rutas_limpiar();
ruta('PATCH', '/api/cards/:cardId/custom-field-values/customFieldGroupId::customFieldGroupId[:]customFieldId::customFieldId',
    function (array $p) use (&$visto) { $visto = $p; json(200, []); });
despachar_capturando('PATCH', '/api/cards/1/custom-field-values/customFieldGroupId:2:customFieldId:3');
igual(['cardId' => '1', 'customFieldGroupId' => '2', 'customFieldId' => '3'], $visto, 'router: patrón con [:]');

// 404 estilo Planka
$r = despachar_capturando('GET', '/api/no-existe');
igual(404, $r?->status, 'router: ruta desconocida da 404');
igual(['code' => 'E_NOT_FOUND', 'message' => 'Not found'], $r?->cuerpo, 'router: cuerpo E_NOT_FOUND');

// Método distinto, query string y barra final
$r = despachar_capturando('GET', '/api/cards/5/card-memberships/userId:7');
igual('E_NOT_FOUND', $r?->cuerpo['code'], 'router: método distinto no calza');
rutas_limpiar();
ruta('GET', '/api/projects', fn(array $p) => json(200, ['items' => []]));
igual(200, despachar_capturando('GET', '/api/projects/?a=1')?->status, 'router: ignora query y barra final');

// error_api y json no hacen exit
try { error_api(409, 'E_CONFLICT', 'User already card member'); }
catch (RespuestaApi $e) {
    igual([409, ['code' => 'E_CONFLICT', 'message' => 'User already card member']], [$e->status, $e->cuerpo], 'error_api: forma de Planka');
}
