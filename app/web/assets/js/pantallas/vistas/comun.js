// Lo que comparten las vistas del tablero (Task 21): la lista de vistas, cuál se muestra, la clave de un día y
// las escrituras de una tarjeta fuera de su detalle (las mismas que hace el detalle: PATCH optimista).
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { mensajeError } from '../tablero/lista.js';

const enc = encodeURIComponent;
const dos = (n) => String(n).padStart(2, '0');

/** Vistas del tablero (`?vista=`). `lista: false` = todavía no existe (se muestra deshabilitada en el selector). */
export const VISTAS_TABLERO = Object.freeze([
  { id: 'kanban', icono: 'kanban', lista: true },
  { id: 'calendario', icono: 'calendar', lista: true },
  { id: 'tabla', icono: 'layout-grid', lista: true },
  { id: 'panel', icono: 'layout-dashboard', lista: false },
  { id: 'cronograma', icono: 'chart-column', lista: false },
]);

const existe = (id) => VISTAS_TABLERO.some((v) => v.id === id && v.lista);

/**
 * Vista que se muestra: la de la URL si está (y existe); sin `vista` en la URL, la `recordada` (localStorage) si
 * existe; si no, el tablero (kanban). Pura.
 */
export function vistaDeQuery(query, recordada = null) {
  const pedida = query?.vista;
  if (typeof pedida === 'string' && pedida) return existe(pedida) ? pedida : 'kanban';
  return existe(recordada) ? recordada : 'kanban';
}

/** `YYYY-MM-DD` del día local de `fecha` (Date). */
export function claveDia(fecha) {
  return `${fecha.getFullYear()}-${dos(fecha.getMonth() + 1)}-${dos(fecha.getDate())}`;
}

/**
 * Contexto de escritura de una tarjeta para los selectores del detalle (abrirEtiquetas, abrirMiembros,
 * abrirFechas): `{store, cardId, card(), boardId(), caps(), error(e), actualizar(cambios), actualizarX(cambios)}`.
 * `actualizar` = PATCH /api/cards/:id optimista; `actualizarX` = PATCH /api/x/cards/:id (fecha de inicio)
 * optimista. Si fallan, avisan y tiran el error.
 */
export function ctxTarjeta({ store, cardId, caps }) {
  cardId = String(cardId);
  const ctx = {
    store,
    cardId,
    card: () => store.estado.cards.get(cardId),
    boardId: () => store.estado.cards.get(cardId)?.boardId ?? null,
    caps,
    error: (e) => avisar(mensajeError(e), { tipo: 'error' }),
    async actualizar(cambios) {
      try {
        const r = await store.optimista('cards', cardId, cambios, pedir('PATCH', `/api/cards/${enc(cardId)}`, cambios));
        // La respuesta no trae isSubscribed: se mezcla con lo que había.
        if (r?.item) store.upsert('cards', { ...store.estado.cards.get(cardId), ...r.item });
        return r;
      } catch (e) {
        console.error(e);
        ctx.error(e);
        throw e;
      }
    },
    async actualizarX(cambios) {
      if (!store.estado.xCards?.has(cardId)) {
        store.upsert('xCards', { id: cardId, cardId, startDate: null, coverColor: null, isTemplate: false });
      }
      try {
        const r = await store.optimista('xCards', cardId, cambios, pedir('PATCH', `/api/x/cards/${enc(cardId)}`, cambios));
        if (r?.item) store.upsert('xCards', { ...r.item, id: String(r.item.id ?? cardId) });
        return r;
      } catch (e) {
        console.error(e);
        ctx.error(e);
        throw e;
      }
    },
  };
  return ctx;
}
