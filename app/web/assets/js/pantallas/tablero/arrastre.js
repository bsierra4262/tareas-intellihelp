// Arrastrar y soltar (SortableJS) tarjetas entre listas, listas en el tablero y tableros en el lateral y en Inicio,
// y las alternativas sin arrastrar: `,` / `.` pasan la tarjeta enfocada a la lista anterior / siguiente (al final),
// Alt+↑/↓ la suben / bajan, Alt+←/→ en la cabecera de una lista la corren de lugar, y el botón "Mover…" de cada
// tarjeta abre un diálogo (para lectores de pantalla). Cada movimiento es un PATCH optimista: si falla, el store
// vuelve atrás (y con él el DOM) y se avisa.
// Lo puro (calcularMovimiento, destinoTeclado) se prueba en node; el resto toca el DOM sólo dentro de las funciones.
import Sortable from '../../../vendor/sortablejs-1.15.6/sortable.esm.js';
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { posicionParaIndice } from '../../nucleo/posiciones.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { registrarAtajo } from '../../nucleo/atajos.js';
import { abrirModal } from '../../componentes/modal.js';
import { abrirMenu } from '../../componentes/menu.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

/** Clave de un espejo entre los hermanos de una lista (las tarjetas usan su id; los espejos, otro espacio de ids). */
export const claveEspejo = (id) => `espejo:${id}`;

/**
 * Tarjetas y espejos (Task 27) de una lista, como hermanos {id: clave, position}: comparten las posiciones, así una
 * tarjeta soltada junto a un espejo queda a su lado (y al revés).
 */
const hermanosDeLista = (estado, listId) => [
  ...valores(estado, 'cards').filter((c) => c.listId === listId),
  ...valores(estado, 'mirrors').filter((m) => m.listId === listId).map((m) => ({ id: claveEspejo(m.id), position: m.position })),
];

/** Qué se mueve: tipo del store, ruta del PATCH, hermanos en el destino, cuerpo y clave entre los hermanos. */
const TIPOS = {
  tarjeta: {
    store: 'cards',
    ruta: (id) => `/api/cards/${enc(id)}`,
    hermanos: hermanosDeLista,
    cuerpo: (listId, position) => ({ listId, position }),
  },
  espejo: {
    store: 'mirrors',
    ruta: (id) => `/api/x/mirrors/${enc(id)}`,
    hermanos: hermanosDeLista,
    cuerpo: (listId, position) => ({ listId, position }),
    clave: claveEspejo,
  },
  lista: {
    store: 'lists',
    ruta: (id) => `/api/lists/${enc(id)}`,
    // Todas las listas con posición del tablero, también las archivadas (xLists): el servidor las cuenta.
    hermanos: (estado, boardId) => valores(estado, 'lists')
      .filter((l) => l.boardId === boardId && (l.type === 'active' || l.type === 'closed')),
    cuerpo: (_, position) => ({ position }),
  },
  tablero: {
    store: 'boards',
    ruta: (id) => `/api/boards/${enc(id)}`,
    hermanos: (estado, projectId) => valores(estado, 'boards').filter((b) => b.projectId === projectId),
    cuerpo: (_, position) => ({ position }),
  },
};

/**
 * PATCH para dejar `id` en `indice` dentro de `destinoId` (lista de la tarjeta, tablero de la lista o espacio del
 * tablero). `indice` cuenta entre lo que se ve (`visibles`: ids en orden, sin el que se mueve; por defecto todos):
 * con filtros activos se traduce contra todos los hermanos, así queda justo después de la vecina visible de arriba
 * (o antes de la primera visible) sin saltar por encima de las ocultas. Pura.
 */
export function calcularMovimiento({ estado, tipo, id, destinoId, indice, visibles = null }) {
  const def = TIPOS[tipo];
  if (!def) throw new Error(`calcularMovimiento: tipo desconocido "${tipo}"`);
  const ruta = def.ruta(String(id));
  id = def.clave ? def.clave(id) : String(id);
  destinoId = String(destinoId);
  const todos = def.hermanos(estado, destinoId).filter((x) => x.id !== id).sort(porPosicion);
  let k; // índice entre todos
  if (visibles == null) {
    k = Math.min(Math.max(0, indice), todos.length);
  } else {
    const vis = visibles.map(String).filter((v) => v !== id && todos.some((x) => x.id === v));
    const lugar = (v) => todos.findIndex((x) => x.id === v);
    if (!vis.length) k = todos.length;
    else if (indice <= 0) k = lugar(vis[0]);
    else k = lugar(vis[Math.min(indice, vis.length) - 1]) + 1;
  }
  const position = posicionParaIndice(todos.map((x) => x.position ?? null), k);
  return { ruta, cuerpo: def.cuerpo(destinoId, position) };
}

/**
 * A dónde va la tarjeta con el teclado. `listas`: ids de las listas del tablero en orden; `visibles(listId)`: ids
 * de las tarjetas que se ven en esa lista (por defecto todas, por posición). izquierda/derecha = al final de la
 * lista vecina; arriba/abajo = un lugar entre las visibles. Devuelve {listId, indice} (índice entre las visibles,
 * sin la tarjeta) o null si no hay a dónde ir. Pura.
 */
export function destinoTeclado({ estado, listas, cardId, direccion, visibles = null }) {
  cardId = String(cardId);
  const card = estado.cards?.get(cardId);
  if (!card) return null;
  const ver = visibles ?? ((listId) => TIPOS.tarjeta.hermanos(estado, listId).sort(porPosicion).map((c) => c.id));
  if (direccion === 'izquierda' || direccion === 'derecha') {
    const i = listas.indexOf(card.listId);
    if (i < 0) return null;
    const destino = listas[i + (direccion === 'izquierda' ? -1 : 1)];
    if (destino == null) return null;
    return { listId: destino, indice: ver(destino).filter((x) => x !== cardId).length };
  }
  const propias = ver(card.listId);
  const i = propias.indexOf(cardId);
  if (i < 0) return null;
  const nuevo = direccion === 'arriba' ? i - 1 : direccion === 'abajo' ? i + 1 : -1;
  if (nuevo < 0 || nuevo >= propias.length) return null;
  return { listId: card.listId, indice: nuevo };
}

// ---------------------------------------------------------------------------------------------------------------
// Navegador

// Un solo arrastre a la vez en toda la página. Ojo: Sortable#destroy() llama a _onDrop() y corta el arrastre que
// esté en curso, aunque sea de OTRO Sortable; por eso nadie rearma (ni destruye Sortables) mientras `enArrastre`:
// el tablero, el lateral e Inicio postergan su pintada y la hacen al soltar (alTerminarArrastre).
let enArrastre = false;
const alSoltar = new Set();

/** ¿Hay un arrastre en curso (tarjeta, lista o tablero)? */
export const hayArrastre = () => enArrastre;

/** `fn()` corre al terminar cada arrastre (para la pintada que se postergó). Devuelve cómo quitarlo. */
export function alTerminarArrastre(fn) {
  alSoltar.add(fn);
  return () => { alSoltar.delete(fn); };
}

export function empezarArrastre() {
  enArrastre = true;
  document.documentElement.classList.add('arrastrando');
}

/** Fuera del onEnd de Sortable (microtarea): el movimiento ya está en el store; avisa a quienes postergaron. */
export function terminarArrastre() {
  enArrastre = false;
  document.documentElement.classList.remove('arrastrando');
  for (const fn of [...alSoltar]) {
    try { fn(); } catch (e) { console.error(e); }
  }
}

const sinMovimiento = () => globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;

/** Opciones comunes de Sortable (toque largo en táctil, mismo comportamiento con mouse y dedo). */
export function opcionesBase(extra) {
  return {
    animation: sinMovimiento() ? 0 : 150,
    delay: 200,
    delayOnTouchOnly: true,
    fallbackTolerance: 4,
    // Fallback siempre: mismo arrastre con mouse y dedo, y sin el arrastre nativo del enlace de la tarjeta.
    forceFallback: true,
    // La copia que sigue al puntero va en <body>: adentro de la lista, reconciliar() la sacaría.
    fallbackOnBody: true,
    ghostClass: 'arrastre--hueco',
    chosenClass: 'arrastre--elegido',
    fallbackClass: 'arrastre--copia',
    preventOnFilter: false,
    ...extra,
  };
}

/**
 * Aplica el PATCH de `calcularMovimiento` como escritura optimista. Si falla, el store vuelve atrás y se avisa.
 * Devuelve la promesa (true si quedó, false si volvió atrás). Si no cambia nada, no pide y devuelve null.
 * `deps` ({pedir, avisar}) se reemplaza en los tests.
 */
export function aplicarMovimiento(store, tipo, id, destinoId, indice, visibles = null, deps = { pedir, avisar }) {
  const def = TIPOS[tipo];
  const mov = calcularMovimiento({ estado: store.estado, tipo, id, destinoId, indice, visibles });
  const actual = store.estado[def.store].get(String(id));
  if (actual && Object.entries(mov.cuerpo).every(([k, v]) => actual[k] === v)) return null;
  return store.optimista(def.store, id, mov.cuerpo, deps.pedir('PATCH', mov.ruta, mov.cuerpo))
    .then((r) => {
      if (r?.item) store.upsert(def.store, { ...store.estado[def.store].get(String(id)), ...r.item });
      return true;
    })
    .catch((e) => {
      console.error(e);
      deps.avisar(t('error.mover'), { tipo: 'error' });
      return false;
    });
}

/**
 * Después de soltar no se abre lo que se soltó: Sortable ya descarta ese clic (salvo en Chrome para Android, donde no
 * engancha su filtro); por las dudas, el clic que llegue enseguida a `el` se cancela (la mini respeta defaultPrevented).
 */
function sinClicAlSoltar(el) {
  let soltado = -Infinity;
  const alClic = (e) => {
    if (performance.now() - soltado < 400) { e.preventDefault(); e.stopPropagation(); }
  };
  el.addEventListener('click', alClic, true);
  return {
    soltar: () => { soltado = performance.now(); },
    quitar: () => el.removeEventListener('click', alClic, true),
  };
}

const idsEn = (padre, selector, atributo) => [...padre.children]
  .filter((x) => x.matches(selector))
  .map((x) => x.dataset[atributo]);

/** Clave de una mini entre sus hermanas: id de la tarjeta o claveEspejo(id) de un espejo (null si no es ninguna). */
const claveDe = (li) => (li.dataset.cardId ? li.dataset.cardId : li.dataset.espejoId ? claveEspejo(li.dataset.espejoId) : null);
const clavesEn = (ul) => [...ul.children].map(claveDe).filter(Boolean);

let activo = null; // el tablero montado (para moverConTeclado)

/** Mueve con el teclado la tarjeta `cardId` del tablero abierto. Devuelve false si no hay a dónde. */
export function moverConTeclado(cardId, direccion) {
  return activo?.moverConTeclado(cardId, direccion) ?? false;
}

/**
 * Activa el arrastre en el lienzo del tablero (`.tablero__lienzo`, con `.tablero__listas` adentro).
 * opciones: {store, boardId, puedeEditar(): bool, alTerminar()} — alTerminar corre al soltar, ya con el
 * movimiento en el store: el tablero repinta (lo que se postergó mientras se arrastraba, y el DOM que Sortable
 * dejó distinto del store si el movimiento no cambió nada).
 * Devuelve {sincronizar(), ocupado(), moverConTeclado, moverLista(listId, delta), decorarTarjeta(li, d), destruir()}.
 * `sincronizar()` va después de cada pintada: crea / quita los Sortable de las listas nuevas o borradas; con un
 * lector no se crea ninguno.
 */
export function activarArrastre(contenedorTablero, { store, boardId, puedeEditar, alTerminar = null }) {
  const lienzo = contenedorTablero;
  const listasEl = lienzo.querySelector('.tablero__listas');
  const sortables = new Map(); // elemento → Sortable
  const anuncio = h('div', { class: 'solo-lectores', 'aria-live': 'polite', 'aria-atomic': 'true' });
  lienzo.append(anuncio);

  function anunciar(texto) {
    anuncio.textContent = '';
    // En otro cuadro: si el texto se repite, el lector lo vuelve a leer.
    requestAnimationFrame(() => { anuncio.textContent = texto; });
  }

  const clics = sinClicAlSoltar(lienzo);
  const quitarAlSoltar = alTerminarArrastre(() => alTerminar?.());
  /** Al soltar: el movimiento se aplica fuera del onEnd de Sortable (así nada se destruye adentro de él). */
  function soltar(aplicar) {
    clics.soltar();
    queueMicrotask(() => {
      try { aplicar(); } catch (e) { console.error(e); }
      terminarArrastre();
    });
  }

  const listaDe = (el) => el.closest('[data-list-id]')?.dataset.listId ?? null;
  const ulDe = (listId) => listasEl.querySelector(`.lista[data-list-id="${CSS.escape(listId)}"] .lista__tarjetas`);
  const visiblesDe = (listId) => {
    const ul = ulDe(listId);
    return ul ? clavesEn(ul) : [];
  };
  const listasEnOrden = () => idsEn(listasEl, '.lista[data-list-id]:not(.lista--pendiente)', 'listId');

  function soltarTarjeta(evt) {
    const li = evt.item;
    const ul = li.parentElement;
    const listId = ul ? listaDe(ul) : null;
    const hermanos = ul ? [...ul.children].filter(claveDe) : [];
    const cambio = listId && !(evt.from === evt.to && evt.oldIndex === evt.newIndex);
    const espejo = li.dataset.espejoId ?? null;
    soltar(() => {
      if (cambio) {
        aplicarMovimiento(store, espejo ? 'espejo' : 'tarjeta', espejo ?? li.dataset.cardId, listId, hermanos.indexOf(li),
          hermanos.filter((x) => x !== li).map(claveDe));
      }
    });
  }

  function soltarLista(evt) {
    const el = evt.item;
    const hermanas = [...listasEl.children].filter((x) => x.dataset.listId && !x.classList.contains('lista--pendiente'));
    const cambio = evt.oldIndex !== evt.newIndex;
    soltar(() => {
      if (cambio) {
        aplicarMovimiento(store, 'lista', el.dataset.listId, boardId, hermanas.indexOf(el),
          hermanas.filter((x) => x !== el).map((x) => x.dataset.listId));
      }
    });
  }

  function crearSortable(el) {
    if (el === listasEl) {
      return Sortable.create(el, opcionesBase({
        group: 'listas',
        draggable: '.lista',
        handle: '.lista__cabecera',
        filter: '.lista--pendiente, .editar-lugar',
        direction: 'horizontal',
        onStart: empezarArrastre,
        onEnd: soltarLista,
      }));
    }
    return Sortable.create(el, opcionesBase({
      group: 'tarjetas',
      draggable: '.tarjeta-mini',
      filter: '.tarjeta-mini--pendiente',
      // Una lista que se está creando todavía no tiene id: no recibe tarjetas.
      onMove: (evt) => !evt.to.closest('.lista--pendiente'),
      onStart: empezarArrastre,
      onEnd: soltarTarjeta,
    }));
  }

  function sincronizar() {
    const quiero = puedeEditar() ? new Set([listasEl, ...listasEl.querySelectorAll('.lista__tarjetas')]) : new Set();
    for (const [el, s] of sortables) {
      if (!quiero.has(el) || !el.isConnected) { s.destroy(); sortables.delete(el); }
    }
    for (const el of quiero) if (!sortables.has(el)) sortables.set(el, crearSortable(el));
  }

  /** Después de pintar: el foco vuelve al mismo control de lo que se movió (reconciliar lo sacó del DOM). */
  function reenfocar(selector) {
    requestAnimationFrame(() => {
      const el = lienzo.querySelector(selector);
      if (!el) return;
      el.focus();
      el.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
    });
  }

  const nombreLista = (listId) => store.estado.lists.get(listId)?.name ?? '';

  function anunciarTarjeta(cardId) {
    requestAnimationFrame(() => {
      const card = store.estado.cards.get(cardId);
      if (!card) return;
      const ids = visiblesDe(card.listId);
      anunciar(t('arrastre.tarjetaMovida', {
        nombre: card.name ?? '', lista: nombreLista(card.listId), posicion: ids.indexOf(cardId) + 1, total: ids.length,
      }));
    });
  }

  function moverTarjeta(cardId, direccion) {
    if (!puedeEditar()) return false;
    cardId = String(cardId);
    const d = destinoTeclado({ estado: store.estado, listas: listasEnOrden(), cardId, direccion, visibles: visiblesDe });
    if (!d) {
      anunciar(t(direccion === 'izquierda' || direccion === 'derecha' ? 'arrastre.sinLista' : 'arrastre.sinLugar'));
      return false;
    }
    const enfocado = document.activeElement?.closest?.('.tarjeta-mini') ? document.activeElement.className : '';
    const promesa = aplicarMovimiento(store, 'tarjeta', cardId, d.listId, d.indice,
      visiblesDe(d.listId).filter((x) => x !== cardId));
    if (!promesa) { anunciar(t('arrastre.sinCambio')); return false; }
    const selector = `.tarjeta-mini[data-card-id="${CSS.escape(cardId)}"] ${enfocado.includes('tarjeta-mini__mover') ? '.tarjeta-mini__mover' : '.tarjeta-mini__enlace'}`;
    reenfocar(selector);
    // Se anuncia cuando el servidor confirma; si vuelve atrás, el aviso de error (aria-live) lo dice.
    promesa.then((ok) => { if (ok) anunciarTarjeta(cardId); else reenfocar(selector); });
    return true;
  }

  /** Corre la lista `delta` lugares (-1 izquierda, +1 derecha) entre las visibles. */
  function moverLista(listId, delta, enfocar = '.lista__menu') {
    if (!puedeEditar()) return false;
    listId = String(listId);
    const ids = listasEnOrden();
    const i = ids.indexOf(listId);
    const nuevo = i + delta;
    if (i < 0 || nuevo < 0 || nuevo >= ids.length) {
      anunciar(t('arrastre.sinLugar'));
      return false;
    }
    const promesa = aplicarMovimiento(store, 'lista', listId, boardId, nuevo, ids.filter((x) => x !== listId));
    if (!promesa) { anunciar(t('arrastre.sinCambio')); return false; }
    const selector = `.lista[data-list-id="${CSS.escape(listId)}"] ${enfocar}`;
    reenfocar(selector);
    promesa.then((ok) => {
      if (!ok) { reenfocar(selector); return; }
      requestAnimationFrame(() => {
        const orden = listasEnOrden();
        anunciar(t('arrastre.listaMovida', { nombre: nombreLista(listId), posicion: orden.indexOf(listId) + 1, total: orden.length }));
      });
    });
    return true;
  }

  /**
   * Diálogo "Mover tarjeta" (o espejo, `tipo` 'espejo'): lista y posición con <select> (la alternativa para lectores
   * de pantalla).
   */
  function abrirMover(cardId, tipo = 'tarjeta') {
    const esEspejo = tipo === 'espejo';
    const item = store.estado[esEspejo ? 'mirrors' : 'cards'].get(String(cardId));
    if (!item || !puedeEditar()) return;
    const clave = esEspejo ? claveEspejo(item.id) : item.id;
    const nombreItem = esEspejo ? (item.source?.card?.name || t('espejos.espejo')) : (item.name ?? '');
    const card = { id: item.id, listId: item.listId, name: nombreItem };
    const listas = listasEnOrden();
    const selLista = h('select', { id: `mover-lista-${card.id}` },
      listas.map((id) => h('option', { value: id, selected: id === card.listId }, nombreLista(id))));
    const selPos = h('select', { id: `mover-pos-${card.id}` });
    function opcionesPosicion() {
      const destino = selLista.value;
      const otras = TIPOS.tarjeta.hermanos(store.estado, destino).filter((c) => c.id !== clave).sort(porPosicion);
      const actual = destino === card.listId ? TIPOS.tarjeta.hermanos(store.estado, destino).sort(porPosicion).findIndex((c) => c.id === clave) : otras.length;
      selPos.replaceChildren(...Array.from({ length: otras.length + 1 }, (_, i) =>
        h('option', { value: String(i), selected: i === actual }, String(i + 1))));
    }
    selLista.addEventListener('change', opcionesPosicion);
    opcionesPosicion();
    let modal = null;
    let movida = false;
    const form = h('form', { class: 'formulario', onSubmit: (e) => {
      e.preventDefault();
      const listId = selLista.value;
      const promesa = aplicarMovimiento(store, tipo, card.id, listId, Number(selPos.value));
      movida = !!promesa;
      modal.cerrar();
      if (!promesa) anunciar(t('arrastre.sinCambio'));
      else if (!esEspejo) promesa.then((ok) => { if (ok) anunciarTarjeta(card.id); });
      else promesa.then((ok) => { if (ok) anunciar(t('espejos.movido', { lista: nombreLista(listId) })); });
    } },
    h('div', { class: 'campo' }, h('label', { htmlFor: selLista.id }, t('arrastre.lista')), selLista),
    h('div', { class: 'campo' }, h('label', { htmlFor: selPos.id }, t('arrastre.posicion')), selPos),
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
      h('button', { type: 'submit', class: 'boton boton--primario' }, t('arrastre.mover'))));
    modal = abrirModal({
      titulo: t('arrastre.moverTitulo', { nombre: card.name ?? '' }), contenido: form, enfocar: selLista,
      // En otra lista la mini se arma de nuevo: el foco vuelve a su botón "Mover…" (el de antes ya no está).
      alCerrar: () => {
        if (movida) reenfocar(`.tarjeta-mini[data-${esEspejo ? 'espejo' : 'card'}-id="${CSS.escape(card.id)}"] .tarjeta-mini__mover`);
      },
    });
  }

  /** Suma a la mini el botón "Mover…" (sólo con permiso de edición y si la tarjeta ya existe en el servidor). */
  function decorarTarjeta(li, d) {
    if (!puedeEditar() || d.pendiente) return li;
    li.append(h('button', {
      type: 'button', class: 'tarjeta-mini__mover', 'aria-haspopup': 'dialog',
      'aria-label': t('arrastre.moverTarjeta', { nombre: d.nombre }), title: t('arrastre.mover'),
      onClick: (e) => { e.preventDefault(); e.stopPropagation(); abrirMover(d.id); },
    }, icono('move')));
    return li;
  }

  /**
   * Menú del espejo (Task 27), para quien edita: abrir la tarjeta original, "Mover…" (sin arrastrar) y quitar el
   * espejo. `acciones.quitar(id)` lo pone la pantalla.
   */
  function decorarEspejo(li, d, acciones) {
    if (!puedeEditar()) return li;
    const boton = h('button', {
      type: 'button', class: 'tarjeta-mini__mover tarjeta-mini__menu-espejo', 'aria-haspopup': 'menu',
      'aria-label': t('espejos.acciones', { nombre: d.nombre || t('espejos.espejo') }), title: t('espejos.accionesCorto'),
      onClick: (e) => {
        e.preventDefault();
        e.stopPropagation();
        abrirMenu(boton, [
          !d.sinAcceso && !d.cargando ? { texto: t('espejos.abrirOriginal'), icono: 'external-link',
            accion: () => li.querySelector('a.tarjeta-mini__enlace')?.click() } : null,
          { texto: t('arrastre.mover'), icono: 'move', accion: () => abrirMover(d.id, 'espejo') },
          { tipo: 'separador' },
          { texto: t('espejos.quitar'), icono: 'trash-2', peligro: true, accion: () => acciones.quitar(d.id) },
        ], { etiqueta: t('espejos.accionesCorto') });
      },
    }, icono('ellipsis'));
    li.append(boton);
    return li;
  }

  // Alt+↑/↓ sobre una tarjeta y Alt+←/→ sobre la cabecera de una lista (`,` y `.` van por atajos.js).
  function alTeclado(e) {
    if (!e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.defaultPrevented) return;
    if (e.target.closest?.('input, textarea, select, [contenteditable]')) return;
    const card = e.target.closest?.('.tarjeta-mini[data-card-id]');
    if (card && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
      e.preventDefault();
      moverTarjeta(card.dataset.cardId, e.key === 'ArrowUp' ? 'arriba' : 'abajo');
      return;
    }
    const cabecera = e.target.closest?.('.lista__cabecera');
    if (cabecera && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
      e.preventDefault();
      const clase = e.target.classList.contains('lista__nombre') ? '.lista__nombre' : '.lista__menu';
      moverLista(listaDe(cabecera), e.key === 'ArrowLeft' ? -1 : 1, clase);
    }
  }
  lienzo.addEventListener('keydown', alTeclado);

  const tarjetaEnfocada = () => {
    const li = document.activeElement?.closest?.('.tarjeta-mini[data-card-id]');
    return li && lienzo.contains(li) ? li.dataset.cardId : null;
  };
  const quitarAtajos = [
    registrarAtajo(',', () => { const id = tarjetaEnfocada(); if (id) moverTarjeta(id, 'izquierda'); },
      { ambito: 'tablero', escribe: true, descripcion: t('atajos.moverIzquierda') }),
    registrarAtajo('.', () => { const id = tarjetaEnfocada(); if (id) moverTarjeta(id, 'derecha'); },
      { ambito: 'tablero', escribe: true, descripcion: t('atajos.moverDerecha') }),
  ];

  const instancia = {
    sincronizar,
    ocupado: hayArrastre,
    moverConTeclado: moverTarjeta,
    moverLista,
    decorarTarjeta,
    decorarEspejo,
    destruir() {
      for (const s of sortables.values()) s.destroy();
      sortables.clear();
      for (const fn of quitarAtajos) fn();
      lienzo.removeEventListener('keydown', alTeclado);
      clics.quitar();
      quitarAlSoltar();
      anuncio.remove();
      if (activo === instancia) activo = null;
    },
  };
  activo = instancia;
  sincronizar();
  return instancia;
}

/** Id del tablero de un <li> del lateral (enlace /boards/:id) o de Inicio (data-clave). */
function idTablero(li) {
  if (li.dataset.clave) return li.dataset.clave;
  const href = li.querySelector('a[href^="/boards/"]')?.getAttribute('href');
  return href ? decodeURIComponent(href.slice('/boards/'.length)) : null;
}

/**
 * Tableros reordenables en el lateral y en Inicio: `pares` = [[ul, projectId], ...] de los espacios que el usuario
 * administra (sólo el manager cambia la posición de un tablero). Devuelve la función que los quita (antes de
 * rearmar; nunca mientras hayArrastre()). Al soltar, ya fuera del onEnd de Sortable, aplica el movimiento y avisa a
 * los de alTerminarArrastre() (la pintada que se postergó, o corregir el DOM si el movimiento no cambió nada).
 */
export function ordenarTableros(store, pares) {
  const clics = [];
  const creados = pares.filter(([ul]) => ul).map(([ul, projectId]) => {
    const c = sinClicAlSoltar(ul);
    clics.push(c);
    return Sortable.create(ul, opcionesBase({
      group: `tableros-${projectId}`,
      draggable: 'li',
      filter: '.mosaico--crear, .mosaico--cargando',
      onMove: (evt) => !evt.related?.classList.contains('mosaico--crear') || evt.willInsertAfter === false,
      onStart: empezarArrastre,
      onEnd: (evt) => {
        c.soltar();
        const hermanos = [...ul.children].filter((x) => idTablero(x));
        const id = idTablero(evt.item);
        const indice = hermanos.indexOf(evt.item);
        const visibles = hermanos.filter((x) => x !== evt.item).map(idTablero);
        const cambio = id && evt.oldIndex !== evt.newIndex;
        queueMicrotask(() => {
          if (cambio) {
            try { aplicarMovimiento(store, 'tablero', id, projectId, indice, visibles); } catch (e) { console.error(e); }
          }
          terminarArrastre();
        });
      },
    }));
  });
  const quitar = () => {
    for (const s of creados) s.destroy();
    for (const c of clics) c.quitar();
  };
  return quitar;
}
