// Arranque de la SPA: lee el JSON de #arranque, configura API, idioma, tema y atajos, monta el marco y enruta.
//
// Pantallas: PANTALLAS[nombre de ruta] = () => import('./pantallas/<archivo>.js'). El módulo exporta
// `montar(contenedor, ruta, contexto)` y puede devolver una función para desmontarse (quitar suscripciones y atajos).
// contexto = {store, sesion, cargarBase, carga(): 'cargando'|'listo'|'error', alCambiarCarga(fn) → quitar,
//   cursorListo(): Promise (el cursor de /changes ya está: recién ahí el GET completo), alResync(fn) → quitar
//   (se perdieron cambios: recargar), alCambios(fn) → quitar (cada lote aplicado, con lo quitado)}
// (la pantalla no importa main.js: así sus funciones puras se prueban en node).
// Las que todavía no existen muestran una pantalla provisoria con el título.
// /cards/:id no es una pantalla: el detalle (pantallas/tarjeta/detalle.js) se abre como modal sobre el tablero de
// la tarjeta (se monta de fondo si no es el que ya está).
import { configurarApi, pedir } from './nucleo/api.js';
import { configurarDom, h, vaciar } from './nucleo/dom.js';
import { iniciarIdioma, t } from './nucleo/i18n.js';
import { aplicarTema } from './nucleo/tema.js';
import { crearStore } from './nucleo/store.js';
import { alCambiarRuta, navegar, resolverRuta } from './nucleo/rutas.js';
import { iniciarAtajos, activarAmbito, fijarCapacidades } from './nucleo/atajos.js';
import { iniciarRecientes, vistaRecordada } from './nucleo/recientes.js';
import { avisar } from './nucleo/avisos.js';
import { montarShell } from './pantallas/shell.js';
import { montarCampana, cargarNotificaciones } from './pantallas/notificaciones.js';
import { aplicarFondosTableros } from './pantallas/tablero/fondos.js';
import { iniciarSondeo } from './nucleo/cambios.js';
import { aplicarBase, vigilarCarpetas } from './nucleo/base.js';
import { borrarBorradoresDe } from './nucleo/borradores.js';
import { CLAVES_FILTRO } from './nucleo/filtros.js';
import { registrarServiceWorker, hayVersionNueva, avisarFallaDeCarga } from './pwa/registro.js';
import { soportaPush, antesDeSalir } from './pwa/push.js';

const PANTALLAS = {
  inicio: () => import('./pantallas/inicio.js'),
  espacio: () => import('./pantallas/espacio.js'),
  misTarjetas: () => import('./pantallas/mis_tarjetas.js'),
  buscar: () => import('./pantallas/buscar.js'),
  notificaciones: () => import('./pantallas/notificaciones.js'),
  perfil: () => import('./pantallas/perfil.js'),
  admin: () => import('./pantallas/admin.js'),
  tablero: () => import('./pantallas/tablero/tablero.js'),
};

function leerArranque() {
  try {
    return JSON.parse(document.getElementById('arranque')?.textContent ?? '');
  } catch {
    return null;
  }
}

const arranque = leerArranque();

/** El store global (Maps por tipo, como el `included` de Planka). */
export const store = crearStore();

/** Datos de la sesión: el usuario (se actualiza en el lugar), el token CSRF y la versión de los assets. */
export const sesion = {
  usuario: arranque?.usuario ?? null,
  csrf: arranque?.csrf ?? '',
  version: arranque?.version ?? null,
  vapidPublica: arranque?.vapidPublica ?? null,
  maxSubida: Number(arranque?.maxSubida) || 0, // bytes: el límite efectivo de subida del servidor
};

let shell = null;
let desmontarCampana = null;
let desmontarPantalla = null;
let turno = 0; // descarta pantallas que terminan de cargar después de otra navegación
let primeraRuta = true;
let rutaMontada = null; // la pantalla montada (para /cards/:id, el tablero de la tarjeta)
let rutaAnterior = null; // la ruta que se mostró antes (para saber si se llegó a una tarjeta desde su tablero)
let detalleTarjeta = null; // pantallas/tarjeta/detalle.js, cargado la primera vez que se abre una tarjeta
let estadoCarga = 'cargando';
const oyentesCarga = new Set();
// Refresco en vivo (ruling P4): un solo sondeo; el del tablero abierto o el general. `claveSondeo` = su board o ''.
let sondeo = null;
let claveSondeo = null;
const oyentesResync = new Set();
const oyentesCambios = new Set();

function avisarA(oyentes, ...args) {
  for (const fn of [...oyentes]) {
    try { fn(...args); } catch (e) { console.error(e); }
  }
}

/** Arranca el sondeo que corresponde a la ruta (si ya corre el mismo feed, lo deja). */
function sondearPara(ruta) {
  const clave = ruta.nombre === 'tablero' ? String(ruta.params.id) : '';
  if (sondeo && clave === claveSondeo) return;
  sondeo?.();
  claveSondeo = clave;
  sondeo = iniciarSondeo({
    boardId: clave || null,
    store,
    pedir,
    alReset: () => {
      // Fuera de un tablero lo que se ve sale de cargarBase; el tablero (y lo que se sume) se recarga solo.
      if (!clave) cargarBase({ silenciosa: true });
      avisarA(oyentesResync);
    },
    alAplicar: (res) => avisarA(oyentesCambios, res),
  });
  // Feed general: lo de los proyectos no se sondeó mientras se miraba un tablero (o es el arranque): se recarga
  // después del cursor, así no se pierde nada en el medio.
  if (!clave) sondeo.listo.then(() => cargarBase({ silenciosa: true }));
  // Las notificaciones llegan por este feed (ruling P4): al tener su cursor se recargan las sin leer, así lo que
  // pasó entre un feed y el otro no se pierde. Después las mantienen los eventos notification*.
  sondeo.listo.then(() => cargarNotificaciones(contexto)).catch((e) => console.warn('notificaciones:', e));
}

function fijarCarga(estado) {
  estadoCarga = estado;
  shell?.fijarCarga(estado, cargarBase);
  for (const fn of [...oyentesCarga]) {
    try { fn(estado); } catch (e) { console.error(e); }
  }
}

/** Lo que recibe cada pantalla al montarse. */
const contexto = {
  store,
  sesion,
  cargarBase: () => cargarBase(),
  carga: () => estadoCarga,
  alCambiarCarga(fn) {
    oyentesCarga.add(fn);
    return () => { oyentesCarga.delete(fn); };
  },
  cursorListo: () => sondeo?.listo ?? Promise.resolve(),
  alResync(fn) {
    oyentesResync.add(fn);
    return () => { oyentesResync.delete(fn); };
  },
  alCambios(fn) {
    oyentesCambios.add(fn);
    return () => { oyentesCambios.delete(fn); };
  },
};

/** Botón crear (+) de la barra: tablero (cualquiera; el diálogo ofrece los espacios que administra) y espacio. */
function registrarCreadores() {
  const crear = (fn) => async () => {
    try {
      fn(await import('./pantallas/espacio.js'));
    } catch (e) {
      avisarFallaDeCarga(e);
    }
  };
  shell.alCrear('tablero', crear((m) => m.abrirCrearTablero(contexto)));
  // POST /api/projects: sólo admin o projectOwner (al resto el servidor le da 404).
  if (['admin', 'projectOwner'].includes(sesion.usuario.role)) {
    shell.alCrear('espacio', crear((m) => m.abrirCrearEspacio(contexto)));
  }
}

let vigiaCarpetas = null; // vigilarCarpetas (nucleo/base.js), una sola vez por pestaña
let basePedida = null; // la carga en curso: dos pedidos juntos (arranque + cursor) comparten la misma

/**
 * Proyectos, tableros y estrellas para el lateral (y para que permisos.js conozca a los managers).
 * `silenciosa`: si ya estaba cargada, no vuelve a mostrar "cargando" (recarga por /changes).
 */
export function cargarBase({ silenciosa = false } = {}) {
  if (basePedida) return basePedida;
  basePedida = traerBase(silenciosa).finally(() => { basePedida = null; });
  return basePedida;
}

async function traerBase(silenciosa) {
  if (!silenciosa || estadoCarga !== 'listo') fijarCarga('cargando');
  try {
    const [proyectos, fondos, estrellas, carpetas] = await Promise.all([
      pedir('GET', '/api/projects'),
      // Fondo propio de cada tablero (muestras del lateral y mosaicos); si falla, se ven los del espacio.
      pedir('GET', '/api/x/boards').catch((e) => { console.warn('fondos:', e); return null; }),
      // Las estrellas son un extra: si fallan, el lateral se muestra igual sin favoritos.
      pedir('GET', '/api/x/stars').catch((e) => { console.warn('estrellas:', e); return null; }),
      // Carpetas del lateral: si fallan, los espacios se ven sueltos.
      pedir('GET', '/api/x/folders').catch((e) => { console.warn('carpetas:', e); return null; }),
    ]);
    // Lo que ya no viene (tablero borrado, acceso o rol de manager perdidos, estrella quitada en otra pestaña) se
    // quita en el mismo lote: el lateral, Inicio y los permisos nunca ven la mezcla.
    store.lote(() => {
      aplicarBase(store, { proyectos, fondos, estrellas, carpetas }, sesion.usuario.id);
      aplicarFondosTableros(store, fondos);
    });
    fijarCarga('listo');
    // Desde la primera carga: un proyecto que aparece después (me sumaron a un tablero) puede estar en una carpeta.
    vigiaCarpetas ??= vigilarCarpetas({ store, pedir });
  } catch (e) {
    console.error(e);
    // Una recarga silenciosa que falla deja lo que ya se veía.
    if (!silenciosa || estadoCarga !== 'listo') fijarCarga('error');
  }
}

function tituloProvisorio(ruta) {
  const e = store.estado;
  switch (ruta.nombre) {
    case 'inicio': return t('shell.saludo', { nombre: (sesion.usuario.name ?? '').split(' ')[0] || sesion.usuario.username || '' });
    case 'espacio': return e.projects.get(ruta.params.id)?.name ?? t('pantalla.espacio');
    case 'tablero': return e.boards.get(ruta.params.id)?.name ?? t('pantalla.tablero');
    case 'noEncontrada': return t('pantalla.noEncontrada');
    default: return t(`pantalla.${ruta.nombre}`);
  }
}

/** Pantalla provisoria: título (se actualiza cuando llegan los datos) y una línea de texto. */
function montarProvisoria(contenedor, ruta) {
  const titulo = h('h1', { class: 'pagina__titulo' }, tituloProvisorio(ruta));
  const texto = ruta.nombre === 'inicio' ? t('shell.inicioTexto') : ruta.nombre === 'noEncontrada' ? '' : t('shell.enCamino');
  contenedor.append(h('div', { class: 'pagina' }, titulo, texto ? h('p', { class: 'pagina__texto' }, texto) : null));
  return store.suscribir(() => { titulo.textContent = tituloProvisorio(ruta); });
}

/**
 * Misma pantalla de fondo (mismo nombre, id y query): al abrir o cerrar una tarjeta no se vuelve a montar. En un
 * tablero los filtros (Task 15) no cuentan: el tablero los lee de la URL sin volver a montarse.
 */
function mismaPantalla(a, b) {
  const sinFiltro = (r) => Object.entries(r.query).filter(([k]) => r.nombre !== 'tablero' || !CLAVES_FILTRO.includes(k));
  return !!a && !!b && a.nombre === b.nombre && a.params.id === b.params.id
    && new URLSearchParams(sinFiltro(a)).toString() === new URLSearchParams(sinFiltro(b)).toString();
}

/**
 * /cards/:id: la pantalla de fondo es el tablero de la tarjeta (con la vista que ya estaba, si es el mismo).
 * Devuelve la ruta de fondo, o null si otra navegación ganó mientras se buscaba la tarjeta.
 */
async function fondoDeTarjeta(ruta, mio) {
  let boardId = null;
  try {
    detalleTarjeta ??= await import('./pantallas/tarjeta/detalle.js');
  } catch (e) {
    if (mio === turno) avisarFallaDeCarga(e);
    return mio === turno ? { nombre: 'noEncontrada', params: {}, query: {} } : null;
  }
  try {
    boardId = await detalleTarjeta.tableroDeTarjeta(ruta.params.id, store);
  } catch (e) {
    console.error(e);
    if (mio === turno) avisar(t('error.generico'), { tipo: 'error' });
  }
  if (mio !== turno) return null;
  if (!boardId) {
    avisar(t('detalle.noEncontrada'), { tipo: 'error' });
    return { nombre: 'noEncontrada', params: {}, query: {} };
  }
  const query = rutaMontada?.nombre === 'tablero' && rutaMontada.params.id === boardId ? rutaMontada.query : {};
  return { nombre: 'tablero', params: { id: boardId }, query };
}

/**
 * Un tablero sin `?vista=` se abre en la última vista elegida en él (Task 21). Si la ruta es la de la URL, la URL
 * también la lleva (reemplazando: atrás no vuelve a la versión sin vista).
 */
function conVistaRecordada(fondo, esLaUrl) {
  if (fondo.nombre !== 'tablero' || fondo.query.vista) return fondo;
  const vista = vistaRecordada(fondo.params.id);
  if (!vista || vista === 'kanban') return fondo;
  if (esLaUrl) {
    const p = new URLSearchParams(location.search);
    p.set('vista', vista);
    history.replaceState(history.state, '', `${location.pathname}?${p.toString().replace(/%2C/gi, ',')}`);
  }
  return { ...fondo, query: { ...fondo.query, vista } };
}

async function mostrar(ruta) {
  const mio = ++turno;
  const anterior = rutaAnterior;
  let fondo = ruta;
  if (ruta.nombre === 'tarjeta') {
    rutaAnterior = ruta;
    fondo = await fondoDeTarjeta(ruta, mio);
    if (!fondo) return;
    fondo = conVistaRecordada(fondo, false);
  } else {
    ruta = conVistaRecordada(ruta, true);
    fondo = ruta;
    rutaAnterior = ruta;
  }
  const conTarjeta = ruta.nombre === 'tarjeta' && fondo.nombre === 'tablero';
  // Abrir o cerrar una tarjeta sobre el mismo tablero, o cambiar sus filtros, no lo vuelve a montar (quedan el
  // scroll y el foco).
  if ((conTarjeta || anterior?.nombre === 'tarjeta' || ruta.nombre === 'tablero') && mismaPantalla(fondo, rutaMontada)) {
    if (!conTarjeta) rutaMontada = fondo;
    mostrarDetalle(ruta, fondo, anterior);
    return;
  }
  detalleTarjeta?.mostrarTarjeta(null);
  await montarPantalla(fondo, mio);
  if (mio === turno) mostrarDetalle(ruta, fondo, anterior);
}

/** Abre (o cierra, si la ruta no es de tarjeta) el detalle sobre el tablero de fondo. */
function mostrarDetalle(ruta, fondo, anterior) {
  if (ruta.nombre !== 'tarjeta' || fondo.nombre !== 'tablero') {
    detalleTarjeta?.mostrarTarjeta(null);
    return;
  }
  detalleTarjeta.mostrarTarjeta(ruta.params.id, contexto, {
    // Se llegó desde ese mismo tablero: cerrar = atrás. Si se entró directo, cerrar reemplaza la URL.
    volverAtras: anterior?.nombre === 'tablero' && anterior.params.id === fondo.params.id,
    reemplazar: anterior === null,
    consulta: new URLSearchParams(fondo.query).toString(), // al cerrar se vuelve al tablero con sus filtros
  });
}

async function montarPantalla(ruta, mio) {
  rutaMontada = ruta;
  try { desmontarPantalla?.(); } catch (e) { console.error(e); }
  desmontarPantalla = null;
  activarAmbito('global');
  fijarCapacidades(null);
  sondearPara(ruta);
  shell.marcarRuta(ruta);
  const contenedor = vaciar(shell.contenido);
  contenedor.dataset.pantalla = ruta.nombre;
  let montar = montarProvisoria;
  const cargador = PANTALLAS[ruta.nombre];
  if (cargador) {
    try {
      montar = (await cargador()).montar;
    } catch (e) {
      avisarFallaDeCarga(e);
    }
    if (mio !== turno) return;
  }
  try {
    desmontarPantalla = montar(contenedor, ruta, contexto) ?? null;
  } catch (e) {
    console.error(e);
    avisar(t('error.generico'), { tipo: 'error' });
  }
  const titulo = contenedor.querySelector('h1');
  document.title = titulo ? `${titulo.textContent} · ${t('app.nombre')}` : t('app.nombre');
  // Al navegar (no al cargar) el foco va al contenido nuevo, para teclado y lectores de pantalla.
  if (titulo && !titulo.hasAttribute('tabindex')) titulo.tabIndex = -1;
  if (!primeraRuta) (titulo ?? contenedor).focus();
  primeraRuta = false;
}

/** Enlaces internos (<a href="/...">) sin recargar la página. */
function interceptarEnlaces(e) {
  if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
  const a = e.target.closest?.('a[href]');
  if (!a || a.target || a.hasAttribute('download')) return;
  const url = new URL(a.href, location.href);
  if (url.origin !== location.origin) return;
  if (url.pathname === location.pathname && url.hash) return; // anclas dentro de la página
  if (resolverRuta(url.pathname).nombre === 'noEncontrada') return;
  e.preventDefault();
  navegar(url.pathname + url.search);
}

function rutaActual() {
  return resolverRuta(location.pathname + location.search);
}

/** Arma (o rearma, al cambiar el idioma) el marco y la pantalla actual. */
function montarTodo() {
  shell?.destruir();
  turno++;
  detalleTarjeta?.mostrarTarjeta(null); // con el idioma nuevo se vuelve a abrir (mostrar)
  rutaMontada = null;
  rutaAnterior = null;
  try { desmontarPantalla?.(); } catch (e) { console.error(e); }
  desmontarPantalla = null;
  shell = montarShell(document.getElementById('app'), {
    store,
    usuario: sesion.usuario,
    csrf: sesion.csrf,
    version: sesion.version,
    alCambiarIdioma: montarTodo,
  });
  shell.fijarCarga(estadoCarga, cargarBase);
  registrarCreadores();
  try { desmontarCampana?.(); } catch (e) { console.error(e); }
  desmontarCampana = montarCampana(shell, contexto);
  primeraRuta = true;
  mostrar(rutaActual());
}

function iniciar() {
  const raiz = document.getElementById('app');
  if (!arranque?.usuario || !raiz) {
    raiz?.append(h('p', { class: 'pagina' }, 'Tareas IntelliHelp: no se pudo arrancar la aplicación. Recargá la página.'));
    return;
  }
  configurarApi({
    csrf: sesion.csrf,
    // Hubo un deploy: el SW nuevo se instala y se ofrece recargar (registro.js).
    version: sesion.version,
    alVersionNueva: hayVersionNueva,
    alNoAutorizado: () => {
      avisar(t('error.sesionVencida'), { tipo: 'error', ms: 0 });
      setTimeout(() => location.reload(), 1500);
    },
  });
  configurarDom({ version: sesion.version });
  iniciarIdioma(arranque.idioma);
  aplicarTema(arranque.tema);
  iniciarRecientes(sesion.usuario.id);
  iniciarAtajos();
  store.upsert('users', sesion.usuario);
  document.addEventListener('click', interceptarEnlaces);
  // Salir a propósito (el formulario de /logout) borra los borradores de este usuario; si la sesión vence, quedan.
  // Si este navegador tiene push (permiso dado), primero se desuscribe (pwa/push.js) y después se manda el formulario.
  document.addEventListener('submit', (e) => {
    if (!e.target?.matches?.('form[action="/logout"]')) return;
    borrarBorradoresDe(sesion.usuario.id);
    if (soportaPush() && Notification.permission === 'granted') {
      e.preventDefault();
      antesDeSalir(e.target);
    }
  });
  montarTodo();
  alCambiarRuta(mostrar);
  // Fuera de un tablero la base se carga al tener el cursor de /changes (sondearPara); en un tablero, ya. Una tarjeta
  // (/cards/:id) va sobre su tablero, que se sabe recién después de pedirla: la base también se carga ya.
  if (claveSondeo || rutaActual().nombre === 'tarjeta') cargarBase();
  // PWA: service worker de la versión de estos assets (caché del shell, página sin conexión, aviso de versión nueva).
  registrarServiceWorker(sesion.version);
}

iniciar();
