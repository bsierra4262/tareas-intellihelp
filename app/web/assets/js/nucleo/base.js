// La "base" del usuario: proyectos, tableros, managers, sus membresías, estrellas, fondos y carpetas del lateral
// (GET /api/projects, /api/x/stars, /api/x/boards y /api/x/folders). Es lo que muestran el lateral e Inicio y lo que usa permisos.js.
//
// Se vuelve a pedir entera en el resync del feed general (se perdieron cambios) y al pasar de un tablero al feed
// general: lo que ya no viene se borró o se perdió el acceso, así que se quita (como purgarTablero con un tablero).
// Si no, un tablero del que me sacaron seguiría en el lateral y un manager destituido seguiría viendo Ajustes.

const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const esTemporal = (id) => String(id).startsWith('tmp-'); // creado acá y todavía sin respuesta: no se toca
const ids = (lista) => new Set((lista ?? []).map((x) => String(x.id)));

/**
 * Pone la base en el store (salvo los fondos que vinieron: aplicarFondosTableros) y quita lo que no vino, en un
 * solo lote.
 * `proyectos` = respuesta de GET /api/projects; `fondos`/`estrellas`/`carpetas` = las de /api/x/boards, /api/x/stars y
 * /api/x/folders, o null si fallaron (entonces lo suyo no se purga). La ubicación de un proyecto (xProjectFolders) se
 * indexa por su projectId. `yo` = id del usuario: de las membresías sólo se purgan las propias
 * (las de los demás vienen de GET /api/boards/:id).
 */
export function aplicarBase(store, { proyectos, fondos = null, estrellas = null, carpetas = null }, yo) {
  const inc = proyectos?.included ?? {};
  const proyectosVinieron = ids(proyectos?.items);
  const boardsVinieron = ids(inc.boards);
  const quitarSi = (tipo, condicion) => {
    for (const x of valores(store.estado, tipo)) if (!esTemporal(x.id) && condicion(x)) store.quitar(tipo, x.id);
  };
  // De un proyecto que vino, lo que no vino ya no existe; de uno que no vino, nada se ve.
  const purgarPorProyecto = (tipo) => {
    const vigentes = ids(inc[tipo]);
    quitarSi(tipo, (x) => !proyectosVinieron.has(String(x.projectId)) || !vigentes.has(String(x.id)));
  };

  store.lote(() => {
    store.aplicar(proyectos, 'projects');
    quitarSi('projects', (p) => !proyectosVinieron.has(String(p.id)));
    // Todo tablero visible viene (los de proyectos que manejo o compartidos, y aquellos de los que soy miembro).
    quitarSi('boards', (b) => !boardsVinieron.has(String(b.id)));
    for (const tipo of ['projectManagers', 'backgroundImages', 'baseCustomFieldGroups']) purgarPorProyecto(tipo);
    const misMembresias = ids(inc.boardMemberships);
    quitarSi('boardMemberships', (m) => String(m.userId) === String(yo)
      && (!misMembresias.has(String(m.id)) || !boardsVinieron.has(String(m.boardId))));

    if (estrellas) {
      // Una estrella no tiene id propio: se indexa por el del tablero.
      const vigentes = new Set((estrellas.items ?? []).map((s) => String(s.boardId)));
      quitarSi('stars', (s) => !vigentes.has(String(s.id)));
      for (const s of estrellas.items ?? []) store.upsert('stars', { ...s, id: String(s.boardId) });
    }
    if (carpetas) aplicarCarpetas(store, carpetas);
    // Los fondos que vinieron los pone aplicarFondosTableros (pantallas/tablero/fondos.js); acá sólo se purga.
    if (fondos) {
      const vigentes = ids(fondos.items);
      quitarSi('xBoards', (x) => !vigentes.has(String(x.id)));
    }
  });
}

/** Pone en el store la respuesta de GET /api/x/folders y quita las carpetas y ubicaciones que no vinieron. */
export function aplicarCarpetas(store, carpetas) {
  store.lote(() => {
    const vigentes = ids(carpetas?.items);
    for (const c of valores(store.estado, 'xFolders')) if (!vigentes.has(String(c.id))) store.quitar('xFolders', c.id);
    for (const c of carpetas?.items ?? []) store.upsert('xFolders', { ...c, id: String(c.id) });
    const ubicaciones = carpetas?.included?.projectFolders ?? [];
    const ubicados = new Set(ubicaciones.map((u) => String(u.projectId)));
    for (const u of valores(store.estado, 'xProjectFolders')) if (!ubicados.has(String(u.id))) store.quitar('xProjectFolders', u.id);
    for (const u of ubicaciones) {
      store.upsert('xProjectFolders', { id: String(u.projectId), projectId: String(u.projectId), folderId: String(u.folderId) });
    }
  });
}

/**
 * Las carpetas sólo llegan con la base o con el evento de ubicación. Si aparece un proyecto que no estaba (me sumaron a
 * un tablero de un proyecto que ya está en una carpeta: no hay evento de carpeta para mí) o una ubicación con una
 * carpeta que no tengo, se piden otra vez (una vez por proyecto o carpeta, con `espera` ms para juntar los cambios).
 * Devuelve cómo dejar de vigilar.
 */
export function vigilarCarpetas({ store, pedir, espera = 300 }) {
  const vistos = new Set(valores(store.estado, 'projects').map((p) => String(p.id)));
  const intentadas = new Set();
  let timer = null;
  let enVuelo = false;
  let otraVez = false;
  let parado = false;

  async function traer() {
    timer = null;
    if (enVuelo) { otraVez = true; return; }
    enVuelo = true;
    try {
      const r = await pedir('GET', '/api/x/folders');
      if (!parado) aplicarCarpetas(store, r);
    } catch (e) {
      console.warn('carpetas:', e);
    } finally {
      enVuelo = false;
      if (otraVez && !parado) { otraVez = false; programar(); }
    }
  }
  function programar() {
    if (!timer && !parado) timer = setTimeout(traer, espera);
  }
  const quitar = store.suscribir((estado) => {
    let falta = false;
    for (const id of estado.projects?.keys() ?? []) {
      if (esTemporal(id) || vistos.has(String(id))) continue;
      vistos.add(String(id));
      falta = true;
    }
    for (const u of estado.xProjectFolders?.values() ?? []) {
      const c = String(u.folderId);
      if (estado.xFolders?.has(c) || intentadas.has(c)) continue;
      intentadas.add(c);
      falta = true;
    }
    if (falta) programar();
  });
  return () => {
    parado = true;
    clearTimeout(timer);
    quitar();
  };
}
