// Avisos cortos (toasts) abajo de la pantalla, en una región aria-live="polite".
// Con `deshacer`, el aviso muestra el botón y espera un poco más si el foco o el puntero están encima.
import { h, icono } from './dom.js';
import { t } from './i18n.js';

let region = null;

function laRegion() {
  if (!region?.isConnected) {
    region = h('div', { class: 'avisos', 'aria-live': 'polite', 'aria-relevant': 'additions' });
    // popover=manual: la región va a la capa superior, encima de todo.
    if (typeof region.showPopover === 'function') region.popover = 'manual';
  }
  // Con una modal abierta, lo de afuera queda inerte: la región se muda adentro de la modal de más arriba
  // (al cerrarse, modal.js la devuelve a <body> con sacarAvisosDe).
  const abiertas = document.querySelectorAll('dialog[open]');
  const destino = abiertas[abiertas.length - 1] ?? document.body;
  const usaPopover = typeof region.showPopover === 'function';
  if (region.parentElement !== destino) {
    if (usaPopover && region.matches(':popover-open')) region.hidePopover();
    destino.append(region);
  }
  if (usaPopover && !region.matches(':popover-open')) region.showPopover();
  return region;
}

/**
 * Si la región de avisos está adentro de `contenedor` (una modal que se cierra), la muda a la modal abierta que
 * queda más arriba o a <body>, así los avisos siguen a la vista.
 */
export function sacarAvisosDe(contenedor) {
  if (!region || !contenedor.contains(region)) return;
  const abiertas = [...document.querySelectorAll('dialog[open]')].filter((d) => d !== contenedor);
  const destino = abiertas[abiertas.length - 1] ?? document.body;
  const usaPopover = typeof region.showPopover === 'function';
  if (usaPopover && region.matches(':popover-open')) region.hidePopover();
  destino.append(region);
  if (usaPopover) region.showPopover();
}

/**
 * Muestra `texto`. tipo: 'info' | 'error' | 'ok'. `deshacer()` agrega el botón Deshacer (cierra el aviso).
 * `accion = {texto, alHacer}` agrega un botón con otro texto (p.ej. "Recargar"); también cierra el aviso.
 * Devuelve una función que cierra el aviso.
 */
export function avisar(texto, { tipo = 'info', deshacer = null, accion = null, ms = 5000 } = {}) {
  let timer = null;
  const cerrar = () => {
    clearTimeout(timer);
    if (!aviso.isConnected) return;
    aviso.classList.add('aviso--saliendo');
    const sacar = () => aviso.remove();
    aviso.addEventListener('animationend', sacar, { once: true });
    setTimeout(sacar, 250); // sin animaciones (reduced motion) animationend puede no llegar
  };
  const programar = () => {
    clearTimeout(timer);
    if (ms > 0) timer = setTimeout(cerrar, ms);
  };
  const aviso = h('div', { class: ['aviso', `aviso--${tipo}`], role: tipo === 'error' ? 'alert' : 'status' },
    h('span', { class: 'aviso__icono' }, icono(tipo === 'error' ? 'circle-alert' : tipo === 'ok' ? 'check' : 'info')),
    h('span', { class: 'aviso__texto' }, texto),
    deshacer && h('button', {
      type: 'button', class: 'aviso__accion',
      onClick: () => { cerrar(); try { deshacer(); } catch (e) { console.error(e); } },
    }, t('aviso.deshacer')),
    accion && h('button', {
      type: 'button', class: 'aviso__accion',
      onClick: () => { cerrar(); try { accion.alHacer(); } catch (e) { console.error(e); } },
    }, accion.texto),
    h('button', { type: 'button', class: 'aviso__cerrar boton-icono', 'aria-label': t('accion.cerrar'), onClick: cerrar },
      icono('x')),
  );
  // Mientras se lee o se apunta, no se va.
  aviso.addEventListener('pointerenter', () => clearTimeout(timer));
  aviso.addEventListener('pointerleave', programar);
  aviso.addEventListener('focusin', () => clearTimeout(timer));
  aviso.addEventListener('focusout', programar);
  const r = laRegion();
  r.append(aviso);
  while (r.children.length > 3) r.firstElementChild.remove();
  programar();
  return cerrar;
}
