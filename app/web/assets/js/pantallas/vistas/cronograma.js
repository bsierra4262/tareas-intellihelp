// Vista Cronograma del tablero (?vista=cronograma): una barra por tarjeta, del inicio (startDate, /api/x/cards) al
// vencimiento (dueDate), agrupadas por lista o por miembro, en un SVG propio con escala día / semana / mes y hoy
// marcado con una línea lima. Sin inicio, la barra ocupa el día del vencimiento; sin vencimiento no aparece (se
// cuenta arriba). Respeta los filtros del tablero (`comun.cumple`).
// Editar: arrastrar la barra corre las dos fechas los mismos días; arrastrar un borde cambia sólo esa fecha (el
// izquierdo crea el inicio si no había). Con teclado (una sola barra en el orden de tabulación; ↑/↓ recorren las
// demás), con el foco en la barra: Alt+←/→ o [ ] corren las dos, Alt+Mayús+←/→ o { }
// cambia el vencimiento. Son PATCH optimistas (los mismos del detalle, por ctxTarjeta) que conservan la hora.
// Lo puro (barrasCronograma, moverBarra) se prueba en node.
import { h, icono } from '../../nucleo/dom.js';
import { t, plural, idioma } from '../../nucleo/i18n.js';
import { navegar } from '../../nucleo/rutas.js';
import { inicioDeDia } from '../../nucleo/fechas.js';
import { listasVisibles, porPosicion, estadoVencimiento } from '../../nucleo/selectores.js';
import { ETIQUETAS } from '../../nucleo/colores.js';
import { esTemporal } from '../tablero/lista.js';
import { sumarDias, fechaDeClave, tarjetasSinFecha, diasEntre } from './calendario.js';
import { claveDia, ctxTarjeta } from './comun.js';

const enc = encodeURIComponent;
const SVG_NS = 'http://www.w3.org/2000/svg';

// ---------------------------------------------------------------------------------------------------------------
// Puro

const fechaValida = (iso) => {
  if (!iso) return null;
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? null : d;
};
const compararId = (a, b) => String(a).length - String(b).length || (String(a) < String(b) ? -1 : String(a) > String(b) ? 1 : 0);


/**
 * Barras del cronograma agrupadas: `{id, grupo, barras: {cardId, inicio, fin, color}[]}[]`. `inicio`/`fin` son
 * claves de día `YYYY-MM-DD` (inclusive): el del inicio (o el del vencimiento si no hay inicio o si el inicio
 * quedó después) y el del vencimiento. Las tarjetas sin vencimiento no van. `color` = variable CSS de la primera
 * etiqueta (por posición) o null. Sólo tarjetas del tablero en listas visibles que pasan `filtro(card)`; con
 * `desde`/`hasta` (Date), sólo las que se cruzan con ese período.
 * - `agrupar: 'lista'`: un grupo por lista visible, en el orden del tablero (también si queda vacío).
 * - `agrupar: 'miembro'`: un grupo por persona con barras (por nombre) y "Sin asignar" al final; una tarjeta con
 *   varios miembros va en cada uno.
 * En cada grupo, por inicio, después por fin y por id. Pura.
 */
export function barrasCronograma(estado, boardId, filtro = null, { agrupar = 'lista', desde = null, hasta = null } = {}) {
  const listas = listasVisibles(estado, boardId);
  const visibles = new Set(listas.map((l) => l.id));
  const primero = desde ? claveDia(desde) : null;
  const ultimo = hasta ? claveDia(hasta) : null;

  const etiquetas = new Map(); // cardId → [label]
  for (const cl of estado.cardLabels?.values() ?? []) {
    const l = estado.labels?.get(cl.labelId);
    if (!l) continue;
    if (etiquetas.has(cl.cardId)) etiquetas.get(cl.cardId).push(l); else etiquetas.set(cl.cardId, [l]);
  }

  const barras = [];
  for (const card of estado.cards?.values() ?? []) {
    if (card.boardId !== boardId || !visibles.has(card.listId) || (filtro && !filtro(card))) continue;
    const vence = fechaValida(card.dueDate);
    if (!vence) continue;
    const fin = claveDia(vence);
    const comienzo = fechaValida(estado.xCards?.get(card.id)?.startDate);
    let inicio = comienzo ? claveDia(comienzo) : fin;
    if (inicio > fin) inicio = fin;
    if ((primero && fin < primero) || (ultimo && inicio > ultimo)) continue;
    const primera = (etiquetas.get(card.id) ?? []).sort(porPosicion)[0];
    const color = primera && Object.hasOwn(ETIQUETAS, primera.color) ? `--etq-${primera.color}` : null;
    barras.push({ cardId: card.id, inicio, fin, color, listId: card.listId });
  }
  const orden = (a, b) => (a.inicio < b.inicio ? -1 : a.inicio > b.inicio ? 1 : 0)
    || (a.fin < b.fin ? -1 : a.fin > b.fin ? 1 : 0) || compararId(a.cardId, b.cardId);
  barras.sort(orden);
  const sinLista = ({ listId, ...b }) => b;

  if (agrupar === 'miembro') {
    const porUsuario = new Map();
    const conMiembro = new Set();
    for (const m of estado.cardMemberships?.values() ?? []) {
      if (porUsuario.has(m.userId)) porUsuario.get(m.userId).add(m.cardId); else porUsuario.set(m.userId, new Set([m.cardId]));
    }
    const grupos = [];
    for (const [userId, cards] of porUsuario) {
      const suyas = barras.filter((b) => cards.has(b.cardId));
      if (!suyas.length) continue;
      for (const b of suyas) conMiembro.add(b.cardId);
      const u = estado.users?.get(userId);
      grupos.push({ id: `u:${userId}`, grupo: String(u?.name || u?.username || userId), barras: suyas.map(sinLista) });
    }
    grupos.sort((a, b) => a.grupo.localeCompare(b.grupo, idioma()) || compararId(a.id, b.id));
    const sinAsignar = barras.filter((b) => !conMiembro.has(b.cardId));
    if (sinAsignar.length) grupos.push({ id: 'u:', grupo: t('vistas.cronograma.sinAsignar'), barras: sinAsignar.map(sinLista) });
    return grupos;
  }

  return listas.map((l) => ({
    id: `l:${l.id}`,
    grupo: String(l.name ?? ''),
    barras: barras.filter((b) => b.listId === l.id).map(sinLista),
  }));
}

/**
 * Cambios de fecha (`{dueDate?, startDate?}`, ISO) al correr `dias` días una barra con `{dueDate, startDate}`:
 * `modo` 'mover' corre las dos; 'fin' sólo el vencimiento (nunca antes del inicio); 'inicio' sólo el inicio (nunca
 * después del vencimiento; sin inicio, hacia la izquierda crea uno a las 00:00 de ese día). Conserva la hora. `{}`
 * si nada cambia. Pura.
 */
export function moverBarra({ dueDate, startDate = null }, modo, dias) {
  const vence = fechaValida(dueDate);
  const inicio = fechaValida(startDate);
  if (!vence || !dias) return {};
  if (modo === 'mover') {
    const cambios = { dueDate: sumarDias(vence, dias).toISOString() };
    if (inicio) cambios.startDate = sumarDias(inicio, dias).toISOString();
    return cambios;
  }
  if (modo === 'fin') {
    let nuevo = sumarDias(vence, dias);
    if (inicio && claveDia(nuevo) < claveDia(inicio)) nuevo = sumarDias(vence, diasEntre(claveDia(vence), claveDia(inicio)));
    if (inicio && nuevo < inicio) nuevo = new Date(inicio);
    return nuevo.getTime() === vence.getTime() ? {} : { dueDate: nuevo.toISOString() };
  }
  if (modo === 'inicio') {
    if (!inicio) {
      if (dias >= 0) return {};
      return { startDate: sumarDias(inicioDeDia(vence), dias).toISOString() };
    }
    let nuevo = sumarDias(inicio, dias);
    if (claveDia(nuevo) > claveDia(vence)) nuevo = sumarDias(inicio, diasEntre(claveDia(inicio), claveDia(vence)));
    if (nuevo > vence) nuevo = new Date(vence);
    return nuevo.getTime() === inicio.getTime() ? {} : { startDate: nuevo.toISOString() };
  }
  return {};
}

// ---------------------------------------------------------------------------------------------------------------
// Navegador

/** Escalas: px por día, días que se ven y cuánto corre Anterior/Siguiente. */
const ESCALAS = {
  dia: { px: 44, dias: 35, paso: 28 },
  semana: { px: 14, dias: 112, paso: 56 },
  mes: { px: 4, dias: 366, paso: 182 },
};
const ALTO_FILA = 36;
const ALTO_CABECERA = 44;
const BORDE = 8; // px de cada borde que se agarra para estirar

const locale = () => (idioma() === 'en' ? 'en-US' : 'es-AR');
// Los Intl.DateTimeFormat se reusan (crear uno por barra costaba la mayor parte de una pintada con cientos).
const formatos = new Map();
const formato = (opciones) => {
  const clave = locale() + JSON.stringify(opciones);
  if (!formatos.has(clave)) formatos.set(clave, new Intl.DateTimeFormat(locale(), opciones));
  return formatos.get(clave);
};
const fechaMedia = (d) => formato({ day: 'numeric', month: 'long' }).format(d);
let contador = 0;

function s(tag, attrs = {}, ...hijos) {
  const el = document.createElementNS(SVG_NS, tag);
  for (const [n, v] of Object.entries(attrs)) if (v != null && v !== false) el.setAttribute(n, String(v));
  for (const x of hijos) if (x != null) el.append(typeof x === 'string' ? document.createTextNode(x) : x);
  return el;
}

/** Primer día que se ve con la escala `escala` alrededor de `ancla`. */
function inicioVentana(escala, ancla, primerDia) {
  const d = inicioDeDia(ancla);
  if (escala === 'mes') return new Date(d.getFullYear(), d.getMonth() - 1, 1);
  const semana = sumarDias(d, -((d.getDay() - primerDia + 7) % 7));
  return sumarDias(semana, escala === 'dia' ? -7 : -14);
}

/**
 * Crea la vista. ctx = {store, boardId, caps(): {editar, …}}.
 * Devuelve {el, pintar(estado, comun), destruir()}; comun = {ahora, cumple, filtrando}.
 */
export function crearCronograma(ctx) {
  const { store, boardId } = ctx;
  const n = ++contador;
  const primerDia = idioma() === 'en' ? 0 : 1;
  let escala = 'dia';
  let agrupar = 'lista';
  let ancla = new Date();
  let ultimo = null;
  let firma = '';
  let arrastre = null; // {g, cardId, modo, x0, dias, rects}
  let pendiente = false;
  let llevarAHoy = true;
  let enfocar = null; // [grupoId, cardId] a enfocar después de pintar
  let activa = null; // [grupoId, cardId] de la barra con tabindex 0 (una sola: las demás se recorren con ↑/↓)

  const titulo = h('h2', { class: 'cronograma__titulo', 'aria-live': 'polite' });
  const botonNav = (clave, ic, accion) => h('button', { type: 'button', class: 'boton boton--chico cronograma__nav',
    'aria-label': t(`vistas.cronograma.${clave}`), title: t(`vistas.cronograma.${clave}`), onClick: accion }, icono(ic));
  const grupoBotones = (etiqueta, valores, actual, elegir) => {
    const botones = Object.fromEntries(valores.map((v) => [v, h('button', { type: 'button', class: 'cronograma__opcion',
      'aria-pressed': String(v === actual()), onClick: () => elegir(v) }, t(`vistas.cronograma.${v}`))]));
    const el = h('div', { class: 'cronograma__opciones', role: 'group', 'aria-label': t(`vistas.cronograma.${etiqueta}`) },
      h('span', { class: 'cronograma__opciones-etiqueta', 'aria-hidden': 'true' }, t(`vistas.cronograma.${etiqueta}`)),
      Object.values(botones));
    const marcar = () => { for (const [v, b] of Object.entries(botones)) b.setAttribute('aria-pressed', String(v === actual())); };
    return { el, marcar };
  };
  const escalas = grupoBotones('escala', ['dia', 'semana', 'mes'], () => escala, (v) => { escala = v; escalas.marcar(); llevarAHoy = true; repintar(); });
  const agrupaciones = grupoBotones('agrupar', ['lista', 'miembro'], () => agrupar, (v) => { agrupar = v; agrupaciones.marcar(); repintar(); });
  const sinFechas = h('p', { class: 'cronograma__sin-fechas' });
  const herramientas = h('div', { class: 'cronograma__herramientas' },
    h('div', { class: 'cronograma__navegar' },
      botonNav('anterior', 'chevron-left', () => mover(-1)),
      h('button', { type: 'button', class: 'boton boton--chico', onClick: () => { ancla = new Date(); llevarAHoy = true; repintar(); } }, t('vistas.cronograma.hoy')),
      botonNav('siguiente', 'chevron-right', () => mover(1))),
    titulo, escalas.el, agrupaciones.el);
  const nombres = h('ol', { class: 'cronograma__nombres', role: 'list' });
  const lienzo = h('div', { class: 'cronograma__lienzo' });
  const marco = h('div', { class: 'cronograma__marco' }, nombres, lienzo);
  const vacio = h('p', { class: 'cronograma__vacio', hidden: true }, t('vistas.cronograma.vacio'));
  const idAyuda = `cronograma-ayuda-${n}`;
  const ayuda = h('p', { id: idAyuda, class: 'solo-lectores' }, t('vistas.cronograma.ayuda'));
  const anuncio = h('div', { class: 'solo-lectores', 'aria-live': 'polite', 'aria-atomic': 'true' });
  const el = h('section', { class: 'cronograma', 'aria-label': t('vistas.cronograma.region') },
    herramientas, sinFechas, marco, vacio, ayuda, anuncio);

  function anunciar(texto) {
    anuncio.textContent = '';
    requestAnimationFrame(() => { anuncio.textContent = texto; });
  }

  function mover(sentido) {
    ancla = sumarDias(ancla, ESCALAS[escala].paso * sentido);
    repintar();
  }

  function repintar() {
    firma = '';
    if (ultimo) pintar(...ultimo);
  }

  function textoRango(card, x) {
    const nombre = card.name ?? '';
    const vence = fechaValida(card.dueDate);
    let texto = x.inicio === x.fin
      ? t('vistas.cronograma.barraDia', { nombre, fecha: fechaMedia(vence) })
      : t('vistas.cronograma.barra', { nombre, inicio: fechaMedia(fechaDeClave(x.inicio)), fin: fechaMedia(vence) });
    const situacion = estadoVencimiento(card, ultimo?.[1]?.ahora ?? new Date());
    if (situacion === 'hecho') texto += `, ${t('vistas.cronograma.hecha')}`;
    else if (situacion === 'vencido' || situacion === 'pronto') texto += `, ${t(`fechas.estado.${situacion}`)}`;
    return texto;
  }

  // ---------- dibujo ----------
  function cabecera(dias, px, ancho) {
    const g = s('g', { class: 'cronograma__cabecera' });
    g.append(s('rect', { class: 'cronograma__cabecera-fondo', x: 0, y: 0, width: ancho, height: ALTO_CABECERA }));
    const mesCorto = formato({ month: 'short', year: 'numeric' });
    dias.forEach((d, i) => {
      const x = i * px;
      const primeroDeMes = d.getDate() === 1;
      if (escala !== 'mes' && (d.getDay() === 0 || d.getDay() === 6)) g.append(s('rect', { class: 'cronograma__finde', x, y: ALTO_CABECERA, width: px, height: '100%' }));
      if (escala === 'dia') {
        g.append(s('line', { class: 'cronograma__linea', x1: x, x2: x, y1: ALTO_CABECERA - 18, y2: '100%' }));
        g.append(s('text', { class: 'cronograma__dia', x: x + px / 2, y: ALTO_CABECERA - 6, 'text-anchor': 'middle' }, String(d.getDate())));
        if (primeroDeMes || i === 0) g.append(s('text', { class: 'cronograma__mes', x: x + 4, y: 16 }, mesCorto.format(d)));
      } else if (escala === 'semana') {
        if (d.getDay() === primerDia) {
          g.append(s('line', { class: 'cronograma__linea', x1: x, x2: x, y1: ALTO_CABECERA - 18, y2: '100%' }));
          g.append(s('text', { class: 'cronograma__dia', x: x + 4, y: ALTO_CABECERA - 6 }, String(d.getDate())));
        }
        if (primeroDeMes || i === 0) g.append(s('text', { class: 'cronograma__mes', x: x + 4, y: 16 }, mesCorto.format(d)));
      } else if (primeroDeMes || i === 0) {
        g.append(s('line', { class: 'cronograma__linea', x1: x, x2: x, y1: 0, y2: '100%' }));
        g.append(s('text', { class: 'cronograma__mes', x: x + 4, y: ALTO_CABECERA - 12 }, mesCorto.format(d)));
      }
    });
    return g;
  }

  function dibujarBarra(x, grupoId, card, px, desde, y, editar) {
    const ini = Math.max(0, diasEntre(claveDia(desde), x.inicio));
    const finDia = diasEntre(claveDia(desde), x.fin);
    const izquierda = ini * px;
    const ancho = Math.max(6, (finDia - ini + 1) * px - 2); // en la escala mes un día mide 4 px: mínimo visible y agarrable
    const sigueAntes = diasEntre(claveDia(desde), x.inicio) < 0;
    const situacion = estadoVencimiento(card, ultimo?.[1]?.ahora ?? new Date());
    const pendienteCard = esTemporal(card.id);
    const texto = textoRango(card, x);
    const g = s('g', {
      class: ['cronograma__barra', situacion && `cronograma__barra--${situacion}`, x.color && 'cronograma__barra--color',
        sigueAntes && 'cronograma__barra--sigue-antes', editar && !pendienteCard && 'cronograma__barra--editable'].filter(Boolean).join(' '),
      tabindex: -1, role: 'button', 'aria-label': texto, 'aria-describedby': editar ? idAyuda : null,
      'data-card-id': card.id, 'data-grupo': grupoId, 'data-x': izquierda + 1, 'data-ancho': ancho,
    });
    if (x.color) g.style.setProperty('--barra-color', `var(${x.color})`);
    const cuerpo = s('rect', { class: 'cronograma__cuerpo', x: izquierda + 1, y: y + 7, width: ancho, height: ALTO_FILA - 14, rx: 4 });
    g.append(cuerpo);
    if (situacion === 'hecho' && ancho >= 22) g.append(s('path', { class: 'cronograma__hecha', d: `M${izquierda + 8} ${y + 18} l3 3 l6 -6` }));
    if (editar && !pendienteCard && ancho >= 3 * BORDE) { // barras muy angostas: sólo se mueven (o con teclado)
      g.append(s('rect', { class: 'cronograma__borde cronograma__borde--inicio', 'data-modo': 'inicio', x: izquierda + 1 - 2, y: y + 4, width: BORDE, height: ALTO_FILA - 8 }));
      g.append(s('rect', { class: 'cronograma__borde cronograma__borde--fin', 'data-modo': 'fin', x: izquierda + 1 + ancho - BORDE + 2, y: y + 4, width: BORDE, height: ALTO_FILA - 8 }));
    }
    return g;
  }

  function pintar(estado, comun = {}) {
    ultimo = [estado, comun];
    if (arrastre) { pendiente = true; return; }
    pendiente = false;
    const editar = !!ctx.caps().editar;
    const { px, dias: nDias } = ESCALAS[escala];
    const desde = inicioVentana(escala, ancla, primerDia);
    const dias = Array.from({ length: nDias }, (_, i) => sumarDias(desde, i));
    const hasta = dias.at(-1);
    const grupos = barrasCronograma(estado, boardId, comun.cumple ?? null, { agrupar, desde, hasta });
    const sinFecha = tarjetasSinFecha(estado, boardId, comun.cumple ?? null).length;
    const hoy = claveDia(new Date());
    const ahora = comun.ahora ?? new Date();
    // La situación (vencida, pronto…) cambia sola con la hora: va en la firma para que el reloj del tablero repinte.
    const datosFirma = grupos.map((g) => [g.id, g.grupo, g.barras.map((b) => {
      const c = estado.cards.get(b.cardId);
      return [b.cardId, b.inicio, b.fin, b.color, c?.name, c?.dueDate, estadoVencimiento(c, ahora), esTemporal(b.cardId)];
    })]);
    const nueva = JSON.stringify([escala, agrupar, claveDia(desde), hoy, editar, sinFecha, idioma(), datosFirma]);
    if (nueva === firma) return;
    firma = nueva;

    titulo.textContent = `${formato({ day: 'numeric', month: 'short' }).format(desde)} – ${formato({ day: 'numeric', month: 'short', year: 'numeric' }).format(hasta)}`;
    sinFechas.textContent = sinFecha ? plural('vistas.cronograma.sinFechas', sinFecha) : '';
    sinFechas.hidden = !sinFecha;
    el.classList.toggle('cronograma--lector', !editar);
    // Filas: un encabezado por grupo con barras y una fila por barra. Sin ninguna, un solo mensaje y sin grilla.
    const conBarras = grupos.filter((g) => g.barras.length);
    vacio.hidden = conBarras.length > 0;
    marco.hidden = !conBarras.length;
    const filas = [];
    for (const g of conBarras) {
      filas.push({ tipo: 'grupo', g });
      for (const b of g.barras) filas.push({ tipo: 'barra', g, b, card: estado.cards.get(b.cardId) });
    }
    const ancho = nDias * px;
    const alto = ALTO_CABECERA + filas.length * ALTO_FILA;
    const activo = document.activeElement;
    const enfocada = enfocar ?? (el.contains(activo) && activo?.dataset?.cardId ? [activo.dataset.grupo, activo.dataset.cardId] : null);
    enfocar = null;

    nombres.replaceChildren(h('li', { class: 'cronograma__nombre cronograma__nombre--cabecera', 'aria-hidden': 'true' }, t('vistas.cronograma.tarjetas')),
      ...filas.map((f) => {
        if (f.tipo === 'grupo') {
          return h('li', { class: 'cronograma__nombre cronograma__nombre--grupo' },
            h('h3', { class: 'cronograma__grupo' }, f.g.grupo || '—', h('span', { class: 'cronograma__cuenta' }, ` · ${f.g.barras.length}`)));
        }
        return h('li', { class: 'cronograma__nombre' },
          h('a', { class: 'cronograma__enlace', href: `/cards/${enc(f.b.cardId)}`, tabIndex: -1 }, f.card?.name ?? ''));
      }));

    const svg = s('svg', { class: 'cronograma__svg', width: ancho, height: alto, viewBox: `0 0 ${ancho} ${alto}`, role: 'group',
      'aria-label': t('vistas.cronograma.region') });
    svg.append(cabecera(dias, px, ancho));
    filas.forEach((f, i) => {
      const y = ALTO_CABECERA + i * ALTO_FILA;
      if (f.tipo === 'grupo') svg.append(s('rect', { class: 'cronograma__fila-grupo', x: 0, y, width: ancho, height: ALTO_FILA }));
      else svg.append(s('line', { class: 'cronograma__fila-linea', x1: 0, x2: ancho, y1: y + ALTO_FILA - 0.5, y2: y + ALTO_FILA - 0.5 }));
    });
    const iHoy = diasEntre(claveDia(desde), hoy);
    const xHoy = iHoy * px + px / 2;
    filas.forEach((f, i) => {
      if (f.tipo === 'barra' && f.card) svg.append(dibujarBarra(f.b, f.g.id, f.card, px, desde, ALTO_CABECERA + i * ALTO_FILA, editar));
    });
    if (iHoy >= 0 && iHoy < nDias) {
      svg.append(s('line', { class: 'cronograma__hoy', x1: xHoy, x2: xHoy, y1: 0, y2: alto, 'aria-hidden': 'true' }));
    }
    lienzo.replaceChildren(svg);

    const elegida = buscarBarra(enfocada) ?? buscarBarra(activa) ?? lienzo.querySelector('.cronograma__barra');
    if (elegida) activar(elegida, !!enfocada);
    if (llevarAHoy) {
      llevarAHoy = false;
      requestAnimationFrame(() => {
        if (iHoy >= 0 && iHoy < nDias) marco.scrollLeft = Math.max(0, xHoy - (marco.clientWidth - nombres.offsetWidth) / 3);
      });
    }
  }

  function buscarBarra(par) {
    if (!par) return null;
    return lienzo.querySelector(`.cronograma__barra[data-grupo="${CSS.escape(par[0])}"][data-card-id="${CSS.escape(par[1])}"]`)
      ?? lienzo.querySelector(`.cronograma__barra[data-card-id="${CSS.escape(par[1])}"]`);
  }

  /** Deja a `g` como la única barra con tabindex 0 (y la enfoca si `foco`). */
  function activar(g, foco = false) {
    for (const otra of lienzo.querySelectorAll('.cronograma__barra[tabindex="0"]')) if (otra !== g) otra.setAttribute('tabindex', '-1');
    g.setAttribute('tabindex', '0');
    activa = [g.dataset.grupo, g.dataset.cardId];
    if (foco) g.focus({ preventScroll: true });
  }

  // ---------- editar ----------
  async function aplicar(cardId, modo, dias, grupoId) {
    const card = store.estado.cards.get(cardId);
    if (!card || esTemporal(cardId) || !ctx.caps().editar) return;
    const startDate = store.estado.xCards?.get(cardId)?.startDate ?? null;
    const cambios = moverBarra({ dueDate: card.dueDate, startDate }, modo, dias);
    if (!Object.keys(cambios).length) return;
    const escribir = ctxTarjeta({ store, cardId, caps: ctx.caps });
    const llamadas = [];
    if (cambios.dueDate) llamadas.push(escribir.actualizar({ dueDate: cambios.dueDate }));
    if ('startDate' in cambios) llamadas.push(escribir.actualizarX({ startDate: cambios.startDate }));
    if (grupoId) enfocar = [grupoId, cardId];
    const resultados = await Promise.allSettled(llamadas);
    // Se anuncia cuando el servidor respondió los dos PATCH; si alguno falló, ya avisó ctxTarjeta (y el store volvió).
    if (resultados.some((r) => r.status === 'rejected')) return;
    const fin = new Date(cambios.dueDate ?? card.dueDate);
    const ini = fechaValida('startDate' in cambios ? cambios.startDate : startDate) ?? fin;
    anunciar(t('vistas.cronograma.movida', { nombre: card.name ?? '', inicio: fechaMedia(ini), fin: fechaMedia(fin) }));
  }

  function alTeclear(e) {
    const g = e.target.closest?.('.cronograma__barra');
    if (!g) return;
    if (e.key === 'Enter' && !e.altKey && !e.ctrlKey && !e.metaKey) {
      e.preventDefault();
      navegar(`/cards/${enc(g.dataset.cardId)}`);
      return;
    }
    // ↑/↓ (Inicio/Fin): otra barra (tabindex itinerante).
    const paso = { ArrowUp: -1, ArrowDown: 1, Home: -Infinity, End: Infinity }[e.key];
    if (paso && !e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
      e.preventDefault();
      const todas = [...lienzo.querySelectorAll('.cronograma__barra')];
      const i = Number.isFinite(paso) ? todas.indexOf(g) + paso : (paso < 0 ? 0 : todas.length - 1);
      const otra = todas[Math.max(0, Math.min(todas.length - 1, i))];
      if (otra) activar(otra, true);
      return;
    }
    if (e.metaKey || !ctx.caps().editar) return;
    // [ y ] corren la barra un día; con Mayúscula ({ y }), sólo el vencimiento. No se miran Ctrl/Alt: en teclados
    // como el español los corchetes salen con AltGr (= Ctrl+Alt en Windows).
    const corchete = { '[': -1, ']': 1, '{': -1, '}': 1 }[e.key];
    if (corchete) {
      e.preventDefault();
      aplicar(g.dataset.cardId, e.shiftKey || e.key === '{' || e.key === '}' ? 'fin' : 'mover', corchete, g.dataset.grupo);
      return;
    }
    if (!e.altKey || e.ctrlKey) return;
    const delta = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
    if (!delta) return;
    e.preventDefault();
    aplicar(g.dataset.cardId, e.shiftKey ? 'fin' : 'mover', delta, g.dataset.grupo);
  }

  // Arrastre con puntero (mouse, lápiz o dedo): la barra se corre mientras se mueve; al soltar se escribe.
  function alApretar(e) {
    if (e.button !== 0 || !ctx.caps().editar) return;
    const g = e.target.closest?.('.cronograma__barra--editable');
    if (!g) return;
    e.preventDefault(); // sin selección de texto ni arrastre nativo; el foco se pone a mano
    activar(g, true);
    const modo = e.target.dataset?.modo ?? 'mover';
    arrastre = { g, cardId: g.dataset.cardId, grupo: g.dataset.grupo, modo, x0: e.clientX, dias: 0, movio: false,
      x: Number(g.dataset.x), ancho: Number(g.dataset.ancho), id: e.pointerId };
    g.setPointerCapture(e.pointerId);
    g.classList.add('cronograma__barra--arrastrando');
  }

  function alMover(e) {
    if (!arrastre || e.pointerId !== arrastre.id) return;
    const px = ESCALAS[escala].px;
    const dx = e.clientX - arrastre.x0;
    if (Math.abs(dx) > 3) arrastre.movio = true;
    const dias = Math.round(dx / px);
    if (dias === arrastre.dias) return;
    arrastre.dias = dias;
    const cuerpo = arrastre.g.querySelector('.cronograma__cuerpo');
    let { x, ancho } = arrastre;
    if (arrastre.modo === 'mover') x += dias * px;
    else if (arrastre.modo === 'fin') ancho = Math.max(px - 2, ancho + dias * px);
    else { const corrida = Math.min(dias * px, ancho - px + 2); x += corrida; ancho -= corrida; }
    cuerpo.setAttribute('x', x);
    cuerpo.setAttribute('width', ancho);
    // Los bordes y el tilde acompañan al cuerpo.
    arrastre.g.querySelector('.cronograma__borde--inicio')?.setAttribute('x', x - 2);
    arrastre.g.querySelector('.cronograma__borde--fin')?.setAttribute('x', x + ancho - BORDE + 2);
    arrastre.g.querySelector('.cronograma__hecha')?.setAttribute('transform', `translate(${x - arrastre.x} 0)`);
  }

  let soltadoEn = -Infinity;
  function alSoltar(e) {
    if (!arrastre || e.pointerId !== arrastre.id) return;
    const a = arrastre;
    arrastre = null;
    a.g.classList.remove('cronograma__barra--arrastrando');
    if (a.movio) soltadoEn = performance.now();
    // aplicar() deja el cambio optimista en el store antes de volver: la pintada ya ve las fechas nuevas. Si no
    // cambió nada (cancelado, o el borde no se podía correr), la barra vuelve a su lugar.
    if (e.type === 'pointerup' && a.dias) aplicar(a.cardId, a.modo, a.dias, a.grupo);
    if (a.dias || pendiente) repintar();
  }

  function alClic(e) {
    const g = e.target.closest?.('.cronograma__barra');
    if (!g) return;
    if (performance.now() - soltadoEn < 400) return; // el clic que sigue a un arrastre no abre la tarjeta
    navegar(`/cards/${enc(g.dataset.cardId)}`);
  }

  lienzo.addEventListener('keydown', alTeclear);
  lienzo.addEventListener('pointerdown', alApretar);
  lienzo.addEventListener('pointermove', alMover);
  lienzo.addEventListener('pointerup', alSoltar);
  lienzo.addEventListener('pointercancel', alSoltar);
  lienzo.addEventListener('click', alClic);

  function destruir() {
    lienzo.removeEventListener('keydown', alTeclear);
    lienzo.removeEventListener('pointerdown', alApretar);
    lienzo.removeEventListener('pointermove', alMover);
    lienzo.removeEventListener('pointerup', alSoltar);
    lienzo.removeEventListener('pointercancel', alSoltar);
    lienzo.removeEventListener('click', alClic);
  }

  return { el, pintar, destruir };
}
