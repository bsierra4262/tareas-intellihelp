// Votos de una tarjeta (Task 27): POST/DELETE /api/x/cards/:id/vote. Se vota si el tablero tiene la votación
// activada (xBoard.voting = 'members', lo cambia el manager en Ajustes del tablero); votar sólo pide VER el tablero
// (también votan los lectores). Los votos llegan en `votes` ({id: "<cardId>:<userId>", cardId, userId, boardId}).
// Lo puro (votosDeTarjeta, votacionActiva) se prueba en test/js/espejos.test.js; crearVotos arma la ficha del detalle.
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { mensajeError } from '../tablero/lista.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const nombreDe = (u) => u?.name || u?.username || '';

/** ¿El tablero tiene la votación activada? (sin xBoard: no, como el servidor). */
export function votacionActiva(estado, boardId) {
  return estado.xBoards?.get(String(boardId))?.voting === 'members';
}

/** {total, mio, usuarios: ids en orden de id} de los votos de la tarjeta. Pura. */
export function votosDeTarjeta(estado, cardId, userId) {
  const usuarios = valores(estado, 'votes').filter((v) => String(v.cardId) === String(cardId)).map((v) => String(v.userId))
    .sort((a, b) => a.length - b.length || (a < b ? -1 : a > b ? 1 : 0));
  return { total: usuarios.length, mio: usuarios.includes(String(userId)), usuarios };
}

/** Vota o quita el voto (optimista: el voto aparece o se va ya; si falla, vuelve y se avisa). */
export async function alternarVoto(store, cardId, userId, deps = { pedir, avisar }) {
  const id = `${cardId}:${userId}`;
  const voto = store.estado.votes?.get(id) ?? null;
  const boardId = store.estado.cards?.get(String(cardId))?.boardId ?? null;
  if (voto) store.quitar('votes', id);
  else store.upsert('votes', { id, cardId: String(cardId), userId: String(userId), boardId, createdAt: new Date().toISOString() });
  try {
    const r = await deps.pedir(voto ? 'DELETE' : 'POST', `/api/x/cards/${enc(cardId)}/vote`);
    if (!voto && r?.item) store.upsert('votes', r.item);
    return true;
  } catch (e) {
    console.error(e);
    if (voto) store.upsert('votes', voto); else store.quitar('votes', id);
    deps.avisar(mensajeError(e), { tipo: 'error' });
    return false;
  }
}

/** Ficha "Votos" del detalle: botón Votar (aria-pressed) con el contador y quiénes votaron. Oculta si no hay votación. */
export function crearVotos(ctx) {
  const { store, usuario } = ctx;
  const boton = h('button', { type: 'button', class: 'ficha-voto', 'aria-pressed': 'false',
    onClick: () => alternarVoto(store, ctx.cardId, usuario.id) });
  const quienes = h('p', { class: 'ficha-voto__quienes' });
  const el = h('div', { class: 'ficha ficha--votos', role: 'group', 'aria-label': t('votos.titulo'), hidden: true },
    h('h3', { class: 'ficha__titulo' }, t('votos.titulo')), h('div', { class: 'ficha__fila' }, boton), quienes);
  let firma = '';

  function pintar(estado, card) {
    const activa = votacionActiva(estado, card.boardId);
    el.hidden = !activa;
    if (!activa) return;
    const v = votosDeTarjeta(estado, card.id, usuario.id);
    const nombres = v.usuarios.map((id) => (id === String(usuario.id) ? t('votos.vos') : nombreDe(estado.users?.get(id)) || t('votos.alguien')));
    const nueva = JSON.stringify([v.total, v.mio, nombres]);
    if (nueva === firma) return;
    firma = nueva;
    boton.setAttribute('aria-pressed', String(v.mio));
    boton.classList.toggle('ficha-voto--mio', v.mio);
    boton.replaceChildren(icono('thumbs-up'), h('span', {}, v.mio ? t('votos.votaste') : t('votos.votar')),
      h('span', { class: 'ficha-voto__cuenta', 'aria-hidden': 'true' }, String(v.total)));
    boton.setAttribute('aria-label', `${v.mio ? t('votos.quitar') : t('votos.votar')} (${plural('tarjeta.insignia.votos', v.total)})`);
    quienes.textContent = v.total ? t('votos.quienes', { nombres: nombres.join(', ') }) : t('votos.ninguno');
  }

  return { el, pintar };
}
