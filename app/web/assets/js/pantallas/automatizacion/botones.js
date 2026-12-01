// Automatización (Task 25): los botones a la vista. Los de tarjeta, en la columna de acciones del detalle; los de
// tablero, en el encabezado (hasta 3 a la vista y el resto en "Más botones"). Sólo los activos y sólo para quien edita
// (correrlos es escribir). Apretar = POST /api/x/rules/:id/run {cardId?}; lo que hacen llega por /changes, y en la
// tarjeta además se pide GET /api/cards/:id para verlo enseguida. El aviso dice cómo terminó (ok / error / omitida).
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { abrirMenu } from '../../componentes/menu.js';
import { mensajeError } from '../tablero/lista.js';
import { reglasDe, textoDetalle } from './reglas.js';
import { textoCorreComo } from './editor_regla.js';

const enc = encodeURIComponent;
const A_LA_VISTA = 3;

/** Botones activos del tablero de un tipo ('boton_tarjeta' | 'boton_tablero'). Pura. */
export function botonesActivos(estado, boardId, tipo) {
  return reglasDe(estado, boardId, tipo).filter((r) => r.isActive);
}

const corriendo = new Set(); // "reglaId:cardId": un botón no se corre dos veces a la vez

/** Aprieta un botón. `cardId` sólo en los de tarjeta. Resuelve el ruleRun (o null si falló el pedido). */
export async function correrBoton(store, regla, cardId = null) {
  const clave = `${regla.id}:${cardId ?? ''}`;
  if (corriendo.has(clave)) return null;
  corriendo.add(clave);
  const nombre = regla.name;
  try {
    const r = await pedir('POST', `/api/x/rules/${enc(regla.id)}/run`, cardId == null ? {} : { cardId });
    const corrida = r?.item ?? null;
    const detalle = textoDetalle(corrida?.detail);
    if (corrida?.status === 'error') avisar(t('automatizacion.boton.fallo', { nombre, detalle }), { tipo: 'error', ms: 8000 });
    else if (corrida?.status === 'omitida') avisar(t('automatizacion.boton.omitido', { nombre, detalle }), { tipo: 'info', ms: 8000 });
    else avisar(t('automatizacion.boton.listo', { nombre }), { tipo: 'ok' });
    if (cardId != null) {
      // Lo que hizo ya está en el servidor: se trae la tarjeta (con sus etiquetas, miembros…) sin esperar al sondeo.
      pedir('GET', `/api/cards/${enc(cardId)}`).then((x) => store.aplicar(x, 'cards')).catch((e) => console.warn(e));
    }
    return corrida;
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
    return null;
  } finally {
    corriendo.delete(clave);
  }
}

function botonDe(store, regla, cardId, clase) {
  const correComo = textoCorreComo(regla, store.estado);
  const b = h('button', { type: 'button', class: clase, 'data-rule-id': regla.id, title: correComo ? `${regla.name} · ${correComo}` : regla.name,
    onClick: async () => {
      b.disabled = true;
      b.setAttribute('aria-busy', 'true');
      try { await correrBoton(store, regla, cardId); } finally {
        b.disabled = false;
        b.removeAttribute('aria-busy');
      }
    } },
  icono(regla.trigger?.icono || 'zap'), h('span', { class: 'botones-regla__texto' }, regla.name),
  correComo ? h('span', { class: 'solo-lectores' }, ` (${correComo})`) : null);
  return b;
}

/**
 * Botones de tablero para el encabezado. `ctx` = {store, boardId, caps()}. Devuelve {el, pintar()}; pintar() es
 * barato si nada cambió (firma).
 */
export function crearBotonesTablero({ store, boardId, caps }) {
  const el = h('div', { class: 'botones-tablero', role: 'group', 'aria-label': t('automatizacion.boton.grupo'), hidden: true });
  let firma = '';
  function pintar() {
    const lista = caps().editar ? botonesActivos(store.estado, String(boardId), 'boton_tablero') : [];
    const nueva = JSON.stringify(lista.map((r) => [r.id, r.name, r.trigger?.icono, textoCorreComo(r, store.estado)]));
    if (nueva === firma) return;
    firma = nueva;
    const foco = el.contains(document.activeElement) ? document.activeElement?.dataset?.ruleId : null;
    const vista = lista.length > A_LA_VISTA ? lista.slice(0, A_LA_VISTA - 1) : lista;
    const resto = lista.slice(vista.length);
    el.replaceChildren(...vista.map((r) => botonDe(store, r, null, 'tablero__boton botones-tablero__boton')));
    if (resto.length) {
      const mas = h('button', { type: 'button', class: 'tablero__boton tablero__boton--icono', 'aria-haspopup': 'menu', 'aria-expanded': 'false',
        'aria-label': t('automatizacion.boton.mas'), title: t('automatizacion.boton.mas'),
        onClick: () => {
          mas.setAttribute('aria-expanded', 'true');
          abrirMenu(mas, resto.map((r) => ({ texto: r.name, icono: r.trigger?.icono || 'zap', accion: () => correrBoton(store, r) })),
            { etiqueta: t('automatizacion.boton.mas'), alCerrar: () => mas.setAttribute('aria-expanded', 'false') });
        } }, icono('zap'), icono('chevron-down'));
      mas.dataset.ruleId = 'mas';
      el.append(mas);
    }
    el.hidden = !lista.length;
    if (foco) el.querySelector(`[data-rule-id="${CSS.escape(foco)}"]`)?.focus();
  }
  return { el, pintar };
}

/**
 * Botones de tarjeta para la columna de acciones del detalle. `ctx` = el del detalle ({store, cardId}). Devuelve
 * {el, pintar(estado, card, caps)}.
 */
export function crearBotonesTarjeta({ store, cardId }) {
  const lista = h('div', { class: 'botones-tarjeta' });
  const el = h('div', { class: 'detalle__grupo', hidden: true },
    h('h3', { class: 'detalle__grupo-titulo' }, t('automatizacion.boton.grupo')), lista);
  let firma = '';
  function pintar(estado, card, caps) {
    const botones = caps.editar && card ? botonesActivos(estado, String(card.boardId), 'boton_tarjeta') : [];
    const nueva = JSON.stringify(botones.map((r) => [r.id, r.name, r.trigger?.icono, textoCorreComo(r, estado)]));
    if (nueva === firma) return;
    firma = nueva;
    const foco = lista.contains(document.activeElement) ? document.activeElement?.dataset?.ruleId : null;
    lista.replaceChildren(...botones.map((r) => botonDe(store, r, cardId, 'detalle__accion botones-tarjeta__boton')));
    el.hidden = !botones.length;
    if (foco) lista.querySelector(`[data-rule-id="${CSS.escape(foco)}"]`)?.focus();
  }
  return { el, pintar };
}
