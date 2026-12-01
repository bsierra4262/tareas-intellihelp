<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/interna.php';
require_once __DIR__ . '/../archivos.php';

// ============================================================
//  Exportar un tablero (Plan 3, Task 28): GET /api/x/boards/:id/export?format=json|csv.
//  Sólo lo que el usuario ve: el tablero y sus extensiones se leen con las mismas rutas que usa la interfaz
//  (api_interna como ese usuario: GET /api/boards/:id y GET /api/x/boards/:id), así los espejos de tableros ajenos
//  salen sin `source` y los usuarios sin datos privados. Se suman las tarjetas del archivo y la papelera (con sus
//  hijos), los comentarios y la actividad (las últimas X_EXPORTAR_MAX_ACCIONES). Adjuntos: sólo metadatos y URL.
//  El archivo se escribe de a pedazos en datos_dir/tmp (fuera del webroot): comentarios y actividad van de la base
//  al archivo por páginas, sin juntarlos en memoria. Se sirve con RespuestaArchivo y se borra al terminar el
//  request (ruling P22).
// ============================================================

const X_EXPORTAR_FORMATO = 'tareas-intellihelp/1';
const X_EXPORTAR_COLUMNAS = ['ID', 'Tarjeta', 'Lista', 'Etiquetas', 'Miembros', 'Inicio', 'Vencimiento', 'Hecho', 'Checklist',
    'Descripción', 'Creada', 'Actualizada', 'URL'];
const X_EXPORTAR_MAX_ACCIONES = 10000;   // la actividad más reciente
const X_EXPORTAR_PAGINA = 1000;          // filas por consulta / por IN() / por escritura
const X_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

/** GET /api/x/boards/:id/export?format=json|csv (sin format: json) — descarga del tablero. */
function api_x_tablero_exportar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_ver($u, $id);
    $formato = $_GET['format'] ?? 'json';
    if (!in_array($formato, ['json', 'csv'], true)) {
        parametros_invalidos(['Invalid "format": Value was not in the configured whitelist (json, csv).']);
    }

    $dir = datos_dir() . '/tmp';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("exportar: no se pudo crear $dir");
    }
    $ruta = tempnam($dir, 'export-');
    if ($ruta === false) { throw new RuntimeException('exportar: no se pudo crear el archivo temporal'); }
    // Se borra pase lo que pase (también si algo de abajo tira).
    register_shutdown_function(static function () use ($ruta): void { @unlink($ruta); });
    // tempnam cae en la carpeta del sistema si no puede usar $dir: entonces no se sirve.
    if (realpath(dirname($ruta)) !== realpath($dir)) {
        throw new RuntimeException('exportar: el archivo temporal quedó fuera de datos_dir/tmp');
    }

    $base = x_exportar_base($id, $u);
    $fh = fopen($ruta, 'wb');
    if ($fh === false) { throw new RuntimeException('exportar: no se pudo abrir el archivo temporal'); }
    try {
        if ($formato === 'json') { x_exportar_json($fh, $base, $id, $u); }
        else { x_exportar_csv($fh, $base); }
        if (!fflush($fh)) { throw new RuntimeException('exportar: no se pudo vaciar el archivo temporal'); }
    } finally {
        $cerrado = fclose($fh);
    }
    // Un archivo a medias (disco lleno, cuota) nunca se sirve como bueno: 500 y el temporal se borra al terminar.
    if (!$cerrado) { throw new RuntimeException('exportar: no se pudo cerrar el archivo temporal'); }
    $nombre = nombre_seguro($base['board']['name'] . '-' . gmdate('Y-m-d') . ".$formato");
    servir_archivo($ruta, $formato === 'json' ? 'application/json; charset=utf-8' : 'text/csv; charset=utf-8', false, 'no-store', $nombre);
}

/** fwrite que tira si no se escribió todo (disco lleno, cuota de Hostinger): el export no sale truncado. */
function x_escribir($fh, string $s): void {
    $n = @fwrite($fh, $s);
    if ($n !== strlen($s)) {
        throw new RuntimeException('exportar: se escribieron ' . var_export($n, true) . ' de ' . strlen($s) . ' bytes');
    }
}

/** filas_en() de a X_EXPORTAR_PAGINA ids (sin IN() gigantes). */
function x_filas_en_trozos(string $tabla, string $columna, array $ids, string $orden = 'id'): array {
    $filas = [];
    foreach (array_chunk($ids, X_EXPORTAR_PAGINA) as $trozo) { array_push($filas, ...filas_en($tabla, $columna, $trozo, $orden)); }
    return $filas;
}

/**
 * {board, included} del tablero visto por $u (ya verificado que lo ve): lo de GET /api/boards/:id + las tarjetas
 * del archivo y la papelera con sus hijos + lo de GET /api/x/boards/:id (xBoards, xCards, mirrors, votes...).
 * Sin comentarios ni actividad (los escribe x_exportar_json de a páginas).
 */
function x_exportar_base(string $boardId, array $u): array {
    $tablero = api_interna('GET', '/api/boards/' . $boardId, null, $u);
    $extras = api_interna('GET', '/api/x/boards/' . $boardId, null, $u);
    if ($tablero->status !== 200) { throw $tablero; }
    if ($extras->status !== 200) { throw $extras; }
    $inc = $tablero->cuerpo['included'];

    $otras = q("SELECT c.* FROM card c JOIN list l ON l.id = c.list_id WHERE c.board_id = ? AND l.type IN ('archive', 'trash')
                ORDER BY c.position IS NULL, c.position, c.id", [$boardId])->fetchAll();
    $otrasIds = array_map(fn($c) => (string)$c['id'], $otras);
    $taskLists = x_filas_en_trozos('task_list', 'card_id', $otrasIds, 'position, id');
    $grupos = x_filas_en_trozos('custom_field_group', 'card_id', $otrasIds, 'position, id');
    $suma = [
        'cards' => presentar_filas('card', $otras),
        'cardMemberships' => presentar_filas('card_membership', x_filas_en_trozos('card_membership', 'card_id', $otrasIds)),
        'cardLabels' => presentar_filas('card_label', x_filas_en_trozos('card_label', 'card_id', $otrasIds)),
        'taskLists' => presentar_filas('task_list', $taskLists),
        'tasks' => presentar_filas('task', x_filas_en_trozos('task', 'task_list_id', array_map(fn($t) => (string)$t['id'], $taskLists), 'position, id')),
        'customFieldGroups' => presentar_filas('custom_field_group', $grupos),
        'customFields' => presentar_filas('custom_field', x_filas_en_trozos('custom_field', 'custom_field_group_id', array_map(fn($g) => (string)$g['id'], $grupos), 'position, id')),
        'customFieldValues' => presentar_filas('custom_field_value', x_filas_en_trozos('custom_field_value', 'card_id', $otrasIds)),
        'attachments' => array_map('presentar_attachment', x_filas_en_trozos('attachment', 'card_id', $otrasIds)),
    ];
    foreach ($suma as $clave => $items) { $inc[$clave] = [...($inc[$clave] ?? []), ...$items]; }
    $inc['users'] = [...($inc['users'] ?? []), ...usuarios_presentados(
        array_map(fn($c) => (string)$c['creator_user_id'], array_filter($otras, fn($c) => $c['creator_user_id'] !== null)), $u)];
    foreach ($extras->cuerpo['included'] as $clave => $items) { $inc[$clave] = $items; }
    return ['board' => $tablero->cuerpo['item'], 'included' => $inc];
}

/** Escribe "clave":[item,item,...] de a X_EXPORTAR_PAGINA ítems. */
function x_json_lista($fh, string $clave, iterable $items, bool $primera = false): void {
    x_escribir($fh, ($primera ? '' : ',') . "\n" . json_encode($clave, X_JSON) . ':[');
    $buf = []; $n = 0;
    foreach ($items as $it) {
        $buf[] = json_encode($it, X_JSON);
        if (count($buf) >= X_EXPORTAR_PAGINA) { x_escribir($fh, ($n ? ',' : '') . implode(',', $buf)); $n += count($buf); $buf = []; }
    }
    if ($buf !== []) { x_escribir($fh, ($n ? ',' : '') . implode(',', $buf)); }
    x_escribir($fh, ']');
}

/**
 * JSON {formato, exportadoAt, board, included}: included = la base + comments (todos, por páginas) + actions (las
 * últimas X_EXPORTAR_MAX_ACCIONES) + users (los del tablero más los autores de comentarios y actividad).
 */
function x_exportar_json($fh, array $base, string $boardId, array $u): void {
    x_escribir($fh, '{"formato":' . json_encode(X_EXPORTAR_FORMATO, X_JSON) . ',"exportadoAt":' . json_encode(fecha_iso(x_ahora_db()), X_JSON)
        . ',"board":' . json_encode($base['board'], X_JSON) . ',"included":{');
    $autores = [];
    $primera = true;
    foreach ($base['included'] as $clave => $items) {
        if ($clave === 'users') { continue; }
        x_json_lista($fh, (string)$clave, $items, $primera);
        $primera = false;
    }

    // Comentarios de todas las tarjetas del tablero, por páginas (keyset por id).
    x_json_lista($fh, 'comments', (function () use ($boardId, &$autores) {
        $ultimo = 0;
        do {
            $filas = q('SELECT * FROM comment WHERE card_id IN (SELECT id FROM card WHERE board_id = ?) AND id > ? ORDER BY id LIMIT ' . X_EXPORTAR_PAGINA,
                [$boardId, $ultimo])->fetchAll();
            foreach ($filas as $f) {
                if ($f['user_id'] !== null) { $autores[(string)$f['user_id']] = true; }
                $ultimo = $f['id'];
                yield presentar('comment', $f);
            }
        } while (count($filas) === X_EXPORTAR_PAGINA);
    })(), $primera);

    // Actividad: las más recientes, sin listas de ids en el IN().
    $acciones = q('SELECT * FROM action WHERE board_id = ? OR card_id IN (SELECT id FROM card WHERE board_id = ?)
                   ORDER BY created_at DESC, id DESC LIMIT ' . X_EXPORTAR_MAX_ACCIONES, [$boardId, $boardId])->fetchAll();
    foreach ($acciones as $a) { if ($a['user_id'] !== null) { $autores[(string)$a['user_id']] = true; } }
    x_json_lista($fh, 'actions', (function () use (&$acciones) {
        while (($a = array_pop($acciones)) !== null) { yield presentar('action', $a); }   // de la más vieja a la más nueva
    })());

    $ids = [...array_map(fn($x) => (string)$x['id'], $base['included']['users'] ?? []), ...array_map('strval', array_keys($autores))];
    $usuarios = [];
    foreach (array_chunk(unicos($ids), X_EXPORTAR_PAGINA) as $trozo) { array_push($usuarios, ...usuarios_presentados($trozo, $u)); }
    x_json_lista($fh, 'users', $usuarios);
    x_escribir($fh, "\n}}\n");
}

/** Caracteres con los que una celda empieza una fórmula en Excel/LibreOffice (también los de ancho completo). */
const X_CSV_FORMULA = ['=', '+', '-', '@', "\t", "\r", '＝', '＋', '－', '＠'];

/**
 * Neutraliza la inyección de fórmulas: si la celda, sin los espacios y saltos del principio, empieza con = + - @
 * (o sus versiones de ancho completo), o empieza con tab o CR, lleva un ' adelante.
 */
function x_csv_celda_segura(string $v): string {
    if ($v === '') { return $v; }
    $primero = mb_substr(ltrim($v, " \t\r\n"), 0, 1);
    return in_array($v[0], ["\t", "\r"], true) || in_array($primero, X_CSV_FORMULA, true) ? "'" . $v : $v;
}

/** Una fila CSV con ; (Excel en español), cada celda segura y entre comillas. */
function x_csv_fila(array $celdas): string {
    return implode(';', array_map(fn($c) => '"' . str_replace('"', '""', x_csv_celda_segura((string)$c)) . '"', $celdas));
}

/** CSV (UTF-8 con BOM, CRLF) de las tarjetas de la base, por lista y posición; escribe de a X_EXPORTAR_PAGINA filas. */
function x_exportar_csv($fh, array $base): void {
    $inc = $base['included'];
    $porId = fn(string $clave) => array_column($inc[$clave] ?? [], null, 'id');
    $listas = $porId('lists');
    $etiquetas = $porId('labels');
    $usuarios = $porId('users');
    $inicios = $porId('xCards');
    $etiquetasDe = []; $miembrosDe = []; $tareasDe = [];
    foreach ($inc['cardLabels'] ?? [] as $cl) {
        $l = $etiquetas[$cl['labelId']] ?? null;
        if ($l !== null) { $etiquetasDe[$cl['cardId']][] = [$l['position'], $l['name'] ?? $l['color']]; }
    }
    foreach ($inc['cardMemberships'] ?? [] as $m) {
        $miembrosDe[$m['cardId']][] = $usuarios[$m['userId']]['name'] ?? $m['userId'];
    }
    $tarjetaDeLista = array_column($inc['taskLists'] ?? [], 'cardId', 'id');
    foreach ($inc['tasks'] ?? [] as $t) {
        $c = $tarjetaDeLista[$t['taskListId']] ?? null;
        if ($c === null) { continue; }
        $tareasDe[$c] ??= [0, 0];
        $tareasDe[$c][1]++;
        if ($t['isCompleted']) { $tareasDe[$c][0]++; }
    }

    $orden = ['active' => 0, 'closed' => 0, 'archive' => 1, 'trash' => 2];
    $tarjetas = $inc['cards'] ?? [];
    usort($tarjetas, function ($a, $b) use ($listas, $orden) {
        $la = $listas[$a['listId']] ?? null; $lb = $listas[$b['listId']] ?? null;
        return [$orden[$la['type'] ?? 'trash'] ?? 2, $la['position'] ?? 0, $a['position'] ?? 0, $a['id']]
            <=> [$orden[$lb['type'] ?? 'trash'] ?? 2, $lb['position'] ?? 0, $b['position'] ?? 0, $b['id']];
    });

    $url = url_base();
    x_escribir($fh, "\xEF\xBB\xBF" . implode(';', X_EXPORTAR_COLUMNAS) . "\r\n");   // encabezados fijos: sin comillas
    foreach (array_chunk($tarjetas, X_EXPORTAR_PAGINA) as $trozo) {
        $filas = '';
        foreach ($trozo as $c) {
            $l = $listas[$c['listId']] ?? null;
            $lista = match ($l['type'] ?? null) { 'archive' => 'Archivo', 'trash' => 'Papelera', default => (string)($l['name'] ?? '') };
            $etq = $etiquetasDe[$c['id']] ?? [];
            usort($etq, fn($a, $b) => $a[0] <=> $b[0]);
            [$hechas, $total] = $tareasDe[$c['id']] ?? [0, 0];
            $filas .= x_csv_fila([
                $c['id'], $c['name'], $lista,
                implode(', ', array_column($etq, 1)),
                implode(', ', $miembrosDe[$c['id']] ?? []),
                $inicios[$c['id']]['startDate'] ?? '',
                $c['dueDate'] ?? '',
                $c['dueDate'] === null ? '' : ($c['isDueCompleted'] ? 'Sí' : 'No'),
                $total > 0 ? "$hechas/$total" : '',
                $c['description'] ?? '',
                $c['createdAt'] ?? '', $c['updatedAt'] ?? '',
                "$url/cards/" . rawurlencode((string)$c['id']),
            ]) . "\r\n";
        }
        x_escribir($fh, $filas);
    }
}
