// Vista Tabla (?vista=tabla): una fila por tarjeta con lista, tablero, etiquetas, miembros, inicio, vencimiento,
// hecho y checklist. Se ordena tocando el encabezado de una columna (otra vez: al revés); las vacías quedan al
// final en los dos sentidos. Quien edita cambia etiquetas, miembros y fechas desde la celda (los mismos selectores
// del detalle) y marca "hecho" con la casilla; el nombre enlaza al detalle. En el tablero muestra sus tarjetas con
// los filtros vigentes; en el espacio (/projects/:id?vista=tabla) junta las de todos sus tableros
// (cargarTableros: de a 2 tableros, con los arranques espaciados; ver abajo).
// Lo puro (filasTabla, reservarTurno, debeRefrescarTabla) y cargarTableros (con reloj inyectable) se prueban en node.
import { h, icono, reconciliar } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { listasVisibles, porPosicion, estadoVencimiento } from '../../nucleo/selectores.js';
import { capacidades } from '../../nucleo/permisos.js';
import { avatar } from '../../componentes/avatar.js';
import { muestraEtiqueta, nombreColor } from '../../componentes/selector_etiquetas.js';
import { abrirEtiquetas } from '../tarjeta/etiquetas.js';
import { abrirMiembros } from '../tarjeta/miembros.js';
import { abrirFechas, textoFecha } from '../tarjeta/fechas.js';
import { cargarTablero } from '../tablero/tablero.js';
import { esTemporal } from '../tablero/lista.js';
import { ctxTarjeta } from './comun.js';

const enc = encodeURIComponent;
// Hostinger corta en 20 conexiones MySQL NUEVAS por segundo por cuenta, y cada request PHP abre una (revisión final
// de la fase 2, I1). Cada tablero son 2 GET (cargarTablero): con 2 tableros a la vez y un arranque cada 300 ms, una
// pestaña hace como mucho 4 requests simultáneos y ~7 por segundo, aunque el espacio tenga muchos tableros.
export const CONCURRENCIA = 2;
export const ESPACIADO_MS = 300;
/** La tabla del espacio se refresca sola (visible) a lo sumo cada 5 min; con Actualizar, cuando se pide. */
export const REFRESCO_TABLA_MS = 5 * 60 * 1000;

/** Columnas en orden. `tablero` sólo se muestra con más de un tablero. */
export const COLUMNAS = ['tarjeta', 'lista', 'tablero', 'etiquetas', 'miembros', 'inicio', 'vencimiento', 'hecho', 'checklist'];

const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const compararId = (a, b) => String(a).length - String(b).length || (String(a) < String(b) ? -1 : String(a) > String(b) ? 1 : 0);
const nombreDe = (u) => u?.name || u?.username || '';
const tiempo = (iso) => {
  if (!iso) return null;
  const v = new Date(iso).getTime();
  return Number.isNaN(v) ? null : v;
};
const texto = (a, b) => String(a).localeCompare(String(b), undefined, { sensitivity: 'base', numeric: true });

function agregar(mapa, clave, valor) {
  const lista = mapa.get(clave);
  if (lista) lista.push(valor); else mapa.set(clave, [valor]);
}

/** Valor de la fila para ordenar por `campo`; null = vacío (va al final). */
function valorOrden(f, campo) {
  switch (campo) {
    case 'tarjeta': return f.card.name ?? '';
    case 'lista': return f.lista?.name ?? null;
    case 'tablero': return f.tablero?.name ?? null;
    case 'etiquetas': return f.etiquetas.length ? f.etiquetas.map((l) => l.name || nombreColor(l.color)).join(', ') : null;
    case 'miembros': return f.miembros.length ? f.miembros.map(nombreDe).join(', ') : null;
    case 'inicio': return tiempo(f.inicio);
    case 'vencimiento': return tiempo(f.vencimiento);
    case 'hecho': return f.hecho == null ? null : Number(f.hecho);
    case 'checklist': return f.checklist.total ? f.checklist.hechas / f.checklist.total : null;
    default: return null;
  }
}

/**
 * Filas de la tabla para las tarjetas de `boardIds` (listas visibles: sin archivo, papelera ni listas archivadas):
 * `{card, lista, tablero, etiquetas, miembros, inicio, vencimiento, hecho, checklist: {hechas, total}}`.
 * `hecho` es null sin vencimiento. `filtro(card)`: true si se muestra (null = todas). Sin `orden` (o con
 * `campo` desconocido) quedan como en los tableros (tablero, lista y posición); con `orden = {campo, dir}`
 * ('asc'|'desc') se ordenan por esa columna con las vacías al final. Pura.
 */
export function filasTabla(estado, boardIds, filtro = null, orden = null) {
  const tableros = boardIds.map((id) => estado.boards?.get(String(id))).filter(Boolean).sort(porPosicion);
  const listas = new Map(); // listId → {lista, tablero, i}
  let i = 0;
  for (const b of tableros) for (const l of listasVisibles(estado, b.id)) listas.set(l.id, { lista: l, tablero: b, i: i++ });

  const etiquetas = new Map();
  for (const cl of valores(estado, 'cardLabels')) {
    const l = estado.labels?.get(cl.labelId);
    if (l) agregar(etiquetas, cl.cardId, l);
  }
  const miembros = new Map();
  for (const m of valores(estado, 'cardMemberships').sort((a, b) => compararId(a.id, b.id))) {
    const u = estado.users?.get(m.userId);
    if (u) agregar(miembros, m.cardId, u);
  }
  const tarjetaDeChecklist = new Map(valores(estado, 'taskLists').map((tl) => [tl.id, tl.cardId]));
  const tareas = new Map();
  for (const tarea of valores(estado, 'tasks')) {
    const cardId = tarjetaDeChecklist.get(tarea.taskListId);
    if (cardId == null) continue;
    const p = tareas.get(cardId) ?? { hechas: 0, total: 0 };
    p.total++;
    if (tarea.isCompleted) p.hechas++;
    tareas.set(cardId, p);
  }

  const filas = [];
  for (const card of valores(estado, 'cards')) {
    const donde = listas.get(card.listId);
    if (!donde || donde.tablero.id !== card.boardId || (filtro && !filtro(card))) continue;
    filas.push({
      card,
      lista: donde.lista,
      tablero: donde.tablero,
      etiquetas: (etiquetas.get(card.id) ?? []).sort(porPosicion),
      miembros: miembros.get(card.id) ?? [],
      inicio: estado.xCards?.get(card.id)?.startDate ?? null,
      vencimiento: card.dueDate ?? null,
      hecho: card.dueDate ? !!card.isDueCompleted : null,
      checklist: tareas.get(card.id) ?? { hechas: 0, total: 0 },
      orden: donde.i,
    });
  }
  filas.sort((a, b) => (a.orden - b.orden) || porPosicion(a.card, b.card));
  if (orden?.campo && COLUMNAS.includes(orden.campo)) {
    const signo = orden.dir === 'desc' ? -1 : 1;
    const claves = new Map(filas.map((f) => [f, valorOrden(f, orden.campo)]));
    // Array#sort es estable: a igual valor queda el orden del tablero.
    filas.sort((a, b) => {
      const x = claves.get(a);
      const y = claves.get(b);
      if (x == null || y == null) return x == null ? (y == null ? 0 : 1) : -1;
      return signo * (typeof x === 'number' ? x - y : texto(x, y));
    });
  }
  for (const f of filas) delete f.orden;
  return filas;
}

/**
 * Turno del próximo arranque: sale en max(ahora, proximo) y el siguiente, `espaciado` ms después.
 * Devuelve {espera (ms desde ahora), proximo}. Pura.
 */
export function reservarTurno(proximo, ahora, espaciado = ESPACIADO_MS) {
  const inicio = Math.max(ahora, proximo);
  return { espera: inicio - ahora, proximo: inicio + espaciado };
}

/**
 * ¿Toca volver a cargar la tabla del espacio? `motivo`: 'inicial' (se montó la tabla) y 'manual' (Actualizar,
 * Reintentar) cargan siempre; 'reloj', 'volver' (la pestaña vuelve a verse) y 'resync' (se perdieron cambios) sólo con
 * la pestaña visible y si la última ronda arrancó hace REFRESCO_TABLA_MS o más. Con una ronda en curso, nunca.
 * `ultimoInicio` y `ahora` en ms. Pura.
 */
export function debeRefrescarTabla({ motivo, visible, enCurso, ultimoInicio, ahora }) {
  if (enCurso) return false;
  if (motivo === 'inicial' || motivo === 'manual') return true;
  return !!visible && (ultimoInicio == null || ahora - ultimoInicio >= REFRESCO_TABLA_MS);
}

/** setTimeout como promesa; termina antes si se aborta `senal`. */
function esperarMs(ms, senal) {
  return new Promise((listo) => {
    if (ms <= 0 || senal?.aborted) { listo(); return; }
    const fin = () => { clearTimeout(id); senal?.removeEventListener('abort', fin); listo(); };
    const id = setTimeout(fin, ms);
    senal?.addEventListener('abort', fin, { once: true });
  });
}

/**
 * Carga las tarjetas de varios tableros (cargarTablero sin anotarlos en Recientes): CONCURRENCIA a la vez como mucho
 * y cada arranque ESPACIADO_MS después del anterior. `alAvanzar()` corre después de cada uno. Devuelve los ids que
 * fallaron. `cargar`, `esperar` y `reloj` se inyectan en los tests.
 */
export async function cargarTableros(store, boardIds, {
  senal, alAvanzar = null, cargar = cargarTablero, esperar = esperarMs, reloj = Date.now,
} = {}) {
  const pendientes = [...boardIds];
  const fallidos = [];
  let proximo = -Infinity;
  async function trabajador() {
    while (pendientes.length && !senal?.aborted) {
      // El turno se reserva antes de esperar: dos trabajadores nunca arrancan juntos.
      const turno = reservarTurno(proximo, reloj());
      proximo = turno.proximo;
      if (turno.espera > 0) await esperar(turno.espera, senal);
      if (senal?.aborted || !pendientes.length) return;
      const id = pendientes.shift();
      try {
        await cargar(id, store, { senal, anotar: false });
      } catch (e) {
        if (e?.name === 'AbortError' || senal?.aborted) return;
        console.error(e);
        fallidos.push(id);
      }
      alAvanzar?.();
    }
  }
  await Promise.all(Array.from({ length: Math.min(CONCURRENCIA, pendientes.length) }, trabajador));
  return fallidos;
}

// ---------------------------------------------------------------------------------------------------------------
// Navegador

const nada = () => h('span', { class: 'tabla__nada' }, h('span', { 'aria-hidden': 'true' }, '—'), h('span', { class: 'solo-lectores' }, t('vistas.tabla.sinValor')));

/**
 * Crea la vista. ctx = {store, usuario, boardIds(): string[], conTablero: bool}.
 * Devuelve {el, pintar(estado, comun), destruir()}; comun = {ahora, cumple, filtrando} (cumple: null o filtro).
 */
export function crearTabla(ctx) {
  const { store, usuario } = ctx;
  let orden = null; // {campo, dir}
  let ultimo = null;
  const columnas = COLUMNAS.filter((c) => c !== 'tablero' || ctx.conTablero);

  const encabezados = new Map();
  const filaEncabezado = h('tr', {}, columnas.map((c) => {
    const boton = h('button', { type: 'button', class: 'tabla__orden', onClick: () => ordenar(c) },
      h('span', {}, t(`vistas.tabla.columna.${c}`)), h('span', { class: 'tabla__flecha' }));
    const th = h('th', { scope: 'col', class: `tabla__col tabla__col--${c}` }, boton);
    encabezados.set(c, { th, boton });
    return th;
  }));
  const cuerpo = h('tbody');
  const leyenda = h('caption', { class: 'solo-lectores' });
  const tabla = h('table', { class: 'tabla' }, leyenda, h('thead', {}, filaEncabezado), cuerpo);
  const vacio = h('p', { class: 'tabla-vista__vacio', hidden: true });
  const caja = h('div', { class: 'tabla-vista__caja', role: 'region', 'aria-label': t('vistas.tabla.region'), tabIndex: 0 }, tabla);
  const el = h('section', { class: 'tabla-vista' }, caja, vacio);

  function ordenar(campo) {
    orden = orden?.campo === campo ? { campo, dir: orden.dir === 'asc' ? 'desc' : 'asc' } : { campo, dir: 'asc' };
    if (ultimo) pintarYa(...ultimo);
    encabezados.get(campo)?.boton.focus();
  }

  function pintarEncabezados() {
    for (const [c, { th, boton }] of encabezados) {
      const activo = orden?.campo === c;
      if (activo) th.setAttribute('aria-sort', orden.dir === 'asc' ? 'ascending' : 'descending');
      else th.removeAttribute('aria-sort');
      boton.setAttribute('aria-label', t('vistas.tabla.ordenar', { columna: t(`vistas.tabla.columna.${c}`) }));
      boton.querySelector('.tabla__flecha').replaceChildren(activo ? icono(orden.dir === 'asc' ? 'arrow-up' : 'arrow-down') : '');
    }
  }

  // ---------- filas ----------
  // Cada fila arma sus celdas una vez (los botones son las anclas de los selectores: no se reemplazan) y en cada
  // pintada cambia sólo el contenido de las celdas que cambiaron.
  const partes = new WeakMap(); // tr → {celdas: Map(col → {td, firma}), cardId}

  function crearFila(f) {
    const cardId = f.card.id;
    const celdas = new Map();
    const ctxDe = () => ctxTarjeta({ store, cardId, caps: () => capacidades(store.estado, store.estado.cards.get(cardId)?.boardId, usuario) });
    const boton = (clase, accion) => h('button', { type: 'button', class: ['tabla__editar', clase], 'aria-haspopup': 'dialog',
      'aria-expanded': 'false', onClick: (e) => accion(e.currentTarget, ctxDe()) });
    const hijos = columnas.map((c) => {
      const td = c === 'tarjeta' ? h('th', { scope: 'row', class: 'tabla__celda tabla__celda--tarjeta' }) : h('td', { class: `tabla__celda tabla__celda--${c}` });
      const celda = { td, firma: null };
      if (c === 'etiquetas') celda.boton = boton('tabla__editar--etiquetas', abrirEtiquetas);
      if (c === 'miembros') celda.boton = boton('tabla__editar--miembros', abrirMiembros);
      if (c === 'inicio' || c === 'vencimiento') celda.boton = boton('tabla__editar--fecha', abrirFechas);
      if (c === 'hecho') {
        celda.casilla = h('input', { type: 'checkbox', class: 'tabla__casilla', onChange: (e) => {
          const casilla = e.currentTarget;
          ctxDe().actualizar({ isDueCompleted: casilla.checked }).catch(() => { casilla.checked = !casilla.checked; });
        } });
      }
      celdas.set(c, celda);
      return td;
    });
    const tr = h('tr', { 'data-card-id': cardId }, hijos);
    partes.set(tr, { celdas });
    return tr;
  }

  function contenido(c, f, caps, ahora) {
    const nombre = f.card.name ?? '';
    switch (c) {
      case 'tarjeta':
        return [h('a', { class: 'tabla__tarjeta', href: `/cards/${enc(f.card.id)}` }, nombre)];
      case 'lista':
        return [f.lista?.name ? h('span', {}, f.lista.name) : nada()];
      case 'tablero':
        return [h('a', { class: 'tabla__tablero', href: `/boards/${enc(f.tablero.id)}` }, f.tablero.name ?? '')];
      case 'etiquetas':
        return f.etiquetas.length
          ? [h('ul', { class: 'tabla__etiquetas', role: 'list' }, f.etiquetas.map((l) => h('li', { title: nombreColor(l.color) },
            muestraEtiqueta(l, { clase: 'etiqueta' }), l.name ? null : h('span', { class: 'solo-lectores' }, nombreColor(l.color)))))]
          : [nada()];
      case 'miembros':
        return f.miembros.length
          ? [h('span', { class: 'tabla__avatares', role: 'img', 'aria-label': f.miembros.map(nombreDe).join(', ') },
            f.miembros.slice(0, 4).map((u) => avatar(u, { tamano: 'chico' })),
            f.miembros.length > 4 ? h('span', { class: 'tabla__resto', 'aria-hidden': 'true' }, `+${f.miembros.length - 4}`) : null)]
          : [nada()];
      case 'inicio':
        return [f.inicio ? h('span', {}, textoFecha(f.inicio, ahora)) : nada()];
      case 'vencimiento': {
        if (!f.vencimiento) return [nada()];
        const situacion = estadoVencimiento(f.card, ahora);
        return [h('span', { class: ['tabla__vence', situacion && `tabla__vence--${situacion}`] }, textoFecha(f.vencimiento, ahora),
          situacion && situacion !== 'futuro' ? h('span', { class: 'solo-lectores' }, ` (${t(`fechas.estado.${situacion}`)})`) : null)];
      }
      case 'hecho':
        if (f.hecho == null) return [nada()];
        return caps.editar ? [] : [f.hecho ? h('span', { class: 'tabla__hecho' }, icono('check'), h('span', { class: 'solo-lectores' }, t('vistas.calendario.hecha'))) : nada()];
      case 'checklist':
        return [f.checklist.total
          ? h('span', { class: ['tabla__checklist', f.checklist.hechas === f.checklist.total && 'tabla__checklist--completa'] },
            icono('list-checks'), `${f.checklist.hechas}/${f.checklist.total}`)
          : nada()];
      default:
        return [];
    }
  }

  function firmaCelda(c, f, caps, ahora) {
    const base = [c, caps.editar];
    switch (c) {
      case 'tarjeta': return JSON.stringify([...base, f.card.name]);
      case 'lista': return JSON.stringify([...base, f.lista?.name]);
      case 'tablero': return JSON.stringify([...base, f.tablero?.id, f.tablero?.name]);
      case 'etiquetas': return JSON.stringify([...base, f.etiquetas.map((l) => [l.id, l.name, l.color])]);
      case 'miembros': return JSON.stringify([...base, f.miembros.map((u) => [u.id, u.name, u.username, u.avatar?.url])]);
      case 'inicio': return JSON.stringify([...base, f.inicio, ahora.getFullYear()]);
      case 'vencimiento': return JSON.stringify([...base, f.vencimiento, estadoVencimiento(f.card, ahora), ahora.getFullYear()]);
      case 'hecho': return JSON.stringify([...base, f.hecho]);
      case 'checklist': return JSON.stringify([...base, f.checklist]);
      default: return c;
    }
  }

  /** Lo que muestra una celda editable, en texto (para el nombre accesible del botón). */
  function resumen(c, f, ahora) {
    if (c === 'etiquetas') return f.etiquetas.map((l) => l.name || nombreColor(l.color)).join(', ');
    if (c === 'miembros') return f.miembros.map(nombreDe).join(', ');
    const fecha = c === 'inicio' ? f.inicio : f.vencimiento;
    return fecha ? textoFecha(fecha, ahora) : '';
  }

  function pintarFila(tr, f, caps, ahora) {
    const { celdas } = partes.get(tr);
    const pendiente = esTemporal(f.card.id);
    tr.classList.toggle('tabla__fila--pendiente', pendiente);
    const editar = caps.editar && !pendiente;
    for (const [c, celda] of celdas) {
      const firma = firmaCelda(c, f, { editar }, ahora);
      if (celda.casilla) {
        celda.casilla.checked = !!f.hecho;
        celda.casilla.setAttribute('aria-label', t('vistas.tabla.hechoDe', { nombre: f.card.name ?? '' }));
      }
      if (firma === celda.firma) continue;
      celda.firma = firma;
      const hijos = contenido(c, f, { editar }, ahora);
      if (celda.casilla) {
        celda.td.replaceChildren(...(editar && f.hecho != null ? [celda.casilla] : hijos));
      } else if (celda.boton && editar) {
        celda.boton.replaceChildren(...hijos);
        const clave = c === 'etiquetas' ? 'etiquetasDe' : c === 'miembros' ? 'miembrosDe' : 'fechasDe';
        celda.boton.setAttribute('aria-label', `${t(`vistas.tabla.${clave}`, { nombre: f.card.name ?? '' })}: ${resumen(c, f, ahora) || t('vistas.tabla.sinValor')}`);
        if (celda.boton.parentElement !== celda.td) celda.td.replaceChildren(celda.boton);
      } else {
        celda.td.replaceChildren(...hijos);
      }
    }
  }

  /** Pinta en el próximo cuadro (varias pintadas seguidas se juntan en una). */
  let cuadro = 0;
  function pintar(estado, comun) {
    ultimo = [estado, comun];
    if (!cuadro) cuadro = requestAnimationFrame(() => { cuadro = 0; pintarYa(...ultimo); });
  }

  function pintarYa(estado, comun) {
    ultimo = [estado, comun];
    const ahora = comun.ahora ?? new Date();
    const ids = ctx.boardIds();
    const caps = new Map(ids.map((id) => [id, capacidades(estado, id, usuario)]));
    const filas = filasTabla(estado, ids, comun.cumple ?? null, orden);
    pintarEncabezados();
    reconciliar(cuerpo, filas, (f) => f.card.id, (f) => {
      const tr = crearFila(f);
      pintarFila(tr, f, caps.get(f.card.boardId) ?? {}, ahora);
      return tr;
    }, (tr, f) => pintarFila(tr, f, caps.get(f.card.boardId) ?? {}, ahora));
    leyenda.textContent = plural('vistas.tabla.total', filas.length);
    vacio.hidden = filas.length > 0;
    vacio.textContent = comun.filtrando ? t('vistas.tabla.vaciaFiltro') : t('vistas.tabla.vacia');
    caja.hidden = !filas.length;
  }

  return { el, pintar, destruir: () => cancelAnimationFrame(cuadro) };
}
