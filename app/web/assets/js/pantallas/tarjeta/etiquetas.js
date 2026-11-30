// Etiquetas de la tarjeta: la ficha (etiquetas con nombre + agregar) y el selector, que además crea, edita y borra
// etiquetas del tablero (quien edita). Escrituras: POST/DELETE /api/cards/:cardId/card-labels[/labelId::labelId],
// POST /api/boards/:boardId/labels {position, name, color}, PATCH/DELETE /api/labels/:id.
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { porPosicion, etiquetasDeTarjeta } from '../../nucleo/selectores.js';
import { POS_GAP } from '../../nucleo/posiciones.js';
import { abrirSelectorEtiquetas, muestraEtiqueta, nombreColor } from '../../componentes/selector_etiquetas.js';
import { idTemporal } from '../tablero/lista.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

/** Etiquetas del tablero por posición. Pura. */
export function etiquetasTablero(estado, boardId) {
  return valores(estado, 'labels').filter((l) => l.boardId === boardId).sort(porPosicion);
}

/** Pone (`marcar`) o saca `etiqueta` de la tarjeta. Optimista; si falla, vuelve atrás y tira el error. */
export async function alternarEtiqueta(ctx, etiqueta, marcar) {
  const { store, cardId } = ctx;
  const filas = valores(store.estado, 'cardLabels').filter((cl) => cl.cardId === cardId && cl.labelId === etiqueta.id);
  if (marcar) {
    if (filas.length) return;
    const tmp = idTemporal();
    store.upsert('cardLabels', { id: tmp, cardId, labelId: etiqueta.id });
    try {
      const r = await pedir('POST', `/api/cards/${enc(cardId)}/card-labels`, { labelId: etiqueta.id });
      store.lote(() => {
        store.quitar('cardLabels', tmp);
        store.aplicar(r, 'cardLabels');
      });
    } catch (e) {
      store.quitar('cardLabels', tmp);
      if (e?.status === 409) return;
      ctx.error(e);
      throw e;
    }
    return;
  }
  if (!filas.length) return;
  store.lote(() => { for (const cl of filas) store.quitar('cardLabels', cl.id); });
  try {
    await pedir('DELETE', `/api/cards/${enc(cardId)}/card-labels/labelId:${enc(etiqueta.id)}`);
  } catch (e) {
    if (e?.status === 404) return;
    store.lote(() => { for (const cl of filas) store.upsert('cardLabels', cl); });
    ctx.error(e);
    throw e;
  }
}

async function crearEtiqueta(ctx, { name, color }) {
  const { store } = ctx;
  const boardId = ctx.boardId();
  const ultima = etiquetasTablero(store.estado, boardId).at(-1);
  const r = await pedir('POST', `/api/boards/${enc(boardId)}/labels`, { position: (ultima?.position ?? 0) + POS_GAP, name, color });
  store.aplicar(r, 'labels');
  // Como al crearla desde una tarjeta: queda puesta en esa tarjeta.
  if (r?.item) await alternarEtiqueta(ctx, r.item, true).catch(() => {});
}

async function editarEtiqueta(ctx, etiqueta, cambios) {
  const { store } = ctx;
  const r = await store.optimista('labels', etiqueta.id, cambios, pedir('PATCH', `/api/labels/${enc(etiqueta.id)}`, cambios));
  if (r?.item) store.upsert('labels', { ...store.estado.labels.get(etiqueta.id), ...r.item });
}

async function borrarEtiqueta(ctx, etiqueta) {
  const { store } = ctx;
  await pedir('DELETE', `/api/labels/${enc(etiqueta.id)}`);
  store.lote(() => {
    for (const cl of valores(store.estado, 'cardLabels')) if (cl.labelId === etiqueta.id) store.quitar('cardLabels', cl.id);
    store.quitar('labels', etiqueta.id);
  });
}

/** Abre el selector de etiquetas junto a `ancla`. */
export function abrirEtiquetas(ancla, ctx) {
  const { store, cardId } = ctx;
  let quitar = null;
  const sel = abrirSelectorEtiquetas(ancla, {
    etiquetas: () => etiquetasTablero(store.estado, ctx.boardId()),
    marcadas: () => new Set(etiquetasDeTarjeta(store.estado, cardId).map((l) => l.id)),
    alAlternar: (l, marcar) => alternarEtiqueta(ctx, l, marcar).catch(() => {}),
    puedeEditar: ctx.caps().editar,
    alCrear: (datos) => crearEtiqueta(ctx, datos),
    alEditar: (l, datos) => editarEtiqueta(ctx, l, datos),
    alBorrar: (l) => borrarEtiqueta(ctx, l),
    alCerrar: () => quitar?.(),
  });
  quitar = store.suscribir(() => sel.refrescar());
}

/** Ficha "Etiquetas" (sólo si tiene alguna): las etiquetas con nombre y el botón para agregar. */
export function crearEtiquetas(ctx) {
  const lista = h('ul', { class: 'ficha__etiquetas', role: 'list' });
  const agregar = h('button', { type: 'button', class: 'ficha__agregar', 'aria-label': t('detalle.agregarEtiqueta'),
    title: t('detalle.agregarEtiqueta'), 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
    onClick: () => abrirEtiquetas(agregar, ctx) }, icono('plus'));
  const el = h('div', { class: 'ficha', role: 'group', 'aria-label': t('detalle.etiquetas') },
    h('h3', { class: 'ficha__titulo' }, t('detalle.etiquetas')),
    h('div', { class: 'ficha__fila' }, lista, agregar));
  let firma = '';

  function pintar(estado, card, caps) {
    const etiquetas = etiquetasDeTarjeta(estado, card.id);
    el.hidden = !etiquetas.length;
    agregar.hidden = !caps.editar;
    const nueva = JSON.stringify([caps.editar, etiquetas.map((l) => [l.id, l.name, l.color])]);
    if (nueva === firma) return;
    firma = nueva;
    lista.replaceChildren(...etiquetas.map((l) => {
      // Quien edita abre el selector tocando la etiqueta; quien lee sólo la ve.
      const muestra = muestraEtiqueta(l, { clase: 'etiqueta' });
      if (!l.name) muestra.append(h('span', { class: 'solo-lectores' }, nombreColor(l.color)));
      if (!caps.editar) return h('li', { title: nombreColor(l.color) }, muestra);
      const boton = h('button', { type: 'button', class: 'ficha__etiqueta', title: nombreColor(l.color),
        'aria-haspopup': 'dialog', 'aria-expanded': 'false', onClick: () => abrirEtiquetas(boton, ctx) }, muestra);
      return h('li', {}, boton);
    }));
  }

  return { el, pintar };
}
