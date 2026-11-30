// Escrituras optimistas de una tarjeta, compartidas por el detalle y las vistas (calendario, tabla):
// PATCH /api/cards/:id y PATCH /api/x/cards/:id (fecha de inicio, color de portada) con store.optimista. Si el
// servidor rechaza, el store vuelve atrás, se avisa (`error(e)`) y se tira el error.
import { pedir as pedirApi } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { mensajeError } from '../tablero/lista.js';

const enc = encodeURIComponent;

/**
 * `{actualizar(cambios), actualizarX(cambios)}` para la tarjeta `cardId`. `error(e)`: cómo avisar una falla (por
 * defecto, un aviso con mensajeError). `pedir` se reemplaza en los tests.
 */
export function escrituraTarjeta({ store, cardId, error = null, pedir = pedirApi }) {
  cardId = String(cardId);
  const fallar = (e) => {
    console.error(e);
    (error ?? ((x) => avisar(mensajeError(x), { tipo: 'error' })))(e);
    throw e;
  };
  return {
    /** PATCH /api/cards/:id optimista. */
    async actualizar(cambios) {
      try {
        const r = await store.optimista('cards', cardId, cambios, pedir('PATCH', `/api/cards/${enc(cardId)}`, cambios));
        // La respuesta no trae isSubscribed: se mezcla con lo que había.
        if (r?.item) store.upsert('cards', { ...store.estado.cards.get(cardId), ...r.item });
        return r;
      } catch (e) {
        return fallar(e);
      }
    },
    /** PATCH /api/x/cards/:id optimista sobre xCards (si no había fila, se crea la de valores por defecto). */
    async actualizarX(cambios) {
      if (!store.estado.xCards?.has(cardId)) {
        store.upsert('xCards', { id: cardId, cardId, startDate: null, coverColor: null, isTemplate: false });
      }
      try {
        const r = await store.optimista('xCards', cardId, cambios, pedir('PATCH', `/api/x/cards/${enc(cardId)}`, cambios));
        if (r?.item) store.upsert('xCards', { ...r.item, id: String(r.item.id ?? cardId) });
        return r;
      } catch (e) {
        return fallar(e);
      }
    },
  };
}
