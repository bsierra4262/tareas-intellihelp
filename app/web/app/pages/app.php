<?php
declare(strict_types=1);

require_once __DIR__ . '/../respuesta.php';
require_once __DIR__ . '/../sesion.php';
require_once __DIR__ . '/../presentar.php';
require_once __DIR__ . '/../x/preferencias.php';
require_once __DIR__ . '/../archivos.php';   // subida_limite_efectivo() para el arranque

// ============================================================
//  Página de la app (SPA): un solo HTML con el arranque embebido en JSON y el módulo main.js.
//  Las URL son las de Planka (/boards/:id, /cards/:id...); el router de /api/* sigue aparte.
//  CSP estricta: sin scripts ni estilos en línea; el JSON de arranque es un <script type="application/json">
//  (no se ejecuta, y con JSON_HEX_* no puede cerrar la etiqueta).
// ============================================================

const ASSETS_DIR = __DIR__ . '/../../assets';
/** Hojas de estilo que van primero y en este orden; el resto de assets/css/*.css sigue alfabéticamente. */
const CSS_PRIMERO = ['fuentes.css', 'tokens.css', 'colores.css', 'base.css'];
/** Hojas que van al final: celular.css ajusta lo de las demás en pantallas angostas (a igual especificidad, gana). */
const CSS_ULTIMO = ['celular.css'];

/**
 * Huella de los assets: 10 hex de sha1(fecha de modificación más nueva + cantidad de archivos de app/web/assets/).
 * Se calcula una vez por request. La URL /assets/v/<huella>/... la resuelve el .htaccess.
 */
function assets_version(): string {
    static $v = null;
    if ($v !== null) { return $v; }
    $max = 0; $n = 0;
    if (is_dir(ASSETS_DIR)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ASSETS_DIR, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) { continue; }
            $n++;
            $max = max($max, $f->getMTime());
        }
    }
    return $v = substr(sha1($max . '|' . $n), 0, 10);
}

/** Nombres de los CSS bajo assets/css, en el orden de carga: CSS_PRIMERO, el resto alfabético, CSS_ULTIMO. */
function assets_css(): array {
    $todos = array_map('basename', glob(ASSETS_DIR . '/css/*.css') ?: []);
    sort($todos);
    $primeros = array_values(array_filter(CSS_PRIMERO, fn($c) => in_array($c, $todos, true)));
    $ultimos = array_values(array_filter(CSS_ULTIMO, fn($c) => in_array($c, $todos, true)));
    return [...$primeros, ...array_values(array_diff($todos, $primeros, $ultimos)), ...$ultimos];
}

/** Idioma de la interfaz según user.language de Planka: en-* -> en, cualquier otro caso (es-*, nulo) -> es. */
function idioma_de_usuario(array $u): string {
    return str_starts_with(strtolower((string)($u['language'] ?? '')), 'en') ? 'en' : 'es';
}

/** Tema elegido por el usuario: 'sistema' | 'claro' | 'oscuro' (x_preferencia; sin preferencia, 'sistema'). */
function tema_de_usuario(array $u): string {
    return x_tema_de_usuario((string)$u['id']);
}

/** ¿Una URL de vuelta tras el login es segura? Sólo rutas propias de la app. */
function volver_seguro(?string $v): bool {
    if ($v === null || $v === '' || strlen($v) > 500) { return false; }
    if ($v[0] !== '/' || str_starts_with($v, '//') || str_starts_with($v, '/\\')) { return false; }
    // Sin controles ni espacio: los navegadores quitan tab/CR/LF de la URL, así que "/\t/evil.com" pasaría a "//evil.com".
    // %2f, %5c y mayúsculas/minúsculas se aceptan a propósito: no se decodifican acá y el navegador las trata como
    // parte del path (mismo origen), no como separador de host.
    if (preg_match('/[\x00-\x20\x7f\\\\]/', $v)) { return false; }
    return !($v === '/api' || str_starts_with($v, '/api/') || str_starts_with($v, '/api?'));
}

const JSON_ARRANQUE = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

/** JSON del arranque, seguro dentro de un <script type="application/json">. */
function arranque_json(array $usuario): string {
    return json_encode(arranque_datos($usuario), JSON_ARRANQUE);
}

/** Datos del arranque como array (html_app los codifica una sola vez). */
function arranque_datos(array $usuario): array {
    $tok = (string)($_COOKIE[SESION_COOKIE] ?? '');
    $vapid = config_app()['vapid_publica'] ?? null;
    return [
        'usuario' => presentar('user_account', $usuario, $usuario),
        'csrf' => csrf_token($tok),
        'idioma' => idioma_de_usuario($usuario),
        'tema' => tema_de_usuario($usuario),
        'version' => assets_version(),
        'vapidPublica' => is_string($vapid) && $vapid !== '' ? $vapid : null,
        'maxSubida' => subida_limite_efectivo(),
    ];
}

/** HTML de la app. $arranque ya es el JSON de arranque_json(). */
function html_app(array $arranque, string $version, string $idioma): string {
    $en = $idioma === 'en';
    $css = '';
    foreach (assets_css() as $c) { $css .= '<link rel="stylesheet" href="/assets/v/' . h($version) . '/css/' . h($c) . '">'; }
    return '<!doctype html><html lang="' . ($en ? 'en' : 'es') . '" data-tema="' . h((string)($arranque['tema'] ?? 'sistema')) . '"><head>'
        . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">'
        . '<title>Tareas IntelliHelp</title>'
        . '<meta name="csrf-token" content="' . h((string)($arranque['csrf'] ?? '')) . '">'
        . '<meta name="theme-color" content="#663399">'
        . '<link rel="manifest" href="/manifest.webmanifest">'
        . '<link rel="icon" href="/assets/v/' . h($version) . '/img/favicon.ico">'
        . $css . '</head><body><div id="app"></div>'
        . '<noscript>' . ($en ? 'Tareas IntelliHelp needs JavaScript to work. Turn it on in your browser and reload.'
                              : 'Tareas IntelliHelp necesita JavaScript para funcionar. Activalo en tu navegador y recargá la página.') . '</noscript>'
        . '<script type="application/json" id="arranque">' . json_encode($arranque, JSON_ARRANQUE) . '</script>'
        . '<script type="module" src="/assets/v/' . h($version) . '/js/main.js"></script></body></html>';
}

/** Cabeceras de la página de la app: las de seguridad del 'web' pero con la CSP de la SPA. */
function cabeceras_app(): array {
    $issuer = oidc_cfg()['issuer'];
    $csp = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob: https:; font-src 'self'; "
        . "connect-src 'self'; worker-src 'self'; manifest-src 'self'; object-src 'none'; base-uri 'none'; "
        . "frame-ancestors 'none'; form-action 'self' " . $issuer;
    return [...cabeceras_seguridad('web', request_https()),
        'Content-Security-Policy' => $csp,
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()'];
}

/** GET de cualquier pantalla de la app: con sesión, el HTML de la SPA; sin sesión, a ITHub y de vuelta acá. */
function web_app(array $p = []): void {
    $u = usuario_web();
    if ($u === null) { oidc_iniciar((string)($_SERVER['REQUEST_URI'] ?? '/')); }
    $arranque = arranque_datos($u);
    throw new RespuestaWeb(200, html_app($arranque, assets_version(), idioma_de_usuario($u)), cabeceras_app());
}
