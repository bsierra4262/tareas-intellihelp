<?php
declare(strict_types=1);

// ============================================================
//  Estilo de las páginas del servidor (pagina_html de pages/inicio.php). Vive aparte porque respuesta.php
//  calcula con él el hash del CSP (style-src 'sha256-...'): sale del mismo texto, así que no se puede desfasar.
// ============================================================

const ESTILO_PAGINAS =
    ':root{--violeta:#663399;--lima:#98CC32;--carbon:#2A2A2A;--fondo:#f6f4f9}'
    . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;flex-direction:column;background:var(--fondo);'
    . 'color:var(--carbon);font-family:"Source Sans 3","Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif}'
    . 'header{background:var(--violeta);color:#fff;padding:1rem 1.25rem;border-bottom:4px solid var(--lima);'
    . 'font-family:Saira,"Segoe UI",system-ui,sans-serif;font-weight:600;font-size:1.25rem;letter-spacing:.02em}'
    . 'main{flex:1;width:100%;max-width:40rem;margin:0 auto;padding:2rem 1.25rem}'
    . 'h1{font-family:Saira,"Segoe UI",system-ui,sans-serif;color:var(--violeta);font-size:1.75rem;margin:0 0 1rem}'
    . '.boton{display:inline-block;background:var(--violeta);color:#fff;border:0;border-radius:.4rem;padding:.6rem 1.1rem;'
    . 'font:inherit;font-weight:600;text-decoration:none;cursor:pointer}'
    . '.boton:hover,.boton:focus-visible{background:#552a82;outline:2px solid var(--lima)}';

/** Fuente del CSP para el <style> de las páginas: 'sha256-<base64>'. */
function hash_csp_estilo(): string {
    return "'sha256-" . base64_encode(hash('sha256', ESTILO_PAGINAS, true)) . "'";
}
