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
//  - Un ítem con updatedAt más viejo que el del store (o null, si el store tiene fecha) es un eco atrasado: se omite.
//  - Un *Create de algo quitado hace menos de 30 s (store.borradoReciente) tampoco lo revive.
//  - commentCreate/commentDelete de otros ajustan commentsTotal de la tarjeta (contarComentario).
//  - La misma fila puede llegar dos veces (por el board y por el usuario): todo es idempotente.
//  - xMirrorUpdate (espejos, Task 27) no trae `source`: se conserva el del store; un espejo nuevo sin source se
//    completa pidiendo GET /api/x/boards/:id enseguida (iniciarSondeo).

const enc = encodeURIComponent;

/** Eventos que la interfaz no usa. */
const IGNORADOS = /^(webhook(Create|Update|Delete)|configUpdate)$/;
/** *Update que en el servidor son un upsert (no hay *Create): el ítem viene siempre entero. */
const UPDATE_ES_UPSERT = new Set(['customFieldValueUpdate']);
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
    : esX || UPDATE_ES_UPSERT.has(evento) ? 'reemplazar' : 'actualizar';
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

/**
 * ¿`item` es más viejo que `actual`? Con updatedAt ISO en los dos, se comparan; updatedAt null explícito (una fila
 * recién creada, nunca editada) es más viejo que cualquier fecha. Sin el campo (parciales {id, position}): no.
 */
function esViejo(actual, item) {
  if (typeof actual?.updatedAt !== 'string' || !item || !('updatedAt' in item)) return false;
  return item.updatedAt === null || (typeof item.updatedAt === 'string' && item.updatedAt < actual.updatedAt);
}

/** Comentarios ya contados en commentsTotal por el feed (por store): la misma fila llega por el board y por el usuario. */
const contados = new WeakMap();

/**
 * commentsTotal de la tarjeta con los comentarios de otros (el servidor no manda cardUpdate por eso). Lo propio ya
 * se contó en la pantalla: el comentario nuevo ya está en el store y el borrado ya se quitó (borradoReciente).
 */
function contarComentario(store, c, ahora) {
  if (c.tipo !== 'comments' || (c.accion !== 'crear' && c.accion !== 'borrar')) return;
  let vistos = contados.get(store);
  if (!vistos) contados.set(store, (vistos = { creados: new Set(), borrados: new Set() }));
  const e = store.estado;
  if (c.accion === 'crear') {
    if (e.comments?.has(c.id) || store.borradoReciente(c.tipo, c.id, ahora) || vistos.creados.has(c.id)) return;
    vistos.creados.add(c.id);
  } else {
    if (store.borradoReciente(c.tipo, c.id, ahora) || vistos.borrados.has(c.id)) return;
    vistos.borrados.add(c.id);
  }
  const card = c.item.cardId != null ? e.cards?.get(String(c.item.cardId)) : null;
  if (!card) return;
  const delta = c.accion === 'crear' ? 1 : -1;
  store.upsert('cards', { ...card, commentsTotal: Math.max(0, (card.commentsTotal ?? 0) + delta) });
}

/**
 * Aplica los cambios normalizados al store en un solo lote. `boardId` = el tablero abierto (null fuera de un
 * tablero). Devuelve {aplicados, omitidos, diferidos (los omitidos por pendiente, para reintentar),
 * quitadas: {cards: id[], lists: id[]} (para que el detalle avise si su tarjeta se borró o se fue),
 * llegadas: {tipo, id}[] (tarjetas/listas que llegaron de otro tablero: les faltan sus hijos, ver planLlegadas)}.
 */
export function aplicarCambios(store, cambios, { boardId = null, ahora = Date.now() } = {}) {
  const res = { aplicados: 0, omitidos: 0, diferidos: [], quitadas: { cards: [], lists: [] }, llegadas: [] };
  const e = store.estado;
  const tablero = boardId == null ? null : String(boardId);

  /** Lo quitado no vuelve: se olvidan sus cambios diferidos (los de este lote y los que venían de antes) y su llegada. */
  function olvidar(tipo, id) {
    if (res.diferidos.length) res.diferidos = res.diferidos.filter((c) => c.tipo !== tipo || c.id !== id);
    if (res.llegadas.length) res.llegadas = res.llegadas.filter((x) => x.tipo !== tipo || x.id !== id);
  }
  function quitarTarjeta(id) {
    if (e.cards?.has(id) || store.esPendiente('cards', id)) res.quitadas.cards.push(id);
    store.quitar('cards', id);
    olvidar('cards', id);
  }
  /** `conservar`: tarjetas que no se van con la lista (listDelete las manda a la papelera y vienen en included). */
  function quitarLista(id, conservar = null) {
    for (const c of valores(e, 'cards')) if (c.listId === id && !conservar?.has(c.id)) quitarTarjeta(c.id);
    if (e.lists?.has(id)) res.quitadas.lists.push(id);
    store.quitar('lists', id);
    olvidar('lists', id);
  }
  function quitarTablero(id) {
    for (const l of valores(e, 'lists')) if (l.boardId === id) quitarLista(l.id);
    store.quitar('boards', id);
    olvidar('boards', id);
  }
  /** Quita una entidad (con lo que cuelga de ella). Devuelve si estaba. */
  function quitar(tipo, id, conservar = null) {
    const estaba = !!e[tipo]?.has(id) || store.esPendiente(tipo, id);
    if (tipo === 'cards') quitarTarjeta(id);
    else if (tipo === 'lists') quitarLista(id, conservar);
    else if (tipo === 'boards') quitarTablero(id);
    else if (tipo === 'projects') {
      for (const b of valores(e, 'boards')) if (b.projectId === id) quitarTablero(b.id);
      store.quitar(tipo, id);
    } else store.quitar(tipo, id);
    olvidar(tipo, id);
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
      contarComentario(store, c, ahora);
      if (accion === 'borrar') {
        // listDelete: sus tarjetas pasaron a la papelera y vienen en included.cards: se actualizan, no se quitan.
        const movidas = tipo === 'lists' && Array.isArray(c.included?.cards) ? c.included.cards : null;
        const estaba = quitar(tipo, id, movidas ? new Set(movidas.map((x) => String(x?.id))) : null);
        if (movidas) incluir({ cards: movidas });
        if (estaba) res.aplicados++;
        continue;
      }
      if ((tipo === 'cards' || tipo === 'lists') && accion !== 'vaciar' && 'boardId' in item
        && (item.boardId === null || (tablero !== null && String(item.boardId) !== tablero))) {
        if (quitar(tipo, id)) res.aplicados++; // se fue a otro tablero (o no es de este)
        continue;
      }
      // Un Create atrasado (eco) de algo que se acaba de quitar no lo revive.
      if (accion === 'crear' && store.borradoReciente(tipo, id, ahora)) {
        res.omitidos++;
        continue;
      }
      const actual = e[tipo]?.get(id);
      if (accion === 'actualizar' && !actual) {
        // Completo y del tablero abierto = llegó de otro board (Planka manda cardUpdate, no cardCreate).
        const llego = (tipo === 'cards' || tipo === 'lists') && tablero !== null && String(item.boardId) === tablero
          && !store.esPendiente(tipo, id);
        if (!llego) continue;
        res.llegadas.push({ tipo, id });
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
      } else if (tipo === 'mirrors' && actual && !('source' in item)) {
        // El feed nunca trae `source` (depende de quién mira): se conserva el que ya había.
        store.upsert(tipo, { ...actual, ...item, id });
      } else {
        store.upsert(tipo, { ...item, id }); // crear / reemplazar: el ítem viene entero
      }
      incluir(c.included);
      res.aplicados++;
    }
  });
  return res;
}

/** Hasta cuántas tarjetas llegadas de otro tablero se completan una por una (GET /api/cards/:id). */
export const LLEGADAS_MAX = 3;

/**
 * Qué hacer con lo que llegó de otro tablero (sin sus membresías, etiquetas, checklists, adjuntos, valores…):
 * pocas tarjetas → {tarjetas: id[], recargar: false} (se piden una por una); una lista o más de LLEGADAS_MAX
 * tarjetas → {tarjetas: [], recargar: true}.
 */
export function planLlegadas(llegadas) {
  const todas = (llegadas ?? []).filter(Boolean);
  const tarjetas = [...new Set(todas.filter((x) => x.tipo === 'cards').map((x) => x.id))];
  if (todas.some((x) => x.tipo === 'lists') || tarjetas.length > LLEGADAS_MAX) return { tarjetas: [], recargar: true };
  return { tarjetas, recargar: false };
}

const texto = (v) => (v == null ? null : String(v));

/** Tablero al que pertenece un extra (por boardId, o por su tarjeta, lista, tarea o campo), como texto. null si no se sabe. */
function tableroDeExtra(e, x) {
  if (x?.boardId != null) return String(x.boardId);
  const tarjeta = (id) => (id == null ? null : e.cards?.get(String(id)) ?? null);
  if (tarjeta(x?.cardId)) return texto(tarjeta(x.cardId).boardId);
  if (x?.listId != null && e.lists?.get(String(x.listId))) return texto(e.lists.get(String(x.listId)).boardId);
  if (x?.taskId != null) {
    const tl = e.taskLists?.get(String(e.tasks?.get(String(x.taskId))?.taskListId));
    if (tarjeta(tl?.cardId)) return texto(tarjeta(tl.cardId).boardId);
  }
  if (x?.customFieldId != null) {
    const g = e.customFieldGroups?.get(String(e.customFields?.get(String(x.customFieldId))?.customFieldGroupId));
    if (g?.boardId != null) return String(g.boardId);
    if (tarjeta(g?.cardId)) return texto(tarjeta(g.cardId).boardId);
  }
  return null;
}

/**
 * Foto del store (referencias, no copias) que se saca justo antes de pedir GET /api/x/boards/:id: el store reemplaza
 * el objeto en cada cambio, así aplicarExtras sabe qué cambió mientras el pedido estaba en vuelo.
 */
export function fotoExtras(store) {
  const foto = new Map();
  for (const [tipo, m] of Object.entries(store.estado)) if (m instanceof Map) foto.set(tipo, new Map(m));
  return foto;
}

/**
 * Aplica GET /api/x/boards/:id y saca del store los extras de ese tablero que ya no vienen (espejos quitados, etc.).
 * Sólo toca los tipos que trae la respuesta (menos xBoards) y lo que se sabe que es de este tablero. Con `antes`
 * (fotoExtras de cuando se hizo el pedido), lo que cambió o apareció en el store después no se purga ni se pisa:
 * es más nuevo que la respuesta.
 */
export function aplicarExtras(store, boardId, respuesta, antes = null) {
  const tablero = String(boardId);
  const e = store.estado;
  const cambio = (tipo, id) => antes !== null && antes.get(tipo)?.get(String(id)) !== e[tipo]?.get(String(id));
  store.lote(() => {
    for (const [tipo, items] of Object.entries(respuesta?.included ?? {})) {
      if (!Array.isArray(items) || tipo === 'xBoards') continue;
      const vigentes = new Set(items.map((x) => String(x?.id)));
      for (const x of valores(e, tipo)) {
        if (!vigentes.has(String(x.id)) && !store.esPendiente(tipo, x.id) && !cambio(tipo, x.id)
          && tableroDeExtra(e, x) === tablero) store.quitar(tipo, x.id);
      }
    }
    if (antes === null) {
      store.aplicar(respuesta);
      return;
    }
    for (const [tipo, items] of Object.entries(respuesta?.included ?? {})) {
      if (!Array.isArray(items)) continue;
      for (const it of items) if (it?.id != null && !cambio(tipo, it.id)) store.upsert(tipo, it);
    }
  });
}

const DIFERIDOS_MAX = 500;
/** Espera antes de pedir los extras por un espejo que llegó sin source (junta varios avisos). */
const ESPEJO_NUEVO_MS = 300;
/** Espera antes de recargar el tablero por llegadas (junta las filas de una misma mudanza). */
const RECARGA_LLEGADAS_MS = 500;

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
  let extrasEnVuelo = false;
  let extrasOtraVez = false;
  let diferidos = [];
  let inicioFallido = false;
  let perdido = false; // el tablero dio 404/403: no se consulta más (la pantalla muestra "no encontrado")
  let timerLlegadas = null;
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
    timer = detenido || perdido ? null : setTimeout(consultar, ms);
  }

  /**
   * Completa lo que llegó de otro tablero: pocas tarjetas, una por una; si no, una recarga (con espera). La respuesta
   * se descarta si la tarjeta ya no está en el store o el servidor la da en otro tablero.
   */
  function completarLlegadas(llegadas) {
    const plan = planLlegadas(llegadas);
    if (plan.recargar) {
      clearTimeout(timerLlegadas);
      timerLlegadas = setTimeout(() => { if (!detenido) llamar(alReset); }, RECARGA_LLEGADAS_MS);
      return;
    }
    for (const id of plan.tarjetas) {
      pedir('GET', `/api/cards/${enc(id)}`, undefined, { senal: control?.signal })
        .then((r) => {
          // Mientras volvía el GET pudo irse (o quitarse) otra vez: no se revive ni se pisa con la de otro tablero.
          if (detenido || String(r?.item?.boardId) !== tablero || !store.estado.cards?.has(id)) return;
          store.aplicar(r, 'cards');
        })
        .catch(() => { /* se borró o se fue de nuevo: lo dirá el próximo cambio */ });
    }
  }

  async function consultar() {
    if (detenido || perdido || enVuelo) return;
    enVuelo = true;
    clearTimeout(timer);
    try {
      const url = cursor === null ? ruta : `${ruta}?since=${enc(cursor)}`;
      const r = normalizarCambios(await pedir('GET', url, undefined, { senal: control?.signal }));
      if (detenido) return;
      errores = 0;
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
      if (res.llegadas.length) completarLlegadas(res.llegadas);
      // Espejo nuevo (o de antes) sin `source`: se completa ya con los extras en vez de esperar la vuelta de 60 s.
      if (tablero !== null && espejos > 0 && r.cambios.some((c) => c.tipo === 'mirrors' && c.accion !== 'borrar'
        && store.estado.mirrors?.get(c.id) && !('source' in store.estado.mirrors.get(c.id)))) {
        clearTimeout(timerEspejos);
        timerEspejos = setTimeout(traerExtras, ESPEJO_NUEVO_MS);
      }
      if (res.aplicados || res.quitadas.cards.length || res.quitadas.lists.length) llamar(alAplicar, res);
    } catch (err) {
      if (detenido || err?.name === 'AbortError') return;
      errores++;
      if (cursor === null) {
        inicioFallido = true;
        resolverListo();
      }
      // El tablero dejó de existir o me sacaron: se deja de consultar y la pantalla se recarga ("no encontrado").
      if (tablero !== null && (err?.status === 404 || err?.status === 403)) {
        perdido = true;
        clearTimeout(timerEspejos);
        if (cursor === null) resolverListo();
        llamar(alReset);
      }
    } finally {
      enVuelo = false;
      if (!detenido) programar();
    }
  }

  /** Una sola vuelta de extras a la vez; pedida durante otra en vuelo, se repite apenas termina. */
  async function traerExtras() {
    if (extrasEnVuelo) { extrasOtraVez = true; return; }
    extrasEnVuelo = true;
    clearTimeout(timerEspejos);
    if (!detenido && !perdido && esVisible()) {
      try {
        const antes = fotoExtras(store);
        const r = await pedir('GET', `/api/x/boards/${enc(tablero)}`, undefined, { senal: control?.signal });
        if (!detenido) aplicarExtras(store, tablero, r, antes);
      } catch { /* la próxima vuelta lo intenta de nuevo */ }
    }
    extrasEnVuelo = false;
    const otra = extrasOtraVez;
    extrasOtraVez = false;
    clearTimeout(timerEspejos);
    if (!detenido && !perdido) timerEspejos = setTimeout(traerExtras, otra ? ESPEJO_NUEVO_MS : espejos);
  }

  function alCambiarVisibilidad() {
    if (detenido || perdido) return;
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
    clearTimeout(timerLlegadas);
    documento?.removeEventListener?.('visibilitychange', alCambiarVisibilidad);
    control?.abort();
    resolverListo();
  };
  detener.listo = listo;
  return detener;
}
