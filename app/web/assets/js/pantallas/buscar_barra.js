// Desplegable del buscador de la barra (combobox con listbox): con 2+ letras y 250 ms de pausa muestra los 5 primeros
// de cada grupo (tarjetas, tableros, espacios) y "Ver todo" → /buscar?q=. Flechas + Enter; Esc cierra; cada consulta
// cancela la anterior (AbortController). Los espacios se filtran acá sobre el store (el servidor no los busca).
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t, plural } from '../nucleo/i18n.js';
import { pedir } from '../nucleo/api.js';
import { navegar } from '../nucleo/rutas.js';
import { MAX_CONSULTA, consultaValida, urlBusqueda, normalizarBusqueda } from '../nucleo/busqueda.js';

const PAUSA_MS = 250;
const POR_GRUPO = 5;

/** `campo` es el <input type=search>; `ancla` el elemento (position: relative) bajo el que se despliega. */
export function montarDesplegable({ campo, ancla, store, alNavegar = null }) {
  const idLista = 'busqueda-lista';
  const lista = h('div', { id: idLista, class: 'busqueda', role: 'listbox', 'aria-label': t('buscar.resultados'), hidden: true });
  // El foco se queda en el campo al tocar el desplegable.
  lista.addEventListener('mousedown', (e) => e.preventDefault());
  const aviso = h('span', { class: 'solo-lectores', role: 'status', 'aria-live': 'polite' });
  ancla.append(lista, aviso);
  campo.setAttribute('role', 'combobox');
  campo.setAttribute('aria-autocomplete', 'list');
  campo.setAttribute('aria-controls', idLista);
  campo.setAttribute('aria-expanded', 'false');
  campo.setAttribute('aria-haspopup', 'listbox');

  let opciones = []; // [{el, href}]
  let activa = -1;
  let control = null;
  let temporizador = null;
  let pedido = 0;

  function marcar(i) {
    opciones[activa]?.el.setAttribute('aria-selected', 'false');
    activa = i;
    const o = opciones[i];
    if (o) {
      o.el.setAttribute('aria-selected', 'true');
      campo.setAttribute('aria-activedescendant', o.el.id);
      o.el.scrollIntoView({ block: 'nearest' });
    } else {
      campo.removeAttribute('aria-activedescendant');
    }
  }

  function cerrar() {
    clearTimeout(temporizador);
    control?.abort();
    control = null;
    pedido++;
    lista.hidden = true;
    vaciar(lista);
    opciones = [];
    marcar(-1);
    campo.setAttribute('aria-expanded', 'false');
  }

  function abrir() {
    lista.hidden = false;
    campo.setAttribute('aria-expanded', 'true');
  }

  function ir(href) {
    cerrar();
    alNavegar?.();
    navegar(href);
  }

  function opcion(href, hijos, extra = '') {
    const i = opciones.length;
    const el = h('div', {
      id: `busqueda-op-${i}`, class: ['busqueda__opcion', extra], role: 'option', 'aria-selected': 'false',
      onClick: () => ir(href),
      onMouseMove: () => { if (activa !== i) marcar(i); },
    }, ...hijos);
    opciones.push({ el, href });
    return el;
  }

  function grupo(clave, titulo, filas) {
    if (!filas.length) return null;
    const idT = `busqueda-grupo-${clave}`;
    return h('div', { class: 'busqueda__grupo', role: 'group', 'aria-labelledby': idT },
      h('div', { class: 'busqueda__titulo', id: idT, role: 'presentation' }, titulo), ...filas);
  }

  const detalle = (...partes) => h('span', { class: 'busqueda__detalle' }, partes.filter(Boolean).join(' · '));

  function pintar(res, q) {
    vaciar(lista);
    opciones = [];
    activa = -1;
    campo.removeAttribute('aria-activedescendant');
    const tarjetas = res.tarjetas.slice(0, POR_GRUPO).map(({ card, board, list, proyecto, archivada }) => opcion(
      `/cards/${encodeURIComponent(card.id)}`,
      [h('span', { class: 'busqueda__icono' }, icono('square')),
        h('span', { class: 'busqueda__texto' },
          h('span', { class: 'busqueda__nombre' }, card.name),
          detalle(list?.name, board.name, proyecto.name)),
        archivada ? h('span', { class: 'insignia busqueda__insignia' }, t('buscar.archivada')) : null]));
    const tableros = res.tableros.slice(0, POR_GRUPO).map(({ board, proyecto }) => opcion(
      `/boards/${encodeURIComponent(board.id)}`,
      [h('span', { class: 'busqueda__icono' }, icono('kanban')),
        h('span', { class: 'busqueda__texto' }, h('span', { class: 'busqueda__nombre' }, board.name), detalle(proyecto.name))]));
    const espacios = res.espacios.slice(0, POR_GRUPO).map((p) => opcion(
      `/projects/${encodeURIComponent(p.id)}`,
      [h('span', { class: 'busqueda__icono' }, icono('folder')),
        h('span', { class: 'busqueda__texto' }, h('span', { class: 'busqueda__nombre' }, p.name))]));
    const total = res.tarjetas.length + res.tableros.length + res.espacios.length;
    const grupos = [grupo('tarjetas', t('buscar.tarjetas'), tarjetas), grupo('tableros', t('buscar.tableros'), tableros),
      grupo('espacios', t('buscar.espacios'), espacios)];
    const verTodo = opcion(`/buscar?q=${encodeURIComponent(q)}`,
      [h('span', { class: 'busqueda__icono' }, icono('search')),
        h('span', { class: 'busqueda__texto' }, h('span', { class: 'busqueda__nombre' }, t('buscar.verTodo', { q }))) ], 'busqueda__opcion--todo');
    lista.append(...grupos.filter(Boolean),
      ...(total ? [] : [h('p', { class: 'busqueda__vacio', role: 'presentation' }, t('buscar.sinResultados', { q }))]), verTodo);
    abrir();
    aviso.textContent = `${t('buscar.titulo', { q })}: ${total ? plural('buscar.resumen', total) : t('buscar.sinResultados', { q })}`;
  }

  function mensaje(texto) {
    vaciar(lista).append(h('p', { class: 'busqueda__vacio', role: 'presentation' }, texto));
    opciones = [];
    activa = -1;
    campo.removeAttribute('aria-activedescendant');
    abrir();
  }

  async function consultar() {
    const q = campo.value.trim();
    if (!consultaValida(q)) { cerrar(); return; }
    control?.abort();
    control = new AbortController();
    const mio = ++pedido;
    if (lista.hidden) mensaje(t('buscar.buscando'));
    try {
      const r = await pedir('GET', urlBusqueda(q, POR_GRUPO), undefined, { senal: control.signal });
      if (mio !== pedido || document.activeElement !== campo) return;
      pintar(normalizarBusqueda(r, { q, proyectos: [...(store.estado.projects?.values() ?? [])] }), q);
    } catch (e) {
      if (e?.name === 'AbortError' || mio !== pedido) return;
      console.error(e);
      mensaje(t('buscar.error'));
    }
  }

  campo.addEventListener('input', () => {
    clearTimeout(temporizador);
    control?.abort(); // una consulta en vuelo ya no corresponde a lo escrito
    control = null;
    pedido++;
    if (campo.value.trim().length > MAX_CONSULTA) { mensaje(t('buscar.larga')); return; }
    if (!consultaValida(campo.value)) { cerrar(); return; }
    temporizador = setTimeout(consultar, PAUSA_MS);
  });

  campo.addEventListener('keydown', (e) => {
    const abierto = !lista.hidden;
    if (e.key === 'Escape' && abierto) {
      e.preventDefault();
      e.stopImmediatePropagation(); // el primer Esc cierra el desplegable; el siguiente limpia el campo
      cerrar();
    } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && abierto && opciones.length) {
      e.preventDefault();
      const paso = e.key === 'ArrowDown' ? 1 : -1;
      marcar(activa < 0 ? (paso > 0 ? 0 : opciones.length - 1) : (activa + paso + opciones.length) % opciones.length);
    } else if (e.key === 'ArrowDown' && !abierto && consultaValida(campo.value)) {
      e.preventDefault();
      consultar();
    } else if (e.key === 'Enter' && abierto && activa >= 0) {
      e.preventDefault();
      ir(opciones[activa].href);
    }
  });

  campo.addEventListener('blur', () => { cerrar(); });

  return { cerrar, destruir() { cerrar(); lista.remove(); aviso.remove(); } };
}
