// Rutas de la SPA: las mismas URL que registra rutas.php para web_app (Task 1).
// resolverRuta es pura; navegar y alCambiarRuta usan history/window sólo al llamarse.

const RUTAS = [
  ['inicio', /^\/$/],
  ['espacio', /^\/projects\/([^/]+)$/],
  ['tablero', /^\/boards\/([^/]+)$/],
  ['tarjeta', /^\/cards\/([^/]+)$/],
  ['misTarjetas', /^\/mis-tarjetas$/],
  ['buscar', /^\/buscar$/],
  ['notificaciones', /^\/notificaciones$/],
  ['perfil', /^\/perfil$/],
  ['admin', /^\/admin$/],
];

/** `{nombre, params, query}` de un path (con query opcional). Lo desconocido es `noEncontrada`. */
export function resolverRuta(path) {
  const url = new URL(path, 'http://app.invalid');
  let ruta = url.pathname;
  if (ruta.length > 1) ruta = ruta.replace(/\/+$/, '');
  const query = Object.fromEntries(url.searchParams);
  for (const [nombre, patron] of RUTAS) {
    const m = patron.exec(ruta);
    if (!m) continue;
    let params = {};
    if (m[1] !== undefined) {
      try { params = { id: decodeURIComponent(m[1]) }; } catch { break; }
    }
    return { nombre, params, query };
  }
  return { nombre: 'noEncontrada', params: {}, query };
}

const oyentes = new Set();
let escuchandoPopstate = false;

function rutaActual() {
  return resolverRuta(location.pathname + location.search);
}

function avisar() {
  const r = rutaActual();
  for (const fn of [...oyentes]) {
    try { fn(r); } catch (e) { console.error(e); }
  }
}

/** Cambia la URL sin recargar y avisa a los oyentes. Mismo path y query: no hace nada. */
export function navegar(path, { reemplazar = false } = {}) {
  if (path === location.pathname + location.search) return;
  if (reemplazar) history.replaceState(null, '', path); else history.pushState(null, '', path);
  avisar();
}

/** `fn(ruta)` en cada cambio de URL (navegar y atrás/adelante). Devuelve la función para dejar de escuchar. */
export function alCambiarRuta(fn) {
  if (!escuchandoPopstate) {
    window.addEventListener('popstate', avisar);
    escuchandoPopstate = true;
  }
  oyentes.add(fn);
  return () => { oyentes.delete(fn); };
}
