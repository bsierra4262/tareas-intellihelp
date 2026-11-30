<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/archivos.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Adjuntos: archivo y enlace, descarga protegida, miniaturas y portada
//  (attachments/*.js y file-attachments/*.js de Planka).
// ============================================================

$IMG = __DIR__ . '/casos/img';
$DATOS = sys_get_temp_dir() . '/tareas_test_adjuntos_' . getmypid();
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS, 'base_url' => 'http://t.test'];

function aj_borrar_dir(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $e) {
        if ($e === '.' || $e === '..') { continue; }
        is_dir("$d/$e") ? aj_borrar_dir("$d/$e") : unlink("$d/$e");
    }
    rmdir($d);
}
/** Subida simulada desde un archivo del repo o con $contenido propio. */
function aj_subida(string $nombre, ?string $origen = null, ?string $contenido = null): array {
    $t = tempnam(sys_get_temp_dir(), 'aj');
    $origen !== null ? copy($origen, $t) : file_put_contents($t, (string)$contenido);
    return ['file' => ['tmp_name' => $t, 'name' => $nombre, 'size' => filesize($t), 'error' => UPLOAD_ERR_OK]];
}
$campo = fn(array $a, string $k) => array_key_exists($k, $a) ? $a[$k] : 'AUSENTE';
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$cambios = fn(string $evento) => (int)qv('SELECT COUNT(*) FROM cambio WHERE evento = ? AND board_id IS NOT NULL', [$evento]);
aj_borrar_dir($DATOS);

fx_usuario(1, 'admin');
fx_usuario(3, 'boardUser');   // editor del board 1
fx_usuario(4, 'boardUser');   // viewer del board 1
fx_usuario(5, 'boardUser');   // sin relación
fx_usuario(7, 'admin');       // admin de un proyecto con dueño: no entra solo por ser admin
fx_usuario(8, 'boardUser');   // manager del proyecto 10 sin membresía
fx_proyecto(10, 'P');
fx_manager(81, 10, 8);
fx_board(1, 10, 'A');
fx_membresia(31, 1, 10, 3, 'editor');
fx_membresia(41, 1, 10, 4, 'viewer');
fx_lista(1, 1, 'active');
fx_card(1, 1, 1, 'T1', 65536);
fx_card(2, 1, 1, 'T2', 131072);
fx_card(3, 1, 1, 'T3', 196608);

// ---- test_subir_imagen_genera_miniaturas ----
$r = fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'file', 'name' => 'Foto'], aj_subida('foto.jpg', "$IMG/foto.jpg"));
igual(200, $r->status, 'test_subir_imagen_genera_miniaturas: 200');
$item = $r->cuerpo['item'] ?? [];
$adjId = (string)($item['id'] ?? '');
$fila = q1('SELECT * FROM attachment WHERE id = ?', [$adjId]);
$data = json_decode((string)($fila['data'] ?? '{}'), true);
$dir = dir_uploaded_file('attachment', (string)($data['uploadedFileId'] ?? 'x'));
igual(['foto.jpg', 'image/jpeg', null], [$data['filename'] ?? null, $data['mimeType'] ?? null, $campo($data, 'encoding')], 'test_subir_imagen_genera_miniaturas: data guardada');
igual(['width' => 500, 'height' => 1000, 'thumbnailsExtension' => 'jpg'], $data['image'] ?? null, 'test_subir_imagen_genera_miniaturas: image con medidas ya derechas');
igual(filesize(__DIR__ . '/casos/img/foto.jpg'), $data['size'] ?? null, 'test_subir_imagen_genera_miniaturas: size en bytes');
ok(is_file("$dir/foto.jpg") && is_file("$dir/thumbnails/outside-360.jpg") && is_file("$dir/thumbnails/outside-720.jpg"), 'test_subir_imagen_genera_miniaturas: original y miniaturas en disco');
ok(!is_file("$dir/original.jpg"), 'test_subir_imagen_genera_miniaturas: no se guarda original.<ext> aparte');
igual('Foto', $item['name'] ?? null, 'test_subir_imagen_genera_miniaturas: name');
igual('1', $item['cardId'] ?? null, 'test_subir_imagen_genera_miniaturas: cardId');
igual('3', $item['creatorUserId'] ?? null, 'test_subir_imagen_genera_miniaturas: creatorUserId');
igual("http://t.test/attachments/$adjId/download/foto.jpg", $item['data']['url'] ?? null, 'test_subir_imagen_genera_miniaturas: url pública');
igual("http://t.test/attachments/$adjId/download/thumbnails/outside-360.jpg", $item['data']['thumbnailUrls']['outside360'] ?? null, 'test_subir_imagen_genera_miniaturas: outside360');
ok(!isset($item['data']['uploadedFileId']) && !isset($item['data']['filename']), 'test_subir_imagen_genera_miniaturas: sin datos internos');
igual(1, $cambios('attachmentCreate'), 'test_subir_imagen_genera_miniaturas: emite attachmentCreate');
igual(1, $cuenta('uploaded_file', "type = 'attachment' AND references_total = 1"), 'test_subir_imagen_genera_miniaturas: una uploaded_file');

// ---- test_primera_imagen_es_portada ----
igual($adjId, (string)qv('SELECT cover_attachment_id FROM card WHERE id = 1'), 'test_primera_imagen_es_portada: la primera imagen es la portada');
igual(1, $cambios('cardUpdate'), 'test_primera_imagen_es_portada: emite cardUpdate');
$r2 = fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'file', 'name' => 'Otra'], aj_subida('chico.png', "$IMG/chico.png"));
igual(200, $r2->status, 'test_primera_imagen_es_portada: segunda imagen 200');
igual($adjId, (string)qv('SELECT cover_attachment_id FROM card WHERE id = 1'), 'test_primera_imagen_es_portada: la segunda no pisa la portada');
$r3 = fx_llamar('POST', '/api/cards/2/attachments', 3, ['type' => 'file', 'name' => 'Texto'], aj_subida('nota.txt', null, "hola\n"));
igual(200, $r3->status, 'test_no_imagen_sin_portada: 200');
igual(null, $campo($r3->cuerpo['item']['data'] ?? [], 'image'), 'test_no_imagen_sin_portada: image null');
igual(null, $campo($r3->cuerpo['item']['data'] ?? [], 'thumbnailUrls'), 'test_no_imagen_sin_portada: thumbnailUrls null');
igual(null, qv('SELECT cover_attachment_id FROM card WHERE id = 2'), 'test_no_imagen_sin_portada: la tarjeta sigue sin portada');
$rSvg = fx_llamar('POST', '/api/cards/3/attachments', 3, ['type' => 'file', 'name' => 'Dibujo'], aj_subida('dibujo.svg', "$IMG/dibujo.svg"));
igual(null, $campo($rSvg->cuerpo['item']['data'] ?? [], 'image'), 'test_no_imagen_sin_portada: un SVG no genera miniaturas');
igual(null, qv('SELECT cover_attachment_id FROM card WHERE id = 3'), 'test_no_imagen_sin_portada: un SVG no es portada');

// ---- validaciones y permisos de la creación ----
$r = fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'link', 'name' => 'Sitio']);
igual(422, $r->status, 'test_link_sin_url_422: status');
igual('Url must be present', $r->cuerpo['message'] ?? null, 'test_link_sin_url_422: mensaje');
igual(400, fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'link', 'name' => 'S', 'url' => 'ftp://x.com/a'])->status, 'test_link_url_invalida_400');
igual(400, fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'otro', 'name' => 'S'])->status, 'test_tipo_invalido_400');
igual(400, fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'link'])->status, 'test_sin_name_400');
$r = fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'file', 'name' => 'x']);
igual(422, $r->status, 'test_file_sin_archivo_422: status');
igual('No file was uploaded', $r->cuerpo['message'] ?? null, 'test_file_sin_archivo_422: mensaje');
igual(403, fx_llamar('POST', '/api/cards/1/attachments', 4, ['type' => 'link', 'name' => 'x', 'url' => 'http://a.com'])->status, 'test_adjunto_viewer_403');
$r = fx_llamar('POST', '/api/cards/1/attachments', 5, ['type' => 'link', 'name' => 'x', 'url' => 'http://a.com']);
igual([404, 'Card not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_adjunto_ajeno_404');
$antes = $cuenta('attachment');

// ---- enlace ----
$r = fx_llamar('POST', '/api/cards/1/attachments', 3, ['type' => 'link', 'name' => 'Sitio', 'url' => 'https://Www.Ejemplo.COM/a?b=1', 'requestId' => 'r1']);
igual(200, $r->status, 'test_link_ok: 200');
$linkId = (string)($r->cuerpo['item']['id'] ?? '');
$d = json_decode((string)qv('SELECT data FROM attachment WHERE id = ?', [$linkId]), true);
igual(['url' => 'https://Www.Ejemplo.COM/a?b=1', 'hostname' => 'www.ejemplo.com'], $d, 'test_link_ok: data {url, hostname en minúsculas}');
igual('http://t.test/favicons/www.ejemplo.com.png', $r->cuerpo['item']['data']['faviconUrl'] ?? null, 'test_link_ok: faviconUrl');
igual(['item'], array_keys($r->cuerpo), 'test_link_ok: la respuesta es solo {item} (el requestId no vuelve, como Planka)');
igual($adjId, (string)qv('SELECT cover_attachment_id FROM card WHERE id = 1'), 'test_link_ok: un enlace no toca la portada');
igual(0, $cuenta('attachment', 'id = ? AND type <> ?', [$linkId, 'link']), 'test_link_ok: type link');
igual($antes + 1, $cuenta('attachment'), 'test_link_ok: una fila nueva');

// ---- test_presentar_igual_a_lectura ----
$lectura = fx_llamar('GET', '/api/boards/1', 3);
$deBoard = array_values(array_filter($lectura->cuerpo['included']['attachments'] ?? [], fn($a) => ($a['id'] ?? null) === $adjId))[0] ?? null;
igual($item, $deBoard, 'test_presentar_igual_a_lectura: el item del POST es el de GET /api/boards/:id');
$deLink = array_values(array_filter($lectura->cuerpo['included']['attachments'] ?? [], fn($a) => ($a['id'] ?? null) === $linkId))[0] ?? null;
igual($r->cuerpo['item'], $deLink, 'test_presentar_igual_a_lectura: lo mismo para un enlace');

// ---- descarga ----
$d = fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", 3);
ok($d instanceof RespuestaArchivo, 'test_descarga_miembro_200: sirve el archivo');
if ($d instanceof RespuestaArchivo) {
    igual('image/jpeg', $d->mime, 'test_descarga_miembro_200: mime guardado');
    igual(true, $d->enLinea, 'test_descarga_miembro_200: imagen raster en línea');
    igual('private, max-age=86400, no-transform', $d->cache, 'test_descarga_miembro_200: Cache-Control');
    igual("$dir/foto.jpg", $d->ruta, 'test_descarga_miembro_200: ruta en private/attachments');
}
$h = fx_llamar('GET', "/attachments/$adjId/download/cualquier-cosa.txt", 4);
ok($h instanceof RespuestaArchivo && $h->ruta === "$dir/foto.jpg", 'test_descarga_nombre_de_la_url_se_ignora: usa el nombre guardado, viewer también');
ok(fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", 8) instanceof RespuestaArchivo, 'test_descarga_manager_sin_membresia: manager del proyecto');
$m = fx_llamar('GET', "/attachments/$adjId/download/thumbnails/outside-360.jpg", 3);
ok($m instanceof RespuestaArchivo && $m->ruta === "$dir/thumbnails/outside-360.jpg" && $m->enLinea && $m->mime === 'image/jpeg', 'test_miniatura_miembro_200: outside-360');
ok(fx_llamar('GET', "/attachments/$adjId/download/thumbnails/outside-720.jpg", 3) instanceof RespuestaArchivo, 'test_miniatura_miembro_200: outside-720');
foreach (["/attachments/$adjId/download/thumbnails/outside-360.png", "/attachments/$adjId/download/thumbnails/outside-100.jpg",
          "/attachments/$adjId/download/thumbnails/original.jpg", "/attachments/{$r3->cuerpo['item']['id']}/download/thumbnails/outside-360.txt"] as $malo) {
    $x = fx_llamar('GET', $malo, 3);
    igual(404, $x instanceof RespuestaApi ? $x->status : 200, "test_miniatura_invalida_404: $malo");
}
$x = fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", 5);
igual([404, 'File attachment not found'], [$x instanceof RespuestaApi ? $x->status : 200, $x->cuerpo['message'] ?? null], 'test_descarga_ajeno_404: sin relación');
$x = fx_llamar('GET', "/attachments/$adjId/download/thumbnails/outside-360.jpg", 5);
igual(404, $x instanceof RespuestaApi ? $x->status : 200, 'test_descarga_ajeno_404: miniatura');
$x = fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", null);
igual(401, $x instanceof RespuestaApi ? $x->status : 200, 'test_descarga_sin_credenciales_401');
$x = fx_llamar('GET', "/attachments/$linkId/download/x", 3);
igual([404, 'File attachment not found'], [$x instanceof RespuestaApi ? $x->status : 200, $x->cuerpo['message'] ?? null], 'test_descarga_link_404: un enlace no se descarga');
$x = fx_llamar('GET', '/attachments/99999999/download/x', 3);
igual(404, $x instanceof RespuestaApi ? $x->status : 200, 'test_descarga_inexistente_404');
// Admin: entra a proyectos compartidos; en uno con dueño hace falta ser manager o miembro.
ok(fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", 1) instanceof RespuestaArchivo, 'test_descarga_admin_proyecto_compartido: 200');
q('UPDATE project SET owner_project_manager_id = 81 WHERE id = 10');
$x = fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", 7);
igual(404, $x instanceof RespuestaApi ? $x->status : 200, 'test_descarga_admin_proyecto_con_dueno_404');
q('UPDATE project SET owner_project_manager_id = NULL WHERE id = 10');
// Archivo borrado del disco con la fila viva: 404.
$tmpMover = "$dir/foto.jpg.bak";
rename("$dir/foto.jpg", $tmpMover);
$x = fx_llamar('GET', "/attachments/$adjId/download/foto.jpg", 3);
igual(404, $x instanceof RespuestaApi ? $x->status : 200, 'test_descarga_archivo_perdido_404');
rename($tmpMover, "$dir/foto.jpg");

// ---- test_svg_se_descarga / test_pdf_en_linea / HTML ----
$svgId = (string)$rSvg->cuerpo['item']['id'];
q("UPDATE attachment SET data = JSON_SET(data, '$.mimeType', 'image/svg+xml') WHERE id = ?", [$svgId]);
$x = fx_llamar('GET', "/attachments/$svgId/download/dibujo.svg", 3);
ok($x instanceof RespuestaArchivo && $x->enLinea === false && $x->mime === 'image/svg+xml', 'test_svg_se_descarga: enLinea=false aunque el mime sea image/svg+xml');
$cab = $x instanceof RespuestaArchivo ? cabeceras_archivo($x, 1) : [];
ok(str_starts_with($cab['Content-Disposition'] ?? '', 'attachment;'), 'test_svg_se_descarga: Content-Disposition attachment');
$rHtml = fx_llamar('POST', '/api/cards/2/attachments', 3, ['type' => 'file', 'name' => 'Pagina'], aj_subida('p.html', null, '<html><script>alert(1)</script></html>'));
$x = fx_llamar('GET', '/attachments/' . $rHtml->cuerpo['item']['id'] . '/download/p.html', 3);
ok($x instanceof RespuestaArchivo && $x->enLinea === false, 'test_html_se_descarga: enLinea=false');
$rPdf = fx_llamar('POST', '/api/cards/2/attachments', 3, ['type' => 'file', 'name' => 'Doc'], aj_subida('doc.pdf', null, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"));
$x = fx_llamar('GET', '/attachments/' . $rPdf->cuerpo['item']['id'] . '/download/doc.pdf', 3);
ok($x instanceof RespuestaArchivo && $x->enLinea === true && $x->mime === 'application/pdf', 'test_pdf_en_linea: application/pdf en línea');
q("UPDATE attachment SET data = JSON_SET(data, '$.mimeType', 'image/png') WHERE id = ?", [(string)$r3->cuerpo['item']['id']]);
$x = fx_llamar('GET', '/attachments/' . $r3->cuerpo['item']['id'] . '/download/nota.txt', 3);
ok($x instanceof RespuestaArchivo && $x->enLinea === false, 'test_mime_de_imagen_sin_image_se_descarga: un "image/png" sin miniaturas no va en línea');

// ---- actualizar ----
$r = fx_llamar('PATCH', "/api/attachments/$adjId", 3, ['name' => 'Renombrada']);
igual(200, $r->status, 'test_adjunto_actualizar: 200');
igual('Renombrada', $r->cuerpo['item']['name'] ?? null, 'test_adjunto_actualizar: name');
igual($adjId, $r->cuerpo['item']['id'] ?? null, 'test_adjunto_actualizar: id');
igual(1, $cambios('attachmentUpdate'), 'test_adjunto_actualizar: emite attachmentUpdate');
igual(400, fx_llamar('PATCH', "/api/attachments/$adjId", 3, ['name' => ''])->status, 'test_adjunto_actualizar: name vacío 400');
igual(403, fx_llamar('PATCH', "/api/attachments/$adjId", 4, ['name' => 'x'])->status, 'test_adjunto_actualizar: viewer 403');
$x = fx_llamar('PATCH', "/api/attachments/$adjId", 5, ['name' => 'x']);
igual([404, 'Attachment not found'], [$x->status, $x->cuerpo['message'] ?? null], 'test_adjunto_actualizar: ajeno 404');
igual(404, fx_llamar('PATCH', '/api/attachments/99999999', 3, ['name' => 'x'])->status, 'test_adjunto_actualizar: inexistente 404');

// ---- test_borrar_portada ----
igual(403, fx_llamar('DELETE', "/api/attachments/$adjId", 4)->status, 'test_borrar_adjunto: viewer 403');
igual('Attachment not found', fx_llamar('DELETE', "/api/attachments/$adjId", 5)->cuerpo['message'] ?? null, 'test_borrar_adjunto: ajeno 404');
$antesCard = $cambios('cardUpdate');
$r = fx_llamar('DELETE', "/api/attachments/$adjId", 3);
igual(200, $r->status, 'test_borrar_portada: 200');
igual($adjId, $r->cuerpo['item']['id'] ?? null, 'test_borrar_portada: devuelve el adjunto');
igual(null, qv('SELECT cover_attachment_id FROM card WHERE id = 1'), 'test_borrar_portada: cover_attachment_id en null');
igual($antesCard + 1, $cambios('cardUpdate'), 'test_borrar_portada: emite cardUpdate');
igual(1, $cambios('attachmentDelete'), 'test_borrar_portada: emite attachmentDelete');
igual(0, $cuenta('attachment', 'id = ?', [$adjId]), 'test_borrar_portada: fila borrada');
ok(!is_dir($dir), 'test_borrar_portada: carpeta del archivo borrada');
igual(0, $cuenta('uploaded_file', 'id = ?', [$data['uploadedFileId']]), 'test_borrar_portada: uploaded_file liberada');
igual(404, fx_llamar('DELETE', "/api/attachments/$adjId", 3)->status, 'test_borrar_adjunto: segundo borrado 404');
// Borrar un adjunto que no es la portada no toca la portada ni el evento de tarjeta.
$otroId = (string)$r2->cuerpo['item']['id'];
$antesCard = $cambios('cardUpdate');
igual(200, fx_llamar('DELETE', "/api/attachments/$otroId", 3)->status, 'test_borrar_no_portada: 200');
igual($antesCard, $cambios('cardUpdate'), 'test_borrar_no_portada: sin cardUpdate');
igual(200, fx_llamar('DELETE', "/api/attachments/$linkId", 3)->status, 'test_borrar_link: 200');

// ---- borrar_tarjetas: el disco se toca solo después del commit ----
$rr = fx_llamar('POST', '/api/cards/3/attachments', 3, ['type' => 'file', 'name' => 'Foto'], aj_subida('chico.png', "$IMG/chico.png"));
$aid = (string)$rr->cuerpo['item']['id'];
$ufid = (string)json_decode((string)qv('SELECT data FROM attachment WHERE id = ?', [$aid]), true)['uploadedFileId'];
$dirR = dir_uploaded_file('attachment', $ufid);
ok(is_dir($dirR), 'test_rollback_deja_archivos: la carpeta existe antes');
$dentro = null;
try {
    en_transaccion(function () use (&$dentro, $dirR) {
        borrar_tarjetas(['3']);
        $dentro = is_dir($dirR);   // dentro de la transacción todavía no se borra nada del disco
        throw new RuntimeException('fallo posterior');
    });
} catch (RuntimeException) {
}
igual(true, $dentro, 'test_rollback_deja_archivos: dentro de la transacción la carpeta sigue');
ok(is_dir($dirR) && is_file("$dirR/chico.png"), 'test_rollback_deja_archivos: tras el rollback los archivos siguen en disco');
igual(1, $cuenta('attachment', 'id = ?', [$aid]), 'test_rollback_deja_archivos: la fila del adjunto sigue');
igual(1, (int)qv('SELECT references_total FROM uploaded_file WHERE id = ?', [$ufid]), 'test_rollback_deja_archivos: references_total vuelve a 1');
igual(1, $cuenta('card', 'id = 3'), 'test_rollback_deja_archivos: la tarjeta sigue');
// Tras un rollback no queda nada pendiente: un commit posterior no borra esa carpeta.
en_transaccion(fn() => null);
ok(is_dir($dirR), 'test_rollback_deja_archivos: un commit posterior no borra lo del rollback');
// Con commit, la carpeta se va después.
en_transaccion(function () use (&$dentro, $dirR) {
    borrar_tarjetas(['3']);
    $dentro = is_dir($dirR);
});
igual(true, $dentro, 'test_commit_borra_archivos: dentro de la transacción todavía existe');
ok(!is_dir($dirR), 'test_commit_borra_archivos: tras el commit la carpeta se borró');
igual(0, $cuenta('uploaded_file', 'id = ?', [$ufid]), 'test_commit_borra_archivos: uploaded_file borrada');
// Fuera de una transacción se borra en el momento.
$ufid2 = crear_uploaded_file('attachment', 'text/plain', 1);
mkdir(dir_uploaded_file('attachment', $ufid2), 0775, true);
soltar_uploaded_file($ufid2);
ok(!is_dir(dir_uploaded_file('attachment', $ufid2)), 'test_soltar_fuera_de_transaccion: borra en el momento');


// ---- arrastre T24: una imagen llamada exactamente "thumbnails" no choca con la carpeta de miniaturas ----
$r = fx_llamar('POST', '/api/cards/2/attachments', 3, ['type' => 'file', 'name' => 'Rara'], aj_subida('thumbnails', "$IMG/foto.jpg"));
igual(200, $r->status, 'test_adjunto_llamado_thumbnails: 200, no 500');
$dataT = json_decode((string)qv('SELECT data FROM attachment WHERE id = ?', [(string)($r->cuerpo['item']['id'] ?? '0')]), true);
igual('thumbnails_', $dataT['filename'] ?? null, 'test_adjunto_llamado_thumbnails: se guarda como thumbnails_');
ok(is_file(dir_uploaded_file('attachment', (string)($dataT['uploadedFileId'] ?? 'x')) . '/thumbnails_')
    && is_dir(dir_uploaded_file('attachment', (string)($dataT['uploadedFileId'] ?? 'x')) . '/thumbnails'),
    'test_adjunto_llamado_thumbnails: el archivo y la carpeta de miniaturas conviven');
$r = fx_llamar('GET', '/attachments/' . ($r->cuerpo['item']['id'] ?? '0') . '/download/thumbnails_', 3);
ok($r instanceof RespuestaArchivo, 'test_adjunto_llamado_thumbnails: se descarga');

aj_borrar_dir($DATOS);
