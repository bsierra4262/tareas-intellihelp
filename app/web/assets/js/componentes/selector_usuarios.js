// Selector de personas en un popover: buscador y lista de botones que se tildan (aria-pressed). Lo usa el detalle de
// tarjeta para los miembros (los del tablero). ↓ desde el buscador baja a la lista; ↑/↓/Inicio/Fin la recorren.
import { h, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { abrirPopover } from './popover.js';
import { avatar } from './avatar.js';

/** Sin tildes ni mayúsculas, para buscar. */
export function normalizar(texto) {
  return String(texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
}

/** Los usuarios cuyo nombre o usuario contiene `consulta` (sin tildes), primero los que empiezan con ella. Pura. */
export function filtrarUsuarios(usuarios, consulta) {
  const q = normalizar(consulta);
  if (!q) return usuarios;
  const puntaje = (u) => {
    const nombre = normalizar(u.name);
    const usuario = normalizar(u.username);
    if (nombre.startsWith(q) || usuario.startsWith(q) || nombre.split(/\s+/).some((p) => p.startsWith(q))) return 0;
    if (nombre.includes(q) || usuario.includes(q)) return 1;
    return 2;
  };
  return usuarios.map((u) => [u, puntaje(u)]).filter(([, p]) => p < 2).sort((a, b) => a[1] - b[1]).map(([u]) => u);
}

/**
 * Teclas de una lista de opciones con buscador: ↓ en el buscador va a la primera; ↑/↓/Inicio/Fin recorren; ↑ en la
 * primera vuelve al buscador. Se engancha al panel (keydown).
 */
export function navegarOpciones(e, { buscador, opciones }) {
  const items = opciones();
  if (!items.length) return;
  const i = items.indexOf(document.activeElement);
  let destino = null;
  if (e.target === buscador) {
    if (e.key === 'ArrowDown') destino = items[0];
  } else if (i >= 0) {
    if (e.key === 'ArrowDown') destino = items[Math.min(i + 1, items.length - 1)];
    else if (e.key === 'ArrowUp') destino = i === 0 ? buscador : items[i - 1];
    else if (e.key === 'Home') destino = items[0];
    else if (e.key === 'End') destino = items[items.length - 1];
  }
  if (destino) {
    e.preventDefault();
    destino.focus();
  }
}

/**
 * Abre el selector junto a `ancla`. `usuarios()` y `marcados()` (Set de ids) se vuelven a leer en cada `refrescar()`
 * (el que llama lo engancha al store). `alAlternar(usuario, marcar)` hace el cambio (puede ser async).
 * Devuelve `{cerrar, refrescar}`.
 */
export function abrirSelectorUsuarios(ancla, { titulo, usuarios, marcados, alAlternar, vacio = null, alCerrar = null }) {
  const buscador = h('input', {
    type: 'search', class: 'selector__buscador', placeholder: t('selector.buscarPersona'), 'aria-label': t('selector.buscarPersona'),
    autocomplete: 'off', spellcheck: false,
  });
  const lista = h('ul', { class: 'selector__lista', role: 'list' });
  const nada = h('p', { class: 'selector__vacio', hidden: true });
  const panel = h('div', { class: 'selector' },
    h('p', { class: 'selector__titulo' }, titulo), buscador, lista, nada);

  function pintar() {
    const conFoco = document.activeElement?.dataset?.userId ?? null;
    const todos = usuarios();
    const visibles = filtrarUsuarios(todos, buscador.value);
    const tildados = marcados();
    lista.replaceChildren(...visibles.map((u) => {
      const marcado = tildados.has(u.id);
      return h('li', {}, h('button', {
        type: 'button', class: 'selector__opcion', 'aria-pressed': String(marcado), 'data-user-id': u.id,
        onClick: () => alAlternar(u, !marcado),
      },
      avatar(u, { tamano: 'chico' }),
      h('span', { class: 'selector__texto' },
        h('span', { class: 'selector__nombre' }, u.name || u.username || ''),
        u.username && u.name ? h('span', { class: 'selector__secundario' }, `@${u.username}`) : null),
      h('span', { class: 'selector__marca' }, marcado ? icono('check') : null)));
    }));
    nada.hidden = visibles.length > 0;
    nada.textContent = todos.length ? t('selector.sinResultados') : (vacio ?? t('selector.sinPersonas'));
    if (conFoco) lista.querySelector(`[data-user-id="${CSS.escape(conFoco)}"]`)?.focus();
  }

  buscador.addEventListener('input', pintar);
  buscador.addEventListener('keydown', (e) => {
    // Enter con una búsqueda: alterna la primera coincidencia (como elegirla de una lista).
    if (e.key === 'Enter') {
      e.preventDefault();
      lista.querySelector('button')?.click();
    }
  });
  panel.addEventListener('keydown', (e) => navegarOpciones(e, {
    buscador, opciones: () => [...lista.querySelectorAll('button')],
  }));
  pintar();
  const pop = abrirPopover(ancla, panel, { etiqueta: titulo, clase: 'popover--selector', alCerrar });
  buscador.focus();
  return { cerrar: () => pop.cerrar(), refrescar: pintar };
}
