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
