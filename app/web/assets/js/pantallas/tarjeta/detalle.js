// Detalle de tarjeta (/cards/:id): una modal grande (<dialog>, 768 px; pantalla completa en angosto) sobre el
// tablero de la tarjeta. main.js resuelve la ruta: con tableroDeTarjeta() sabe qué tablero montar de fondo (si no
// es el que ya está) y después llama a mostrarTarjeta(). Cerrar vuelve a /boards/:boardId (history.back si se llegó
// desde ese tablero; si no, reemplaza la URL).
//
// Columna principal: portada, título editable, ubicación, fichas (miembros, etiquetas, fechas, seguir), descripción
// y el lugar para checklists, adjuntos y actividad (Tasks 10 y 11: `secciones`). Columna de acciones de 180 px.
// Quien lee ve todo en solo lectura (puede seguir la tarjeta y copiar el enlace).
//
// Refresco en vivo: se suscribe a contexto.alCambios; si su tarjeta se borró o se fue a otro tablero, avisa y cierra.
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { navegar } from '../../nucleo/rutas.js';
import { capacidades } from '../../nucleo/permisos.js';
import { ETIQUETAS } from '../../nucleo/colores.js';
import { purgarBorradores } from '../../nucleo/borradores.js';
import { activarAmbito, ambitoActual, registrarAtajo } from '../../nucleo/atajos.js';
import { abrirModal } from '../../componentes/modal.js';
import { abrirPopover } from '../../componentes/popover.js';
import { COLORES_GRILLA, nombreColor } from '../../componentes/selector_etiquetas.js';
import { editarEnLugar, mensajeError } from '../tablero/lista.js';
import { escrituraTarjeta } from './contexto.js';
import { crearMiembros, abrirMiembros, alternarMiembro, esMiembro } from './miembros.js';
import { crearEtiquetas, abrirEtiquetas } from './etiquetas.js';
import { crearFechas, abrirFechas } from './fechas.js';
import { crearDescripcion } from './descripcion.js';
import { crearChecklists, abrirNuevaChecklist } from './checklists.js';
import { crearCampos, abrirNuevoGrupo } from './campos.js';
import { crearAdjuntos } from './adjuntos.js';
import { crearComentarios } from './comentarios.js';
import { abrirDestino, agregarCronometro, archivarOMostrar, crearCronometro, estaEnSistema, mandarASistema } from './acciones.js';
import { crearVotos } from './votos.js';
import { urlSegura } from '../../nucleo/dom.js';
import { crearBotonesTarjeta } from '../automatizacion/botones.js';

const enc = encodeURIComponent;
const NADA = { ver: false, editar: false, comentar: false, administrar: false };

let abierta = null; // el detalle abierto: {cardId, boardId, cerrar(opciones)}
let traidaRecien = null; // tarjeta que tableroDeTarjeta acaba de pedir (para no pedirla dos veces)

/** Abre la tarjeta (cambia la URL a /cards/:id; main.js la muestra sobre su tablero). */
export function abrirTarjeta(cardId) {
  navegar(`/cards/${enc(cardId)}`);
}

/** Cierra el detalle abierto (y vuelve a la URL del tablero). */
export function cerrarTarjeta() {
  abierta?.cerrar();
}

/** Id de la tarjeta abierta, o null. */
export function tarjetaAbierta() {
  return abierta?.cardId ?? null;
}

/**
 * El tablero de la tarjeta: del store, o GET /api/cards/:id (la deja en el store). null si no existe o no se ve
 * (404/403); otros errores se propagan.
 */
export async function tableroDeTarjeta(cardId, store) {
  const id = String(cardId);
  const enStore = store.estado.cards.get(id);
  if (enStore?.boardId) return String(enStore.boardId);
  try {
    const r = await pedir('GET', `/api/cards/${enc(id)}`);
    store.aplicar(r, 'cards');
    traidaRecien = id;
    return r?.item?.boardId != null ? String(r.item.boardId) : null;
  } catch (e) {
    if (e?.status === 404 || e?.status === 403) return null;
    throw e;
  }
}

/**
 * Muestra la tarjeta `cardId` (o cierra el detalle si es null, sin tocar la URL: ya la cambió quien navegó).
 * `volverAtras`: se llegó desde el tablero (history.back lo vuelve a mostrar). `reemplazar`: al cerrar, reemplazar
 * la URL en vez de sumar una entrada (se entró directo a /cards/:id).
 */
export function mostrarTarjeta(cardId, contexto = null, { volverAtras = false, reemplazar = false, consulta = '' } = {}) {
  if (cardId == null) {
    abierta?.cerrar({ navegar: false });
    return;
  }
  const id = String(cardId);
  if (abierta?.cardId === id) {
    abierta.opciones = { volverAtras, reemplazar, consulta };
    return;
  }
  abierta?.cerrar({ navegar: false });
  abierta = abrir(id, contexto, { volverAtras, reemplazar, consulta });
}

/** Portada: la miniatura del adjunto elegido o el color de xCard.coverColor; null si no hay. Pura. */
export function portadaDe(estado, card) {
  if (card.coverAttachmentId != null) {
    const a = estado.attachments?.get(String(card.coverAttachmentId));
    const url = a?.data?.thumbnailUrls?.outside720 ?? a?.data?.thumbnailUrls?.outside360 ?? null;
    if (url && urlSegura(url, 'src')) return { tipo: 'imagen', url };
  }
  const color = estado.xCards?.get(card.id)?.coverColor;
  if (color && Object.hasOwn(ETIQUETAS, color)) return { tipo: 'color', color };
  return null;
}

function abrir(cardId, { store, sesion, alCambios }, opciones) {
  const usuario = sesion.usuario;
  const quitar = [];
  let caps = { ...NADA };
  let cerrando = false;
  let cerradoPorQuitada = false;
  let editandoNombre = false;
  const tituloAnterior = document.title;
  const ambitoAnterior = ambitoActual();
  purgarBorradores();

  const ctx = {
    store,
    usuario,
    cardId,
    maxSubida: sesion.maxSubida ?? 0,
    card: () => store.estado.cards.get(cardId),
    boardId: () => store.estado.cards.get(cardId)?.boardId ?? null,
    caps: () => caps,
    cerrar: () => instancia.cerrar(),
    error: (e) => avisar(mensajeError(e), { tipo: 'error' }),
    // PATCH /api/cards/:id y /api/x/cards/:id optimistas (contexto.js); si fallan, avisan y tiran el error.
    ...escrituraTarjeta({ store, cardId, error: (e) => ctx.error(e) }),
  };

  // ---------- cabecera: portada, título, ubicación ----------
  const portada = h('div', { class: 'detalle__portada', hidden: true });
  const titulo = h('span', { class: 'detalle__titulo' });
  const ubicacion = h('p', { class: 'detalle__ubicacion' });
  const estadoLista = h('p', { class: 'detalle__aviso-lista', role: 'status', hidden: true });

  // ---------- fichas ----------
  const miembros = crearMiembros(ctx);
  const etiquetas = crearEtiquetas(ctx);
  const fechas = crearFechas(ctx);
  const seguir = h('button', { type: 'button', role: 'switch', class: 'ficha-seguir', 'aria-checked': 'false',
    onClick: () => alternarSeguir() });
  const fichaSeguir = h('div', { class: 'ficha', role: 'group', 'aria-label': t('detalle.notificaciones') },
    h('h3', { class: 'ficha__titulo' }, t('detalle.notificaciones')), h('div', { class: 'ficha__fila' }, seguir));
  const cronometro = crearCronometro(ctx);
  const votos = crearVotos(ctx); // Task 27: sólo con la votación del tablero activada
  const fichas = h('div', { class: 'detalle__fichas' }, miembros.el, etiquetas.el, fechas.el, cronometro.el, votos.el, fichaSeguir);
  const descripcion = crearDescripcion(ctx);
  // Las Tasks 10 y 11 (checklists, campos, adjuntos, actividad) agregan sus secciones acá.
  const secciones = h('div', { class: 'detalle__secciones' });
  const campos = crearCampos(ctx);
  const checklists = crearChecklists(ctx);
  const adjuntos = crearAdjuntos(ctx);
  const comentarios = crearComentarios(ctx);
  secciones.append(campos.el, checklists.el, adjuntos.el, comentarios.el);

  // ---------- columna de acciones ----------
  const boton = (texto, ic, accion, extra = {}) => h('button', { type: 'button', class: 'detalle__accion', onClick: accion, ...extra },
    icono(ic), h('span', {}, texto));
  const accMiembros = boton(t('detalle.miembros'), 'users', () => abrirMiembros(accMiembros, ctx), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false', 'aria-keyshortcuts': 'm' });
  const accEtiquetas = boton(t('detalle.etiquetas'), 'tag', () => abrirEtiquetas(accEtiquetas, ctx), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false', 'aria-keyshortcuts': 'l' });
  const accFechas = boton(t('detalle.fechas'), 'calendar', () => abrirFechas(accFechas, ctx), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false', 'aria-keyshortcuts': 'd' });
  const accPortada = boton(t('detalle.portada'), 'palette', () => elegirPortada(), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false' });
  const accChecklist = boton(t('checklist.boton'), 'list-checks', () => abrirNuevaChecklist(accChecklist, ctx, (id) => checklists.agregarItem(id)), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false' });
  const accCampos = boton(t('campos.boton'), 'sliders-horizontal', () => abrirNuevoGrupo(accCampos, ctx), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false' });
  const accAdjunto = boton(t('adjuntos.boton'), 'paperclip', () => adjuntos.agregar(accAdjunto), { 'aria-haspopup': 'dialog', 'aria-expanded': 'false' });
  const accCronometro = boton(t('acciones.cronometro'), 'timer', () => agregarCronometro(ctx), { 'data-accion': 'cronometro' });
  const accUnirme = boton(t('detalle.unirme'), 'user', () => unirme());
  const accMover = boton(t('acciones.mover'), 'move', () => abrirDestino('mover', ctx), { 'aria-haspopup': 'dialog' });
  const accCopiar = boton(t('acciones.copiar'), 'copy', () => abrirDestino('copiar', ctx), { 'aria-haspopup': 'dialog' });
  const accEspejo = boton(t('espejos.crear'), 'link', () => abrirDestino('espejo', ctx), { 'aria-haspopup': 'dialog' });
  const accArchivar = boton(t('acciones.archivar'), 'archive', () => archivarOMostrar(store, cardId), { 'aria-keyshortcuts': 'c' });
  const accPapelera = boton(t('acciones.papelera'), 'trash-2', () => mandarASistema(store, cardId, 'trash'));
  const accEnlace = boton(t('detalle.copiarEnlace'), 'link', () => copiarEnlace());
  // Tarjeta plantilla (Task 23): se ve con insignia y aparece en "Desde plantilla" al agregar una tarjeta.
  const accPlantilla = boton(t('plantillas.tarjetaConvertir'), 'bookmark', () => {
    const es = !!store.estado.xCards?.get(cardId)?.isTemplate;
    ctx.actualizarX({ isTemplate: !es }).catch(() => {});
  });
  const grupoAgregar = h('div', { class: 'detalle__grupo' },
    h('h3', { class: 'detalle__grupo-titulo' }, t('detalle.agregar')), accMiembros, accEtiquetas, accFechas, accChecklist, accCampos, accAdjunto, accCronometro, accPortada);
  // Botones de tarjeta de la automatización (Task 25).
  const botonesRegla = crearBotonesTarjeta(ctx);
  const lateral = h('aside', { class: 'detalle__lateral', 'aria-label': t('detalle.acciones') },
    grupoAgregar,
    botonesRegla.el,
    h('div', { class: 'detalle__grupo' }, h('h3', { class: 'detalle__grupo-titulo' }, t('detalle.acciones')), accUnirme, accMover, accCopiar, accEspejo, accPlantilla, accArchivar, accPapelera, accEnlace));

  const principal = h('div', { class: 'detalle__principal' }, ubicacion, estadoLista, fichas, descripcion.el, secciones);
  const raiz = h('div', { class: 'detalle', 'data-card-id': cardId }, h('div', { class: 'detalle__columnas' }, principal, lateral));

  // Se pinta antes de abrir: así el foco inicial cae en el título (si se puede editar) y no en la X.
  pintar();
  const modal = abrirModal({
    titulo,
    contenido: raiz,
    ancho: 'tarjeta',
    enfocar: caps.editar ? titulo.querySelector('button') : null,
    alCerrar: () => alCerrarModal(),
    // La tarjeta se movió (su mini se repintó) o se fue del tablero (archivada, papelera): el foco va a su mini si
    // sigue, o al título del tablero, en vez de perderse en <body>.
    respaldoFoco: () => document.querySelector(`.tarjeta-mini[data-card-id="${CSS.escape(String(cardId))}"] .tarjeta-mini__enlace`)
      ?? document.querySelector('.tablero__titulo'),
  });
  modal.dialogo.prepend(portada);
  modal.dialogo.classList.add('modal--tarjeta');
  activarAmbito('tarjeta');
  quitar.push(adjuntos.escuchar(modal.dialogo));

  // ---------- título ----------
  function pintarTitulo(card) {
    if (editandoNombre) return;
    const conFoco = titulo.contains(document.activeElement);
    if (caps.editar) {
      titulo.replaceChildren(h('button', { type: 'button', class: 'detalle__nombre', title: t('detalle.renombrar'),
        onClick: () => renombrar() }, card.name));
    } else {
      titulo.replaceChildren(h('span', { class: 'detalle__nombre detalle__nombre--fijo' }, card.name));
    }
    if (conFoco) titulo.querySelector('button')?.focus();
  }

  function renombrar() {
    const card = ctx.card();
    if (!card) return;
    editandoNombre = true;
    editarEnLugar(titulo, {
      valor: card.name, etiqueta: t('detalle.nombre'), maximo: 1024, clase: 'detalle__campo-nombre',
      guardar: (name) => { ctx.actualizar({ name }).catch(() => {}); },
      alTerminar: () => {
        editandoNombre = false;
        pintar();
        titulo.querySelector('button')?.focus();
      },
    });
  }

  // ---------- portada ----------
  function pintarPortada(card) {
    const p = portadaDe(store.estado, card);
    portada.hidden = !p;
    portada.className = ['detalle__portada', p && `detalle__portada--${p.tipo}`].filter(Boolean).join(' ');
    if (p?.tipo === 'color') {
      portada.style.setProperty('--portada', `var(--etq-${p.color})`);
      portada.replaceChildren();
    } else if (p?.tipo === 'imagen') {
      if (portada.querySelector('img')?.getAttribute('src') !== p.url) {
        portada.replaceChildren(h('img', { src: p.url, alt: '', decoding: 'async' }));
      }
    } else {
      portada.replaceChildren();
    }
  }

  function elegirPortada() {
    const actual = store.estado.xCards?.get(cardId)?.coverColor ?? null;
    const grupo = `portada-${cardId}`;
    const grilla = h('div', { class: 'selector__colores' }, COLORES_GRILLA.map((c) => {
      const radio = h('input', { type: 'radio', name: grupo, value: c, checked: c === actual, class: 'selector__radio',
        'aria-label': nombreColor(c), onChange: () => ctx.actualizarX({ coverColor: c }).catch(() => {}) });
      const muestra = h('label', { class: 'selector__color', title: nombreColor(c) }, radio,
        h('span', { class: 'selector__color-marca', 'aria-hidden': 'true' }, icono('check')));
      muestra.style.setProperty('--etq', `var(--etq-${c})`);
      return muestra;
    }));
    const quitarColor = h('button', { type: 'button', class: 'boton boton--chico', disabled: !actual, onClick: () => {
      ctx.actualizarX({ coverColor: null }).catch(() => {});
      pop.cerrar();
    } }, t('detalle.quitarPortada'));
    const panel = h('div', { class: 'selector' },
      h('p', { class: 'selector__titulo' }, t('detalle.portada')),
      h('fieldset', { class: 'selector__fieldset' }, h('legend', { class: 'selector__etiqueta' }, t('detalle.colorPortada')), grilla),
      h('div', { class: 'selector__botones' }, quitarColor));
    const pop = abrirPopover(accPortada, panel, { etiqueta: t('detalle.portada'), clase: 'popover--selector' });
    (grilla.querySelector('input:checked') ?? grilla.querySelector('input'))?.focus();
  }

  // ---------- seguir, unirme, enlace ----------
  function alternarSeguir() {
    const card = ctx.card();
    if (!card) return;
    const isSubscribed = !card.isSubscribed;
    ctx.actualizar({ isSubscribed })
      .then(() => avisar(isSubscribed ? t('detalle.siguiendoAviso') : t('detalle.noSiguiendoAviso'), { tipo: 'ok' }))
      .catch(() => {});
  }

  function unirme() {
    const yo = store.estado.users.get(usuario.id) ?? usuario;
    alternarMiembro(ctx, yo, !esMiembro(store.estado, cardId, usuario.id)).catch(() => {});
  }

  async function copiarEnlace() {
    const url = `${location.origin}/cards/${enc(cardId)}`;
    try {
      await navigator.clipboard.writeText(url);
      avisar(t('detalle.enlaceCopiado'), { tipo: 'ok' });
    } catch (e) {
      console.warn(e);
      avisar(t('detalle.enlaceNoCopiado', { url }), { tipo: 'error', ms: 10000 });
    }
  }

  // ---------- pintar ----------
  function pintar() {
    if (cerrando) return;
    const estado = store.estado;
    const card = estado.cards.get(cardId);
    if (!card) return;
    caps = capacidades(estado, String(card.boardId), usuario);
    const lista = estado.lists.get(card.listId);
    const board = estado.boards.get(card.boardId);
    pintarPortada(card);
    pintarTitulo(card);
    document.title = `${card.name} · ${t('app.nombre')}`;
    ubicacion.replaceChildren(t('detalle.enLista'), ' ', h('strong', {}, lista?.name ?? '…'),
      board ? h('span', { class: 'detalle__tablero' }, ` · ${board.name}`) : null);
    estadoLista.hidden = !(lista?.type === 'archive' || lista?.type === 'trash');
    if (!estadoLista.hidden) {
      estadoLista.replaceChildren(icono(lista.type === 'archive' ? 'archive' : 'trash-2'),
        t(lista.type === 'archive' ? 'detalle.archivada' : 'detalle.enPapelera'));
    }
    raiz.classList.toggle('detalle--lector', !caps.editar);
    miembros.pintar(estado, card, caps);
    etiquetas.pintar(estado, card, caps);
    fechas.pintar(estado, card, caps);
    // Seguir: cualquier miembro del tablero (también quien lee).
    const miembroTablero = [...estado.boardMemberships.values()].some((m) => m.boardId === card.boardId && m.userId === usuario.id);
    fichaSeguir.hidden = !miembroTablero;
    seguir.setAttribute('aria-checked', String(!!card.isSubscribed));
    seguir.replaceChildren(icono(card.isSubscribed ? 'eye' : 'eye-off'),
      h('span', {}, card.isSubscribed ? t('detalle.siguiendo') : t('detalle.seguir')),
      h('span', { class: 'ficha-seguir__interruptor', 'aria-hidden': 'true' }));
    seguir.title = card.isSubscribed ? t('detalle.dejarSeguirAyuda') : t('detalle.seguirAyuda');
    descripcion.pintar();
    campos.pintar(estado, card, caps);
    checklists.pintar(estado, card, caps);
    adjuntos.pintar(estado, card, caps);
    comentarios.pintar(estado, card, caps);
    grupoAgregar.hidden = !caps.editar;
    accUnirme.hidden = !caps.editar;
    cronometro.pintar(estado, card, caps);
    votos.pintar(estado, card);
    botonesRegla.pintar(estado, card, caps);
    const enSistema = estaEnSistema(estado, card);
    for (const b of [accMover, accCopiar, accArchivar, accCronometro, accPlantilla]) b.hidden = !caps.editar;
    // Espejo: basta con ver la tarjeta (el diálogo ofrece los tableros donde se edita); no desde el archivo o la papelera.
    accEspejo.hidden = !!estaEnSistema(estado, card);
    const esPlantilla = !!estado.xCards?.get(cardId)?.isTemplate;
    accPlantilla.replaceChildren(icono('bookmark'), h('span', {}, esPlantilla ? t('plantillas.tarjetaQuitar') : t('plantillas.tarjetaConvertir')));
    accPapelera.hidden = !caps.editar || enSistema === 'trash';
    accArchivar.replaceChildren(icono(enSistema ? 'archive-restore' : 'archive'),
      h('span', {}, enSistema ? t('acciones.restaurar') : t('acciones.archivar')));
    const soy = esMiembro(estado, cardId, usuario.id);
    accUnirme.replaceChildren(icono('user'), h('span', {}, soy ? t('detalle.salir') : t('detalle.unirme')));
    accUnirme.setAttribute('aria-keyshortcuts', 'Space');
  }

  // ---------- refresco, atajos, cierre ----------
  quitar.push(store.suscribir(() => {
    if (cerrando) return;
    if (!store.estado.cards.has(cardId)) { cerrarPorQuitada(); return; }
    pintar();
  }));
  if (alCambios) {
    quitar.push(alCambios((res) => {
      if (res?.quitadas?.cards?.map(String).includes(cardId)) cerrarPorQuitada();
    }));
  }
  // Atajos del detalle (ámbito 'tarjeta': siguen activos con la modal abierta). La Task 12 suma los demás.
  const atajo = (tecla, accion, descripcionClave, escribe = true) => quitar.push(registrarAtajo(tecla, accion,
    { ambito: 'tarjeta', descripcion: t(descripcionClave), escribe }));
  atajo('m', () => abrirMiembros(accMiembros, ctx), 'detalle.atajoMiembros');
  atajo('l', () => abrirEtiquetas(accEtiquetas, ctx), 'detalle.atajoEtiquetas');
  atajo('d', () => abrirFechas(accFechas, ctx), 'detalle.atajoFechas');
  atajo(' ', () => unirme(), 'detalle.atajoUnirme');
  atajo('s', () => { if (!fichaSeguir.hidden) alternarSeguir(); }, 'detalle.atajoSeguir', false);
  atajo('e', () => descripcion.editar(), 'detalle.atajoDescripcion');
  atajo('c', () => archivarOMostrar(store, cardId), 'acciones.atajoArchivar');

  function cerrarPorQuitada() {
    if (cerradoPorQuitada || cerrando) return;
    cerradoPorQuitada = true;
    avisar(t('detalle.yaNoEsta'), { tipo: 'info', ms: 8000 });
    instancia.cerrar();
  }

  /** Al cerrarse la modal (X, Esc, clic afuera o cerrar()): limpia y, si corresponde, vuelve a la URL del tablero. */
  function alCerrarModal() {
    cerrando = true;
    descripcion.destruir();
    checklists.destruir();
    comentarios.destruir();
    cronometro.destruir();
    for (const fn of quitar) fn();
    if (ambitoActual() === 'tarjeta') activarAmbito(ambitoAnterior === 'tarjeta' ? 'tablero' : ambitoAnterior);
    document.title = tituloAnterior;
    if (abierta === instancia) abierta = null;
    if (!instancia.navegarAlCerrar) return;
    const boardId = ctx.boardId() ?? instancia.boardId;
    const enLaTarjeta = location.pathname === `/cards/${enc(cardId)}`;
    if (!enLaTarjeta) return;
    if (instancia.opciones.volverAtras && !cerradoPorQuitada) history.back();
    else if (boardId) {
      // Al mismo tablero de fondo se vuelve con su query (los filtros); a otro (la tarjeta se mudó), sin.
      const q = boardId === instancia.boardId && instancia.opciones.consulta ? `?${instancia.opciones.consulta}` : '';
      navegar(`/boards/${enc(boardId)}${q}`, { reemplazar: instancia.opciones.reemplazar || cerradoPorQuitada });
    }
    else navegar('/', { reemplazar: true });
  }

  const instancia = {
    cardId,
    boardId: ctx.boardId(),
    opciones,
    navegarAlCerrar: true,
    cerrar({ navegar: conNavegar = true } = {}) {
      if (cerrando) return;
      instancia.navegarAlCerrar = conNavegar;
      modal.cerrar();
    },
  };

  // Lo último del servidor (descripción, suscripción) y marcar leídas sus notificaciones, como Planka.
  if (traidaRecien !== cardId) {
    pedir('GET', `/api/cards/${enc(cardId)}`).then((r) => {
      if (!cerrando) store.aplicar(r, 'cards');
    }).catch((e) => {
      if (e?.status === 404 || e?.status === 403) {
        if (!cerrando) store.quitar('cards', cardId);
      } else {
        console.warn(e);
      }
    });
  }
  traidaRecien = null;
  pedir('POST', `/api/cards/${enc(cardId)}/read-notifications`).then((r) => store.aplicar(r)).catch((e) => console.warn(e));
  return instancia;
}
