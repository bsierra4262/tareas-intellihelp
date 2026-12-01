// Marco de la app: barra superior y panel lateral de espacios. El contenido de cada pantalla va en `contenido`.
// Barra: plegar panel, marca, Espacios, buscador (`/`, con desplegable: buscar_barra.js), crear (+), campana (Task 17: contador y panel, pantallas/notificaciones.js), avatar con su menú.
// Lateral: Inicio y Mis tarjetas, Favoritos (estrellas), las carpetas (compartidas, plegables, con sus espacios del más
// nuevo al más viejo: nucleo/carpetas.js) y cada espacio suelto con sus tableros; `[` lo pliega (en pantallas angostas
// es un cajón que se abre encima). El tablero abierto lleva aria-current="page".
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t, plural, idioma, iniciarIdioma } from '../nucleo/i18n.js';
import { navegar } from '../nucleo/rutas.js';
import { pedir } from '../nucleo/api.js';
import { capacidades } from '../nucleo/permisos.js';
import { porPosicion } from '../nucleo/selectores.js';
import { estiloFondo } from './tablero/fondos.js';
import { registrarAtajo, listaDeAtajos } from '../nucleo/atajos.js';
import { temaElegido, elegirTema, alternarTema } from '../nucleo/tema.js';
import { avisar } from '../nucleo/avisos.js';
import { abrirMenu } from '../componentes/menu.js';
import { abrirModal } from '../componentes/modal.js';
import { confirmar } from '../componentes/confirmar.js';
import {
  agruparLateral, plegadoPorDefecto, estaPlegado, leerPliegues, guardarPliegues, cambiosAlMover, puedeMoverProyecto,
  administraCarpetas, podarPliegues,
} from '../nucleo/carpetas.js';
import { avatar } from '../componentes/avatar.js';
import { montarDesplegable } from './buscar_barra.js';
import { contadorCampana } from './notificaciones.js';

const ANGOSTO = '(max-width: 800px)';
const CLAVE_PLEGADO = 'tareas.lateralPlegado';
const IDIOMAS_API = { es: 'es-ES', en: 'en-US' };
const enc = encodeURIComponent;

function leerPlegado() {
  try { return localStorage.getItem(CLAVE_PLEGADO) === '1'; } catch { return false; }
}
function guardarPlegado(v) {
  try { localStorage.setItem(CLAVE_PLEGADO, v ? '1' : '0'); } catch { /* sin almacenamiento */ }
}

/** Muestra de color del tablero en el lateral: la de estiloFondo (propio → espacio); sin fondo, el neutro del CSS. */
function muestraDe(estado, board) {
  const { clase, variables } = estiloFondo(estado.xBoards?.get(board.id), estado.projects?.get(board.projectId),
    estado.backgroundImages, { miniatura: true });
  return clase === 'fondo-tablero--defecto' ? null : variables['--tablero-fondo'];
}

/** Datos del lateral (puro sobre el estado): favoritos y espacios con los tableros que el usuario ve. */
export function datosLateral(estado, usuario) {
  const visibles = [...(estado.boards?.values() ?? [])].filter((b) => capacidades(estado, b.id, usuario).ver);
  const porId = new Map(visibles.map((b) => [b.id, b]));
  const favoritos = [...(estado.stars?.values() ?? [])]
    .sort(porPosicion)
    .map((s) => porId.get(String(s.boardId)))
    .filter(Boolean);
  const managers = [...(estado.projectManagers?.values() ?? [])];
  const espacios = [...(estado.projects?.values() ?? [])]
    .map((proyecto) => ({
      proyecto,
      tableros: visibles.filter((b) => b.projectId === proyecto.id).sort(porPosicion),
      esManager: managers.some((pm) => pm.projectId === proyecto.id && pm.userId === usuario.id),
    }))
    .filter((e) => e.tableros.length > 0 || e.esManager)
    .sort((a, b) => (b.proyecto.isFavorite === true) - (a.proyecto.isFavorite === true)
      || String(a.proyecto.name).localeCompare(String(b.proyecto.name), undefined, { sensitivity: 'base' }));
  return { favoritos, espacios };
}

/** Los espacios del lateral agrupados en carpetas (ver agruparLateral). */
export function carpetasLateral(estado, espacios, usuario) {
  return agruparLateral(espacios, {
    carpetas: [...(estado.xFolders?.values() ?? [])],
    ubicaciones: [...(estado.xProjectFolders?.values() ?? [])],
    administra: administraCarpetas(usuario),
  });
}

/**
 * Monta el marco en `raiz`. opciones: {store, usuario, csrf, version, alCambiarIdioma}.
 * Devuelve {contenido, marcarRuta(ruta), fijarCarga(estado, reintentar), fijarNoLeidas(n), alAbrirCampana(fn), alCrear(tipo, fn), destruir()}.
 */
export function montarShell(raiz, { store, usuario, csrf, version, alCambiarIdioma }) {
  const base = `/assets/v/${encodeURIComponent(version ?? '')}`;
  const angosto = globalThis.matchMedia?.(ANGOSTO);
  const creadores = new Map();
  const limpiar = [];
  let rutaActual = null;
  let carga = { estado: 'cargando', reintentar: null };
  let firma = '';
  const administra = administraCarpetas(usuario);
  let pliegues = leerPliegues(); // {'c:<carpeta>' | 'p:<proyecto>': plegado}: lo que eligió el usuario en este navegador

  // ---------- barra ----------
  const botonLateral = h('button', {
    type: 'button', class: 'barra__boton barra__plegar', 'aria-controls': 'lateral',
    onClick: () => alternarLateral(),
  }, icono('panel-left'));

  const marca = h('a', { class: 'barra__marca', href: '/', 'aria-label': t('shell.irInicio') },
    h('img', { class: 'barra__logo', src: `${base}/img/logo-192.png`, alt: '', width: 28, height: 28 }),
    h('span', { class: 'barra__nombre', 'aria-hidden': 'true' }, t('shell.marca')));

  const botonEspacios = h('button', {
    type: 'button', class: 'barra__boton barra__espacios', 'aria-haspopup': 'menu', 'aria-expanded': 'false',
    onClick: (e) => menuEspacios(e.currentTarget),
  }, h('span', {}, t('shell.espacios')), icono('chevron-down'));

  const campoBuscar = h('input', {
    type: 'search', name: 'q', class: 'barra__campo', maxLength: 128, placeholder: t('shell.buscarTexto'),
    autocomplete: 'off', enterKeyHint: 'search', 'aria-label': t('shell.buscarTexto'),
  });
  const formBuscar = h('form', {
    class: 'barra__buscar', role: 'search',
    onSubmit: (e) => {
      e.preventDefault();
      const q = campoBuscar.value.trim();
      if (q.length < 2) return;
      desplegable.cerrar();
      cerrarBusquedaAngosta();
      navegar(`/buscar?q=${encodeURIComponent(q)}`);
    },
  },
  h('span', { class: 'barra__lupa' }, icono('search')),
  campoBuscar,
  h('kbd', { class: 'barra__tecla', 'aria-hidden': 'true' }, '/'),
  h('button', {
    type: 'button', class: 'barra__boton barra__cerrar-busqueda', 'aria-label': t('shell.cerrarBusqueda'),
    onClick: () => cerrarBusquedaAngosta(),
  }, icono('x')));

  const botonBuscarAngosto = h('button', {
    type: 'button', class: 'barra__boton barra__abrir-busqueda', 'aria-label': t('shell.buscar'),
    onClick: () => enfocarBusqueda(),
  }, icono('search'));

  const botonCrear = h('button', {
    type: 'button', class: 'barra__boton barra__crear', 'aria-label': t('shell.crear'), title: t('shell.crear'),
    'aria-haspopup': 'menu', 'aria-expanded': 'false',
    onClick: (e) => abrirMenu(e.currentTarget, [
      { texto: t('shell.crearTablero'), icono: 'kanban', accion: () => creadores.get('tablero')?.(), deshabilitado: !creadores.has('tablero') },
      { texto: t('shell.crearEspacio'), icono: 'folder', accion: () => creadores.get('espacio')?.(), deshabilitado: !creadores.has('espacio') },
      administra ? { texto: t('carpetas.crear'), icono: 'folder', accion: () => crearCarpeta() } : null,
    ], { etiqueta: t('shell.crear') }),
  }, icono('plus'));

  // Campana: insignia con la cantidad de no leídas ("9+" desde 10). Sin quien atienda el clic (alAbrirCampana), va a la página.
  const puntoCampana = h('span', { class: 'barra__punto', hidden: true });
  let alAbrirCampana = null;
  const botonCampana = h('button', {
    type: 'button', class: 'barra__boton barra__campana', 'aria-label': t('shell.notificaciones'),
    title: t('shell.notificaciones'), 'aria-haspopup': 'dialog', 'aria-expanded': 'false',
    onClick: (e) => (alAbrirCampana ? alAbrirCampana(e.currentTarget) : navegar('/notificaciones')),
  }, icono('bell'), puntoCampana);

  const botonCuenta = h('button', {
    type: 'button', class: 'barra__boton barra__cuenta', 'aria-haspopup': 'menu', 'aria-expanded': 'false',
    'aria-label': t('shell.cuenta', { nombre: usuario.name ?? usuario.username ?? '' }),
    onClick: (e) => menuCuenta(e.currentTarget),
  }, avatar(usuario, { tamano: 'mediano' }));

  const barra = h('header', { class: 'barra' },
    h('div', { class: 'barra__inicio' }, botonLateral, marca, botonEspacios),
    formBuscar,
    h('div', { class: 'barra__fin' }, botonBuscarAngosto, botonCrear, botonCampana, botonCuenta));

  // ---------- lateral ----------
  const cuerpoLateral = h('div', { class: 'lateral__cuerpo' });
  const lateral = h('nav', { id: 'lateral', class: 'lateral', 'aria-label': t('shell.lateral') }, cuerpoLateral);
  const velo = h('div', { class: 'velo', hidden: true, onClick: () => cerrarCajon() });

  const contenido = h('main', { id: 'contenido', class: 'contenido', tabIndex: -1 });
  const saltar = h('a', { class: 'saltar', href: '#contenido', onClick: (e) => { e.preventDefault(); contenido.focus(); } },
    t('shell.saltar'));

  const marco = h('div', { class: 'shell' }, saltar, barra, lateral, velo, contenido);
  vaciar(raiz).append(marco);

  // ---------- plegar / cajón ----------
  let plegado = leerPlegado();
  let cajonAbierto = false;
  const esAngosto = () => !!angosto?.matches;

  function pintarEstadoLateral() {
    const angostoAhora = esAngosto();
    marco.classList.toggle('shell--plegado', !angostoAhora && plegado);
    marco.classList.toggle('shell--cajon', angostoAhora && cajonAbierto);
    velo.hidden = !(angostoAhora && cajonAbierto);
    const visible = angostoAhora ? cajonAbierto : !plegado;
    botonLateral.setAttribute('aria-expanded', String(visible));
    const texto = visible ? t('shell.ocultarLateral') : t('shell.mostrarLateral');
    botonLateral.setAttribute('aria-label', texto);
    botonLateral.title = `${texto} ([)`;
    // Cerrado como cajón, el panel no debe recibir foco ni leerse; abierto, lo inerte es todo lo demás.
    const cajon = angostoAhora && cajonAbierto;
    lateral.inert = angostoAhora && !cajonAbierto;
    barra.inert = cajon;
    contenido.inert = cajon;
    saltar.inert = cajon;
  }

  function alternarLateral() {
    if (esAngosto()) {
      if (cajonAbierto) cerrarCajon(); else abrirCajon();
      return;
    }
    plegado = !plegado;
    guardarPlegado(plegado);
    pintarEstadoLateral();
  }

  function alTeclaCajon(e) {
    if (e.key === 'Escape') { e.preventDefault(); cerrarCajon(); }
  }

  function abrirCajon() {
    cajonAbierto = true;
    pintarEstadoLateral();
    lateral.addEventListener('keydown', alTeclaCajon);
    (lateral.querySelector('[aria-current=page]') ?? lateral.querySelector('a, button'))?.focus();
  }

  function cerrarCajon({ devolverFoco = true } = {}) {
    if (!cajonAbierto) return;
    cajonAbierto = false;
    lateral.removeEventListener('keydown', alTeclaCajon);
    pintarEstadoLateral();
    if (devolverFoco) botonLateral.focus();
  }

  const alCambiarAncho = () => { cajonAbierto = false; pintarEstadoLateral(); };
  angosto?.addEventListener('change', alCambiarAncho);
  limpiar.push(() => angosto?.removeEventListener('change', alCambiarAncho));
  pintarEstadoLateral();

  // ---------- búsqueda ----------
  function enfocarBusqueda() {
    if (esAngosto()) barra.classList.add('barra--buscando');
    campoBuscar.focus();
    campoBuscar.select();
  }
  function cerrarBusquedaAngosta() {
    if (!barra.classList.contains('barra--buscando')) return;
    barra.classList.remove('barra--buscando');
    botonBuscarAngosto.focus();
  }
  // Antes del Esc de abajo: el primer Esc cierra el desplegable y recién el siguiente limpia el campo.
  const desplegable = montarDesplegable({ campo: campoBuscar, ancla: formBuscar, store, alNavegar: cerrarBusquedaAngosta });
  limpiar.push(() => desplegable.destruir());
  campoBuscar.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      e.preventDefault();
      if (campoBuscar.value) campoBuscar.value = '';
      else if (barra.classList.contains('barra--buscando')) cerrarBusquedaAngosta();
      else campoBuscar.blur();
    }
  });

  // ---------- menús ----------
  function menuEspacios(ancla) {
    const { espacios } = datosLateral(store.estado, usuario);
    const { carpetas, sueltos } = carpetasLateral(store.estado, espacios, usuario);
    const item = ({ proyecto }) => ({ texto: proyecto.name, icono: 'folder', accion: () => navegar(`/projects/${enc(proyecto.id)}`) });
    abrirMenu(ancla, espacios.length
      ? [...carpetas.filter((g) => g.espacios.length).map((g) => ({ tipo: 'grupo', texto: g.carpeta.name, items: g.espacios.map(item) })),
        ...sueltos.map(item)]
      : [{ texto: t('shell.sinEspacios'), deshabilitado: true }],
    { etiqueta: t('shell.espacios') });
  }

  // ---------- carpetas ----------
  /** Todas las carpetas del store en el orden del lateral. */
  const carpetasOrdenadas = () => agruparLateral([], {
    carpetas: [...(store.estado.xFolders?.values() ?? [])], administra: true,
  }).carpetas.map((g) => g.carpeta);
  const fallo = (e) => { console.error(e); avisar(t('error.generico'), { tipo: 'error' }); };

  /** Pide un nombre de carpeta en una modal; resuelve el texto (sin espacios de más) o null si cancela. */
  function pedirNombreCarpeta({ titulo, valor = '', aceptar }) {
    return new Promise((resolver) => {
      let resultado = null;
      let modal = null;
      const campo = h('input', { type: 'text', id: 'carpeta-nombre', required: true, maxLength: 128, autocomplete: 'off', value: valor });
      const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });
      const form = h('form', {
        class: 'formulario', noValidate: true,
        onSubmit: (e) => {
          e.preventDefault();
          const v = campo.value.trim();
          if (!v) {
            error.textContent = t('carpetas.faltaNombre');
            error.hidden = false;
            campo.focus();
            return;
          }
          resultado = v;
          modal.cerrar();
        },
      },
      h('div', { class: 'campo' }, h('label', { htmlFor: 'carpeta-nombre' }, t('carpetas.nombre')), campo),
      error,
      h('div', { class: 'modal__acciones' },
        h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
        h('button', { type: 'submit', class: 'boton boton--primario' }, aceptar)));
      campo.addEventListener('input', () => { error.hidden = true; });
      modal = abrirModal({ titulo, contenido: form, enfocar: campo, alCerrar: () => resolver(resultado) });
      campo.select();
    });
  }

  /** Crea una carpeta (al final). Devuelve la carpeta o null. */
  async function crearCarpeta() {
    const nombre = await pedirNombreCarpeta({ titulo: t('carpetas.nuevaTitulo'), aceptar: t('carpetas.crearBoton') });
    if (!nombre) return null;
    try {
      const r = await pedir('POST', '/api/x/folders', { name: nombre });
      store.upsert('xFolders', r.item);
      return r.item;
    } catch (e) {
      fallo(e);
      return null;
    }
  }

  async function guardarCarpeta(id, cambios) {
    try {
      const r = await pedir('PATCH', `/api/x/folders/${enc(id)}`, cambios);
      store.upsert('xFolders', r.item);
    } catch (e) {
      fallo(e);
    }
  }

  /** Guarda las posiciones de cambiosAlMover (una, o varias si hubo que renumerar por empates). */
  async function moverCarpeta(cambios) {
    for (const { id, position } of cambios) await guardarCarpeta(id, { position });
  }

  async function renombrarCarpeta(carpeta) {
    const nombre = await pedirNombreCarpeta({ titulo: t('carpetas.renombrarTitulo'), valor: carpeta.name, aceptar: t('carpetas.guardar') });
    if (nombre && nombre !== carpeta.name) await guardarCarpeta(carpeta.id, { name: nombre });
  }

  async function borrarCarpeta(carpeta) {
    const si = await confirmar(t('carpetas.borrarTexto', { nombre: carpeta.name }),
      { peligro: true, titulo: t('carpetas.borrarTitulo'), aceptar: t('carpetas.borrar') });
    if (!si) return;
    try {
      await pedir('DELETE', `/api/x/folders/${enc(carpeta.id)}`);
      store.lote(() => {
        for (const u of [...(store.estado.xProjectFolders?.values() ?? [])]) {
          if (String(u.folderId) === String(carpeta.id)) store.quitar('xProjectFolders', u.id);
        }
        store.quitar('xFolders', carpeta.id);
      });
      avisar(t('carpetas.borrada', { nombre: carpeta.name }));
    } catch (e) {
      fallo(e);
    }
  }

  /** Mete el proyecto en `carpeta` (o lo deja suelto con null). */
  async function moverProyecto(proyecto, carpeta) {
    try {
      await pedir('PUT', `/api/x/projects/${enc(proyecto.id)}/folder`, { folderId: carpeta?.id ?? null });
      if (carpeta) store.upsert('xProjectFolders', { id: proyecto.id, projectId: proyecto.id, folderId: carpeta.id });
      else store.quitar('xProjectFolders', proyecto.id);
      avisar(carpeta ? t('carpetas.movido', { nombre: proyecto.name, carpeta: carpeta.name })
        : t('carpetas.quitado', { nombre: proyecto.name }));
    } catch (e) {
      fallo(e);
    }
  }

  function menuCarpeta(ancla, carpeta) {
    const lista = carpetasOrdenadas();
    const arriba = cambiosAlMover(lista, carpeta.id, -1);
    const abajo = cambiosAlMover(lista, carpeta.id, 1);
    abrirMenu(ancla, [
      { texto: t('carpetas.renombrar'), icono: 'pencil', accion: () => renombrarCarpeta(carpeta) },
      { texto: t('carpetas.subir'), icono: 'arrow-up', deshabilitado: !arriba.length, accion: () => moverCarpeta(arriba) },
      { texto: t('carpetas.bajar'), icono: 'arrow-down', deshabilitado: !abajo.length, accion: () => moverCarpeta(abajo) },
      { tipo: 'separador' },
      { texto: t('carpetas.borrar'), icono: 'trash-2', peligro: true, accion: () => borrarCarpeta(carpeta) },
    ], { etiqueta: t('carpetas.acciones', { nombre: carpeta.name }) });
  }

  function menuEspacio(ancla, proyecto, actual) {
    abrirMenu(ancla, [
      { texto: t('carpetas.mover'), icono: 'folder', accion: () => elegirCarpeta(ancla, proyecto, actual) },
      actual ? { texto: t('carpetas.quitar'), icono: 'x', accion: () => moverProyecto(proyecto, null) } : null,
    ], { etiqueta: t('carpetas.accionesEspacio', { nombre: proyecto.name }) });
  }

  /** Segundo paso de "Mover a carpeta…": las carpetas como opciones (y crear una, si las administra). */
  function elegirCarpeta(ancla, proyecto, actual) {
    const lista = carpetasOrdenadas();
    abrirMenu(ancla, [
      ...(lista.length
        ? lista.map((c) => ({
          tipo: 'radio', texto: c.name, marcado: String(c.id) === String(actual),
          accion: () => { if (String(c.id) !== String(actual)) moverProyecto(proyecto, c); },
        }))
        : [{ texto: t('carpetas.sinCarpetas'), deshabilitado: true }]),
      administra ? { tipo: 'separador' } : null,
      administra ? {
        texto: t('carpetas.nueva'), icono: 'plus',
        accion: async () => { const c = await crearCarpeta(); if (c) await moverProyecto(proyecto, c); },
      } : null,
    ], { etiqueta: t('carpetas.moverTitulo', { nombre: proyecto.name }) });
  }

  /** Pliega o despliega un bloque y lo recuerda en este navegador. */
  function alternarPliegue(clave, plegadoAhora) {
    pliegues = podarPliegues({ ...pliegues, [clave]: !plegadoAhora }, store.estado.xFolders?.keys() ?? [],
      store.estado.projects?.keys() ?? []);
    guardarPliegues(pliegues);
    pintarLateral(true);
  }

  function menuCuenta(ancla) {
    const tema = temaElegido();
    const elegir = (v) => elegirTema(v).catch(() => avisar(t('tema.errorGuardar'), { tipo: 'error' }));
    // Quién está conectado, arriba del menú (texto, no ítem).
    const persona = h('div', { class: 'menu__persona' },
      avatar(usuario, { tamano: 'mediano' }),
      h('div', { class: 'menu__persona-datos' },
        h('strong', {}, usuario.name ?? usuario.username ?? ''),
        usuario.email ? h('span', {}, usuario.email) : null));
    abrirMenu(ancla, [
      { texto: t('menu.perfil'), icono: 'user', accion: () => navegar('/perfil') },
      usuario.role === 'admin' ? { texto: t('menu.admin'), icono: 'shield', accion: () => navegar('/admin') } : null,
      { tipo: 'separador' },
      { tipo: 'grupo', texto: t('menu.tema'), items: ['claro', 'oscuro', 'sistema'].map((v) => ({
        tipo: 'radio', texto: t(`tema.${v}`), marcado: tema === v, accion: () => elegir(v),
      })) },
      { tipo: 'grupo', texto: t('menu.idioma'), items: ['es', 'en'].map((v) => ({
        tipo: 'radio', texto: t(`idioma.${v}`), marcado: idioma() === v, accion: () => cambiarIdioma(v),
      })) },
      { tipo: 'separador' },
      { texto: t('menu.atajos'), icono: 'hash', atajo: '?', accion: () => mostrarAtajos() },
      { tipo: 'separador' },
      { tipo: 'formulario', texto: t('menu.salir'), icono: 'log-out', action: '/logout', campos: { csrf } },
    ], { etiqueta: t('shell.cuenta', { nombre: usuario.name ?? '' }), cabecera: persona });
  }

  async function cambiarIdioma(nuevo) {
    if (nuevo === idioma()) return;
    try {
      const r = await pedir('PATCH', `/api/users/${encodeURIComponent(usuario.id)}`, { language: IDIOMAS_API[nuevo] });
      if (r?.item) store.upsert('users', r.item);
      usuario.language = IDIOMAS_API[nuevo];
      iniciarIdioma(nuevo);
      document.documentElement.lang = nuevo;
      alCambiarIdioma?.();
    } catch {
      avisar(t('idioma.errorGuardar'), { tipo: 'error' });
    }
  }

  /** Tecla para mostrar: ' ' → "Espacio"; una secuencia ("g i") son dos <kbd> con "y" en el medio. */
  function teclas(tecla) {
    if (tecla === ' ') return [h('kbd', {}, t('atajos.espacio'))];
    const partes = tecla.length > 2 && tecla.includes(' ') ? tecla.split(' ') : [tecla];
    return partes.flatMap((p, i) => (i ? [` ${t('atajos.luego')} `, h('kbd', {}, p)] : [h('kbd', {}, p)]));
  }

  function mostrarAtajos() {
    const lista = listaDeAtajos();
    abrirModal({
      titulo: t('atajos.titulo'),
      ancho: 'chico',
      contenido: [
        lista.length
          ? h('dl', { class: 'atajos' }, lista.map(({ tecla, descripcion }) => h('div', { class: 'atajos__fila' },
            h('dt', {}, ...teclas(tecla)), h('dd', {}, descripcion))))
          : h('p', {}, t('atajos.vacio')),
        h('p', { class: 'atajos__nota' }, t('atajos.nota')),
      ],
    });
  }

  // ---------- pintar el lateral ----------
  /** Fila del lateral: con `icono` (atajos fijos) o con la muestra de color del tablero. */
  function enlace({ href, texto, icono: ic = null, muestra = null, activo = false }) {
    let marcaFila;
    if (ic) {
      marcaFila = h('span', { class: 'lateral__icono' }, icono(ic));
    } else {
      marcaFila = h('span', { class: 'lateral__muestra', 'aria-hidden': 'true' });
      if (muestra) marcaFila.style.setProperty('--muestra', muestra);
    }
    return h('li', {}, h('a', { class: 'lateral__enlace', href, 'aria-current': activo ? 'page' : null },
      marcaFila, h('span', { class: 'lateral__texto' }, texto)));
  }

  function esActivo(nombre, id = null) {
    if (!rutaActual || rutaActual.nombre !== nombre) return false;
    return id === null || rutaActual.params.id === id;
  }

  /** Id del tablero de la tarjeta abierta (para marcarlo en el lateral). */
  function tableroAbierto(estado) {
    if (rutaActual?.nombre === 'tablero') return rutaActual.params.id;
    if (rutaActual?.nombre === 'tarjeta') return estado.cards?.get(rutaActual.params.id)?.boardId ?? null;
    return null;
  }

  // Memo: el lateral sólo depende de estos tipos del store (los ítems se reemplazan, nunca se mutan: basta comparar
  // por identidad), de la tarjeta abierta, de la ruta, de la carga y del idioma.
  const TIPOS_LATERAL = ['projects', 'projectManagers', 'boards', 'boardMemberships', 'stars', 'xBoards', 'xFolders', 'xProjectFolders'];
  let porciones = null;

  function porcionesActuales(estado) {
    const tarjeta = rutaActual?.nombre === 'tarjeta' ? estado.cards?.get(rutaActual.params.id) ?? null : null;
    return [...TIPOS_LATERAL.map((tipo) => [...(estado[tipo]?.values() ?? [])]), [carga, rutaActual, idioma(), tarjeta]];
  }

  const mismasPorciones = (a, b) => !!a && a.length === b.length
    && a.every((xs, i) => xs.length === b[i].length && xs.every((x, j) => x === b[i][j]));

  function pintarLateral(forzar = false) {
    if (modArrastre?.hayArrastre()) return; // rearmar destruiría Sortables y cortaría el arrastre: se pinta al soltar
    const estado = store.estado;
    const actuales = porcionesActuales(estado);
    if (!forzar && mismasPorciones(porciones, actuales)) return;
    porciones = actuales;
    const { favoritos, espacios } = datosLateral(estado, usuario);
    const { carpetas: grupos, sueltos } = carpetasLateral(estado, espacios, usuario);
    const managers = [...(estado.projectManagers?.values() ?? [])];
    const ubicacion = (pid) => estado.xProjectFolders?.get(String(pid))?.folderId ?? null;
    const hayCarpetas = (estado.xFolders?.size ?? 0) > 0;
    const abierto = tableroAbierto(estado);
    const firmaEspacio = (e) => [e.proyecto.id, e.proyecto.name, e.proyecto.createdAt, ubicacion(e.proyecto.id),
      puedeMoverProyecto(e.proyecto, managers, usuario), e.tableros.map((b) => [b.id, b.name, muestraDe(estado, b)])];
    const nueva = JSON.stringify([carga.estado, rutaActual?.nombre, rutaActual?.params, abierto,
      favoritos.map((b) => [b.id, b.name, muestraDe(estado, b)]),
      grupos.map((g) => [g.carpeta.id, g.carpeta.name, g.carpeta.position, g.espacios.map(firmaEspacio)]),
      sueltos.map(firmaEspacio), hayCarpetas, pliegues, idioma()]);
    if (!forzar && nueva === firma) return;
    firma = nueva;

    // Conservar el foco al rearmar: los botones de plegar y de "…" por su data-foco; los enlaces por href y, si el
    // href se repite (favorito y su espacio), por su orden.
    let enfocado = null;
    const focoBoton = lateral.contains(document.activeElement) ? document.activeElement.getAttribute('data-foco') : null;
    if (lateral.contains(document.activeElement) && document.activeElement.hasAttribute('href')) {
      const href = document.activeElement.getAttribute('href');
      const iguales = [...cuerpoLateral.querySelectorAll('[href]')].filter((el) => el.getAttribute('href') === href);
      enfocado = { href, indice: Math.max(0, iguales.indexOf(document.activeElement)) };
    }

    // Un solo aria-current: el tablero abierto se marca en su espacio, no en Favoritos.
    const filaTablero = (b, { enFavoritos = false } = {}) => enlace({
      href: `/boards/${encodeURIComponent(b.id)}`, texto: b.name, muestra: muestraDe(estado, b),
      activo: !enFavoritos && abierto === b.id,
    });

    const ordenables = []; // [ul, projectId] de los espacios que administra: sus tableros se arrastran (Task 7)
    const secciones = [
      h('ul', { class: 'lateral__lista', role: 'list' },
        enlace({ href: '/', texto: t('pantalla.inicio'), icono: 'house', activo: esActivo('inicio') }),
        enlace({ href: '/mis-tarjetas', texto: t('pantalla.misTarjetas'), icono: 'list-checks', activo: esActivo('misTarjetas') })),
    ];

    if (carga.estado === 'cargando') {
      secciones.push(h('p', { class: 'lateral__nota' }, t('app.cargando')));
    } else if (carga.estado === 'error') {
      secciones.push(h('div', { class: 'lateral__nota lateral__nota--error', role: 'alert' },
        h('p', {}, t('shell.errorCarga')),
        h('button', { type: 'button', class: 'boton boton--chico', onClick: () => carga.reintentar?.() }, t('accion.reintentar'))));
    } else {
      if (favoritos.length) {
        secciones.push(h('section', { class: 'lateral__seccion', 'aria-labelledby': 'lateral-favoritos' },
          h('h2', { class: 'lateral__titulo', id: 'lateral-favoritos' }, icono('star'), t('shell.favoritos')),
          h('ul', { class: 'lateral__lista', role: 'list' }, favoritos.map((b) => filaTablero(b, { enFavoritos: true })))));
      }
      if (!espacios.length && !grupos.length) secciones.push(h('p', { class: 'lateral__nota' }, t('shell.sinEspacios')));
      let n = 0;
      /** Botón de la flechita: aria-expanded y aria-controls al cuerpo que pliega. */
      const botonPlegar = (clave, plegado, nombre, idCuerpo) => h('button', {
        type: 'button', class: 'lateral__plegar', 'aria-expanded': String(!plegado), 'aria-controls': idCuerpo,
        'aria-label': t(plegado ? 'carpetas.desplegar' : 'carpetas.plegar', { nombre }), 'data-foco': `plegar:${clave}`,
        onClick: () => alternarPliegue(clave, plegado),
      }, icono('chevron-right'));
      const botonMas = (etiqueta, foco, abrir) => h('button', {
        type: 'button', class: 'lateral__mas', 'aria-haspopup': 'menu', 'aria-expanded': 'false', 'aria-label': etiqueta,
        title: etiqueta, 'data-foco': foco, onClick: (e) => abrir(e.currentTarget),
      }, icono('ellipsis'));

      /** Un espacio: título (con flechita si está en una carpeta, y "…" si lo puede mover) y sus tableros. */
      const bloqueEspacio = ({ proyecto, tableros, esManager }, { indice = null } = {}) => {
        const i = n++;
        const idTitulo = `lateral-espacio-${i}`;
        const ul = tableros.length ? h('ul', { class: 'lateral__lista', role: 'list' }, tableros.map((b) => filaTablero(b))) : null;
        if (ul && esManager) ordenables.push([ul, proyecto.id]);
        const cuerpo = ul ?? h('p', { class: 'lateral__nota' }, t('shell.sinTableros'));
        let flecha = null;
        if (indice !== null) {
          const clave = `p:${proyecto.id}`;
          const plegado = estaPlegado(pliegues, clave, plegadoPorDefecto('proyecto', indice), {
            contieneAbierto: tableros.some((b) => b.id === abierto) || esActivo('espacio', proyecto.id),
          });
          cuerpo.id = `lateral-espacio-cuerpo-${i}`;
          cuerpo.hidden = plegado;
          flecha = botonPlegar(clave, plegado, proyecto.name, cuerpo.id);
        }
        const actual = ubicacion(proyecto.id);
        const mas = puedeMoverProyecto(proyecto, managers, usuario) && (hayCarpetas || administra)
          ? botonMas(t('carpetas.accionesEspacio', { nombre: proyecto.name }), `mas:p:${proyecto.id}`,
            (ancla) => menuEspacio(ancla, proyecto, actual))
          : null;
        return h('section', { class: ['lateral__seccion', indice !== null && 'lateral__seccion--en-carpeta'], 'aria-labelledby': idTitulo },
          h('div', { class: 'lateral__cabecera' },
            flecha,
            h('h2', { class: 'lateral__titulo', id: idTitulo },
              h('a', {
                class: 'lateral__espacio', href: `/projects/${enc(proyecto.id)}`,
                'aria-current': esActivo('espacio', proyecto.id) ? 'page' : null,
              }, proyecto.name)),
            mas),
          cuerpo);
      };

      grupos.forEach(({ carpeta, espacios: deCarpeta }, i) => {
        const clave = `c:${carpeta.id}`;
        const idTitulo = `lateral-carpeta-${i}`;
        const idCuerpo = `lateral-carpeta-cuerpo-${i}`;
        const plegado = estaPlegado(pliegues, clave, plegadoPorDefecto('carpeta'), {
          contieneAbierto: deCarpeta.some((e) => e.tableros.some((b) => b.id === abierto) || esActivo('espacio', e.proyecto.id)),
        });
        secciones.push(h('section', { class: 'lateral__carpeta', 'aria-labelledby': idTitulo },
          h('div', { class: 'lateral__cabecera lateral__cabecera--carpeta' },
            botonPlegar(clave, plegado, carpeta.name, idCuerpo),
            h('h2', { class: 'lateral__carpeta-nombre', id: idTitulo },
              icono('folder'), h('span', { class: 'lateral__texto' }, carpeta.name)),
            administra ? botonMas(t('carpetas.acciones', { nombre: carpeta.name }), `mas:${clave}`, (ancla) => menuCarpeta(ancla, carpeta)) : null),
          h('div', { class: 'lateral__carpeta-cuerpo', id: idCuerpo, hidden: plegado },
            deCarpeta.length
              ? deCarpeta.map((e, j) => bloqueEspacio(e, { indice: j }))
              : h('p', { class: 'lateral__nota' }, t('carpetas.vacia')))));
      });
      for (const e of sueltos) secciones.push(bloqueEspacio(e));
    }
    vaciar(cuerpoLateral).append(...secciones);
    ordenarLateral(ordenables);
    if (focoBoton) {
      [...cuerpoLateral.querySelectorAll('[data-foco]')].find((el) => el.getAttribute('data-foco') === focoBoton)?.focus();
    } else if (enfocado) {
      const iguales = [...cuerpoLateral.querySelectorAll('[href]')].filter((el) => el.getAttribute('href') === enfocado.href);
      (iguales[enfocado.indice] ?? iguales[0])?.focus();
    }
  }

  // Arrastre de tableros (Task 7): Sortable se carga recién cuando hay un espacio que el usuario administra.
  let quitarOrden = null;
  let pedidoOrden = 0;
  let modArrastre = null;
  function ordenarLateral(pares) {
    quitarOrden?.();
    quitarOrden = null;
    const n = ++pedidoOrden;
    if (!pares.length) return;
    import('./tablero/arrastre.js').then((m) => {
      if (!modArrastre) {
        modArrastre = m;
        limpiar.push(m.alTerminarArrastre(() => pintarLateral(true)));
      }
      if (n === pedidoOrden) quitarOrden = m.ordenarTableros(store, pares);
    }).catch((e) => console.error(e));
  }
  limpiar.push(() => { pedidoOrden++; quitarOrden?.(); });

  limpiar.push(store.suscribir(() => pintarLateral()));
  pintarLateral(true);

  // ---------- atajos ----------
  limpiar.push(registrarAtajo('/', () => enfocarBusqueda(), { descripcion: t('atajos.buscar') }));
  limpiar.push(registrarAtajo('[', () => alternarLateral(), { descripcion: t('atajos.plegar') }));
  limpiar.push(registrarAtajo('?', () => mostrarAtajos(), { descripcion: t('atajos.ayuda') }));
  limpiar.push(registrarAtajo('t', () => alternarTema().catch(() => avisar(t('tema.errorGuardar'), { tipo: 'error' })),
    { descripcion: t('atajos.tema') }));
  limpiar.push(registrarAtajo('g i', () => navegar('/'), { descripcion: t('atajos.inicio') }));

  return {
    contenido,
    /** La ruta cambió: marca el activo y cierra el cajón. */
    marcarRuta(ruta) {
      rutaActual = ruta;
      desplegable.cerrar();
      cerrarCajon({ devolverFoco: false });
      if (ruta.nombre !== 'buscar') campoBuscar.value = '';
      else campoBuscar.value = ruta.query.q ?? '';
      pintarLateral();
    },
    /** 'cargando' | 'listo' | 'error' de la carga de espacios; `reintentar` para el botón del error. */
    fijarCarga(estado, reintentar = null) {
      carga = { estado, reintentar };
      pintarLateral();
    },
    /** Insignia de la campana con la cantidad de no leídas (nada si es 0). */
    fijarNoLeidas(n) {
      puntoCampana.hidden = !(n > 0);
      puntoCampana.textContent = contadorCampana(n);
      const texto = n > 0 ? plural('shell.notificacionesSinLeer', n) : t('shell.notificaciones');
      botonCampana.setAttribute('aria-label', texto);
      botonCampana.title = texto;
    },
    /** Qué hace el clic en la campana: `fn(botón)` (abre el panel). Devuelve cómo quitarlo. */
    alAbrirCampana(fn) {
      alAbrirCampana = fn;
      return () => { if (alAbrirCampana === fn) alAbrirCampana = null; };
    },
    /** Qué hace cada opción del botón crear (+): 'tablero' | 'espacio'. Devuelve cómo quitarlo. */
    alCrear(tipo, fn) {
      creadores.set(tipo, fn);
      return () => { if (creadores.get(tipo) === fn) creadores.delete(tipo); };
    },
    destruir() {
      for (const fn of limpiar.splice(0)) fn();
      marco.remove();
    },
  };
}
