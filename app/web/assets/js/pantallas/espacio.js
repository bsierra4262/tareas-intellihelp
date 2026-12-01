// Espacio de trabajo (/projects/:id): nombre y descripción, pestañas Tableros, Miembros y Ajustes. Los tableros se
// ven como mosaicos o, con ?vista=tabla (Task 21), como una tabla con las tarjetas de todos (vistas/tabla.js).
// También los diálogos de crear tablero y crear espacio (los usan Inicio y el botón + de la barra).
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t, plural } from '../nucleo/i18n.js';
import { pedir, subir } from '../nucleo/api.js';
import { avisar } from '../nucleo/avisos.js';
import { navegar } from '../nucleo/rutas.js';
import { capacidades } from '../nucleo/permisos.js';
import { porPosicion } from '../nucleo/selectores.js';
import { filtroDesdeQuery, hayFiltro, cumpleFiltro, indiceFiltro } from '../nucleo/filtros.js';
import { formatearFecha } from '../nucleo/fechas.js';
import { POS_GAP, posicionEntre } from '../nucleo/posiciones.js';
import { abrirModal } from '../componentes/modal.js';
import { abrirMenu } from '../componentes/menu.js';
import { avatar } from '../componentes/avatar.js';
import { datosLateral } from './shell.js';
import { cargarMiembrosDelEspacio, cargarMiembrosDeTablero, seccionesMiembrosEspacio, firmaMiembrosEspacio } from './tablero/miembros.js';
import { mosaicoTablero, mosaicoCrear, mosaicosCargando, firmaMosaico, pintarConFoco } from './inicio.js';
import { paletaFondos, selectorFondo, estiloFondo, aplicarFondo, fondoDeProyecto, mismoFondo } from './tablero/fondos.js';
import { selectorPlantillas, copiarTablero, casillaTarjetas } from './tablero/plantillas.js';

const valores = (estado, tipo) => [...(estado[tipo]?.values() ?? [])];

function esManagerDe(estado, proyectoId, userId) {
  return valores(estado, 'projectManagers').some((pm) => pm.projectId === proyectoId && pm.userId === userId);
}

function imagenesDe(estado, proyectoId) {
  return valores(estado, 'backgroundImages').filter((i) => i.projectId === proyectoId);
}

/** Mensaje para un error de la API al escribir. */
function mensajeError(e) {
  if (e?.status === 0) return t('error.red');
  if (e?.status === 403) return t('error.sinPermiso');
  if (e?.status === 404) return t('error.noEncontrado');
  return t('error.generico');
}

/**
 * Sube una imagen de fondo al espacio (sólo managers). `paraTablero`: usa POST /api/x/projects/:id/background-images,
 * que guarda la imagen sin tocar el fondo del espacio. Si no, la ruta de Planka, que además la pone de fondo del espacio.
 */
export async function subirImagenFondo(store, proyectoId, archivo, alProgreso, { paraTablero = false } = {}) {
  const datos = new FormData();
  datos.append('file', archivo);
  const base = paraTablero ? '/api/x/projects' : '/api/projects';
  const r = await subir(`${base}/${encodeURIComponent(proyectoId)}/background-images`, datos, alProgreso);
  const img = r?.item;
  if (!img) return null;
  store.upsert('backgroundImages', img);
  const p = store.estado.projects.get(proyectoId);
  if (!paraTablero && p) store.upsert('projects', { ...p, backgroundType: 'image', backgroundImageId: String(img.id) });
  return img;
}

/** Cambia el fondo propio de un tablero (PATCH /api/x/boards/:id, optimista). */
export async function cambiarFondoTablero(store, boardId, fondo) {
  try {
    await store.optimista('xBoards', boardId, { boardId, background: fondo },
      pedir('PATCH', `/api/x/boards/${encodeURIComponent(boardId)}`, { background: fondo }));
  } catch (e) {
    console.error(e);
    avisar(mensajeError(e), { tipo: 'error' });
  }
}

// ---------- diálogo: crear tablero ----------

/** Tope del archivo de Trello (el mismo TRELLO_MAX_BYTES del servidor). */
export const TRELLO_MAX_MB = 10;

/** Mensaje para un error al importar: el 422 de Planka ("Invalid import file", "Import file exceeds limits", el límite de subida). */
export function mensajeImportar(e) {
  if (e?.status === 422) {
    if (/exceeds limits|Upload limit/i.test(e.message ?? '')) return t('crearTablero.archivoExcede');
    return t('crearTablero.archivoInvalido');
  }
  return mensajeError(e);
}

/**
 * Crear tablero: nombre, espacio (los que el usuario administra) y fondo. Al terminar abre el tablero.
 * Pestaña "Desde plantilla" (Task 23): en vez del fondo, elegir una plantilla (y si trae sus tarjetas); el tablero se
 * crea con POST /api/x/boards/:plantilla/copy.
 * Pestaña "Importar de Trello" (Task 28): el .json exportado de Trello va en multipart a la ruta de Planka
 * (POST /api/projects/:id/boards con importType=trello e importFile); si el nombre está vacío, se toma el del archivo.
 * `ctx` = {store, sesion}; `proyectoId`: el espacio preelegido.
 */
export function abrirCrearTablero({ store, sesion }, { proyectoId = null } = {}) {
  const estado = store.estado;
  const usuario = sesion.usuario;
  const propios = datosLateral(estado, usuario).espacios.filter((e) => e.esManager).map((e) => e.proyecto);
  if (!propios.length) {
    const aviso = abrirModal({
      titulo: t('crearTablero.titulo'),
      contenido: [h('p', { class: 'confirmar__texto' }, t('crearTablero.sinEspacios')),
        h('div', { class: 'modal__acciones' }, h('button', { type: 'button', class: 'boton boton--primario', onClick: () => aviso.cerrar() }, t('accion.aceptar')))],
    });
    aviso.dialogo.querySelector('.boton--primario').focus();
    return;
  }
  let proyecto = propios.find((p) => p.id === proyectoId) ?? propios[0];
  let fondo = null;

  const nombre = h('input', { type: 'text', id: 'crear-tablero-nombre', name: 'nombre', required: true, maxLength: 128, autocomplete: 'off' });
  const selector = h('select', { id: 'crear-tablero-espacio', name: 'espacio' },
    propios.map((p) => h('option', { value: p.id, selected: p.id === proyecto.id }, p.name)));
  const vistaNombre = h('span', { class: 'mosaico__nombre' }, t('crearTablero.sinNombre'));
  const vista = h('div', { class: 'mosaico mosaico--vista', 'aria-hidden': 'true' }, h('span', { class: 'mosaico__enlace' }, h('span', { class: 'mosaico__pie' }, vistaNombre)));
  const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
  const crear = h('button', { type: 'submit', class: 'boton boton--primario' }, t('crearTablero.crear'));

  function pintarVista() {
    vistaNombre.textContent = nombre.value.trim() || t('crearTablero.sinNombre');
    const p = store.estado.projects.get(proyecto.id) ?? proyecto;
    aplicarFondo(vista, estiloFondo({ background: fondo }, p, store.estado.backgroundImages, { miniatura: true }));
  }

  const paleta = paletaFondos({
    actual: null,
    imagenes: imagenesDe(estado, proyecto.id),
    alElegir: (f) => { fondo = f; pintarVista(); },
    subir: (archivo, alProgreso) => subirImagenFondo(store, proyecto.id, archivo, alProgreso, { paraTablero: true }),
  });

  // ---------- en blanco / desde plantilla ----------
  let modo = 'blanco';
  let nombreTocado = false;
  const plantillas = selectorPlantillas({ alElegir: (b) => {
    error.hidden = true;
    if (!nombreTocado || !nombre.value.trim()) { nombre.value = b.name; nombreTocado = false; }
  } });
  const [campoTarjetas, conTarjetas] = casillaTarjetas('crear-tablero-tarjetas');
  const panelPlantilla = h('div', { class: 'crear-tablero__plantilla', hidden: true }, plantillas.el, campoTarjetas);
  const grupoFondo = h('fieldset', { class: 'campo campo--grupo' }, h('legend', {}, t('fondo.titulo')), paleta);
  const archivoTrello = h('input', { type: 'file', id: 'crear-tablero-trello', accept: '.json,application/json', 'aria-describedby': 'crear-tablero-trello-ayuda' });
  const panelImportar = h('div', { class: 'campo crear-tablero__importar', hidden: true },
    h('label', { htmlFor: archivoTrello.id }, t('crearTablero.archivo')), archivoTrello,
    h('p', { class: 'crear-tablero__ayuda', id: 'crear-tablero-trello-ayuda' }, t('crearTablero.archivoAyuda')));
  archivoTrello.addEventListener('change', async () => {
    error.hidden = true;
    const archivo = archivoTrello.files?.[0];
    if (!archivo || archivo.size > TRELLO_MAX_MB * 1048576 || (nombreTocado && nombre.value.trim())) return;
    try { // el nombre del tablero de Trello, si el usuario no escribió otro
      const datos = JSON.parse(await archivo.text());
      if (typeof datos?.name === 'string' && datos.name.trim() && !(nombreTocado && nombre.value.trim())) {
        nombre.value = datos.name.trim().slice(0, 128);
        nombreTocado = false;
        pintarVista();
      }
    } catch { /* el servidor dice si el archivo no sirve */ }
  });
  const MODOS = ['blanco', 'plantilla', 'importar'];
  const TEXTO_MODO = { blanco: 'plantillas.enBlanco', plantilla: 'plantillas.desdePlantilla', importar: 'crearTablero.importar' };
  const pestanas = MODOS.map((m) => h('button', {
    type: 'button', role: 'tab', id: `crear-tablero-tab-${m}`, class: 'pestanas__tab', 'aria-selected': String(m === modo),
    'aria-controls': 'crear-tablero-panel', tabIndex: m === modo ? 0 : -1,
    onClick: () => elegirModo(m),
    onKeydown: (e) => {
      const paso = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
      if (!paso) return;
      e.preventDefault();
      const otro = MODOS[(MODOS.indexOf(m) + paso + MODOS.length) % MODOS.length];
      elegirModo(otro);
      pestanas[MODOS.indexOf(otro)].focus();
    },
  }, t(TEXTO_MODO[m])));
  const tabs = h('div', { class: 'pestanas crear-tablero__pestanas', role: 'tablist', 'aria-label': t('plantillas.modo') }, pestanas);

  function elegirModo(m) {
    modo = m;
    pestanas.forEach((b, i) => {
      b.setAttribute('aria-selected', String(MODOS[i] === m));
      b.tabIndex = MODOS[i] === m ? 0 : -1;
    });
    panel.setAttribute('aria-labelledby', `crear-tablero-tab-${m}`);
    vista.hidden = m !== 'blanco';
    grupoFondo.hidden = m !== 'blanco';
    panelPlantilla.hidden = m !== 'plantilla';
    panelImportar.hidden = m !== 'importar';
    crear.textContent = t(m === 'importar' ? 'crearTablero.importar' : 'crearTablero.crear');
    error.hidden = true;
    if (m === 'plantilla') plantillas.cargar();
  }

  nombre.addEventListener('input', () => { error.hidden = true; nombreTocado = true; pintarVista(); });
  selector.addEventListener('change', () => {
    proyecto = propios.find((p) => p.id === selector.value) ?? propios[0];
    paleta.fijarImagenes(imagenesDe(store.estado, proyecto.id));
    if (fondo?.type === 'image') { // las imágenes son de cada espacio: la elegida no existe en el otro
      fondo = null;
      paleta.fijarElegido(null);
    }
    pintarVista();
  });

  const panel = h('div', { id: 'crear-tablero-panel', class: 'formulario', role: 'tabpanel', 'aria-labelledby': 'crear-tablero-tab-blanco' },
    vista,
    h('div', { class: 'campo' }, h('label', { htmlFor: 'crear-tablero-nombre' }, t('crearTablero.nombre')), nombre),
    h('div', { class: 'campo' }, h('label', { htmlFor: 'crear-tablero-espacio' }, t('crearTablero.espacio')), selector),
    grupoFondo,
    panelPlantilla,
    panelImportar);

  const form = h('form', {
    class: 'formulario', noValidate: true,
    onSubmit: async (e) => {
      e.preventDefault();
      const valor = nombre.value.trim();
      if (!valor) {
        error.textContent = t('crearTablero.faltaNombre');
        error.hidden = false;
        nombre.focus();
        return;
      }
      if (modo === 'plantilla') {
        const plantilla = plantillas.elegida();
        if (!plantilla) {
          error.textContent = t('plantillas.faltaPlantilla');
          error.hidden = false;
          plantillas.enfocar();
          return;
        }
        crear.disabled = true;
        try {
          const id = await copiarTablero(store, plantilla.id, { projectId: proyecto.id, name: valor, includeCards: conTarjetas.checked });
          modal.cerrar();
          navegar(`/boards/${encodeURIComponent(id)}`);
        } catch (err) {
          console.error(err);
          error.textContent = mensajeError(err);
          error.hidden = false;
          crear.disabled = false;
        }
        return;
      }
      if (modo === 'importar') {
        const archivo = archivoTrello.files?.[0];
        const falta = !archivo ? t('crearTablero.faltaArchivo')
          : archivo.size > TRELLO_MAX_MB * 1048576 ? t('crearTablero.archivoGrande', { max: TRELLO_MAX_MB }) : null;
        if (falta) {
          error.textContent = falta;
          error.hidden = false;
          archivoTrello.focus();
          return;
        }
        crear.disabled = true;
        crear.textContent = t('crearTablero.importando');
        try {
          const hermanos = valores(store.estado, 'boards').filter((b) => b.projectId === proyecto.id).sort(porPosicion);
          const datos = new FormData();
          datos.append('name', valor);
          datos.append('position', String((hermanos.at(-1)?.position ?? 0) + POS_GAP));
          datos.append('importType', 'trello');
          datos.append('importFile', archivo);
          const r = await subir(`/api/projects/${encodeURIComponent(proyecto.id)}/boards`, datos);
          store.aplicar(r, 'boards');
          modal.cerrar();
          avisar(t('crearTablero.importado', { nombre: valor }), { tipo: 'ok' });
          navegar(`/boards/${encodeURIComponent(String(r.item.id))}`);
        } catch (err) {
          console.error(err);
          error.textContent = mensajeImportar(err);
          error.hidden = false;
          crear.disabled = false;
          crear.textContent = t('crearTablero.importar');
        }
        return;
      }
      crear.disabled = true;
      try {
        const hermanos = valores(store.estado, 'boards').filter((b) => b.projectId === proyecto.id).sort(porPosicion);
        const position = (hermanos.at(-1)?.position ?? 0) + POS_GAP;
        const r = await pedir('POST', `/api/projects/${encodeURIComponent(proyecto.id)}/boards`, { name: valor, position });
        store.aplicar(r, 'boards');
        const id = String(r.item.id);
        if (fondo) {
          try {
            const x = await pedir('PATCH', `/api/x/boards/${encodeURIComponent(id)}`, { background: fondo });
            if (x?.item) store.upsert('xBoards', x.item);
          } catch (err) {
            console.error(err);
            avisar(t('crearTablero.sinFondo'), { tipo: 'error' });
          }
        }
        modal.cerrar();
        navegar(`/boards/${encodeURIComponent(id)}`);
      } catch (err) {
        console.error(err);
        error.textContent = mensajeError(err);
        error.hidden = false;
        crear.disabled = false;
      }
    },
  },
  tabs,
  panel,
  error,
  h('div', { class: 'modal__acciones' },
    h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
    crear));

  const modal = abrirModal({ titulo: t('crearTablero.titulo'), contenido: form, ancho: 'grande' });
  modal.dialogo.classList.add('modal--formulario');
  pintarVista();
  nombre.focus();
}

// ---------- diálogo: crear espacio ----------

/** Crear espacio (sólo admin o projectOwner): nombre, descripción y tipo. Al terminar abre el espacio. */
export function abrirCrearEspacio({ store }) {
  const nombre = h('input', { type: 'text', id: 'crear-espacio-nombre', required: true, maxLength: 128, autocomplete: 'off' });
  const descripcion = h('textarea', { id: 'crear-espacio-descripcion', rows: 3, maxLength: 1024 });
  const tipo = (valor, marcado) => h('label', { class: 'opcion' },
    h('input', { type: 'radio', name: 'tipo', value: valor, checked: marcado }),
    h('span', { class: 'opcion__texto' },
      h('strong', {}, t(`crearEspacio.${valor}`)),
      h('span', {}, t(`crearEspacio.${valor}Texto`))));
  const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
  const crear = h('button', { type: 'submit', class: 'boton boton--primario' }, t('crearEspacio.crear'));
  const form = h('form', {
    class: 'formulario', noValidate: true,
    onSubmit: async (e) => {
      e.preventDefault();
      const valor = nombre.value.trim();
      if (!valor) {
        error.textContent = t('crearEspacio.faltaNombre');
        error.hidden = false;
        nombre.focus();
        return;
      }
      crear.disabled = true;
      const cuerpo = { name: valor, type: form.querySelector('input[name=tipo]:checked')?.value ?? 'private' };
      if (descripcion.value.trim()) cuerpo.description = descripcion.value.trim();
      try {
        const r = await pedir('POST', '/api/projects', cuerpo);
        store.aplicar({ ...r, item: { ...r.item, isFavorite: false } }, 'projects');
        modal.cerrar();
        navegar(`/projects/${encodeURIComponent(r.item.id)}`);
      } catch (err) {
        console.error(err);
        error.textContent = err?.status === 404 ? t('error.sinPermiso') : mensajeError(err);
        error.hidden = false;
        crear.disabled = false;
      }
    },
  },
  h('div', { class: 'campo' }, h('label', { htmlFor: 'crear-espacio-nombre' }, t('crearEspacio.nombre')), nombre),
  h('div', { class: 'campo' }, h('label', { htmlFor: 'crear-espacio-descripcion' }, t('crearEspacio.descripcion'),
    h('span', { class: 'campo__opcional' }, t('crearEspacio.opcional'))), descripcion),
  h('fieldset', { class: 'campo campo--grupo' }, h('legend', {}, t('crearEspacio.tipo')),
    tipo('private', true), tipo('shared', false)),
  error,
  h('div', { class: 'modal__acciones' },
    h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
    crear));
  nombre.addEventListener('input', () => { error.hidden = true; });
  const modal = abrirModal({ titulo: t('crearEspacio.titulo'), contenido: form });
  nombre.focus();
}

// ---------- pantalla ----------

const PESTANAS = ['tableros', 'miembros', 'ajustes'];

export function montar(contenedor, ruta, { store, sesion, cargarBase, carga, alCambiarCarga, alResync }) {
  const id = ruta.params.id;
  const usuario = sesion.usuario;
  const comoTabla = ruta.query.vista === 'tabla';
  let pestana = PESTANAS.includes(ruta.query.pestana) ? ruta.query.pestana : 'tableros';
  let firmaCabecera = '';
  let firmaPanel = '';
  let formAjustes = null; // el formulario no se rearma mientras se edita

  const raiz = h('div', { class: 'pagina pagina--ancha espacio' });
  contenedor.append(raiz);

  const permisos = (estado) => {
    const p = estado.projects.get(id);
    const esManager = esManagerDe(estado, id, usuario.id);
    const adminCompartido = usuario.role === 'admin' && !!p && p.ownerProjectManagerId == null;
    return { esManager, puedeOcultar: esManager || adminCompartido, ajustes: esManager || adminCompartido };
  };

  // ----- cabecera y pestañas (se arman una vez; se actualizan textos) -----
  const titulo = h('h1', { class: 'pagina__titulo espacio__titulo' });
  const descripcion = h('p', { class: 'pagina__texto espacio__descripcion' });
  const favorito = h('button', { type: 'button', class: 'boton boton--chico espacio__favorito', onClick: () => alternarFavorito() });
  const etiquetaOculto = h('span', { class: 'insignia', hidden: true }, icono('eye-off'), t('espacio.oculto'));
  const tabs = h('div', { class: 'pestanas', role: 'tablist', 'aria-label': t('espacio.secciones') });
  const panel = h('div', { class: 'espacio__panel', role: 'tabpanel', id: 'espacio-panel', tabIndex: 0 });
  const cabecera = h('header', { class: 'espacio__cabecera' },
    h('p', { class: 'espacio__sobretitulo' }, icono('folder'), t('pantalla.espacio')),
    h('div', { class: 'espacio__fila' }, titulo, etiquetaOculto, favorito),
    descripcion, tabs);

  function botonPestana(p) {
    return h('button', {
      type: 'button', role: 'tab', id: `espacio-tab-${p}`, class: 'pestanas__tab',
      'aria-selected': String(p === pestana), 'aria-controls': 'espacio-panel', tabIndex: p === pestana ? 0 : -1,
      onClick: () => elegirPestana(p),
      onKeydown: (e) => {
        const visibles = [...tabs.querySelectorAll('[role=tab]')];
        const i = visibles.indexOf(e.currentTarget);
        let destino = null;
        if (e.key === 'ArrowRight') destino = visibles[(i + 1) % visibles.length];
        else if (e.key === 'ArrowLeft') destino = visibles[(i - 1 + visibles.length) % visibles.length];
        else if (e.key === 'Home') destino = visibles[0];
        else if (e.key === 'End') destino = visibles.at(-1);
        if (destino) { e.preventDefault(); destino.focus(); destino.click(); }
      },
    }, t(`espacio.pestana.${p}`));
  }

  function elegirPestana(p) {
    if (p === pestana) return;
    pestana = p;
    formAjustes = null;
    firmaPanel = '';
    // La pestaña queda en la URL (para volver con atrás o compartir) sin volver a montar la pantalla.
    const url = new URL(location.href);
    if (p === 'tableros') url.searchParams.delete('pestana'); else url.searchParams.set('pestana', p);
    history.replaceState(null, '', url.pathname + url.search);
    for (const b of tabs.children) {
      const sel = b.id === `espacio-tab-${p}`;
      b.setAttribute('aria-selected', String(sel));
      b.tabIndex = sel ? 0 : -1;
    }
    panel.setAttribute('aria-labelledby', `espacio-tab-${p}`);
    pintar();
  }

  async function alternarFavorito() {
    const p = store.estado.projects.get(id);
    if (!p) return;
    const nuevo = !p.isFavorite;
    try {
      await store.optimista('projects', id, { isFavorite: nuevo },
        pedir('PATCH', `/api/projects/${encodeURIComponent(id)}`, { isFavorite: nuevo }));
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  // ----- Tableros -----
  function tablerosVisibles(estado) {
    return valores(estado, 'boards').filter((b) => b.projectId === id && capacidades(estado, b.id, usuario).ver).sort(porPosicion);
  }

  function menuTablero(ancla, board) {
    const estado = store.estado;
    const caps = capacidades(estado, board.id, usuario);
    const hermanos = tablerosVisibles(estado);
    const i = hermanos.findIndex((b) => b.id === board.id);
    const mover = (destino) => {
      const otros = hermanos.filter((b) => b.id !== board.id);
      const posicion = posicionEntre(otros[destino - 1]?.position ?? null, otros[destino]?.position ?? null);
      store.optimista('boards', board.id, { position: posicion },
        pedir('PATCH', `/api/boards/${encodeURIComponent(board.id)}`, { position: posicion }))
        .catch((e) => avisar(mensajeError(e), { tipo: 'error' }));
    };
    abrirMenu(ancla, [
      caps.administrar ? { texto: t('espacio.renombrar'), icono: 'pencil', accion: () => renombrarTablero(board) } : null,
      caps.editar ? { texto: t('espacio.cambiarFondo'), icono: 'palette', accion: () => elegirFondoTablero(ancla, board) } : null,
      caps.administrar && i > 0 ? { texto: t('espacio.moverAntes'), icono: 'arrow-left', accion: () => mover(i - 1) } : null,
      caps.administrar && i < hermanos.length - 1 ? { texto: t('espacio.moverDespues'), icono: 'arrow-right', accion: () => mover(i + 1) } : null,
    ], { etiqueta: t('espacio.accionesTablero', { nombre: board.name }) });
  }

  function elegirFondoTablero(ancla, board) {
    const estado = store.estado;
    const caps = capacidades(estado, board.id, usuario);
    selectorFondo(ancla, {
      actual: estado.xBoards.get(board.id)?.background ?? null,
      imagenes: imagenesDe(estado, id),
      alElegir: (f) => cambiarFondoTablero(store, board.id, f),
      subir: caps.administrar
        ? (archivo, alProgreso) => subirImagenFondo(store, id, archivo, alProgreso, { paraTablero: true })
        : null,
    });
  }

  function renombrarTablero(board) {
    const campo = h('input', { type: 'text', id: 'renombrar-tablero', value: board.name, maxLength: 128, required: true, autocomplete: 'off' });
    const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
    const form = h('form', {
      class: 'formulario', noValidate: true,
      onSubmit: (e) => {
        e.preventDefault();
        const valor = campo.value.trim();
        if (!valor) { error.textContent = t('crearTablero.faltaNombre'); error.hidden = false; campo.focus(); return; }
        modal.cerrar();
        if (valor === board.name) return;
        store.optimista('boards', board.id, { name: valor },
          pedir('PATCH', `/api/boards/${encodeURIComponent(board.id)}`, { name: valor }))
          .catch((err) => avisar(mensajeError(err), { tipo: 'error' }));
      },
    },
    h('div', { class: 'campo' }, h('label', { htmlFor: 'renombrar-tablero' }, t('crearTablero.nombre')), campo),
    error,
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
      h('button', { type: 'submit', class: 'boton boton--primario' }, t('accion.guardar'))));
    const modal = abrirModal({ titulo: t('espacio.renombrarTablero'), contenido: form });
    campo.select();
  }

  // ----- Ver como mosaicos o como tabla (cambia la URL: vuelve a montar la pantalla) -----
  const botonComo = (tabla) => h('button', { type: 'button', class: 'espacio__como', 'aria-pressed': String(tabla === comoTabla),
    onClick: () => {
      if (tabla === comoTabla) return;
      const url = new URL(location.href);
      if (tabla) url.searchParams.set('vista', 'tabla'); else url.searchParams.delete('vista');
      navegar(url.pathname + url.search);
    } }, icono(tabla ? 'layout-grid' : 'layout-dashboard'), t(tabla ? 'espacio.verTabla' : 'espacio.verMosaicos'));
  const selectorComo = h('div', { class: 'espacio__vistas', role: 'group', 'aria-label': t('espacio.verComo') },
    botonComo(false), botonComo(true));

  // ----- Tabla de todos los tableros -----
  // El feed general no trae las tarjetas de los tableros: la tabla se trae al montarla y con Actualizar; además, en
  // silencio, con la pestaña visible y si la última ronda arrancó hace 5 min o más (reloj, vuelta a la pestaña o
  // cambios perdidos): ver debeRefrescarTabla. Cada ronda carga de a 2 tableros espaciados (cargarTableros), por el
  // tope de conexiones de Hostinger (revisión final de la fase 2, I1). Cada ronda vuelve a mirar qué tableros hay
  // (los que se sumaron después también se cargan); si una ronda sigue en curso, no se empieza otra.
  const MIRAR_TABLA_MS = 60000; // cada cuánto se pregunta si toca (preguntar no hace requests)
  let modTabla = null;
  let tabla = null;
  let enCurso = false;
  let ultimoInicio = null; // ms de la última ronda empezada
  let actualizadaEn = null; // Date de la última ronda terminada
  let fallidosTabla = [];
  const controlTabla = new AbortController();
  const estadoTabla = h('div', { class: 'espacio__tabla-estado', role: 'status' });
  const cuandoTabla = h('span', { class: 'espacio__tabla-cuando' });
  const actualizarTabla = h('button', { type: 'button', class: 'boton boton--chico', onClick: () => cargarTabla('manual') },
    icono('refresh-cw'), t('vistas.tabla.actualizar'));
  const barraTabla = h('div', { class: 'espacio__tabla-barra', hidden: true }, cuandoTabla, actualizarTabla);
  const contenedorTabla = h('div', { class: 'espacio__tabla' }, estadoTabla, barraTabla);
  const filtroTabla = filtroDesdeQuery(ruta.query);
  if (comoTabla) {
    import('./vistas/tabla.js').then((m) => { modTabla = m; pintar(); }, (e) => {
      console.error(e);
      avisar(t('error.generico'), { tipo: 'error' });
    });
  }

  const tablaVisible = () => !!tabla && pestana === 'tableros' && document.visibilityState === 'visible';

  /** `motivo`: 'inicial' | 'manual' | 'reloj' | 'volver' | 'resync' (ver debeRefrescarTabla). */
  function cargarTabla(motivo) {
    if (!modTabla || controlTabla.signal.aborted) return;
    const ahora = Date.now();
    if (!modTabla.debeRefrescarTabla({ motivo, visible: tablaVisible(), enCurso, ultimoInicio, ahora })) return;
    enCurso = true;
    ultimoInicio = ahora;
    queueMicrotask(pintar);
    modTabla.cargarTableros(store, tablerosVisibles(store.estado).map((b) => b.id), { senal: controlTabla.signal })
      .then((fallidos) => { fallidosTabla = fallidos; actualizadaEn = new Date(); }, (e) => console.error(e))
      .finally(() => { enCurso = false; if (!controlTabla.signal.aborted) pintar(); });
  }

  function pintarTabla(estado) {
    if (!panel.contains(contenedorTabla)) {
      vaciar(panel).append(selectorComo, contenedorTabla);
      firmaPanel = 'tabla';
    }
    if (!modTabla) return;
    if (!tabla) {
      tabla = modTabla.crearTabla({ store, usuario, boardIds: () => tablerosVisibles(store.estado).map((b) => b.id), conTablero: true });
      contenedorTabla.append(tabla.el);
      cargarTabla('inicial');
    }
    const ahora = new Date();
    let cumple = null;
    if (hayFiltro(filtroTabla)) {
      const ix = indiceFiltro(estado);
      cumple = (c) => cumpleFiltro(estado, c, filtroTabla, ahora, usuario.id, ix);
    }
    tabla.pintar(estado, { ahora, cumple, filtrando: !!cumple });
    // "Cargando" sólo la primera vez: las rondas siguientes no cambian nada a la vista hasta que llegan.
    const primera = enCurso && !actualizadaEn;
    const nodos = [];
    if (primera) nodos.push(h('p', { class: 'espacio__tabla-texto' }, t('vistas.tabla.cargando')));
    else if (fallidosTabla.length) {
      nodos.push(h('p', { class: 'espacio__tabla-texto espacio__tabla-texto--error' }, plural('vistas.tabla.fallaron', fallidosTabla.length),
        h('button', { type: 'button', class: 'boton boton--chico', onClick: () => cargarTabla('manual') }, t('accion.reintentar'))));
    }
    // Sólo se reemplaza si cambió (es una región aria-live). La hora de la última ronda va fuera de ella.
    const firma = `${primera}|${fallidosTabla.length}`;
    if (estadoTabla.dataset.firma !== firma) { estadoTabla.dataset.firma = firma; estadoTabla.replaceChildren(...nodos); }
    barraTabla.hidden = !actualizadaEn;
    if (actualizadaEn) cuandoTabla.textContent = t('vistas.tabla.actualizado', { cuando: formatearFecha(actualizadaEn, 'relativa', ahora) });
    actualizarTabla.disabled = enCurso;
    actualizarTabla.setAttribute('aria-busy', String(enCurso));
    tabla.el.setAttribute('aria-busy', String(primera));
  }

  function panelTableros(estado, { esManager }) {
    const tableros = tablerosVisibles(estado);
    const mosaicos = tableros.map((b) => {
      const caps = capacidades(estado, b.id, usuario);
      const extra = caps.administrar || caps.editar ? h('button', {
        type: 'button', class: 'mosaico__menu', 'aria-haspopup': 'menu', 'aria-expanded': 'false',
        'aria-label': t('espacio.accionesTablero', { nombre: b.name }), title: t('espacio.acciones'),
        onClick: (e) => menuTablero(e.currentTarget, b),
      }, icono('ellipsis')) : null;
      return mosaicoTablero(estado, store, b, { extra });
    });
    if (esManager) mosaicos.push(mosaicoCrear(() => abrirCrearTablero({ store, sesion }, { proyectoId: id })));
    if (!mosaicos.length) return [h('div', { class: 'vacio' }, h('p', { class: 'vacio__texto' }, t('espacio.sinTableros')))];
    return [selectorComo, h('ul', { class: 'mosaicos', role: 'list' }, mosaicos)];
  }

  function firmaTableros(estado, permisosAhora) {
    return JSON.stringify([permisosAhora.esManager, tablerosVisibles(estado).map((b) => [...firmaMosaico(estado, b),
      capacidades(estado, b.id, usuario).editar])]);
  }

  // ----- Miembros -----
  // Los miembros de cada tablero no vienen con GET /api/projects: se piden al abrir la pestaña (de a 4).
  let cargaMiembros = 'no'; // no | cargando | listo
  let tablerosConError = new Set();
  function pedirMiembros() {
    if (cargaMiembros === 'cargando') return;
    cargaMiembros = 'cargando';
    cargarMiembrosDelEspacio(store, id).then((fallidos) => { tablerosConError = new Set(fallidos); }, (e) => console.error(e))
      .finally(() => { cargaMiembros = 'listo'; firmaPanel = ''; pintar(); });
    firmaPanel = '';
    queueMicrotask(pintar);
  }
  function reintentarTablero(boardId) {
    tablerosConError.delete(boardId);
    cargarMiembrosDeTablero(store, boardId).catch((e) => { console.error(e); tablerosConError.add(boardId); })
      .finally(() => { firmaPanel = ''; pintar(); });
    firmaPanel = '';
    pintar();
  }
  function panelMiembros(estado) {
    return seccionesMiembrosEspacio({ store, estado, proyectoId: id, usuario, cargaTableros: cargaMiembros,
      tablerosConError, reintentarTablero }).filter(Boolean);
  }

  // ----- Ajustes -----
  function panelAjustes(estado, perm) {
    const p = estado.projects.get(id);
    const nodos = [];
    if (perm.esManager || perm.puedeOcultar) {
      const nombre = h('input', { type: 'text', id: 'espacio-nombre', value: p.name ?? '', maxLength: 128, required: true, autocomplete: 'off' });
      const desc = h('textarea', { id: 'espacio-descripcion', rows: 3, maxLength: 1024, value: p.description ?? '' });
      const oculto = h('input', { type: 'checkbox', id: 'espacio-oculto', checked: !!p.isHidden });
      const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
      const guardar = h('button', { type: 'submit', class: 'boton boton--primario' }, t('accion.guardar'));
      const form = h('form', {
        class: 'formulario ajustes__bloque', noValidate: true,
        onSubmit: async (e) => {
          e.preventDefault();
          const actual = store.estado.projects.get(id);
          const cambios = {};
          if (perm.esManager) {
            const n = nombre.value.trim();
            if (!n) { error.textContent = t('crearEspacio.faltaNombre'); error.hidden = false; nombre.focus(); return; }
            if (n !== actual.name) cambios.name = n;
            const d = desc.value.trim() || null;
            if (d !== (actual.description ?? null)) cambios.description = d;
          }
          if (perm.puedeOcultar && oculto.checked !== !!actual.isHidden) cambios.isHidden = oculto.checked;
          error.hidden = true;
          if (!Object.keys(cambios).length) { avisar(t('espacio.sinCambios')); return; }
          guardar.disabled = true;
          try {
            const r = await store.optimista('projects', id, cambios,
              pedir('PATCH', `/api/projects/${encodeURIComponent(id)}`, cambios));
            if (r?.item) store.upsert('projects', { ...store.estado.projects.get(id), ...r.item });
            avisar(t('espacio.guardado'), { tipo: 'ok' });
          } catch (err) {
            console.error(err);
            error.textContent = mensajeError(err);
            error.hidden = false;
          } finally {
            guardar.disabled = false;
          }
        },
      },
      h('h2', { class: 'seccion__titulo' }, t('espacio.general')),
      perm.esManager ? h('div', { class: 'campo' }, h('label', { htmlFor: 'espacio-nombre' }, t('crearEspacio.nombre')), nombre) : null,
      perm.esManager ? h('div', { class: 'campo' }, h('label', { htmlFor: 'espacio-descripcion' }, t('crearEspacio.descripcion'),
        h('span', { class: 'campo__opcional' }, t('crearEspacio.opcional'))), desc) : null,
      perm.puedeOcultar ? h('label', { class: 'opcion', htmlFor: 'espacio-oculto' }, oculto,
        h('span', { class: 'opcion__texto' }, h('strong', {}, t('espacio.ocultar')), h('span', {}, t('espacio.ocultarTexto')))) : null,
      error,
      h('div', { class: 'formulario__acciones' }, guardar));
      nodos.push(form);
    }
    if (perm.esManager) {
      const paleta = paletaFondos({
        actual: fondoDeProyecto(p),
        imagenes: imagenesDe(estado, id),
        colores: false,
        alElegir: (f) => cambiarFondoEspacio(f),
        subir: (archivo, alProgreso) => subirImagenFondo(store, id, archivo, alProgreso),
      });
      nodos.push(h('section', { class: 'ajustes__bloque', 'aria-labelledby': 'espacio-fondo-titulo' },
        h('h2', { class: 'seccion__titulo', id: 'espacio-fondo-titulo' }, t('espacio.fondo')),
        h('p', { class: 'seccion__texto' }, t('espacio.fondoTexto')),
        paleta));
      nodos.push(h('section', { class: 'ajustes__bloque ajustes__peligro', 'aria-labelledby': 'espacio-borrar-titulo' },
        h('h2', { class: 'seccion__titulo', id: 'espacio-borrar-titulo' }, t('espacio.borrar')),
        h('p', { class: 'seccion__texto' }, t('espacio.borrarTexto')),
        h('button', { type: 'button', class: 'boton boton--peligro', onClick: () => borrarEspacio() }, icono('trash-2'), t('espacio.borrar'))));
    }
    return nodos;
  }

  async function cambiarFondoEspacio(f) {
    // Al subir una imagen, la ruta de Planka ya la dejó de fondo del espacio: no hace falta otro PATCH.
    if (mismoFondo(fondoDeProyecto(store.estado.projects.get(id)), f)) return;
    const cambios = f === null ? { backgroundType: null }
      : f.type === 'gradient' ? { backgroundType: 'gradient', backgroundGradient: f.value }
        : { backgroundType: 'image', backgroundImageId: f.imageId };
    try {
      await store.optimista('projects', id, cambios, pedir('PATCH', `/api/projects/${encodeURIComponent(id)}`, cambios));
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  function borrarEspacio() {
    const p = store.estado.projects.get(id);
    if (!p) return;
    const campo = h('input', { type: 'text', id: 'borrar-espacio-nombre', autocomplete: 'off', spellcheck: false });
    const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
    const borrar = h('button', { type: 'submit', class: 'boton boton--peligro', disabled: true }, t('espacio.borrarDefinitivo'));
    campo.addEventListener('input', () => { borrar.disabled = campo.value.trim() !== p.name.trim(); error.hidden = true; });
    const form = h('form', {
      class: 'formulario', noValidate: true,
      onSubmit: async (e) => {
        e.preventDefault();
        if (campo.value.trim() !== p.name.trim()) return;
        borrar.disabled = true;
        try {
          await pedir('DELETE', `/api/projects/${encodeURIComponent(id)}`);
          modal.cerrar();
          store.lote(() => {
            for (const pm of valores(store.estado, 'projectManagers')) if (pm.projectId === id) store.quitar('projectManagers', pm.id);
            store.quitar('projects', id);
          });
          avisar(t('espacio.borrado', { nombre: p.name }), { tipo: 'ok' });
          navegar('/');
        } catch (err) {
          console.error(err);
          error.textContent = err?.status === 422 ? t('espacio.borrarConTableros') : mensajeError(err);
          error.hidden = false;
          borrar.disabled = false;
        }
      },
    },
    h('p', { class: 'confirmar__texto' }, t('espacio.borrarAviso')),
    h('div', { class: 'campo' },
      h('label', { htmlFor: 'borrar-espacio-nombre' }, t('espacio.escribiNombre', { nombre: p.name })), campo),
    error,
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
      borrar));
    const modal = abrirModal({ titulo: t('espacio.borrarTitulo', { nombre: p.name }), contenido: form });
    campo.focus();
  }

  // ----- pintar -----
  function pintar() {
    const estado = store.estado;
    const p = estado.projects.get(id);
    if (!p) {
      firmaCabecera = '';
      formAjustes = null;
      const cargando = carga() === 'cargando';
      const err = carga() === 'error';
      vaciar(raiz).append(cargando
        ? h('div', { 'aria-busy': 'true' }, h('h1', { class: 'pagina__titulo' }, t('pantalla.espacio')), mosaicosCargando())
        : h('div', { class: 'vacio' },
          h('h1', { class: 'vacio__titulo' }, err ? t('shell.errorCarga') : t('espacio.noEncontrado')),
          err ? h('button', { type: 'button', class: 'boton', onClick: () => cargarBase() }, t('accion.reintentar'))
            : h('a', { class: 'boton', href: '/' }, t('accion.volver'))));
      return;
    }
    if (!raiz.contains(cabecera)) {
      vaciar(raiz).append(cabecera, panel);
      firmaPanel = '';
    }
    const perm = permisos(estado);
    const nuevaCab = JSON.stringify([p.name, p.description, p.isFavorite, p.isHidden, perm]);
    if (nuevaCab !== firmaCabecera) {
      firmaCabecera = nuevaCab;
      titulo.textContent = p.name;
      document.title = `${p.name} · ${t('app.nombre')}`;
      descripcion.textContent = p.description ?? '';
      descripcion.hidden = !p.description;
      etiquetaOculto.hidden = !p.isHidden;
      vaciar(favorito).append(icono('star'), p.isFavorite ? t('espacio.esFavorito') : t('espacio.marcarFavorito'));
      favorito.setAttribute('aria-pressed', String(!!p.isFavorite));
      const disponibles = PESTANAS.filter((x) => x !== 'ajustes' || perm.ajustes);
      if (!disponibles.includes(pestana)) pestana = 'tableros';
      const enfocada = tabs.contains(document.activeElement);
      vaciar(tabs).append(...disponibles.map(botonPestana));
      if (enfocada) tabs.querySelector('[aria-selected=true]')?.focus();
      panel.setAttribute('aria-labelledby', `espacio-tab-${pestana}`);
    }
    if (pestana === 'tableros' && comoTabla) {
      pintarTabla(estado);
    } else if (pestana === 'tableros') {
      const f = firmaTableros(estado, perm);
      if (f !== firmaPanel) { firmaPanel = f; pintarConFoco(panel, panelTableros(estado, perm)); }
    } else if (pestana === 'miembros') {
      if (cargaMiembros === 'no') pedirMiembros();
      const f = `${cargaMiembros}|${[...tablerosConError]}|${firmaMiembrosEspacio(estado, id, usuario)}`;
      if (f !== firmaPanel) { firmaPanel = f; pintarConFoco(panel, panelMiembros(estado)); }
    } else if (!formAjustes) {
      formAjustes = panelAjustes(estado, perm);
      firmaPanel = 'ajustes';
      vaciar(panel).append(...formAjustes);
    }
  }

  const quitar = [store.suscribir(pintar), alCambiarCarga(pintar)];
  // El feed general no trae las tarjetas de los tableros: si se perdieron cambios, la tabla se vuelve a cargar (visible
  // y sin una ronda en los últimos 5 min).
  if (alResync) quitar.push(alResync(() => { if (tabla) cargarTabla('resync'); }));
  if (comoTabla) {
    const reloj = setInterval(() => { if (tabla) cargarTabla('reloj'); }, MIRAR_TABLA_MS);
    const alVolver = () => { if (tabla) cargarTabla('volver'); };
    document.addEventListener('visibilitychange', alVolver);
    quitar.push(() => { clearInterval(reloj); document.removeEventListener('visibilitychange', alVolver); });
  }
  pintar();
  return () => { controlTabla.abort(); tabla?.destruir(); for (const fn of quitar) fn(); };
}

