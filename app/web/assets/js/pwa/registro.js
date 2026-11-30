// Registro del service worker (/sw.js?v=<versión>) y aviso "Hay una versión nueva — Recargar".
//
// Cada deploy cambia la versión de los assets, así que cambia la URL del SW: el navegador instala el nuevo, que queda
// esperando mientras haya páginas con el viejo.
// - Si esta página ya es de la versión nueva (la recién cargada), activa el SW nuevo sin preguntar.
// - Si es una página vieja (otra pestaña abierta desde antes del deploy), avisa y recarga cuando la persona quiere.
// Una sola pestaña de larga vida (o la ventana de la PWA instalada) no vería nunca un SW nuevo (el navegador revisa
// siempre la misma URL /sw.js?v=VIEJA): por eso la API manda X-Tareas-Version y api.js llama a `hayVersionNueva`,
// que registra el SW de la versión nueva (se instala y queda esperando) y muestra el aviso. Un import() diferido
// que falla después de un deploy (`esFallaDeCarga`) también ofrece recargar.
import { avisar } from '../nucleo/avisos.js';
import { t } from '../nucleo/i18n.js';
import { hayEdicionesSinGuardar } from '../nucleo/borradores.js';
import { confirmar } from '../componentes/confirmar.js';

/** Versión de un script de SW (`/sw.js?v=…`), o null. */
export function versionDeSw(scriptURL) {
  try { return new URL(scriptURL, 'https://x.invalid').searchParams.get('v'); } catch { return null; }
}

/**
 * "Recargar": si hay un editor con cambios sin guardar, primero pregunta (`preguntar()` resuelve true/false).
 * Devuelve si recargó.
 */
export async function recargarConCuidado({
  hayCambios = hayEdicionesSinGuardar,
  preguntar = () => confirmar(t('pwa.sinGuardar'), { peligro: true, aceptar: t('pwa.recargarIgual') }),
  recargar = () => location.reload(),
} = {}) {
  if (hayCambios() && !await preguntar()) return false;
  recargar();
  return true;
}

let avisado = false; // el aviso se muestra una sola vez por página
let versionDetectada = null;

/**
 * "Hay una versión nueva — Recargar" (una vez). Si la persona dice que no (tiene algo sin guardar), el aviso vuelve a
 * quedar para cuando termine. Devuelve si lo mostró. `mostrar`/`hayCambios` se reemplazan en los tests.
 */
export function avisarVersionNueva(alRecargar = () => location.reload(), { mostrar = avisar, ...cuidado } = {}) {
  if (avisado) return false;
  avisado = true;
  const alHacer = () => recargarConCuidado({ ...cuidado, recargar: alRecargar }).then((hecho) => {
    if (!hecho) { avisado = false; avisarVersionNueva(alRecargar, { mostrar, ...cuidado }); }
  });
  mostrar(t('pwa.versionNueva'), { ms: 0, accion: { texto: t('pwa.recargar'), alHacer } });
  return true;
}

/**
 * El servidor ya tiene otra versión (X-Tareas-Version): registra el SW nuevo, así se instala y la página siguiente
 * arranca con él, y avisa. Una vez por versión.
 */
export function hayVersionNueva(nueva, {
  sw = globalThis.navigator?.serviceWorker,
  seguro = globalThis.isSecureContext,
  mostrar = avisar,
} = {}) {
  if (!nueva || nueva === versionDetectada) return;
  versionDetectada = nueva;
  if (sw && seguro) {
    sw.register(`/sw.js?v=${encodeURIComponent(nueva)}`, { scope: '/' }).catch((e) => console.warn('service worker:', e));
  }
  avisarVersionNueva(() => location.reload(), { mostrar });
}

/** ¿El import() de un módulo falló por un deploy (módulo que ya no está o export que cambió) y no por un bug? */
export function esFallaDeCarga(e) {
  if (e instanceof SyntaxError) return true; // "does not provide an export named…", "import not found"
  return e instanceof TypeError && /module|import/i.test(String(e.message));
}

/** Un import() que falló: si es por un deploy ofrece recargar; si no, el aviso de error genérico. */
export function avisarFallaDeCarga(e, { mostrar = avisar } = {}) {
  console.error(e);
  if (esFallaDeCarga(e)) avisarVersionNueva(() => location.reload(), { mostrar });
  else mostrar(t('error.generico'), { tipo: 'error' });
}

/** Sólo para los tests: vuelve al estado de una página recién cargada. */
export function _reiniciarAviso() { avisado = false; versionDetectada = null; }

export function registrarServiceWorker(version) {
  const sw = navigator.serviceWorker;
  if (!sw || !version || !window.isSecureContext) return;
  let recargando = false;

  // Un SW nuevo terminó de instalarse y espera.
  const enEspera = (worker) => {
    if (!worker || !sw.controller) return; // primera instalación: se activa sola
    if (versionDeSw(worker.scriptURL) === version) {
      worker.postMessage({ tipo: 'activar' });
    } else {
      avisarVersionNueva(() => {
        // Si mientras tanto otra pestaña ya lo activó, no va a llegar otro controllerchange: se recarga ya.
        if (worker.state !== 'installed') { location.reload(); return; }
        recargando = true;
        worker.postMessage({ tipo: 'activar' });
      });
    }
  };

  sw.addEventListener('controllerchange', () => {
    if (recargando) { location.reload(); return; }
    // Otra pestaña activó una versión nueva: esta página sigue siendo la vieja.
    const nueva = versionDeSw(sw.controller?.scriptURL);
    if (nueva && nueva !== version) avisarVersionNueva(() => location.reload());
  });

  sw.register(`/sw.js?v=${encodeURIComponent(version)}`, { scope: '/' }).then((reg) => {
    if (reg.waiting) enEspera(reg.waiting);
    reg.addEventListener('updatefound', () => {
      const nuevo = reg.installing;
      nuevo?.addEventListener('statechange', () => { if (nuevo.state === 'installed') enEspera(nuevo); });
    });
  }).catch((e) => console.warn('service worker:', e));
}
