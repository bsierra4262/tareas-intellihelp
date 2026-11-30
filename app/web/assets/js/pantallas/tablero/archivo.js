// Panel lateral "Archivo" del tablero: pestañas Tarjetas archivadas / Listas archivadas / Papelera, con buscador.
//
// - Tarjetas y papelera: las tarjetas de las listas de sistema `archive` y `trash`. No vienen con el tablero:
//   GET /api/lists/:id/cards?before={listChangedAt,id}&search= pide de a 50 (las que llegaron antes, primero), y
//   "Cargar más" pide la página siguiente con `before`. Lo pedido entra al store (las minis y el detalle lo usan);
//   el panel sólo guarda los ids y pinta lo que el store dice que sigue en esa lista.
// - Restaurar = PATCH a la lista anterior (`prevListId`) si sigue visible (o al archivo, si salió de ahí hacia la
//   papelera); si no, el panel pregunta a cuál.
// - Borrar para siempre = DELETE /api/cards/:id; "Vaciar papelera" = POST /api/lists/:id/clear. Los dos piden
//   confirmación con peligro.
// - Listas archivadas: xLists con archivedAt (la API de Planka no archiva listas). Restaurar = POST /api/x/lists/:id/restore.
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { listaDeSistema, listasVisibles } from '../../nucleo/selectores.js';
import { confirmar } from '../../componentes/confirmar.js';
import { abrirModal } from '../../componentes/modal.js';
import { mensajeError } from './lista.js';
import { restaurarTarjeta } from '../tarjeta/acciones.js';
import { cerrarTarjeta } from '../tarjeta/detalle.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const POR_PAGINA = 50; // TARJETAS_POR_PAGINA del servidor
const PESTANAS = ['tarjetas', 'listas', 'papelera'];

// ---------- lógica pura ----------

const normalizar = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

/** Listas archivadas del tablero (con `xLists.archivedAt`), la archivada más recientemente primero; `filtro` por nombre. */
export function listasArchivadas(estado, boardId, filtro = '') {
  const buscado = normalizar(filtro.trim());
  return valores(estado, 'lists')
    .filter((l) => l.boardId === boardId && (l.type === 'active' || l.type === 'closed') && estado.xLists?.get(l.id)?.archivedAt)
    .filter((l) => !buscado || normalizar(l.name).includes(buscado))
    .sort((a, b) => String(estado.xLists.get(b.id).archivedAt).localeCompare(String(estado.xLists.get(a.id).archivedAt)));
}

/** El `before` para pedir la página que sigue a `items` (la última tarjeta recibida), o null si no hay. */
export function cursorSiguiente(items) {
  const ultima = items.at(-1);
  return ultima ? { listChangedAt: ultima.listChangedAt, id: ultima.id } : null;
}

/**
 * Lo que se manda como `search`: el servidor trata un texto que empieza con "/" como expresión regular, y una
 * inválida no devuelve nada útil; se le quitan las barras iniciales para que siempre sea búsqueda por palabras.
 */
export const terminoDeBusqueda = (texto) => String(texto ?? '').trim().replace(/^\/+\s*/, '');

/** ¿La tarjeta coincide con la búsqueda? (como el servidor: todas las palabras en el nombre, o todas en la descripción). */
function coincide(card, busqueda) {
  const palabras = normalizar(terminoDeBusqueda(busqueda)).split(/[\s,;]+/).filter(Boolean);
  if (!palabras.length) return true;
  const en = (texto) => { const n = normalizar(texto); return palabras.every((w) => n.includes(w)); };
  return en(card.name) || en(card.description);
}

/**
 * Tarjetas que muestra una pestaña: las ya pedidas (`ids`) y las que el store tiene en la lista de sistema
 * `sistemaId` sin haberlas pedido (llegaron por acciones del tablero o por /changes; con búsqueda, sólo las que
 * coinciden), menos las que se fueron de esa lista. Orden del servidor: listChangedAt y id, de más nuevo a más viejo.
 */
export function tarjetasDePestana(estado, sistemaId, ids, busqueda = '') {
  if (!sistemaId) return [];
  const vistos = new Set();
  const salida = [];
  const sumar = (c) => { if (c && c.listId === sistemaId && !vistos.has(c.id)) { vistos.add(c.id); salida.push(c); } };
  for (const id of ids) sumar(estado.cards.get(id));
  for (const c of valores(estado, 'cards')) if (!vistos.has(c.id) && coincide(c, busqueda)) sumar(c);
  const fecha = (c) => String(c.listChangedAt ?? '');
  return salida.sort((a, b) => fecha(b).localeCompare(fecha(a)) || compararIds(b.id, a.id));
}

/**
 * Orden de dos ids de la API (enteros de hasta 20 cifras como texto: no entran en un Number). Si los dos son números
 * se comparan con BigInt (también con ceros a la izquierda); si no, como texto. Negativo si `a` va antes.
 */
export function compararIds(a, b) {
  const x = String(a);
  const y = String(b);
  if (/^\d+$/.test(x) && /^\d+$/.test(y)) {
    const [bx, by] = [BigInt(x), BigInt(y)];
    return bx < by ? -1 : bx > by ? 1 : 0;
  }
  return x < y ? -1 : x > y ? 1 : 0;
}

/**
 * El buscador espera `ms` a que se deje de escribir y recién ahí pide la pestaña en la que se escribió (`cargar(p)`).
 * Las listas archivadas se filtran en el momento: nunca se piden. Cambiar de pestaña o cerrar el panel cancela.
 */
export function busquedaDiferida(cargar, ms = 300) {
  let timer = null;
  const cancelar = () => { clearTimeout(timer); timer = null; };
  return {
    programar(p) {
      cancelar();
      if (p === 'tarjetas' || p === 'papelera') timer = setTimeout(() => { timer = null; cargar(p); }, ms);
    },
    cancelar,
  };
}

/** Una página llena puede tener otra detrás. */
export const paginaCompleta = (items) => items.length >= POR_PAGINA;

// ---------- acciones sobre una tarjeta de sistema ----------

/** Elige a qué lista vuelve una tarjeta cuya lista anterior ya no está. Resuelve el id, o null si cancela. */
function pedirLista(estado, boardId, nombre) {
  return new Promise((resolver) => {
    const listas = listasVisibles(estado, boardId);
    let elegida = null;
    const select = h('select', { id: 'archivo-lista-destino' }, listas.map((l) => h('option', { value: l.id }, l.name)));
    let modal = null;
    const form = h('form', { class: 'formulario', onSubmit: (e) => { e.preventDefault(); elegida = select.value; modal.cerrar(); } },
      h('p', {}, t('archivo.dondeVuelve', { nombre })),
      h('div', { class: 'campo' }, h('label', { htmlFor: select.id }, t('acciones.lista')), select),
      h('div', { class: 'modal__acciones' },
        h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
        h('button', { type: 'submit', class: 'boton boton--primario' }, t('acciones.restaurar'))));
    modal = abrirModal({ titulo: t('archivo.restaurarTitulo'), contenido: form, enfocar: select, alCerrar: () => resolver(elegida) });
  });
}

async function restaurar(store, boardId, card) {
  const visibles = listasVisibles(store.estado, boardId);
  if (!visibles.length) { avisar(t('acciones.sinLista'), { tipo: 'error' }); return; }
  // Vuelve a su lista anterior si sigue visible; de la papelera, una tarjeta que venía del archivo vuelve al archivo.
  const vieneDelArchivo = card.prevListId != null && card.prevListId === listaDeSistema(store.estado, boardId, 'archive')?.id;
  if (vieneDelArchivo || visibles.some((l) => l.id === card.prevListId)) { await restaurarTarjeta(store, card.id); return; }
  const listId = await pedirLista(store.estado, boardId, card.name);
  if (listId) await restaurarTarjeta(store, card.id, { listId });
}

/** Archivo → papelera, con Deshacer que la devuelve al archivo. */
async function aPapelera(store, boardId, card) {
  const papelera = listaDeSistema(store.estado, boardId, 'trash');
  const archivo = listaDeSistema(store.estado, boardId, 'archive');
  if (!papelera) { avisar(t('acciones.sinListaSistema'), { tipo: 'error' }); return; }
  const mover = async (listId) => {
    const r = await store.optimista('cards', card.id, { listId, position: null }, pedir('PATCH', `/api/cards/${enc(card.id)}`, { listId }));
    if (r?.item) store.upsert('cards', { ...store.estado.cards.get(card.id), ...r.item });
  };
  try {
    await mover(papelera.id);
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
    return;
  }
  avisar(t('acciones.enPapelera', { nombre: card.name }), { tipo: 'ok', deshacer: archivo ? () => {
    mover(archivo.id).catch((e) => { console.error(e); avisar(mensajeError(e), { tipo: 'error' }); });
  } : null });
}

async function borrarParaSiempre(store, card) {
  if (!await confirmar(t('archivo.confirmarBorrar', { nombre: card.name }),
    { peligro: true, titulo: t('archivo.borrarTitulo'), aceptar: t('archivo.borrar') })) return false;
  try {
    await pedir('DELETE', `/api/cards/${enc(card.id)}`);
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
    return false;
  }
  if (globalThis.location?.pathname === `/cards/${enc(card.id)}`) cerrarTarjeta();
  store.quitar('cards', card.id);
  avisar(t('archivo.borrada', { nombre: card.name }), { tipo: 'ok' });
  return true;
}

async function restaurarLista(store, lista) {
  try {
    const r = await store.optimista('xLists', lista.id, { archivedAt: null, archivedByUserId: null },
      pedir('POST', `/api/x/lists/${enc(lista.id)}/restore`));
    if (r?.item) store.upsert('xLists', r.item);
    avisar(t('archivo.listaRestaurada', { nombre: lista.name }), { tipo: 'ok' });
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
  }
}

// ---------- panel ----------

let abierto = null;

/**
 * Abre el panel sobre el tablero `boardId`. `anfitrion`: el elemento del tablero donde se monta; `caps()`: las
 * capacidades vigentes; `disparador`: a dónde vuelve el foco al cerrar. Si ya está abierto, sólo lo enfoca.
 * Devuelve `{cerrar}`.
 */
export function abrirArchivo({ store, boardId, caps, anfitrion, disparador = null }) {
  if (abierto?.boardId === boardId && abierto.el.isConnected) { abierto.enfocar(); return abierto; }
  abierto?.cerrar();

  let pestana = 'tarjetas';
  let busqueda = '';
  let cerrado = false;
  // Por pestaña de tarjetas: ids pedidos, si hay más y si está pidiendo (`version` descarta respuestas viejas).
  const nuevoDatos = () => ({ ids: [], ultima: null, hayMas: false, cargando: false, error: false, cargado: false, version: 0 });
  const datos = { tarjetas: nuevoDatos(), papelera: nuevoDatos() };
  const tipoDe = (p) => (p === 'papelera' ? 'trash' : 'archive');

  const idTitulo = `archivo-titulo-${boardId}`;
  const buscador = h('input', { type: 'search', id: 'archivo-buscar', class: 'archivo__buscar', autocomplete: 'off',
    maxLength: 128, placeholder: t('archivo.buscar'), 'aria-label': t('archivo.buscar') });
  const estado = h('p', { class: 'archivo__estado', role: 'status' });
  const reintentar = h('button', { type: 'button', class: 'boton archivo__reintentar', hidden: true,
    onClick: () => cargar(pestana, datos[pestana].ids.length > 0) }, t('archivo.reintentar'));
  const lista = h('ul', { class: 'archivo__lista', role: 'list' });
  const mas = h('button', { type: 'button', class: 'boton archivo__mas', onClick: () => cargar(pestana, true) }, t('archivo.cargarMas'));
  const vaciarBtn = h('button', { type: 'button', class: 'boton boton--peligro archivo__vaciar', onClick: () => vaciar() },
    icono('trash-2'), t('archivo.vaciar'));
  const cuerpo = h('div', { class: 'archivo__cuerpo', id: 'archivo-panel', role: 'tabpanel', tabIndex: -1 }, estado, reintentar, lista, mas);

  const tabs = h('div', { class: 'pestanas archivo__pestanas', role: 'tablist', 'aria-label': t('archivo.titulo') },
    PESTANAS.map((p) => h('button', {
      type: 'button', role: 'tab', id: `archivo-tab-${p}`, class: 'pestanas__tab', 'aria-controls': 'archivo-panel',
      onClick: () => elegir(p),
      onKeydown: (e) => {
        const todos = [...tabs.querySelectorAll('[role=tab]')];
        const i = todos.indexOf(e.currentTarget);
        const destino = e.key === 'ArrowRight' ? todos[(i + 1) % todos.length]
          : e.key === 'ArrowLeft' ? todos[(i - 1 + todos.length) % todos.length]
            : e.key === 'Home' ? todos[0] : e.key === 'End' ? todos.at(-1) : null;
        if (destino) { e.preventDefault(); destino.focus(); destino.click(); }
      },
    }, t(`archivo.pestana.${p}`))));

  const el = h('aside', { class: 'archivo', 'aria-labelledby': idTitulo, tabIndex: -1,
    onKeydown: (e) => {
      if (e.key === 'Escape' && !e.defaultPrevented && !document.querySelector('dialog[open]')) { e.stopPropagation(); cerrar(); }
    } },
  h('header', { class: 'archivo__cabecera' },
    h('h2', { class: 'archivo__titulo', id: idTitulo }, t('archivo.titulo')),
    h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.cerrar'), onClick: () => cerrar() }, icono('x'))),
  tabs,
  h('div', { class: 'archivo__herramientas' },
    h('div', { class: 'archivo__campo' }, icono('search'), buscador), vaciarBtn),
  cuerpo);

  function elegir(p) {
    diferida.cancelar(); // lo que se escribió en la pestaña anterior ya no se pide (la nueva se carga acá)
    pestana = p;
    pintar();
    if (p !== 'listas' && !datos[p].cargado && !datos[p].cargando) cargar(p, false);
  }

  /** Pide la primera página (o la que sigue) de la pestaña `p`, con el buscador actual. */
  async function cargar(p, siguiente) {
    const d = datos[p];
    const sistema = d ? listaDeSistema(store.estado, boardId, tipoDe(p)) : null;
    if (!sistema || d.cargando) return;
    const version = ++d.version;
    d.cargando = true;
    d.error = false;
    pintar();
    const params = [];
    if (siguiente && d.ultima) params.push(`before=${enc(JSON.stringify(d.ultima))}`);
    if (terminoDeBusqueda(busqueda)) params.push(`search=${enc(terminoDeBusqueda(busqueda))}`);
    try {
      const r = await pedir('GET', `/api/lists/${enc(sistema.id)}/cards${params.length ? `?${params.join('&')}` : ''}`);
      if (version !== d.version || cerrado) return;
      store.aplicar(r, 'cards');
      const items = r.items ?? [];
      d.ids = siguiente ? [...d.ids, ...items.map((c) => c.id).filter((id) => !d.ids.includes(id))] : items.map((c) => c.id);
      d.ultima = cursorSiguiente(items) ?? d.ultima;
      d.hayMas = paginaCompleta(items);
      d.cargado = true;
    } catch (e) {
      if (version !== d.version || cerrado) return;
      console.error(e);
      d.error = true;
    } finally {
      if (version === d.version) d.cargando = false;
    }
    if (!cerrado) pintar();
  }

  /** Cambió el texto: las tarjetas se vuelven a pedir desde el principio; las listas se filtran al instante. */
  const diferida = busquedaDiferida((p) => cargar(p, false));
  buscador.addEventListener('input', () => {
    busqueda = buscador.value;
    // Las dos pestañas de tarjetas quedan viejas con cualquier texto nuevo (también si se escribe en Listas).
    for (const p of ['tarjetas', 'papelera']) {
      Object.assign(datos[p], { ids: [], ultima: null, hayMas: false, cargado: false, cargando: false, error: false });
      datos[p].version++;
    }
    pintar();
    diferida.programar(pestana);
  });

  async function vaciar() {
    const papelera = listaDeSistema(store.estado, boardId, 'trash');
    if (!papelera) return;
    if (!await confirmar(t('archivo.confirmarVaciar'), { peligro: true, titulo: t('archivo.vaciarTitulo'), aceptar: t('archivo.vaciar') })) return;
    try {
      await pedir('POST', `/api/lists/${enc(papelera.id)}/clear`);
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
      return;
    }
    store.lote(() => { for (const c of valores(store.estado, 'cards')) if (c.listId === papelera.id) store.quitar('cards', c.id); });
    Object.assign(datos.papelera, { ids: [], ultima: null, hayMas: false, cargado: true });
    avisar(t('archivo.vaciada'), { tipo: 'ok' });
    pintar();
    enfocar(); // el botón Vaciar quedó deshabilitado
  }

  // ---------- pintado ----------

  const boton = (texto, nombreIcono, accion, { peligro = false, nombreItem = '' } = {}) => h('button', {
    type: 'button', class: ['archivo__accion', peligro && 'archivo__accion--peligro'], title: `${texto}: ${nombreItem}`,
    'aria-label': `${texto}: ${nombreItem}`, onClick: accion,
  }, icono(nombreIcono), h('span', { class: 'archivo__accion-texto' }, texto));

  function filaTarjeta(card, p) {
    const prev = store.estado.lists.get(card.prevListId);
    const meta = [prev ? t('archivo.venia', { lista: prev.name }) : null, formatearFecha(card.listChangedAt, 'corta')].filter(Boolean).join(' · ');
    return h('li', { class: 'archivo__item', 'data-card-id': card.id, 'data-key': card.id },
      h('div', { class: 'archivo__datos' },
        h('a', { class: 'archivo__nombre', href: `/cards/${enc(card.id)}` }, card.name),
        h('span', { class: 'archivo__meta' }, meta)),
      caps().editar ? h('div', { class: 'archivo__acciones' },
        boton(t('acciones.restaurar'), 'archive-restore', () => restaurar(store, boardId, card), { nombreItem: card.name }),
        p === 'tarjetas' ? boton(t('acciones.papelera'), 'trash-2', () => aPapelera(store, boardId, card), { nombreItem: card.name }) : null,
        boton(t('archivo.borrar'), 'x', () => borrarParaSiempre(store, card), { peligro: true, nombreItem: card.name })) : null);
  }

  function filaLista(l) {
    const x = store.estado.xLists.get(l.id);
    const n = valores(store.estado, 'cards').filter((c) => c.listId === l.id).length;
    return h('li', { class: 'archivo__item', 'data-list-id': l.id, 'data-key': l.id },
      h('div', { class: 'archivo__datos' },
        h('span', { class: 'archivo__nombre archivo__nombre--lista' }, l.name),
        h('span', { class: 'archivo__meta' }, `${plural('archivo.tarjetasN', n)} · ${t('archivo.archivadaEl', { fecha: formatearFecha(x.archivedAt, 'corta') })}`)),
      caps().editar ? h('div', { class: 'archivo__acciones' },
        boton(t('acciones.restaurar'), 'archive-restore', () => restaurarLista(store, l), { nombreItem: l.name })) : null);
  }

  /** Tarjetas de la pestaña: las pedidas y las que el store ya tiene en esa lista de sistema, sin las que se fueron. */
  function tarjetasDe(p) {
    return tarjetasDePestana(store.estado, listaDeSistema(store.estado, boardId, tipoDe(p))?.id, datos[p].ids, busqueda);
  }

  function pintar() {
    if (cerrado) return;
    for (const tab of tabs.querySelectorAll('[role=tab]')) {
      const activa = tab.id === `archivo-tab-${pestana}`;
      tab.setAttribute('aria-selected', String(activa));
      tab.tabIndex = activa ? 0 : -1;
    }
    cuerpo.setAttribute('aria-labelledby', `archivo-tab-${pestana}`);
    // Vaciar: el servidor lo permite a editores y a managers del espacio.
    vaciarBtn.hidden = !(pestana === 'papelera' && (caps().editar || caps().administrar));
    vaciarBtn.disabled = !tarjetasDe('papelera').length;
    let nodos;
    if (pestana === 'listas') {
      nodos = listasArchivadas(store.estado, boardId, busqueda).map(filaLista);
      mas.hidden = true;
      reintentar.hidden = true;
      estado.textContent = nodos.length ? '' : t(busqueda.trim() ? 'archivo.sinResultados' : 'archivo.sinListas');
    } else {
      const d = datos[pestana];
      const cs = tarjetasDe(pestana);
      reintentar.hidden = !d.error;
      nodos = cs.map((c) => filaTarjeta(c, pestana));
      mas.hidden = !d.hayMas;
      mas.disabled = d.cargando;
      if (d.cargando) estado.textContent = t('app.cargando');
      else if (d.error) estado.textContent = t('archivo.errorCarga');
      else if (!listaDeSistema(store.estado, boardId, tipoDe(pestana))) estado.textContent = t('acciones.sinListaSistema');
      else if (!cs.length) estado.textContent = t(busqueda.trim() ? 'archivo.sinResultados' : pestana === 'papelera' ? 'archivo.sinPapelera' : 'archivo.sinTarjetas');
      else estado.textContent = '';
    }
    // Se repinta entero (son pocas filas). Si el foco estaba en una acción de una fila, vuelve a la misma posición de
    // esa fila o, si ya no está, de la que quedó en su lugar. Con el foco perdido (se cerró un diálogo cuya
    // tarjeta desapareció) también se recupera desde la última posición conocida.
    const enfocado = el.contains(document.activeElement) ? document.activeElement : null;
    const perdido = !enfocado && (document.activeElement === document.body || !document.activeElement);
    const posicion = enfocado ? posicionDe(enfocado) : perdido ? ultimaPosicion : null;
    const filasAntes = [...lista.children].map((li) => li.dataset.cardId ?? li.dataset.listId);
    lista.replaceChildren(...nodos);
    if (posicion) {
      const claves = [...lista.children].map((li) => li.dataset.cardId ?? li.dataset.listId);
      // Si la fila ya no está, la que ocupa su lugar es la siguiente que sigue en pantalla.
      let nueva = lista.querySelector(`[data-key="${CSS.escape(posicion.clave)}"]`);
      if (!nueva) {
        const resto = filasAntes.slice(filasAntes.indexOf(posicion.clave) + 1).find((k) => claves.includes(k));
        nueva = resto ? lista.children[claves.indexOf(resto)] : lista.lastElementChild;
      }
      (nueva?.querySelectorAll('.archivo__accion')[posicion.accion] ?? nueva?.querySelector('.archivo__accion')
        ?? tabs.querySelector('[aria-selected=true]'))?.focus();
    } else if (enfocado && !enfocado.isConnected) {
      tabs.querySelector('[aria-selected=true]')?.focus();
    }
  }

  /** Fila y posición de la acción enfocada (para devolverle el foco después de repintar). */
  let ultimaPosicion = null;
  function posicionDe(nodo) {
    const li = nodo.closest?.('.archivo__item');
    if (!li || !nodo.classList.contains('archivo__accion')) return null;
    return { clave: li.dataset.cardId ?? li.dataset.listId, accion: [...nodo.parentElement.children].indexOf(nodo) };
  }
  el.addEventListener('focusin', (e) => { ultimaPosicion = posicionDe(e.target) ?? ultimaPosicion; });

  const desuscribir = store.suscribir(pintar);

  function cerrar() {
    if (cerrado) return;
    cerrado = true;
    diferida.cancelar();
    desuscribir();
    const conFoco = el.contains(document.activeElement);
    el.remove();
    if (abierto?.el === el) abierto = null;
    if (conFoco && disparador?.isConnected) disparador.focus();
  }

  const enfocar = () => tabs.querySelector('[aria-selected=true]')?.focus();
  anfitrion.append(el);
  abierto = { boardId, el, cerrar, enfocar };
  pintar();
  cargar('tarjetas', false);
  enfocar();
  return abierto;
}

/** Cierra el panel si está abierto (al salir del tablero). */
export function cerrarArchivo() {
  abierto?.cerrar();
}
