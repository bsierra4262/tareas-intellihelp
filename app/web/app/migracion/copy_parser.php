<?php
declare(strict_types=1);

// ============================================================
//  Parser de un pg_dump plano de Planka: bloques COPY ... FROM stdin,
//  tipos de columna (de los CREATE TABLE) y conversión a valores de MariaDB.
// ============================================================

/** Quita las comillas dobles que pg_dump le pone a nombres como "position". */
function pg_sin_comillas(string $nombre): string {
    return trim($nombre, '"');
}

/**
 * Desescapa un campo del formato texto de COPY: \\ \t \n \r \b \f \v, octales (\012) y hex (\x0A).
 * Cualquier otro \c queda como c, igual que hace PostgreSQL.
 */
function copy_desescapar(string $campo): string {
    if (!str_contains($campo, '\\')) { return $campo; }
    return preg_replace_callback('/\\\\(?:([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|(.))/s', function (array $m): string {
        if (($m[1] ?? '') !== '') { return chr(octdec($m[1]) & 0xFF); }
        if (($m[2] ?? '') !== '') { return chr((int)hexdec($m[2])); }
        return match ($m[3]) { 'b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", default => $m[3] };
    }, $campo);
}

/**
 * Recorre los bloques COPY del dump (en streaming, línea a línea) y devuelve una fila por vez:
 * ['tabla' => string, 'columnas' => string[], 'fila' => [columna => valor|null]].
 * Los valores ya vienen desescapados; \N llega como null. Sin tipos: eso lo hace convertir_valor().
 */
function leer_copys(string $ruta): Generator {
    $fh = fopen($ruta, 'rb');
    if ($fh === false) { throw new RuntimeException("No puedo abrir $ruta"); }
    try {
        $tabla = null; $columnas = [];
        while (($linea = fgets($fh)) !== false) {
            $linea = rtrim($linea, "\r\n");
            if ($tabla === null) {
                if (preg_match('/^COPY (?:public\.)?("?\w+"?) \((.*)\) FROM stdin;$/', $linea, $m)) {
                    $tabla = pg_sin_comillas($m[1]);
                    $columnas = array_map('pg_sin_comillas', explode(', ', $m[2]));
                }
                continue;
            }
            if ($linea === '\\.') { $tabla = null; continue; }
            $fila = [];
            foreach (explode("\t", $linea) as $i => $campo) {
                $fila[$columnas[$i] ?? "col$i"] = $campo === '\\N' ? null : copy_desescapar($campo);
            }
            yield ['tabla' => $tabla, 'columnas' => $columnas, 'fila' => $fila];
        }
    } finally {
        fclose($fh);
    }
}

/**
 * Lee los CREATE TABLE del dump y devuelve [tabla => [columna => tipo de Postgres en minúsculas]].
 * Ej.: 'bigint', 'text', 'boolean', 'jsonb', 'text[]', 'double precision', 'timestamp without time zone'.
 */
function leer_tipos(string $ruta): array {
    $tipos = [];
    $fh = fopen($ruta, 'rb');
    if ($fh === false) { throw new RuntimeException("No puedo abrir $ruta"); }
    $actual = null;
    while (($linea = fgets($fh)) !== false) {
        $linea = rtrim($linea, "\r\n");
        if ($actual === null) {
            if (preg_match('/^CREATE TABLE (?:public\.)?("?\w+"?) \($/', $linea, $m)) {
                $actual = pg_sin_comillas($m[1]);
                $tipos[$actual] = [];
            }
            continue;
        }
        if (str_starts_with($linea, ');')) { $actual = null; continue; }
        if (preg_match('/^\s+("?\w+"?)\s+(timestamp (?:with|without) time zone|double precision|character varying(?:\(\d+\))?|[a-z]+(?:\[\])?)/i', $linea, $m)
            && strcasecmp(trim($m[1]), 'CONSTRAINT') !== 0) {
            $tipos[$actual][pg_sin_comillas($m[1])] = strtolower($m[2]);
        }
    }
    fclose($fh);
    return $tipos;
}

/** Convierte un array de Postgres ({a,"b c",NULL}) a JSON. */
function pg_array_a_json(string $crudo): string {
    $crudo = trim($crudo);
    if ($crudo === '{}') { return '[]'; }
    $cuerpo = substr($crudo, 1, -1);
    $items = []; $i = 0; $n = strlen($cuerpo);
    while ($i < $n) {
        if ($cuerpo[$i] === '"') {
            $i++; $v = '';
            while ($i < $n && $cuerpo[$i] !== '"') {
                if ($cuerpo[$i] === '\\') { $i++; }
                $v .= $cuerpo[$i++];
            }
            $i++;                       // comilla de cierre
            $items[] = $v;
        } else {
            $j = strpos($cuerpo, ',', $i);
            $v = $j === false ? substr($cuerpo, $i) : substr($cuerpo, $i, $j - $i);
            $i += strlen($v);
            $items[] = $v === 'NULL' ? null : $v;
        }
        if ($i < $n && $cuerpo[$i] === ',') { $i++; }
    }
    return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Convierte un valor crudo de Postgres al que se inserta en MariaDB.
 * boolean t/f -> 1/0 (int); text[] -> JSON; el resto (bigint, texto, jsonb, timestamps, double)
 * pasa idéntico como string, así los IDs de 19 dígitos y los JSON no se tocan.
 */
function convertir_valor(string $tipoPg, ?string $crudo): mixed {
    if ($crudo === null) { return null; }
    if ($tipoPg === 'boolean') { return $crudo === 't' ? 1 : 0; }
    if (str_ends_with($tipoPg, '[]')) { return pg_array_a_json($crudo); }
    return $crudo;
}

/** Lee el listado de psql ("tabla | filas") y devuelve [tabla => filas]. Tolera BOM. */
function leer_conteos_psql(string $ruta): array {
    $txt = file_get_contents($ruta);
    if ($txt === false) { throw new RuntimeException("No puedo leer $ruta"); }
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    $res = [];
    foreach (preg_split('/\r?\n/', $txt) as $l) {
        if (preg_match('/^\s*(\w+)\s*\|\s*(\d+)\s*$/', $l, $m)) { $res[$m[1]] = (int)$m[2]; }
    }
    return $res;
}
