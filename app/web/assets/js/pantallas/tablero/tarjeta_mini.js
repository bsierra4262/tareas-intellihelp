// Tarjeta mini (la del tablero): portada, etiquetas, nombre, insignias y miembros.
// Lo puro (índice del tablero, insignias, datos de la mini) se prueba en node; `tarjetaMini` arma el DOM.
// Las etiquetas son barras de 8 px; un clic las expande con su nombre en todo el tablero (se recuerda en localStorage).
import { h, icono, urlSegura } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { estadoVencimiento, edadTarjeta, porPosicion } from '../../nucleo/selectores.js';
import { ETIQUETAS, textoSobre } from '../../nucleo/colores.js';
import { avatar } from '../../componentes/avatar.js';
import { votacionActiva } from '../tarjeta/votos.js';

const CARBON = '#2A2A2A';
const MAX_MIEMBROS = 3;
const CLAVE_ETIQUETAS = 'tareas.etiquetasExpandidas';

const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

function agregar(mapa, clave, valor) {
  const lista = mapa.get(clave);
  if (lista) lista.push(valor); else mapa.set(clave, [valor]);
}

const compararId = (a, b) => String(a.id).length - String(b.id).length || (String(a.id) < String(b.id) ? -1 : String(a.id) > String(b.id) ? 1 : 0);

/**
 * Índice del tablero para pintar sin recorrer todo el store por cada tarjeta (con cientos de tarjetas, los
 * selectores por tarjeta son cuadráticos). Se arma una vez por pintada.
 */
export function indiceTablero(estado) {
  const tarjetasPorLista = new Map();
  for (const c of valores(estado, 'cards')) agregar(tarjetasPorLista, c.listId, c);
  for (const lista of tarjetasPorLista.values()) lista.sort(porPosicion);

  const etiquetas = new Map();
  for (const cl of valores(estado, 'cardLabels')) {
    const l = estado.labels?.get(cl.labelId);
    if (l) agregar(etiquetas, cl.cardId, l);
  }
  for (const lista of etiquetas.values()) lista.sort(porPosicion);

  const miembros = new Map();
  for (const m of valores(estado, 'cardMemberships').sort(compararId)) {
    const u = estado.users?.get(m.userId);
    if (u) agregar(miembros, m.cardId, u);
  }

  // Sólo las checklists marcadas "mostrar en el frente" cuentan para la insignia (como Planka).
  const tarjetaDeChecklist = new Map(valores(estado, 'taskLists').filter((tl) => tl.showOnFrontOfCard)
    .map((tl) => [tl.id, tl.cardId]));
  const tareas = new Map();
  for (const tarea of valores(estado, 'tasks')) {
    const cardId = tarjetaDeChecklist.get(tarea.taskListId);
    if (cardId == null) continue;
    const p = tareas.get(cardId) ?? { hechas: 0, total: 0 };
    p.total++;
    if (tarea.isCompleted) p.hechas++;
    tareas.set(cardId, p);
  }

  const adjuntos = new Map();
  for (const a of valores(estado, 'attachments')) adjuntos.set(a.cardId, (adjuntos.get(a.cardId) ?? 0) + 1);

  const votos = new Map();
  for (const v of valores(estado, 'votes')) if (v.cardId != null) votos.set(v.cardId, (votos.get(v.cardId) ?? 0) + 1);

  // Campos al frente: los valores de campos con showOnFrontOfCard, por posición del grupo y del campo.
  const campos = new Map();
  const grupos = estado.customFieldGroups;
  for (const v of valores(estado, 'customFieldValues')) {
    const campo = estado.customFields?.get(v.customFieldId);
    if (!campo?.showOnFrontOfCard || v.content == null || v.content === '') continue;
    agregar(campos, v.cardId, { campo, grupo: grupos?.get(v.customFieldGroupId) ?? null, contenido: String(v.content) });
  }
  for (const lista of campos.values()) {
    lista.sort((a, b) => ((a.grupo?.position ?? 0) - (b.grupo?.position ?? 0)) || porPosicion(a.campo, b.campo));
  }

  return { tarjetasPorLista, etiquetas, miembros, tareas, adjuntos, votos, campos };
}

/** Texto de un campo al frente según su tipo (xCustomFields); null = no se muestra (casilla sin tildar). */
function textoCampo(estado, { campo, contenido }) {
  const tipo = estado.xCustomFields?.get(campo.id)?.type ?? 'text';
  if (tipo === 'checkbox') return contenido === 'true' ? campo.name : null;
  if (tipo === 'date') {
    const f = formatearFecha(contenido, 'corta');
    return `${campo.name}: ${f || contenido}`;
  }
  return `${campo.name}: ${contenido}`;
}

/**
 * Insignias de una tarjeta, en este orden: plantilla (xCard.isTemplate), vencimiento `{tipo:'vence', estado, texto}`, descripción, comentarios
 * (`commentsTotal`), adjuntos, checklist (`hechas/total`), cronómetro en marcha, votos y campos con
 * `showOnFrontOfCard`. Pura. `indice` (de indiceTablero) es opcional: sin él se arma uno.
 */
export function insigniasTarjeta(estado, card, ahora = new Date(), indice = null) {
  const ix = indice ?? indiceTablero(estado);
  const id = card.id;
  const fuera = [];
  if (estado.xCards?.get(id)?.isTemplate) fuera.push({ tipo: 'plantilla' });
  const vence = estadoVencimiento(card, ahora);
  if (vence) fuera.push({ tipo: 'vence', estado: vence, texto: formatearFecha(card.dueDate, 'corta', ahora) });
  if (card.description && String(card.description).trim()) fuera.push({ tipo: 'descripcion' });
  if (card.commentsTotal > 0) fuera.push({ tipo: 'comentarios', texto: String(card.commentsTotal), n: card.commentsTotal });
  const adjuntos = ix.adjuntos.get(id) ?? 0;
  if (adjuntos > 0) fuera.push({ tipo: 'adjuntos', texto: String(adjuntos), n: adjuntos });
  const tareas = ix.tareas.get(id);
  if (tareas?.total) {
    fuera.push({ tipo: 'checklist', texto: `${tareas.hechas}/${tareas.total}`, hechas: tareas.hechas, total: tareas.total,
      completo: tareas.hechas === tareas.total });
  }
  if (card.stopwatch?.startedAt) fuera.push({ tipo: 'cronometro' });
  // Votos (Task 27): sólo con la votación del tablero activada.
  const votos = votacionActiva(estado, card.boardId) ? ix.votos.get(id) ?? 0 : 0;
  if (votos > 0) fuera.push({ tipo: 'votos', texto: String(votos), n: votos });
  for (const c of ix.campos.get(id) ?? []) {
    const texto = textoCampo(estado, c);
    if (texto) fuera.push({ tipo: 'campo', texto, campoId: c.campo.id });
  }
  return fuera;
}

/** Hasta 3 miembros y cuántos quedan para el "+n". */
export function miembrosVisibles(usuarios) {
  return { visibles: usuarios.slice(0, MAX_MIEMBROS), resto: Math.max(0, usuarios.length - MAX_MIEMBROS) };
}

/** Portada: la imagen del adjunto elegido (miniatura) o el color de xCard.coverColor; null si no hay. */
function portadaDe(estado, card) {
  if (card.coverAttachmentId != null) {
    const a = estado.attachments?.get(String(card.coverAttachmentId));
    const url = a?.data?.thumbnailUrls?.outside360 ?? a?.data?.thumbnailUrls?.outside720 ?? null;
    if (url && urlSegura(url, 'src')) return { tipo: 'imagen', url };
  }
  const color = estado.xCards?.get(card.id)?.coverColor;
  if (color && Object.hasOwn(ETIQUETAS, color)) return { tipo: 'color', color };
  return null;
}

/** Todo lo que se ve en la mini (sirve también de firma para saber si hay que rearmarla). Pura. */
export function datosTarjeta(estado, card, { ahora = new Date(), indice = null, edades = false } = {}) {
  const ix = indice ?? indiceTablero(estado);
  const miembros = miembrosVisibles(ix.miembros.get(card.id) ?? []);
  return {
    id: card.id,
    nombre: card.name ?? '',
    pendiente: String(card.id).startsWith('tmp-'),
    portada: portadaDe(estado, card),
    etiquetas: (ix.etiquetas.get(card.id) ?? []).map((l) => ({ id: l.id, nombre: l.name ?? '', color: l.color })),
    insignias: insigniasTarjeta(estado, card, ahora, ix),
    miembros: miembros.visibles.map((u) => ({ id: u.id, name: u.name, username: u.username, avatar: u.avatar ?? null })),
    todosMiembros: (ix.miembros.get(card.id) ?? []).map((u) => u.name || u.username || ''),
    resto: miembros.resto,
    edad: edades ? edadTarjeta(card, ahora) : 0,
  };
}

// ---------- etiquetas expandidas (preferencia del navegador) ----------

let expandidas = null;
const oyentesEtiquetas = new Set();

export function etiquetasExpandidas() {
  if (expandidas === null) {
    try { expandidas = localStorage.getItem(CLAVE_ETIQUETAS) === '1'; } catch { expandidas = false; }
  }
  return expandidas;
}

export function alternarEtiquetas() {
  expandidas = !etiquetasExpandidas();
  try { localStorage.setItem(CLAVE_ETIQUETAS, expandidas ? '1' : '0'); } catch { /* sin almacenamiento */ }
  for (const fn of [...oyentesEtiquetas]) fn(expandidas);
}

/** `fn(expandidas)` cuando se alternan. Devuelve la función para dejar de escuchar. */
export function alCambiarEtiquetas(fn) {
  oyentesEtiquetas.add(fn);
  return () => { oyentesEtiquetas.delete(fn); };
}

// ---------- DOM ----------

function textoInsignia(ins) {
  switch (ins.tipo) {
    case 'vence':
      if (ins.estado === 'hecho') return t('tarjeta.insignia.hecha', { fecha: ins.texto });
      if (ins.estado === 'vencido') return t('tarjeta.vencida', { fecha: ins.texto });
      return t('tarjeta.vence', { fecha: ins.texto });
    case 'descripcion': return t('tarjeta.insignia.descripcion');
    case 'comentarios': return plural('tarjeta.insignia.comentarios', ins.n);
    case 'adjuntos': return plural('tarjeta.insignia.adjuntos', ins.n);
    case 'checklist': return t('tarjeta.insignia.checklist', { hechas: ins.hechas, total: ins.total });
    case 'cronometro': return t('tarjeta.insignia.cronometro');
    case 'votos': return plural('tarjeta.insignia.votos', ins.n);
    case 'plantilla': return t('plantillas.tarjeta');
    default: return ins.texto ?? '';
  }
}

const ICONOS = {
  vence: 'clock', descripcion: 'align-left', comentarios: 'message-square', adjuntos: 'paperclip',
  checklist: 'square-check-big', cronometro: 'timer', votos: 'thumbs-up', campo: null, plantilla: 'bookmark',
};

function insignia(ins) {
  const nombre = textoInsignia(ins);
  const clases = ['insignia-t', `insignia-t--${ins.tipo}`,
    ins.tipo === 'vence' && `insignia-t--${ins.estado}`, ins.completo && 'insignia-t--completa'];
  const visible = ins.tipo === 'descripcion' || ins.tipo === 'cronometro' ? null
    : ins.tipo === 'plantilla' ? t('plantillas.franja') : ins.texto;
  return h('li', { class: clases, title: nombre },
    ICONOS[ins.tipo] ? icono(ins.tipo === 'vence' && ins.estado === 'hecho' ? 'check' : ICONOS[ins.tipo]) : null,
    visible ? h('span', { 'aria-hidden': 'true' }, visible) : null,
    h('span', { class: 'solo-lectores' }, nombre));
}

function etiqueta(l) {
  const color = Object.hasOwn(ETIQUETAS, l.color) ? l.color : null;
  // El nombre siempre está; el CSS lo muestra sólo con las etiquetas expandidas (alternar no rearma las tarjetas).
  const el = h('li', { class: ['etiqueta-t', color && textoSobre(ETIQUETAS[color]) === CARBON && 'etiqueta-t--clara'], title: l.nombre || null },
    l.nombre ? h('span', { class: 'etiqueta-t__nombre' }, l.nombre) : null);
  if (color) el.style.setProperty('--etq', `var(--etq-${color})`);
  return el;
}

/**
 * Qué hace un clic en una mini fuera de su enlace y de sus botones: 'abrir' (como el enlace, dentro de la SPA),
 * 'pestana' (Ctrl/Cmd/Shift o botón del medio: lo que haría el navegador con el enlace) o null (nada).
 */
export function accionDeClic(e) {
  if (e.defaultPrevented || e.target?.closest?.('a, button')) return null;
  if (e.button === 1) return 'pestana';
  if (e.button !== 0) return null;
  return e.ctrlKey || e.metaKey || e.shiftKey ? 'pestana' : 'abrir';
}

/**
 * Elemento <li> de la mini. `d` = datosTarjeta(...). La tarjeta entera abre el detalle (enlace estirado);
 * las etiquetas son un botón aparte (no se anidan controles en un enlace).
 */
export function tarjetaMini(d) {
  const enlace = h('a', { class: 'tarjeta-mini__enlace', href: `/cards/${encodeURIComponent(d.id)}`, 'data-card-id': d.id },
    d.nombre);
  const hijos = [];
  if (d.portada?.tipo === 'imagen') {
    hijos.push(h('div', { class: 'tarjeta-mini__portada tarjeta-mini__portada--imagen' },
      h('img', { src: d.portada.url, alt: '', loading: 'lazy', decoding: 'async' })));
  } else if (d.portada?.tipo === 'color') {
    const p = h('div', { class: 'tarjeta-mini__portada tarjeta-mini__portada--color' });
    p.style.setProperty('--portada', `var(--etq-${d.portada.color})`);
    hijos.push(p);
  }
  const cuerpo = h('div', { class: 'tarjeta-mini__cuerpo' });
  if (d.etiquetas.length) {
    const nombres = d.etiquetas.map((l) => l.nombre).filter(Boolean).join(', ');
    cuerpo.append(h('button', {
      type: 'button', class: 'tarjeta-mini__etiquetas',
      'aria-pressed': String(etiquetasExpandidas()),
      'aria-label': t('tarjeta.etiquetas', { nombres: nombres || String(d.etiquetas.length) }),
      onClick: (e) => { e.preventDefault(); e.stopPropagation(); alternarEtiquetas(); },
    }, h('ul', { class: 'tarjeta-mini__lista-etiquetas', role: 'list' }, d.etiquetas.map(etiqueta))));
  }
  cuerpo.append(enlace);
  const pie = [];
  if (d.insignias.length) pie.push(h('ul', { class: 'tarjeta-mini__insignias', role: 'list' }, d.insignias.map(insignia)));
  if (d.miembros.length) {
    pie.push(h('div', { class: 'tarjeta-mini__miembros', role: 'img', 'aria-label': t('tarjeta.miembros', { nombres: d.todosMiembros.join(', ') }) },
      d.miembros.map((u) => avatar(u, { tamano: 'chico' })),
      d.resto ? h('span', { class: 'tarjeta-mini__resto', 'aria-hidden': 'true' }, `+${d.resto}`) : null));
  }
  if (pie.length) cuerpo.append(h('div', { class: 'tarjeta-mini__pie' }, pie));
  hijos.push(cuerpo);
  // Insignias y avatares van por encima del enlace estirado (así se ven sus títulos al apuntar); un clic sobre ellos
  // abre la tarjeta igual. Con Ctrl/Cmd/Shift o el botón del medio, en otra pestaña o ventana, como el enlace.
  const reenviar = (e) => {
    const accion = accionDeClic(e);
    if (accion === 'abrir') enlace.click();
    else if (accion === 'pestana') {
      if (e.button === 1) window.open(enlace.href, '_blank', 'noopener');
      // El mismo clic, con sus teclas, sobre el enlace: el navegador hace lo de siempre (la SPA no lo intercepta).
      else enlace.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, view: window,
        ctrlKey: e.ctrlKey, metaKey: e.metaKey, shiftKey: e.shiftKey, altKey: e.altKey }));
    }
  };
  return h('li', {
    class: ['tarjeta-mini', d.edad && `edad-${d.edad}`, d.pendiente && 'tarjeta-mini--pendiente'],
    'data-card-id': d.id, 'aria-busy': d.pendiente ? 'true' : null,
    onClick: reenviar,
    onAuxclick: reenviar,
  }, hijos);
}
