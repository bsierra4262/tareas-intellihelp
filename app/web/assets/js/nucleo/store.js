// Store normalizado: un Map por tipo de entidad (las claves del `included` de Planka y las de /api/x/*),
// indexado por `id`. Los ítems se reemplazan, nunca se mutan: quien guarda una referencia puede comparar
// por identidad. Los suscriptores se avisan una sola vez por lote (microtask).

/** Tipos que existen desde el arranque. Uno desconocido que llegue en `included` se crea al vuelo. */
export const TIPOS = [
  // included de Planka
  'projects', 'projectManagers', 'baseCustomFieldGroups', 'boards', 'boardMemberships', 'labels', 'lists', 'cards',
  'cardMemberships', 'cardLabels', 'taskLists', 'tasks', 'customFieldGroups', 'customFields', 'customFieldValues',
  'attachments', 'users', 'notificationServices', 'backgroundImages', 'notifications', 'comments', 'actions',
  // extras de /api/x/*
  'xBoards', 'xLists', 'xCards', 'xTasks', 'xCustomFields', 'stars', 'votes', 'mirrors', 'preferences',
];

export function crearStore() {
  const estado = {};
  for (const tipo of TIPOS) estado[tipo] = new Map();
  const suscriptores = new Set();
  const pendientes = new Map(); // "tipo:id" → cantidad de escrituras en vuelo
  let profundidadLote = 0;
  let sucio = false;
  let avisoProgramado = false;

  function mapa(tipo) {
    return estado[tipo] ?? (estado[tipo] = new Map());
  }

  function avisar() {
    avisoProgramado = false;
    if (!sucio) return;
    sucio = false;
    for (const fn of [...suscriptores]) {
      try { fn(estado); } catch (e) { console.error(e); }
    }
  }

  function cambio() {
    sucio = true;
    if (profundidadLote === 0 && !avisoProgramado) {
      avisoProgramado = true;
      queueMicrotask(avisar);
    }
  }

  function upsert(tipo, item) {
    if (item == null || item.id == null) return;
    mapa(tipo).set(String(item.id), item);
    cambio();
  }

  function quitar(tipo, id) {
    if (mapa(tipo).delete(String(id))) cambio();
  }

  function lote(fn) {
    profundidadLote++;
    try {
      return fn();
    } finally {
      profundidadLote--;
      if (profundidadLote === 0 && sucio && !avisoProgramado) {
        avisoProgramado = true;
        queueMicrotask(avisar);
      }
    }
  }

  /** Carga una respuesta de la API: `item` o `items` van a `tipoPrincipal`; todo `included` a su tipo. */
  function aplicar(respuesta, tipoPrincipal = null) {
    if (!respuesta || typeof respuesta !== 'object') return;
    lote(() => {
      if (tipoPrincipal) {
        if (respuesta.item) upsert(tipoPrincipal, respuesta.item);
        if (Array.isArray(respuesta.items)) for (const it of respuesta.items) upsert(tipoPrincipal, it);
      }
      for (const [tipo, items] of Object.entries(respuesta.included ?? {})) {
        if (Array.isArray(items)) for (const it of items) upsert(tipo, it);
      }
    });
  }

  const claveP = (tipo, id) => `${tipo}:${id}`;

  function marcarPendiente(tipo, id) {
    const k = claveP(tipo, id);
    pendientes.set(k, (pendientes.get(k) ?? 0) + 1);
  }

  function liberarPendiente(tipo, id) {
    const k = claveP(tipo, id);
    const n = (pendientes.get(k) ?? 0) - 1;
    if (n > 0) pendientes.set(k, n); else pendientes.delete(k);
  }

  function esPendiente(tipo, id) {
    return pendientes.has(claveP(tipo, id));
  }

  /**
   * Escritura optimista: aplica `cambios` ya, marca la entidad como pendiente (los cambios remotos la respetan)
   * y, si `promesa` falla, deja el ítem como estaba. Devuelve la misma promesa (resultado o error).
   */
  async function optimista(tipo, id, cambios, promesa) {
    id = String(id);
    const previo = mapa(tipo).get(id);
    upsert(tipo, { ...previo, ...cambios, id });
    marcarPendiente(tipo, id);
    try {
      return await promesa;
    } catch (e) {
      if (previo) upsert(tipo, previo); else quitar(tipo, id);
      throw e;
    } finally {
      liberarPendiente(tipo, id);
    }
  }

  function suscribir(fn) {
    suscriptores.add(fn);
    return () => { suscriptores.delete(fn); };
  }

  return { estado, aplicar, upsert, quitar, suscribir, lote, marcarPendiente, liberarPendiente, esPendiente, optimista };
}
