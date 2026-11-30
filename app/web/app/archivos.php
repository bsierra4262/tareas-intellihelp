<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

// ============================================================
//  Archivos subidos: recepción, miniaturas con GD, filas de uploaded_file y
//  rutas de archivos públicos (avatares, fondos, favicons) con sesión.
//  Los archivos viven FUERA del webroot, en datos_dir, con las carpetas de Planka:
//    protected/user-avatars/<id>/  protected/background-images/<id>/  protected/favicons/
//    private/attachments/<id>/
//  y se sirven por PHP (RespuestaArchivo -> emitir_archivo).
// ============================================================

const SUBIDA_MAX_BYTES_DEFECTO = 26214400;   // 25 MB
const IMAGEN_MAX_PROCESAR = 26214400;        // no se abre con GD una imagen de más bytes que esto
const IMAGEN_MAX_PIXELES = 25000000;         // ni una de más píxeles (la memoria de GD sale de acá)
const NOMBRE_MAX_BYTES = 128;
const CACHE_ARCHIVO_PUBLICO = 'private, max-age=31536000, immutable';

/** Carpeta raíz de los archivos subidos, sin barra final. */
function datos_dir(): string {
    $d = rtrim((string)(config_app()['datos_dir'] ?? ''), '/\\');
    if ($d === '') { throw new RuntimeException('datos_dir no está configurado'); }
    return $d;
}

/** Carpeta en disco de un uploaded_file (la misma estructura que Planka). */
function dir_uploaded_file(string $tipo, string $id): string {
    $sub = match ($tipo) {
        'userAvatar' => 'protected/user-avatars',
        'backgroundImage' => 'protected/background-images',
        'attachment' => 'private/attachments',
        default => throw new InvalidArgumentException("Tipo de uploaded_file inválido: $tipo"),
    };
    return datos_dir() . "/$sub/$id";
}

/** Máximo de bytes por subida (config subidas.max_bytes o 25 MB). */
function subida_max_bytes(): int {
    $m = (int)(config_app()['subidas']['max_bytes'] ?? 0);
    return $m > 0 ? $m : SUBIDA_MAX_BYTES_DEFECTO;
}

/** Valor de php.ini con sufijo K/M/G a bytes ('8M' -> 8388608). 0 o negativo = sin límite. */
function ini_a_bytes(string $v): int {
    $v = trim($v);
    if (!preg_match('/^(-?\d+)\s*([kmg]?)/i', $v, $m)) { return 0; }
    $n = max(0, (int)$m[1]);
    return match (strtolower($m[2])) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
}

/** Límite efectivo: el menor de subidas.max_bytes, upload_max_filesize y post_max_size (los de php.ini sin límite no cuentan). Pura. */
function limite_subida(int $config, string $uploadMax, string $postMax): int {
    $limites = array_filter([$config, ini_a_bytes($uploadMax), ini_a_bytes($postMax)], fn($x) => $x > 0);
    return $limites === [] ? SUBIDA_MAX_BYTES_DEFECTO : min($limites);
}

/** Máximo de bytes que de verdad acepta una subida (para el mensaje de error y para el cliente). */
function subida_limite_efectivo(): int {
    return limite_subida(subida_max_bytes(), (string)ini_get('upload_max_filesize'), (string)ini_get('post_max_size'));
}

/**
 * ¿PHP descartó el cuerpo por pasar post_max_size? Entonces $_POST y $_FILES llegan vacíos y el pedido parecería
 * "sin parámetros". Pasa si CONTENT_LENGTH supera post_max_size, o si un multipart con cuerpo llegó sin nada. Pura.
 */
function subida_truncada(array $server, array $files, array $post, int $postMax): bool {
    $largo = (int)($server['CONTENT_LENGTH'] ?? 0);
    if ($largo <= 0) { return false; }
    if ($postMax > 0 && $largo > $postMax) { return true; }
    $multipart = stripos((string)($server['CONTENT_TYPE'] ?? ''), 'multipart/form-data') !== false;
    return $multipart && $files === [] && $post === [];
}

/** 422 "Upload limit of N bytes exceeded" si el cuerpo se descartó por grande (sólo con un request real, no en tests). */
function exigir_subida_completa(): void {
    $simulada = array_key_exists('_archivos_request', $GLOBALS) && $GLOBALS['_archivos_request'] !== null;
    if ($simulada || is_array($GLOBALS['_cuerpo_request'] ?? null)) { return; }
    if (subida_truncada($_SERVER, $_FILES, $_POST, ini_a_bytes((string)ini_get('post_max_size')))) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Upload limit of ' . subida_limite_efectivo() . ' bytes exceeded');
    }
}

// ------------------------------------------------------------
//  Recepción
// ------------------------------------------------------------

/**
 * Lee la subida del campo $campo ($_FILES; en los tests $GLOBALS['_archivos_request']).
 * El mime sale del contenido (finfo), nunca de la extensión ni de lo que diga el cliente.
 * @return array{tmp:string,nombre:string,tamano:int,mime:?string}
 */
function recibir_subida(string $campo = 'file'): array {
    exigir_subida_completa();
    $simulada = array_key_exists('_archivos_request', $GLOBALS) && $GLOBALS['_archivos_request'] !== null;
    $f = $simulada ? ($GLOBALS['_archivos_request'][$campo] ?? null) : ($_FILES[$campo] ?? null);
    if (!is_array($f) || is_array($f['tmp_name'] ?? null)) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'No file was uploaded');
    }
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    $tmp = (string)($f['tmp_name'] ?? '');
    if ($err === UPLOAD_ERR_NO_FILE) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'No file was uploaded');
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Upload limit of ' . subida_limite_efectivo() . ' bytes exceeded');
    }
    if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp) || (!$simulada && !is_uploaded_file($tmp))) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'No file was uploaded');
    }
    $tamano = (int)filesize($tmp);
    if ($tamano > subida_max_bytes()) {
        @unlink($tmp);
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Upload limit of ' . subida_limite_efectivo() . ' bytes exceeded');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    return [
        'tmp' => $tmp,
        'nombre' => nombre_seguro((string)($f['name'] ?? '')),
        'tamano' => $tamano,
        'mime' => $mime === false ? null : $mime,
    ];
}

/** Nombre de archivo sin caracteres reservados ni controles, sin '..', de hasta 128 bytes y con su extensión. */
function nombre_seguro(string $nombre): string {
    $nombre = preg_replace('/[\x00-\x1f\x7f]/', '', $nombre) ?? '';
    $nombre = preg_replace('#[/\\\\:*?"<>|]+#', '_', $nombre) ?? '';
    $nombre = str_replace('..', '', $nombre);
    $nombre = trim($nombre, " ._");
    if ($nombre === '') { return 'archivo'; }
    if (strlen($nombre) > NOMBRE_MAX_BYTES) {
        $ext = '';
        $punto = strrpos($nombre, '.');
        if ($punto !== false && $punto > 0 && strlen($nombre) - $punto <= 16) { $ext = substr($nombre, $punto); }
        $base = substr($nombre, 0, $punto !== false && $ext !== '' ? $punto : strlen($nombre));
        $cabe = NOMBRE_MAX_BYTES - strlen($ext);
        $base = mb_strcut($base, 0, $cabe, 'UTF-8');   // no parte un carácter multibyte
        $nombre = $base . $ext;
    }
    return $nombre;
}

// ------------------------------------------------------------
//  uploaded_file
// ------------------------------------------------------------

/** UUID v4. */
function uuid_v4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}

/** Crea la fila de uploaded_file (references_total=1) y devuelve su id (UUID v4). */
function crear_uploaded_file(string $tipo, ?string $mime, int $tamano): string {
    if (!in_array($tipo, ['userAvatar', 'backgroundImage', 'attachment'], true)) {
        throw new InvalidArgumentException("Tipo de uploaded_file inválido: $tipo");
    }
    $id = uuid_v4();
    q('INSERT INTO uploaded_file (id, references_total, created_at, updated_at, type, mime_type, size)
       VALUES (?, 1, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), ?, ?, ?)', [$id, $tipo, $mime, $tamano]);
    return $id;
}

/** Resta una referencia; al llegar a 0 borra la fila y su carpeta en disco (la carpeta, tras el commit si hay transacción). */
function soltar_uploaded_file(string $id): void {
    if (!preg_match('/^[0-9a-f-]{36}$/', $id)) { return; }   // nunca se arma una ruta con un id raro
    q('UPDATE uploaded_file SET references_total = references_total - 1, updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$id]);
    $f = q1('SELECT type, references_total FROM uploaded_file WHERE id = ?', [$id]);
    if ($f === null || (int)$f['references_total'] > 0) { return; }
    q('DELETE FROM uploaded_file WHERE id = ? AND references_total <= 0', [$id]);
    $dir = dir_uploaded_file((string)$f['type'], $id);
    tras_commit(fn() => borrar_directorio($dir));
}

/** Borra una carpeta con todo su contenido (no sigue enlaces simbólicos). */
function borrar_directorio(string $dir): void {
    if (is_link($dir) || !is_dir($dir)) { return; }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') { continue; }
        $p = "$dir/$e";
        (is_dir($p) && !is_link($p)) ? borrar_directorio($p) : @unlink($p);
    }
    @rmdir($dir);
}

// ------------------------------------------------------------
//  Imágenes con GD
// ------------------------------------------------------------

/** Orientación EXIF (1..8) de un JPEG, leída a mano (no depende de la extensión exif). 1 si no hay. */
function exif_orientacion(string $bytes): int {
    if (substr($bytes, 0, 2) !== "\xFF\xD8") { return 1; }
    $i = 2;
    $n = strlen($bytes);
    while ($i + 4 <= $n && $bytes[$i] === "\xFF") {
        $marca = ord($bytes[$i + 1]);
        if ($marca === 0xDA || $marca === 0xD9) { break; }   // empieza la imagen
        $largo = unpack('n', substr($bytes, $i + 2, 2))[1];
        if ($marca === 0xE1 && substr($bytes, $i + 4, 6) === "Exif\0\0") {
            $t = substr($bytes, $i + 10, $largo - 8);
            if (strlen($t) < 12) { return 1; }
            $le = substr($t, 0, 2) === 'II';
            $u16 = fn(int $o) => $o + 2 <= strlen($t) ? unpack($le ? 'v' : 'n', substr($t, $o, 2))[1] : 0;
            $u32 = fn(int $o) => $o + 4 <= strlen($t) ? unpack($le ? 'V' : 'N', substr($t, $o, 4))[1] : 0;
            $ifd = $u32(4);
            $cuantas = $u16($ifd);
            for ($k = 0; $k < min($cuantas, 64); $k++) {
                $e = $ifd + 2 + $k * 12;
                if ($u16($e) === 0x0112) {
                    $v = $u16($e + 8);
                    return $v >= 1 && $v <= 8 ? $v : 1;
                }
            }
            return 1;
        }
        $i += 2 + $largo;
    }
    return 1;
}

/** Aplica la orientación EXIF a la imagen GD (devuelve la imagen derecha). */
function gd_orientar(GdImage $im, int $o): GdImage {
    if (in_array($o, [2, 4, 5, 7], true)) { imageflip($im, $o === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL); }
    // imagerotate gira en sentido antihorario. 5 (transpuesta) = espejo + 90 antihorario; 7 = espejo + 90 horario.
    $grados = match ($o) { 3 => 180, 5, 8 => 90, 6, 7 => 270, default => 0 };
    if ($grados !== 0) {
        $r = imagerotate($im, $grados, 0);
        if ($r !== false) { return $r; }
    }
    return $im;
}

/** Imagen GD nueva con alfa, del tamaño pedido. */
function gd_lienzo(int $w, int $h, bool $alfa): GdImage {
    $d = imagecreatetruecolor(max(1, $w), max(1, $h));
    if ($alfa) {
        imagealphablending($d, false);
        imagesavealpha($d, true);
        imagefill($d, 0, 0, imagecolorallocatealpha($d, 0, 0, 0, 127));
    } else {
        imagefill($d, 0, 0, imagecolorallocate($d, 255, 255, 255));   // JPEG no tiene transparencia
    }
    return $d;
}

/** Guarda la imagen GD en $ruta con el formato de $ext. */
function gd_guardar(GdImage $im, string $ruta, string $ext): bool {
    return match ($ext) {
        'jpg' => imagejpeg($im, $ruta, 90),
        'png' => imagepng($im, $ruta, 6),
        'gif' => imagegif($im, $ruta),
        'webp' => function_exists('imagewebp') && imagewebp($im, $ruta, 85),
        default => false,
    };
}

/**
 * Procesa una imagen raster (jpeg, png, gif o webp): la endereza según EXIF, no la agranda y guarda
 * original.<ext> (si $guardarOriginal) y una <variante>.<ext> por cada una de $variantes
 * (nombre => [ancho, alto, 'cover'|'outside']; cover recorta al centro, outside cubre el rectángulo sin recortar).
 * Devuelve null (sin escribir nada) si no es una imagen raster; un SVG nunca lo es.
 * @return array{width:int,height:int,ext:string}|null
 */
function procesar_imagen(string $origen, string $dir, array $variantes, ?string $extForzada = null, bool $guardarOriginal = true): ?array {
    if (!is_file($origen) || filesize($origen) > IMAGEN_MAX_PROCESAR) { return null; }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($origen);
    $extOrigen = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? null;
    if ($extOrigen === null) { return null; }
    $tam = @getimagesize($origen);
    if ($tam === false || $tam[0] < 1 || $tam[1] < 1 || $tam[0] * $tam[1] > IMAGEN_MAX_PIXELES) { return null; }
    $ext = $extForzada ?? $extOrigen;
    if (!in_array($ext, ['jpg', 'png', 'gif', 'webp'], true)) { return null; }

    $bytes = (string)file_get_contents($origen);
    $im = @imagecreatefromstring($bytes);
    if ($im === false) { return null; }
    $orient = $extOrigen === 'jpg' ? exif_orientacion($bytes) : 1;
    imagepalettetotruecolor($im);
    $im = gd_orientar($im, $orient);
    $w = imagesx($im);
    $h = imagesy($im);
    $alfa = $ext !== 'jpg';

    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { return null; }
    if ($guardarOriginal) {
        // Sin giro y mismo formato se conservan los bytes tal cual; si no, se re-codifica la imagen ya derecha.
        if ($orient === 1 && $ext === $extOrigen) { copy($origen, "$dir/original.$ext"); }
        elseif (!gd_guardar($im, "$dir/original.$ext", $ext)) { return null; }
    }
    foreach ($variantes as $nombre => [$vw, $vh, $modo]) {
        if ($modo === 'cover') {
            $tw = min($vw, $w); $th = min($vh, $h);
            $esc = max($tw / $w, $th / $h);
            $sw = (int)round($tw / $esc); $sh = (int)round($th / $esc);
            $sx = intdiv($w - $sw, 2); $sy = intdiv($h - $sh, 2);
        } else {
            $esc = min(1.0, max($vw / $w, $vh / $h));
            $tw = (int)max(1, round($w * $esc)); $th = (int)max(1, round($h * $esc));
            $sx = 0; $sy = 0; $sw = $w; $sh = $h;
        }
        $v = gd_lienzo($tw, $th, $alfa);
        imagecopyresampled($v, $im, 0, 0, $sx, $sy, $tw, $th, $sw, $sh);
        gd_guardar($v, "$dir/$nombre.$ext", $ext);
    }
    return ['width' => $w, 'height' => $h, 'ext' => $ext];
}

// ------------------------------------------------------------
//  Servir archivos
// ------------------------------------------------------------

/** Se tira para que index.php mande un archivo del disco (como RespuestaApi lo hace con el JSON). */
final class RespuestaArchivo extends Exception {
    public function __construct(
        public readonly string $ruta,
        public readonly string $mime,
        public readonly bool $enLinea,
        public readonly string $cache,
        public readonly ?string $nombre = null,
    ) {
        parent::__construct('Archivo');
    }
}

/** Corta el request con un archivo. */
function servir_archivo(string $ruta, string $mime, bool $enLinea, string $cache, ?string $nombre = null): never {
    throw new RespuestaArchivo($ruta, $mime, $enLinea, $cache, $nombre);
}

/** Cabeceras de un archivo servido (pura, para poder probarla). */
function cabeceras_archivo(RespuestaArchivo $r, int $largo): array {
    // Un solo CSP (cabeceras_seguridad): el sandbox neutraliza scripts de un SVG o HTML subido y frame-ancestors impide embeberlo.
    $h = [
        'Content-Type' => $r->mime,
        'Content-Length' => (string)$largo,
        'Cache-Control' => $r->cache,
    ] + cabeceras_seguridad('archivo', request_https());
    if (!$r->enLinea) {
        $nombre = $r->nombre ?? basename($r->ruta);
        $ascii = preg_replace('/[^\x20-\x7e]|["\\\\%;]/', '_', $nombre) ?? 'archivo';
        $h['Content-Disposition'] = 'attachment; filename="' . $ascii . "\"; filename*=UTF-8''" . rawurlencode($nombre);
    }
    return $h;
}

/** Manda el archivo al cliente (la única función que escribe archivos a la salida). */
function emitir_archivo(RespuestaArchivo $r): void {
    $largo = @filesize($r->ruta);
    if ($largo === false) {
        emitir_respuesta(new RespuestaApi(404, ['code' => 'E_NOT_FOUND']));
        return;
    }
    http_response_code(200);
    foreach (cabeceras_archivo($r, $largo) as $k => $v) { header("$k: $v"); }
    readfile($r->ruta);
}

// ------------------------------------------------------------
//  Rutas de archivos públicos (con sesión, API key o Bearer)
// ------------------------------------------------------------

const MIME_POR_EXTENSION = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
];

/** Sirve protected/<sub>/[<archivoId>/]<nombre> si existe; si no, 404 pelado. */
function servir_publico(string $sub, ?string $archivoId, string $nombre): never {
    usuario_api();   // sin credenciales: 401
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    // Favicons: Planka guarda ${hostname}.png (con puntos); avatares y fondos: <variante>.<ext> estricto.
    $nombreOk = $archivoId === null
        ? (bool)preg_match('/^[a-z0-9][a-z0-9.-]*\.png$/D', $nombre) && !str_contains($nombre, '..')
        : (bool)preg_match('/^[a-z0-9-]+\.[a-z0-9]+$/D', $nombre);
    if (!$nombreOk
        || ($archivoId !== null && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $archivoId))
        || !isset(MIME_POR_EXTENSION[$ext])) {
        no_encontrado_pelado();
    }
    $ruta = datos_dir() . "/protected/$sub/" . ($archivoId !== null ? "$archivoId/" : '') . $nombre;
    if (!is_file($ruta)) { no_encontrado_pelado(); }
    servir_archivo($ruta, MIME_POR_EXTENSION[$ext], true, CACHE_ARCHIVO_PUBLICO);
}

function api_avatar_servir(array $p): never { servir_publico('user-avatars', (string)$p['archivoId'], (string)$p['nombre']); }
function api_fondo_servir(array $p): never { servir_publico('background-images', (string)$p['archivoId'], (string)$p['nombre']); }
// Los favicons de enlaces no se bajan de internet: se sirve el de protected/favicons/ si existe (decisión propia).
function api_favicon_servir(array $p): never { servir_publico('favicons', null, (string)$p['nombre']); }
