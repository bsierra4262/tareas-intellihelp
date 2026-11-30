// Pantalla de tablero (/boards/:id): encabezado (nombre editable, estrella, vista, filtros, miembros, menú) y las
// listas en fila con desplazamiento horizontal. Carga con cargarTablero(): GET /api/boards/:id y /api/x/boards/:id
// en paralelo. Los permisos (permisos.js) necesitan los projectManagers de GET /api/projects (cargarBase): la
// primera pintada espera a que esa carga termine, así un manager no ve la pantalla como lector un instante.
import { h, icono, reconciliar, vaciar } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { capacidades } from '../../nucleo/permisos.js';
import { listasVisibles } from '../../nucleo/selectores.js';
import { POS_GAP } from '../../nucleo/posiciones.js';
import { anotarReciente } from '../../nucleo/recientes.js';
import { navegar } from '../../nucleo/rutas.js';
import { activarAmbito, fijarCapacidades } from '../../nucleo/atajos.js';
import { abrirMenu } from '../../componentes/menu.js';
import { abrirPopover } from '../../componentes/popover.js';
import { avatar } from '../../componentes/avatar.js';
import { estiloFondo, aplicarFondo, selectorFondo } from './fondos.js';
import { indiceTablero, alCambiarEtiquetas, etiquetasExpandidas } from './tarjeta_mini.js';
import { crearColumna, editarEnLugar, idTemporal, esTemporal, mensajeError } from './lista.js';
import { alternarEstrella } from '../inicio.js';
import { activarArrastre } from './arrastre.js';
import { registrarAtajosMini } from '../tarjeta/acciones.js';
import { abrirArchivo, cerrarArchivo } from './archivo.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

/** Vistas del tablero (`?vista=`). Las que todavía no existen se muestran deshabilitadas en el selector. */
const VISTAS = [
  { id: 'kanban', icono: 'kanban', lista: true },
  { id: 'calendario', icono: 'calendar', lista: false },
  { id: 'tabla', icono: 'layout-grid', lista: false },
  { id: 'panel', icono: 'layout-dashboard', lista: false },
  { id: 'cronograma', icono: 'chart-column', lista: false },
];

/** Hijos de una tarjeta que trae GET /api/boards/:id (para descartar los que ya no existen al recargar). */
const HIJOS_DE_TARJETA = ['cardMemberships', 'cardLabels', 'taskLists', 'attachments', 'customFieldValues'];

/**
 * Saca del store lo del tablero que ya no viene en `respuesta` (borrado mientras no se miraba). Las tarjetas de
 * las listas de sistema (archivo, papelera) no vienen en GET /api/boards/:id: esas no se tocan. Exportada para los tests.
 */
export function purgarTablero(store, boardId, respuesta) {
  const inc = respuesta?.included ?? {};
  const ids = (tipo) => new Set((inc[tipo] ?? []).map((x) => String(x.id)));
  const listas = ids('lists');
  const finitas = new Set((inc.lists ?? []).filter((l) => l.type === 'active' || l.type === 'closed').map((l) => String(l.id)));
  const e = store.estado;
  for (const l of valores(e, 'lists')) if (l.boardId === boardId && !listas.has(l.id) && !esTemporal(l.id)) store.quitar('lists', l.id);
  for (const tipo of ['labels', 'boardMemberships']) {
    const vigentes = ids(tipo);
    for (const x of valores(e, tipo)) if (x.boardId === boardId && !vigentes.has(x.id)) store.quitar(tipo, x.id);
  }
  const tarjetas = ids('cards');
  const delTablero = new Set();
  for (const c of valores(e, 'cards')) {
    if (c.boardId !== boardId || esTemporal(c.id)) continue;
    if (tarjetas.has(c.id)) { delTablero.add(c.id); continue; }
    if (finitas.has(c.listId) || !listas.has(c.listId)) { delTablero.add(c.id); store.quitar('cards', c.id); }
  }
  // Checklists y grupos de campos se juntan antes de quitar nada (sus hijos se reconocen por ellos).
  const checklists = new Set(valores(e, 'taskLists').filter((tl) => delTablero.has(tl.cardId)).map((tl) => tl.id));
  const grupos = new Set(valores(e, 'customFieldGroups')
    .filter((g) => g.boardId === boardId || delTablero.has(g.cardId)).map((g) => g.id));
  for (const tipo of HIJOS_DE_TARJETA) {
    const vigentes = ids(tipo);
    for (const x of valores(e, tipo)) if (delTablero.has(x.cardId) && !vigentes.has(x.id)) store.quitar(tipo, x.id);
  }
  const tareas = ids('tasks');
  for (const x of valores(e, 'tasks')) if (checklists.has(x.taskListId) && !tareas.has(x.id)) store.quitar('tasks', x.id);
  const gruposVigentes = ids('customFieldGroups');
  for (const id of grupos) if (!gruposVigentes.has(id)) store.quitar('customFieldGroups', id);
  const campos = ids('customFields');
  for (const x of valores(e, 'customFields')) if (grupos.has(x.customFieldGroupId) && !campos.has(x.id)) store.quitar('customFields', x.id);
}

/**
 * Trae el tablero (GET /api/boards/:id y GET /api/x/boards/:id en paralelo), lo pone en el store en un solo lote
 * (descartando lo que se borró) y lo anota en Recientes. Falla con el ErrorApi del primero que falle.
 */
export async function cargarTablero(boardId, store, { senal } = {}) {
  const id = String(boardId);
  const [tablero, extras] = await Promise.all([
    pedir('GET', `/api/boards/${enc(id)}`, undefined, { senal }),
    pedir('GET', `/api/x/boards/${enc(id)}`, undefined, { senal }),
  ]);
  store.lote(() => {
    purgarTablero(store, id, tablero);
    store.aplicar(tablero, 'boards');
    store.aplicar(extras);
  });
  anotarReciente(id);
}

export function montar(contenedor, ruta, { store, sesion, carga, alCambiarCarga, cursorListo, alResync }) {
  const boardId = String(ruta.params.id);
  const usuario = sesion.usuario;
  const vista = VISTAS.find((v) => v.id === ruta.query.vista && v.lista) ?? VISTAS[0];
  const control = new AbortController();
  let estadoCarga = 'cargando'; // cargando | listo | noEncontrado | error
  let caps = { ver: false, editar: false, comentar: false, administrar: false };
  let indice = null;
  let firmaCabecera = '';
  let editandoNombre = false;
  const quitar = [];

  activarAmbito('tablero');
  const raiz = h('div', { class: 'tablero', 'data-board-id': boardId });
  contenedor.append(raiz);

  // ---------- encabezado ----------
  const titulo = h('h1', { class: 'tablero__titulo' });
  const estrella = h('button', { type: 'button', class: 'tablero__boton tablero__estrella', onClick: () => {
    const b = store.estado.boards.get(boardId);
    if (b) alternarEstrella(store, b);
  } }, icono('star'));
  const botonVista = h('button', { type: 'button', class: 'tablero__boton', 'aria-haspopup': 'menu', 'aria-expanded': 'false',
    'aria-label': `${t('tablero.vista')}: ${t(`tablero.vistas.${vista.id}`)}`, onClick: () => menuVistas() }, icono(vista.icono), h('span', { class: 'tablero__boton-texto' }, t(`tablero.vistas.${vista.id}`)),
  icono('chevron-down'));
  // Los filtros llegan con la Task 15: el botón queda en su lugar, deshabilitado.
  const botonFiltros = h('button', { type: 'button', class: 'tablero__boton', 'aria-disabled': 'true',
    'aria-label': `${t('tablero.filtros')} (${t('tablero.pronto')})`, title: t('tablero.pronto') },
    icono('filter'), h('span', { class: 'tablero__boton-texto' }, t('tablero.filtros')));
  const miembros = h('button', { type: 'button', class: 'tablero__miembros', 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
    onClick: () => verMiembros() });
  const botonMenu = h('button', { type: 'button', class: 'tablero__boton tablero__boton--icono', 'aria-haspopup': 'menu',
    'aria-expanded': 'false', 'aria-label': t('tablero.menu'), title: t('tablero.menu'), onClick: () => menuTablero() }, icono('ellipsis'));
  const soloLectura = h('span', { class: 'tablero__lectura', hidden: true }, icono('eye'), t('tablero.soloLectura'));
  const cabecera = h('header', { class: 'tablero__cabecera' },
    h('div', { class: 'tablero__izquierda' }, titulo, estrella, botonVista, botonFiltros, soloLectura),
    h('div', { class: 'tablero__derecha' }, miembros, botonMenu));

  // ---------- lienzo: listas + agregar lista ----------
  const listasEl = h('div', { class: 'tablero__listas' });
  const agregarLista = h('div', { class: 'agregar-lista' });
  const lienzo = h('div', { class: 'tablero__lienzo', role: 'region', 'aria-label': t('tablero.listas'), tabIndex: -1 },
    listasEl, agregarLista);
  const columnas = new WeakMap(); // elemento → columna

  const ctxLista = {
    store,
    boardId,
    board: () => store.estado.boards.get(boardId),
    listas: () => listasVisibles(store.estado, boardId),
    indice: () => indice ?? indiceTablero(store.estado),
    // Arrastre (Task 7): "Mover…" en cada mini y correr la lista sin arrastrar.
    decorarTarjeta: (li, d) => arrastre?.decorarTarjeta(li, d) ?? li,
    moverLista: (listId, delta) => arrastre?.moverLista(listId, delta),
  };
  let arrastre = null;

  // ---------- nombre del tablero ----------
  function pintarNombre(board) {
    if (editandoNombre) return;
    const conFoco = titulo.contains(document.activeElement);
    if (caps.administrar) {
      titulo.replaceChildren(h('button', { type: 'button', class: 'tablero__nombre', title: t('tablero.renombrar'),
        onClick: () => renombrar() }, board.name));
    } else {
      titulo.replaceChildren(h('span', { class: 'tablero__nombre tablero__nombre--fijo' }, board.name));
    }
    if (conFoco) titulo.querySelector('button')?.focus();
  }

  function renombrar() {
    const board = store.estado.boards.get(boardId);
    if (!board) return;
    editandoNombre = true;
    editarEnLugar(titulo, {
      valor: board.name, etiqueta: t('tablero.nombre'), clase: 'tablero__campo-nombre',
      guardar: async (name) => {
        try {
          const r = await store.optimista('boards', boardId, { name }, pedir('PATCH', `/api/boards/${enc(boardId)}`, { name }));
          if (r?.item) store.upsert('boards', { ...store.estado.boards.get(boardId), ...r.item });
        } catch (e) {
          console.error(e);
          avisar(mensajeError(e), { tipo: 'error' });
        }
      },
      alTerminar: () => {
        editandoNombre = false;
        firmaCabecera = '';
        pintar();
        titulo.querySelector('button')?.focus();
      },
    });
  }

  // ---------- vistas, miembros y menú ----------
  function menuVistas() {
    abrirMenu(botonVista, VISTAS.map((v) => ({
      tipo: 'radio', marcado: v.id === vista.id, deshabilitado: !v.lista,
      texto: v.lista ? t(`tablero.vistas.${v.id}`) : `${t(`tablero.vistas.${v.id}`)} · ${t('tablero.pronto')}`,
      accion: () => {},
    })), { etiqueta: t('tablero.vista') });
  }

  function membresias(estado) {
    return valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId)
      .map((m) => ({ m, u: estado.users.get(m.userId) })).filter((x) => x.u)
      .sort((a, b) => String(a.u.name ?? '').localeCompare(String(b.u.name ?? '')));
  }

  function verMiembros() {
    const lista = membresias(store.estado);
    abrirPopover(miembros, h('div', { class: 'miembros-tablero' },
      h('p', { class: 'miembros-tablero__titulo' }, t('tablero.miembros')),
      h('ul', { class: 'miembros-tablero__lista', role: 'list' }, lista.map(({ m, u }) => h('li', { class: 'miembros-tablero__fila' },
        avatar(u, { tamano: 'mediano' }),
        h('span', { class: 'miembros-tablero__datos' },
          h('strong', {}, u.name || u.username || ''),
          h('span', {}, m.role === 'editor' ? t('tablero.rol.editor')
            : m.canComment ? `${t('tablero.rol.viewer')} · ${t('tablero.puedeComentar')}` : t('tablero.rol.viewer'))))))),
    { etiqueta: t('tablero.miembros') });
  }

  function menuTablero() {
    const estado = store.estado;
    const board = estado.boards.get(boardId);
    if (!board) return;
    const esMiembro = valores(estado, 'boardMemberships').some((m) => m.boardId === boardId && m.userId === usuario.id);
    abrirMenu(botonMenu, [
      caps.editar ? { texto: t('tablero.fondo'), icono: 'image', accion: () => elegirFondo() } : null,
      esMiembro ? {
        texto: board.isSubscribed ? t('tablero.dejarSeguir') : t('tablero.seguir'), icono: board.isSubscribed ? 'eye-off' : 'eye',
        accion: () => seguir(!board.isSubscribed),
      } : null,
      { texto: t('tablero.archivo'), icono: 'archive', accion: () => abrirArchivo({ store, boardId, caps: () => caps, anfitrion: raiz, disparador: botonMenu }) },
      { texto: t('tablero.irEspacio'), icono: 'folder', accion: () => navegar(`/projects/${enc(board.projectId)}`) },
    ], { etiqueta: t('tablero.menu') });
  }

  async function seguir(isSubscribed) {
    try {
      await store.optimista('boards', boardId, { isSubscribed }, pedir('PATCH', `/api/boards/${enc(boardId)}`, { isSubscribed }));
      avisar(isSubscribed ? t('tablero.siguiendo') : t('tablero.noSiguiendo'), { tipo: 'ok' });
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  async function elegirFondo() {
    const estado = store.estado;
    const board = estado.boards.get(boardId);
    const m = await import('../espacio.js');
    const imagenes = valores(estado, 'backgroundImages').filter((i) => i.projectId === board.projectId);
    selectorFondo(botonMenu, {
      actual: estado.xBoards.get(boardId)?.background ?? null,
      imagenes,
      alElegir: (fondo) => m.cambiarFondoTablero(store, boardId, fondo),
      subir: caps.administrar
        ? (archivo, prog) => m.subirImagenFondo(store, board.projectId, archivo, prog, { paraTablero: true })
        : null,
    });
  }

  // ---------- agregar lista ----------
  let composerLista = null;
  const botonAgregarLista = h('button', { type: 'button', class: 'agregar-lista__boton', onClick: () => abrirComposerLista() },
    icono('plus'), t('tablero.agregarLista'));

  function abrirComposerLista() {
    if (!composerLista) {
      const campo = h('input', { type: 'text', class: 'composer__campo', maxLength: 128, autocomplete: 'off',
        'aria-label': t('tablero.nombreLista'), placeholder: t('tablero.nombreLista') });
      const cerrar = () => {
        composerLista = null;
        agregarLista.replaceChildren(botonAgregarLista);
        botonAgregarLista.focus();
      };
      const enviar = () => {
        const nombre = campo.value.replace(/\s+/g, ' ').trim();
        campo.focus();
        if (!nombre) return;
        campo.value = '';
        crearLista(nombre);
      };
      campo.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrar(); }
      });
      campo.addEventListener('blur', () => {
        setTimeout(() => {
          if (composerLista && !composerLista.contains(document.activeElement) && !campo.value.trim()) cerrar();
        }, 120);
      });
      composerLista = h('form', { class: 'composer composer--lista', onSubmit: (e) => { e.preventDefault(); enviar(); } },
        campo,
        h('div', { class: 'composer__acciones' },
          h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('tablero.crearLista')),
          h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.cancelar'), onClick: cerrar }, icono('x'))));
      agregarLista.replaceChildren(composerLista);
    }
    composerLista.querySelector('input').focus();
    agregarLista.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }

  async function crearLista(name) {
    const listas = listasVisibles(store.estado, boardId);
    const ultima = listas[listas.length - 1];
    const position = (ultima?.position ?? 0) + POS_GAP;
    const tmp = idTemporal();
    store.upsert('lists', { id: tmp, boardId, type: 'active', position, name, color: null });
    try {
      const r = await pedir('POST', `/api/boards/${enc(boardId)}/lists`, { type: 'active', position, name });
      store.lote(() => {
        store.quitar('lists', tmp);
        store.aplicar(r, 'lists');
      });
    } catch (e) {
      console.error(e);
      store.quitar('lists', tmp);
      avisar(mensajeError(e), { tipo: 'error' });
    }
    requestAnimationFrame(() => agregarLista.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
  }

  // ---------- pintar ----------
  function esqueleto() {
    return h('div', { class: 'tablero__lienzo', 'aria-hidden': 'true' },
      h('div', { class: 'tablero__listas' }, [5, 3, 4].map((n) => h('section', { class: 'lista lista--cargando' },
        h('div', { class: 'lista__caja' }, h('div', { class: 'lista__cabecera' }, h('span', { class: 'lista__barra-cargando' })),
          h('ul', { class: 'lista__tarjetas', role: 'list' }, Array.from({ length: n }, () => h('li', { class: 'tarjeta-mini tarjeta-mini--cargando' }))))))));
  }

  function pintarEstado() {
    raiz.removeAttribute('aria-busy');
    if (estadoCarga === 'cargando') {
      raiz.setAttribute('aria-busy', 'true');
      vaciar(raiz).append(h('header', { class: 'tablero__cabecera' }, h('h1', { class: 'tablero__titulo' },
        h('span', { class: 'tablero__nombre tablero__nombre--fijo' }, store.estado.boards.get(boardId)?.name ?? t('app.cargando')))), esqueleto());
      return;
    }
    const noEncontrado = estadoCarga === 'noEncontrado';
    vaciar(raiz).append(h('div', { class: 'pagina' }, h('div', { class: 'vacio', role: noEncontrado ? null : 'alert' },
      h('span', { class: 'vacio__icono' }, icono(noEncontrado ? 'lock' : 'circle-alert')),
      h('h1', { class: 'vacio__titulo' }, noEncontrado ? t('tablero.noEncontrado') : t('tablero.error')),
      noEncontrado
        ? h('a', { class: 'boton', href: '/' }, t('accion.volver'))
        : h('button', { type: 'button', class: 'boton', onClick: () => cargar() }, t('accion.reintentar')))));
    document.title = `${noEncontrado ? t('tablero.noEncontrado') : t('tablero.error')} · ${t('app.nombre')}`;
  }

  function pintarCabecera(estado, board) {
    const conEstrella = estado.stars?.has(boardId);
    const lista = membresias(estado);
    const firma = JSON.stringify([board.name, caps, conEstrella, lista.map(({ m, u }) => [m.role, u.id, u.name, u.avatar?.url])]);
    if (firma === firmaCabecera) return;
    firmaCabecera = firma;
    pintarNombre(board);
    document.title = `${board.name} · ${t('app.nombre')}`;
    estrella.setAttribute('aria-pressed', String(!!conEstrella));
    estrella.setAttribute('aria-label', t('inicio.favorito', { nombre: board.name }));
    estrella.title = conEstrella ? t('inicio.quitarFavorito') : t('inicio.marcarFavorito');
    soloLectura.hidden = caps.editar;
    const visibles = lista.slice(0, 5);
    miembros.replaceChildren(...visibles.map(({ u }) => avatar(u, { tamano: 'chico' })));
    if (lista.length > visibles.length) miembros.append(h('span', { class: 'tablero__miembros-resto' }, `+${lista.length - visibles.length}`));
    miembros.setAttribute('aria-label', plural('tablero.miembrosN', lista.length));
    miembros.title = plural('tablero.miembrosN', lista.length);
    miembros.hidden = !lista.length;
  }

  function pintar() {
    if (estadoCarga !== 'listo') return;
    if (arrastre?.ocupado()) return; // Sortable tiene el DOM: se pinta al soltar (alTerminar)
    const estado = store.estado;
    const board = estado.boards.get(boardId);
    if (!board) { estadoCarga = 'noEncontrado'; pintarEstado(); return; }
    let enfocarTitulo = false;
    if (!raiz.contains(cabecera)) {
      // Al navegar, el marco enfocó el título provisorio: el foco pasa al título real.
      enfocarTitulo = raiz.contains(document.activeElement);
      raiz.removeAttribute('aria-busy');
      vaciar(raiz).append(cabecera, lienzo);
      arrastre ??= activarArrastre(lienzo, { store, boardId, puedeEditar: () => caps.editar, alTerminar: () => pintar() });
    }
    caps = capacidades(estado, boardId, usuario);
    fijarCapacidades(caps);
    raiz.classList.toggle('tablero--lector', !caps.editar);
    const fondo = estiloFondo(estado.xBoards?.get(boardId), estado.projects?.get(board.projectId), estado.backgroundImages);
    aplicarFondo(raiz, fondo);
    pintarCabecera(estado, board);
    if (enfocarTitulo) { titulo.tabIndex = -1; titulo.focus(); }

    indice = indiceTablero(estado);
    const comun = { indice, ahora: new Date(), caps, edades: !!board.displayCardAges };
    const listas = listasVisibles(estado, boardId);
    reconciliar(listasEl, listas, (l) => l.id, (l) => {
      const col = crearColumna(l, ctxLista);
      columnas.set(col.el, col);
      col.pintar(estado, l, comun);
      return col.el;
    }, (el, l) => columnas.get(el)?.pintar(estado, l, comun));

    if (!caps.editar) {
      composerLista = null;
      agregarLista.replaceChildren();
      agregarLista.hidden = true;
    } else {
      agregarLista.hidden = false;
      if (!composerLista && !agregarLista.contains(botonAgregarLista)) agregarLista.replaceChildren(botonAgregarLista);
    }
    botonAgregarLista.replaceChildren(icono('plus'), listas.length ? t('tablero.agregarOtraLista') : t('tablero.agregarLista'));
    lienzo.classList.toggle('tablero__lienzo--vacio', !listas.length);
    arrastre.sincronizar();
  }

  /** Resuelve cuando cargarBase ya no está 'cargando' (los permisos necesitan los projectManagers). */
  function esperarBase() {
    if (carga() !== 'cargando') return Promise.resolve();
    return new Promise((ok) => {
      const fuera = alCambiarCarga((e) => { if (e !== 'cargando') { fuera(); ok(); } });
      quitar.push(fuera);
    });
  }

  async function cargar() {
    estadoCarga = 'cargando';
    firmaCabecera = '';
    pintarEstado();
    performance.mark(`tablero:cargar:${boardId}`);
    try {
      // El cursor de /changes se pide antes del GET completo (refresco en vivo): así no se pierde nada en el medio.
      const tablero = (cursorListo?.() ?? Promise.resolve()).then(() => cargarTablero(boardId, store, { senal: control.signal }));
      await Promise.all([tablero, esperarBase()]);
    } catch (e) {
      if (e?.name === 'AbortError' || control.signal.aborted) return;
      console.error(e);
      estadoCarga = e?.status === 404 || e?.status === 403 ? 'noEncontrado' : 'error';
      pintarEstado();
      return;
    }
    if (control.signal.aborted) return;
    estadoCarga = 'listo';
    pintar();
    if (recargaPendiente) { recargaPendiente = false; recargar(); } // un resync llegó mientras cargaba
    requestAnimationFrame(() => {
      try {
        performance.measure('tablero:primer-pintado', `tablero:cargar:${boardId}`);
      } catch { /* sin la marca (otra navegación): no se mide */ }
    });
  }

  quitar.push(store.suscribir(pintar));
  // Una vez por minuto: los vencimientos ("pronto", "vencido") y la edad de las tarjetas cambian solos con la hora.
  const reloj = setInterval(() => { if (estadoCarga === 'listo') pintar(); }, 60000);
  quitar.push(() => clearInterval(reloj));
  function marcarEtiquetas(expandidas) {
    raiz.classList.toggle('tablero--etiquetas', expandidas);
    for (const b of raiz.querySelectorAll('.tarjeta-mini__etiquetas')) b.setAttribute('aria-pressed', String(expandidas));
  }
  marcarEtiquetas(etiquetasExpandidas());
  quitar.push(alCambiarEtiquetas(marcarEtiquetas));
  quitar.push(registrarAtajosMini(lienzo, store));
  // Si la base falló, reintentar desde el marco también vuelve a calcular permisos.
  quitar.push(alCambiarCarga(() => { if (estadoCarga === 'listo') pintar(); }));

  /** Resync de /changes (se perdieron cambios): recarga sin esqueleto, así quedan el scroll y lo abierto. */
  // Si llega mientras se carga (el cursor salió tarde) o mientras otra recarga sigue en vuelo, se hace al terminar.
  let recargaPendiente = false;
  let recargando = false;
  async function recargar() {
    if (estadoCarga === 'error') { cargar(); return; }
    if (estadoCarga === 'cargando' || recargando) { recargaPendiente = true; return; }
    if (estadoCarga !== 'listo') return;
    recargando = true;
    try {
      await cargarTablero(boardId, store, { senal: control.signal });
    } catch (e) {
      if (e?.name === 'AbortError' || control.signal.aborted) return;
      if (e?.status !== 404 && e?.status !== 403) { console.error(e); return; }
      estadoCarga = 'noEncontrado';
      pintarEstado();
    } finally {
      recargando = false;
      if (recargaPendiente && estadoCarga === 'listo' && !control.signal.aborted) { recargaPendiente = false; recargar(); }
    }
  }
  if (alResync) quitar.push(alResync(recargar));
  cargar();

  return () => {
    control.abort();
    cerrarArchivo();
    arrastre?.destruir();
    for (const fn of quitar) fn();
  };
}
