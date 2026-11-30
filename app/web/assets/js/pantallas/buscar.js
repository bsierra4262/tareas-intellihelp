// Resultados de la búsqueda (/buscar?q=): GET /api/search con el máximo de resultados (50 tarjetas), agrupados en
// tarjetas, tableros y espacios, con filtros por espacio y tablero (en el cliente, sobre lo que ya llegó).
// Los espacios no los busca el servidor: se filtran por nombre sobre los del store. No se buscan comentarios.
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t, plural } from '../nucleo/i18n.js';
import { pedir } from '../nucleo/api.js';
import { navegar } from '../nucleo/rutas.js';
import { LIMITE_MAXIMO, MAX_CONSULTA, consultaValida, urlBusqueda, normalizarBusqueda, espaciosQue, filtrarBusqueda, recortar }
  from '../nucleo/busqueda.js';

function filaTarjeta({ card, board, list, proyecto, archivada }, q) {
  const descripcion = recortar(card.description, q, 140);
  return h('li', { class: 'tarjeta-mia resultado' },
    h('div', { class: 'resultado__cuerpo' },
      h('a', { class: 'tarjeta-mia__enlace', href: `/cards/${encodeURIComponent(card.id)}` }, card.name),
      descripcion ? h('p', { class: 'resultado__fragmento' }, descripcion) : null),
    h('span', { class: 'tarjeta-mia__datos' },
      archivada ? h('span', { class: 'insignia' }, icono('archive'), t('buscar.archivada')) : null,
      list?.name ? h('span', { class: 'tarjeta-mia__lista' }, icono('square'), h('span', {}, list.name)) : null,
      h('span', { class: 'tarjeta-mia__lista' }, icono('kanban'), h('span', {}, board.name)),
      h('span', { class: 'resultado__espacio' }, proyecto.name)));
}

function filaTablero({ board, proyecto }) {
  return h('li', { class: 'tarjeta-mia resultado' },
    h('div', { class: 'resultado__cuerpo' },
      h('a', { class: 'tarjeta-mia__enlace', href: `/boards/${encodeURIComponent(board.id)}` }, board.name)),
    h('span', { class: 'tarjeta-mia__datos' }, h('span', { class: 'resultado__espacio' }, proyecto.name)));
}

function filaEspacio(proyecto) {
  return h('li', { class: 'tarjeta-mia resultado' },
    h('div', { class: 'resultado__cuerpo' },
      h('a', { class: 'tarjeta-mia__enlace', href: `/projects/${encodeURIComponent(proyecto.id)}` }, proyecto.name)));
}

export function montar(contenedor, ruta, { store, alCambiarCarga }) {
  const q = String(ruta.query.q ?? '').trim();
  const control = new AbortController();
  let crudo = null; // lo que llegó, sin espacios (esos dependen del store)
  let filtro = { proyectoId: '', boardId: '' };

  const campo = h('input', {
    type: 'search', name: 'q', class: 'buscar__campo', maxLength: 128, value: q, autocomplete: 'off', enterKeyHint: 'search',
    'aria-label': t('buscar.campo'),
  });
  const formulario = h('form', {
    class: 'buscar__form', role: 'search',
    onSubmit: (e) => {
      e.preventDefault();
      const nueva = campo.value.trim();
      if (consultaValida(nueva)) navegar(`/buscar?q=${encodeURIComponent(nueva)}`);
    },
  }, campo, h('button', { type: 'submit', class: 'boton boton--primario' }, icono('search'), t('buscar.campo')));

  const resumen = h('p', { class: 'pagina__texto', role: 'status' }, t('buscar.bajada'));
  const filtros = h('div', { class: 'buscar__filtros', hidden: true, role: 'group', 'aria-label': t('buscar.filtros') });
  const cuerpo = h('div', { class: 'buscar__cuerpo', 'aria-busy': 'true' });
  contenedor.append(h('div', { class: 'pagina pagina--ancha buscar' },
    h('header', { class: 'inicio__cabecera' },
      h('h1', { class: 'pagina__titulo' }, consultaValida(q) ? t('buscar.titulo', { q }) : t('pantalla.buscar')),
      resumen, formulario),
    filtros, cuerpo));

  const proyectosDelStore = () => [...(store.estado.projects?.values() ?? [])];

  function vacio(titulo, texto, icono_ = 'search') {
    return h('div', { class: 'vacio' },
      h('span', { class: 'vacio__icono' }, icono(icono_)),
      h('p', { class: 'vacio__titulo' }, titulo),
      texto ? h('p', { class: 'vacio__texto' }, texto) : null);
  }

  function selector(etiqueta, valor, opciones, alCambiar) {
    const select = h('select', { class: 'buscar__select', onChange: (e) => alCambiar(e.target.value) },
      ...opciones.map(([v, texto]) => h('option', { value: v, selected: v === valor }, texto)));
    return h('label', { class: 'buscar__etiqueta' }, h('span', {}, etiqueta), select);
  }

  /** Espacio y tablero a elegir: los que aparecen en los resultados (el tablero, sólo los del espacio elegido). */
  function pintarFiltros(todo) {
    const espacios = new Map();
    const tableros = new Map();
    for (const { board, proyecto } of [...todo.tarjetas, ...todo.tableros]) {
      espacios.set(proyecto.id, proyecto.name);
      if (!filtro.proyectoId || String(proyecto.id) === filtro.proyectoId) tableros.set(board.id, board.name);
    }
    for (const e of todo.espacios) espacios.set(e.id, e.name);
    if (filtro.proyectoId && !espacios.has(filtro.proyectoId)) filtro = { proyectoId: '', boardId: '' };
    if (filtro.boardId && !tableros.has(filtro.boardId)) filtro.boardId = '';
    const ordenados = (m) => [...m].sort((a, b) => String(a[1]).localeCompare(String(b[1]), undefined, { sensitivity: 'base' }));
    vaciar(filtros).append(
      selector(t('buscar.espacio'), filtro.proyectoId, [['', t('buscar.todosEspacios')], ...ordenados(espacios)],
        (v) => { filtro = { proyectoId: v, boardId: '' }; pintar(); }),
      selector(t('buscar.tablero'), filtro.boardId, [['', t('buscar.todosTableros')], ...ordenados(tableros)],
        (v) => { filtro.boardId = v; pintar(); }));
    filtros.hidden = false;
  }

  function seccion(clave, titulo, filas) {
    if (!filas.length) return null;
    const id = `buscar-${clave}`;
    return h('section', { class: 'grupo', 'aria-labelledby': id },
      h('div', { class: 'grupo__cabecera' },
        h('h2', { class: 'grupo__titulo', id }, titulo),
        h('span', { class: 'grupo__cuenta' }, String(filas.length))),
      h('ul', { class: 'tarjetas-mias', role: 'list' }, filas));
  }

  function pintar() {
    if (!crudo) return;
    cuerpo.removeAttribute('aria-busy');
    const todo = { ...crudo, espacios: espaciosQue(proyectosDelStore(), q) };
    const total = todo.tarjetas.length + todo.tableros.length + todo.espacios.length;
    if (!total) {
      filtros.hidden = true;
      resumen.textContent = t('buscar.sinResultados', { q });
      vaciar(cuerpo).append(vacio(t('buscar.sinResultados', { q }), t('buscar.sinResultadosTexto')));
      return;
    }
    pintarFiltros(todo);
    const r = filtrarBusqueda(todo, filtro);
    const n = r.tarjetas.length + r.tableros.length + r.espacios.length;
    resumen.textContent = n ? plural('buscar.resumen', n) : t('buscar.sinCoincidencias');
    const hijos = [
      seccion('tarjetas', t('buscar.tarjetas'), r.tarjetas.map((x) => filaTarjeta(x, q))),
      seccion('tableros', t('buscar.tableros'), r.tableros.map(filaTablero)),
      seccion('espacios', t('buscar.espacios'), r.espacios.map(filaEspacio)),
      todo.tarjetas.length >= LIMITE_MAXIMO ? h('p', { class: 'buscar__limite' }, t('buscar.limite', { n: LIMITE_MAXIMO })) : null,
    ].filter(Boolean);
    vaciar(cuerpo).append(...(n ? hijos : [vacio(t('buscar.sinCoincidencias'), null)]));
  }

  async function cargar() {
    if (!consultaValida(q)) {
      cuerpo.removeAttribute('aria-busy');
      const aviso = q.length > MAX_CONSULTA ? t('buscar.larga') : t('buscar.corta');
      resumen.textContent = aviso;
      vaciar(cuerpo).append(vacio(aviso, t('buscar.bajada')));
      return;
    }
    vaciar(cuerpo).append(h('p', { class: 'grupo__titulo--cargando' }, t('buscar.buscando')));
    try {
      crudo = normalizarBusqueda(await pedir('GET', urlBusqueda(q, LIMITE_MAXIMO), undefined, { senal: control.signal }));
      pintar();
    } catch (e) {
      if (e?.name === 'AbortError') return;
      console.error(e);
      cuerpo.removeAttribute('aria-busy');
      resumen.textContent = t('buscar.error');
      vaciar(cuerpo).append(h('div', { class: 'vacio', role: 'alert' },
        h('p', { class: 'vacio__titulo' }, t('buscar.error')),
        h('button', { type: 'button', class: 'boton', onClick: () => cargar() }, t('accion.reintentar'))));
    }
  }

  // Los espacios salen del store: si todavía se están cargando, se vuelven a pintar cuando terminan.
  const quitar = alCambiarCarga((estado) => { if (estado === 'listo') pintar(); });
  cargar();
  return () => { control.abort(); quitar(); };
}
