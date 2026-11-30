<?php
declare(strict_types=1);

require_once __DIR__ . '/../respuesta.php';
require_once __DIR__ . '/../sesion.php';

// ============================================================
//  Páginas web provisorias (hasta el tablero del Plan 2) y su marco con la marca IntelliHelp:
//  violeta #663399, lima #98CC32, carbón #2A2A2A; Saira / Source Sans 3 con respaldo de sistema
//  (sin CDN: si la fuente no está instalada se usa la del sistema).
// ============================================================

/** Escapa para HTML. */
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** Documento HTML completo. $cuerpo ya viene escapado por quien lo arma. */
function pagina_html(string $titulo, string $cuerpo): string {
    return '<!doctype html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($titulo) . ' · Tareas IntelliHelp</title><style>'
        . ':root{--violeta:#663399;--lima:#98CC32;--carbon:#2A2A2A;--fondo:#f6f4f9}'
        . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;flex-direction:column;background:var(--fondo);'
        . 'color:var(--carbon);font-family:"Source Sans 3","Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif}'
        . 'header{background:var(--violeta);color:#fff;padding:1rem 1.25rem;border-bottom:4px solid var(--lima);'
        . 'font-family:Saira,"Segoe UI",system-ui,sans-serif;font-weight:600;font-size:1.25rem;letter-spacing:.02em}'
        . 'main{flex:1;width:100%;max-width:40rem;margin:0 auto;padding:2rem 1.25rem}'
        . 'h1{font-family:Saira,"Segoe UI",system-ui,sans-serif;color:var(--violeta);font-size:1.75rem;margin:0 0 1rem}'
        . '.boton{display:inline-block;background:var(--violeta);color:#fff;border:0;border-radius:.4rem;padding:.6rem 1.1rem;'
        . 'font:inherit;font-weight:600;text-decoration:none;cursor:pointer}'
        . '.boton:hover,.boton:focus-visible{background:#552a82;outline:2px solid var(--lima)}'
        . '</style></head><body><header>IntelliHelp · Tareas</header><main>' . $cuerpo . '</main></body></html>';
}

/** GET /: con sesión, la página provisoria; sin sesión, a ITHub. */
function web_inicio(array $p = []): void {
    $u = usuario_web();
    if ($u === null) { oidc_iniciar(); }
    $csrf = csrf_token((string)$_COOKIE[SESION_COOKIE]);
    pagina(200, pagina_html('Inicio',
        '<h1>Hola, ' . h((string)$u['name']) . '. El tablero llega en el Plan 2</h1>'
        . '<form method="post" action="/logout"><input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<button class="boton" type="submit">Salir</button></form>'));
}

/** POST /logout: valida CSRF, cierra la sesión y avisa. */
function web_logout(array $p = []): void {
    $tok = (string)($_COOKIE[SESION_COOKIE] ?? '');
    if ($tok === '' || !hash_equals(csrf_token($tok), (string)($_POST['csrf'] ?? ''))) {
        pagina(403, pagina_html('Pedido inválido', '<h1>Pedido inválido</h1><p>Volvé al inicio e intentá de nuevo.</p>'
            . '<p><a class="boton" href="/">Ir al inicio</a></p>'));
    }
    cerrar_sesion($tok);
    // No se redirige a / porque ITHub (con su sesión viva) devolvería al usuario adentro al instante.
    pagina(200, pagina_html('Sesión cerrada', '<h1>Cerraste sesión</h1><p>Tu sesión en Tareas se cerró. '
        . 'La de ITHub sigue abierta; podés cerrarla desde ITHub.</p><p><a class="boton" href="/">Entrar de nuevo</a></p>'));
}
