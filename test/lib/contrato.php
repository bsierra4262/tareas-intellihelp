<?php
declare(strict_types=1);

// ============================================================
//  Comparador de FORMA contra las respuestas grabadas de Planka.
//  No mira valores: sólo claves (faltantes/sobrantes) y tipos.
//  Reglas:
//   - Un valor grabado que es un marcador (<id:...>, <fecha>, <token>) acepta cualquier string.
//   - Si lo grabado es null el campo es anulable y lo nuevo puede ser cualquier cosa;
//     si lo grabado tiene valor y lo nuevo es null, es una diferencia.
//   - int y float cuentan como "número" (en JSON son lo mismo).
//   - Listas: CADA elemento nuevo se compara con el primero de lo grabado. Excepción: si los
//     elementos grabados son objetos con distintas claves (p. ej. el usuario propio y el ajeno
//     en `users`), cada uno es una variante y el nuevo debe calzar con alguna (se informan las
//     diferencias de la variante más parecida). Si lo grabado está
//     vacío no hay con qué comparar: se anota en $noComparado (no es una diferencia) para que
//     los tests lo puedan imprimir.
//   - [] vacío vale como lista u objeto vacío (PHP no los distingue).
// ============================================================

/** Diferencias de forma entre dos estructuras ya decodificadas. [] = sin diferencias. */
function comparar_forma(mixed $grabado, mixed $nuevo, string $ruta = '$', array &$noComparado = []): array {
    if ($grabado === null) { return []; }
    if ($nuevo === null) { return ["$ruta: null en lo nuevo y Planka devuelve un valor"]; }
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
        if ($grabado === []) {
            if ($nuevo !== []) { $noComparado[] = "$ruta: la grabación está vacía, no se comparó la forma de sus elementos"; }
            return [];
        }
        // Variantes: un representante por cada conjunto distinto de claves
        $variantes = [];
        foreach ($grabado as $g) {
            $clave = is_array($g) && !array_is_list($g) ? implode(',', array_keys($g)) : '';
            $variantes[$clave] ??= $g;
        }
        $dif = [];
        foreach ($nuevo as $i => $el) {
            $mejor = null;
            foreach ($variantes as $v) {
                $d = comparar_forma($v, $el, $ruta . "[$i]", $noComparado);
                if ($mejor === null || count($d) < count($mejor)) { $mejor = $d; }
                if ($d === []) { break; }
            }
            array_push($dif, ...$mejor);
        }
        return $dif;
    }
    if ($tg !== 'objeto') { return []; }
    $dif = [];
    foreach ($grabado as $k => $v) {
        if (!array_key_exists($k, $nuevo)) { $dif[] = "$ruta.$k: falta (Planka la devuelve)"; continue; }
        array_push($dif, ...comparar_forma($v, $nuevo[$k], "$ruta.$k", $noComparado));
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
function comparar_contrato(string $archivoGrabado, array $respuestaNueva, array &$noComparado = []): array {
    if (is_file($archivoGrabado)) {
        $g = json_decode((string)file_get_contents($archivoGrabado), true);
        if (!is_array($g) || !array_key_exists('response', $g)) {
            throw new RuntimeException("Grabación ilegible o sin 'response': $archivoGrabado");
        }
    } else {
        $g = contrato($archivoGrabado);   // null + [SALTEADA] si no hay grabaciones
        if ($g === null) { return []; }
    }
    return comparar_forma($g['response'], $respuestaNueva, '$', $noComparado);
}
