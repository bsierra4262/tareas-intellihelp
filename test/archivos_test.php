<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/archivos.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Archivos: subidas, miniaturas con GD, uploaded_file y rutas públicas protegidas.
// ============================================================

$IMG = __DIR__ . '/casos/img';
$DATOS = sys_get_temp_dir() . '/tareas_test_datos_' . getmypid();
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS . '/'];

function ar_borrar_dir(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $e) {
        if ($e === '.' || $e === '..') { continue; }
        is_dir("$d/$e") ? ar_borrar_dir("$d/$e") : unlink("$d/$e");
    }
    rmdir($d);
}
function ar_contar(string $d): int {
    return is_dir($d) ? count(array_diff(scandir($d), ['.', '..'])) : 0;
}
/** Copia un caso a un temporal (recibir_subida puede borrarlo); con $contenido crea uno con ese texto. */
function ar_copia(string $origen, ?string $contenido = null): string {
    $t = tempnam(sys_get_temp_dir(), 'ar');
    $contenido === null ? copy($origen, $t) : file_put_contents($t, $contenido);
    return $t;
}

$VARIANTES = ['cover-180' => [180, 180, 'cover'], 'outside-360' => [360, 360, 'outside'], 'outside-720' => [720, 720, 'outside']];
ar_borrar_dir($DATOS);
q('DELETE FROM uploaded_file');
q('DELETE FROM api_uso');

// ---- procesar_imagen ----
$d = "$DATOS/p1";
$r = procesar_imagen("$IMG/chico.png", $d, $VARIANTES);
igual(['width' => 10, 'height' => 10, 'ext' => 'png'], $r, 'imagen_ok: ancho, alto y extensión');
ok(is_file("$d/original.png") && is_file("$d/cover-180.png"), 'imagen_ok: crea original.png y cover-180.png');
$g = getimagesize("$d/outside-360.png");
igual(10, $g[0], 'imagen_ok: no agranda (outside-360 sigue en 10 px)');

$d = "$DATOS/p2";
$r = procesar_imagen("$IMG/foto.jpg", $d, $VARIANTES);
igual(['width' => 500, 'height' => 1000, 'ext' => 'jpg'], $r, 'jpeg_rotado: EXIF 6 da 500x1000');
igual(360, getimagesize("$d/outside-360.jpg")[0], 'jpeg_rotado: outside-360 mide 360 de ancho');
igual([180, 180], array_slice(getimagesize("$d/cover-180.jpg"), 0, 2), 'jpeg_rotado: cover-180 es cuadrada');
$og = getimagesize("$d/original.jpg");
igual([500, 1000], [$og[0], $og[1]], 'jpeg_rotado: el original ya viene derecho');

$d = "$DATOS/p3";
$r = procesar_imagen("$IMG/chico.png", $d, ['outside-360' => [360, 360, 'outside']], 'webp');
igual('webp', $r['ext'] ?? null, 'extension forzada se respeta');
ok(is_file("$d/original.webp") && is_file("$d/outside-360.webp"), 'extension forzada: archivos .webp');

igual(null, procesar_imagen("$IMG/falso.png", "$DATOS/p4", $VARIANTES), 'imagen_falsa: falso.png da null');
ok(ar_contar("$DATOS/p4") === 0, 'imagen_falsa: no deja archivos');
igual(null, procesar_imagen("$IMG/dibujo.svg", "$DATOS/p5", $VARIANTES), 'svg_no_es_imagen: da null');

// ---- recibir_subida ----
$t = ar_copia("$IMG/falso.png");
$GLOBALS['_archivos_request'] = ['file' => ['tmp_name' => $t, 'name' => 'falso.png', 'size' => filesize($t), 'error' => 0]];
$s = recibir_subida();
ok(in_array($s['mime'], ['text/x-php', 'text/plain'], true), 'imagen_falsa: el mime sale del contenido (' . $s['mime'] . ')');
igual('falso.png', $s['nombre'], 'recibir_subida: nombre');
igual(14, $s['tamano'], 'recibir_subida: tamaño');
@unlink($t);

$t = ar_copia("$IMG/chico.png");
$GLOBALS['_archivos_request'] = ['file' => ['tmp_name' => $t, 'name' => 'chico.png', 'size' => filesize($t), 'error' => 0]];
igual('image/png', recibir_subida()['mime'], 'recibir_subida: png real');
@unlink($t);

$GLOBALS['_archivos_request'] = null;
$_FILES = [];
try { recibir_subida(); ok(false, 'sin archivo da 422'); }
catch (RespuestaApi $e) {
    igual([422, 'E_UNPROCESSABLE_ENTITY', 'No file was uploaded'], [$e->status, $e->cuerpo['code'], $e->cuerpo['message']], 'sin archivo: 422 No file was uploaded');
}
$GLOBALS['_archivos_request'] = ['file' => ['tmp_name' => '', 'name' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE]];
try { recibir_subida(); ok(false, 'error de subida da 422'); }
catch (RespuestaApi $e) { igual(422, $e->status, 'error de subida: 422'); }

// ---- subida demasiado grande ----
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS, 'subidas' => ['max_bytes' => 1000]];
$antes = (int)qv('SELECT COUNT(*) FROM uploaded_file');
$dirAntes = ar_contar($DATOS);
$t = ar_copia('', str_repeat('a', 2000));
$GLOBALS['_archivos_request'] = ['file' => ['tmp_name' => $t, 'name' => 'grande.bin', 'size' => 2000, 'error' => 0]];
try { recibir_subida(); ok(false, 'subida grande da 422'); }
catch (RespuestaApi $e) {
    igual(422, $e->status, 'subida_demasiado_grande: 422');
    igual('E_UNPROCESSABLE_ENTITY', $e->cuerpo['code'], 'subida_demasiado_grande: código');
}
igual($antes, (int)qv('SELECT COUNT(*) FROM uploaded_file'), 'subida_demasiado_grande: no queda fila en uploaded_file');
igual($dirAntes, ar_contar($DATOS), 'subida_demasiado_grande: no queda nada en datos_dir');
ok(!file_exists($t), 'subida_demasiado_grande: se borra el temporal');
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS . '/'];
igual(26214400, SUBIDA_MAX_BYTES_DEFECTO, 'máximo por defecto 25 MB');

// ---- nombre_seguro ----
igual('etc_passwd', nombre_seguro('../../etc/passwd'), 'nombre_seguro: sin / ni ..');
$n = nombre_seguro(str_repeat('x', 300) . '.pdf');
ok(strlen($n) <= 128 && str_ends_with($n, '.pdf'), 'nombre_seguro: 300 caracteres termina en .pdf y mide <= 128');
$n = nombre_seguro(str_repeat('ñ', 100) . '.pdf');
ok(strlen($n) <= 128 && str_ends_with($n, '.pdf') && mb_check_encoding($n, 'UTF-8'), 'nombre_seguro: corta sin partir un carácter UTF-8');
igual('a_b_c.txt', nombre_seguro('a:b*c.txt'), 'nombre_seguro: reemplaza reservados');
igual('archivo', nombre_seguro('..'), 'nombre_seguro: nombre vacío da "archivo"');
ok(!preg_match('/[\x00-\x1f]/', nombre_seguro("a\x00b\x1fc.txt")), 'nombre_seguro: sin controles');

// ---- uploaded_file ----
$id = crear_uploaded_file('attachment', 'text/plain', 5);
ok((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id), 'crear_uploaded_file: id UUID v4');
$f = q1('SELECT * FROM uploaded_file WHERE id = ?', [$id]);
igual([1, 'attachment', 'text/plain', 5], [(int)$f['references_total'], $f['type'], $f['mime_type'], (int)$f['size']], 'crear_uploaded_file: fila');
try { crear_uploaded_file('otro', null, 1); ok(false, 'tipo inválido'); } catch (InvalidArgumentException) { ok(true, 'crear_uploaded_file: tipo inválido tira'); }

$dir = dir_uploaded_file('attachment', $id);
mkdir($dir, 0775, true);
file_put_contents("$dir/x.txt", 'hola');
q('UPDATE uploaded_file SET references_total = 2 WHERE id = ?', [$id]);
soltar_uploaded_file($id);
igual(1, (int)qv('SELECT references_total FROM uploaded_file WHERE id = ?', [$id]), 'soltar_borra_en_cero: 2 a 1 resta');
ok(is_dir($dir), 'soltar_borra_en_cero: con 1 referencia la carpeta sigue');
soltar_uploaded_file($id);
igual(0, (int)qv('SELECT COUNT(*) FROM uploaded_file WHERE id = ?', [$id]), 'soltar_borra_en_cero: en 0 se borra la fila');
ok(!is_dir($dir), 'soltar_borra_en_cero: en 0 se borra la carpeta');
soltar_uploaded_file($id);
ok(true, 'soltar de un id inexistente no tira');

// ---- rutas ----
q('DELETE FROM user_account');
fx_usuario(1);
$uuid = '12345678-1234-4234-8234-123456789abc';
$r = fx_llamar('GET', "/user-avatars/$uuid/original.png", null);
igual(401, $r->status ?? null, 'avatar_sin_sesion_401');
$r = fx_llamar('GET', "/user-avatars/$uuid/original.png", 1);
igual(404, $r->status ?? null, 'avatar_inexistente_404');
igual(false, isset($r->cuerpo['message']), 'avatar_inexistente_404: sin mensaje (404 pelado)');
$r = fx_llamar('GET', '/favicons/nada.png', 1);
igual(404, $r->status ?? null, 'favicon inexistente 404');

mkdir("$DATOS/protected/user-avatars/$uuid", 0775, true);
copy("$IMG/chico.png", "$DATOS/protected/user-avatars/$uuid/cover-180.png");
$r = fx_llamar('GET', "/user-avatars/$uuid/cover-180.png", 1);
ok($r instanceof RespuestaArchivo, 'avatar existente: se sirve el archivo');
if ($r instanceof RespuestaArchivo) {
    igual(['image/png', true, 'private, max-age=31536000, immutable'], [$r->mime, $r->enLinea, $r->cache], 'avatar: mime, en línea y caché');
}
$r = fx_llamar('GET', "/user-avatars/$uuid/..%2f..%2fx.png", 1);
igual(404, $r->status ?? null, 'nombre con barras: 404');
$r = fx_llamar('GET', '/user-avatars/no-es-uuid/original.png', 1);
igual(404, $r->status ?? null, 'archivoId que no es UUID: 404');
$r = fx_llamar('GET', "/user-avatars/$uuid/Original.PNG", 1);
igual(404, $r->status ?? null, 'nombre en mayúsculas: 404');
mkdir("$DATOS/protected/background-images/$uuid", 0775, true);
copy("$IMG/chico.png", "$DATOS/protected/background-images/$uuid/original.png");
$r = fx_llamar('GET', "/background-images/$uuid/original.png", 1);
ok($r instanceof RespuestaArchivo, 'fondo existente: se sirve');
mkdir("$DATOS/protected/favicons", 0775, true);
copy("$IMG/chico.png", "$DATOS/protected/favicons/ejemplo.com.png");
$r = fx_llamar('GET', '/favicons/ejemplo.com.png', 1);
ok($r instanceof RespuestaArchivo, 'favicon existente: se sirve');
$r = fx_llamar('GET', '/favicons/..x.png', 1);
igual(404, $r->status ?? null, 'favicon con .. : 404');
$r = fx_llamar('GET', '/favicons/.oculto.png', 1);
igual(404, $r->status ?? null, 'favicon con punto inicial: 404');
$r = fx_llamar('GET', "/user-avatars/$uuid/a.b.png", 1);
igual(404, $r->status ?? null, 'avatar con puntos en el nombre: 404 (regex estricto)');
$r = fx_llamar('GET', '/favicons/chico.png', null);
igual(401, $r->status ?? null, 'favicon sin sesión 401');

// ---- cabeceras de un archivo servido ----
$h = cabeceras_archivo(new RespuestaArchivo("$IMG/chico.png", 'image/png', false, 'private, max-age=60', 'a "b".png'), 98);
igual('image/png', $h['Content-Type'], 'cabeceras: Content-Type');
igual("sandbox; default-src 'none'; frame-ancestors 'none'", $h['Content-Security-Policy'], 'cabeceras: CSP con sandbox');
igual('nosniff', $h['X-Content-Type-Options'], 'cabeceras: nosniff');
ok(str_starts_with($h['Content-Disposition'] ?? '', 'attachment'), 'cabeceras: attachment cuando no es en línea');
ok(!str_contains($h['Content-Disposition'], '"b"'), 'cabeceras: el nombre no rompe las comillas');
$h = cabeceras_archivo(new RespuestaArchivo("$IMG/chico.png", 'image/png', true, 'x'), 98);
ok(!isset($h['Content-Disposition']), 'cabeceras: en línea sin Content-Disposition');

// ---- límite efectivo y cuerpo descartado por post_max_size (Task 11) ----
igual(8388608, ini_a_bytes('8M'), 'ini_a_bytes: 8M');
igual(2048, ini_a_bytes('2k'), 'ini_a_bytes: 2k');
igual(1073741824, ini_a_bytes('1G'), 'ini_a_bytes: 1G');
igual(0, ini_a_bytes('-1'), 'ini_a_bytes: -1 = sin límite');
igual(8388608, limite_subida(26214400, '40M', '8M'), 'limite_subida: el menor (post_max_size)');
igual(2097152, limite_subida(26214400, '2M', '8M'), 'limite_subida: el menor (upload_max_filesize)');
igual(1000, limite_subida(1000, '2M', '0'), 'limite_subida: config menor; post_max_size 0 no cuenta');
$multi = ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'];
ok(subida_truncada($multi + ['CONTENT_LENGTH' => '9000000'], [], [], 8388608), 'truncada: CONTENT_LENGTH > post_max_size');
ok(subida_truncada($multi + ['CONTENT_LENGTH' => '100'], [], [], 8388608), 'truncada: multipart con cuerpo y sin nada');
ok(!subida_truncada($multi + ['CONTENT_LENGTH' => '100'], ['file' => []], [], 8388608), 'truncada: con archivos, no');
ok(!subida_truncada(['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '100'], [], [], 8388608), 'truncada: JSON chico, no');
ok(!subida_truncada([], [], [], 8388608), 'truncada: sin cuerpo, no');
// Un request real (no simulado) con el cuerpo descartado: 422 con el límite efectivo, antes de validar "type".
$servidorAntes = $_SERVER;
$_SERVER = $multi + ['CONTENT_LENGTH' => '999999999999', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/cards/1/attachments'];
$GLOBALS['_archivos_request'] = null;
unset($GLOBALS['_cuerpo_request']);
try {
    exigir_subida_completa();
    ok(false, 'exigir_subida_completa: debía cortar');
} catch (RespuestaApi $r) {
    igual(422, $r->status, 'exigir_subida_completa: 422');
    igual('Upload limit of ' . subida_limite_efectivo() . ' bytes exceeded', $r->cuerpo['message'] ?? null, 'exigir_subida_completa: mensaje con el límite efectivo');
}
$_SERVER = $servidorAntes;

ar_borrar_dir($DATOS);
unset($GLOBALS['_config_app'], $GLOBALS['_archivos_request']);
