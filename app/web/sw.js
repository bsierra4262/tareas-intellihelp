// Service worker de Tareas IntelliHelp (PWA instalable). Se registra como /sw.js?v=<versión de los assets>.
//
// Reglas:
// - Sólo se cachea /assets/v/<versión>/… (inmutable: la versión cambia con cada deploy). Nada más.
// - /api/*, /attachments/* y el HTML de la app (lleva el usuario y el token CSRF) NUNCA se cachean: van a la red.
// - Navegación sin red → una página "Sin conexión" generada acá (sin scripts, con su propia CSP).
// - Al activarse, borra los cachés de otras versiones.
// - Push (Task 29): muestra el aviso {title, body, url} y al tocarlo abre la tarjeta (sólo rutas propias).
// Script clásico (no módulo: los SW de módulo no andan en todos los navegadores). Lo que prueba
// test/js/sw.test.js queda en self.PRECACHE, self.debeCachear, self.paginaSinConexion, self.destinoPush y self.avisoPush.
'use strict';

const VERSION = new URL(self.location).searchParams.get('v') || 'sin-version';
const PREFIJO_CACHE = 'tareas-';
const CACHE = PREFIJO_CACHE + VERSION;
const BASE = '/assets/v/' + VERSION + '/';

// El "shell" que se baja al instalar: estilos, arranque y núcleo, textos, íconos y fuentes latin.
// Lo demás de /assets/v/ (pantallas, vendor, componentes) se cachea la primera vez que se usa.
self.PRECACHE = [
  'css/fuentes.css', 'css/tokens.css', 'css/colores.css', 'css/base.css',
  'css/archivo.css', 'css/arrastre.css', 'css/automatizacion.css', 'css/buscar.css', 'css/celular.css', 'css/componentes.css',
  'css/filtros.css', 'css/inicio.css', 'css/miembros.css', 'css/notificaciones.css', 'css/perfil.css', 'css/shell.css',
  'css/tablero.css', 'css/tarjeta.css', 'css/tarjeta_acciones.css', 'css/tarjeta_actividad.css',
  'css/tarjeta_secciones.css', 'css/vistas.css', 'css/graficos.css',
  'js/main.js',
  'js/nucleo/api.js', 'js/nucleo/atajos.js', 'js/nucleo/avisos.js', 'js/nucleo/base.js', 'js/nucleo/borradores.js',
  'js/nucleo/busqueda.js', 'js/nucleo/cambios.js', 'js/nucleo/carpetas.js', 'js/nucleo/colores.js', 'js/nucleo/dom.js', 'js/nucleo/eventos_webhook.js',
  'js/nucleo/fechas.js', 'js/nucleo/filtros.js', 'js/nucleo/i18n.js', 'js/nucleo/markdown.js',
  'js/nucleo/permisos.js', 'js/nucleo/posiciones.js', 'js/nucleo/recientes.js', 'js/nucleo/rutas.js',
  'js/nucleo/selectores.js', 'js/nucleo/store.js', 'js/nucleo/tema.js',
  'js/i18n/es.js', 'js/i18n/en.js',
  'js/pwa/registro.js', 'js/pwa/push.js',
  'img/iconos.svg', 'img/favicon.ico', 'img/logo.png', 'img/logo-192.png', 'img/logo-512.png',
  'img/logo-maskable-512.png',
  'vendor/saira-5.1.0/files/saira-latin-wght-normal.woff2',
  'vendor/source-sans-3-5.1.0/files/source-sans-3-latin-wght-normal.woff2',
  'vendor/source-sans-3-5.1.0/files/source-sans-3-latin-wght-italic.woff2',
].map((p) => BASE + p);

/** ¿Esta petición se sirve desde el caché? Sólo GET de /assets/v/… del propio origen. */
self.debeCachear = function debeCachear(request) {
  if (request.method !== 'GET') return false;
  const url = new URL(request.url);
  if (url.origin !== new URL(self.location).origin) return false;
  if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/attachments/')) return false;
  return url.pathname.startsWith('/assets/v/');
};

const escapar = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

/** Página "Sin conexión" para una navegación sin red. Sin scripts: "Reintentar" es un enlace a la misma URL. */
self.paginaSinConexion = function paginaSinConexion(urlPedida) {
  const en = String(self.navigator?.language || '').toLowerCase().startsWith('en');
  const tx = en
    ? { titulo: 'No connection', texto: 'Tareas IntelliHelp can’t reach the server. Check your connection and try again.', boton: 'Try again' }
    : { titulo: 'Sin conexión', texto: 'Tareas IntelliHelp no llega al servidor. Revisá tu conexión y probá de nuevo.', boton: 'Reintentar' };
  const url = new URL(urlPedida, self.location);
  // `//otro.test/x` o `/\otro.test` serían una URL de otro origen: las barras del principio se juntan en una.
  const destino = url.origin === new URL(self.location).origin ? '/' + (url.pathname + url.search).replace(/^[/\\]+/, '') : '/';
  const css = ['fuentes', 'tokens', 'base', 'componentes', 'celular']
    .map((c) => '<link rel="stylesheet" href="' + BASE + 'css/' + c + '.css">').join('');
  const html = '<!doctype html><html lang="' + (en ? 'en' : 'es') + '"><head><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
    + '<meta name="theme-color" content="#663399"><title>' + tx.titulo + ' · Tareas IntelliHelp</title>' + css + '</head>'
    + '<body class="sin-conexion"><main class="sin-conexion__caja">'
    + '<img class="sin-conexion__logo" src="' + BASE + 'img/logo-192.png" alt="" width="72" height="72">'
    + '<h1>' + tx.titulo + '</h1><p class="sin-conexion__texto">' + tx.texto + '</p>'
    + '<a class="boton boton--primario" href="' + escapar(destino) + '">' + tx.boton + '</a>'
    + '</main></body></html>';
  return new Response(html, {
    status: 503,
    headers: {
      'Content-Type': 'text/html; charset=utf-8',
      'Cache-Control': 'no-store',
      'Content-Security-Policy': "default-src 'none'; script-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; "
        + "base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
    },
  });
};

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(self.PRECACHE)));
  // No se llama a skipWaiting: si ya hay una versión activa, la página avisa "Hay una versión nueva" (registro.js)
  // y la activa con el mensaje 'activar'. La primera instalación se activa sola.
});

self.addEventListener('activate', (e) => {
  e.waitUntil((async () => {
    const nombres = await caches.keys();
    await Promise.all(nombres.filter((n) => n.startsWith(PREFIJO_CACHE) && n !== CACHE).map((n) => caches.delete(n)));
    await self.clients.claim();
  })());
});

self.addEventListener('message', (e) => {
  if (e.data?.tipo === 'activar') self.skipWaiting();
});

async function desdeCache(request) {
  const cache = await caches.open(CACHE);
  const guardada = await cache.match(request);
  if (guardada) return guardada;
  const res = await fetch(request);
  // Sólo se guarda lo de esta versión (una página vieja pidiendo /assets/v/<otra>/ va a la red y listo).
  if (res.ok && res.type === 'basic' && new URL(request.url).pathname.startsWith(BASE)) {
    cache.put(request, res.clone()).catch(() => {});
  }
  return res;
}

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (self.debeCachear(req)) {
    e.respondWith(desdeCache(req));
    return;
  }
  // Navegación: siempre la red (el HTML no se guarda); sin red, la página "Sin conexión".
  if (req.mode === 'navigate' && req.method === 'GET') {
    e.respondWith(fetch(req).catch(() => self.paginaSinConexion(req.url)));
  }
  // Todo lo demás (/api/*, /attachments/*, otros orígenes) sigue de largo, sin pasar por el caché.
});

// ---------- Notificaciones push (Task 29) ----------
// El servidor manda {title, body, url} cifrado (RFC 8291); el navegador ya lo descifró. Sólo se aceptan direcciones
// de la propia app ("/cards/…"): un mensaje raro no puede llevar a otro sitio.

/** Dirección segura para abrir al tocar el aviso: una ruta propia que empieza con "/" (no "//" ni "/\"), o "/". */
self.destinoPush = function destinoPush(url) {
  if (typeof url !== 'string' || !/^\/(?![/\\])/.test(url)) return '/';
  const destino = new URL(url, self.location);
  return destino.origin === new URL(self.location).origin ? destino.pathname + destino.search + destino.hash : '/';
};

/** Lo que se muestra de un mensaje push: [título, opciones de showNotification]. */
self.avisoPush = function avisoPush(datos) {
  const d = datos && typeof datos === 'object' ? datos : {};
  const texto = (v, max) => (typeof v === 'string' ? v.slice(0, max) : '');
  return [texto(d.title, 120) || 'Tareas IntelliHelp', {
    body: texto(d.body, 300),
    icon: BASE + 'img/logo-192.png',
    lang: String(self.navigator?.language || '').toLowerCase().startsWith('en') ? 'en' : 'es',
    data: { url: self.destinoPush(d.url) },
  }];
};

self.addEventListener('push', (e) => {
  let datos = null;
  try { datos = e.data ? e.data.json() : null; } catch { datos = null; }
  const [titulo, opciones] = self.avisoPush(datos);
  e.waitUntil(self.registration.showNotification(titulo, opciones));
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = self.destinoPush(e.notification.data?.url);
  e.waitUntil((async () => {
    // Una ventana de la app ya abierta: se trae al frente y va a la tarjeta; si no hay, se abre una.
    const ventanas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const propia = ventanas.find((c) => new URL(c.url).origin === new URL(self.location).origin);
    if (propia) {
      await propia.focus();
      if (propia.navigate) {
        const navegada = await propia.navigate(url).catch(() => null);
        if (navegada) return;
      }
    }
    await self.clients.openWindow(url);
  })());
});
