// Mis tarjetas (/mis-tarjetas): las tarjetas donde soy miembro (GET /api/x/me/cards), agrupadas por tablero,
// con la lista y el vencimiento. Los datos quedan en la pantalla (no en el store global: son tarjetas de muchos
// tableros y el store de tarjetas es del tablero abierto).
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t, plural } from '../nucleo/i18n.js';
import { pedir } from '../nucleo/api.js';
import { porPosicion, estadoVencimiento } from '../nucleo/selectores.js';
import { formatearFecha } from '../nucleo/fechas.js';
import { estiloFondo, aplicarFondo } from './tablero/fondos.js';

/**
 * Agrupa la respuesta de /api/x/me/cards (pura): [{board, proyecto, tarjetas: [{card, lista}]}].
 * Tableros por espacio (nombre) y posición; tarjetas por vencimiento (las sin fecha al final) y después por posición.
 */
export function agruparMisTarjetas(respuesta) {
  const inc = respuesta?.included ?? {};
  const boards = new Map((inc.boards ?? []).map((b) => [String(b.id), b]));
  const listas = new Map((inc.lists ?? []).map((l) => [String(l.id), l]));
  const proyectos = new Map((inc.projects ?? []).map((p) => [String(p.id), p]));
  const grupos = new Map();
  for (const card of respuesta?.items ?? []) {
    const board = boards.get(String(card.boardId));
    if (!board) continue;
    if (!grupos.has(board.id)) grupos.set(board.id, { board, proyecto: proyectos.get(String(board.projectId)) ?? null, tarjetas: [] });
    grupos.get(board.id).tarjetas.push({ card, lista: listas.get(String(card.listId)) ?? null });
  }
  const vence = (c) => (c.dueDate ? new Date(c.dueDate).getTime() : Infinity);
  for (const g of grupos.values()) {
    g.tarjetas.sort((a, b) => vence(a.card) - vence(b.card) || porPosicion(a.lista ?? {}, b.lista ?? {}) || porPosicion(a.card, b.card));
  }
  return [...grupos.values()].sort((a, b) => String(a.proyecto?.name ?? '').localeCompare(String(b.proyecto?.name ?? ''), undefined, { sensitivity: 'base' })
    || porPosicion(a.board, b.board));
}

function chipVencimiento(card) {
  const estado = estadoVencimiento(card);
  if (!estado) return null;
  const fecha = formatearFecha(card.dueDate, 'corta');
  const texto = estado === 'vencido' ? t('tarjeta.vencida', { fecha }) : t('tarjeta.vence', { fecha });
  return h('span', { class: ['vence', `vence--${estado}`], title: formatearFecha(card.dueDate, 'larga') },
    icono(estado === 'hecho' ? 'square-check-big' : 'clock'),
    h('span', {}, texto),
    estado === 'hecho' ? h('span', { class: 'solo-lectores' }, t('misTarjetas.hecho')) : null);
}

export function montar(contenedor, ruta, { store }) {
  const cuerpo = h('div', { class: 'mis-tarjetas__cuerpo', 'aria-busy': 'true' });
  const resumen = h('p', { class: 'pagina__texto' }, t('misTarjetas.bajada'));
  contenedor.append(h('div', { class: 'pagina pagina--ancha mis-tarjetas' },
    h('header', { class: 'inicio__cabecera' }, h('h1', { class: 'pagina__titulo' }, t('pantalla.misTarjetas')), resumen),
    cuerpo));
  const control = new AbortController();

  function pintarCargando() {
    vaciar(cuerpo).append(h('p', { class: 'grupo__titulo--cargando' }, t('app.cargando')),
      h('ul', { class: 'tarjetas-mias', role: 'list', 'aria-hidden': 'true' },
        Array.from({ length: 3 }, () => h('li', { class: 'tarjeta-mia tarjeta-mia--cargando' }))));
  }

  function pintar(grupos, total) {
    cuerpo.removeAttribute('aria-busy');
    if (!grupos.length) {
      vaciar(cuerpo).append(h('div', { class: 'vacio' },
        h('span', { class: 'vacio__icono' }, icono('list-checks')),
        h('p', { class: 'vacio__titulo' }, t('misTarjetas.vacioTitulo')),
        h('p', { class: 'vacio__texto' }, t('misTarjetas.vacioTexto'))));
      return;
    }
    resumen.textContent = plural('misTarjetas.resumen', total, { tableros: plural('inicio.tableros', grupos.length) });
    vaciar(cuerpo).append(...grupos.map(({ board, proyecto, tarjetas }) => {
      const muestra = h('span', { class: 'mis-tarjetas__muestra', 'aria-hidden': 'true' });
      aplicarFondo(muestra, estiloFondo(store.estado.xBoards.get(board.id), store.estado.projects.get(board.projectId) ?? proyecto,
        store.estado.backgroundImages, { miniatura: true }));
      const idTitulo = `mis-tarjetas-${board.id}`;
      return h('section', { class: 'grupo', 'aria-labelledby': idTitulo },
        h('div', { class: 'grupo__cabecera' },
          h('h2', { class: 'grupo__titulo', id: idTitulo }, muestra,
            h('a', { class: 'grupo__enlace', href: `/boards/${encodeURIComponent(board.id)}` }, board.name)),
          h('span', { class: 'grupo__cuenta' }, [proyecto?.name, plural('tarjeta.cantidad', tarjetas.length)].filter(Boolean).join(' · '))),
        h('ul', { class: 'tarjetas-mias', role: 'list' }, tarjetas.map(({ card, lista }) => h('li', { class: 'tarjeta-mia' },
          h('a', { class: 'tarjeta-mia__enlace', href: `/cards/${encodeURIComponent(card.id)}` },
            h('span', { class: 'tarjeta-mia__nombre' }, card.name)),
          h('span', { class: 'tarjeta-mia__datos' },
            lista?.name ? h('span', { class: 'tarjeta-mia__lista' }, icono('kanban'), h('span', {}, lista.name)) : null,
            chipVencimiento(card))))));
    }));
  }

  async function cargar() {
    pintarCargando();
    try {
      const r = await pedir('GET', '/api/x/me/cards', undefined, { senal: control.signal });
      const grupos = agruparMisTarjetas(r);
      pintar(grupos, grupos.reduce((n, g) => n + g.tarjetas.length, 0));
    } catch (e) {
      if (e?.name === 'AbortError') return;
      console.error(e);
      cuerpo.removeAttribute('aria-busy');
      vaciar(cuerpo).append(h('div', { class: 'vacio', role: 'alert' },
        h('p', { class: 'vacio__titulo' }, t('misTarjetas.error')),
        h('button', { type: 'button', class: 'boton', onClick: () => cargar() }, t('accion.reintentar'))));
    }
  }

  cargar();
  return () => control.abort();
}
