<?php
declare(strict_types=1);

// ============================================================
//  Utilidades compartidas por las rutas de lectura.
// ============================================================

/** Base pública de URLs (config base_url, sin barra final). */
function url_base(): string {
    return rtrim((string)(config_app()['base_url'] ?? ''), '/');
}

/** "?,?,?" para un IN (...) con $n parámetros. */
function marcas(int $n): string {
    return implode(',', array_fill(0, $n, '?'));
}

/**
 * Filas de $tabla donde $columna está en $ids, ordenadas por $orden (SQL ya armado, p. ej. 'position, id').
 * Lista vacía de ids -> [] sin consultar.
 */
function filas_en(string $tabla, string $columna, array $ids, string $orden = 'id'): array {
    if ($ids === []) { return []; }
    // PostgreSQL (Planka) ordena los NULL al final; MariaDB al principio: se fuerza igual que Planka.
    $orden = preg_replace('/\bposition\b/', '`position` IS NULL, `position`', $orden);
    return q("SELECT * FROM `$tabla` WHERE `$columna` IN (" . marcas(count($ids)) . ") ORDER BY $orden", array_values($ids))->fetchAll();
}

/** Valores únicos (conserva el orden de aparición). */
function unicos(array $v): array {
    return array_values(array_unique($v, SORT_REGULAR));
}

/** Presenta una lista de filas de una tabla. */
function presentar_filas(string $tabla, array $filas): array {
    return array_map(fn($f) => presentar($tabla, $f), $filas);
}

/** Usuarios (por ids, ordenados por id) vistos por $actual. */
function usuarios_presentados(array $ids, array $actual): array {
    return array_map(fn($f) => presentar('user_account', $f, $actual), filas_en('user_account', 'id', unicos($ids)));
}

/** Imagen de fondo: sin uploadedFileId/extension, con url y thumbnailUrls (present-one de Planka). */
function presentar_background_image(array $fila): array {
    $p = presentar('background_image', $fila);
    $base = url_base() . "/background-images/{$p['uploadedFileId']}";
    $ext = $p['extension'];
    unset($p['uploadedFileId'], $p['extension']);
    $p['url'] = "$base/original.$ext";
    $p['thumbnailUrls'] = ['outside360' => "$base/outside-360.$ext"];
    return $p;
}

/** Adjunto: arma las URLs de descarga (file) o el favicon (link) y saca los datos internos. */
function presentar_attachment(array $fila): array {
    $p = presentar('attachment', $fila);
    $d = $p['data'];
    if ($p['type'] === 'file') {
        $base = url_base() . "/attachments/{$p['id']}/download";
        $ext = $d['image']['thumbnailsExtension'] ?? null;
        $miniaturas = isset($d['image']) ? [
            'outside360' => "$base/thumbnails/outside-360.$ext",
            'outside720' => "$base/thumbnails/outside-720.$ext",
        ] : null;
        $url = "$base/{$d['filename']}";
        unset($d['uploadedFileId'], $d['filename'], $d['image']['thumbnailsExtension']);
        $d['url'] = $url;
        $d['thumbnailUrls'] = $miniaturas;
    } else {
        // Sin carpeta de favicons precargados en el hosting: todos salen de /favicons/.
        $favicon = url_base() . "/favicons/{$d['hostname']}.png";
        unset($d['hostname']);
        $d['faviconUrl'] = $favicon;
    }
    $p['data'] = $d;
    return $p;
}
