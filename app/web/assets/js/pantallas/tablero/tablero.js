// Pantalla de tablero (/boards/:id): encabezado (nombre editable, estrella, vista, filtros, miembros, menú) y las
// listas en fila con desplazamiento horizontal, o la vista elegida en `?vista=` (Task 21: calendario y tabla, de
// pantallas/vistas/, cargadas sólo al usarlas; Task 22: panel y cronograma; cambiar de vista vuelve a montar la pantalla). Los filtros (Task 15) viven en la URL: las tarjetas que no pasan no
// se pintan (así el arrastre, que cuenta las del DOM, calcula bien las posiciones) y cambiar el filtro no vuelve a
// montar la pantalla (main.js la considera la misma). Carga con cargarTablero(): GET /api/boards/:id y /api/x/boards/:id
// en paralelo. Los permisos (permisos.js) necesitan los projectManagers de GET /api/projects (cargarBase): la
// primera pintada espera a que esa carga termine, así un manager no ve la pantalla como lector un instante.
import { h, icono, reconciliar, vaciar } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { capacidades } from '../../nucleo/permisos.js';
import { listasVisibles } from '../../nucleo/selectores.js';
import { POS_GAP } from '../../nucleo/posiciones.js';
import { anotarReciente, recordarVista } from '../../nucleo/recientes.js';
import { navegar, alCambiarRuta } from '../../nucleo/rutas.js';
import { activarAmbito, fijarCapacidades, registrarAtajo } from '../../nucleo/atajos.js';
import { filtroDesdeQuery, filtroVacio, hayFiltro, cumpleFiltro, indiceFiltro, conFiltro } from '../../nucleo/filtros.js';
import { abrirModal } from '../../componentes/modal.js';
import { abrirMenu } from '../../componentes/menu.js';
import { avatar } from '../../componentes/avatar.js';
import { estiloFondo, aplicarFondo, selectorFondo } from './fondos.js';
import { indiceTablero, alCambiarEtiquetas, etiquetasExpandidas } from './tarjeta_mini.js';
import { crearColumna, editarEnLugar, idTemporal, esTemporal, mensajeError } from './lista.js';
import { alternarEstrella } from '../inicio.js';
import { activarArrastre } from './arrastre.js';
import { espejosPorLista, quitarEspejo } from './espejos.js';
import { aplicarExtras } from '../../nucleo/cambios.js';
import { registrarAtajosMini } from '../tarjeta/acciones.js';
import { abrirArchivo, cerrarArchivo } from './archivo.js';
import { abrirCompartir } from './miembros.js';
import { abrirFiltros } from './filtros_ui.js';
import { abrirMenuTablero, cerrarMenuTablero } from './menu_tablero.js';
import { abrirCopiarTablero } from './plantillas.js';
import { VISTAS_TABLERO, vistaDeQuery } from '../vistas/comun.js';
import { cargarReglas } from '../automatizacion/reglas.js';
import { crearBotonesTablero } from '../automatizacion/botones.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

/** Módulo de cada vista que no es el tablero (se importa sólo al abrirla). */
const MODULOS_VISTA = {
  calendario: () => import('../vistas/calendario.js'),
  tabla: () => import('../vistas/tabla.js'),
  panel: () => import('../vistas/panel.js'),
  cronograma: () => import('../vistas/cronograma.js'),
};

/** URL del tablero con la vista `vista` (y el resto de la query, filtros incluidos). Exportada para los tests. */
export function urlConVista(boardId, query, vista) {
  const p = new URLSearchParams(Object.entries(query ?? {}).filter(([k, v]) => k !== 'vista' && typeof v === 'string'));
  if (vista !== 'kanban') p.set('vista', vista);
  const q = p.toString().replace(/%2C/gi, ',');
  return `/boards/${enc(boardId)}${q ? `?${q}` : ''}`;
}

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
 * (descartando lo que se borró) y, si `anotar`, lo anota en Recientes. Falla con el ErrorApi del primero que falle.
 */
export async function cargarTablero(boardId, store, { senal, anotar = true } = {}) {
  const id = String(boardId);
  const [tablero, extras] = await Promise.all([
    pedir('GET', `/api/boards/${enc(id)}`, undefined, { senal }),
    pedir('GET', `/api/x/boards/${enc(id)}`, undefined, { senal }),
  ]);
  store.lote(() => {
    purgarTablero(store, id, tablero);
    store.aplicar(tablero, 'boards');
    // aplicarExtras además saca los extras de este tablero que ya no vienen (espejos quitados, votos retirados...).
    aplicarExtras(store, id, extras);
  });
  if (anotar) anotarReciente(id);
}

export function montar(contenedor, ruta, { store, sesion, carga, alCambiarCarga, cursorListo, alResync }) {
  const boardId = String(ruta.params.id);
  const usuario = sesion.usuario;
  // Sin `vista` en la URL, main.js ya puso la recordada (si había).
  const vista = VISTAS_TABLERO.find((v) => v.id === vistaDeQuery(ruta.query));
  recordarVista(boardId, vista.id);
  const control = new AbortController();
  let vistaUI = null; // la vista que no es el tablero (calendario, tabla), ya creada
  const contenedorVista = h('div', { class: `tablero__vista tablero__vista--${vista.id}` });
  let estadoCarga = 'cargando'; // cargando | listo | noEncontrado | error
  let caps = { ver: false, editar: false, comentar: false, administrar: false };
  let indice = null;
  let firmaCabecera = '';
  let editandoNombre = false;
  let filtro = filtroDesdeQuery(ruta.query);
  let coincidencias = { n: 0, total: 0 };
  let popFiltros = null;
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
  const cuentaFiltros = h('span', { class: 'tablero__filtros-cuenta', 'aria-hidden': 'true', hidden: true });
  const botonFiltros = h('button', { type: 'button', class: 'tablero__boton tablero__filtros', 'aria-haspopup': 'dialog',
    'aria-expanded': 'false', title: `${t('tablero.filtros')} (f)`, onClick: () => verFiltros() },
  icono('filter'), h('span', { class: 'tablero__boton-texto' }, t('tablero.filtros')), cuentaFiltros);
  const limpiarFiltros = h('button', { type: 'button', class: 'tablero__boton tablero__boton--icono', hidden: true,
    'aria-label': t('filtros.limpiar'), title: `${t('filtros.limpiar')} (x)`, onClick: () => cambiarFiltro(filtroVacio()) }, icono('x'));
  const miembros = h('button', { type: 'button', class: 'tablero__miembros', 'aria-haspopup': 'dialog',
    onClick: () => verMiembros() });
  const botonCompartir = h('button', { type: 'button', class: 'tablero__boton', 'aria-haspopup': 'dialog', hidden: true, 'aria-label': t('miembros.compartir'), title: t('miembros.compartir'),
    onClick: () => verMiembros() }, icono('users'), h('span', { class: 'tablero__boton-texto' }, t('miembros.compartir')));
  const botonMenu = h('button', { type: 'button', class: 'tablero__boton tablero__boton--icono',
    'aria-expanded': 'false', 'aria-label': t('tablero.menu'), title: t('tablero.menu'), onClick: () => menuTablero() }, icono('ellipsis'));
  const soloLectura = h('span', { class: 'tablero__lectura', hidden: true }, icono('eye'), t('tablero.soloLectura'));
  // Tablero plantilla (Task 23): una franja con "Crear tablero desde aquí".
  const franjaPlantilla = h('div', { class: 'tablero__plantilla', role: 'note', hidden: true },
    icono('bookmark'), h('strong', {}, t('plantillas.franja')), h('span', { class: 'tablero__plantilla-texto' }, t('plantillas.franjaTexto')),
    h('button', { type: 'button', class: 'boton boton--chico tablero__plantilla-boton', 'aria-haspopup': 'dialog',
      onClick: () => abrirCopiarTablero({ store, usuario }, { boardId, modo: 'plantilla' }) }, t('plantillas.crearDesdeAqui')));
  // Botones de tablero (Task 25): los de la automatización, para quien edita.
  const botonesTablero = crearBotonesTablero({ store, boardId, caps: () => caps });
  const cabecera = h('header', { class: 'tablero__cabecera' },
    h('div', { class: 'tablero__izquierda' }, titulo, estrella, botonVista, botonFiltros, limpiarFiltros, soloLectura),
    h('div', { class: 'tablero__derecha' }, botonesTablero.el, miembros, botonCompartir, botonMenu),
    franjaPlantilla);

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
    // Espejos (Task 27): su menú (abrir el original, mover, quitar) para quien edita.
    decorarEspejo: (li, d) => arrastre?.decorarEspejo(li, d, { quitar: (id) => {
      // La mini desaparece: el foco pasa a la vecina (o al pie de la lista) en vez de perderse.
      const el = lienzo.querySelector(`[data-espejo-id="${CSS.escape(String(id))}"]`);
      const vecina = el?.nextElementSibling ?? el?.previousElementSibling;
      (vecina?.querySelector('a, button') ?? el?.closest('.lista')?.querySelector('.lista__agregar, .lista__menu'))?.focus();
      quitarEspejo(store, id);
    } }) ?? li,
    moverLista: (listId, delta) => arrastre?.moverLista(listId, delta),
    // Filtros (Task 15): ¿el filtro vigente deja afuera a esta tarjeta?
    ocultaPorFiltro: (card) => hayFiltro(filtro) && !cumpleFiltro(store.estado, card, filtro, new Date(), usuario.id),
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
    abrirMenu(botonVista, VISTAS_TABLERO.map((v) => ({
      tipo: 'radio', marcado: v.id === vista.id, deshabilitado: !v.lista,
      texto: v.lista ? t(`tablero.vistas.${v.id}`) : `${t(`tablero.vistas.${v.id}`)} · ${t('tablero.pronto')}`,
      accion: () => cambiarVista(v.id),
    })), { etiqueta: t('tablero.vista') });
  }

  /** Otra vista: entrada nueva en el historial (atrás vuelve a la anterior), con los mismos filtros. */
  function cambiarVista(id) {
    if (id === vista.id) return;
    recordarVista(boardId, id);
    navegar(urlConVista(boardId, Object.fromEntries(new URLSearchParams(location.search)), id));
  }

  function membresias(estado) {
    return valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId)
      .map((m) => ({ m, u: estado.users.get(m.userId) })).filter((x) => x.u)
      .sort((a, b) => String(a.u.name ?? '').localeCompare(String(b.u.name ?? '')));
  }

  function verMiembros() {
    abrirCompartir({ store, boardId, usuario });
  }

  function menuTablero() {
    if (!store.estado.boards.get(boardId)) return;
    cerrarArchivo();
    abrirMenuTablero({
      store, boardId, usuario, caps: () => caps, anfitrion: raiz, disparador: botonMenu,
      filtro: () => filtro, cambiarFiltro,
      abrirArchivo: () => abrirArchivo({ store, boardId, caps: () => caps, anfitrion: raiz, disparador: botonMenu }),
      elegirFondo: (ancla) => elegirFondo(ancla),
      seguir: (v) => seguir(v),
    });
  }

  // ---------- filtros ----------
  /** Cambia el filtro: a la URL (reemplazando, sin entrada nueva en el historial) y a la pantalla. */
  function cambiarFiltro(f) {
    const actual = `/boards/${enc(boardId)}`;
    if (location.pathname === actual) {
      const q = Object.fromEntries(new URLSearchParams(location.search));
      navegar(conFiltro(actual, q, f), { reemplazar: true });
    }
    aplicarFiltro(f);
  }

  function aplicarFiltro(f) {
    if (JSON.stringify(f) === JSON.stringify(filtro)) return;
    filtro = f;
    pintar();
    popFiltros?.refrescar();
  }

  function verFiltros() {
    if (estadoCarga !== 'listo') return;
    popFiltros = abrirFiltros(botonFiltros, {
      store, boardId, yoId: usuario.id, filtro: () => filtro, cambiar: cambiarFiltro, coinciden: () => coincidencias,
      alCerrar: () => { popFiltros = null; },
    });
  }

  function pintarFiltros() {
    const activo = hayFiltro(filtro);
    botonFiltros.classList.toggle('tablero__boton--activo', activo);
    cuentaFiltros.hidden = !activo;
    cuentaFiltros.textContent = String(coincidencias.n);
    botonFiltros.setAttribute('aria-label', activo
      ? `${t('tablero.filtros')}: ${plural('filtros.coinciden', coincidencias.n, { total: coincidencias.total })}`
      : t('tablero.filtros'));
    limpiarFiltros.hidden = !activo;
    lienzo.classList.toggle('tablero__lienzo--filtrado', activo);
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

  async function elegirFondo(ancla = botonMenu) {
    const estado = store.estado;
    const board = estado.boards.get(boardId);
    const m = await import('../espacio.js');
    const imagenes = valores(estado, 'backgroundImages').filter((i) => i.projectId === board.projectId);
    selectorFondo(ancla, {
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
    const esPlantilla = !!estado.xBoards?.get(boardId)?.isTemplate;
    const firma = JSON.stringify([board.name, caps, conEstrella, esPlantilla, lista.map(({ m, u }) => [m.role, u.id, u.name, u.avatar?.url])]);
    if (firma === firmaCabecera) return;
    firmaCabecera = firma;
    pintarNombre(board);
    document.title = `${board.name} · ${t('app.nombre')}`;
    estrella.setAttribute('aria-pressed', String(!!conEstrella));
    estrella.setAttribute('aria-label', t('inicio.favorito', { nombre: board.name }));
    estrella.title = conEstrella ? t('inicio.quitarFavorito') : t('inicio.marcarFavorito');
    soloLectura.hidden = caps.editar;
    botonCompartir.hidden = !caps.ver;
    franjaPlantilla.hidden = !esPlantilla;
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
      if (vistaUI) {
        vaciar(raiz).append(cabecera, contenedorVista);
      } else {
        vaciar(raiz).append(cabecera, lienzo);
        arrastre ??= activarArrastre(lienzo, { store, boardId, puedeEditar: () => caps.editar, alTerminar: () => pintar() });
      }
    }
    caps = capacidades(estado, boardId, usuario);
    fijarCapacidades(caps);
    raiz.classList.toggle('tablero--lector', !caps.editar);
    const fondo = estiloFondo(estado.xBoards?.get(boardId), estado.projects?.get(board.projectId), estado.backgroundImages);
    aplicarFondo(raiz, fondo);
    pintarCabecera(estado, board);
    botonesTablero.pintar();
    if (enfocarTitulo) { titulo.tabIndex = -1; titulo.focus(); }

    indice = indiceTablero(estado);
    const ahora = new Date();
    const listas = listasVisibles(estado, boardId);
    let cumple = null;
    coincidencias = { n: 0, total: 0 };
    for (const l of listas) coincidencias.total += indice.tarjetasPorLista.get(l.id)?.length ?? 0;
    if (hayFiltro(filtro)) {
      const ixFiltro = indiceFiltro(estado);
      // Lo que se está creando se ve igual (si no, la tarjeta nueva desaparecería al escribirla).
      cumple = (card) => esTemporal(card.id) || cumpleFiltro(estado, card, filtro, ahora, usuario.id, ixFiltro);
      for (const l of listas) for (const c of indice.tarjetasPorLista.get(l.id) ?? []) if (cumple(c)) coincidencias.n++;
    } else {
      coincidencias.n = coincidencias.total;
    }
    pintarFiltros();
    if (vistaUI) {
      vistaUI.pintar(estado, { indice, ahora, caps, cumple, filtrando: hayFiltro(filtro) });
      return;
    }
    const comun = { indice, ahora, caps, edades: !!board.displayCardAges, cumple, espejos: espejosPorLista(estado, boardId) };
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
      tablero.then(() => traerReglas(), () => {});
      // El módulo de la vista se pide en paralelo (si falló antes, Reintentar lo vuelve a pedir).
      const modulo = vistaUI ? null : (MODULOS_VISTA[vista.id]?.() ?? null);
      await Promise.all([tablero, esperarBase(), modulo]);
      if (modulo && !control.signal.aborted) crearVista(await modulo);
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
    popFiltros?.refrescar();
    if (recargaPendiente) { recargaPendiente = false; recargar(); } // un resync llegó mientras cargaba
    requestAnimationFrame(() => {
      try {
        performance.measure('tablero:primer-pintado', `tablero:cargar:${boardId}`);
      } catch { /* sin la marca (otra navegación): no se mide */ }
    });
  }

  /** Crea la vista elegida (calendario, tabla, panel o cronograma) con lo que necesita del tablero. */
  function crearVista(modulo) {
    const crear = {
      calendario: () => modulo.crearCalendario({ store, boardId, caps: () => caps, ocultaPorFiltro: ctxLista.ocultaPorFiltro }),
      tabla: () => modulo.crearTabla({ store, usuario, boardIds: () => [boardId], conTablero: false }),
      panel: () => modulo.crearPanel({ store, boardId }),
      cronograma: () => modulo.crearCronograma({ store, boardId, caps: () => caps }),
    };
    vistaUI = crear[vista.id]();
    contenedorVista.append(vistaUI.el);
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
  /** Reglas de automatización (botones del encabezado y del detalle), sólo para quien edita: aparte, sin frenar ni romper la carga. */
  function traerReglas() {
    // Sólo quien edita usa los botones; quien sólo mira ve las reglas en el panel, que las pide al abrirse.
    if (!capacidades(store.estado, boardId, usuario).editar) return;
    cargarReglas(store, boardId, { senal: control.signal }).catch((e) => {
      if (e?.name !== 'AbortError' && !control.signal.aborted) console.warn(e);
    });
  }

  let recargaPendiente = false;
  let recargando = false;
  async function recargar() {
    if (estadoCarga === 'error') { cargar(); return; }
    if (estadoCarga === 'cargando' || recargando) { recargaPendiente = true; return; }
    if (estadoCarga !== 'listo') return;
    recargando = true;
    try {
      await cargarTablero(boardId, store, { senal: control.signal });
      traerReglas();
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

  // La URL cambió sin volver a montar (filtro escrito acá, o atrás/adelante): se lee el filtro de nuevo.
  quitar.push(alCambiarRuta((r) => {
    if (r.nombre === 'tablero' && r.params.id === boardId) aplicarFiltro(filtroDesdeQuery(r.query));
  }));

  // ---------- atajos del tablero ----------
  /** Con una modal abierta encima (Compartir, Mover…) los atajos del tablero no hacen nada. */
  const libre = () => estadoCarga === 'listo' && !document.querySelector('dialog[open]');
  const tarjetasDe = (col) => [...col.querySelectorAll('.lista__tarjetas > .tarjeta-mini[data-card-id]')];
  const columnasEnOrden = () => [...listasEl.querySelectorAll(':scope > .lista[data-list-id]')];
  const miniEnfocada = () => {
    const li = document.activeElement?.closest?.('.tarjeta-mini[data-card-id]');
    return li && lienzo.contains(li) ? li : null;
  };
  function enfocarMini(li) {
    const enlace = li?.querySelector('.tarjeta-mini__enlace');
    if (!enlace) return false;
    enlace.focus();
    enlace.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    return true;
  }

  /** Recorre tarjetas (`paso` ±1 dentro de la lista) o listas (`lado` ±1, a la tarjeta del mismo lugar). */
  function recorrer({ paso = 0, lado = 0 }) {
    const actual = miniEnfocada();
    const cols = columnasEnOrden();
    const desde = (actual ?? document.activeElement)?.closest?.('.lista[data-list-id]');
    const colActual = desde && lienzo.contains(desde) ? desde : null;
    if (!colActual) {
      // Nada enfocado en el tablero: la primera tarjeta que se vea.
      for (const col of cols) if (enfocarMini(tarjetasDe(col)[0])) return;
      return;
    }
    if (paso) {
      const minis = tarjetasDe(colActual);
      const i = actual ? minis.indexOf(actual) : -1;
      enfocarMini(minis[Math.max(0, Math.min(minis.length - 1, i + paso))]);
      return;
    }
    const destino = cols[cols.indexOf(colActual) + lado];
    if (!destino) return;
    const i = actual ? tarjetasDe(colActual).indexOf(actual) : 0;
    const minis = tarjetasDe(destino);
    if (!enfocarMini(minis[Math.min(i, minis.length - 1)])) {
      const otro = destino.querySelector('.lista__nombre, .lista__agregar');
      otro?.focus();
      otro?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  }

  /** `n`: abre "Agregar tarjeta" en la lista enfocada (o en la primera). */
  function nuevaTarjeta() {
    const desde = document.activeElement?.closest?.('.lista[data-list-id]');
    const col = (desde && lienzo.contains(desde) ? desde : null)
      ?? columnasEnOrden().find((c) => !c.classList.contains('lista--pendiente'));
    if (col) columnas.get(col)?.abrirComposer();
  }

  /** `e`: cambiar el nombre de la tarjeta enfocada (diálogo chico; Enter guarda). */
  function editarTitulo() {
    const li = miniEnfocada();
    const card = li && store.estado.cards.get(li.dataset.cardId);
    if (!card || esTemporal(card.id)) return;
    const campo = h('textarea', { id: `renombrar-${card.id}`, value: card.name ?? '', maxLength: 1024, rows: 3, required: true });
    let modal = null;
    let guardada = false;
    const guardar = async () => {
      const name = campo.value.replace(/\s+/g, ' ').trim();
      if (!name) { campo.focus(); return; }
      guardada = true;
      modal.cerrar();
      if (name === card.name) return;
      try {
        const r = await store.optimista('cards', card.id, { name }, pedir('PATCH', `/api/cards/${enc(card.id)}`, { name }));
        if (r?.item) store.upsert('cards', { ...store.estado.cards.get(card.id), ...r.item });
      } catch (e) {
        console.error(e);
        avisar(mensajeError(e), { tipo: 'error' });
      }
    };
    campo.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); guardar(); } });
    const form = h('form', { class: 'formulario', onSubmit: (e) => { e.preventDefault(); guardar(); } },
      h('div', { class: 'campo' }, h('label', { htmlFor: campo.id }, t('filtros.nombreTarjeta')), campo),
      h('div', { class: 'modal__acciones' },
        h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
        h('button', { type: 'submit', class: 'boton boton--primario' }, t('accion.guardar'))));
    modal = abrirModal({
      titulo: t('filtros.renombrarTarjeta'), contenido: form, enfocar: campo,
      // La mini se rearma con el nombre nuevo: el foco vuelve a la nueva (la vieja ya no está).
      alCerrar: () => {
        if (!guardada) return;
        requestAnimationFrame(() => {
          if (!lienzo.contains(document.activeElement)) {
            lienzo.querySelector(`.tarjeta-mini[data-card-id="${CSS.escape(card.id)}"] .tarjeta-mini__enlace`)?.focus();
          }
        });
      },
    });
    campo.select();
  }

  /** `q`: sólo mis tarjetas (otra vez: lo saca). */
  function soloMias() {
    const mias = filtro.miembros.length === 1 && filtro.miembros[0] === 'yo';
    cambiarFiltro({ ...filtro, miembros: mias ? [] : ['yo'] });
  }

  // ←/→ entre listas y ↑/↓ entre tarjetas, con el foco en una tarjeta o en una lista (Alt+flecha mueve: arrastre.js).
  function flechas(e) {
    if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.defaultPrevented) return;
    const mov = { ArrowDown: { paso: 1 }, ArrowUp: { paso: -1 }, ArrowRight: { lado: 1 }, ArrowLeft: { lado: -1 } }[e.key];
    if (!mov || e.target.closest?.('input, textarea, select, [contenteditable]')) return;
    if (!e.target.closest?.('.tarjeta-mini, .lista__cabecera, .lista__pie')) return;
    e.preventDefault();
    recorrer(mov);
  }
  lienzo.addEventListener('keydown', flechas);
  quitar.push(() => lienzo.removeEventListener('keydown', flechas));

  const atajo = (tecla, accion, clave, escribe = false) => quitar.push(registrarAtajo(tecla, () => { if (libre()) accion(); },
    { ambito: 'tablero', descripcion: t(clave), escribe }));
  atajo('f', () => verFiltros(), 'atajos.filtros');
  atajo('q', () => soloMias(), 'atajos.soloMias');
  atajo('x', () => { if (hayFiltro(filtro)) cambiarFiltro(filtroVacio()); }, 'atajos.limpiar');
  if (vista.id === 'kanban') {
    atajo('n', () => nuevaTarjeta(), 'atajos.nueva', true);
    atajo('e', () => editarTitulo(), 'atajos.editarTitulo', true);
    atajo('j', () => recorrer({ paso: 1 }), 'atajos.siguiente');
    atajo('k', () => recorrer({ paso: -1 }), 'atajos.anterior');
  }

  cargar();

  return () => {
    control.abort();
    popFiltros?.cerrar();
    cerrarMenuTablero();
    cerrarArchivo();
    arrastre?.destruir();
    vistaUI?.destruir();
    for (const fn of quitar) fn();
  };
}
