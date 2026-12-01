// Columna de una lista del tablero: franja de color, título editable, contador, menú de la lista, tarjetas y
// "Agregar tarjeta" abajo. La columna se crea una vez por lista y `pintar()` la pone al día en cada cambio del store.
// Lector (sin `editar`): sin título editable, sin menú y sin "Agregar".
import { h, icono, reconciliar } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { POS_GAP, posicionEntre } from '../../nucleo/posiciones.js';
import { listaDeSistema } from '../../nucleo/selectores.js';
import { COLORES_LISTA } from '../../nucleo/colores.js';
import { abrirMenu } from '../../componentes/menu.js';
import { abrirPopover } from '../../componentes/popover.js';
import { abrirModal } from '../../componentes/modal.js';
import { datosTarjeta, tarjetaMini } from './tarjeta_mini.js';
import { plantillasDeTarjeta, crearDesdePlantilla } from './plantillas.js';
import { ordenarConEspejos, datosEspejo, espejoMini } from './espejos.js';

let temporales = 0;
/** Id provisorio de algo que se está creando (la mini lo muestra como pendiente). */
export const idTemporal = () => `tmp-${++temporales}`;
export const esTemporal = (id) => String(id).startsWith('tmp-');

/** Mensaje para un error de la API al escribir. */
export function mensajeError(e) {
  if (e?.status === 0) return t('error.red');
  if (e?.status === 403) return t('error.sinPermiso');
  if (e?.status === 404) return t('error.noEncontrado');
  return t('error.generico');
}

const enc = encodeURIComponent;

/**
 * Edición en el lugar: cambia `contenedor` (que muestra el texto) por un campo; Enter o salir del campo guarda,
 * Esc cancela. `guardar(valor)` sólo se llama si el texto cambió y no está vacío. Al terminar el foco vuelve a
 * lo que devuelve `foco()` (el botón que se vuelve a pintar).
 */
export function editarEnLugar(contenedor, { valor, etiqueta, maximo = 128, clase = '', guardar, alTerminar }) {
  const campo = h('textarea', {
    class: ['editar-lugar', clase], value: valor, maxLength: maximo, rows: 1, 'aria-label': etiqueta, spellcheck: true,
  });
  let terminado = false;
  const ajustar = () => { campo.style.setProperty('--alto', '0px'); campo.style.setProperty('--alto', `${campo.scrollHeight}px`); };
  function terminar(guardando) {
    if (terminado) return;
    terminado = true;
    const nuevo = campo.value.replace(/\s+/g, ' ').trim();
    if (guardando && nuevo && nuevo !== valor) guardar(nuevo);
    alTerminar?.();
  }
  campo.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); terminar(true); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); terminar(false); }
  });
  campo.addEventListener('input', ajustar);
  campo.addEventListener('blur', () => terminar(true));
  contenedor.replaceChildren(campo);
  ajustar();
  campo.focus();
  campo.select();
}

/**
 * Crea la columna de `lista`. `ctx` = {store, boardId, board(), listas(), alCopiada?}.
 * Devuelve {el, pintar(estado, lista, comun), abrirComposer()}; comun = {indice, ahora, caps, edades, cumple?, espejos?}
 * (espejos: Map listId → espejos de la lista, de espejosPorLista; Task 27).
 */
export function crearColumna(listaInicial, ctx) {
  const { store } = ctx;
  let lista = listaInicial;
  let caps = { editar: false };
  let tarjetas = [];
  let espejosLista = []; // espejos de la lista (Task 27): las tarjetas nuevas van después de ellos
  let vistas = 0; // las que pasan el filtro (todas, sin filtro)
  let filtrando = false;
  let firmaCabecera = '';
  let editandoTitulo = false;
  const id = lista.id;
  const idTitulo = `lista-titulo-${id}`;

  const titulo = h('h2', { class: 'lista__titulo', id: idTitulo });
  const cuenta = h('span', { class: 'lista__cuenta' });
  const cerrada = h('span', { class: 'lista__cerrada', title: t('lista.cerradaInsignia'), hidden: true },
    icono('square-check-big'), h('span', { class: 'solo-lectores' }, t('lista.cerradaInsignia')));
  const botonMenu = h('button', {
    type: 'button', class: 'boton-icono lista__menu', 'aria-haspopup': 'menu', 'aria-expanded': 'false',
    onClick: () => abrirMenuLista(),
  }, icono('ellipsis'));
  const ul = h('ul', { class: 'lista__tarjetas', role: 'list', 'aria-labelledby': idTitulo });
  const pie = h('div', { class: 'lista__pie' });
  const caja = h('div', { class: 'lista__caja' },
    h('header', { class: 'lista__cabecera' }, titulo, cerrada, cuenta, botonMenu), ul, pie);
  const el = h('section', { class: 'lista', 'data-list-id': id, 'aria-labelledby': idTitulo }, caja);

  // ---------- título ----------
  function pintarTitulo() {
    if (editandoTitulo) return;
    const conFoco = titulo.contains(document.activeElement);
    if (caps.editar && !esTemporal(id)) {
      titulo.replaceChildren(h('button', {
        type: 'button', class: 'lista__nombre', title: t('lista.renombrar'),
        onClick: () => renombrar(),
      }, lista.name));
    } else {
      titulo.replaceChildren(h('span', { class: 'lista__nombre lista__nombre--fijo' }, lista.name));
    }
    if (conFoco) titulo.querySelector('button')?.focus();
  }

  function renombrar() {
    editandoTitulo = true;
    editarEnLugar(titulo, {
      valor: lista.name, etiqueta: t('lista.nombre'), clase: 'lista__campo-nombre',
      guardar: (name) => actualizarLista({ name }),
      alTerminar: () => {
        editandoTitulo = false;
        firmaCabecera = '';
        pintarCabecera();
        titulo.querySelector('button')?.focus();
      },
    });
  }

  async function actualizarLista(cambios) {
    const llamada = pedir('PATCH', `/api/lists/${enc(id)}`, cambios);
    if ('type' in cambios) {
      // El servidor cierra o reabre las tarjetas y completa sus tareas vinculadas (y lo avisa por /changes): acá se
      // refleja ya, con la misma llamada (si falla, vuelve atrás).
      const cerrada = cambios.type === 'closed';
      const ids = new Set(tarjetas.filter((c) => !esTemporal(c.id)).map((c) => c.id));
      for (const cid of ids) store.optimista('cards', cid, { isClosed: cerrada }, llamada).catch(() => {});
      for (const tarea of store.estado.tasks.values()) {
        if (ids.has(tarea.linkedCardId)) store.optimista('tasks', tarea.id, { isCompleted: cerrada }, llamada).catch(() => {});
      }
    }
    try {
      const r = await store.optimista('lists', id, cambios, llamada);
      if (r?.item) store.upsert('lists', { ...store.estado.lists.get(id), ...r.item });
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  // ---------- menú de la lista ----------
  const otrasListas = () => ctx.listas().filter((l) => l.id !== id && !esTemporal(l.id));

  function abrirMenuLista() {
    const archivo = listaDeSistema(store.estado, ctx.boardId, 'archive');
    const hayTarjetas = tarjetas.some((c) => !esTemporal(c.id));
    abrirMenu(botonMenu, [
      { texto: t('lista.agregarTarjeta'), icono: 'plus', accion: () => abrirComposer() },
      { tipo: 'separador' },
      { tipo: 'grupo', texto: t('lista.ordenar'), items: [
        { texto: t('lista.ordenarNombre'), icono: 'type', accion: () => ordenar('name', 'asc') },
        { texto: t('lista.ordenarVence'), icono: 'calendar', accion: () => ordenar('dueDate', 'asc') },
        { texto: t('lista.ordenarNuevas'), icono: 'arrow-down', accion: () => ordenar('createdAt', 'desc') },
        { texto: t('lista.ordenarViejas'), icono: 'arrow-up', accion: () => ordenar('createdAt', 'asc') },
      ] },
      { tipo: 'separador' },
      { texto: t('lista.moverTodas'), icono: 'move', deshabilitado: !hayTarjetas || !otrasListas().length,
        accion: () => menuMoverTodas() },
      lista.type === 'closed' && archivo
        ? { texto: t('lista.archivarTodas'), icono: 'archive', deshabilitado: !hayTarjetas, accion: () => archivarTodas(archivo) }
        : null,
      { texto: t('lista.color'), icono: 'palette', accion: () => elegirColor() },
      // Un solo ítem que alterna (no radios: el menú arrancaría con el foco en la opción marcada).
      lista.type === 'closed'
        ? { texto: t('lista.hacerAbierta'), icono: 'square', accion: () => cambiarTipo('active') }
        : { texto: t('lista.hacerCerrada'), icono: 'square-check-big', accion: () => cambiarTipo('closed') },
      { tipo: 'separador' },
      ...moverListaItems(),
      { tipo: 'separador' },
      { texto: t('lista.copiar'), icono: 'copy', accion: () => copiarLista() },
      { texto: t('lista.archivar'), icono: 'archive', accion: () => archivarLista() },
    ], { etiqueta: t('lista.acciones', { nombre: lista.name }) });
  }

  /** Correr la lista un lugar sin arrastrar (Task 7). */
  function moverListaItems() {
    if (!ctx.moverLista) return [];
    const todas = ctx.listas().filter((l) => !esTemporal(l.id)).map((l) => l.id);
    const i = todas.indexOf(id);
    return [
      { texto: t('arrastre.moverListaIzquierda'), icono: 'arrow-left', deshabilitado: i <= 0, accion: () => ctx.moverLista(id, -1) },
      { texto: t('arrastre.moverListaDerecha'), icono: 'arrow-right', deshabilitado: i < 0 || i >= todas.length - 1,
        accion: () => ctx.moverLista(id, 1) },
    ];
  }

  async function ordenar(fieldName, order) {
    try {
      const r = await pedir('POST', `/api/lists/${enc(id)}/sort`, { fieldName, order });
      store.aplicar(r, 'lists');
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  function menuMoverTodas() {
    abrirMenu(botonMenu, otrasListas().map((l) => ({
      texto: l.name, icono: 'arrow-right', accion: () => moverTodas(l),
    })), { etiqueta: t('lista.moverTodas'), cabecera: h('p', { class: 'menu__titulo' }, t('lista.moverTodas')) });
  }

  /** Ruling P9: un PATCH por tarjeta, en orden, todos optimistas a la vez (las llamadas van de a una). */
  async function moverTodas(destino) {
    const moviles = tarjetas.filter((c) => !esTemporal(c.id));
    const enDestino = ctx.indice().tarjetasPorLista.get(destino.id) ?? [];
    let pos = enDestino.length ? (enDestino[enDestino.length - 1].position ?? 0) : 0;
    let cadena = Promise.resolve();
    let fallas = 0;
    const promesas = moviles.map((c) => {
      pos += POS_GAP;
      const cambios = { listId: destino.id, position: pos };
      const llamada = cadena.then(() => pedir('PATCH', `/api/cards/${enc(c.id)}`, cambios));
      cadena = llamada.catch(() => {});
      return store.optimista('cards', c.id, cambios, llamada)
        .then((r) => { if (r?.item) store.upsert('cards', { ...store.estado.cards.get(c.id), ...r.item }); })
        .catch((e) => { fallas++; console.error(e); });
    });
    await Promise.all(promesas);
    if (fallas) avisar(plural('lista.errorMover', fallas), { tipo: 'error' });
    else avisar(plural('lista.movidas', moviles.length, { lista: destino.name }), { tipo: 'ok' });
  }

  async function archivarTodas(archivo) {
    try {
      const r = await pedir('POST', `/api/lists/${enc(id)}/move-cards`, { listId: archivo.id });
      store.aplicar(r, 'lists');
      avisar(plural('lista.archivadas', r?.included?.cards?.length ?? 0), { tipo: 'ok' });
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  function elegirColor() {
    let pop = null;
    const muestra = (nombre) => {
      const b = h('button', {
        type: 'button', class: ['colores-lista__muestra', !nombre && 'colores-lista__muestra--ninguno'],
        'aria-pressed': String((lista.color ?? null) === nombre),
        'aria-label': nombre ? t(`lista.colores.${nombre}`) : t('lista.sinColor'),
        title: nombre ? t(`lista.colores.${nombre}`) : t('lista.sinColor'),
        onClick: () => { pop?.cerrar(); if ((lista.color ?? null) !== nombre) actualizarLista({ color: nombre }); },
      }, h('span', { class: 'colores-lista__marca', 'aria-hidden': 'true' }, icono('check')));
      if (nombre) b.style.setProperty('--muestra', `var(--lista-${nombre})`);
      return b;
    };
    const grilla = h('div', { class: 'colores-lista__grilla' }, muestra(null), Object.keys(COLORES_LISTA).map(muestra));
    // Flechas para recorrer la grilla (4 por fila), además de Tab.
    grilla.addEventListener('keydown', (e) => {
      const paso = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 4, ArrowUp: -4 }[e.key];
      if (!paso) return;
      const botones = [...grilla.querySelectorAll('button')];
      const i = botones.indexOf(document.activeElement);
      const destino = botones[Math.min(botones.length - 1, Math.max(0, i + paso))];
      e.preventDefault();
      destino?.focus();
    });
    pop = abrirPopover(botonMenu, h('div', { class: 'colores-lista' },
      h('p', { class: 'colores-lista__titulo' }, t('lista.color')), grilla),
    { etiqueta: t('lista.color') });
    (pop.panel.querySelector('[aria-pressed=true]') ?? pop.panel.querySelector('button'))?.focus();
  }

  function cambiarTipo(type) {
    if (type !== lista.type) actualizarLista({ type });
  }

  async function archivarLista() {
    const nombre = lista.name;
    const ahora = new Date().toISOString();
    // La columna desaparece: el foco pasa a la lista vecina (o a "Agregar lista") en vez de perderse.
    const vecina = el.previousElementSibling ?? el.nextElementSibling;
    (vecina?.querySelector('.lista__nombre, .lista__menu') ?? el.closest('.tablero__lienzo')?.querySelector('.agregar-lista__boton'))?.focus();
    try {
      const r = await store.optimista('xLists', id, { listId: id, archivedAt: ahora, archivedByUserId: null },
        pedir('POST', `/api/x/lists/${enc(id)}/archive`));
      if (r?.item) store.upsert('xLists', r.item);
      avisar(t('lista.archivada', { nombre }), { tipo: 'ok', deshacer: () => restaurar() });
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  async function restaurar() {
    try {
      const r = await store.optimista('xLists', id, { archivedAt: null, archivedByUserId: null },
        pedir('POST', `/api/x/lists/${enc(id)}/restore`));
      if (r?.item) store.upsert('xLists', r.item);
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  /** Copiar = crear una lista al lado y duplicar sus tarjetas en orden (con etiquetas, miembros y checklists). */
  function copiarLista() {
    const campo = h('input', { type: 'text', id: `copiar-lista-${id}`, value: t('lista.copiaDe', { nombre: lista.name }),
      maxLength: 128, required: true, autocomplete: 'off' });
    const boton = h('button', { type: 'submit', class: 'boton boton--primario' }, t('lista.copiar'));
    let modal = null;
    const form = h('form', { class: 'formulario', onSubmit: async (e) => {
      e.preventDefault();
      const nombre = campo.value.trim();
      if (!nombre) { campo.focus(); return; }
      boton.disabled = true;
      modal.cerrar();
      await duplicarLista(nombre);
    } },
    h('div', { class: 'campo' }, h('label', { htmlFor: campo.id }, t('lista.nombre')), campo),
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')), boton));
    modal = abrirModal({ titulo: t('lista.copiarTitulo'), contenido: form, enfocar: campo });
    campo.select();
  }

  async function duplicarLista(nombre) {
    const todas = ctx.listas();
    const i = todas.findIndex((l) => l.id === id);
    const position = posicionEntre(lista.position ?? null, todas[i + 1]?.position ?? null);
    const originales = tarjetas.filter((c) => !esTemporal(c.id));
    let nueva;
    try {
      const r = await pedir('POST', `/api/boards/${enc(ctx.boardId)}/lists`, { type: lista.type, position, name: nombre });
      store.aplicar(r, 'lists');
      nueva = r.item;
      if (lista.color) {
        const c = await pedir('PATCH', `/api/lists/${enc(nueva.id)}`, { color: lista.color });
        store.aplicar(c, 'lists');
      }
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
      return;
    }
    let fallas = 0;
    for (const c of originales) {
      try {
        const r = await pedir('POST', `/api/cards/${enc(c.id)}/duplicate`, { listId: nueva.id, position: c.position ?? POS_GAP, name: c.name });
        store.aplicar(r, 'cards');
      } catch (e) {
        fallas++;
        console.error(e);
      }
    }
    avisar(fallas ? plural('lista.errorCopiar', fallas) : t('lista.copiada', { nombre }), { tipo: fallas ? 'error' : 'ok' });
  }

  // ---------- agregar tarjeta ----------
  let composer = null;
  const botonAgregar = h('button', { type: 'button', class: 'lista__agregar', onClick: () => abrirComposer() },
    icono('plus'), t('lista.agregarTarjeta'));

  function abrirComposer() {
    if (!caps.editar || esTemporal(id)) return;
    if (!composer) {
      const campo = h('textarea', {
        class: 'composer__campo', rows: 2, maxLength: 1024, 'aria-label': t('lista.nombreTarjeta'),
        placeholder: t('lista.nombreTarjeta'),
      });
      const cerrar = () => {
        composer = null;
        pie.replaceChildren(botonAgregar);
        botonAgregar.focus();
      };
      const enviar = () => {
        const nombre = campo.value.replace(/\s+/g, ' ').trim();
        if (!nombre) { campo.focus(); return; }
        campo.value = '';
        campo.focus();
        crearTarjeta(nombre);
      };
      campo.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); enviar(); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrar(); }
      });
      // Clic afuera con el campo vacío: se cierra (con texto queda abierto, para no perderlo). No mientras está abierto
      // el menú de plantillas (el foco está en el menú, fuera del composer).
      let conMenu = false;
      campo.addEventListener('blur', () => {
        setTimeout(() => {
          if (composer && !conMenu && !composer.contains(document.activeElement) && !campo.value.trim()) cerrar();
        }, 120);
      });
      // "Desde plantilla" (Task 23): sólo si el tablero tiene tarjetas plantilla.
      const plantillas = plantillasDeTarjeta(store.estado, ctx.boardId);
      const desdePlantilla = plantillas.length ? h('button', {
        type: 'button', class: 'boton boton--chico composer__plantilla', 'aria-haspopup': 'menu', title: t('plantillas.tarjetaDesdeAyuda'),
        onClick: (e) => {
          const actuales = plantillasDeTarjeta(store.estado, ctx.boardId);
          if (!actuales.length) return;
          conMenu = true;
          abrirMenu(e.currentTarget, actuales.map((c) => ({
            texto: c.name, icono: 'bookmark',
            accion: () => crearDesdePlantilla(store, c, { listId: id, ultimaPosicion: tarjetas[tarjetas.length - 1]?.position ?? 0 }),
          })), { etiqueta: t('plantillas.tarjetasPlantilla'), alCerrar: () => { conMenu = false; } });
        },
      }, icono('bookmark'), t('plantillas.tarjetaDesde')) : null;
      composer = h('form', { class: 'composer', onSubmit: (e) => { e.preventDefault(); enviar(); } },
        campo,
        h('div', { class: 'composer__acciones' },
          h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('lista.crearTarjeta')),
          desdePlantilla,
          h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.cancelar'), onClick: cerrar }, icono('x'))));
      pie.replaceChildren(composer);
    }
    const campo = composer.querySelector('textarea');
    campo.focus();
    campo.scrollIntoView({ block: 'nearest' });
  }

  async function crearTarjeta(name) {
    const board = ctx.board();
    const ultima = tarjetas[tarjetas.length - 1];
    const position = Math.max(ultima?.position ?? 0, ...espejosLista.map((m) => m.position ?? 0)) + POS_GAP;
    const tmp = idTemporal();
    store.upsert('cards', {
      id: tmp, boardId: ctx.boardId, listId: id, name, position, type: board?.defaultCardType ?? 'project',
      description: null, dueDate: null, isDueCompleted: null, stopwatch: null, commentsTotal: 0, coverAttachmentId: null,
      createdAt: new Date().toISOString(),
    });
    ul.lastElementChild?.scrollIntoView({ block: 'nearest' });
    try {
      const r = await pedir('POST', `/api/lists/${enc(id)}/cards`, { type: board?.defaultCardType ?? 'project', position, name });
      store.lote(() => {
        store.quitar('cards', tmp);
        store.aplicar(r, 'cards');
      });
      // Con un filtro que la deja afuera, la tarjeta recién creada desaparece: se avisa (región aria-live).
      const creada = r?.item ? store.estado.cards.get(String(r.item.id)) : null;
      if (creada && ctx.ocultaPorFiltro?.(creada)) avisar(t('filtros.creadaOculta', { nombre: name }), { tipo: 'info' });
    } catch (e) {
      console.error(e);
      store.quitar('cards', tmp);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  // ---------- pintar ----------
  function pintarCabecera() {
    const firma = JSON.stringify([lista.name, lista.color, lista.type, tarjetas.length, vistas, filtrando, caps.editar]);
    if (firma === firmaCabecera) return;
    firmaCabecera = firma;
    pintarTitulo();
    // Con filtro: "3/8" (las que se ven de las que hay).
    cuenta.textContent = filtrando ? `${vistas}/${tarjetas.length}` : String(tarjetas.length);
    cuenta.title = filtrando ? plural('filtros.coinciden', vistas, { total: tarjetas.length }) : plural('tarjeta.cantidad', tarjetas.length);
    cerrada.hidden = lista.type !== 'closed';
    const color = lista.color && Object.hasOwn(COLORES_LISTA, lista.color) ? lista.color : null;
    el.classList.toggle('lista--con-color', !!color);
    if (color) caja.style.setProperty('--lista-color', `var(--lista-${color})`);
    else caja.style.removeProperty('--lista-color');
    el.classList.toggle('lista--pendiente', esTemporal(id));
    botonMenu.hidden = !caps.editar || esTemporal(id);
    botonMenu.setAttribute('aria-label', t('lista.acciones', { nombre: lista.name }));
    if (!caps.editar || esTemporal(id)) {
      composer = null;
      pie.replaceChildren();
    } else if (!composer && !pie.contains(botonAgregar)) {
      pie.replaceChildren(botonAgregar);
    }
  }

  function pintar(estado, listaNueva, comun) {
    lista = listaNueva;
    caps = comun.caps;
    tarjetas = comun.indice.tarjetasPorLista.get(id) ?? [];
    // Filtro del tablero: las que no pasan no se pintan (el arrastre cuenta posiciones entre las del DOM).
    filtrando = !!comun.cumple;
    const aPintar = filtrando ? tarjetas.filter(comun.cumple) : tarjetas;
    vistas = aPintar.length;
    pintarCabecera();
    // Cada mini se rearma sólo si cambió lo que muestra (la clave incluye la firma).
    // Espejos (Task 27): intercalados por posición; con un filtro activo no se muestran (sus datos son de otro tablero).
    espejosLista = comun.espejos?.get(id) ?? [];
    const espejos = filtrando ? [] : espejosLista;
    const items = ordenarConEspejos(aPintar, espejos).map((it) => {
      if (it.tipo === 'espejo') {
        const d = datosEspejo(it.espejo);
        return { espejo: true, d, clave: `espejo:${d.id}\u0000${caps.editar}\u0000${JSON.stringify(d)}` };
      }
      const d = datosTarjeta(estado, it.card, { ahora: comun.ahora, indice: comun.indice, edades: comun.edades });
      return { d, clave: `${it.card.id}\u0000${caps.editar}\u0000${JSON.stringify(d)}` };
    });
    const activo = ul.contains(document.activeElement) ? document.activeElement : null;
    const marcado = activo?.closest('[data-card-id], [data-espejo-id]');
    const pista = activo ? { card: marcado?.dataset.cardId, espejo: marcado?.dataset.espejoId, clase: activo.className } : null;
    reconciliar(ul, items, (x) => x.clave, (x) => {
      if (x.espejo) return ctx.decorarEspejo ? ctx.decorarEspejo(espejoMini(x.d), x.d) : espejoMini(x.d);
      return ctx.decorarTarjeta ? ctx.decorarTarjeta(tarjetaMini(x.d), x.d) : tarjetaMini(x.d);
    });
    if (pista && !activo.isConnected) { // la mini enfocada se rearmó: el foco pasa a la nueva
      const li = [...ul.children].find((x) => (pista.espejo ? x.dataset.espejoId === pista.espejo : x.dataset.cardId === pista.card));
      const nuevo = li && ([...li.querySelectorAll('a, button')].find((x) => x.className === pista.clase) ?? li.querySelector('a'));
      nuevo?.focus();
    }
  }

  return { el, pintar, abrirComposer };
}
