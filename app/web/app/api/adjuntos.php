<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../archivos.php';

// ============================================================
//  Adjuntos de una tarjeta (api/controllers/attachments/*.js y file-attachments/*.js de Planka):
//  archivos (private/attachments/<uuid>/<nombre>, miniaturas en thumbnails/) y enlaces.
//  La descarga pasa por PHP y verifica el permiso (la carpeta está fuera del webroot).
// ============================================================

/** Tipos que Planka deja abrir en el navegador (file-attachments/download.js). El resto se descarga. */
const MIME_EN_LINEA = [
    'application/pdf',
    'audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/opus', 'audio/mp4', 'audio/x-aac',
    'video/mp4', 'video/ogg', 'video/webm',
];
/** Imágenes raster que procesar_imagen reconoce (nunca SVG). */
const MIME_IMAGEN_RASTER = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

const CACHE_ADJUNTO = 'private, max-age=86400, no-transform';

/** ['attachment', 'card', 'list', 'board', 'project'] de un adjunto, o null. */
function camino_adjunto(string $attachmentId): ?array {
    $a = q1('SELECT * FROM attachment WHERE id = ?', [$attachmentId]);
    $c = $a === null ? null : camino_tarjeta((string)$a['card_id']);
    return $c === null ? null : ['attachment' => $a, ...$c];
}

/** Alcance de los eventos: los suscriptos al board. */
function alcance_board_adjunto(string $boardId): array {
    return ['boards' => [$boardId], 'project' => null, 'users' => []];
}

/** `included` de los eventos de adjuntos: proyecto, board, lista y tarjeta. */
function incluidos_adjunto(array $camino, array $tarjeta): array {
    return ['projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])],
        'lists' => [presentar('list', $camino['list'])], 'cards' => [presentar('card', $tarjeta)]];
}

/** Cambia la portada de la tarjeta y avisa con cardUpdate (cards/update-one de Planka). */
function emitir_portada(array $camino, array $tarjeta, array $nueva, array $actor): void {
    $contexto = fn(array $card) => ['item' => presentar('card', $card), 'included' => [
        'projects' => [presentar('project', $camino['project'])], 'boards' => [presentar('board', $camino['board'])],
        'lists' => [presentar('list', $camino['list'])]]];
    emitir_evento('cardUpdate', $contexto($nueva), $contexto($tarjeta), $actor, alcance_board_adjunto((string)$camino['board']['id']));
}

/** ¿Es una URL http(s) con host? (isUrl de Planka: protocolo obligatorio, TLD no.) */
function es_url_http(mixed $v): bool {
    if (!is_string($v) || preg_match('#^https?://[^\s/?\#]+([/?\#]\S*)?$#i', $v) !== 1) { return false; }
    $host = parse_url($v, PHP_URL_HOST);
    return is_string($host) && $host !== '';
}

/** Mueve el archivo recibido a su carpeta definitiva. */
function mover_subida(string $tmp, string $destino): void {
    $dir = dirname($destino);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { throw new RuntimeException("No se pudo crear $dir"); }
    $movido = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $destino) : @rename($tmp, $destino);
    if (!$movido) {
        if (!copy($tmp, $destino)) { throw new RuntimeException("No se pudo guardar $destino"); }
        @unlink($tmp);
    }
}

/**
 * Guarda una subida como adjunto de archivo (attachments/process-uploaded-file.js): uploaded_file, el archivo con su
 * nombre seguro y, si es una imagen raster, las miniaturas outside-360 y outside-720. Devuelve [data, uploadedFileId].
 */
function guardar_archivo_adjunto(array $subida): array {
    // Un archivo llamado "thumbnails" chocaría con la carpeta de miniaturas que vive al lado: se renombra.
    if (strcasecmp($subida['nombre'], 'thumbnails') === 0) { $subida['nombre'] .= '_'; }
    $uploadedId = crear_uploaded_file('attachment', $subida['mime'], $subida['tamano']);
    try {
        $dir = dir_uploaded_file('attachment', $uploadedId);
        $imagen = null;
        $medidas = procesar_imagen($subida['tmp'], "$dir/thumbnails",
            ['outside-360' => [360, 360, 'outside'], 'outside-720' => [720, 720, 'outside']], null, false);
        if ($medidas !== null) {
            $imagen = ['width' => $medidas['width'], 'height' => $medidas['height'], 'thumbnailsExtension' => $medidas['ext']];
        } else {
            borrar_directorio("$dir/thumbnails");
        }
        mover_subida($subida['tmp'], "$dir/{$subida['nombre']}");
    } catch (Throwable $e) {
        soltar_uploaded_file($uploadedId);
        throw $e;
    }
    return [[
        'uploadedFileId' => $uploadedId, 'filename' => $subida['nombre'], 'mimeType' => $subida['mime'],
        'size' => $subida['tamano'], 'encoding' => null, 'image' => $imagen,
    ], $uploadedId];
}

/** POST /api/cards/:cardId/attachments {type: file|link, name, url?, requestId?} (multipart o JSON) */
function api_adjunto_crear(array $params): never {
    $u = usuario_api();
    exigir_subida_completa(); // antes de validar: sin esto, un archivo de más daría 400 "type" en vez del límite
    $in = leer_entrada($params, [
        'cardId' => ['tipo' => 'id', 'requerido' => true],
        'type' => ['en' => ['file', 'link'], 'requerido' => true],
        'url' => ['max' => 2048, 'custom' => 'es_url_http'],
        'name' => ['max' => 128, 'requerido' => true],
        'requestId' => ['max' => 128, 'noVacio' => true],
    ]);
    $camino = camino_tarjeta($in['cardId']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Card not found'); }
    ['card' => $tarjeta, 'board' => $board] = $camino;
    exigir_editor($u, (string)$board['id'], 'Card not found');

    $uploadedId = null;
    if ($in['type'] === 'file') {
        [$data, $uploadedId] = guardar_archivo_adjunto(recibir_subida('file'));
    } else {
        if (!isset($in['url'])) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Url must be present'); }
        // El favicon no se baja de internet (decisión propia, ver api_favicon_servir); hostname como lo da URL.hostname de Node.
        $data = ['url' => $in['url'], 'hostname' => strtolower((string)parse_url($in['url'], PHP_URL_HOST))];
    }

    $id = nuevo_id();
    try {
        insertar_fila('attachment', ['id' => $id, 'card_id' => $tarjeta['id'], 'creator_user_id' => $u['id'],
            'type' => $in['type'], 'data' => $data, 'name' => $in['name']]);
    } catch (Throwable $e) {
        if ($uploadedId !== null) { soltar_uploaded_file($uploadedId); }
        throw $e;
    }
    $item = presentar_attachment(q1('SELECT * FROM attachment WHERE id = ?', [$id]));
    emitir_evento('attachmentCreate', ['item' => $item, 'included' => incluidos_adjunto($camino, $tarjeta)], null, $u,
        alcance_board_adjunto((string)$board['id']));

    // La primera imagen de una tarjeta sin portada pasa a ser su portada.
    if (empty($tarjeta['cover_attachment_id']) && $in['type'] === 'file' && $data['image'] !== null) {
        emitir_portada($camino, $tarjeta, actualizar_fila('card', (string)$tarjeta['id'], ['cover_attachment_id' => $id]), $u);
    }
    json(200, ['item' => $item]);
}

/** PATCH /api/attachments/:id {name} */
function api_adjunto_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'name' => ['max' => 128, 'noVacio' => true],
    ]);
    $camino = camino_adjunto($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Attachment not found'); }
    ['attachment' => $viejo, 'card' => $tarjeta, 'board' => $board] = $camino;
    exigir_editor($u, (string)$board['id'], 'Attachment not found');

    $fila = array_key_exists('name', $in) ? actualizar_fila('attachment', (string)$viejo['id'], ['name' => $in['name']]) : $viejo;
    $item = presentar_attachment($fila);
    emitir_evento('attachmentUpdate', ['item' => $item, 'included' => incluidos_adjunto($camino, $tarjeta)],
        ['item' => presentar_attachment($viejo)], $u, alcance_board_adjunto((string)$board['id']));
    json(200, ['item' => $item]);
}

/** DELETE /api/attachments/:id — si era la portada, la tarjeta se queda sin portada; el archivo se suelta. */
function api_adjunto_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $camino = camino_adjunto($in['id']);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Attachment not found'); }
    ['attachment' => $fila, 'card' => $tarjeta, 'board' => $board] = $camino;
    exigir_editor($u, (string)$board['id'], 'Attachment not found');

    $eraPortada = (string)$tarjeta['cover_attachment_id'] === (string)$fila['id'];
    $subido = $fila['type'] === 'file' ? (json_decode((string)$fila['data'], true)['uploadedFileId'] ?? null) : null;
    $cardNueva = en_transaccion(function () use ($fila, $subido, $eraPortada, $tarjeta) {
        $nueva = $eraPortada ? actualizar_fila('card', (string)$tarjeta['id'], ['cover_attachment_id' => null]) : null;
        q('DELETE FROM attachment WHERE id = ?', [$fila['id']]);
        if ($subido !== null) { soltar_uploaded_file((string)$subido); }   // la carpeta se borra tras el commit
        return $nueva;
    });
    if ($cardNueva !== null) { emitir_portada($camino, $tarjeta, $cardNueva, $u); }
    $item = presentar_attachment($fila);
    emitir_evento('attachmentDelete', ['item' => $item, 'included' => incluidos_adjunto($camino, $tarjeta)], null, $u,
        alcance_board_adjunto((string)$board['id']));
    json(200, ['item' => $item]);
}

// ------------------------------------------------------------
//  Descarga
// ------------------------------------------------------------

/** 404 de las descargas. */
function adjunto_no_encontrado(): never {
    error_api(404, 'E_NOT_FOUND', 'File attachment not found');
}

/**
 * Data de un adjunto de archivo que el usuario puede ver (mismo permiso que ver el board: admin en proyecto
 * compartido, manager del proyecto o miembro del board). Si no, 404.
 */
function data_adjunto_visible(array $u, string $id): array {
    $camino = camino_adjunto($id);
    if ($camino === null || $camino['attachment']['type'] !== 'file') { adjunto_no_encontrado(); }
    if (!puede_ver_board($u, (string)$camino['board']['id'])) { adjunto_no_encontrado(); }
    $data = json_decode((string)$camino['attachment']['data'], true);
    // El id del archivo y su nombre arman una ruta en disco: nada de separadores ni cosas raras.
    if (!is_array($data) || !preg_match('/^[0-9a-f-]{36}$/D', (string)($data['uploadedFileId'] ?? ''))
        || (string)($data['filename'] ?? '') === '' || $data['filename'] !== basename((string)$data['filename'])) {
        adjunto_no_encontrado();
    }
    return $data;
}

/** GET /attachments/:id/download/:filename — el nombre de la URL es decorativo, se sirve el guardado. */
function api_adjunto_descargar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $data = data_adjunto_visible($u, $in['id']);
    $ruta = dir_uploaded_file('attachment', $data['uploadedFileId']) . '/' . $data['filename'];
    if (!is_file($ruta)) { adjunto_no_encontrado(); }
    $mime = (string)($data['mimeType'] ?? '') !== '' ? (string)$data['mimeType'] : 'application/octet-stream';
    // Solo van en línea los tipos de la lista y las imágenes raster procesadas; SVG, HTML y el resto, a descarga.
    $enLinea = in_array($mime, MIME_EN_LINEA, true) || (!empty($data['image']) && in_array($mime, MIME_IMAGEN_RASTER, true));
    servir_archivo($ruta, $mime, $enLinea, CACHE_ADJUNTO, (string)$data['filename']);
}

/** GET /attachments/:id/download/thumbnails/:archivo — outside-360.<ext> u outside-720.<ext>. */
function api_adjunto_miniatura(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true], 'archivo' => ['max' => 128, 'requerido' => true]]);
    $data = data_adjunto_visible($u, $in['id']);
    $ext = $data['image']['thumbnailsExtension'] ?? null;
    if (!preg_match('/^outside-(360|720)\.([a-z0-9]+)$/D', $in['archivo'], $m) || $ext === null || $m[2] !== $ext) { adjunto_no_encontrado(); }
    $ruta = dir_uploaded_file('attachment', $data['uploadedFileId']) . "/thumbnails/{$in['archivo']}";
    if (!is_file($ruta)) { adjunto_no_encontrado(); }
    $mime = MIME_POR_EXTENSION[$ext] ?? 'application/octet-stream';
    servir_archivo($ruta, $mime, in_array($mime, MIME_IMAGEN_RASTER, true), CACHE_ADJUNTO);
}
