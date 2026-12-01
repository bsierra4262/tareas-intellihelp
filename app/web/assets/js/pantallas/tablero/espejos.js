// Tarjetas espejo (Task 27): una tarjeta de otro tablero (o de otra lista) que se muestra también en una lista de
// este. El espejo es de este tablero: se arrastra como cualquier tarjeta (PATCH /api/x/mirrors/:id, ver arrastre.js),
// se quita con DELETE /api/x/mirrors/:id y abre la tarjeta original (/cards/:cardId). Llegan en `mirrors`:
// {id, cardId, boardId (el que lo muestra), listId, position, source: {card, labels, users, boardName, listName}|null}.
// source:null = quien mira no ve el tablero de la tarjeta ("Tarjeta espejo sin acceso", sin ningún dato del origen);
// sin la clave source = llegó por /changes (que nunca la trae) y se completa con GET /api/x/boards/:id.
// Lo puro (ordenarConEspejos, espejosPorLista, datosEspejo) se prueba en test/js/espejos.test.js.
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { ETIQUETAS, textoSobre } from '../../nucleo/colores.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const CARBON = '#2A2A2A';

/**
 * Mezcla las tarjetas de una lista (ya en orden) con sus espejos por `position`: [{tipo:'tarjeta', id, position,
 * card} | {tipo:'espejo', id, position, espejo}]. A igual posición va primero la tarjeta. Pura.
 */
export function ordenarConEspejos(tarjetas, espejos) {
  const items = (tarjetas ?? []).map((card) => ({ tipo: 'tarjeta', id: card.id, position: card.position, card }));
  if (!espejos?.length) return items;
  const extra = [...espejos].sort(porPosicion).map((espejo) => ({ tipo: 'espejo', id: espejo.id, position: espejo.position, espejo }));
  const sal = [];
  let j = 0;
  for (const it of items) {
    while (j < extra.length && (extra[j].position ?? Infinity) < (it.position ?? Infinity)) sal.push(extra[j++]);
    sal.push(it);
  }
  while (j < extra.length) sal.push(extra[j++]);
  return sal;
}

/** Espejos que muestra el tablero, por lista (en orden de posición). Pura. */
export function espejosPorLista(estado, boardId) {
  const tablero = String(boardId);
  const m = new Map();
  for (const e of valores(estado, 'mirrors')) {
    if (String(e.boardId) !== tablero) continue;
    const lista = m.get(e.listId);
    if (lista) lista.push(e); else m.set(e.listId, [e]);
  }
  for (const lista of m.values()) lista.sort(porPosicion);
  return m;
}

/** Lo que se ve en la mini del espejo (y su firma para rearmarla). Pura. */
export function datosEspejo(e) {
  const cargando = !e || !('source' in e);
  const s = cargando ? null : e.source;
  return {
    id: String(e.id),
    cardId: String(e.cardId),
    sinAcceso: !cargando && s === null,
    cargando,
    nombre: s?.card?.name ?? '',
    origen: s ? [s.boardName, s.listName].filter(Boolean).join(' · ') : '',
    etiquetas: (s?.labels ?? []).map((l) => ({ id: String(l.id), nombre: l.name ?? '', color: l.color })),
    miembros: (s?.users ?? []).map((u) => u.name || u.username || ''),
    hecha: !!s?.card?.isDueCompleted,
  };
}

function etiqueta(l) {
  const color = Object.hasOwn(ETIQUETAS, l.color) ? l.color : null;
  const el = h('li', { class: ['etiqueta-t', color && textoSobre(ETIQUETAS[color]) === CARBON && 'etiqueta-t--clara'], title: l.nombre || null },
    l.nombre ? h('span', { class: 'etiqueta-t__nombre' }, l.nombre) : null);
  if (color) el.style.setProperty('--etq', `var(--etq-${color})`);
  return el;
}

/**
 * <li> de la mini del espejo. Con acceso, un enlace a la tarjeta original; sin acceso, sólo el aviso. `d` =
 * datosEspejo(...). La pantalla le suma el menú del espejo (decorarEspejo) a quien edita.
 */
export function espejoMini(d) {
  const marca = h('p', { class: 'tarjeta-mini__espejo' }, icono('link'),
    h('span', {}, d.sinAcceso ? t('espejos.sinAcceso') : d.origen ? t('espejos.de', { origen: d.origen }) : t('espejos.espejo')));
  const cuerpo = h('div', { class: 'tarjeta-mini__cuerpo' });
  if (d.etiquetas.length) cuerpo.append(h('ul', { class: 'tarjeta-mini__lista-etiquetas', role: 'list' }, d.etiquetas.map(etiqueta)));
  if (d.sinAcceso || d.cargando) {
    cuerpo.append(h('span', { class: 'tarjeta-mini__enlace tarjeta-mini__enlace--fijo' }, d.cargando ? t('app.cargando') : t('espejos.sinAccesoAyuda')));
  } else {
    cuerpo.append(h('a', { class: 'tarjeta-mini__enlace', href: `/cards/${enc(d.cardId)}`,
      'aria-label': t('espejos.abrir', { nombre: d.nombre }) }, d.nombre));
  }
  cuerpo.append(marca);
  return h('li', {
    class: ['tarjeta-mini', 'tarjeta-mini--espejo', d.sinAcceso && 'tarjeta-mini--sin-acceso', d.hecha && 'tarjeta-mini--hecha'],
    'data-espejo-id': d.id,
    onClick: (e) => {
      if (e.defaultPrevented || e.button !== 0 || e.target.closest('a, button')) return;
      e.currentTarget.querySelector('a.tarjeta-mini__enlace')?.click();
    },
  }, cuerpo);
}

/** DELETE /api/x/mirrors/:id optimista (vuelve si falla). La tarjeta original no cambia. */
export async function quitarEspejo(store, id, deps = { pedir, avisar }) {
  const espejo = store.estado.mirrors?.get(String(id));
  if (!espejo) return false;
  store.quitar('mirrors', espejo.id);
  try {
    await deps.pedir('DELETE', `/api/x/mirrors/${enc(espejo.id)}`);
    deps.avisar(t('espejos.quitado'), { tipo: 'ok' });
    return true;
  } catch (e) {
    console.error(e);
    if (e?.status === 404) return true;
    store.upsert('mirrors', espejo);
    deps.avisar(t('error.generico'), { tipo: 'error' });
    return false;
  }
}

/** POST /api/x/cards/:id/mirrors. Si el destino es el tablero que se está mirando, el espejo entra al store ya. */
export async function crearEspejo(store, cardId, { boardId, listId, position }, tableroAbierto = null) {
  const r = await pedir('POST', `/api/x/cards/${enc(cardId)}/mirrors`, { boardId, listId, position });
  if (r?.item && tableroAbierto != null && String(r.item.boardId) === String(tableroAbierto)) store.upsert('mirrors', r.item);
  return r?.item ?? null;
}
