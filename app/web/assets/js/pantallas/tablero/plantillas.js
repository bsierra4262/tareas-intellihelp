// Plantillas y copia de tableros (Task 23).
// - Copiar tablero (menú del tablero) y "Crear tablero desde aquí" (franja de un tablero plantilla): un diálogo con
//   nombre, espacio destino (los que el usuario administra), "Incluir las tarjetas" y, al copiar, "Guardar la copia como
//   plantilla". POST /api/x/boards/:id/copy {projectId, name, includeCards, asTemplate} y abre el tablero nuevo.
// - Convertir en plantilla / dejar de serlo: PATCH /api/x/boards/:id {isTemplate} (manager del espacio y editor).
// - La pestaña "Desde plantilla" de Crear tablero usa `selectorPlantillas` (GET /api/x/templates/boards).
// - Tarjetas plantilla: `plantillasDeTarjeta` (las del tablero, para "Desde plantilla" al agregar una tarjeta) y
//   `crearDesdePlantilla` (POST /api/cards/:id/duplicate {listId, position, name}: la copia no es plantilla, porque
//   duplicate no copia las extensiones x de la tarjeta).
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { navegar } from '../../nucleo/rutas.js';
import { listaDeSistema } from '../../nucleo/selectores.js';
import { abrirModal } from '../../componentes/modal.js';
import { datosLateral } from '../shell.js';
import { mensajeError } from './lista.js';

const enc = encodeURIComponent;
const POS_GAP = 65536;

/** POST /api/x/boards/:id/copy; carga el tablero nuevo (y su xBoard) en el store y devuelve su id. */
export async function copiarTablero(store, origenId, { projectId, name, includeCards, asTemplate = false }) {
  const r = await pedir('POST', `/api/x/boards/${enc(origenId)}/copy`, { projectId, name, includeCards, asTemplate });
  store.aplicar(r, 'boards');
  return String(r.item.id);
}

/** PATCH /api/x/boards/:id {isTemplate} (optimista) y lo avisa. */
export async function marcarPlantillaTablero(store, boardId, isTemplate) {
  const nombre = store.estado.boards.get(boardId)?.name ?? '';
  if (!store.estado.xBoards?.has(boardId)) {
    store.upsert('xBoards', { id: boardId, boardId, background: null, voting: 'disabled', isTemplate: false, emailAddress: null });
  }
  try {
    const r = await store.optimista('xBoards', boardId, { isTemplate },
      pedir('PATCH', `/api/x/boards/${enc(boardId)}`, { isTemplate }));
    if (r?.item) store.upsert('xBoards', r.item);
    avisar(t(isTemplate ? 'plantillas.convertida' : 'plantillas.quitada', { nombre }), { tipo: 'ok' });
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
  }
}

/** Espacios que el usuario administra (donde puede crear tableros). */
function espaciosPropios(store, usuario) {
  return datosLateral(store.estado, usuario).espacios.filter((e) => e.esManager).map((e) => e.proyecto);
}

/** Casilla con su texto (y ayuda opcional). Devuelve [contenedor, input]. */
function casilla(id, texto, { marcada = false, ayuda = null } = {}) {
  const input = h('input', { type: 'checkbox', id, class: 'selector__casilla', checked: marcada,
    'aria-describedby': ayuda ? `${id}-ayuda` : null });
  return [h('div', { class: 'campo' },
    h('label', { class: 'selector__check', htmlFor: id }, input, texto),
    ayuda ? h('p', { class: 'plantillas__ayuda', id: `${id}-ayuda` }, ayuda) : null), input];
}

/** Casilla "Incluir las tarjetas" con su ayuda. Devuelve [contenedor, input]. */
export function casillaTarjetas(id) {
  return casilla(id, t('plantillas.incluirTarjetas'), { marcada: true, ayuda: t('plantillas.incluirAyuda') });
}

/**
 * Diálogo para copiar el tablero `boardId` (`modo` 'copiar') o crear uno desde él cuando es plantilla ('plantilla').
 * `ctx` = {store, usuario}.
 */
export function abrirCopiarTablero({ store, usuario }, { boardId, modo = 'copiar' }) {
  const board = store.estado.boards.get(boardId);
  if (!board) return null;
  const propios = espaciosPropios(store, usuario);
  const tituloModal = t(modo === 'copiar' ? 'plantillas.copiarTitulo' : 'plantillas.desdeTitulo', { nombre: board.name });
  if (!propios.length) {
    const aviso = abrirModal({
      titulo: tituloModal,
      contenido: [h('p', { class: 'confirmar__texto' }, t('crearTablero.sinEspacios')),
        h('div', { class: 'modal__acciones' }, h('button', { type: 'button', class: 'boton boton--primario', onClick: () => aviso.cerrar() }, t('accion.aceptar')))],
    });
    aviso.dialogo.querySelector('.boton--primario').focus();
    return aviso;
  }
  const pre = `copiar-tablero-${boardId}`;
  const nombre = h('input', { type: 'text', id: `${pre}-nombre`, required: true, maxLength: 128, autocomplete: 'off',
    value: modo === 'copiar' ? t('plantillas.copiaDe', { nombre: board.name }) : board.name });
  const selector = h('select', { id: `${pre}-espacio` },
    propios.map((p) => h('option', { value: p.id, selected: p.id === board.projectId }, p.name)));
  const [campoTarjetas, tarjetas] = casillaTarjetas(`${pre}-tarjetas`);
  const [campoPlantilla, comoPlantilla] = modo === 'copiar' ? casilla(`${pre}-plantilla`, t('plantillas.comoPlantilla')) : [null, null];
  const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
  const textoBoton = modo === 'copiar' ? t('plantillas.copiar') : t('crearTablero.crear');
  const enviar = h('button', { type: 'submit', class: 'boton boton--primario' }, textoBoton);

  let modal = null;
  const form = h('form', { class: 'formulario', noValidate: true, onSubmit: async (e) => {
    e.preventDefault();
    const valor = nombre.value.replace(/\s+/g, ' ').trim();
    if (!valor) {
      error.textContent = t('crearTablero.faltaNombre');
      error.hidden = false;
      nombre.focus();
      return;
    }
    enviar.disabled = true;
    enviar.textContent = t('plantillas.copiando');
    error.hidden = true;
    try {
      const id = await copiarTablero(store, boardId, { projectId: selector.value, name: valor, includeCards: tarjetas.checked,
        asTemplate: !!comoPlantilla?.checked });
      modal.cerrar();
      avisar(t('plantillas.copiado', { nombre: valor }), { tipo: 'ok' });
      navegar(`/boards/${enc(id)}`);
    } catch (err) {
      console.error(err);
      error.textContent = mensajeError(err);
      error.hidden = false;
      enviar.disabled = false;
      enviar.textContent = textoBoton;
    }
  } },
  h('div', { class: 'campo' }, h('label', { htmlFor: nombre.id }, t('crearTablero.nombre')), nombre),
  h('div', { class: 'campo' }, h('label', { htmlFor: selector.id }, t('crearTablero.espacio')), selector),
  campoTarjetas,
  campoPlantilla,
  error,
  h('div', { class: 'modal__acciones' },
    h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')), enviar));
  nombre.addEventListener('input', () => { error.hidden = true; });
  modal = abrirModal({ titulo: tituloModal, contenido: form, enfocar: nombre });
  modal.dialogo.classList.add('modal--formulario');
  nombre.select();
  return modal;
}

/**
 * Lista de plantillas de tablero para elegir (radio). Se carga sola (GET /api/x/templates/boards) la primera vez que
 * se llama a `cargar()`. `alElegir(board)` al marcar una. Devuelve {el, cargar(), elegida(), enfocar()}.
 */
export function selectorPlantillas({ alElegir = () => {}, pedirApi = pedir } = {}) {
  let estado = 'inicial'; // inicial | cargando | listo | error
  let plantillas = [];
  let espacios = new Map();
  let elegida = null;
  const estadoTexto = h('p', { class: 'plantillas__estado', role: 'status' });
  const lista = h('div', { class: 'plantillas__lista', role: 'radiogroup', 'aria-label': t('plantillas.elegir') });
  const el = h('fieldset', { class: 'campo campo--grupo plantillas' }, h('legend', {}, t('plantillas.elegir')), estadoTexto, lista);

  function pintar() {
    estadoTexto.textContent = estado === 'cargando' ? t('plantillas.cargando') : estado === 'error' ? t('plantillas.error')
      : estado === 'listo' && !plantillas.length ? t('plantillas.sinPlantillas') : '';
    estadoTexto.hidden = !estadoTexto.textContent;
    lista.hidden = !plantillas.length;
    lista.replaceChildren(...plantillas.map((b) => {
      const id = `plantilla-tablero-${b.id}`;
      const espacio = espacios.get(String(b.projectId))?.name;
      return h('label', { class: 'plantillas__opcion', htmlFor: id },
        h('input', { type: 'radio', name: 'plantilla-tablero', id, value: b.id, checked: elegida?.id === b.id,
          onChange: () => { elegida = b; alElegir(b); } }),
        icono('bookmark'),
        h('span', { class: 'plantillas__nombre' }, b.name),
        espacio ? h('span', { class: 'plantillas__espacio' }, t('plantillas.deEspacio', { espacio })) : null);
    }));
  }

  async function cargar() {
    if (estado === 'cargando' || estado === 'listo') return;
    estado = 'cargando';
    pintar();
    try {
      const r = await pedirApi('GET', '/api/x/templates/boards');
      plantillas = (r?.items ?? []).map((b) => ({ ...b, id: String(b.id), projectId: String(b.projectId) }));
      espacios = new Map((r?.included?.projects ?? []).map((p) => [String(p.id), p]));
      estado = 'listo';
    } catch (e) {
      console.error(e);
      estado = 'error';
    }
    pintar();
  }

  pintar();
  return {
    el,
    cargar,
    elegida: () => elegida,
    enfocar: () => (lista.querySelector('input:checked') ?? lista.querySelector('input'))?.focus(),
  };
}

// ---------- tarjetas plantilla ----------

/** Tarjetas plantilla del tablero (xCards.isTemplate), sin las de archivo y papelera, por nombre. Pura. */
export function plantillasDeTarjeta(estado, boardId) {
  const fuera = new Set(['archive', 'trash'].map((tipo) => listaDeSistema(estado, boardId, tipo)?.id).filter(Boolean));
  return [...(estado.xCards?.values() ?? [])]
    .filter((x) => x.isTemplate)
    .map((x) => estado.cards?.get(String(x.cardId ?? x.id)))
    .filter((c) => c && String(c.boardId) === String(boardId) && !fuera.has(c.listId))
    .sort((a, b) => String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' }));
}

/**
 * Agrega al final de la lista `listId` una tarjeta copiada de la plantilla `card` (duplicate con lista, posición y el
 * nombre de la plantilla). Devuelve la tarjeta nueva o null si falló (ya avisado).
 */
export async function crearDesdePlantilla(store, card, { listId, ultimaPosicion = 0 }) {
  try {
    const r = await pedir('POST', `/api/cards/${enc(card.id)}/duplicate`,
      { listId, position: (ultimaPosicion ?? 0) + POS_GAP, name: card.name });
    store.aplicar(r, 'cards');
    avisar(t('plantillas.tarjetaCreada', { nombre: card.name }), { tipo: 'ok' });
    return r.item;
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
    return null;
  }
}
