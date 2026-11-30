// Miembros de la tarjeta: la ficha (avatares + agregar) y el selector con los miembros del tablero.
// Escrituras: POST /api/cards/:cardId/card-memberships {userId} y DELETE …/card-memberships/userId::userId,
// optimistas (una membresía provisoria en el store hasta que responde el servidor).
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { miembrosDeTarjeta } from '../../nucleo/selectores.js';
import { avatar } from '../../componentes/avatar.js';
import { abrirSelectorUsuarios } from '../../componentes/selector_usuarios.js';
import { idTemporal } from '../tablero/lista.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const nombreDe = (u) => u?.name || u?.username || '';

/** Usuarios miembros del tablero, por nombre. Pura. */
export function miembrosTablero(estado, boardId) {
  return valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId)
    .map((m) => estado.users?.get(m.userId)).filter(Boolean)
    .sort((a, b) => nombreDe(a).localeCompare(nombreDe(b)));
}

/** ¿`userId` es miembro de la tarjeta? */
export function esMiembro(estado, cardId, userId) {
  return valores(estado, 'cardMemberships').some((m) => m.cardId === cardId && m.userId === userId);
}

/** Suma (`marcar`) o saca a `usuario` de la tarjeta. Optimista; si falla, vuelve atrás y tira el error. */
export async function alternarMiembro(ctx, usuario, marcar) {
  const { store, cardId } = ctx;
  if (marcar) {
    if (esMiembro(store.estado, cardId, usuario.id)) return;
    const tmp = idTemporal();
    store.upsert('cardMemberships', { id: tmp, cardId, userId: usuario.id });
    try {
      const r = await pedir('POST', `/api/cards/${enc(cardId)}/card-memberships`, { userId: usuario.id });
      store.lote(() => {
        store.quitar('cardMemberships', tmp);
        store.aplicar(r, 'cardMemberships');
      });
    } catch (e) {
      store.quitar('cardMemberships', tmp);
      if (e?.status === 409) return; // ya era miembro (otra pestaña): da igual
      ctx.error(e);
      throw e;
    }
    return;
  }
  const filas = valores(store.estado, 'cardMemberships').filter((m) => m.cardId === cardId && m.userId === usuario.id);
  if (!filas.length) return;
  store.lote(() => { for (const m of filas) store.quitar('cardMemberships', m.id); });
  try {
    await pedir('DELETE', `/api/cards/${enc(cardId)}/card-memberships/userId:${enc(usuario.id)}`);
  } catch (e) {
    if (e?.status === 404) return; // ya no estaba
    store.lote(() => { for (const m of filas) store.upsert('cardMemberships', m); });
    ctx.error(e);
    throw e;
  }
}

/** Abre el selector de miembros junto a `ancla`. */
export function abrirMiembros(ancla, ctx) {
  const { store, cardId } = ctx;
  let quitar = null;
  const sel = abrirSelectorUsuarios(ancla, {
    titulo: t('detalle.miembros'),
    usuarios: () => miembrosTablero(store.estado, ctx.boardId()),
    marcados: () => new Set(miembrosDeTarjeta(store.estado, cardId).map((u) => u.id)),
    alAlternar: (u, marcar) => alternarMiembro(ctx, u, marcar).catch(() => {}),
    vacio: t('detalle.sinMiembrosTablero'),
    alCerrar: () => quitar?.(),
  });
  quitar = store.suscribir(() => sel.refrescar());
}

/** Ficha "Miembros" (sólo si hay alguno): avatares y, para quien edita, el botón para sumar. */
export function crearMiembros(ctx) {
  const lista = h('ul', { class: 'ficha__avatares', role: 'list' });
  const agregar = h('button', { type: 'button', class: 'ficha__agregar', 'aria-label': t('detalle.agregarMiembro'),
    title: t('detalle.agregarMiembro'), 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
    onClick: () => abrirMiembros(agregar, ctx) }, icono('plus'));
  const el = h('div', { class: 'ficha', role: 'group', 'aria-label': t('detalle.miembros') },
    h('h3', { class: 'ficha__titulo' }, t('detalle.miembros')),
    h('div', { class: 'ficha__fila' }, lista, agregar));
  let firma = '';

  function pintar(estado, card, caps) {
    const usuarios = miembrosDeTarjeta(estado, card.id);
    el.hidden = !usuarios.length;
    agregar.hidden = !caps.editar;
    const nueva = JSON.stringify([caps.editar, usuarios.map((u) => [u.id, u.name, u.avatar?.url])]);
    if (nueva === firma) return;
    firma = nueva;
    lista.replaceChildren(...usuarios.map((u) => h('li', { class: 'ficha__avatar', title: nombreDe(u) },
      avatar(u, { tamano: 'mediano', etiqueta: nombreDe(u) }))));
  }

  return { el, pintar };
}
