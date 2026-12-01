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
  'xFolders', 'xProjectFolders',
];

/** Cuánto dura la marca de "recién borrado" (ms): un *Create atrasado del feed no revive lo quitado. */
export const BORRADO_RECIENTE_MS = 30000;

export function crearStore() {
  const estado = {};
  for (const tipo of TIPOS) estado[tipo] = new Map();
  const suscriptores = new Set();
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

  // Escrituras pendientes por "tipo:id": `base` = el ítem sin ninguna escritura en vuelo (lo confirmado y lo que
  // llega de afuera) y `parches` = los cambios optimistas en orden. Lo visible es base + parches.
  const pendientes = new Map();
  const claveP = (tipo, id) => `${tipo}:${id}`;
  const borradas = new Map(); // "tipo:id" → cuándo se quitó (ms)

  function poner(tipo, id, item) {
    if (item === undefined) mapa(tipo).delete(id); else mapa(tipo).set(id, item);
    cambio();
  }

  function recalcular(tipo, id, p) {
    poner(tipo, id, p.parches.reduce((acc, x) => (x.cambios ? { ...acc, ...x.cambios, id } : acc), p.base));
  }

  /** Pasa a `base` los parches confirmados del frente; sin parches, la entrada deja de existir. */
  function asentar(tipo, id, p) {
    while (p.parches[0]?.confirmado) {
      const x = p.parches.shift();
      if (x.cambios) p.base = { ...p.base, ...x.cambios, id };
    }
    if (p.parches.length === 0) pendientes.delete(claveP(tipo, id));
  }

  function agregarParche(tipo, id, cambios) {
    const k = claveP(tipo, id);
    let p = pendientes.get(k);
    if (!p) pendientes.set(k, (p = { base: mapa(tipo).get(id), parches: [] }));
    const parche = { cambios, confirmado: false };
    p.parches.push(parche);
    return { p, parche };
  }

  function upsert(tipo, item) {
    if (item == null || item.id == null) return;
    const id = String(item.id);
    borradas.delete(claveP(tipo, id)); // volvió (p. ej. se restauró porque falló el borrado)
    const p = pendientes.get(claveP(tipo, id));
    if (p) {
      p.base = item; // llegó una versión nueva: los parches en vuelo se vuelven a aplicar encima
      recalcular(tipo, id, p);
    } else {
      poner(tipo, id, item);
    }
  }

  function quitar(tipo, id) {
    id = String(id);
    pendientes.delete(claveP(tipo, id)); // borrada afuera: gana el borrado, las escrituras en vuelo ya no la tocan
    borradas.set(claveP(tipo, id), Date.now());
    if (borradas.size > 500) {
      const limite = Date.now() - BORRADO_RECIENTE_MS;
      for (const [k, t] of borradas) if (t < limite) borradas.delete(k);
    }
    if (mapa(tipo).has(id)) poner(tipo, id, undefined);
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

  /** Marca una escritura en vuelo sin cambios optimistas (cada marca se libera con su liberarPendiente). */
  function marcarPendiente(tipo, id) {
    agregarParche(tipo, String(id), null);
  }

  function liberarPendiente(tipo, id) {
    id = String(id);
    const p = pendientes.get(claveP(tipo, id));
    const marca = p?.parches.find((x) => x.cambios === null && !x.confirmado);
    if (!marca) return;
    marca.confirmado = true;
    asentar(tipo, id, p);
  }

  function esPendiente(tipo, id) {
    return (pendientes.get(claveP(tipo, String(id)))?.parches.length ?? 0) > 0;
  }

  /**
   * Escritura optimista: aplica `cambios` ya y marca la entidad como pendiente. Si `promesa` falla, se saca sólo
   * este parche (quedan los otros en vuelo y lo que llegó de afuera); si se cumple, el cambio pasa a la base.
   * Devuelve el resultado (o el error) de la promesa.
   */
  async function optimista(tipo, id, cambios, promesa) {
    id = String(id);
    const { p, parche } = agregarParche(tipo, id, { ...cambios });
    recalcular(tipo, id, p);
    let ok = false;
    try {
      const r = await promesa;
      ok = true;
      return r;
    } finally {
      if (pendientes.get(claveP(tipo, id)) === p) {
        if (ok) {
          parche.confirmado = true;
        } else {
          p.parches.splice(p.parches.indexOf(parche), 1);
          recalcular(tipo, id, p);
        }
        asentar(tipo, id, p);
      }
    }
  }

  /** ¿Se quitó `tipo:id` hace menos de BORRADO_RECIENTE_MS? (y no volvió después) */
  function borradoReciente(tipo, id, ahora = Date.now()) {
    const t = borradas.get(claveP(tipo, String(id)));
    return t != null && ahora - t < BORRADO_RECIENTE_MS;
  }

  function suscribir(fn) {
    suscriptores.add(fn);
    return () => { suscriptores.delete(fn); };
  }

  return { estado, aplicar, upsert, quitar, suscribir, lote, marcarPendiente, liberarPendiente, esPendiente, optimista, borradoReciente };
}
