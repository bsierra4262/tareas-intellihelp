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
//  hijos), los comentarios y la actividad. Adjuntos: sólo metadatos y URL (nunca el archivo).
//  El archivo se arma en datos_dir/tmp (fuera del webroot), se sirve con RespuestaArchivo y se borra al terminar
//  el request (ruling P22).
// ============================================================

const X_EXPORTAR_FORMATO = 'tareas-intellihelp/1';
const X_EXPORTAR_COLUMNAS = ['ID', 'Tarjeta', 'Lista', 'Etiquetas', 'Miembros', 'Inicio', 'Vencimiento', 'Hecho', 'Checklist',
    'Descripción', 'Creada', 'Actualizada', 'URL'];

/** GET /api/x/boards/:id/export?format=json|csv (sin format: json) — descarga del tablero. */
function api_x_tablero_exportar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_ver($u, $id);
    $formato = $_GET['format'] ?? 'json';
    if (!in_array($formato, ['json', 'csv'], true)) {
        parametros_invalidos(['Invalid "format": Value was not in the configured whitelist (json, csv).']);
    }

    $datos = x_exportar_datos($id, $u);
    $nombre = nombre_seguro($datos['board']['name'] . '-' . gmdate('Y-m-d') . ".$formato");
    if ($formato === 'json') {
        $contenido = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $mime = 'application/json; charset=utf-8';
    } else {
        $contenido = x_exportar_csv($datos);
        $mime = 'text/csv; charset=utf-8';
    }

    $dir = datos_dir() . '/tmp';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("exportar: no se pudo crear $dir");
    }
    $ruta = tempnam($dir, 'export-');
    if ($ruta === false || file_put_contents($ruta, $contenido) === false) {
        throw new RuntimeException('exportar: no se pudo escribir el archivo temporal');
    }
    register_shutdown_function(static function () use ($ruta): void { @unlink($ruta); });
    servir_archivo($ruta, $mime, false, 'no-store', $nombre);
}

/**
 * {formato, exportadoAt, board, included} del tablero $boardId visto por $u (ya verificado que lo ve).
 * included = lo de GET /api/boards/:id + tarjetas del archivo y la papelera (con sus hijos) + comments + actions
 * + lo de GET /api/x/boards/:id (xBoards, xLists, xCards, xTasks, xCustomFields, mirrors, votes...).
 */
function x_exportar_datos(string $boardId, array $u): array {
    $tablero = api_interna('GET', '/api/boards/' . $boardId, null, $u);
    $extras = api_interna('GET', '/api/x/boards/' . $boardId, null, $u);
    if ($tablero->status !== 200) { throw $tablero; }
    if ($extras->status !== 200) { throw $extras; }
    $inc = $tablero->cuerpo['included'];

    // Tarjetas que GET /api/boards/:id no trae: las de archive y trash, con lo que cuelga de cada una.
    $otras = q("SELECT c.* FROM card c JOIN list l ON l.id = c.list_id WHERE c.board_id = ? AND l.type IN ('archive', 'trash')
                ORDER BY c.position IS NULL, c.position, c.id", [$boardId])->fetchAll();
    $otrasIds = array_map(fn($c) => (string)$c['id'], $otras);
    $taskLists = filas_en('task_list', 'card_id', $otrasIds, 'position, id');
    $grupos = filas_en('custom_field_group', 'card_id', $otrasIds, 'position, id');
    $suma = [
        'cards' => presentar_filas('card', $otras),
        'cardMemberships' => presentar_filas('card_membership', filas_en('card_membership', 'card_id', $otrasIds)),
        'cardLabels' => presentar_filas('card_label', filas_en('card_label', 'card_id', $otrasIds)),
        'taskLists' => presentar_filas('task_list', $taskLists),
        'tasks' => presentar_filas('task', filas_en('task', 'task_list_id', array_map(fn($t) => (string)$t['id'], $taskLists), 'position, id')),
        'customFieldGroups' => presentar_filas('custom_field_group', $grupos),
        'customFields' => presentar_filas('custom_field', filas_en('custom_field', 'custom_field_group_id', array_map(fn($g) => (string)$g['id'], $grupos), 'position, id')),
        'customFieldValues' => presentar_filas('custom_field_value', filas_en('custom_field_value', 'card_id', $otrasIds)),
        'attachments' => array_map('presentar_attachment', filas_en('attachment', 'card_id', $otrasIds)),
    ];
    foreach ($suma as $clave => $items) { $inc[$clave] = [...($inc[$clave] ?? []), ...$items]; }

    $cardIds = array_map(fn($c) => (string)$c['id'], $inc['cards']);
    $comentarios = $cardIds === [] ? [] : q('SELECT * FROM comment WHERE card_id IN (' . marcas(count($cardIds)) . ') ORDER BY created_at, id', $cardIds)->fetchAll();
    $acciones = q('SELECT * FROM action WHERE board_id = ?' . ($cardIds === [] ? '' : ' OR card_id IN (' . marcas(count($cardIds)) . ')') . ' ORDER BY created_at, id',
        [$boardId, ...$cardIds])->fetchAll();
    $inc['comments'] = presentar_filas('comment', $comentarios);
    $inc['actions'] = presentar_filas('action', $acciones);

    // Usuarios: los del tablero más creadores de las tarjetas sumadas y autores de comentarios y actividad.
    $usuarioIds = [...array_map(fn($x) => (string)$x['id'], $inc['users'] ?? []),
        ...array_map(fn($c) => (string)$c['creator_user_id'], array_filter($otras, fn($c) => $c['creator_user_id'] !== null)),
        ...array_map(fn($c) => (string)$c['user_id'], array_filter([...$comentarios, ...$acciones], fn($c) => $c['user_id'] !== null))];
    $inc['users'] = usuarios_presentados($usuarioIds, $u);

    foreach ($extras->cuerpo['included'] as $clave => $items) { $inc[$clave] = $items; }

    return [
        'formato' => X_EXPORTAR_FORMATO,
        'exportadoAt' => fecha_iso(x_ahora_db()),
        'board' => $tablero->cuerpo['item'],
        'included' => $inc,
    ];
}

/** Neutraliza la inyección de fórmulas: una celda que empieza con = + - @ tab o CR lleva un ' adelante. */
function x_csv_celda_segura(string $v): string {
    return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
}

/** Una fila CSV con ; (Excel en español), cada celda segura y entre comillas. */
function x_csv_fila(array $celdas): string {
    return implode(';', array_map(fn($c) => '"' . str_replace('"', '""', x_csv_celda_segura((string)$c)) . '"', $celdas));
}

/** CSV (UTF-8 con BOM, CRLF) de las tarjetas de x_exportar_datos(), por lista y posición. */
function x_exportar_csv(array $datos): string {
    $inc = $datos['included'];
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

    $base = url_base();
    $filas = [implode(';', X_EXPORTAR_COLUMNAS)];   // encabezados fijos: sin comillas
    foreach ($tarjetas as $c) {
        $l = $listas[$c['listId']] ?? null;
        $lista = match ($l['type'] ?? null) { 'archive' => 'Archivo', 'trash' => 'Papelera', default => (string)($l['name'] ?? '') };
        $etq = $etiquetasDe[$c['id']] ?? [];
        usort($etq, fn($a, $b) => $a[0] <=> $b[0]);
        [$hechas, $total] = $tareasDe[$c['id']] ?? [0, 0];
        $filas[] = x_csv_fila([
            $c['id'], $c['name'], $lista,
            implode(', ', array_column($etq, 1)),
            implode(', ', $miembrosDe[$c['id']] ?? []),
            $inicios[$c['id']]['startDate'] ?? '',
            $c['dueDate'] ?? '',
            $c['dueDate'] === null ? '' : ($c['isDueCompleted'] ? 'Sí' : 'No'),
            $total > 0 ? "$hechas/$total" : '',
            $c['description'] ?? '',
            $c['createdAt'] ?? '', $c['updatedAt'] ?? '',
            "$base/cards/" . rawurlencode((string)$c['id']),
        ]);
    }
    return "\xEF\xBB\xBF" . implode("\r\n", $filas) . "\r\n";
}
