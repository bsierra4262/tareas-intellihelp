<?php
declare(strict_types=1);

require_once __DIR__ . '/pages/estilo.php';   // hash del <style> para el CSP web
require_once __DIR__ . '/version.php';        // X-Tareas-Version en cada respuesta de la API

// ============================================================
//  Respuestas de la API con la misma forma que Planka.
//  json() y error_api() NO hacen exit: tiran una RespuestaApi (tipo `never`).
//  index.php la atrapa y la emite; los tests la atrapan y la inspeccionan.
// ============================================================

/** Respuesta lista para emitir: código HTTP + cuerpo ya armado (array). */
final class RespuestaApi extends Exception {
    public function __construct(public readonly int $status, public readonly array $cuerpo) {
        parent::__construct("HTTP $status");
    }
}

/** Escapa para HTML (todo dato del usuario que va a un HTML pasa por acá). */
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** Corta el request con un JSON y su código HTTP. */
function json(int $status, array $cuerpo): never {
    throw new RespuestaApi($status, $cuerpo);
}

/** Error al estilo Planka: {"code": "E_NOT_FOUND", "message": "..."}. */
function error_api(int $status, string $code, string $msg): never {
    json($status, ['code' => $code, 'message' => $msg]);
}

/** 404 sin mensaje (el res.notFound() pelado de Planka). */
function no_encontrado_pelado(): never {
    json(404, ['code' => 'E_NOT_FOUND']);
}

/** ¿El request llegó por HTTPS? (Hostinger termina el TLS en el mismo servidor: HTTPS=on o puerto 443.) */
function request_https(): bool {
    $h = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    return ($h !== '' && $h !== 'off') || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/**
 * Cabeceras de seguridad de toda respuesta (pura, se prueba por su resultado). $tipo: 'api' (JSON), 'web' (HTML)
 * o 'archivo' (descargas: un solo CSP con sandbox, ruling F12). HSTS solo si el request vino por HTTPS.
 * @return array<string,string>
 */
function cabeceras_seguridad(string $tipo, bool $https): array {
    $csp = match ($tipo) {
        // style-src con el hash del único <style> de las páginas del servidor (pages/estilo.php); scripts, ninguno.
        'web' => "default-src 'self'; style-src 'self' " . hash_csp_estilo() . "; img-src 'self' data:; object-src 'none'; "
            . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'archivo' => "sandbox; default-src 'none'; frame-ancestors 'none'",
        default => "frame-ancestors 'none'",
    };
    $h = [
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => $csp,
        'Referrer-Policy' => 'same-origin',
        'X-Content-Type-Options' => 'nosniff',
    ];
    if ($https) { $h['Strict-Transport-Security'] = 'max-age=31536000'; }
    return $h;
}

/** Manda las cabeceras de un array nombre => valor. */
function mandar_cabeceras(array $h): void {
    foreach ($h as $k => $v) { header("$k: $v"); }
}

/** Manda al cliente la respuesta (la única función que escribe la salida HTTP). */
function emitir_respuesta(RespuestaApi $r): void {
    http_response_code($r->status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    mandar_cabeceras(cabeceras_seguridad('api', request_https()));
    mandar_cabeceras(cabecera_version());   // X-Tareas-Version: el cliente detecta un deploy (pwa/registro.js)
    // UTF-8 inválido se reemplaza (U+FFFD) en vez de devolver false y dejar el cuerpo vacío.
    echo json_encode($r->cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
}

// ============================================================
//  Respuestas web (HTML / redirecciones) para el login y las páginas.
//  Igual que RespuestaApi: no hacen exit, se tiran y index.php las emite.
// ============================================================

/** Respuesta HTML lista para emitir: código HTTP, cuerpo y headers extra. */
final class RespuestaWeb extends Exception {
    /** @param array<string,string> $headers */
    public function __construct(public readonly int $status, public readonly string $html, public readonly array $headers = []) {
        parent::__construct("HTTP $status");
    }
}

/** Corta el request con una página HTML. */
function pagina(int $status, string $html): never {
    throw new RespuestaWeb($status, $html);
}

/** Corta el request con una redirección 302. */
function redirigir(string $url): never {
    throw new RespuestaWeb(302, '', ['Location' => $url]);
}

/**
 * Encola una cookie para mandarla junto con la respuesta (emitir_web() la despacha).
 * $expira en segundos UNIX; 0 = de sesión; una fecha pasada la borra.
 */
function cookie_encolar(string $nombre, string $valor, int $expira): void {
    $GLOBALS['_set_cookies'][] = ['nombre' => $nombre, 'valor' => $valor, 'expira' => $expira];
}

/** Manda al cliente la respuesta web y las cookies encoladas. */
function emitir_web(RespuestaWeb $r): void {
    http_response_code($r->status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    mandar_cabeceras(cabeceras_seguridad('web', request_https()));
    foreach ($r->headers as $k => $v) { header("$k: $v"); }
    foreach ($GLOBALS['_set_cookies'] ?? [] as $c) {
        setcookie($c['nombre'], $c['valor'], [
            'expires' => $c['expira'], 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
    $GLOBALS['_set_cookies'] = [];
    echo $r->html;
}
