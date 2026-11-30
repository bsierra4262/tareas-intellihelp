// Vista Calendario del tablero (?vista=calendario): mes (6 semanas) o semana, con las tarjetas en el día de su
// vencimiento (dueDate, Planka); una tarjeta con inicio (startDate, /api/x/cards) ocupa todos los días hasta el
// vencimiento y se dibuja como barra. Respeta los filtros del tablero (`comun.cumple`).
// Mover: arrastrar una tarjeta a otro día (SortableJS, también con el dedo) o Alt+flechas con el foco en ella
// (←/→ un día, ↑/↓ una semana). Es un PATCH optimista de dueDate que conserva la hora; si el inicio queda después
// del vencimiento nuevo, el inicio se corre lo mismo. Las tarjetas sin vencimiento están abajo ("sin vencimiento"):
// soltadas en un día vencen ese día a las 12:00. Crear: el "+" de cada día pide nombre y lista.
// Lo puro (diasDelMes, diasDeSemana, tarjetasPorDia, nuevoVencimiento, sumarDias) se prueba en node.
import Sortable from '../../../vendor/sortablejs-1.15.6/sortable.esm.js';
import { h, icono, reconciliar } from '../../nucleo/dom.js';
import { t, plural, idioma } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { inicioDeDia } from '../../nucleo/fechas.js';
import { listasVisibles, porPosicion, estadoVencimiento } from '../../nucleo/selectores.js';
import { POS_GAP } from '../../nucleo/posiciones.js';
import { ETIQUETAS } from '../../nucleo/colores.js';
import { abrirModal } from '../../componentes/modal.js';
import { opcionesBase, empezarArrastre, terminarArrastre, hayArrastre, alTerminarArrastre } from '../tablero/arrastre.js';
import { idTemporal, esTemporal, mensajeError } from '../tablero/lista.js';
import { claveDia, ctxTarjeta } from './comun.js';

const enc = encodeURIComponent;
const DIA = 24 * 3600 * 1000;
const MAX_POR_DIA = 3; // en el mes; el resto, con "+n más" (abre la semana)

// ---------------------------------------------------------------------------------------------------------------
// Puro

/** `fecha` + `n` días de calendario (misma hora local, aunque en el medio cambie la hora oficial). */
export function sumarDias(fecha, n) {
  return new Date(fecha.getFullYear(), fecha.getMonth(), fecha.getDate() + n,
    fecha.getHours(), fecha.getMinutes(), fecha.getSeconds(), fecha.getMilliseconds());
}

/** Date local (00:00) de una clave `YYYY-MM-DD`, o null si no es un día válido. */
export function fechaDeClave(clave) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(clave ?? ''));
  if (!m) return null;
  const d = new Date(+m[1], +m[2] - 1, +m[3]);
  return d.getMonth() === +m[2] - 1 && d.getDate() === +m[3] ? d : null;
}

/**
 * Los 42 días (6 semanas) que muestra el mes `mes` (0 = enero) de `anio`, desde el primer día de la semana del 1:
 * `primerDia` 1 = lunes (es), 0 = domingo (en). Fechas locales a las 00:00.
 */
export function diasDelMes(anio, mes, primerDia = 1) {
  const corrimiento = (new Date(anio, mes, 1).getDay() - primerDia + 7) % 7;
  return Array.from({ length: 42 }, (_, i) => new Date(anio, mes, 1 - corrimiento + i));
}

/** Los 7 días de la semana de `fecha` (desde `primerDia`), a las 00:00. */
export function diasDeSemana(fecha, primerDia = 1) {
  const corrimiento = (fecha.getDay() - primerDia + 7) % 7;
  return Array.from({ length: 7 }, (_, i) => new Date(fecha.getFullYear(), fecha.getMonth(), fecha.getDate() - corrimiento + i));
}

/**
 * Vencimiento (ISO) en el día `clave` (`YYYY-MM-DD`) con la hora local de `vencimientoIso`, o a las 12:00 si no
 * tenía. null si la clave no es un día.
 */
export function nuevoVencimiento(vencimientoIso, clave) {
  const dia = fechaDeClave(clave);
  if (!dia) return null;
  const antes = vencimientoIso ? new Date(vencimientoIso) : null;
  if (antes && !Number.isNaN(antes.getTime())) dia.setHours(antes.getHours(), antes.getMinutes(), antes.getSeconds(), antes.getMilliseconds());
  else dia.setHours(12, 0, 0, 0);
  return dia.toISOString();
}

const fechaValida = (iso) => {
  if (!iso) return null;
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? null : d;
};
const compararId = (a, b) => String(a).length - String(b).length || (String(a) < String(b) ? -1 : String(a) > String(b) ? 1 : 0);

function ordenDelDia(a, b) {
  return (Number(b.varios) - Number(a.varios))
    || (a.desde < b.desde ? -1 : a.desde > b.desde ? 1 : 0)
    || (new Date(a.card.dueDate).getTime() - new Date(b.card.dueDate).getTime())
    || String(a.card.name ?? '').localeCompare(String(b.card.name ?? ''))
    || compararId(a.card.id, b.card.id);
}

/**
 * Tarjetas del tablero por día entre `desde` y `hasta` (Date, inclusive), por vencimiento: Map de `YYYY-MM-DD`
 * (en orden) → `{card, inicio, fin, varios, desde, hasta}[]`. Con fecha de inicio (xCards) la tarjeta aparece en
 * cada día desde el inicio hasta el vencimiento: `inicio`/`fin` marcan si ese día es el primero/último del tramo
 * (para dibujarla como barra), `desde`/`hasta` son las claves del tramo entero. Sólo listas visibles (ni archivo,
 * ni papelera, ni listas archivadas). `filtro(card)`: true si se muestra (null = todas). En cada día van primero
 * las de varios días. Pura.
 */
export function tarjetasPorDia(estado, boardId, desde, hasta, filtro = null) {
  const listas = new Set(listasVisibles(estado, boardId).map((l) => l.id));
  const primero = claveDia(desde);
  const ultimo = claveDia(hasta);
  const porDia = new Map();
  for (const card of estado.cards?.values() ?? []) {
    if (card.boardId !== boardId || !listas.has(card.listId)) continue;
    const vence = fechaValida(card.dueDate);
    if (!vence || (filtro && !filtro(card))) continue;
    const comienzo = fechaValida(estado.xCards?.get(card.id)?.startDate);
    const claveFin = claveDia(vence);
    let claveIni = comienzo ? claveDia(comienzo) : claveFin;
    if (claveIni > claveFin) claveIni = claveFin;
    if (claveFin < primero || claveIni > ultimo) continue;
    const varios = claveIni !== claveFin;
    let d = claveIni < primero ? inicioDeDia(desde) : fechaDeClave(claveIni);
    for (let k = claveDia(d); k <= claveFin && k <= ultimo; d = sumarDias(d, 1), k = claveDia(d)) {
      const tramo = { card, inicio: k === claveIni, fin: k === claveFin, varios, desde: claveIni, hasta: claveFin };
      const lista = porDia.get(k);
      if (lista) lista.push(tramo); else porDia.set(k, [tramo]);
    }
  }
  for (const lista of porDia.values()) lista.sort(ordenDelDia);
  return new Map([...porDia].sort(([a], [b]) => (a < b ? -1 : 1)));
}

/** Tarjetas del tablero sin vencimiento (en listas visibles, con el filtro), por lista y posición. Pura. */
export function tarjetasSinFecha(estado, boardId, filtro = null) {
  const listas = listasVisibles(estado, boardId);
  const orden = new Map(listas.map((l, i) => [l.id, i]));
  return [...(estado.cards?.values() ?? [])]
    .filter((c) => c.boardId === boardId && orden.has(c.listId) && !fechaValida(c.dueDate) && (!filtro || filtro(c)))
    .sort((a, b) => (orden.get(a.listId) - orden.get(b.listId)) || porPosicion(a, b));
}

/** Cuántos días de calendario hay de la clave `a` a la `b` (negativo si `b` es antes). */
export function diasEntre(a, b) {
  const x = fechaDeClave(a);
  const y = fechaDeClave(b);
  return x && y ? Math.round((y.getTime() - x.getTime()) / DIA) : 0;
}

/**
 * Fechas nuevas al soltar la tarjeta (`{dueDate, startDate}` en ISO o null) que estaba en el día `origen` (clave
 * del tramo agarrado; '' = sin vencimiento) en el día `destino`. El vencimiento se corre los mismos días (misma
 * hora local); sin vencimiento previo, vence `destino` a las 12:00. Devuelve `{dueDate}` y, sólo si el inicio
 * quedaría después del vencimiento nuevo, también `startDate` (corrido lo mismo, o null si no había vencimiento).
 * null si `destino` no es un día. Pura.
 */
export function vencimientoMovido({ dueDate = null, startDate = null } = {}, origen, destino) {
  if (!fechaDeClave(destino)) return null;
  const antes = fechaValida(dueDate);
  const dias = antes && origen ? diasEntre(origen, destino) : 0;
  const nuevo = antes && origen ? sumarDias(antes, dias).toISOString() : nuevoVencimiento(dueDate, destino);
  const fuera = { dueDate: nuevo };
  const inicio = fechaValida(startDate);
  if (inicio && inicio.getTime() > new Date(nuevo).getTime()) fuera.startDate = antes ? sumarDias(inicio, dias).toISOString() : null;
  return fuera;
}

/** Cuántas tarjetas sin vencimiento hay (lo mismo que tarjetasSinFecha().length, sin ordenarlas). Pura. */
export function contarSinFecha(estado, boardId, filtro = null) {
  const listas = new Set(listasVisibles(estado, boardId).map((l) => l.id));
  let n = 0;
  for (const c of estado.cards?.values() ?? []) {
    if (c.boardId === boardId && listas.has(c.listId) && !fechaValida(c.dueDate) && (!filtro || filtro(c))) n++;
  }
  return n;
}

// ---------------------------------------------------------------------------------------------------------------
// Navegador

const locale = () => (idioma() === 'en' ? 'en-US' : 'es-AR');
const formato = (opciones) => new Intl.DateTimeFormat(locale(), opciones);
const mayuscula = (s) => s.charAt(0).toUpperCase() + s.slice(1);
const fechaLarga = (d) => formato({ weekday: 'long', day: 'numeric', month: 'long' }).format(d);
const fechaMedia = (d) => formato({ day: 'numeric', month: 'long' }).format(d);
const hora = (d) => formato({ hour: '2-digit', minute: '2-digit', ...(idioma() === 'es' ? { hourCycle: 'h23' } : {}) }).format(d);
let contador = 0;


/**
 * Crea la vista. ctx = {store, boardId, caps(): {editar, …}, ocultaPorFiltro(card)}.
 * Devuelve {el, pintar(estado, comun), destruir()}; comun = {indice, ahora, cumple} (cumple: null o filtro).
 */
export function crearCalendario(ctx) {
  const { store, boardId } = ctx;
  const n = ++contador;
  const primerDia = idioma() === 'en' ? 0 : 1;
  let modo = 'mes';
  let ancla = inicioDeDia(new Date()); // un día del período que se ve
  let dias = [];
  let firmaGrilla = '';
  let ultimo = null; // [estado, comun] de la última pintada (para repintar al soltar o al navegar)
  let pendiente = false;
  let soltadoEn = -Infinity;
  let enfocar = null; // {dia, cardId}: la tarjeta movida con el teclado, para enfocarla al pintar
  let listaElegida = null; // la última lista elegida al crear desde un día
  const sortables = [];
  const celdas = new Map(); // clave → {li, ul, mas}

  const titulo = h('h2', { class: 'calendario__titulo', 'aria-live': 'polite' });
  const boton = (clave, ic, accion) => h('button', { type: 'button', class: 'boton boton--chico calendario__nav',
    'aria-label': t(`vistas.calendario.${clave}`), title: t(`vistas.calendario.${clave}`), onClick: accion }, icono(ic));
  const botonModo = (m) => h('button', { type: 'button', class: 'calendario__modo', 'aria-pressed': String(m === modo),
    onClick: () => cambiarModo(m) }, t(`vistas.calendario.${m}`));
  const modos = { mes: botonModo('mes'), semana: botonModo('semana') };
  const barra = h('div', { class: 'calendario__barra' },
    h('div', { class: 'calendario__navegar' },
      boton('anterior', 'chevron-left', () => mover(-1)),
      h('button', { type: 'button', class: 'boton boton--chico', onClick: () => irA(new Date()) }, t('vistas.calendario.hoy')),
      boton('siguiente', 'chevron-right', () => mover(1))),
    titulo,
    h('div', { class: 'calendario__modos', role: 'group', 'aria-label': t('vistas.calendario.modo') }, modos.mes, modos.semana));
  const diasSemana = h('div', { class: 'calendario__dias-semana', 'aria-hidden': 'true' });
  const lista = h('ol', { class: 'calendario__celdas', role: 'list' });
  const idAyuda = `calendario-ayuda-${n}`;
  const ayuda = h('p', { id: idAyuda, class: 'solo-lectores' }, t('vistas.calendario.ayudaMover'));
  const sinFechaUl = h('ul', { class: 'cal-dia__tarjetas calendario__sin-fecha-lista', role: 'list', 'data-dia': '' });
  const sinFechaTitulo = h('span');
  const sinFecha = h('details', { class: 'calendario__sin-fecha', onToggle: () => repintar() },
    h('summary', { class: 'calendario__sin-fecha-titulo' }, icono('inbox'), sinFechaTitulo),
    h('p', { class: 'calendario__sin-fecha-ayuda' }, t('vistas.calendario.sinFechaAyuda')),
    sinFechaUl);
  const anuncio = h('div', { class: 'solo-lectores', 'aria-live': 'polite', 'aria-atomic': 'true' });
  const grilla = h('div', { class: 'calendario__grilla' }, diasSemana, lista);
  const el = h('section', { class: 'calendario', 'aria-label': t('vistas.calendario.region') },
    barra, grilla, sinFecha, ayuda, anuncio);

  function anunciar(texto) {
    anuncio.textContent = '';
    requestAnimationFrame(() => { anuncio.textContent = texto; });
  }

  // ---------- período ----------
  function calcularDias() {
    dias = modo === 'mes' ? diasDelMes(ancla.getFullYear(), ancla.getMonth(), primerDia) : diasDeSemana(ancla, primerDia);
  }

  function mover(sentido) {
    ancla = modo === 'mes'
      ? new Date(ancla.getFullYear(), ancla.getMonth() + sentido, 1)
      : sumarDias(ancla, 7 * sentido);
    repintar();
  }

  function irA(fecha) {
    ancla = inicioDeDia(fecha);
    repintar();
  }

  function cambiarModo(m) {
    if (m === modo) return;
    modo = m;
    for (const [k, b] of Object.entries(modos)) b.setAttribute('aria-pressed', String(k === modo));
    repintar();
  }

  function textoTitulo() {
    if (modo === 'mes') return mayuscula(formato({ month: 'long', year: 'numeric' }).format(ancla));
    const [a, b] = [dias[0], dias[6]];
    return `${formato({ day: 'numeric', month: 'short' }).format(a)} – ${formato({ day: 'numeric', month: 'short', year: 'numeric' }).format(b)}`;
  }

  // ---------- grilla ----------
  function destruirSortables() {
    for (const s of sortables.splice(0)) s.destroy();
  }

  function crearSortable(ul, recibe) {
    sortables.push(Sortable.create(ul, opcionesBase({
      group: { name: `calendario-${n}`, pull: true, put: recibe },
      sort: false,
      draggable: '.cal-tarjeta',
      filter: '.cal-tarjeta--pendiente',
      onStart: empezarArrastre,
      onEnd: soltar,
    })));
  }

  /** Arma las celdas del período (al navegar, al cambiar de modo o de permisos). Nunca durante un arrastre. */
  function armarGrilla(editar) {
    destruirSortables();
    celdas.clear();
    const hoy = claveDia(new Date());
    const mes = ancla.getMonth();
    diasSemana.replaceChildren(...dias.slice(0, 7).map((d) => h('span', {}, formato({ weekday: 'short' }).format(d))));
    lista.className = `calendario__celdas calendario__celdas--${modo}`;
    lista.replaceChildren(...dias.map((d) => {
      const k = claveDia(d);
      const ul = h('ul', { class: 'cal-dia__tarjetas', role: 'list', 'data-dia': k });
      const mas = h('button', { type: 'button', class: 'cal-dia__mas', hidden: true, title: t('vistas.calendario.verDia', { fecha: fechaMedia(d) }),
        onClick: () => { modo = 'semana'; ancla = d; for (const [m, b] of Object.entries(modos)) b.setAttribute('aria-pressed', String(m === modo)); repintar(); } });
      const agregar = editar ? h('button', { type: 'button', class: 'cal-dia__agregar', 'aria-label': t('vistas.calendario.agregar', { fecha: fechaMedia(d) }),
        title: t('vistas.calendario.agregar', { fecha: fechaMedia(d) }), onClick: () => nuevaTarjeta(k, d) }, icono('plus')) : null;
      const li = h('li', {
        class: ['cal-dia', modo === 'mes' && d.getMonth() !== mes && 'cal-dia--fuera', k === hoy && 'cal-dia--hoy'],
        'data-dia': k, 'aria-current': k === hoy ? 'date' : null,
      },
      h('div', { class: 'cal-dia__cabecera' },
        h('h3', { class: 'cal-dia__fecha' },
          h('span', { class: 'cal-dia__numero', 'aria-hidden': 'true' }, String(d.getDate())),
          h('span', { class: 'cal-dia__dia-semana', 'aria-hidden': 'true' }, formato({ weekday: 'short' }).format(d)),
          h('span', { class: 'solo-lectores' }, fechaLarga(d))),
        agregar),
      ul, mas);
      celdas.set(k, { li, ul, mas });
      if (editar) crearSortable(ul, true);
      return li;
    }));
    if (editar) crearSortable(sinFechaUl, false);
  }

  // ---------- tarjetas ----------
  const firmas = new WeakMap();

  function crearChip(cardId) {
    return h('li', { class: 'cal-tarjeta', 'data-card-id': cardId });
  }

  function pintarChip(li, x, comun, editar) {
    const c = x.card;
    const ahora = comun.ahora ?? new Date();
    const situacion = estadoVencimiento(c, ahora);
    const vence = fechaValida(c.dueDate);
    const color = comun.indice?.etiquetas?.get(c.id)?.[0]?.color ?? null;
    const pendiente = esTemporal(c.id);
    const firma = JSON.stringify([c.name, situacion, x.inicio, x.fin, x.desde, x.hasta, c.dueDate, color, editar, pendiente]);
    if (firmas.get(li) === firma) return;
    firmas.set(li, firma);
    li.className = ['cal-tarjeta', situacion && `cal-tarjeta--${situacion}`, x.varios && 'cal-tarjeta--barra',
      x.varios && !x.inicio && 'cal-tarjeta--sigue-antes', x.varios && !x.fin && 'cal-tarjeta--sigue-despues',
      color && Object.hasOwn(ETIQUETAS, color) && 'cal-tarjeta--color', pendiente && 'cal-tarjeta--pendiente'].filter(Boolean).join(' ');
    if (color && Object.hasOwn(ETIQUETAS, color)) li.style.setProperty('--cal-etiqueta', `var(--etq-${color})`);
    else li.style.removeProperty('--cal-etiqueta');
    li.setAttribute('aria-busy', pendiente ? 'true' : 'false');
    let detalle = '';
    if (vence) {
      detalle = x.varios
        ? t('vistas.calendario.tramo', { inicio: fechaMedia(fechaDeClave(x.desde)), fin: `${fechaMedia(vence)} ${hora(vence)}` })
        : t('vistas.calendario.vence', { fecha: `${fechaMedia(vence)} ${hora(vence)}` });
    }
    if (situacion === 'hecho') detalle += `, ${t('vistas.calendario.hecha')}`;
    else if (situacion === 'vencido' || situacion === 'pronto') detalle += `, ${t(`fechas.estado.${situacion}`)}`;
    const enlace = h('a', { class: 'cal-tarjeta__enlace', href: `/cards/${enc(c.id)}`, 'data-card-id': c.id,
      'aria-describedby': editar && vence ? idAyuda : null },
    situacion === 'hecho' ? icono('check') : null,
    h('span', { class: 'cal-tarjeta__nombre' }, c.name ?? ''),
    vence && x.fin ? h('span', { class: 'cal-tarjeta__hora', 'aria-hidden': 'true' }, hora(vence)) : null,
    detalle ? h('span', { class: 'solo-lectores' }, `, ${detalle.replace(/^, /, '')}`) : null);
    li.replaceChildren(enlace);
  }

  function pintarDias(estado, comun, editar) {
    const porDia = tarjetasPorDia(estado, boardId, dias[0], dias[dias.length - 1], comun.cumple ?? null);
    for (const [k, { ul, mas }] of celdas) {
      const todas = porDia.get(k) ?? [];
      const visibles = modo === 'mes' && todas.length > MAX_POR_DIA ? todas.slice(0, MAX_POR_DIA - 1) : todas;
      reconciliar(ul, visibles, (x) => x.card.id, (x) => {
        const li = crearChip(x.card.id);
        pintarChip(li, x, comun, editar);
        return li;
      }, (li, x) => pintarChip(li, x, comun, editar));
      const resto = todas.length - visibles.length;
      mas.hidden = resto === 0;
      if (resto) {
        mas.textContent = plural('vistas.calendario.mas', resto);
        mas.setAttribute('aria-label', `${mas.textContent} · ${mas.title}`);
      }
    }
    // La lista de las sin vencimiento se arma (y se ordena) sólo abierta: puede ser larga. Cerrada, sólo se cuentan.
    const sin = sinFecha.open ? tarjetasSinFecha(estado, boardId, comun.cumple ?? null) : [];
    const cuantas = sinFecha.open ? sin.length : contarSinFecha(estado, boardId, comun.cumple ?? null);
    sinFechaTitulo.textContent = plural('vistas.calendario.sinFecha', cuantas);
    sinFecha.hidden = !cuantas;
    reconciliar(sinFechaUl, sin, (c) => c.id, (c) => {
      const li = crearChip(c.id);
      pintarChip(li, { card: c, inicio: true, fin: true, varios: false, desde: '', hasta: '' }, comun, editar);
      return li;
    }, (li, c) => pintarChip(li, { card: c, inicio: true, fin: true, varios: false, desde: '', hasta: '' }, comun, editar));
  }

  /** Pinta en el próximo cuadro (varias pintadas seguidas del tablero se juntan en una). */
  let cuadro = 0;
  function pintar(estado, comun) {
    ultimo = [estado, comun];
    if (!cuadro) cuadro = requestAnimationFrame(() => { cuadro = 0; pintarYa(...ultimo); });
  }

  function pintarYa(estado, comun) {
    ultimo = [estado, comun];
    if (hayArrastre()) { pendiente = true; return; } // Sortable tiene el DOM: se pinta al soltar
    pendiente = false;
    const editar = !!ctx.caps().editar;
    calcularDias();
    const firma = `${modo}|${claveDia(dias[0])}|${editar}|${claveDia(new Date())}`;
    if (firma !== firmaGrilla) {
      firmaGrilla = firma;
      titulo.textContent = textoTitulo();
      armarGrilla(editar);
    }
    el.classList.toggle('calendario--lector', !editar);
    pintarDias(estado, comun, editar);
    if (enfocar) {
      const { dia, cardId } = enfocar;
      enfocar = null;
      el.querySelector(`.cal-dia__tarjetas[data-dia="${dia}"] .cal-tarjeta__enlace[data-card-id="${CSS.escape(cardId)}"]`)?.focus();
    }
  }

  /** Navegar o cambiar de modo responde ya (sin esperar al cuadro). */
  function repintar() {
    if (ultimo) pintarYa(...ultimo);
  }

  // ---------- mover el vencimiento ----------
  async function cambiarVencimiento(cardId, origen, destino) {
    const card = store.estado.cards.get(cardId);
    if (!card || esTemporal(cardId) || !ctx.caps().editar) return;
    const nuevas = vencimientoMovido({ dueDate: card.dueDate, startDate: store.estado.xCards?.get(cardId)?.startDate }, origen, destino);
    const due = nuevas?.dueDate;
    if (!due || due === card.dueDate) return;
    const escribir = ctxTarjeta({ store, cardId, caps: ctx.caps });
    const cambios = card.dueDate ? { dueDate: due } : { dueDate: due, isDueCompleted: false };
    const llamadas = [escribir.actualizar(cambios)];
    // El inicio no puede quedar después del vencimiento: se corre lo mismo (sin vencimiento previo, se saca).
    if ('startDate' in nuevas) llamadas.push(escribir.actualizarX({ startDate: nuevas.startDate }));
    const nueva = new Date(due);
    anunciar(t('vistas.calendario.movida', { nombre: card.name ?? '', fecha: `${fechaLarga(nueva)} ${hora(nueva)}` }));
    await Promise.allSettled(llamadas);
  }

  function soltar(evt) {
    const { item, from, to, oldIndex } = evt;
    const cambio = to !== from && to.dataset.dia;
    // El store manda: el nodo vuelve a su lugar y la pintada lo pone en el día nuevo.
    if (to !== from) from.insertBefore(item, from.children[oldIndex] ?? null);
    soltadoEn = performance.now();
    queueMicrotask(() => {
      try {
        if (cambio) cambiarVencimiento(item.dataset.cardId, from.dataset.dia, to.dataset.dia);
      } catch (e) { console.error(e); }
      terminarArrastre();
    });
  }
  const quitarAlSoltar = alTerminarArrastre(() => { if (pendiente) repintar(); });

  // Después de soltar, el clic que llega enseguida no abre la tarjeta.
  function alClic(e) {
    if (performance.now() - soltadoEn < 400) { e.preventDefault(); e.stopPropagation(); }
  }
  el.addEventListener('click', alClic, true);

  /** Alt+←/→ (un día) y Alt+↑/↓ (una semana) con el foco en una tarjeta del calendario. */
  function alTeclear(e) {
    if (!e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    const delta = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
    const enlace = e.target.closest?.('.cal-tarjeta__enlace');
    if (!delta || !enlace || !ctx.caps().editar) return;
    const origen = enlace.closest('[data-dia]')?.dataset.dia;
    if (!origen) return; // sin vencimiento: se le pone uno arrastrando o desde el detalle
    e.preventDefault();
    const cardId = enlace.dataset.cardId;
    const destino = claveDia(sumarDias(fechaDeClave(origen), delta));
    // El foco pasa a la tarjeta en su día nuevo en la pintada que la mueve.
    enfocar = { dia: destino, cardId };
    cambiarVencimiento(cardId, origen, destino);
    if (!celdas.has(destino)) irA(fechaDeClave(destino));
  }
  el.addEventListener('keydown', alTeclear);

  // ---------- crear desde un día ----------
  function nuevaTarjeta(clave, fecha) {
    const estado = store.estado;
    const listas = listasVisibles(estado, boardId).filter((l) => !esTemporal(l.id));
    if (!listas.length) { avisar(t('vistas.calendario.sinListas'), { tipo: 'info' }); return; }
    const sufijo = `${n}-${clave}`;
    const nombre = h('textarea', { id: `cal-nueva-nombre-${sufijo}`, rows: 2, maxLength: 1024, required: true });
    const elegida = listas.some((l) => l.id === listaElegida) ? listaElegida : listas[0].id;
    const selector = h('select', { id: `cal-nueva-lista-${sufijo}` },
      listas.map((l) => h('option', { value: l.id, selected: l.id === elegida }, l.name ?? '')));
    const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
    let modal = null;
    const enviar = () => {
      const name = nombre.value.replace(/\s+/g, ' ').trim();
      if (!name) { error.textContent = t('vistas.calendario.faltaNombre'); error.hidden = false; nombre.focus(); return; }
      listaElegida = selector.value;
      modal.cerrar();
      crearTarjeta(selector.value, name, nuevoVencimiento(null, clave));
    };
    nombre.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); enviar(); } });
    nombre.addEventListener('input', () => { error.hidden = true; });
    const form = h('form', { class: 'formulario', noValidate: true, onSubmit: (e) => { e.preventDefault(); enviar(); } },
      h('div', { class: 'campo' }, h('label', { htmlFor: nombre.id }, t('vistas.calendario.nombre')), nombre),
      h('div', { class: 'campo' }, h('label', { htmlFor: selector.id }, t('vistas.calendario.lista')), selector),
      error,
      h('div', { class: 'modal__acciones' },
        h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
        h('button', { type: 'submit', class: 'boton boton--primario' }, t('vistas.calendario.crear'))));
    modal = abrirModal({ titulo: t('vistas.calendario.nueva', { fecha: fechaLarga(fecha) }), contenido: form, enfocar: nombre });
  }

  async function crearTarjeta(listId, name, dueDate) {
    const estado = store.estado;
    const board = estado.boards.get(boardId);
    const enLista = [...estado.cards.values()].filter((c) => c.listId === listId).sort(porPosicion);
    const position = (enLista.at(-1)?.position ?? 0) + POS_GAP;
    const type = board?.defaultCardType ?? 'project';
    const tmp = idTemporal();
    store.upsert('cards', {
      id: tmp, boardId, listId, name, position, type, description: null, dueDate, isDueCompleted: false, stopwatch: null,
      commentsTotal: 0, coverAttachmentId: null, createdAt: new Date().toISOString(),
    });
    try {
      const r = await pedir('POST', `/api/lists/${enc(listId)}/cards`, { type, position, name, dueDate, isDueCompleted: false });
      store.lote(() => {
        store.quitar('cards', tmp);
        store.aplicar(r, 'cards');
      });
      const creada = r?.item ? store.estado.cards.get(String(r.item.id)) : null;
      if (creada && ctx.ocultaPorFiltro?.(creada)) avisar(t('filtros.creadaOculta', { nombre: name }), { tipo: 'info' });
    } catch (e) {
      console.error(e);
      store.quitar('cards', tmp);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  function destruir() {
    cancelAnimationFrame(cuadro);
    destruirSortables();
    quitarAlSoltar();
    el.removeEventListener('click', alClic, true);
    el.removeEventListener('keydown', alTeclear);
  }

  return { el, pintar, destruir };
}
