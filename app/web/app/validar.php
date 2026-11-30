<?php
declare(strict_types=1);

require_once __DIR__ . '/respuesta.php';

// ============================================================
//  Validación de ids de ruta, como el idInput de Planka:
//  texto ^[1-9][0-9]*$ y no mayor que 9223372036854775807.
//  Si no cumple, Sails responde 400 E_MISSING_OR_INVALID_PARAMS (no 404).
// ============================================================

const ID_MAXIMO = '9223372036854775807';

/** ¿Es un id válido de Planka? */
function id_valido(string $id): bool {
    return preg_match('/^[1-9][0-9]*$/', $id) === 1
        && (strlen($id) < strlen(ID_MAXIMO) || (strlen($id) === strlen(ID_MAXIMO) && $id <= ID_MAXIMO));
}

/** Corta con el 400 de Sails si el parámetro de ruta no es un id válido; si lo es, lo devuelve. */
function exigir_id(string $nombre, string $valor): string {
    if (!id_valido($valor)) {
        $metodo = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string)preg_split('/[?#]/', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
        json(400, [
            'code' => 'E_MISSING_OR_INVALID_PARAMS',
            'problems' => ["Invalid \"$nombre\": Value did not match the configured regex."],
            'message' => "The server could not fulfill this request (`$metodo $uri`) due to 1 missing or invalid parameter.",
        ]);
    }
    return $valor;
}

/** Como exigir_id, pero también acepta 'me' (el usuario que llama), igual que GET /api/users/:id. */
function exigir_id_o_me(string $nombre, string $valor): string {
    return $valor === 'me' ? $valor : exigir_id($nombre, $valor);
}

// ============================================================
//  Entrada de las rutas de escritura: cuerpo JSON + parámetros de ruta, validados como los
//  `inputs` de Sails. Cualquier problema corta con el 400 E_MISSING_OR_INVALID_PARAMS de Sails.
// ============================================================

/** Cuerpo del request como array ([] si no hay). Los tests lo pisan con $GLOBALS['_cuerpo_request']. */
function cuerpo_request(): array {
    if (is_array($GLOBALS['_cuerpo_request'] ?? null)) { return $GLOBALS['_cuerpo_request']; }
    return cuerpo_de((string)file_get_contents('php://input'), $_POST);
}

/**
 * Parte pura de cuerpo_request(): primero el cuerpo crudo si es un objeto JSON (un cliente que manda JSON con
 * Content-Type de formulario no se rompe); si no, $post (formularios; en multipart/form-data el input llega vacío).
 */
function cuerpo_de(string $crudo, array $post): array {
    $d = $crudo === '' ? null : json_decode($crudo, true);
    if (is_array($d) && ($d === [] ? str_starts_with(ltrim($crudo), '{') : !array_is_list($d))) { return $d; }
    return $post;
}

/** 400 de Sails con la lista de problemas. */
function parametros_invalidos(array $problemas): never {
    $metodo = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $uri = (string)preg_split('/[?#]/', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
    $n = count($problemas);
    json(400, [
        'code' => 'E_MISSING_OR_INVALID_PARAMS',
        'problems' => $problemas,
        'message' => "The server could not fulfill this request (`$metodo $uri`) due to $n missing or invalid " . ($n === 1 ? 'parameter.' : 'parameters.'),
    ]);
}

/** ¿Es una fecha ISO 8601 estricta (como moment con ISO_8601 strict)? */
function es_fecha_iso(mixed $v): bool {
    return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}(:?\d{2})?)?)?$/', $v) === 1
        && date_create($v) !== false;
}

/** ISO 8601 -> 'Y-m-d H:i:s.v' en UTC (lo que guarda la base). Sin zona se toma como UTC. */
function fecha_a_db(string $iso): string {
    return (new DateTimeImmutable($iso, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
}

/**
 * Lee y valida la entrada. $ruta = parámetros de ruta; $reglas = campo => regla:
 *   tipo: 'id' | 'string' | 'number' | 'boolean' | 'fecha' | 'json'   (default string)
 *   requerido, nulo (acepta null), max (largo), noVacio, min (número), en (valores válidos), custom (callable)
 * Devuelve sólo los campos presentes. Un campo que no está en $reglas se ignora (Sails también).
 */
function leer_entrada(array $ruta, array $reglas): array {
    $cuerpo = cuerpo_request();
    $entrada = [];
    $problemas = [];
    foreach ($reglas as $campo => $r) {
        $tipo = $r['tipo'] ?? 'string';
        $enRuta = array_key_exists($campo, $ruta);
        $hay = $enRuta || array_key_exists($campo, $cuerpo);
        if (!$hay) {
            if (!empty($r['requerido'])) { $problemas[] = "\"$campo\" is required, but it was not defined."; }
            continue;
        }
        $v = $enRuta ? $ruta[$campo] : $cuerpo[$campo];
        if ($v === null) {
            if (!empty($r['nulo'])) { $entrada[$campo] = null; }
            else { $problemas[] = "Invalid \"$campo\": Value was null, but this parameter does not allow null."; }
            continue;
        }
        $malo = null;
        switch ($tipo) {
            case 'id':
                if (is_int($v)) { $v = (string)$v; }
                if (!is_string($v) || !id_valido($v)) { $malo = 'Value did not match the configured regex.'; }
                break;
            case 'string':
                if (!is_string($v)) { $malo = 'Value was not a string.'; }
                elseif (isset($r['max']) && mb_strlen($v) > $r['max']) { $malo = "Value was longer than {$r['max']} characters."; }
                elseif (!empty($r['noVacio']) && $v === '') { $malo = 'Value was an empty string.'; }
                elseif (isset($r['en']) && !in_array($v, $r['en'], true)) { $malo = 'Value was not in the configured whitelist (' . implode(', ', $r['en']) . ').'; }
                break;
            case 'number':
                if (is_string($v) && is_numeric($v)) { $v = $v + 0; }
                if (!is_int($v) && !is_float($v)) { $malo = 'Value was not a number.'; }
                elseif (isset($r['min']) && $v < $r['min']) { $malo = "Value was less than {$r['min']}."; }
                break;
            case 'boolean':
                if (!is_bool($v)) { $malo = 'Value was not a boolean.'; }
                break;
            case 'fecha':
                if (!es_fecha_iso($v)) { $malo = 'Value failed custom validation because it is not a valid ISO 8601 date.'; }
                break;
            case 'json':
                break;
        }
        if ($malo === null && isset($r['custom']) && !$r['custom']($v)) { $malo = 'Value failed custom validation.'; }
        if ($malo !== null) { $problemas[] = "Invalid \"$campo\": $malo"; continue; }
        $entrada[$campo] = $v;
    }
    if ($problemas !== []) { parametros_invalidos($problemas); }
    return $entrada;
}

/** Cronómetro válido de Planka: {startedAt: ISO|null, total: número >= 0} y nada más. */
function es_stopwatch(mixed $v): bool {
    return is_array($v) && !array_is_list($v) && count($v) === 2
        && array_key_exists('startedAt', $v) && ($v['startedAt'] === null || es_fecha_iso($v['startedAt']))
        && array_key_exists('total', $v) && (is_int($v['total']) || is_float($v['total'])) && $v['total'] >= 0;
}
