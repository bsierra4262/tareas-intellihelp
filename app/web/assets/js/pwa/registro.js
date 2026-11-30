// Registro del service worker (/sw.js?v=<versión>) y aviso "Hay una versión nueva — Recargar".
//
// Cada deploy cambia la versión de los assets, así que cambia la URL del SW: el navegador instala el nuevo, que queda
// esperando mientras haya páginas con el viejo.
// - Si esta página ya es de la versión nueva (la recién cargada), activa el SW nuevo sin preguntar.
// - Si es una página vieja (otra pestaña abierta desde antes del deploy), avisa y recarga cuando la persona quiere.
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

export function registrarServiceWorker(version) {
  const sw = navigator.serviceWorker;
  if (!sw || !version || !window.isSecureContext) return;
  let avisado = false;
  let recargando = false;

  // Si la persona dice que no (tiene algo sin guardar), el aviso vuelve a quedar para cuando termine.
  const avisarVersionNueva = (alRecargar) => {
    if (avisado) return;
    avisado = true;
    const alHacer = () => recargarConCuidado({ recargar: alRecargar }).then((hecho) => {
      if (!hecho) { avisado = false; avisarVersionNueva(alRecargar); }
    });
    avisar(t('pwa.versionNueva'), { ms: 0, accion: { texto: t('pwa.recargar'), alHacer } });
  };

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
