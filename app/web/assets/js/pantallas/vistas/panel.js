// Vista Panel del tablero (?vista=panel): cuatro gráficos de las tarjetas que se ven (listas visibles y filtros
// del tablero): barras por lista, por miembro y por etiqueta, y un anillo por estado del vencimiento. Cada gráfico
// tiene al lado la tabla con los números (la versión accesible: el lienzo sólo lleva un nombre que la señala).
// Chart.js (vendor, UMD) se pide con un <script src> recién al abrir esta vista. Con la CSP estricta: Chart.js
// sólo toca el tamaño del <canvas> por CSSOM (el.style.x = …, que la CSP no bloquea) y el alto de cada gráfico lo
// pone una variable CSS con setProperty. Los colores salen de variables CSS (css/graficos.css) leídas con
// getComputedStyle, y se vuelven a leer al cambiar el tema.
// Lo puro (datosPanel) se prueba en node.
import { h } from '../../nucleo/dom.js';
import { t, plural, idioma } from '../../nucleo/i18n.js';
import { listasVisibles, porPosicion, estadoVencimiento } from '../../nucleo/selectores.js';
import { ETIQUETAS, COLORES_LISTA } from '../../nucleo/colores.js';

const URL_CHART = new URL('../../../vendor/chart.js-4.4.8/chart.umd.js', import.meta.url).href;

/** Orden del anillo: lo urgente primero; el rojo y el verde nunca quedan juntos (daltonismo). */
const ESTADOS = ['vencido', 'pronto', 'futuro', 'hecho', 'sin'];

// ---------------------------------------------------------------------------------------------------------------
// Puro

const nombre = (x, otro) => (x == null || String(x).trim() === '' ? otro : String(x));
const porNombre = (a, b) => a.etiqueta.localeCompare(b.etiqueta, idioma()) || 0;

/**
 * Los números del panel. Cuenta las tarjetas del tablero en listas visibles que pasan `filtro(card)` (null =
 * todas). Cada serie es `{etiqueta, valor, color}[]` con `color` = nombre de una variable CSS (`--…`):
 * - porLista: una entrada por lista visible, en el orden del tablero (también las vacías); color de la lista o
 *   el de la serie.
 * - porMiembro / porEtiqueta: una entrada por persona / etiqueta con tarjetas (de más a menos; a igualdad, por
 *   nombre) y al final "Sin asignar" / "Sin etiquetas" (si hay). Una tarjeta cuenta una vez en cada uno.
 * - porVencimiento: las cinco situaciones `{clave, etiqueta, valor, color}` (vencido, pronto, futuro, hecho,
 *   sin), siempre las cinco; suman el total de tarjetas.
 * Pura.
 */
export function datosPanel(estado, boardId, filtro = null, ahora = new Date()) {
  const listas = listasVisibles(estado, boardId);
  const porLista = new Map(listas.map((l) => [l.id, 0]));
  const tarjetas = [...(estado.cards?.values() ?? [])]
    .filter((c) => c.boardId === boardId && porLista.has(c.listId) && (!filtro || filtro(c)));
  const ids = new Set(tarjetas.map((c) => c.id));

  for (const c of tarjetas) porLista.set(c.listId, porLista.get(c.listId) + 1);

  const miembros = new Map(); // userId → n
  const conMiembro = new Set();
  for (const m of estado.cardMemberships?.values() ?? []) {
    if (!ids.has(m.cardId)) continue;
    const clave = `${m.cardId}|${m.userId}`;
    if (conMiembro.has(clave)) continue;
    conMiembro.add(clave);
    miembros.set(m.userId, (miembros.get(m.userId) ?? 0) + 1);
  }
  const tarjetasConMiembro = new Set([...conMiembro].map((k) => k.split('|')[0]));

  const etiquetas = new Map(); // labelId → n
  const conEtiqueta = new Set();
  for (const cl of estado.cardLabels?.values() ?? []) {
    const label = estado.labels?.get(cl.labelId);
    if (!ids.has(cl.cardId) || !label) continue;
    const clave = `${cl.cardId}|${cl.labelId}`;
    if (conEtiqueta.has(clave)) continue;
    conEtiqueta.add(clave);
    etiquetas.set(cl.labelId, (etiquetas.get(cl.labelId) ?? 0) + 1);
  }
  const tarjetasConEtiqueta = new Set([...conEtiqueta].map((k) => k.split('|')[0]));

  const vencimiento = Object.fromEntries(ESTADOS.map((e) => [e, 0]));
  for (const c of tarjetas) vencimiento[estadoVencimiento(c, ahora) ?? 'sin']++;

  const deMasAMenos = (a, b) => b.valor - a.valor || porNombre(a, b);
  const sinNombre = t('vistas.panel.sinNombre');
  const porMiembro = [...miembros].map(([userId, valor]) => ({
    etiqueta: nombre(estado.users?.get(userId)?.name || estado.users?.get(userId)?.username, sinNombre),
    valor,
    color: '--grafico-serie',
  })).sort(deMasAMenos);
  const sinAsignar = tarjetas.length - tarjetasConMiembro.size;
  if (sinAsignar) porMiembro.push({ etiqueta: t('vistas.panel.sinAsignar'), valor: sinAsignar, color: '--grafico-sin' });

  const porEtiqueta = [...etiquetas].map(([labelId, valor]) => {
    const l = estado.labels.get(labelId);
    return {
      etiqueta: nombre(l.name, sinNombre),
      valor,
      color: Object.hasOwn(ETIQUETAS, l.color) ? `--etq-${l.color}` : '--grafico-serie',
      orden: l,
    };
  }).sort((a, b) => b.valor - a.valor || porPosicion(a.orden, b.orden)).map(({ orden, ...x }) => x);
  const sinEtiquetas = tarjetas.length - tarjetasConEtiqueta.size;
  if (sinEtiquetas) porEtiqueta.push({ etiqueta: t('vistas.panel.sinEtiquetas'), valor: sinEtiquetas, color: '--grafico-sin' });

  return {
    total: tarjetas.length,
    porLista: listas.map((l) => ({
      etiqueta: nombre(l.name, sinNombre),
      valor: porLista.get(l.id),
      color: l.color && Object.hasOwn(COLORES_LISTA, l.color) ? `--lista-${l.color}` : '--grafico-serie',
    })),
    porMiembro,
    porEtiqueta,
    porVencimiento: ESTADOS.map((clave) => ({
      clave,
      etiqueta: t(`vistas.panel.vencimiento.${clave}`),
      valor: vencimiento[clave],
      color: `--grafico-${clave}`,
    })),
  };
}

// ---------------------------------------------------------------------------------------------------------------
// Navegador

let promesaChart = null;

/** Carga Chart.js una sola vez (UMD: deja `window.Chart`). Si falla, el próximo intento lo vuelve a pedir. */
function cargarChart() {
  if (globalThis.Chart) return Promise.resolve(globalThis.Chart);
  promesaChart ??= new Promise((ok, mal) => {
    const s = document.createElement('script');
    s.src = URL_CHART;
    s.async = true;
    s.onload = () => (globalThis.Chart ? ok(globalThis.Chart) : mal(new Error('Chart.js no quedó cargado')));
    s.onerror = () => { s.remove(); mal(new Error('No se pudo cargar Chart.js')); };
    document.head.append(s);
  }).catch((e) => { promesaChart = null; throw e; });
  return promesaChart;
}

const ALTO_FILA = 32; // px por barra (barras horizontales)
const formatoNumero = () => new Intl.NumberFormat(idioma() === 'en' ? 'en-US' : 'es-AR');
const formatoPorcentaje = () => new Intl.NumberFormat(idioma() === 'en' ? 'en-US' : 'es-AR', { style: 'percent', maximumFractionDigits: 0 });

const GRAFICOS = [
  { id: 'porLista', tipo: 'barras', columna: 'lista' },
  { id: 'porMiembro', tipo: 'barras', columna: 'miembro' },
  { id: 'porEtiqueta', tipo: 'barras', columna: 'etiqueta' },
  { id: 'porVencimiento', tipo: 'anillo', columna: 'vencimiento' },
];

let contador = 0;

/**
 * Crea la vista. ctx = {store, boardId}. Devuelve {el, pintar(estado, comun), destruir()};
 * comun = {ahora, cumple, filtrando}.
 */
export function crearPanel(ctx) {
  const { boardId } = ctx;
  const n = ++contador;
  let Chart = null;
  let falla = null;
  let ultimo = null;
  let firma = '';
  let destruido = false;

  const resumen = h('p', { class: 'panel__resumen' });
  const nota = h('p', { class: 'panel__nota' }, t('vistas.panel.nota'));
  const estadoEl = h('div', { class: 'panel__estado', role: 'status' }, t('vistas.panel.cargando'));
  const reintentar = h('button', { type: 'button', class: 'boton', hidden: true, onClick: () => iniciar() }, t('accion.reintentar'));
  const grilla = h('div', { class: 'panel__grilla', hidden: true });
  const cabeceraEl = h('div', { class: 'panel__cabecera', hidden: true }, resumen, nota);
  const el = h('section', { class: 'panel', 'aria-label': t('vistas.panel.region') },
    cabeceraEl, estadoEl, reintentar, grilla);

  // Un bloque por gráfico: título, lienzo y tabla. El <canvas> tiene un contenedor con el alto en una variable.
  const bloques = GRAFICOS.map((g) => {
    const idTitulo = `panel-${n}-${g.id}`;
    const titulo = t(`vistas.panel.${g.id}`);
    const canvas = h('canvas', { role: 'img', 'aria-label': t(g.tipo === 'anillo' ? 'vistas.panel.graficoAnillo' : 'vistas.panel.graficoBarras', { titulo }) });
    const lienzo = h('div', { class: ['panel-grafico__lienzo', `panel-grafico__lienzo--${g.tipo}`] }, canvas);
    const cuerpo = h('tbody');
    const tabla = h('table', { class: 'panel-tabla', 'aria-labelledby': idTitulo },
      h('thead', {}, h('tr', {},
        h('th', { scope: 'col' }, t(`vistas.panel.columna.${g.columna}`)),
        h('th', { scope: 'col', class: 'panel-tabla__numero' }, t('vistas.panel.columna.tarjetas')),
        h('th', { scope: 'col', class: 'panel-tabla__numero' }, t('vistas.panel.columna.porcentaje')))),
      cuerpo);
    const figura = h('section', { class: ['panel-grafico', `panel-grafico--${g.tipo}`], 'aria-labelledby': idTitulo },
      h('h3', { id: idTitulo, class: 'panel-grafico__titulo' }, titulo),
      h('div', { class: 'panel-grafico__cuerpo' }, lienzo, h('div', { class: 'panel-grafico__tabla' }, tabla)));
    grilla.append(figura);
    return { ...g, canvas, lienzo, cuerpo, grafico: null, datos: [] };
  });

  // ---------- colores (variables CSS, por tema) ----------
  function colores() {
    const css = getComputedStyle(el);
    const v = (nombreVar) => css.getPropertyValue(nombreVar).trim();
    return {
      v,
      texto: v('--texto-2') || '#444444',
      grilla: v('--grafico-grilla') || '#E6E2EA',
      superficie: v('--superficie') || '#FFFFFF',
      fuente: v('--fuente-texto') || 'system-ui, sans-serif',
    };
  }

  function opcionesBarras(c, total) {
    const numero = formatoNumero();
    const pct = formatoPorcentaje();
    return {
      indexAxis: 'y',
      responsive: true,
      maintainAspectRatio: false,
      animation: matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 250 },
      layout: { padding: { right: 8 } },
      plugins: {
        legend: { display: false }, // una sola serie: el título la nombra
        tooltip: {
          callbacks: { label: (it) => ` ${numero.format(it.parsed.x)} (${pct.format(total ? it.parsed.x / total : 0)})` },
        },
      },
      scales: {
        x: {
          beginAtZero: true,
          ticks: { precision: 0, color: c.texto, font: { family: c.fuente } },
          grid: { color: c.grilla },
          border: { display: false },
        },
        y: {
          ticks: { color: c.texto, font: { family: c.fuente, size: 13 }, autoSkip: false,
            callback(valor) { const e = this.getLabelForValue(valor); return e.length > 24 ? `${e.slice(0, 23)}…` : e; } },
          grid: { display: false },
          border: { color: c.grilla },
        },
      },
    };
  }

  function opcionesAnillo(c, total) {
    const numero = formatoNumero();
    const pct = formatoPorcentaje();
    return {
      responsive: true,
      maintainAspectRatio: false,
      cutout: '62%',
      animation: matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 250 },
      plugins: {
        legend: {
          position: 'bottom',
          labels: { color: c.texto, font: { family: c.fuente, size: 13 }, boxWidth: 12, boxHeight: 12, padding: 12,
            // Sin los que están en 0 (siguen en la tabla).
            filter: (item, data) => data.datasets[0].data[item.index] > 0 },
        },
        tooltip: {
          callbacks: { label: (it) => ` ${it.label}: ${numero.format(it.parsed)} (${pct.format(total ? it.parsed / total : 0)})` },
        },
      },
    };
  }

  function datasetDe(b, c) {
    const fondo = b.datos.map((x) => c.v(x.color) || c.v('--grafico-serie') || '#663399');
    return b.tipo === 'anillo'
      ? { data: b.datos.map((x) => x.valor), backgroundColor: fondo, borderColor: c.superficie, borderWidth: 2, hoverOffset: 4 }
      : { data: b.datos.map((x) => x.valor), backgroundColor: fondo, borderRadius: 4, borderSkipped: 'start', maxBarThickness: 20, categoryPercentage: 0.8, barPercentage: 0.9 };
  }

  function dibujar(b, total) {
    const c = colores();
    const datos = { labels: b.datos.map((x) => x.etiqueta), datasets: [datasetDe(b, c)] };
    const opciones = b.tipo === 'anillo' ? opcionesAnillo(c, total) : opcionesBarras(c, total);
    if (b.tipo === 'barras') b.lienzo.style.setProperty('--alto-grafico', `${Math.max(2, b.datos.length) * ALTO_FILA + 32}px`);
    if (b.grafico) {
      b.grafico.data = datos;
      b.grafico.options = opciones;
      b.grafico.update();
    } else {
      b.grafico = new Chart(b.canvas, { type: b.tipo === 'anillo' ? 'doughnut' : 'bar', data: datos, options: opciones });
    }
  }

  function pintarTabla(b, total) {
    const numero = formatoNumero();
    const pct = formatoPorcentaje();
    b.cuerpo.replaceChildren(...b.datos.map((x) => {
      const muestra = h('span', { class: 'panel-tabla__muestra', 'aria-hidden': 'true' });
      muestra.style.setProperty('--muestra', `var(${x.color})`);
      return h('tr', {},
        h('th', { scope: 'row' }, muestra, x.etiqueta),
        h('td', { class: 'panel-tabla__numero' }, numero.format(x.valor)),
        h('td', { class: 'panel-tabla__numero' }, pct.format(total ? x.valor / total : 0)));
    }));
  }

  function pintar(estado, comun = {}) {
    ultimo = [estado, comun];
    if (!Chart) return;
    const d = datosPanel(estado, boardId, comun.cumple ?? null, comun.ahora ?? new Date());
    const nueva = JSON.stringify([d, idioma(), comun.filtrando]);
    if (nueva === firma) return;
    firma = nueva;
    resumen.textContent = plural('vistas.panel.total', d.total);
    // Sin tarjetas (o ninguna pasa los filtros): un solo mensaje, sin gráficos ni tablas vacías.
    const vacio = !d.total;
    cabeceraEl.hidden = vacio;
    grilla.hidden = vacio;
    estadoEl.hidden = !vacio;
    if (vacio) estadoEl.textContent = comun.filtrando ? t('vistas.panel.vacioFiltro') : t('vistas.panel.vacio');
    for (const b of bloques) {
      b.datos = vacio ? [] : d[b.id];
      pintarTabla(b, d.total);
      if (vacio) { b.grafico?.destroy(); b.grafico = null; } else dibujar(b, d.total);
    }
  }

  /** Al cambiar el tema (atributo data-tema o el del sistema) se vuelven a leer los colores. */
  function cambioDeTema() {
    firma = '';
    if (ultimo) pintar(...ultimo);
  }
  const observador = new MutationObserver(cambioDeTema);
  observador.observe(document.documentElement, { attributes: true, attributeFilter: ['data-tema'] });
  const oscuro = matchMedia('(prefers-color-scheme: dark)');
  oscuro.addEventListener('change', cambioDeTema);

  async function iniciar() {
    falla = null;
    reintentar.hidden = true;
    estadoEl.hidden = false;
    estadoEl.textContent = t('vistas.panel.cargando');
    try {
      Chart = await cargarChart();
    } catch (e) {
      console.error(e);
      falla = e;
    }
    if (destruido) return;
    if (falla) {
      estadoEl.textContent = t('vistas.panel.errorCarga');
      reintentar.hidden = false;
      return;
    }
    firma = '';
    if (ultimo) pintar(...ultimo);
  }
  iniciar();

  function destruir() {
    destruido = true;
    observador.disconnect();
    oscuro.removeEventListener('change', cambioDeTema);
    for (const b of bloques) { b.grafico?.destroy(); b.grafico = null; }
  }

  return { el, pintar, destruir };
}
