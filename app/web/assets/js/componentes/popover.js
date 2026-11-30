// Panel flotante pegado a un ancla (menús, selectores). Uno solo abierto a la vez.
// Esc (en el panel o en el ancla) y clic afuera cierran; Esc devuelve el foco al ancla. ↑/↓/Inicio/Fin recorren
// los [role^=menuitem]; en un menú, Tab cierra y sigue desde el ancla. Abrir otra vez desde la misma ancla
// cierra (el botón alterna). Un panel que no es menú es un role=dialog no modal. La posición va por variables CSS (--pop-x, --pop-y) con style.setProperty (CSP).
import { h } from '../nucleo/dom.js';

let abierto = null;
const MARGEN = 8;

function itemsDe(panel) {
  return [...panel.querySelectorAll('[role^=menuitem]')].filter((el) => !el.disabled && !el.closest('[hidden]'));
}

function ubicar(panel, ancla) {
  const r = ancla.getBoundingClientRect();
  const ancho = panel.offsetWidth;
  const alto = panel.offsetHeight;
  const vw = document.documentElement.clientWidth;
  const vh = window.innerHeight;
  // Alineado al borde izquierdo del ancla; si no entra, al derecho; nunca fuera de la pantalla.
  let x = r.left;
  if (x + ancho > vw - MARGEN) x = r.right - ancho;
  x = Math.max(MARGEN, Math.min(x, vw - ancho - MARGEN));
  let y = r.bottom + 6;
  if (y + alto > vh - MARGEN && r.top - alto - 6 > MARGEN) y = r.top - alto - 6;
  panel.style.setProperty('--pop-x', `${Math.round(x)}px`);
  panel.style.setProperty('--pop-y', `${Math.round(Math.max(MARGEN, y))}px`);
}

/**
 * Abre `contenido` junto a `ancla`. Devuelve `{cerrar, panel}`. `alCerrar()` corre una vez.
 * `etiqueta`: nombre accesible del panel (si el contenido no es un menú con su propio aria-label).
 * Si ya estaba abierto desde la misma `ancla`, lo cierra y devuelve ese mismo objeto (ya cerrado).
 */
export function abrirPopover(ancla, contenido, { alCerrar = null, etiqueta = null, clase = null } = {}) {
  if (abierto?.ancla === ancla) {
    const previo = abierto;
    previo.cerrar();
    return previo;
  }
  abierto?.cerrar({ devolverFoco: false });
  const panel = h('div', { class: ['popover', clase], 'aria-label': etiqueta }, contenido);
  const esMenu = !!panel.querySelector('[role=menu]');
  if (!esMenu) panel.setAttribute('role', 'dialog');
  let cerrado = false;

  function alTeclear(e) {
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      cerrar();
      return;
    }
    // Tab: el foco vuelve al ancla y el navegador sigue desde ahí (al siguiente o, con Shift, al anterior).
    if (esMenu && e.key === 'Tab') { cerrar(); return; }
    const items = itemsDe(panel);
    if (!items.length) return;
    const i = items.indexOf(document.activeElement);
    let destino = null;
    if (e.key === 'ArrowDown') destino = items[(i + 1) % items.length];
    else if (e.key === 'ArrowUp') destino = items[(i - 1 + items.length) % items.length];
    else if (e.key === 'Home') destino = items[0];
    else if (e.key === 'End') destino = items[items.length - 1];
    if (destino) { e.preventDefault(); destino.focus(); }
  }

  function alApretarAfuera(e) {
    if (panel.contains(e.target) || ancla.contains(e.target)) return;
    cerrar({ devolverFoco: false });
  }

  const reubicar = () => ubicar(panel, ancla);

  function escEnAncla(e) {
    if (e.key !== 'Escape') return;
    e.preventDefault();
    e.stopPropagation();
    cerrar();
  }

  function cerrar({ devolverFoco = true } = {}) {
    if (cerrado) return;
    cerrado = true;
    if (abierto?.panel === panel) abierto = null;
    document.removeEventListener('pointerdown', alApretarAfuera, true);
    window.removeEventListener('resize', reubicar);
    ancla.removeEventListener('keydown', escEnAncla);
    panel.remove();
    ancla.setAttribute('aria-expanded', 'false');
    if (devolverFoco && ancla.isConnected) ancla.focus();
    try { alCerrar?.(); } catch (err) { console.error(err); }
  }

  panel.addEventListener('keydown', alTeclear);
  ancla.addEventListener('keydown', escEnAncla);
  document.addEventListener('pointerdown', alApretarAfuera, true);
  window.addEventListener('resize', reubicar);
  // Dentro de un <dialog> abierto el panel va en el diálogo (si no, quedaría debajo de la capa superior).
  (ancla.closest('dialog[open]') ?? document.body).append(panel);
  ancla.setAttribute('aria-expanded', 'true');
  reubicar();
  const primero = itemsDe(panel).find((el) => el.getAttribute('aria-checked') === 'true') ?? itemsDe(panel)[0]
    ?? panel.querySelector('input, select, textarea, button, [tabindex]');
  primero?.focus();
  abierto = { cerrar, panel, ancla };
  return abierto;
}

/** Cierra el popover abierto, si hay. */
export function cerrarPopover() {
  abierto?.cerrar({ devolverFoco: false });
}
