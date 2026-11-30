<?php
declare(strict_types=1);

require_once __DIR__ . '/respuesta.php';

// ============================================================
//  Router con los patrones de Planka (config/routes.js).
//  Dentro de un segmento:
//    :nombre   parámetro (captura todo menos '/' y ':')
//    [:]       dos puntos literal (en Planka se escribe así para separar parámetros)
//    ::nombre  un ':' literal seguido del parámetro (así escribe Planka 'userId:' + valor)
//    otro texto: literal; un ':' que no precede a un identificador también es literal.
//  Ej.: '/api/cards/:cardId/card-memberships/userId::userId'
//       -> 'userId:' literal + parámetro userId (acepta /userId:7).
//       '.../customFieldGroupId::customFieldGroupId[:]customFieldId::customFieldId' anda igual.
//  El handler recibe el array de parámetros (strings) y termina con json()/error_api().
// ============================================================

/** Registra una ruta. $metodo en mayúsculas ('GET', 'POST', ...). */
function ruta(string $metodo, string $patron, callable $h): void {
    $GLOBALS['_rutas'][] = [strtoupper($metodo), router_compilar($patron), $h, $patron];   // el patrón queda para los tests
}

/** Para tests: borra las rutas registradas. */
function rutas_limpiar(): void {
    $GLOBALS['_rutas'] = [];
}

/** Convierte un patrón de Planka en [regex, nombres de parámetros]. */
function router_compilar(string $patron): array {
    $nombres = [];
    $segmentos = [];
    foreach (explode('/', trim($patron, '/')) as $seg) {
        $re = '';
        $n = strlen($seg);
        for ($i = 0; $i < $n; ) {
            if (substr($seg, $i, 3) === '[:]') {
                $re .= ':'; $i += 3;
            } elseif (substr($seg, $i, 2) === '::' && $i + 2 < $n && preg_match('/[A-Za-z_]/', $seg[$i + 2])) {
                // '::nombre' = un ':' literal pegado al parámetro (así lo escribe Planka)
                $re .= ':'; $i++;
            } elseif ($seg[$i] === ':' && $i + 1 < $n && preg_match('/[A-Za-z_]/', $seg[$i + 1])) {
                preg_match('/[A-Za-z0-9_]+/', $seg, $m, 0, $i + 1);
                $nombres[] = $m[0];
                $re .= '([^/:]+)';
                $i += 1 + strlen($m[0]);
            } else {
                $re .= preg_quote($seg[$i], '#'); $i++;
            }
        }
        $segmentos[] = $re;
    }
    return ['#^/' . implode('/', $segmentos) . '$#D', $nombres];
}

/** Busca la ruta que calza y llama a su handler; si no hay, E_NOT_FOUND (404). */
function despachar(string $metodo, string $path): void {
    // Sin parse_url: tomaría 'userId:7' como puerto. Se corta a mano en '?' y '#'.
    $path = preg_split('/[?#]/', $path, 2)[0];
    $path = '/' . trim($path, '/');
    foreach ($GLOBALS['_rutas'] ?? [] as [$m, [$re, $nombres], $h]) {
        if ($m !== strtoupper($metodo) || !preg_match($re, $path, $mm)) { continue; }
        $params = [];
        foreach ($nombres as $i => $nom) { $params[$nom] = rawurldecode($mm[$i + 1]); }
        $h($params);
        return;
    }
    error_api(404, 'E_NOT_FOUND', 'Not found');
}
