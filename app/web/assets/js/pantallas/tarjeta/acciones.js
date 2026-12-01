// Acciones de la tarjeta: cronómetro, archivar / papelera (con Deshacer), y los diálogos Copiar y Mover.
//
// - Cronómetro: `card.stopwatch = {startedAt: ISO|null, total: segundos}` (Planka). Lo puro (tiempoCronometro,
//   iniciar, pausar, reiniciar, formatearDuracion) está arriba y se prueba en test/js/cronometro.test.js.
// - Archivar / papelera: PATCH /api/cards/:id {listId: <lista de sistema>}; el servidor guarda prevListId, y
//   restaurar vuelve a esa lista (o a la primera visible si ya no existe).
// - Copiar y Mover: un diálogo con espacio → tablero → lista → posición. Copiar = POST /api/cards/:id/duplicate
//   {boardId, listId, position, name} (el servidor ya resuelve el otro tablero); Mover = PATCH /api/cards/:id
//   {boardId?, listId, position}. Entre tableros el servidor re-crea las etiquetas por nombre y quita los miembros
//   que no son del tablero destino: el diálogo lo avisa antes de confirmar.
// - Crear espejo en… (Task 27): el mismo diálogo, modo 'espejo' = POST /api/x/cards/:id/mirrors {boardId, listId,
//   position}; la tarjeta no cambia y aparece también en esa lista (ver pantallas/tablero/espejos.js).
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { registrarAtajo } from '../../nucleo/atajos.js';
import { listasVisibles, listaDeSistema, tarjetasDeLista, porPosicion, miembrosDeTarjeta, etiquetasDeTarjeta } from '../../nucleo/selectores.js';
import { posicionParaIndice } from '../../nucleo/posiciones.js';
import { abrirModal } from '../../componentes/modal.js';
import { mensajeError } from '../tablero/lista.js';
import { crearEspejo } from '../tablero/espejos.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

// ---------- cronómetro (puro) ----------

/** Parsea un ISO; sin zona ('2026-11-30T10:00:00') se toma como UTC, no como hora local del navegador. */
export function parsearIso(texto) {
  const s = String(texto ?? '');
  return Date.parse(/^\d{4}-\d\d-\d\dT[\d:.]+$/.test(s) ? `${s}Z` : s);
}

function segundosDesde(desde, ahora) {
  const ms = ahora.getTime() - parsearIso(desde);
  return Number.isFinite(ms) ? Math.max(0, ms / 1000) : 0;
}

/** Segundos que marca el cronómetro en `ahora`: `total` más lo corrido desde `startedAt`. */
export function tiempoCronometro(stopwatch, ahora = new Date()) {
  if (!stopwatch) return 0;
  const total = Number(stopwatch.total);
  return (Number.isFinite(total) ? total : 0) + (stopwatch.startedAt ? segundosDesde(stopwatch.startedAt, ahora) : 0);
}

/** Lo arranca (si ya corre, queda igual). */
export function iniciar(stopwatch, ahora = new Date()) {
  if (stopwatch?.startedAt) return stopwatch;
  return { startedAt: ahora.toISOString(), total: Number(stopwatch?.total) || 0 };
}

/** Lo frena y suma lo corrido a `total` (segundos enteros). */
export function pausar(stopwatch, ahora = new Date()) {
  return { startedAt: null, total: Math.round(tiempoCronometro(stopwatch, ahora)) };
}

export const reiniciar = () => ({ startedAt: null, total: 0 });

/** ¿Se muestra el cronómetro? Corriendo o con tiempo acumulado (en cero y pausado = no hay). */
export const hayCronometro = (card) => !!card?.stopwatch && (!!card.stopwatch.startedAt || Number(card.stopwatch.total) > 0);

/** 3909 → '1:05:09'; 65 → '1:05'. */
export function formatearDuracion(segundos) {
  const s = Math.max(0, Math.floor(Number(segundos) || 0));
  const hh = Math.floor(s / 3600);
  const mm = Math.floor((s % 3600) / 60);
  const ss = s % 60;
  const dos = (n) => String(n).padStart(2, '0');
  return hh > 0 ? `${hh}:${dos(mm)}:${dos(ss)}` : `${mm}:${dos(ss)}`;
}

// ---------- destino (puro) ----------

/**
 * Posiciones posibles en una lista: 1 … n+1, sin contar `excluirId` (la tarjeta que se mueve). Cada una trae el
 * `position` que hay que mandar para que la tarjeta quede en ese lugar.
 */
export function opcionesPosicion(tarjetas, excluirId = null) {
  const posiciones = tarjetas.filter((c) => c.id !== excluirId).sort(porPosicion).map((c) => c.position);
  return Array.from({ length: posiciones.length + 1 }, (_, i) => ({ numero: i + 1, position: posicionParaIndice(posiciones, i) }));
}

/**
 * Qué cambia al llevar la tarjeta a otro tablero. Etiquetas: el servidor las empareja sólo por nombre exacto
 * (etiquetas_equivalentes; las sin nombre = '' caen todas en la primera sin nombre del destino) y crea las que
 * faltan. Miembros que no son del tablero destino: se quitan (al mover) o no se copian. Tareas asignadas a quien
 * no es miembro quedan sin responsable. Los campos personalizados del tablero viejo pasan a ser de la tarjeta.
 * `etiquetas` y `destinoEtiquetas`: nombres ('' = sin nombre); `destinoMiembros`: Set de ids;
 * `asignados`: ids de usuario de las tareas con responsable; `camposDelTablero`: ¿el tablero viejo tiene grupos?
 */
export function avisosDestino({ etiquetas, miembros, destinoEtiquetas, destinoMiembros, asignados = [], camposDelTablero = false }) {
  const tiene = new Set(destinoEtiquetas.map((n) => n ?? ''));
  return {
    etiquetasNuevas: [...new Set(etiquetas.map((n) => n ?? ''))].filter((n) => !tiene.has(n)),
    miembrosFuera: miembros.filter((u) => !destinoMiembros.has(u.id)).map((u) => u.name || u.username || ''),
    tareasSinResponsable: asignados.filter((id) => !destinoMiembros.has(id)).length,
    camposPropios: !!camposDelTablero,
  };
}

/** Tableros donde puedo editar. Con membresías cargadas en el store se decide; si no se sabe, se deja (se verifica al elegir). */
export function tablerosEditables(estado, tableros, userId, actualId = null) {
  const membresias = valores(estado, 'boardMemberships');
  return tableros.filter((b) => {
    if (b.id === actualId) return true;
    const delTablero = membresias.filter((m) => m.boardId === b.id);
    if (!delTablero.length) return true;
    return delTablero.some((m) => m.userId === userId && m.role === 'editor');
  });
}

/** Índice (0 = primera) en que arranca el selector de posición: copiar va al final; mover dentro de la lista se queda. */
export function indicePosicionInicial({ copiar, mismaLista, tarjetas, card }) {
  if (copiar || !mismaLista) return tarjetas.length;
  return tarjetas.filter((c) => c.id !== card.id && (c.position ?? 0) < (card.position ?? 0)).length;
}

// ---------- escrituras sobre la tarjeta ----------

/** PATCH /api/cards/:id optimista (`local` se ve ya; `cuerpo` es lo que se manda). Mezcla la respuesta. */
async function patchTarjeta(store, cardId, local, cuerpo, llamar = pedir) {
  const r = await store.optimista('cards', cardId, local, llamar('PATCH', `/api/cards/${enc(cardId)}`, cuerpo));
  if (r?.item) store.upsert('cards', { ...store.estado.cards.get(cardId), ...r.item });
  return r;
}

/**
 * Manda la tarjeta a la lista de sistema `tipo` ('archive' | 'trash'). Con aviso y Deshacer. Devuelve si pudo.
 * `deps` ({pedir, avisar}) existe para probarlo sin red.
 */
export async function mandarASistema(store, cardId, tipo, deps = {}) {
  const { pedir: llamar = pedir, avisar: decir = avisar } = deps;
  const card = store.estado.cards.get(cardId);
  const lista = card ? listaDeSistema(store.estado, card.boardId, tipo) : null;
  if (!card || !lista) {
    decir(t('acciones.sinListaSistema'), { tipo: 'error' });
    return false;
  }
  const previa = { listId: card.listId, position: card.position };
  try {
    await patchTarjeta(store, cardId, { listId: lista.id, position: null, prevListId: card.listId }, { listId: lista.id }, llamar);
  } catch (e) {
    console.error(e);
    decir(mensajeError(e), { tipo: 'error' });
    return false;
  }
  decir(t(tipo === 'archive' ? 'acciones.archivada' : 'acciones.enPapelera', { nombre: card.name }),
    { tipo: 'ok', deshacer: () => { restaurarTarjeta(store, cardId, previa, deps); } });
  return true;
}

/**
 * Saca la tarjeta del archivo o la papelera: vuelve a `previa.listId` / `prevListId`. Si esa lista es activa o
 * cerrada va en su posición de antes o al final; si es el archivo (papelera -> archivo) se manda tal cual, sin
 * posición. Si la lista ya no existe, a la primera visible del tablero.
 */
export async function restaurarTarjeta(store, cardId, previa = null, deps = {}) {
  const { pedir: llamar = pedir, avisar: decir = avisar } = deps;
  const estado = store.estado;
  const card = estado.cards.get(cardId);
  if (!card) return false;
  const visibles = listasVisibles(estado, card.boardId);
  const deseada = previa?.listId ?? card.prevListId ?? null;
  const dada = deseada != null ? estado.lists.get(deseada) : null;
  const lista = dada && dada.boardId === card.boardId && (dada.type === 'archive' || visibles.some((l) => l.id === dada.id))
    ? dada : visibles[0];
  if (!lista) {
    decir(t('acciones.sinLista'), { tipo: 'error' });
    return false;
  }
  let local; let cuerpo;
  if (lista.type === 'archive') {
    local = { listId: lista.id, position: null, prevListId: null };
    cuerpo = { listId: lista.id };
  } else {
    const posiciones = tarjetasDeLista(estado, lista.id).filter((c) => c.id !== cardId).map((c) => c.position);
    const position = previa?.listId === lista.id && previa.position != null
      ? previa.position : posicionParaIndice(posiciones, posiciones.length);
    local = { listId: lista.id, position, prevListId: null };
    cuerpo = { listId: lista.id, position };
  }
  try {
    await patchTarjeta(store, cardId, local, cuerpo, llamar);
  } catch (e) {
    console.error(e);
    decir(mensajeError(e), { tipo: 'error' });
    return false;
  }
  decir(t('acciones.restaurada', { nombre: card.name, lista: lista.type === 'archive' ? t('acciones.listaArchivo') : lista.name }), { tipo: 'ok' });
  return true;
}

export const estaEnSistema = (estado, card) => {
  const tipo = estado.lists?.get(card?.listId)?.type;
  return tipo === 'archive' || tipo === 'trash' ? tipo : null;
};

/** Archiva la tarjeta, o la restaura si ya estaba archivada o en la papelera. */
export function archivarOMostrar(store, cardId) {
  const card = store.estado.cards.get(cardId);
  if (!card) return Promise.resolve(false);
  return estaEnSistema(store.estado, card) ? restaurarTarjeta(store, cardId) : mandarASistema(store, cardId, 'archive');
}

/** Seguir o dejar de seguir (cualquier miembro del tablero, también quien sólo lee). */
export async function alternarSeguirTarjeta(store, cardId) {
  const card = store.estado.cards.get(cardId);
  if (!card) return;
  const isSubscribed = !card.isSubscribed;
  try {
    await patchTarjeta(store, cardId, { isSubscribed }, { isSubscribed });
    avisar(isSubscribed ? t('detalle.siguiendoAviso') : t('detalle.noSiguiendoAviso'), { tipo: 'ok' });
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
  }
}

/**
 * Atajos sobre la mini enfocada del tablero (ámbito 'tablero'): c archiva y s sigue. Los demás atajos de la
 * tarjeta (m, l, d, espacio, e) viven en el detalle: con la mini enfocada, Espacio y Enter abren la tarjeta.
 * Devuelve la función que los quita.
 */
export function registrarAtajosMini(lienzo, store) {
  const enfocada = () => {
    const li = document.activeElement?.closest?.('.tarjeta-mini[data-card-id]');
    return li && lienzo.contains(li) ? li.dataset.cardId : null;
  };
  const quitar = [
    registrarAtajo('c', () => { const id = enfocada(); if (id) archivarOMostrar(store, id); },
      { ambito: 'tablero', escribe: true, descripcion: t('acciones.atajoArchivarMini') }),
    registrarAtajo('s', () => { const id = enfocada(); if (id) alternarSeguirTarjeta(store, id); },
      { ambito: 'tablero', escribe: false, descripcion: t('acciones.atajoSeguirMini') }),
  ];
  return () => { for (const q of quitar) q(); };
}

// ---------- diálogo Copiar / Mover ----------

/** Lo que el diálogo necesita saber de un tablero: listas, tarjetas por lista, etiquetas, miembros y si edito. */
async function datosTablero(ctx, boardId) {
  const { store, usuario } = ctx;
  const estado = store.estado;
  if (boardId === ctx.boardId()) {
    return {
      listas: listasVisibles(estado, boardId),
      tarjetasDe: (listId) => tarjetasDeLista(estado, listId),
      etiquetas: valores(estado, 'labels').filter((l) => l.boardId === boardId).map((l) => l.name ?? ''),
      miembros: new Set(valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId).map((m) => m.userId)),
      editor: ctx.caps().editar,
    };
  }
  // Otro tablero: se lee sin tocar el store (no es el que se está mirando).
  const r = await pedir('GET', `/api/boards/${enc(boardId)}`);
  const inc = r?.included ?? {};
  const tarjetas = inc.cards ?? [];
  return {
    listas: (inc.lists ?? []).filter((l) => l.type === 'active' || l.type === 'closed').sort(porPosicion),
    tarjetasDe: (listId) => tarjetas.filter((c) => c.listId === listId).sort(porPosicion),
    etiquetas: (inc.labels ?? []).map((l) => l.name ?? ''),
    miembros: new Set((inc.boardMemberships ?? []).map((m) => m.userId)),
    editor: (inc.boardMemberships ?? []).some((m) => m.userId === usuario.id && m.role === 'editor'),
  };
}

/** Abre el diálogo de `modo` ('copiar' | 'mover' | 'espejo') para la tarjeta de `ctx`. */
export function abrirDestino(modo, ctx) {
  const { store, cardId } = ctx;
  const card = ctx.card();
  if (!card) return;
  const espejo = modo === 'espejo';
  const copiar = modo === 'copiar';
  /** Como copiar: la tarjeta no se va, va al final por defecto y no hay que avisar qué cambia en el destino. */
  const agrega = copiar || espejo;
  const estado = store.estado;
  const idUnico = `destino-${modo}-${cardId}`;
  const cache = new Map();
  let modal = null;
  let version = 0; // descarta respuestas de un tablero que ya no está elegido
  let datos = null;
  let enviando = false;

  const tableros = tablerosEditables(estado, valores(estado, 'boards'), ctx.usuario.id, card.boardId);
  const proyectos = valores(estado, 'projects').filter((p) => tableros.some((b) => b.projectId === p.id))
    .sort((a, b) => String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' }));
  const tablerosDe = (projectId) => tableros.filter((b) => b.projectId === projectId).sort(porPosicion);

  const nombre = copiar ? h('input', { type: 'text', id: `${idUnico}-nombre`, maxLength: 1024, required: true,
    autocomplete: 'off', value: t('acciones.copiaDe', { nombre: card.name }) }) : null;
  const selEspacio = h('select', { id: `${idUnico}-espacio` });
  const selTablero = h('select', { id: `${idUnico}-tablero` });
  const selLista = h('select', { id: `${idUnico}-lista` });
  const selPosicion = h('select', { id: `${idUnico}-posicion` });
  const nota = h('div', { class: 'destino__nota', role: 'status', 'aria-live': 'polite' });
  const confirmarBtn = h('button', { type: 'submit', class: 'boton boton--primario' },
    t(espejo ? 'espejos.crearBoton' : copiar ? 'acciones.copiarBoton' : 'acciones.moverBoton'));
  const campo = (id, texto, control) => h('div', { class: 'campo' }, h('label', { htmlFor: id }, texto), control);

  const opciones = (items, texto) => items.map((x) => h('option', { value: x.id }, texto(x)));

  function pintarPosiciones(listaId) {
    const tarjetas = datos?.tarjetasDe(listaId) ?? [];
    const opts = opcionesPosicion(tarjetas, agrega ? null : cardId);
    const mismaLista = listaId === card.listId && datos && selTablero.value === card.boardId;
    selPosicion.replaceChildren(...opts.map((o, i) => h('option', { value: String(i) }, String(o.numero))));
    selPosicion.value = String(Math.min(indicePosicionInicial({ copiar: agrega, mismaLista, tarjetas, card }), opts.length - 1));
    selPosicion._opciones = opts;
  }
  function pintarListas() {
    const listas = datos?.listas ?? [];
    selLista.replaceChildren(...opciones(listas, (l) => l.name));
    const previa = listas.find((l) => l.id === card.listId) ?? listas.find((l) => l.id === card.prevListId) ?? listas[0];
    if (previa) selLista.value = previa.id;
    pintarPosiciones(selLista.value);
  }

  function pintarNota() {
    nota.replaceChildren();
    nota.classList.remove('destino__nota--error');
    if (!datos) return;
    const otro = selTablero.value !== card.boardId;
    if (!datos.editor) {
      nota.classList.add('destino__nota--error');
      nota.append(icono('triangle-alert'), h('p', {}, t('acciones.sinPermisoDestino')));
    } else if (!datos.listas.length) {
      nota.classList.add('destino__nota--error');
      nota.append(icono('triangle-alert'), h('p', {}, t('acciones.sinListas')));
    } else if (otro && !espejo) {
      const nombres = (lista) => lista.map((n) => n || t('acciones.etiquetaSinNombre')).join(', ');
      const tareas = valores(estado, 'taskLists').filter((tl) => tl.cardId === cardId).map((tl) => tl.id);
      const a = avisosDestino({
        etiquetas: etiquetasDeTarjeta(estado, cardId).map((l) => l.name ?? ''),
        miembros: miembrosDeTarjeta(estado, cardId),
        destinoEtiquetas: datos.etiquetas,
        destinoMiembros: datos.miembros,
        asignados: valores(estado, 'tasks').filter((x) => tareas.includes(x.taskListId) && x.assigneeUserId).map((x) => x.assigneeUserId),
        camposDelTablero: valores(estado, 'customFieldGroups').some((g) => g.boardId === card.boardId),
      });
      const lineas = [];
      if (a.etiquetasNuevas.length) lineas.push(t('acciones.etiquetasSeCrean', { nombres: nombres(a.etiquetasNuevas) }));
      if (a.miembrosFuera.length) {
        lineas.push(plural(copiar ? 'acciones.miembrosNoSeCopian' : 'acciones.miembrosSeQuitan', a.miembrosFuera.length, { nombres: a.miembrosFuera.join(', ') }));
      }
      if (!copiar) lineas.push(t('acciones.suscripcionesSeQuitan'));
      if (a.tareasSinResponsable) lineas.push(plural('acciones.tareasSinResponsable', a.tareasSinResponsable));
      if (a.camposPropios) lineas.push(t(copiar ? 'acciones.camposSeCopian' : 'acciones.camposPasanALaTarjeta'));
      if (lineas.length) nota.append(icono('info'), h('div', {}, lineas.map((l) => h('p', {}, l))));
    }
    confirmarBtn.disabled = enviando || !datos.editor || !datos.listas.length;
  }

  async function elegirTablero() {
    const boardId = selTablero.value;
    const mia = ++version;
    datos = null;
    confirmarBtn.disabled = true;
    selLista.replaceChildren();
    selPosicion.replaceChildren();
    nota.replaceChildren();
    if (!boardId) return;
    nota.append(h('p', {}, t('app.cargando')));
    try {
      if (!cache.has(boardId)) cache.set(boardId, await datosTablero(ctx, boardId));
    } catch (e) {
      if (mia !== version) return;
      console.error(e);
      nota.replaceChildren(icono('triangle-alert'), h('p', {}, mensajeError(e)));
      nota.classList.add('destino__nota--error');
      return;
    }
    if (mia !== version) return;
    datos = cache.get(boardId);
    pintarListas();
    pintarNota();
  }

  function elegirEspacio() {
    const lista = tablerosDe(selEspacio.value);
    selTablero.replaceChildren(...opciones(lista, (b) => b.name));
    const actual = lista.find((b) => b.id === card.boardId) ?? lista[0];
    if (actual) selTablero.value = actual.id;
    return elegirTablero();
  }

  selEspacio.append(...opciones(proyectos, (p) => p.name));
  const proyectoActual = tableros.find((b) => b.id === card.boardId)?.projectId ?? proyectos[0]?.id;
  if (proyectoActual) selEspacio.value = proyectoActual;
  selEspacio.addEventListener('change', elegirEspacio);
  selTablero.addEventListener('change', elegirTablero);
  selLista.addEventListener('change', () => pintarPosiciones(selLista.value));

  async function enviar() {
    if (!datos?.editor || !selLista.value || enviando) return;
    const opts = selPosicion._opciones ?? [];
    const position = opts[Number(selPosicion.value)]?.position ?? opts.at(-1)?.position;
    const boardId = selTablero.value;
    const listId = selLista.value;
    const otroTablero = boardId !== card.boardId;
    const nombreTablero = tableros.find((b) => b.id === boardId)?.name ?? '';
    const nombreLista = datos.listas.find((l) => l.id === listId)?.name ?? '';
    const ubicacion = otroTablero ? `${nombreTablero} › ${nombreLista}` : nombreLista;
    enviando = true;
    confirmarBtn.disabled = true;
    try {
      if (espejo) {
        await crearEspejo(store, cardId, { boardId, listId, position }, ctx.boardId());
        modal.cerrar();
        avisar(t('espejos.creado', { ubicacion }), { tipo: 'ok' });
      } else if (copiar) {
        const texto = nombre.value.trim() || card.name;
        const r = await pedir('POST', `/api/cards/${enc(cardId)}/duplicate`, { boardId, listId, position, name: texto });
        if (!otroTablero) store.aplicar(r, 'cards');
        modal.cerrar();
        avisar(t('acciones.copiada', { ubicacion }), { tipo: 'ok' });
      } else if (otroTablero) {
        await pedir('PATCH', `/api/cards/${enc(cardId)}`, { boardId, listId, position });
        modal.cerrar();
        // Se va de este tablero: se cierra el detalle y se la saca del store (como haría el /changes del tablero viejo).
        ctx.cerrar?.();
        // Después del evento 'close' de la modal (que marca el detalle como cerrado), si no avisaría "se movió" otra vez.
        setTimeout(() => store.quitar('cards', cardId), 0);
        avisar(t('acciones.movidaA', { nombre: card.name, ubicacion }), { tipo: 'ok' });
      } else {
        const cuerpo = { listId, position };
        await patchTarjeta(store, cardId, { ...cuerpo, prevListId: null }, cuerpo);
        modal.cerrar();
        avisar(t('acciones.movida', { ubicacion }), { tipo: 'ok' });
      }
    } catch (e) {
      console.error(e);
      enviando = false;
      pintarNota();
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  const form = h('form', { class: 'formulario destino', onSubmit: (ev) => { ev.preventDefault(); enviar(); } },
    h('p', { class: 'destino__origen' }, t(espejo ? 'espejos.crearAyuda' : copiar ? 'acciones.copiarAyuda' : 'acciones.moverAyuda', { nombre: card.name })),
    copiar ? campo(nombre.id, t('acciones.nombre'), nombre) : null,
    h('div', { class: 'destino__grilla' },
      campo(selEspacio.id, t('acciones.espacio'), selEspacio),
      campo(selTablero.id, t('acciones.tablero'), selTablero),
      campo(selLista.id, t('acciones.lista'), selLista),
      campo(selPosicion.id, t('acciones.posicion'), selPosicion)),
    nota,
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')), confirmarBtn));

  modal = abrirModal({ titulo: t(espejo ? 'espejos.crearTitulo' : copiar ? 'acciones.copiarTitulo' : 'acciones.moverTitulo'), contenido: form,
    enfocar: nombre ?? selEspacio });
  nombre?.select();
  elegirEspacio();
}

// ---------- ficha del cronómetro ----------

/** Ficha "Cronómetro" del detalle: sólo si la tarjeta tiene uno. Corre solo mientras `startedAt` no es null. */
export function crearCronometro(ctx) {
  const tiempo = h('span', { class: 'cronometro__tiempo', role: 'timer', 'aria-live': 'off' });
  const botonPlay = h('button', { type: 'button', class: 'cronometro__boton', onClick: () => alternar() });
  const botonCero = h('button', { type: 'button', class: 'cronometro__boton', title: t('acciones.cronoReiniciar'),
    'aria-label': t('acciones.cronoReiniciar'), onClick: () => reiniciarCrono() }, icono('rotate-ccw'));
  const controles = h('div', { class: 'cronometro__controles' }, botonPlay, botonCero);
  const el = h('div', { class: 'ficha ficha--cronometro', role: 'group', 'aria-label': t('acciones.cronometro'), hidden: true },
    h('h3', { class: 'ficha__titulo' }, t('acciones.cronometro')),
    h('div', { class: 'ficha__fila cronometro' }, icono('timer'), tiempo, controles));
  let reloj = null;
  let actual = null;

  function guardar(stopwatch) {
    return ctx.actualizar({ stopwatch }).catch(() => {});
  }
  function alternar() {
    const sw = ctx.card()?.stopwatch;
    guardar(sw?.startedAt ? pausar(sw) : iniciar(sw));
  }
  // La API no acepta stopwatch null: en cero y pausado equivale a "sin cronómetro" y la ficha se oculta.
  function reiniciarCrono() {
    guardar(reiniciar()).then(() => document.querySelector('.detalle__accion[data-accion=cronometro]')?.focus());
  }
  function mostrar() {
    tiempo.textContent = formatearDuracion(tiempoCronometro(actual));
  }
  function parar() {
    if (reloj) clearInterval(reloj);
    reloj = null;
  }

  function pintar(estado, card, caps) {
    actual = hayCronometro(card) ? card.stopwatch : null;
    el.hidden = !actual;
    controles.hidden = !caps.editar;
    const corre = !!actual?.startedAt;
    botonPlay.replaceChildren(icono(corre ? 'pause' : 'play'));
    const etiqueta = t(corre ? 'acciones.cronoPausar' : 'acciones.cronoIniciar');
    botonPlay.title = etiqueta;
    botonPlay.setAttribute('aria-label', etiqueta);
    mostrar();
    parar();
    if (corre) reloj = setInterval(mostrar, 1000);
  }

  return { el, pintar, destruir: parar };
}

/** Lo arranca desde el botón "Cronómetro" de la columna de acciones (si ya hay uno, sólo lleva el foco a él). */
export function agregarCronometro(ctx) {
  const card = ctx.card();
  const listo = hayCronometro(card) ? Promise.resolve() : ctx.actualizar({ stopwatch: iniciar(card?.stopwatch) }).catch(() => {});
  return listo.then(() => document.querySelector('.ficha--cronometro .cronometro__boton')?.focus());
}
