// Automatización (Task 25): el modelo de una regla en el cliente, la frase que se lee ("Cuando …, …") y el editor
// armado por frases (disparador → filtros → acciones agregables y reordenables) con vista previa en vivo.
//
// La forma es la de /api/x/boards/:id/rules (Task 24): claves en inglés {type, name, trigger, actions, isActive} y
// valores en español: type 'regla' | 'boton_tarjeta' | 'boton_tablero' | 'programado' | 'vencimiento';
// trigger {evento, listId?, labelId?, userId?, contiene?, valor?, porMi?} | {icono?} | {frecuencia, hora, dias?, dia?} |
// {cuando, cantidad, unidad, listId?}; actions [{tipo, …campos}]. El servidor valida lo mismo (y más: que los ids
// sean del tablero); acá se valida para dar mensajes claros antes de mandar.
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { listasVisibles, porPosicion } from '../../nucleo/selectores.js';
import { nombreColor } from '../../componentes/selector_etiquetas.js';
import { mensajeError } from '../tablero/lista.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

export const TIPOS_REGLA = ['regla', 'boton_tarjeta', 'boton_tablero', 'programado', 'vencimiento'];
/** Eventos de una regla y el filtro que acepta cada uno (además de porMi). */
export const EVENTOS = {
  tarjeta_creada: 'listId',
  tarjeta_movida: 'listId',
  etiqueta_agregada: 'labelId',
  miembro_agregado: 'userId',
  comentario: 'contiene',
  vencimiento_hecho: 'valor',
  checklist_completa: null,
};
export const ACCIONES = ['mover', 'archivar', 'marcar_hecho', 'fijar_vencimiento', 'quitar_vencimiento', 'agregar_etiqueta',
  'quitar_etiqueta', 'agregar_miembro', 'quitar_miembro', 'comentar', 'agregar_checklist', 'crear_tarjeta', 'ordenar_lista', 'seguir'];
/** Las únicas acciones que no necesitan tarjeta (botón de tablero y programados). */
const SIN_TARJETA = ['crear_tarjeta', 'ordenar_lista'];
export const MAX_ACCIONES = 10;
export const ICONOS_BOTON = ['zap', 'flag', 'star', 'tag', 'check', 'bookmark', 'send', 'clock', 'bell', 'user', 'archive', 'list-checks', 'inbox', 'thumbs-up'];
const CAMPOS_ORDEN = ['name', 'dueDate', 'createdAt'];
const HORA = /^([01]\d|2[0-3]):[0-5]\d$/;

export const esBoton = (tipo) => tipo === 'boton_tarjeta' || tipo === 'boton_tablero';
const conTarjeta = (tipo) => tipo === 'regla' || tipo === 'boton_tarjeta' || tipo === 'vencimiento';
const entero = (v, min, max) => Number.isInteger(v) && v >= min && v <= max;
const vacio = (v) => typeof v !== 'string' || v.trim() === '';

/** Acciones que admite un tipo de regla. */
export function accionesPermitidas(tipo) {
  return conTarjeta(tipo) ? [...ACCIONES] : [...SIN_TARJETA];
}

/** Disparador inicial de cada tipo. */
function disparadorNuevo(tipo) {
  if (tipo === 'regla') return { evento: 'tarjeta_movida' };
  if (tipo === 'programado') return { frecuencia: 'diaria', hora: '09:00' };
  if (tipo === 'vencimiento') return { cuando: 'antes', cantidad: 1, unidad: 'dias' };
  return {};
}

/** Regla vacía de un tipo, para el editor. */
export function reglaNueva(tipo) {
  return { type: tipo, name: '', trigger: disparadorNuevo(tipo), actions: [] };
}

/** Acción con sus campos en blanco (o con el valor más común). */
export function accionNueva(tipo) {
  switch (tipo) {
    case 'mover': return { tipo, listId: '', arriba: false };
    case 'marcar_hecho': return { tipo, valor: true };
    case 'fijar_vencimiento': return { tipo, dias: 1, hora: '09:00' };
    case 'agregar_etiqueta': case 'quitar_etiqueta': return { tipo, labelId: '' };
    case 'agregar_miembro': case 'quitar_miembro': return { tipo, userId: '' };
    case 'comentar': return { tipo, texto: '' };
    case 'agregar_checklist': return { tipo, nombre: '', items: [] };
    case 'crear_tarjeta': return { tipo, listId: '', nombre: '' };
    case 'ordenar_lista': return { tipo, listId: '', fieldName: 'name', order: 'asc' };
    default: return { tipo };
  }
}

/**
 * Lo que se manda al servidor: sin los filtros opcionales vacíos del disparador (lista "cualquiera", porMi apagado…),
 * sin los campos que no van con la frecuencia, y los ítems de checklist sin renglones vacíos. Pura.
 */
export function limpiarRegla(regla) {
  const tipo = regla.type;
  const d = { ...(regla.trigger ?? {}) };
  for (const k of ['listId', 'labelId', 'userId', 'contiene']) if (d[k] === '' || d[k] == null) delete d[k];
  if (d.valor == null || d.valor === '') delete d.valor;
  if (!d.porMi) delete d.porMi;
  if (tipo === 'regla') {
    const filtro = EVENTOS[d.evento];
    for (const k of ['listId', 'labelId', 'userId', 'contiene', 'valor']) if (k !== filtro) delete d[k];
  }
  if (tipo === 'programado') {
    if (d.frecuencia !== 'semanal') delete d.dias;
    else d.dias = [...new Set(d.dias ?? [])].sort((a, b) => a - b);
    if (d.frecuencia !== 'mensual') delete d.dia;
  }
  if (esBoton(tipo) && !d.icono) delete d.icono;
  const actions = (regla.actions ?? []).map((a) => (a.tipo === 'agregar_checklist'
    ? { ...a, items: (a.items ?? []).map((x) => String(x).trim()).filter(Boolean) } : { ...a }));
  return { type: tipo, name: String(regla.name ?? '').trim(), trigger: d, actions };
}

/**
 * Errores de una regla (claves de t(), sin repetir, en orden de aparición): [] = se puede guardar. Pura.
 * No mira si los ids existen en el tablero: eso lo resuelve el servidor (400) y el editor sólo ofrece los que hay.
 */
export function reglaValida(regla) {
  const errores = [];
  const err = (k) => { if (!errores.includes(`regla.error.${k}`)) errores.push(`regla.error.${k}`); };
  const tipo = regla?.type;
  const d = regla?.trigger ?? {};
  const acciones = Array.isArray(regla?.actions) ? regla.actions : [];
  if (vacio(regla?.name)) err('sinNombre');
  if (tipo === 'regla' && !Object.hasOwn(EVENTOS, d.evento ?? '')) err('sinEvento');
  // Como x_texto del servidor: el filtro opcional, si está, no puede ser sólo espacios ni pasar de 200.
  if (tipo === 'regla' && d.contiene != null && (vacio(d.contiene) || d.contiene.length > 200)) err('contiene');
  if (tipo === 'programado') {
    if (!HORA.test(String(d.hora ?? ''))) err('hora');
    if (d.frecuencia === 'semanal' && (!Array.isArray(d.dias) || !d.dias.length || d.dias.some((x) => !entero(x, 1, 7)))) err('sinDias');
    if (d.frecuencia === 'mensual' && !entero(d.dia, 1, 31)) err('dia');
    if (!['diaria', 'semanal', 'mensual'].includes(d.frecuencia)) err('sinEvento');
  }
  if (tipo === 'vencimiento' && !entero(d.cantidad, 0, 365)) err('cantidad');
  if (!acciones.length) err('sinAcciones');
  if (acciones.length > MAX_ACCIONES) err('muchasAcciones');
  const permitidas = accionesPermitidas(tipo);
  for (const a of acciones) {
    if (!permitidas.includes(a?.tipo)) { err('accionSinTarjeta'); continue; }
    switch (a.tipo) {
      case 'mover': if (vacio(a.listId)) err('faltaLista'); break;
      case 'fijar_vencimiento':
        if (!entero(a.dias, 0, 365)) err('dias');
        if (!HORA.test(String(a.hora ?? ''))) err('hora');
        break;
      case 'agregar_etiqueta': case 'quitar_etiqueta': if (vacio(a.labelId)) err('faltaEtiqueta'); break;
      case 'agregar_miembro': case 'quitar_miembro': if (vacio(a.userId)) err('faltaMiembro'); break;
      case 'comentar': if (vacio(a.texto)) err('faltaTexto'); break;
      case 'agregar_checklist':
        if (vacio(a.nombre)) err('faltaNombre');
        if ((a.items ?? []).some((x) => String(x).length > 1024)) err('itemLargo');
        break;
      case 'crear_tarjeta':
        if (vacio(a.listId)) err('faltaLista');
        if (vacio(a.nombre)) err('faltaNombre');
        break;
      case 'ordenar_lista':
        if (vacio(a.listId)) err('faltaLista');
        if (!CAMPOS_ORDEN.includes(a.fieldName)) err('faltaCampo');
        break;
      default: break;
    }
  }
  return errores;
}

/**
 * "Corre como <nombre>" de una regla (las acciones se hacen a nombre de su responsable): creatorUserName del servidor
 * o, si no vino, el usuario del store. null si no hay responsable. Pura.
 */
export function textoCorreComo(regla, estado, tr = t) {
  if (regla?.creatorUserId == null) return null;
  const u = estado?.users?.get(String(regla.creatorUserId));
  const nombre = regla.creatorUserName || u?.name || u?.username;
  return nombre ? tr('automatizacion.correComo', { nombre }) : null;
}

/**
 * Un problema del 400 del servidor ('Invalid "actions[1].listId": List not found in this board.') con la parte de la
 * regla en palabras de la interfaz ("Acción 2 · listId: List not found in this board."). Pura.
 */
export function problemaLegible(problema, tr = t) {
  const m = /^Invalid "([^"]+)":\s*(.*)$/.exec(String(problema));
  if (!m) return String(problema);
  const [, donde, que] = m;
  const accion = /^actions\[(\d+)\](?:\.(.+))?$/.exec(donde);
  if (accion) return [tr('automatizacion.editor.accionN', { n: Number(accion[1]) + 1 }), accion[2], que].filter(Boolean).join(' · ');
  const disp = /^trigger(?:\.(.+))?$/.exec(donde);
  if (disp) return [tr('automatizacion.editor.cuando'), disp[1], que].filter(Boolean).join(' · ');
  return `${donde} · ${que}`;
}

// ---------- la frase ----------

const recortar = (s, n = 60) => {
  const x = String(s ?? '').replace(/\s+/g, ' ').trim();
  return x.length > n ? `${x.slice(0, n - 1)}…` : x;
};

/** "a", "a y b", "a, b y c" (con las uniones del idioma). */
function enumerar(partes, tr) {
  if (partes.length <= 1) return partes[0] ?? '';
  const inicio = partes.slice(0, -1).reduce((a, b) => tr('regla.frase.coma', { a, b }));
  return tr('regla.frase.y', { a: inicio, b: partes.at(-1) });
}

/**
 * La regla como una oración: "Cuando una tarjeta entra en «Hecho», marcarla como hecha y comentar «…»". Pura (los
 * nombres salen de `estado`; lo que ya no está se nombra como borrado). `tr` = t() del idioma activo.
 */
export function fraseRegla(regla, estado, tr = t) {
  const lista = (id) => estado?.lists?.get(String(id))?.name || tr('regla.frase.listaBorrada');
  const etiqueta = (id) => {
    const l = estado?.labels?.get(String(id));
    return l ? (l.name || nombreColor(l.color)) : tr('regla.frase.etiquetaBorrada');
  };
  const tipo = regla?.type;
  const usuario = (id) => {
    if (id === '@actor') return tr(esBoton(tipo) ? 'regla.accion.actorBoton' : 'regla.accion.actorRegla');
    const u = estado?.users?.get(String(id));
    return u ? (u.name || u.username) : tr('regla.frase.usuarioBorrado');
  };
  const d = regla?.trigger ?? {};

  let inicio;
  if (tipo === 'regla') {
    const ev = d.evento;
    const k = (s) => `regla.frase.evento.${s}`;
    if (!Object.hasOwn(EVENTOS, ev ?? '')) inicio = tr(k('sinEvento'));
    else if ((ev === 'tarjeta_creada' || ev === 'tarjeta_movida') && d.listId) inicio = tr(k(`${ev}En`), { lista: lista(d.listId) });
    else if (ev === 'etiqueta_agregada' && d.labelId) inicio = tr(k('etiqueta_agregadaCon'), { etiqueta: etiqueta(d.labelId) });
    else if (ev === 'miembro_agregado' && d.userId === '@actor') inicio = tr(k('miembro_agregadoActor'));
    else if (ev === 'miembro_agregado' && d.userId) inicio = tr(k('miembro_agregadoUsuario'), { usuario: usuario(d.userId) });
    else if (ev === 'comentario' && !vacio(d.contiene)) inicio = tr(k('comentarioCon'), { texto: recortar(d.contiene, 40) });
    else if (ev === 'vencimiento_hecho' && typeof d.valor === 'boolean') inicio = tr(k(d.valor ? 'vencimiento_hechoSi' : 'vencimiento_hechoNo'));
    else inicio = tr(k(ev));
    if (d.porMi) inicio += tr('regla.frase.porMi');
  } else if (esBoton(tipo)) {
    const nombre = vacio(regla?.name) ? tr('regla.frase.sinNombre') : recortar(regla.name, 40);
    inicio = tr(tipo === 'boton_tarjeta' ? 'regla.frase.botonTarjeta' : 'regla.frase.botonTablero', { nombre });
  } else if (tipo === 'programado') {
    const hora = d.hora || '--:--';
    if (d.frecuencia === 'semanal') {
      const dias = [...new Set(d.dias ?? [])].sort((a, b) => a - b).map((n) => tr(`regla.dias.${n}`));
      inicio = tr('regla.frase.semanal', { dias: enumerar(dias, tr) || '…', hora });
    } else if (d.frecuencia === 'mensual') {
      inicio = tr('regla.frase.mensual', { dia: d.dia ?? '…', hora });
    } else {
      inicio = tr('regla.frase.diaria', { hora });
    }
  } else if (tipo === 'vencimiento') {
    const n = Number.isInteger(d.cantidad) ? d.cantidad : 0;
    inicio = n === 0 ? tr('regla.frase.vence')
      : tr(d.cuando === 'despues' ? 'regla.frase.venceDespues' : 'regla.frase.venceAntes',
        { cantidad: plural(d.unidad === 'horas' ? 'regla.frase.horas' : 'regla.frase.dias', n) });
    if (d.listId) inicio = tr('regla.frase.enLista', { inicio, lista: lista(d.listId) });
  } else {
    inicio = tr('regla.frase.evento.sinEvento');
  }

  const acciones = (Array.isArray(regla?.actions) ? regla.actions : []).map((a) => fraseAccion(a, { lista, etiqueta, usuario, tr }));
  return tr('regla.frase.unir', { inicio, acciones: acciones.length ? enumerar(acciones, tr) : tr('regla.frase.sinAcciones') });
}

function fraseAccion(a, { lista, etiqueta, usuario, tr }) {
  const k = (s) => `regla.accion.${s}`;
  const o = (v) => (vacio(String(v ?? '')) ? tr(k('vacio')) : v);
  switch (a?.tipo) {
    case 'mover': return tr(k(a.arriba ? 'moverArriba' : 'mover'), { lista: a.listId ? lista(a.listId) : tr(k('vacio')) });
    case 'archivar': return tr(k('archivar'));
    case 'marcar_hecho': return tr(k(a.valor === false ? 'marcar_hechoNo' : 'marcar_hecho'));
    case 'fijar_vencimiento': {
      const n = Number.isInteger(a.dias) ? a.dias : 0;
      const cuando = n === 0 ? tr(k('cuandoHoy')) : n === 1 ? tr(k('cuandoManana')) : tr(k('cuandoDias'), { n });
      return tr(k('fijar_vencimiento'), { cuando, hora: a.hora || '--:--' });
    }
    case 'quitar_vencimiento': return tr(k('quitar_vencimiento'));
    case 'agregar_etiqueta': case 'quitar_etiqueta': return tr(k(a.tipo), { etiqueta: a.labelId ? etiqueta(a.labelId) : tr(k('vacio')) });
    case 'agregar_miembro': case 'quitar_miembro': return tr(k(a.tipo), { usuario: a.userId ? usuario(a.userId) : tr(k('vacio')) });
    case 'comentar': return tr(k('comentar'), { texto: o(recortar(a.texto)) });
    case 'agregar_checklist': return tr(k('agregar_checklist'), { nombre: o(recortar(a.nombre, 40)) });
    case 'crear_tarjeta': return tr(k('crear_tarjeta'), { nombre: o(recortar(a.nombre, 40)), lista: a.listId ? lista(a.listId) : tr(k('vacio')) });
    case 'ordenar_lista': {
      const campo = CAMPOS_ORDEN.includes(a.fieldName) ? a.fieldName : 'name';
      return tr(k('ordenar_lista'), { lista: a.listId ? lista(a.listId) : tr(k('vacio')), campo: tr(k(`campo.${campo}`)) })
        + (a.order === 'desc' ? tr(k(`desc.${campo}`)) : '');
    }
    case 'seguir': return tr(k('seguir'));
    default: return tr(k('vacio'));
  }
}

// ---------- el editor ----------

/** Nombre que se guarda: el escrito o, en lo que no es botón, la frase (recortada al máximo del servidor). */
function nombreFinal(regla, estado) {
  if (!vacio(regla.name) || esBoton(regla.type)) return String(regla.name ?? '').trim();
  return recortar(fraseRegla({ ...regla, name: '' }, estado), 200);
}

const copia = (x) => JSON.parse(JSON.stringify(x));

/**
 * Editor de una regla nueva (`regla` null, con `tipo`) o existente. `alGuardar(item)` con la regla que devolvió el
 * servidor; `alCancelar()`. Devuelve {el, sucio(), enfocar()}. Arma la regla como una oración: "Cuando…" (disparador
 * y filtros) y "…entonces" (acciones en orden, que se agregan, suben, bajan y quitan), con la frase completa debajo.
 */
export function crearEditorRegla({ store, boardId, regla = null, tipo = regla?.type ?? 'regla', alGuardar, alCancelar }) {
  const original = regla ? { type: regla.type, name: regla.name ?? '', trigger: copia(regla.trigger ?? {}), actions: copia(regla.actions ?? []) }
    : reglaNueva(tipo);
  // Un nombre que es la frase de la regla se puso solo (se guardó sin nombre): sigue siendo automático.
  if (regla && !esBoton(original.type) && original.name === fraseRegla(original, store.estado)) original.name = '';
  const b = copia(original);
  const firmaOriginal = JSON.stringify(limpiarRegla(original));
  const pref = `regla-${regla?.id ?? 'nueva'}-${Math.random().toString(36).slice(2, 7)}`;
  let guardando = false;
  let mostrarErrores = false;

  const estado = () => store.estado;
  const listas = () => listasVisibles(estado(), String(boardId));
  const etiquetas = () => valores(estado(), 'labels').filter((l) => String(l.boardId) === String(boardId)).sort(porPosicion);
  const miembros = () => valores(estado(), 'boardMemberships').filter((m) => String(m.boardId) === String(boardId))
    .map((m) => estado().users?.get(String(m.userId))).filter(Boolean)
    .sort((x, y) => String(x.name ?? '').localeCompare(String(y.name ?? '')));

  const frase = h('p', { class: 'editor-regla__frase', id: `${pref}-frase` });
  const errores = h('div', { class: 'editor-regla__errores', role: 'alert', tabIndex: -1, hidden: true });
  const cuerpoCuando = h('div', { class: 'editor-regla__filas' });
  const cuerpoAcciones = h('ol', { class: 'editor-regla__acciones', role: 'list' });
  const agregar = h('div', { class: 'editor-regla__agregar' });
  const nombre = h('input', { type: 'text', id: `${pref}-nombre`, class: 'editor-regla__nombre', maxLength: esBoton(b.type) ? 60 : 200,
    value: b.name, autocomplete: 'off', required: esBoton(b.type),
    onInput: () => { b.name = nombre.value; pintarFrase(); } });
  const guardar = h('button', { type: 'submit', class: 'boton boton--primario' }, regla ? t('automatizacion.editor.guardar') : t('automatizacion.editor.crear'));

  const el = h('form', { class: 'editor-regla', noValidate: true, 'aria-describedby': frase.id, onSubmit: (e) => { e.preventDefault(); enviar(); } },
    h('div', { class: 'campo editor-regla__campo-nombre' },
      h('label', { htmlFor: nombre.id }, t(esBoton(b.type) ? 'automatizacion.editor.nombreBoton' : 'automatizacion.editor.nombre')), nombre),
    h('section', { class: 'editor-regla__bloque', 'aria-labelledby': `${pref}-cuando` },
      h('h3', { class: 'editor-regla__paso', id: `${pref}-cuando` }, t('automatizacion.editor.cuando')), cuerpoCuando),
    h('section', { class: 'editor-regla__bloque', 'aria-labelledby': `${pref}-entonces` },
      h('h3', { class: 'editor-regla__paso', id: `${pref}-entonces` }, t('automatizacion.editor.entonces')), cuerpoAcciones, agregar),
    h('div', { class: 'editor-regla__vista', role: 'group', 'aria-labelledby': `${pref}-vista` },
      h('span', { class: 'editor-regla__vista-titulo', id: `${pref}-vista` }, icono('zap'), t('automatizacion.editor.vistaPrevia')), frase),
    errores,
    h('p', { class: 'editor-regla__nota' }, icono('info'), t('automatizacion.editor.responsable')),
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => alCancelar?.() }, t('accion.cancelar')), guardar));

  // ---------- controles ----------
  let nControl = 0;
  /** Campo con su etiqueta; `clave` = data-foco (para devolver el foco después de repintar). */
  function campo(etiqueta, control, { clave, ayuda = null, clase = null } = {}) {
    control.id ||= `${pref}-c${++nControl}`;
    control.dataset.foco = clave;
    let idAyuda = null;
    if (ayuda) { idAyuda = `${control.id}-ayuda`; control.setAttribute('aria-describedby', idAyuda); }
    return h('div', { class: ['campo', 'editor-regla__control', clase] }, h('label', { htmlFor: control.id }, etiqueta), control,
      ayuda ? h('p', { class: 'editor-regla__ayuda', id: idAyuda }, ayuda) : null);
  }
  function selector(opciones, valor, alCambiar) {
    return h('select', { class: 'selector__campo', onChange: (e) => alCambiar(e.currentTarget.value) },
      opciones.map(([v, texto, extra = {}]) => h('option', { value: v, selected: String(valor ?? '') === v, ...extra }, texto)));
  }
  const opcionesListas = (vaciaTexto) => [['', vaciaTexto, vaciaTexto === t('automatizacion.editor.elegirLista') ? { disabled: true } : {}],
    ...listas().map((l) => [String(l.id), l.name || t('regla.frase.listaBorrada')])];
  const conBorrada = (opciones, valor, texto) => (valor && !opciones.some(([v]) => v === String(valor)) ? [...opciones, [String(valor), texto]] : opciones);

  function numero(valor, min, max, alCambiar) {
    return h('input', { type: 'number', inputMode: 'numeric', min, max, step: 1, value: valor ?? '', class: 'editor-regla__numero',
      onInput: (e) => { const v = e.currentTarget.value; alCambiar(v === '' ? null : Number(v)); } });
  }
  const hora = (valor, alCambiar) => h('input', { type: 'time', value: valor ?? '', class: 'editor-regla__hora',
    onInput: (e) => alCambiar(e.currentTarget.value) });

  // ---------- "Cuando…" ----------
  function filasCuando() {
    const d = b.trigger;
    const cambiar = (k, v, repintar = false) => { if (v === '' || v == null) delete d[k]; else d[k] = v; cambio(repintar); };
    const ed = (k) => t(`automatizacion.editor.${k}`);
    if (b.type === 'regla') {
      const filas = [campo(ed('evento'), selector(Object.keys(EVENTOS).map((ev) => [ev, t(`automatizacion.evento.${ev}`)]), d.evento,
        (v) => { b.trigger = { evento: v, ...(d.porMi ? { porMi: true } : {}) }; cambio(true); }), { clave: 't-evento' })];
      const filtro = EVENTOS[d.evento];
      if (filtro === 'listId') {
        filas.push(campo(ed('lista'), selector(conBorrada(opcionesListas(ed('cualquierLista')), d.listId, t('regla.frase.listaBorrada')), d.listId,
          (v) => cambiar('listId', v)), { clave: 't-lista' }));
      } else if (filtro === 'labelId') {
        filas.push(campo(ed('etiqueta'), selector(conBorrada([['', ed('cualquierEtiqueta')], ...etiquetas().map((l) => [String(l.id), l.name || nombreColor(l.color)])],
          d.labelId, t('regla.frase.etiquetaBorrada')), d.labelId, (v) => cambiar('labelId', v)), { clave: 't-etiqueta' }));
      } else if (filtro === 'userId') {
        filas.push(campo(ed('miembro'), selector(conBorrada([['', ed('cualquierMiembro')], ['@actor', ed('actor')],
          ...miembros().map((u) => [String(u.id), u.name || u.username])], d.userId, t('regla.frase.usuarioBorrado')), d.userId,
        (v) => cambiar('userId', v)), { clave: 't-miembro' }));
      } else if (filtro === 'contiene') {
        filas.push(campo(ed('contiene'), h('input', { type: 'text', maxLength: 200, value: d.contiene ?? '', autocomplete: 'off',
          onInput: (e) => cambiar('contiene', e.currentTarget.value) }), { clave: 't-contiene' }));
      } else if (filtro === 'valor') {
        filas.push(campo(ed('vencimientoHecho'), selector([['', ed('vencimientoAmbos')], ['si', ed('vencimientoSi')], ['no', ed('vencimientoNo')]],
          d.valor === true ? 'si' : d.valor === false ? 'no' : '', (v) => cambiar('valor', v === '' ? null : v === 'si')), { clave: 't-valor' }));
      }
      const porMi = h('input', { type: 'checkbox', class: 'selector__casilla', id: `${pref}-pormi`, checked: !!d.porMi,
        onChange: (e) => cambiar('porMi', e.currentTarget.checked || null) });
      porMi.dataset.foco = 't-pormi';
      filas.push(h('div', { class: 'editor-regla__control editor-regla__control--check' },
        h('label', { class: 'selector__check', htmlFor: porMi.id }, porMi, ed('porMi'))));
      return filas;
    }
    if (esBoton(b.type)) {
      const grupo = h('div', { class: 'editor-regla__iconos', role: 'radiogroup', 'aria-labelledby': `${pref}-icono` },
        ['', ...ICONOS_BOTON].map((nombreIcono) => {
          const marcado = (d.icono ?? '') === nombreIcono;
          const r = h('button', { type: 'button', role: 'radio', class: 'editor-regla__icono', 'aria-checked': String(marcado),
            tabIndex: marcado ? 0 : -1, 'aria-label': nombreIcono || ed('sinIcono'), title: nombreIcono || ed('sinIcono'),
            onClick: () => cambiar('icono', nombreIcono, true),
            onKeydown: (e) => moverRadio(e, grupo) }, nombreIcono ? icono(nombreIcono) : h('span', { class: 'editor-regla__sin-icono', 'aria-hidden': 'true' }, '—'));
          r.dataset.foco = `t-icono-${nombreIcono}`;
          return r;
        }));
      return [h('div', { class: 'editor-regla__control' }, h('span', { class: 'editor-regla__rotulo', id: `${pref}-icono` }, ed('icono')), grupo)];
    }
    if (b.type === 'programado') {
      const filas = [
        campo(ed('frecuencia'), selector([['diaria', ed('diaria')], ['semanal', ed('semanal')], ['mensual', ed('mensual')]], d.frecuencia, (v) => {
          d.frecuencia = v;
          if (v === 'semanal' && !Array.isArray(d.dias)) d.dias = [1];
          if (v === 'mensual' && d.dia == null) d.dia = 1;
          cambio(true);
        }), { clave: 't-frecuencia' }),
      ];
      if (d.frecuencia === 'semanal') {
        const dias = new Set(d.dias ?? []);
        filas.push(h('fieldset', { class: 'editor-regla__control editor-regla__dias' },
          h('legend', {}, ed('diasSemana')),
          [1, 2, 3, 4, 5, 6, 7].map((n) => {
            const c = h('input', { type: 'checkbox', class: 'editor-regla__dia-casilla', id: `${pref}-dia-${n}`, checked: dias.has(n),
              onChange: (e) => {
                const s = new Set(d.dias ?? []);
                if (e.currentTarget.checked) s.add(n); else s.delete(n);
                d.dias = [...s].sort((x, y) => x - y);
                cambio();
              } });
            c.dataset.foco = `t-dia-${n}`;
            return h('label', { class: 'editor-regla__dia', htmlFor: c.id, title: t(`regla.dias.${n}`) }, c,
              h('span', { 'aria-hidden': 'true' }, t(`regla.diasCortos.${n}`)), h('span', { class: 'solo-lectores' }, t(`regla.dias.${n}`)));
          })));
      }
      if (d.frecuencia === 'mensual') {
        filas.push(campo(ed('diaMes'), numero(d.dia, 1, 31, (v) => cambiar('dia', v)), { clave: 't-dia', ayuda: ed('diaMesAyuda') }));
      }
      filas.push(campo(ed('hora'), hora(d.hora, (v) => cambiar('hora', v)), { clave: 't-hora' }));
      return filas;
    }
    // vencimiento
    return [
      campo(ed('cantidad'), numero(d.cantidad, 0, 365, (v) => cambiar('cantidad', v)), { clave: 't-cantidad' }),
      campo(ed('unidad'), selector([['dias', ed('dias')], ['horas', ed('horas')]], d.unidad, (v) => cambiar('unidad', v)), { clave: 't-unidad' }),
      campo(ed('momento'), selector([['antes', ed('antes')], ['despues', ed('despues')]], d.cuando, (v) => cambiar('cuando', v)), { clave: 't-cuando' }),
      campo(ed('listaVence'), selector(conBorrada(opcionesListas(ed('cualquierLista')), d.listId, t('regla.frase.listaBorrada')), d.listId,
        (v) => cambiar('listId', v)), { clave: 't-lista' }),
    ];
  }

  function moverRadio(e, grupo) {
    const radios = [...grupo.querySelectorAll('[role=radio]')];
    const i = radios.indexOf(e.currentTarget);
    const paso = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
    if (!paso) return;
    e.preventDefault();
    radios[(i + paso + radios.length) % radios.length].click();
  }

  // ---------- "…entonces" ----------
  function camposAccion(a, i) {
    const ed = (k) => t(`automatizacion.editor.${k}`);
    const fijar = (k, v, repintar = false) => { a[k] = v; cambio(repintar); };
    const c = (etq, control, k, extra) => campo(etq, control, { clave: `a${i}-${k}`, ...extra });
    const selLista = (k = 'listId') => c(ed('lista'), selector(conBorrada(opcionesListas(ed('elegirLista')), a[k], t('regla.frase.listaBorrada')), a[k],
      (v) => fijar(k, v)), k);
    switch (a.tipo) {
      case 'mover': return [selLista(), c(ed('posicion'), selector([['abajo', ed('abajo')], ['arriba', ed('arriba')]], a.arriba ? 'arriba' : 'abajo',
        (v) => fijar('arriba', v === 'arriba')), 'pos')];
      case 'marcar_hecho': return [c(ed('estado'), selector([['si', ed('hecha')], ['no', ed('noHecha')]], a.valor === false ? 'no' : 'si',
        (v) => fijar('valor', v === 'si')), 'valor')];
      case 'fijar_vencimiento': return [c(ed('enDias'), numero(a.dias, 0, 365, (v) => fijar('dias', v)), 'dias'),
        c(ed('hora'), hora(a.hora, (v) => fijar('hora', v)), 'hora')];
      case 'agregar_etiqueta': case 'quitar_etiqueta':
        return [c(ed('etiqueta'), selector(conBorrada([['', ed('elegirEtiqueta'), { disabled: true }],
          ...etiquetas().map((l) => [String(l.id), l.name || nombreColor(l.color)])], a.labelId, t('regla.frase.etiquetaBorrada')), a.labelId,
        (v) => fijar('labelId', v)), 'etiqueta')];
      case 'agregar_miembro': case 'quitar_miembro':
        return [c(ed('miembro'), selector(conBorrada([['', ed('elegirMiembro'), { disabled: true }],
          ...(b.type === 'regla' || esBoton(b.type) ? [['@actor', esBoton(b.type) ? ed('actorBoton') : ed('actor')]] : []),
          ...miembros().map((u) => [String(u.id), u.name || u.username])], a.userId, t('regla.frase.usuarioBorrado')), a.userId,
        (v) => fijar('userId', v)), 'miembro')];
      case 'comentar':
        return [c(ed('texto'), h('textarea', { rows: 2, maxLength: 5000, value: a.texto ?? '', onInput: (e) => fijar('texto', e.currentTarget.value) }),
          'texto', { ayuda: ed('plantillaAyuda'), clase: 'editor-regla__control--ancho' })];
      case 'agregar_checklist':
        return [c(ed('nombreChecklist'), h('input', { type: 'text', maxLength: 128, value: a.nombre ?? '', autocomplete: 'off',
          onInput: (e) => fijar('nombre', e.currentTarget.value) }), 'nombre'),
        c(ed('items'), h('textarea', { rows: 3, value: (a.items ?? []).join('\n'),
          onInput: (e) => fijar('items', e.currentTarget.value.split('\n').slice(0, 50)) }), 'items', { clase: 'editor-regla__control--ancho' })];
      case 'crear_tarjeta':
        return [selLista(), c(ed('nombreTarjeta'), h('input', { type: 'text', maxLength: 1024, value: a.nombre ?? '', autocomplete: 'off',
          onInput: (e) => fijar('nombre', e.currentTarget.value) }), 'nombre', { ayuda: ed('plantillaAyuda') })];
      case 'ordenar_lista':
        return [selLista(),
          c(ed('campo'), selector([['name', ed('campoNombre')], ['dueDate', ed('campoVence')], ['createdAt', ed('campoCreada')]], a.fieldName,
            (v) => fijar('fieldName', v)), 'campo'),
          c(ed('orden'), selector([['asc', ed('asc')], ['desc', ed('desc')]], a.order ?? 'asc', (v) => fijar('order', v)), 'orden')];
      case 'seguir': return [h('p', { class: 'editor-regla__ayuda' }, ed('seguirAyuda'))];
      default: return [];
    }
  }

  function filaAccion(a, i, total) {
    const ed = (k, p) => t(`automatizacion.editor.${k}`, p);
    const n = i + 1;
    const mover = (delta) => {
      const j = i + delta;
      [b.actions[i], b.actions[j]] = [b.actions[j], b.actions[i]];
      cambio(true, `a${j}-${delta < 0 ? 'subir' : 'bajar'}`);
    };
    const boton = (etq, ic, accion, clave, deshabilitado = false) => {
      const x = h('button', { type: 'button', class: 'boton-icono editor-regla__mini', 'aria-label': etq, title: etq, disabled: deshabilitado, onClick: accion }, icono(ic));
      x.dataset.foco = clave;
      return x;
    };
    const idN = `${pref}-a${i}-n`;
    const idNombre = `${pref}-a${i}-nombre`;
    return h('li', { class: 'editor-regla__accion', role: 'group', 'aria-labelledby': `${idN} ${idNombre}` },
      h('div', { class: 'editor-regla__accion-cabeza' },
        h('span', { class: 'editor-regla__numero-accion', 'aria-hidden': 'true' }, String(n)),
        h('span', { class: 'solo-lectores', id: idN }, ed('accionN', { n })),
        h('strong', { class: 'editor-regla__accion-nombre', id: idNombre }, t(`automatizacion.tipoAccion.${a.tipo}`)),
        h('span', { class: 'editor-regla__accion-botones' },
          boton(ed('subir', { n }), 'arrow-up', () => mover(-1), `a${i}-subir`, i === 0),
          boton(ed('bajar', { n }), 'arrow-down', () => mover(1), `a${i}-bajar`, i === total - 1),
          boton(ed('quitar', { n }), 'x', () => {
            b.actions.splice(i, 1);
            cambio(true, b.actions.length ? `a${Math.min(i, b.actions.length - 1)}-quitar` : 'agregar');
          }, `a${i}-quitar`))),
      h('div', { class: 'editor-regla__filas' }, camposAccion(a, i)));
  }

  function pintarAgregar() {
    if (b.actions.length >= MAX_ACCIONES) {
      agregar.replaceChildren(h('p', { class: 'editor-regla__ayuda' }, t('automatizacion.editor.maxAcciones')));
      return;
    }
    const sel = h('select', { class: 'selector__campo editor-regla__agregar-select', id: `${pref}-agregar`, 'aria-label': t('automatizacion.editor.agregarAccion'),
      onChange: (e) => {
        const tipoAccion = e.currentTarget.value;
        if (!tipoAccion) return;
        b.actions.push(accionNueva(tipoAccion));
        cambio(true, `a${b.actions.length - 1}-primero`);
      } },
    h('option', { value: '', selected: true }, t('automatizacion.editor.agregarAccion')),
    accionesPermitidas(b.type).map((x) => h('option', { value: x }, t(`automatizacion.tipoAccion.${x}`))));
    sel.dataset.foco = 'agregar';
    agregar.replaceChildren(icono('plus'), sel);
  }

  // ---------- pintado ----------
  function pintarFrase() {
    frase.textContent = fraseRegla({ ...b, name: b.name }, estado());
    if (mostrarErrores) pintarErrores(reglaValida({ ...limpiarRegla(b), name: nombreFinal(b, estado()) }));
  }

  function pintarErrores(lista) {
    errores.hidden = !lista.length;
    errores.replaceChildren(...(lista.length ? [h('p', { class: 'editor-regla__errores-titulo' }, icono('circle-alert'), t('automatizacion.editor.errores')),
      h('ul', {}, lista.map((k) => h('li', {}, t(k))))] : []));
  }

  function pintar(foco = null) {
    const activo = foco ?? (el.contains(document.activeElement) ? document.activeElement?.dataset?.foco : null);
    cuerpoCuando.replaceChildren(...filasCuando());
    cuerpoAcciones.replaceChildren(...b.actions.map((a, i) => filaAccion(a, i, b.actions.length)));
    pintarAgregar();
    pintarFrase();
    if (activo) {
      const objetivo = activo.endsWith('-primero')
        ? cuerpoAcciones.children[Number(activo.slice(1, -'-primero'.length))]?.querySelector('select, input, textarea, button:not(.editor-regla__mini)')
          ?? cuerpoAcciones.children[Number(activo.slice(1, -'-primero'.length))]?.querySelector('button')
        : el.querySelector(`[data-foco="${CSS.escape(activo)}"]`);
      const destino = objetivo && !objetivo.disabled ? objetivo : el.querySelector('[data-foco="agregar"]') ?? guardar;
      destino?.focus();
    }
  }

  function cambio(repintar = false, foco = null) {
    if (repintar) pintar(foco); else pintarFrase();
  }

  async function enviar() {
    if (guardando) return;
    const limpia = limpiarRegla(b);
    const final = { ...limpia, name: nombreFinal(b, estado()) };
    const lista = reglaValida(final);
    mostrarErrores = true;
    pintarErrores(lista);
    if (lista.length) {
      if (lista.includes('regla.error.sinNombre')) nombre.focus(); else errores.focus();
      return;
    }
    guardando = true;
    guardar.disabled = true;
    try {
      const cuerpo = { name: final.name, trigger: final.trigger, actions: final.actions };
      const r = regla
        ? await pedir('PATCH', `/api/x/rules/${enc(regla.id)}`, cuerpo)
        : await pedir('POST', `/api/x/boards/${enc(boardId)}/rules`, { type: final.type, ...cuerpo });
      if (r?.item) store.upsert('xRules', r.item);
      alGuardar?.(r?.item ?? null);
    } catch (e) {
      console.error(e);
      const clave = e?.code === 'E_RULE_LIMIT' ? 'regla.error.limite' : e?.status === 400 ? 'regla.error.servidor' : null;
      const problemas = e?.status === 400 ? (e.problems ?? []).map(problemaLegible) : [];
      errores.hidden = false;
      errores.replaceChildren(h('p', { class: 'editor-regla__errores-titulo' }, icono('circle-alert'), clave ? t(clave) : mensajeError(e)),
        problemas.length ? h('p', {}, t('regla.error.campos')) : null,
        problemas.length ? h('ul', {}, problemas.map((p) => h('li', {}, p))) : null);
      errores.focus();
    } finally {
      guardando = false;
      guardar.disabled = false;
    }
  }

  pintar();
  return {
    el,
    sucio: () => !guardando && JSON.stringify(limpiarRegla(b)) !== firmaOriginal,
    enfocar: () => (regla ? nombre : (b.type === 'regla' ? el.querySelector('[data-foco="t-evento"]') : nombre))?.focus(),
  };
}
