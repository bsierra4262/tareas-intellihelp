// Refresco en vivo: consulta /changes cada 4 s (30 s con la pestaña oculta) y aplica al store lo que hicieron otros.
// Un solo sondeo a la vez (ruling P4): en la pantalla de tablero, GET /api/boards/:id/changes (filas del board y las
// dirigidas a mí, notificaciones incluidas); en cualquier otra, GET /api/changes (lo mío y lo de mis proyectos).
// Forma real (contrato-plan2.md §1): {items: [{id, event, data: {item, included?}}], cursor, resync}.
//
// Reglas al aplicar (ruling P2):
//  - *Create = upsert; *Update = merge superficial, sólo si la entidad ya está (hay ítems parciales: {id, position},
//    {id, isSubscribed}…); x*Update trae el ítem entero = upsert.
//  - cardUpdate/listUpdate con boardId null (o de otro board que el abierto) = se fue: quitarla (la lista con sus
//    tarjetas). Un cardUpdate/listUpdate completo del board abierto que no está en el store = llegó de otro board.
//  - *Delete = quitar; listClear = quitar las tarjetas de esa lista (la papelera).
//  - Entidad con escritura pendiente (store.esPendiente): se omite y se devuelve en `diferidos` para reintentar
//    cuando termine; un borrado gana igual (el store ya lo contempla).
//  - Un ítem con updatedAt más viejo que el del store es un eco atrasado: se omite.
//  - La misma fila puede llegar dos veces (por el board y por el usuario): todo es idempotente.

const enc = encodeURIComponent;

/** Eventos que la interfaz no usa. */
const IGNORADOS = /^(webhook(Create|Update|Delete)|configUpdate)$/;
/** Eventos x* (Plan 3) cuyo nombre no sigue la regla x<Tipo> → x<Tipo>s. */
const X_ESPECIALES = { xMirror: 'mirrors', xVote: 'votes' };

/**
 * Evento de /changes → {tipo: clave del store, accion: 'crear'|'actualizar'|'reemplazar'|'borrar'|'vaciar'}, o
 * null si la interfaz lo ignora.
 */
export function tipoDeEvento(evento) {
  if (typeof evento !== 'string' || IGNORADOS.test(evento)) return null;
  const m = /^([a-zA-Z]+?)(Create|Update|Delete|Clear)$/.exec(evento);
  if (!m) return null;
  const [, base, sufijo] = m;
  if (sufijo === 'Clear' && base !== 'list') return null;
  const esX = /^x[A-Z]/.test(base);
  const tipo = X_ESPECIALES[base] ?? `${base}s`;
  const accion = sufijo === 'Clear' ? 'vaciar' : sufijo === 'Create' ? 'crear' : sufijo === 'Delete' ? 'borrar'
    : esX ? 'reemplazar' : 'actualizar';
  return { tipo, accion };
}

/** Respuesta de /changes → {cursor, cambios: {evento, tipo, accion, id, borrado, item, included}[], reset}. */
export function normalizarCambios(respuesta) {
  const cursor = respuesta?.cursor == null ? null : String(respuesta.cursor);
  const cambios = [];
  for (const fila of Array.isArray(respuesta?.items) ? respuesta.items : []) {
    const t = tipoDeEvento(fila?.event);
    const item = fila?.data?.item;
    if (!t || !item || typeof item !== 'object' || item.id == null) continue;
    const included = fila.data.included && typeof fila.data.included === 'object' ? fila.data.included : null;
    cambios.push({ evento: fila.event, ...t, id: String(item.id), borrado: t.accion === 'borrar', item, included });
  }
  return { cursor, cambios, reset: respuesta?.resync === true };
}

const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

/** ¿`item` es más viejo que `actual`? (los dos con updatedAt ISO; sin fecha no se puede saber: no). */
function esViejo(actual, item) {
  return typeof actual?.updatedAt === 'string' && typeof item?.updatedAt === 'string' && item.updatedAt < actual.updatedAt;
}

/**
 * Aplica los cambios normalizados al store en un solo lote. `boardId` = el tablero abierto (null fuera de un
 * tablero). Devuelve {aplicados, omitidos, diferidos (los omitidos por pendiente, para reintentar),
 * quitadas: {cards: id[], lists: id[]}} (para que el detalle avise si su tarjeta se borró o se fue).
 */
export function aplicarCambios(store, cambios, { boardId = null } = {}) {
  const res = { aplicados: 0, omitidos: 0, diferidos: [], quitadas: { cards: [], lists: [] } };
  const e = store.estado;
  const tablero = boardId == null ? null : String(boardId);

  function quitarTarjeta(id) {
    if (e.cards?.has(id) || store.esPendiente('cards', id)) res.quitadas.cards.push(id);
    store.quitar('cards', id);
  }
  function quitarLista(id) {
    for (const c of valores(e, 'cards')) if (c.listId === id) quitarTarjeta(c.id);
    if (e.lists?.has(id)) res.quitadas.lists.push(id);
    store.quitar('lists', id);
  }
  function quitarTablero(id) {
    for (const l of valores(e, 'lists')) if (l.boardId === id) quitarLista(l.id);
    store.quitar('boards', id);
  }
  /** Quita una entidad (con lo que cuelga de ella). Devuelve si estaba. */
  function quitar(tipo, id) {
    const estaba = !!e[tipo]?.has(id) || store.esPendiente(tipo, id);
    if (tipo === 'cards') quitarTarjeta(id);
    else if (tipo === 'lists') quitarLista(id);
    else if (tipo === 'boards') quitarTablero(id);
    else if (tipo === 'projects') {
      for (const b of valores(e, 'boards')) if (b.projectId === id) quitarTablero(b.id);
      store.quitar(tipo, id);
    } else store.quitar(tipo, id);
    return estaba;
  }
  /** `included`: lo que ya está se mezcla (puede traer menos campos que GET /api/boards/:id); lo nuevo se agrega. */
  function incluir(included) {
    for (const [tipo, items] of Object.entries(included ?? {})) {
      if (!Array.isArray(items)) continue;
      for (const it of items) {
        if (it?.id == null) continue;
        const id = String(it.id);
        if (store.esPendiente(tipo, id)) continue;
        const actual = e[tipo]?.get(id);
        if (actual && esViejo(actual, it)) continue;
        store.upsert(tipo, actual ? { ...actual, ...it, id } : { ...it, id });
      }
    }
  }

  store.lote(() => {
    for (const c of cambios) {
      const { tipo, accion, id, item } = c;
      if (accion === 'borrar') {
        if (quitar(tipo, id)) res.aplicados++;
        continue;
      }
      if ((tipo === 'cards' || tipo === 'lists') && accion !== 'vaciar' && 'boardId' in item
        && (item.boardId === null || (tablero !== null && String(item.boardId) !== tablero))) {
        if (quitar(tipo, id)) res.aplicados++; // se fue a otro tablero (o no es de este)
        continue;
      }
      const actual = e[tipo]?.get(id);
      if (accion === 'actualizar' && !actual) {
        // Completo y del tablero abierto = llegó de otro board (Planka manda cardUpdate, no cardCreate).
        const llego = (tipo === 'cards' || tipo === 'lists') && tablero !== null && String(item.boardId) === tablero
          && !store.esPendiente(tipo, id);
        if (!llego) continue;
      }
      if (accion !== 'vaciar' && store.esPendiente(tipo, id)) {
        res.omitidos++;
        res.diferidos.push(c);
        continue;
      }
      if (actual && esViejo(actual, item)) {
        res.omitidos++;
        continue;
      }
      if (accion === 'vaciar') {
        for (const card of valores(e, 'cards')) if (card.listId === id) quitarTarjeta(card.id);
        if (actual && !store.esPendiente(tipo, id)) store.upsert(tipo, { ...actual, ...item, id });
      } else if (accion === 'actualizar') {
        store.upsert(tipo, { ...(actual ?? {}), ...item, id });
      } else {
        store.upsert(tipo, { ...item, id }); // crear / reemplazar: el ítem viene entero
      }
      incluir(c.included);
      res.aplicados++;
    }
  });
  return res;
}

const DIFERIDOS_MAX = 500;

/**
 * Arranca el sondeo y devuelve cómo detenerlo; la función lleva `.listo`, una promesa que se cumple cuando ya se
 * pidió el cursor inicial (con éxito o no): la pantalla hace su GET completo después, así no se pierde nada.
 *  - Un solo pedido en vuelo. Espera `visible` ms (4 s) o `oculto` (30 s) según la pestaña; al volver a visible
 *    consulta ya. Con errores la espera se duplica hasta `maxEspera` (60 s); el primer éxito la vuelve a la normal.
 *  - resync (o el cursor inicial conseguido tarde, o el tablero que da 404) → `alReset()`: la pantalla se recarga.
 *  - `alAplicar(resultado de aplicarCambios)` después de cada lote con cambios.
 *  - En un tablero, además, GET /api/x/boards/:id cada `espejos` ms con la pestaña visible (espejos de tarjetas de
 *    otros tableros, que no llegan por este feed). 0 lo apaga.
 */
export function iniciarSondeo({
  boardId = null, store, pedir, visible = 4000, oculto = 30000, maxEspera = 60000, espejos = 60000,
  alReset = () => {}, alAplicar = null, documento = globalThis.document,
} = {}) {
  const tablero = boardId == null ? null : String(boardId);
  const ruta = tablero === null ? '/api/changes' : `/api/boards/${enc(tablero)}/changes`;
  const control = typeof AbortController === 'function' ? new AbortController() : null;
  let cursor = null;
  let errores = 0;
  let enVuelo = false;
  let detenido = false;
  let timer = null;
  let timerEspejos = null;
  let diferidos = [];
  let inicioFallido = false;
  let avisoPerdido = false;
  let resolverListo;
  const listo = new Promise((ok) => { resolverListo = ok; });

  const esVisible = () => documento?.visibilityState !== 'hidden';
  const espera = () => {
    const base = esVisible() ? visible : oculto;
    return errores ? Math.min(maxEspera, base * 2 ** errores) : base;
  };
  const llamar = (fn, ...args) => {
    try { fn?.(...args); } catch (err) { console.error(err); }
  };

  function programar(ms = espera()) {
    clearTimeout(timer);
    timer = detenido ? null : setTimeout(consultar, ms);
  }

  async function consultar() {
    if (detenido || enVuelo) return;
    enVuelo = true;
    clearTimeout(timer);
    try {
      const url = cursor === null ? ruta : `${ruta}?since=${enc(cursor)}`;
      const r = normalizarCambios(await pedir('GET', url, undefined, { senal: control?.signal }));
      if (detenido) return;
      errores = 0;
      avisoPerdido = false;
      if (cursor === null) {
        cursor = r.cursor ?? '0';
        resolverListo();
        if (inicioFallido) llamar(alReset); // la pantalla se cargó sin cursor: pudo perder algo
        return;
      }
      if (r.reset) {
        cursor = r.cursor ?? cursor;
        diferidos = [];
        llamar(alReset);
        return;
      }
      const res = aplicarCambios(store, [...diferidos, ...r.cambios], { boardId: tablero });
      diferidos = res.diferidos.slice(-DIFERIDOS_MAX);
      if (r.cursor !== null) cursor = r.cursor;
      if (res.aplicados || res.quitadas.cards.length || res.quitadas.lists.length) llamar(alAplicar, res);
    } catch (err) {
      if (detenido || err?.name === 'AbortError') return;
      errores++;
      if (cursor === null) {
        inicioFallido = true;
        resolverListo();
      }
      // El tablero dejó de existir o me sacaron: la pantalla se recarga (y muestra "no encontrado").
      if (tablero !== null && (err?.status === 404 || err?.status === 403) && !avisoPerdido) {
        avisoPerdido = true;
        llamar(alReset);
      }
    } finally {
      enVuelo = false;
      if (!detenido) programar();
    }
  }

  async function traerExtras() {
    if (!detenido && esVisible()) {
      try {
        store.aplicar(await pedir('GET', `/api/x/boards/${enc(tablero)}`, undefined, { senal: control?.signal }));
      } catch { /* la próxima vuelta lo intenta de nuevo */ }
    }
    if (!detenido) timerEspejos = setTimeout(traerExtras, espejos);
  }

  function alCambiarVisibilidad() {
    if (detenido) return;
    if (esVisible()) {
      if (enVuelo) clearTimeout(timer); // al terminar programa la próxima
      else consultar();
    } else {
      programar();
    }
  }

  documento?.addEventListener?.('visibilitychange', alCambiarVisibilidad);
  if (tablero !== null && espejos > 0) timerEspejos = setTimeout(traerExtras, espejos);
  consultar();

  const detener = () => {
    if (detenido) return;
    detenido = true;
    clearTimeout(timer);
    clearTimeout(timerEspejos);
    documento?.removeEventListener?.('visibilitychange', alCambiarVisibilidad);
    control?.abort();
    resolverListo();
  };
  detener.listo = listo;
  return detener;
}
