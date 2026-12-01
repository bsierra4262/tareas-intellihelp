// Checklists de la tarjeta: una sección por lista de tareas (taskList), con barra de progreso (lima al 100 %),
// "ocultar hechos", "mostrar en el frente" y sus ítems. Cada ítem: casilla, nombre editable, responsable
// (assigneeUserId de Planka) y vencimiento (PATCH /api/x/tasks/:id {dueDate}, extensión propia).
// Los ítems se arrastran (SortableJS, por el asa) dentro de una checklist y entre las de la misma tarjeta; sin
// arrastrar: Alt+↑/↓ en el ítem y el menú del ítem (Subir, Bajar, Mover a…).
// Un ítem vinculado a otra tarjeta (linkedCardId) es un enlace a ella (con su nombre y su lista) y sólo se puede mover
// (como en el servidor); su casilla sigue el isDueCompleted de esa tarjeta. "Convertir en tarjeta" (Task 27, decisión 8)
// arma uno así sin endpoint propio: crea la tarjeta, crea el ítem vinculado en la misma posición y borra el original.
// Lo puro (tareasDeLista, progreso, posicionDestino, vencimientoTarea) se prueba en node.
import Sortable from '../../../vendor/sortablejs-1.15.6/sortable.esm.js';
import { h, icono, reconciliar } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { posicionEntre } from '../../nucleo/posiciones.js';
import { porPosicion, estadoVencimiento, listasVisibles } from '../../nucleo/selectores.js';
import { avatar } from '../../componentes/avatar.js';
import { abrirMenu } from '../../componentes/menu.js';
import { abrirPopover } from '../../componentes/popover.js';
import { confirmar } from '../../componentes/confirmar.js';
import { abrirSelectorUsuarios } from '../../componentes/selector_usuarios.js';
import { abrirSelectorFecha } from '../../componentes/selector_fecha.js';
import { editarEnLugar, idTemporal, esTemporal, mensajeError } from '../tablero/lista.js';
import { empezarArrastre, terminarArrastre, alTerminarArrastre, opcionesBase } from '../tablero/arrastre.js';
import { miembrosTablero } from './miembros.js';
import { textoFecha } from './fechas.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const nombreDe = (u) => u?.name || u?.username || '';
const MAX_NOMBRE_LISTA = 128;
const MAX_NOMBRE_TAREA = 1024;

// ---------------------------------------------------------------------------------------------------------------
// Puro

/** Checklists de la tarjeta, por posición. */
export function listasDeTarjeta(estado, cardId) {
  return valores(estado, 'taskLists').filter((tl) => tl.cardId === cardId).sort(porPosicion);
}

/** Ítems de la checklist, por posición. */
export function tareasDeLista(estado, taskListId) {
  return valores(estado, 'tasks').filter((x) => x.taskListId === taskListId).sort(porPosicion);
}

/** {hechas, total, porcentaje (entero), completa}. */
export function progreso(tareas) {
  const total = tareas.length;
  const hechas = tareas.filter((x) => x.isCompleted).length;
  return { hechas, total, porcentaje: total ? Math.round((hechas / total) * 100) : 0, completa: total > 0 && hechas === total };
}

/**
 * Posición para dejar un ítem en `indice` entre los visibles de la checklist destino. `todas`: los ítems del destino
 * por posición, sin el que se mueve; `visibles`: ids que se ven (con "ocultar hechos" faltan los hechos), sin el que
 * se mueve. Queda justo después del visible de arriba (o antes del primero visible), sin saltar a los ocultos.
 */
export function posicionDestino(todas, visibles, indice) {
  const pos = (id) => todas.findIndex((x) => x.id === id);
  let i;
  if (indice > 0 && visibles[indice - 1] != null) i = pos(visibles[indice - 1]) + 1;
  else if (visibles[indice] != null) i = pos(visibles[indice]);
  else i = todas.length;
  if (i < 0) i = todas.length;
  return posicionEntre(todas[i - 1]?.position ?? null, todas[i]?.position ?? null);
}

/** Estado del vencimiento de un ítem ('hecho' | 'vencido' | 'pronto' | 'futuro' | null), como el de las tarjetas. */
export function vencimientoTarea(tarea, xTask, ahora = new Date()) {
  return estadoVencimiento({ dueDate: xTask?.dueDate ?? null, isDueCompleted: !!tarea.isCompleted }, ahora);
}

/**
 * Lo que muestra un ítem vinculado: {nombre, lista (nombre de la lista de la tarjeta, o null), hecha}. Con la tarjeta
 * en el store, su nombre y su isDueCompleted; si no (es de otro tablero y no está cargada), lo del ítem. Pura.
 */
export function tareaVinculada(estado, tarea) {
  const card = estado.cards?.get(String(tarea.linkedCardId)) ?? null;
  if (!card) return { nombre: tarea.name ?? t('checklist.vinculada'), lista: null, hecha: !!tarea.isCompleted };
  return { nombre: card.name ?? '', lista: estado.lists?.get(card.listId)?.name ?? null, hecha: !!card.isDueCompleted };
}

// ---------------------------------------------------------------------------------------------------------------
// Escrituras

/**
 * Convierte el ítem en una tarjeta al final de `lista` (decisión 8, sólo rutas de Planka): POST de la tarjeta con el
 * nombre y el vencimiento del ítem, POST del responsable como miembro de la tarjeta (si es miembro del tablero de
 * `lista`; un 404/409 del servidor se ignora), POST de un ítem con linkedCardId en la misma checklist y posición, y
 * DELETE del original. Si algo falla a mitad, se avisa y queda lo que ya se hizo (la tarjeta existe). Devuelve el id
 * del ítem vinculado nuevo, o null si no terminó. `deps` para los tests.
 */
export async function convertirEnTarjeta(ctx, tarea, lista, deps = { pedir, avisar }) {
  const { store } = ctx;
  const enLista = valores(store.estado, 'cards').filter((c) => c.listId === lista.id && c.position != null);
  const position = posicionEntre(enLista.sort(porPosicion).at(-1)?.position ?? null, null);
  const board = store.estado.boards?.get(String(lista.boardId));
  let card = null;
  let vinculado = null;
  try {
    const cuerpo = { type: board?.defaultCardType ?? 'project', position, name: tarea.name ?? '' };
    const vence = store.estado.xTasks?.get(tarea.id)?.dueDate ?? null;
    if (vence) cuerpo.dueDate = vence;
    const r = await deps.pedir('POST', `/api/lists/${enc(lista.id)}/cards`, cuerpo);
    store.aplicar(r, 'cards');
    card = r.item;
    const responsable = tarea.assigneeUserId != null ? String(tarea.assigneeUserId) : null;
    if (responsable && valores(store.estado, 'boardMemberships')
      .some((m) => String(m.boardId) === String(lista.boardId) && String(m.userId) === responsable)) {
      try {
        const m = await deps.pedir('POST', `/api/cards/${enc(card.id)}/card-memberships`, { userId: responsable });
        store.aplicar(m, 'cardMemberships');
      } catch (e) {
        // 404: ya no es miembro del tablero; 409: ya era miembro. La tarjeta sigue igual.
        if (e?.status !== 404 && e?.status !== 409) throw e;
      }
    }
    const v = await deps.pedir('POST', `/api/task-lists/${enc(tarea.taskListId)}/tasks`,
      { position: tarea.position, linkedCardId: String(card.id) });
    store.aplicar(v, 'tasks');
    vinculado = String(v.item.id);
    await deps.pedir('DELETE', `/api/tasks/${enc(tarea.id)}`);
    store.lote(() => {
      store.quitar('tasks', tarea.id);
      store.quitar('xTasks', tarea.id);
    });
  } catch (e) {
    console.error(e);
    deps.avisar(card ? t('checklist.convertidaAMedias', { nombre: card.name ?? '' }) : mensajeError(e), { tipo: 'error' });
    return null;
  }
  deps.avisar(t('checklist.convertida', { nombre: card.name ?? '', lista: lista.name ?? '' }), { tipo: 'ok' });
  return vinculado;
}

/** PATCH /api/tasks/:id optimista. */
async function actualizarTarea(ctx, id, cambios) {
  const { store } = ctx;
  try {
    const r = await store.optimista('tasks', id, cambios, pedir('PATCH', `/api/tasks/${enc(id)}`, cambios));
    if (r?.item) store.upsert('tasks', r.item);
    return r;
  } catch (e) {
    console.error(e);
    ctx.error(e);
    throw e;
  }
}

/** PATCH /api/task-lists/:id optimista. */
async function actualizarLista(ctx, id, cambios) {
  const { store } = ctx;
  try {
    const r = await store.optimista('taskLists', id, cambios, pedir('PATCH', `/api/task-lists/${enc(id)}`, cambios));
    if (r?.item) store.upsert('taskLists', r.item);
    return r;
  } catch (e) {
    console.error(e);
    ctx.error(e);
    throw e;
  }
}

/** PATCH /api/x/tasks/:id {dueDate} optimista sobre xTasks. */
async function actualizarVencimiento(ctx, id, dueDate) {
  const { store } = ctx;
  if (!store.estado.xTasks?.has(id)) store.upsert('xTasks', { id, taskId: id, dueDate: null });
  try {
    const r = await store.optimista('xTasks', id, { dueDate }, pedir('PATCH', `/api/x/tasks/${enc(id)}`, { dueDate }));
    if (r?.item) store.upsert('xTasks', { ...r.item, id: String(r.item.id ?? id) });
    return r;
  } catch (e) {
    console.error(e);
    ctx.error(e);
    throw e;
  }
}

/** Crea un ítem al final de la checklist (fila provisoria hasta que responde el servidor). */
async function crearTarea(ctx, taskListId, name) {
  const { store } = ctx;
  const todas = tareasDeLista(store.estado, taskListId);
  const position = posicionEntre(todas.at(-1)?.position ?? null, null);
  const tmp = idTemporal();
  store.upsert('tasks', { id: tmp, taskListId, name, position, isCompleted: false, assigneeUserId: null, linkedCardId: null });
  try {
    const r = await pedir('POST', `/api/task-lists/${enc(taskListId)}/tasks`, { position, name, isCompleted: false });
    store.lote(() => {
      store.quitar('tasks', tmp);
      store.aplicar(r, 'tasks');
    });
  } catch (e) {
    store.quitar('tasks', tmp);
    console.error(e);
    ctx.error(e);
    throw e;
  }
}

async function borrarTarea(ctx, tarea) {
  const { store } = ctx;
  store.quitar('tasks', tarea.id);
  try {
    await pedir('DELETE', `/api/tasks/${enc(tarea.id)}`);
    store.quitar('xTasks', tarea.id);
  } catch (e) {
    if (e?.status === 404) return;
    store.upsert('tasks', tarea);
    console.error(e);
    ctx.error(e);
  }
}

async function borrarLista(ctx, lista) {
  const { store } = ctx;
  const tareas = tareasDeLista(store.estado, lista.id);
  store.lote(() => {
    store.quitar('taskLists', lista.id);
    for (const x of tareas) store.quitar('tasks', x.id);
  });
  try {
    await pedir('DELETE', `/api/task-lists/${enc(lista.id)}`);
  } catch (e) {
    if (e?.status === 404) return;
    store.lote(() => {
      store.upsert('taskLists', lista);
      for (const x of tareas) store.upsert('tasks', x);
    });
    console.error(e);
    ctx.error(e);
  }
}

/**
 * Mueve el ítem `id` a `taskListId`, en `indice` entre `visibles` (ids que se ven allí, sin él). Optimista.
 * Devuelve la promesa, o null si no cambia nada.
 */
function moverTarea(ctx, id, taskListId, indice, visibles) {
  const { store } = ctx;
  const tarea = store.estado.tasks.get(id);
  if (!tarea) return null;
  const todas = tareasDeLista(store.estado, taskListId).filter((x) => x.id !== id);
  const position = posicionDestino(todas, visibles, indice);
  const mismaLista = tarea.taskListId === taskListId;
  if (mismaLista) {
    // Misma checklist: si la posición nueva cae entre sus vecinos actuales, el orden no cambia.
    const antes = tareasDeLista(store.estado, taskListId);
    const i = antes.findIndex((x) => x.id === id);
    const arriba = antes[i - 1]?.position ?? -Infinity;
    const abajo = antes[i + 1]?.position ?? Infinity;
    if (position > arriba && position < abajo) return null;
  }
  const cambios = mismaLista ? { position } : { taskListId, position };
  return actualizarTarea(ctx, id, cambios).then(() => true, () => false);
}

// ---------------------------------------------------------------------------------------------------------------
// Nueva checklist

/** Popover para crear una checklist en la tarjeta. `alCrear(taskListId)` corre cuando ya está en el store. */
export function abrirNuevaChecklist(ancla, ctx, alCrear = null) {
  const { store, cardId } = ctx;
  const campo = h('input', { type: 'text', class: 'selector__campo', value: t('checklist.nombreDefecto'), maxLength: MAX_NOMBRE_LISTA,
    'aria-label': t('checklist.nombre'), required: true, autocomplete: 'off' });
  const error = h('p', { class: 'selector__error', role: 'alert', hidden: true });
  const crear = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('accion.agregar'));
  const form = h('form', { class: 'selector selector__form', onSubmit: async (e) => {
    e.preventDefault();
    const name = campo.value.replace(/\s+/g, ' ').trim();
    if (!name) { campo.focus(); return; }
    crear.disabled = true;
    const listas = listasDeTarjeta(store.estado, cardId);
    const position = posicionEntre(listas.at(-1)?.position ?? null, null);
    try {
      const r = await pedir('POST', `/api/cards/${enc(cardId)}/task-lists`, { position, name, showOnFrontOfCard: true });
      store.aplicar(r, 'taskLists');
      pop.cerrar();
      if (r?.item?.id != null) alCrear?.(String(r.item.id));
    } catch (err) {
      console.error(err);
      error.textContent = mensajeError(err);
      error.hidden = false;
      crear.disabled = false;
    }
  } },
  h('p', { class: 'selector__titulo' }, t('checklist.nueva')),
  h('label', { class: 'selector__etiqueta' }, t('checklist.nombre'), campo),
  error,
  h('div', { class: 'selector__botones' }, crear));
  const pop = abrirPopover(ancla, form, { etiqueta: t('checklist.nueva'), clase: 'popover--selector' });
  campo.focus();
  campo.select();
}

// ---------------------------------------------------------------------------------------------------------------
// Sección

/**
 * Las checklists de la tarjeta. Devuelve {el, pintar(estado, card, caps), destruir(), agregarItem(taskListId)}.
 */
export function crearChecklists(ctx) {
  const { store, cardId } = ctx;
  const el = h('div', { class: 'checklists' });
  const anuncio = h('div', { class: 'solo-lectores', 'aria-live': 'polite', 'aria-atomic': 'true' });
  const contenedor = h('div', { class: 'checklists__lista' });
  el.append(contenedor, anuncio);
  const secciones = new WeakMap(); // elemento → controlador
  const sortables = new Map(); // ul → Sortable
  let caps = { editar: false };
  let arrastrando = false;
  let pendientePintar = false;
  let destruido = false;

  const quitarAlSoltar = alTerminarArrastre(() => {
    if (pendientePintar && !destruido) pintarTodo();
  });

  function anunciar(texto) {
    anuncio.textContent = '';
    requestAnimationFrame(() => { anuncio.textContent = texto; });
  }

  function pintar(estado, card, nuevasCaps) {
    caps = nuevasCaps;
    pintarTodo();
  }

  function pintarTodo() {
    if (destruido) return;
    if (arrastrando) { pendientePintar = true; return; }
    pendientePintar = false;
    const listas = listasDeTarjeta(store.estado, cardId);
    reconciliar(contenedor, listas, (l) => l.id, (l) => {
      const s = crearSeccion(l);
      secciones.set(s.el, s);
      s.pintar(l);
      return s.el;
    }, (elS, l) => secciones.get(elS)?.pintar(l));
    sincronizarSortables();
  }

  function sincronizarSortables() {
    const quiero = caps.editar ? new Set(contenedor.querySelectorAll('.checklist__tareas')) : new Set();
    for (const [ul, s] of sortables) {
      if (!quiero.has(ul) || !ul.isConnected) { s.destroy(); sortables.delete(ul); }
    }
    for (const ul of quiero) {
      if (sortables.has(ul)) continue;
      sortables.set(ul, Sortable.create(ul, opcionesBase({
        group: `tareas-${cardId}`,
        draggable: '.tarea',
        handle: '.tarea__asa',
        // La copia que sigue al puntero va en la checklist: en <body> quedaría debajo del <dialog> (capa superior).
        fallbackOnBody: false,
        filter: '.tarea--pendiente',
        onStart: () => { arrastrando = true; empezarArrastre(); },
        onEnd: soltar,
      })));
    }
  }

  function soltar(evt) {
    const li = evt.item;
    const ul = li.parentElement;
    const taskListId = ul?.dataset.taskListId ?? null;
    const visibles = ul ? [...ul.children].filter((x) => x.dataset.taskId && x !== li).map((x) => x.dataset.taskId) : [];
    const indice = ul ? [...ul.children].filter((x) => x.dataset.taskId).indexOf(li) : -1;
    const cambio = taskListId && !(evt.from === evt.to && evt.oldIndex === evt.newIndex);
    queueMicrotask(() => {
      arrastrando = false;
      try {
        if (cambio) {
          const id = li.dataset.taskId;
          const p = moverTarea(ctx, id, taskListId, indice, visibles);
          p?.then((ok) => { if (ok) anunciarTarea(id); });
        }
      } catch (e) { console.error(e); }
      terminarArrastre();
      // Siempre: si no hubo cambio (o falló), el DOM vuelve al orden del store.
      pintarTodo();
    });
  }

  function anunciarTarea(id) {
    const tarea = store.estado.tasks.get(id);
    const lista = tarea && store.estado.taskLists.get(tarea.taskListId);
    if (!tarea || !lista) return;
    const ids = tareasDeLista(store.estado, lista.id).map((x) => x.id);
    anunciar(t('checklist.movido', { nombre: nombreTarea(tarea), lista: lista.name, posicion: ids.indexOf(id) + 1, total: ids.length }));
  }

  function nombreTarea(tarea) {
    if (tarea.linkedCardId != null) return tareaVinculada(store.estado, tarea).nombre;
    return tarea.name ?? '';
  }

  /** Alt+↑/↓ o el menú: sube o baja el ítem un lugar entre los visibles de su checklist. */
  function moverUnLugar(tarea, delta, ul) {
    const visibles = [...ul.children].filter((x) => x.dataset.taskId).map((x) => x.dataset.taskId);
    const i = visibles.indexOf(tarea.id);
    const nuevo = i + delta;
    if (i < 0 || nuevo < 0 || nuevo >= visibles.length) { anunciar(t('checklist.sinLugar')); return; }
    const sin = visibles.filter((x) => x !== tarea.id);
    const p = moverTarea(ctx, tarea.id, tarea.taskListId, nuevo, sin);
    if (!p) return;
    p.then((ok) => {
      if (!ok) return;
      anunciarTarea(tarea.id);
      requestAnimationFrame(() => contenedor.querySelector(`.tarea[data-task-id="${CSS.escape(tarea.id)}"] .tarea__menu`)?.focus());
    });
  }

  function moverAOtra(tarea, destino) {
    const todas = tareasDeLista(store.estado, destino.id);
    const visibles = (destino.hideCompletedTasks ? todas.filter((x) => !x.isCompleted) : todas).map((x) => x.id);
    moverTarea(ctx, tarea.id, destino.id, visibles.length, visibles)?.then((ok) => { if (ok) anunciarTarea(tarea.id); });
  }

  // ---------- una checklist ----------
  function crearSeccion(listaInicial) {
    let lista = listaInicial;
    let editandoNombre = false;
    let componiendo = false;
    let ocultarLocal = null; // quien lee: "ocultar hechos" sólo en esta vista (null = lo guardado en la checklist)
    const ocultando = () => (caps.editar ? !!lista.hideCompletedTasks : (ocultarLocal ?? !!lista.hideCompletedTasks));
    const filas = new WeakMap(); // li → controlador
    const titulo = h('h3', { class: 'detalle__seccion-titulo checklist__titulo' });
    const ocultar = h('button', { type: 'button', class: 'boton boton--chico checklist__ocultar', 'aria-pressed': 'false',
      onClick: () => {
        if (caps.editar) {
          actualizarLista(ctx, lista.id, { hideCompletedTasks: !lista.hideCompletedTasks }).catch(() => {});
        } else {
          ocultarLocal = !ocultando();
          pintarS(lista);
        }
      } });
    const menu = h('button', { type: 'button', class: 'boton-icono checklist__menu', 'aria-haspopup': 'menu',
      'aria-label': t('checklist.acciones'), title: t('checklist.acciones'), onClick: () => abrirMenuLista() }, icono('ellipsis'));
    const cabecera = h('div', { class: 'detalle__seccion-cabecera' },
      h('span', { class: 'detalle__seccion-icono' }, icono('list-checks')), titulo, ocultar, menu);
    const porcentaje = h('span', { class: 'checklist__porcentaje' });
    const relleno = h('div', { class: 'checklist__relleno' });
    const barra = h('div', { class: 'checklist__barra', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100' }, relleno);
    const progresoEl = h('div', { class: 'checklist__progreso' }, porcentaje, barra);
    const ul = h('ul', { class: 'checklist__tareas', role: 'list' });
    const ocultos = h('p', { class: 'checklist__ocultos', hidden: true });
    const botonAgregar = h('button', { type: 'button', class: 'boton boton--chico checklist__agregar', onClick: () => abrirComposer() },
      icono('plus'), t('checklist.agregarItem'));
    const composer = h('div', { class: 'checklist__composer' }, botonAgregar);
    const elS = h('div', { class: 'detalle__seccion checklist', role: 'group', 'data-task-list-id': lista.id }, cabecera, progresoEl, ul, ocultos, composer);

    function pintarS(l) {
      lista = l;
      elS.dataset.taskListId = l.id;
      ul.dataset.taskListId = l.id;
      elS.setAttribute('aria-label', l.name);
      if (!editandoNombre) {
        const conFoco = titulo.contains(document.activeElement);
        titulo.replaceChildren(caps.editar
          ? h('button', { type: 'button', class: 'checklist__nombre', title: t('checklist.renombrar'), onClick: () => renombrar() }, l.name)
          : h('span', { class: 'checklist__nombre checklist__nombre--fijo' }, l.name));
        if (conFoco) titulo.querySelector('button')?.focus();
      }
      const todas = tareasDeLista(store.estado, l.id);
      const p = progreso(todas);
      porcentaje.textContent = `${p.porcentaje} %`;
      relleno.style.setProperty('--progreso', `${p.porcentaje}%`);
      barra.classList.toggle('checklist__barra--completa', p.completa);
      barra.setAttribute('aria-valuenow', String(p.porcentaje));
      barra.setAttribute('aria-label', t('checklist.progreso', { nombre: l.name, hechas: p.hechas, total: p.total }));
      progresoEl.hidden = p.total === 0;
      // Quien edita cambia la preferencia guardada (para todos); quien lee, sólo su vista.
      const oculta = ocultando();
      ocultar.hidden = p.hechas === 0 && !oculta;
      ocultar.setAttribute('aria-pressed', String(oculta));
      ocultar.textContent = oculta ? t('checklist.mostrarHechos', { n: p.hechas }) : t('checklist.ocultarHechos');
      menu.hidden = !caps.editar;
      const visibles = oculta ? todas.filter((x) => !x.isCompleted) : todas;
      reconciliar(ul, visibles, (x) => x.id, (x) => {
        const f = crearFila(x);
        filas.set(f.el, f);
        f.pintar(x);
        return f.el;
      }, (elF, x) => filas.get(elF)?.pintar(x));
      const nOcultos = todas.length - visibles.length;
      ocultos.hidden = nOcultos === 0;
      ocultos.textContent = nOcultos ? plural('checklist.ocultos', nOcultos) : '';
      composer.hidden = !caps.editar;
      if (!caps.editar && componiendo) cerrarComposer(false);
    }

    function renombrar() {
      editandoNombre = true;
      editarEnLugar(titulo, {
        valor: lista.name, etiqueta: t('checklist.nombre'), maximo: MAX_NOMBRE_LISTA, clase: 'checklist__campo-nombre',
        guardar: (name) => { actualizarLista(ctx, lista.id, { name }).catch(() => {}); },
        alTerminar: () => {
          editandoNombre = false;
          pintarS(store.estado.taskLists.get(lista.id) ?? lista);
          titulo.querySelector('button')?.focus();
        },
      });
    }

    function abrirMenuLista() {
      abrirMenu(menu, [
        { tipo: 'radio', texto: t('checklist.enFrente'), marcado: !!lista.showOnFrontOfCard,
          accion: () => actualizarLista(ctx, lista.id, { showOnFrontOfCard: !lista.showOnFrontOfCard }).catch(() => {}) },
        { tipo: 'separador' },
        { texto: t('checklist.borrar'), icono: 'trash-2', peligro: true, accion: async () => {
          const n = tareasDeLista(store.estado, lista.id).length;
          const ok = await confirmar(n ? plural('checklist.confirmarBorrar', n, { nombre: lista.name }) : t('checklist.confirmarBorrarVacia', { nombre: lista.name }),
            { peligro: true, aceptar: t('accion.borrar') });
          if (!ok) return;
          // El foco (que volvió al menú de esta checklist) pasa a la vecina o, si no hay, al título de la tarjeta.
          const vecina = elS.previousElementSibling ?? elS.nextElementSibling;
          borrarLista(ctx, lista);
          requestAnimationFrame(() => {
            if (elS.isConnected) return;
            (vecina?.querySelector('.checklist__nombre') ?? document.querySelector('.modal--tarjeta .detalle__nombre'))?.focus();
          });
        } },
      ], { etiqueta: t('checklist.acciones') });
    }

    // ---------- composer ----------
    function abrirComposer() {
      if (componiendo || !caps.editar) return;
      componiendo = true;
      const campo = h('textarea', { class: 'checklist__campo', rows: 1, maxLength: MAX_NOMBRE_TAREA, 'aria-label': t('checklist.nuevoItem'),
        placeholder: t('checklist.nuevoItem') });
      const agregar = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('accion.agregar'));
      const cancelar = h('button', { type: 'button', class: 'boton boton--chico', onClick: () => cerrarComposer(true) }, t('accion.cancelar'));
      const form = h('form', { class: 'checklist__form', onSubmit: (e) => { e.preventDefault(); enviar(); } },
        campo, h('div', { class: 'checklist__form-botones' }, agregar, cancelar));
      function enviar() {
        const name = campo.value.replace(/\s+/g, ' ').trim();
        if (!name) { campo.focus(); return; }
        campo.value = '';
        crearTarea(ctx, lista.id, name).catch(() => {
          // No se pierde lo escrito: vuelve al campo si sigue abierto y vacío.
          if (campo.isConnected && !campo.value.trim()) campo.value = name;
        });
        campo.focus();
      }
      campo.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); enviar(); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrarComposer(true); }
      });
      composer.replaceChildren(form);
      campo.focus();
    }

    function cerrarComposer(enfocar) {
      componiendo = false;
      composer.replaceChildren(botonAgregar);
      if (enfocar) botonAgregar.focus();
    }

    // ---------- un ítem ----------
    function crearFila(tareaInicial) {
      let tarea = tareaInicial;
      let editando = false;
      let firmaNombre = '';
      let firmaVence = '';
      let firmaResponsable = '';
      const asa = h('span', { class: 'tarea__asa', 'aria-hidden': 'true', title: t('checklist.arrastrar') }, icono('grip-vertical'));
      const casilla = h('input', { type: 'checkbox', class: 'tarea__casilla', onChange: () => {
        actualizarTarea(ctx, tarea.id, { isCompleted: casilla.checked }).catch(() => { casilla.checked = !!store.estado.tasks.get(tarea.id)?.isCompleted; });
      } });
      const nombre = h('div', { class: 'tarea__nombre' });
      const vence = h('button', { type: 'button', class: 'tarea__vence', 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
        onClick: () => elegirVencimiento() });
      const venceFijo = h('span', { class: 'tarea__vence tarea__vence--fijo' });
      const responsable = h('button', { type: 'button', class: 'tarea__responsable', 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
        onClick: () => elegirResponsable() });
      const responsableFijo = h('span', { class: 'tarea__responsable tarea__responsable--fijo' });
      const menuT = h('button', { type: 'button', class: 'tarea__menu', 'aria-haspopup': 'menu', onClick: () => abrirMenuTarea() }, icono('ellipsis'));
      const elF = h('li', { class: 'tarea', 'data-task-id': tarea.id }, asa, casilla, nombre,
        h('span', { class: 'tarea__meta' }, vence, venceFijo, responsable, responsableFijo, menuT));
      elF.addEventListener('keydown', (e) => {
        if (!caps.editar || !e.altKey || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
        if (e.target.closest('textarea, input[type=text]')) return;
        e.preventDefault();
        moverUnLugar(tarea, e.key === 'ArrowUp' ? -1 : 1, ul);
      });

      function pintarF(x) {
        tarea = x;
        elF.dataset.taskId = x.id;
        const pendiente = esTemporal(x.id);
        const vinculada = x.linkedCardId != null;
        const enlace = vinculada ? tareaVinculada(store.estado, x) : null;
        const editable = caps.editar && !pendiente;
        const texto = nombreTarea(x);
        const hecha = enlace ? enlace.hecha : !!x.isCompleted;
        elF.classList.toggle('tarea--pendiente', pendiente);
        elF.classList.toggle('tarea--hecha', hecha);
        asa.hidden = !caps.editar;
        casilla.checked = hecha;
        casilla.disabled = !editable || vinculada;
        casilla.setAttribute('aria-label', texto);
        const nuevaFirmaNombre = JSON.stringify([vinculada, editable, texto, x.linkedCardId, enlace?.lista ?? null]);
        if (!editando && nuevaFirmaNombre !== firmaNombre) {
          firmaNombre = nuevaFirmaNombre;
          const conFoco = nombre.contains(document.activeElement);
          let nodo;
          if (vinculada) {
            nodo = h('a', { class: 'tarea__texto tarea__texto--vinculada', href: `/cards/${enc(x.linkedCardId)}` }, icono('link'), h('span', {}, texto),
              enlace.lista ? h('span', { class: 'tarea__lista' }, t('checklist.enLista', { lista: enlace.lista })) : null);
          } else if (editable) {
            nodo = h('button', { type: 'button', class: 'tarea__texto', title: t('checklist.renombrarItem'), onClick: () => renombrarTarea() }, texto);
          } else {
            nodo = h('span', { class: 'tarea__texto tarea__texto--fijo' }, texto);
          }
          nombre.replaceChildren(nodo);
          if (conFoco) nombre.querySelector('button, a')?.focus();
        }
        // Vencimiento
        const xTask = store.estado.xTasks?.get(x.id);
        const fecha = xTask?.dueDate ?? null;
        const situacion = vencimientoTarea(x, xTask);
        const textoVence = fecha ? textoFecha(fecha) : '';
        vence.hidden = !editable || vinculada;
        venceFijo.hidden = !vence.hidden || !fecha;
        const nuevaFirmaVence = JSON.stringify([fecha, situacion, textoVence]);
        if (nuevaFirmaVence !== firmaVence) {
          firmaVence = nuevaFirmaVence;
          pintarVence(fecha, situacion, textoVence);
        }
        // Responsable
        const u = x.assigneeUserId != null ? store.estado.users?.get(String(x.assigneeUserId)) : null;
        responsable.hidden = !editable || vinculada;
        responsableFijo.hidden = !responsable.hidden || !u;
        const nuevaFirmaResponsable = JSON.stringify(u ? [u.id, nombreDe(u), u.avatar?.url ?? null] : null);
        if (nuevaFirmaResponsable !== firmaResponsable) {
          firmaResponsable = nuevaFirmaResponsable;
          pintarResponsable(u);
        }
        menuT.hidden = !editable;
        menuT.setAttribute('aria-label', t('checklist.accionesItem', { nombre: texto }));
        menuT.title = t('checklist.accionesItem', { nombre: texto });
        menuT.setAttribute('aria-keyshortcuts', 'Alt+ArrowUp Alt+ArrowDown');
      }

      function pintarVence(fecha, situacion, textoVence) {
        for (const v of [vence, venceFijo]) {
          v.className = ['tarea__vence', v === venceFijo && 'tarea__vence--fijo', fecha && 'tarea__vence--con', situacion && `tarea__vence--${situacion}`]
            .filter(Boolean).join(' ');
        }
        vence.replaceChildren(...[icono('clock'), fecha ? h('span', {}, textoVence) : null].filter(Boolean));
        venceFijo.replaceChildren(icono('clock'), h('span', {}, textoVence));
        const estadoTexto = situacion && situacion !== 'futuro' ? ` (${t(`fechas.estado.${situacion}`)})` : '';
        vence.setAttribute('aria-label', fecha ? t('checklist.venceEl', { fecha: textoVence }) + estadoTexto : t('checklist.ponerVencimiento'));
        vence.title = vence.getAttribute('aria-label');
        venceFijo.title = fecha ? t('checklist.venceEl', { fecha: textoVence }) + estadoTexto : '';
      }

      function pintarResponsable(u) {
        responsable.classList.toggle('tarea__responsable--con', !!u);
        responsable.replaceChildren(u ? avatar(u, { tamano: 'chico' }) : icono('user'));
        responsableFijo.replaceChildren(u ? avatar(u, { tamano: 'chico', etiqueta: t('checklist.responsableEs', { nombre: nombreDe(u) }) }) : '');
        responsable.setAttribute('aria-label', u ? t('checklist.responsableEs', { nombre: nombreDe(u) }) : t('checklist.asignar'));
        responsable.title = responsable.getAttribute('aria-label');
      }

      function renombrarTarea() {
        editando = true;
        firmaNombre = ''; // editarEnLugar reemplaza el nombre: al terminar se vuelve a armar
        editarEnLugar(nombre, {
          valor: tarea.name ?? '', etiqueta: t('checklist.nombreItem'), maximo: MAX_NOMBRE_TAREA, clase: 'tarea__campo',
          guardar: (name) => { actualizarTarea(ctx, tarea.id, { name }).catch(() => {}); },
          alTerminar: () => {
            editando = false;
            const actual = store.estado.tasks.get(tarea.id);
            if (actual) pintarF(actual);
            nombre.querySelector('button')?.focus();
          },
        });
      }

      function elegirVencimiento() {
        const fecha = store.estado.xTasks?.get(tarea.id)?.dueDate ?? null;
        abrirSelectorFecha(vence, {
          vencimiento: fecha, hecho: !!tarea.isCompleted, conInicio: false,
          alGuardar: async ({ vencimiento, hecho }) => {
            const mismo = (fecha ? new Date(fecha).getTime() : null) === (vencimiento ? new Date(vencimiento).getTime() : null);
            const id = tarea.id;
            if (!mismo) await actualizarVencimiento(ctx, id, vencimiento);
            // "Hecho" del selector = el ítem tildado (sólo cuando queda una fecha: "Quitar" no lo destilda).
            if (vencimiento && !!hecho !== !!store.estado.tasks.get(id)?.isCompleted) {
              try {
                await actualizarTarea(ctx, id, { isCompleted: !!hecho });
              } catch (e) {
                // Sin estado a medias: la fecha vuelve a la de antes.
                if (!mismo) await actualizarVencimiento(ctx, id, fecha).catch(() => {});
                throw e;
              }
            }
          },
        });
      }

      function elegirResponsable() {
        let quitar = null;
        const sel = abrirSelectorUsuarios(responsable, {
          titulo: t('checklist.responsable'),
          usuarios: () => miembrosTablero(store.estado, ctx.boardId()),
          marcados: () => new Set([store.estado.tasks.get(tarea.id)?.assigneeUserId].filter((v) => v != null).map(String)),
          alAlternar: (u, marcar) => {
            sel.cerrar();
            actualizarTarea(ctx, tarea.id, { assigneeUserId: marcar ? u.id : null }).catch(() => {});
          },
          vacio: t('detalle.sinMiembrosTablero'),
          alCerrar: () => quitar?.(),
        });
        quitar = store.suscribir(() => sel.refrescar());
      }

      /** Listas del tablero de la tarjeta que reciben la tarjeta nueva. */
      const destinosTarjeta = () => listasVisibles(store.estado, ctx.boardId());

      function abrirMenuTarea() {
        const otras = listasDeTarjeta(store.estado, cardId).filter((l) => l.id !== tarea.taskListId);
        abrirMenu(menuT, [
          { texto: t('checklist.subir'), icono: 'arrow-up', atajo: 'Alt+↑', accion: () => moverUnLugar(tarea, -1, ul) },
          { texto: t('checklist.bajar'), icono: 'arrow-down', atajo: 'Alt+↓', accion: () => moverUnLugar(tarea, 1, ul) },
          otras.length ? { tipo: 'grupo', texto: t('checklist.moverA'),
            items: otras.map((l) => ({ texto: l.name, icono: 'list-checks', accion: () => moverAOtra(tarea, l) })) } : null,
          // Decisión 8 (Task 27): el ítem pasa a ser una tarjeta de la lista elegida y queda vinculado a ella.
          tarea.linkedCardId == null && destinosTarjeta().length ? { tipo: 'grupo', texto: t('checklist.convertirEn'),
            items: destinosTarjeta().map((l) => ({ texto: l.name, icono: 'kanban', accion: () => {
              convertirEnTarjeta(ctx, tarea, l).then((nuevo) => {
                // La fila original se fue: el foco pasa al ítem vinculado que la reemplaza.
                if (nuevo) requestAnimationFrame(() => ul.querySelector(`.tarea[data-task-id="${CSS.escape(nuevo)}"] .tarea__texto`)?.focus());
              });
            } })) } : null,
          { tipo: 'separador' },
          { texto: t('checklist.borrarItem'), icono: 'trash-2', peligro: true, accion: () => {
            const vecino = elF.nextElementSibling ?? elF.previousElementSibling;
            borrarTarea(ctx, tarea);
            avisar(t('checklist.itemBorrado'), { tipo: 'ok' });
            requestAnimationFrame(() => (vecino?.querySelector('.tarea__menu:not([hidden]), .tarea__texto') ?? botonAgregar).focus());
          } },
        ], { etiqueta: t('checklist.accionesItem', { nombre: nombreTarea(tarea) }) });
      }

      return { el: elF, pintar: pintarF };
    }

    return { el: elS, pintar: pintarS, abrirComposer };
  }

  /** Abre el "Agregar ítem" de la checklist `taskListId` (p. ej. recién creada). */
  function agregarItem(taskListId) {
    pintarTodo();
    const elS = contenedor.querySelector(`.checklist[data-task-list-id="${CSS.escape(String(taskListId))}"]`);
    if (elS) {
      secciones.get(elS)?.abrirComposer();
      elS.scrollIntoView?.({ block: 'nearest' });
    }
  }

  function destruir() {
    destruido = true;
    quitarAlSoltar();
    for (const s of sortables.values()) s.destroy();
    sortables.clear();
    if (arrastrando) { arrastrando = false; terminarArrastre(); }
  }

  return { el, pintar, destruir, agregarItem };
}
