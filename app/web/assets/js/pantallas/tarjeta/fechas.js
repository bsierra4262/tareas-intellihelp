// Fechas de la tarjeta: la ficha (inicio – vencimiento, con el color de estadoVencimiento y la casilla "Hecho") y el
// selector. Inicio: PATCH /api/x/cards/:id {startDate} (Planka no la tiene). Vencimiento: PATCH /api/cards/:id
// {dueDate, isDueCompleted}.
import { h, icono } from '../../nucleo/dom.js';
import { t, idioma } from '../../nucleo/i18n.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { estadoVencimiento } from '../../nucleo/selectores.js';
import { abrirSelectorFecha } from '../../componentes/selector_fecha.js';

/** "3 dic 18:00" (con año si no es el de `ahora`). */
export function textoFecha(iso, ahora = new Date()) {
  if (!iso) return '';
  const hora = new Intl.DateTimeFormat(idioma() === 'en' ? 'en-US' : 'es-AR', {
    hour: '2-digit', minute: '2-digit', ...(idioma() === 'es' ? { hourCycle: 'h23' } : {}),
  }).format(new Date(iso));
  return `${formatearFecha(iso, 'corta', ahora)} ${hora}`;
}

/** Texto de la ficha: "1 dic 09:00 – 3 dic 18:00", "Desde 1 dic 09:00" o "3 dic 18:00". Pura salvo t(). */
export function textoRango(inicio, vence, ahora = new Date()) {
  if (inicio && vence) return `${textoFecha(inicio, ahora)} – ${textoFecha(vence, ahora)}`;
  if (inicio) return t('fechas.desde', { fecha: textoFecha(inicio, ahora) });
  return textoFecha(vence, ahora);
}

/** Guarda lo que cambió del selector (inicio por /api/x; vencimiento y hecho por Planka), en paralelo. */
async function guardarFechas(ctx, { inicio, vencimiento, hecho }) {
  const card = ctx.card();
  const x = ctx.store.estado.xCards?.get(card.id);
  const llamadas = [];
  const mismo = (a, b) => (a ? new Date(a).getTime() : null) === (b ? new Date(b).getTime() : null);
  if (!mismo(x?.startDate ?? null, inicio)) llamadas.push(ctx.actualizarX({ startDate: inicio }));
  const isDueCompleted = vencimiento ? !!hecho : null;
  if (!mismo(card.dueDate, vencimiento) || (vencimiento && !!card.isDueCompleted !== isDueCompleted)) {
    llamadas.push(ctx.actualizar({ dueDate: vencimiento, isDueCompleted }));
  }
  await Promise.all(llamadas);
}

/** Abre el selector de fechas junto a `ancla`. */
export function abrirFechas(ancla, ctx) {
  const card = ctx.card();
  if (!card) return;
  abrirSelectorFecha(ancla, {
    inicio: ctx.store.estado.xCards?.get(card.id)?.startDate ?? null,
    vencimiento: card.dueDate ?? null,
    hecho: !!card.isDueCompleted,
    alGuardar: (valores) => guardarFechas(ctx, valores),
  });
}

/** Ficha "Fechas" (sólo si hay alguna): casilla "Hecho" (si hay vencimiento) y el rango, que abre el selector. */
export function crearFechas(ctx) {
  const idCasilla = `hecho-${Math.random().toString(36).slice(2, 8)}`;
  const casilla = h('input', { type: 'checkbox', id: idCasilla, class: 'ficha__casilla', 'aria-label': t('fechas.marcarHecha'),
    onChange: () => {
      ctx.actualizar({ isDueCompleted: casilla.checked }).catch(() => { casilla.checked = !casilla.checked; });
    } });
  const texto = h('span', { class: 'ficha-fecha__texto' });
  const estado = h('span', { class: 'ficha-fecha__estado' });
  const boton = h('button', { type: 'button', class: 'ficha-fecha', 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
    onClick: () => abrirFechas(boton, ctx) });
  const fijo = h('span', { class: 'ficha-fecha ficha-fecha--fija' });
  const el = h('div', { class: 'ficha', role: 'group', 'aria-label': t('detalle.fechas') },
    h('h3', { class: 'ficha__titulo' }, t('detalle.fechas')),
    h('div', { class: 'ficha__fila' }, casilla, boton, fijo));

  function pintar(est, card, caps, ahora = new Date()) {
    const inicio = est.xCards?.get(card.id)?.startDate ?? null;
    const vence = card.dueDate ?? null;
    el.hidden = !inicio && !vence;
    if (el.hidden) return;
    const situacion = estadoVencimiento(card, ahora);
    casilla.hidden = !vence || !caps.editar;
    casilla.checked = !!card.isDueCompleted;
    texto.textContent = textoRango(inicio, vence, ahora);
    estado.textContent = situacion && situacion !== 'futuro' ? t(`fechas.estado.${situacion}`) : '';
    estado.hidden = !estado.textContent;
    const destino = caps.editar ? boton : fijo;
    boton.hidden = !caps.editar;
    fijo.hidden = caps.editar;
    destino.className = ['ficha-fecha', !caps.editar && 'ficha-fecha--fija', situacion && `ficha-fecha--${situacion}`].filter(Boolean).join(' ');
    destino.replaceChildren(icono(situacion === 'hecho' ? 'check' : 'clock'), texto, estado, caps.editar ? icono('chevron-down') : null);
    boton.setAttribute('aria-label', `${t('detalle.fechas')}: ${texto.textContent}${estado.textContent ? ` (${estado.textContent})` : ''}`);
  }

  return { el, pintar };
}
