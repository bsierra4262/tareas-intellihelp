// Menú de acciones (role=menu) para abrir en un popover.
// Ítems: {texto, icono?, accion?, peligro?, atajo?} · {tipo:'radio', texto, marcado, accion} ·
// {tipo:'grupo', texto, items:[...]} · {tipo:'separador'} · {tipo:'nodo', elemento} (texto suelto: va con role=none;
// si es un encabezado, mejor la opción `cabecera` de abrirMenu, que queda fuera del role=menu) ·
// {tipo:'formulario', texto, icono?, action, campos}
// (este último es un <form method=post> real: p. ej. Salir, que el servidor espera como formulario con `csrf`).
import { h, icono as crearIcono } from '../nucleo/dom.js';
import { abrirPopover } from './popover.js';

function contenidoItem({ texto, icono, atajo }) {
  return [
    icono ? h('span', { class: 'menu__icono' }, crearIcono(icono)) : h('span', { class: 'menu__icono' }),
    h('span', { class: 'menu__texto' }, texto),
    atajo ? h('kbd', { class: 'menu__atajo', 'aria-hidden': 'true' }, atajo) : null,
  ];
}

function crearItem(item, cerrar) {
  if (item.tipo === 'nodo') return h('div', { class: 'menu__nodo', role: 'none' }, item.elemento);
  if (item.tipo === 'separador') return h('div', { class: 'menu__separador', role: 'separator' });
  if (item.tipo === 'grupo') {
    return h('div', { class: 'menu__grupo', role: 'group', 'aria-label': item.texto },
      h('div', { class: 'menu__titulo', 'aria-hidden': 'true' }, item.texto),
      item.items.map((it) => crearItem(it, cerrar)));
  }
  if (item.tipo === 'formulario') {
    return h('form', { class: 'menu__form', method: 'post', action: item.action, role: 'none' },
      Object.entries(item.campos ?? {}).map(([name, value]) => h('input', { type: 'hidden', name, value })),
      h('button', { type: 'submit', class: ['menu__item', item.peligro && 'menu__item--peligro'], role: 'menuitem',
        tabIndex: -1 }, contenidoItem(item)));
  }
  const radio = item.tipo === 'radio';
  return h('button', {
    type: 'button',
    class: ['menu__item', item.peligro && 'menu__item--peligro'],
    role: radio ? 'menuitemradio' : 'menuitem',
    'aria-checked': radio ? String(!!item.marcado) : null,
    'aria-keyshortcuts': item.atajo || null,
    tabIndex: -1,
    // aria-disabled (no disabled): sigue enfocable y se anuncia, pero no hace nada.
    'aria-disabled': item.deshabilitado ? 'true' : null,
    onClick: () => {
      if (item.deshabilitado) return;
      cerrar();
      try { item.accion?.(); } catch (e) { console.error(e); }
    },
  }, contenidoItem({ ...item, icono: radio ? (item.marcado ? 'check' : null) : item.icono }));
}

/** Arma el elemento del menú. `cerrar` se llama antes de cada acción. */
export function crearMenu(items, { etiqueta, cerrar = () => {} } = {}) {
  return h('div', { class: 'menu', role: 'menu', 'aria-label': etiqueta },
    items.filter(Boolean).map((it) => crearItem(it, cerrar)));
}

/**
 * Abre un menú junto a `ancla` (con foco en el primer ítem o en la opción marcada); si ya estaba abierto desde esa
 * ancla, lo cierra. `cabecera`: nodo informativo arriba, fuera del role=menu. Devuelve `{cerrar}`.
 */
export function abrirMenu(ancla, items, { etiqueta, alCerrar = null, cabecera = null } = {}) {
  let pop = null;
  // Al elegir, el foco vuelve al ancla (la acción puede moverlo después, p. ej. abriendo una modal).
  const menu = crearMenu(items, { etiqueta, cerrar: () => pop?.cerrar() });
  pop = abrirPopover(ancla, cabecera ? [cabecera, menu] : menu, { alCerrar, clase: 'popover--menu' });
  return pop;
}
