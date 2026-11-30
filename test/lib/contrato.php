<?php
declare(strict_types=1);

// ============================================================
//  Comparador de FORMA contra las respuestas grabadas de Planka.
//  No mira valores: sólo claves (faltantes/sobrantes) y tipos.
//  Reglas:
//   - Un valor grabado que es un marcador (<id:...>, <fecha>, <token>) acepta cualquier string.
//   - null de un lado acepta cualquier cosa del otro (el campo es anulable; la grabación
//     sólo vio un caso).
//   - int y float cuentan como "número" (en JSON son lo mismo).
//   - Listas: se compara el primer elemento de cada lado; si alguna está vacía no hay nada
//     que comparar (la grabación no muestra cómo es un elemento).
//   - [] vacío vale como lista u objeto vacío (PHP no los distingue).
// ============================================================

/** Diferencias de forma entre dos estructuras ya decodificadas. [] = sin diferencias. */
function comparar_forma(mixed $grabado, mixed $nuevo, string $ruta = '$'): array {
    if ($grabado === null || $nuevo === null) { return []; }
    if (is_string($grabado) && preg_match('/^<[^<>]+>$/', $grabado) === 1) {
        return is_string($nuevo) ? [] : ["$ruta: se esperaba un string (marcador $grabado) y llegó " . tipo_forma($nuevo)];
    }
    $tg = tipo_forma($grabado);
    $tn = tipo_forma($nuevo);
    $vacioG = is_array($grabado) && $grabado === [];
    $vacioN = is_array($nuevo) && $nuevo === [];
    if ($tg !== $tn && !(($vacioG || $vacioN) && in_array($tg, ['lista', 'objeto'], true) && in_array($tn, ['lista', 'objeto'], true))) {
        return ["$ruta: tipo $tg en Planka y $tn en lo nuevo"];
    }
    if ($tg === 'lista') {
        if ($grabado === [] || $nuevo === []) { return []; }
        return comparar_forma($grabado[0], $nuevo[0], $ruta . '[0]');
    }
    if ($tg !== 'objeto') { return []; }
    $dif = [];
    foreach ($grabado as $k => $v) {
        if (!array_key_exists($k, $nuevo)) { $dif[] = "$ruta.$k: falta (Planka la devuelve)"; continue; }
        array_push($dif, ...comparar_forma($v, $nuevo[$k], "$ruta.$k"));
    }
    foreach (array_keys($nuevo) as $k) {
        if (!array_key_exists($k, $grabado)) { $dif[] = "$ruta.$k: sobra (Planka no la devuelve)"; }
    }
    return $dif;
}

/** Nombre de tipo JSON de un valor decodificado. */
function tipo_forma(mixed $v): string {
    if (is_array($v)) { return array_is_list($v) ? 'lista' : 'objeto'; }
    if (is_int($v) || is_float($v)) { return 'número'; }
    if (is_bool($v)) { return 'booleano'; }
    if (is_string($v)) { return 'string'; }
    return 'null';
}

/**
 * Compara la respuesta nueva con el campo "response" de una grabación.
 * $archivoGrabado: ruta a un .json grabado o el paso ('01', '04'). Si la grabación no está
 * (carpeta gitignored, p. ej. en el servidor) avisa [SALTEADA] y devuelve [] como el resto del harness.
 */
function comparar_contrato(string $archivoGrabado, array $respuestaNueva): array {
    $g = is_file($archivoGrabado) ? json_decode((string)file_get_contents($archivoGrabado), true) : contrato($archivoGrabado);
    if ($g === null) { return []; }
    return comparar_forma($g['response'], $respuestaNueva);
}
