<?php
declare(strict_types=1);

require_once __DIR__ . '/proyectos.php';
require_once __DIR__ . '/../archivos.php';

// ============================================================
//  Imágenes de fondo de un proyecto (controladores background-images de Planka).
//  Archivos: protected/background-images/<uuid>/original.<ext> y outside-360.<ext>.
// ============================================================

/**
 * Guarda la imagen subida (multipart `file`) como background_image del proyecto `projectId` (sólo un manager; si no,
 * 404) y emite backgroundImageCreate. No toca el fondo del proyecto. Devuelve [fila de background_image, item, proyecto].
 * La usan POST /api/projects/:projectId/background-images (Planka) y POST /api/x/projects/:projectId/background-images.
 */
function guardar_imagen_fondo(array $u, array $params): array {
    $in = leer_entrada($params, ['projectId' => ['tipo' => 'id', 'requerido' => true], 'requestId' => ['max' => 128, 'noVacio' => true]]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['projectId']]);
    if ($proyecto === null || !es_manager((string)$u['id'], $in['projectId'])) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }

    $subida = recibir_subida('file');
    $archivoId = crear_uploaded_file('backgroundImage', $subida['mime'], $subida['tamano']);
    $imagen = procesar_imagen($subida['tmp'], dir_uploaded_file('backgroundImage', $archivoId), ['outside-360' => [360, 360, 'outside']]);
    @unlink($subida['tmp']);
    if ($imagen === null) {
        soltar_uploaded_file($archivoId);   // referencia 1 -> 0: borra la fila y la carpeta
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'File is not image');
    }

    $id = nuevo_id();
    insertar_fila('background_image', ['id' => $id, 'project_id' => $in['projectId'], 'uploaded_file_id' => $archivoId,
        'extension' => $imagen['ext'], 'size' => $subida['tamano']]);
    $fila = q1('SELECT * FROM background_image WHERE id = ?', [$id]);
    $item = presentar_background_image($fila);
    $alcance = ['boards' => [], 'project' => $in['projectId'], 'users' => []];
    emitir_evento('backgroundImageCreate', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)]]], null, $u, $alcance);
    return [$fila, $item, $proyecto];
}

/** POST /api/projects/:projectId/background-images (multipart `file`; sólo un manager) */
function api_fondo_crear(array $params): never {
    $u = usuario_api();
    [$fila, $item, $proyecto] = guardar_imagen_fondo($u, $params);
    // La imagen nueva pasa a ser el fondo del proyecto.
    actualizar_proyecto($proyecto, ['background_image' => $fila, 'background_type' => 'image'], $u);
    json(200, ['item' => $item]);
}

/** DELETE /api/background-images/:id (sólo un manager del proyecto) */
function api_fondo_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $fila = q1('SELECT * FROM background_image WHERE id = ?', [$in['id']]);
    $proyecto = $fila === null ? null : q1('SELECT * FROM project WHERE id = ?', [$fila['project_id']]);
    if ($proyecto === null || !es_manager((string)$u['id'], (string)$proyecto['id'])) { error_api(404, 'E_NOT_FOUND', 'Background image not found'); }

    // Si era el fondo del proyecto, el proyecto se queda sin fondo (background_type y background_image_id en null).
    if ($proyecto['background_type'] === 'image' && (string)$proyecto['background_image_id'] === (string)$fila['id']) {
        $proyecto = actualizar_proyecto($proyecto, ['background_type' => null], $u);
    }
    q('DELETE FROM background_image WHERE id = ?', [$in['id']]);
    soltar_uploaded_file((string)$fila['uploaded_file_id']);

    $item = presentar_background_image($fila);
    emitir_evento('backgroundImageDelete', ['item' => $item, 'included' => ['projects' => [presentar('project', $proyecto)]]], null, $u,
        ['boards' => [], 'project' => (string)$proyecto['id'], 'users' => []]);
    json(200, ['item' => $item]);
}
