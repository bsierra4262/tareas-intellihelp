// Marco de la app: barra superior y panel lateral de espacios. El contenido de cada pantalla va en `contenido`.
// Barra: plegar panel, marca, Espacios, buscador (`/`, con desplegable: buscar_barra.js), crear (+), campana (Task 17: contador y panel, pantallas/notificaciones.js), avatar con su menú.
// Lateral: Inicio y Mis tarjetas, Favoritos (estrellas) y cada espacio con sus tableros; `[` lo pliega
// (en pantallas angostas es un cajón que se abre encima). El tablero abierto lleva aria-current="page".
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
import { avatar } from '../componentes/avatar.js';
import { montarDesplegable } from './buscar_barra.js';
import { contadorCampana } from './notificaciones.js';

const ANGOSTO = '(max-width: 800px)';
const CLAVE_PLEGADO = 'tareas.lateralPlegado';
const IDIOMAS_API = { es: 'es-ES', en: 'en-US' };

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
    abrirMenu(ancla, espacios.length
      ? espacios.map(({ proyecto }) => ({ texto: proyecto.name, icono: 'folder', accion: () => navegar(`/projects/${encodeURIComponent(proyecto.id)}`) }))
      : [{ texto: t('shell.sinEspacios'), deshabilitado: true }],
    { etiqueta: t('shell.espacios') });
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
  const TIPOS_LATERAL = ['projects', 'projectManagers', 'boards', 'boardMemberships', 'stars', 'xBoards'];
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
    const abierto = tableroAbierto(estado);
    const nueva = JSON.stringify([carga.estado, rutaActual?.nombre, rutaActual?.params, abierto,
      favoritos.map((b) => [b.id, b.name, muestraDe(estado, b)]),
      espacios.map((e) => [e.proyecto.id, e.proyecto.name, e.tableros.map((b) => [b.id, b.name, muestraDe(estado, b)])]),
      idioma()]);
    if (!forzar && nueva === firma) return;
    firma = nueva;

    // Conservar el foco al rearmar: por href y, si el href se repite (favorito y su espacio), por su orden.
    let enfocado = null;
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
      if (!espacios.length) secciones.push(h('p', { class: 'lateral__nota' }, t('shell.sinEspacios')));
      espacios.forEach(({ proyecto, tableros, esManager }, i) => {
        const idTitulo = `lateral-espacio-${i}`;
        const ul = tableros.length ? h('ul', { class: 'lateral__lista', role: 'list' }, tableros.map((b) => filaTablero(b))) : null;
        if (ul && esManager) ordenables.push([ul, proyecto.id]);
        secciones.push(h('section', { class: 'lateral__seccion', 'aria-labelledby': idTitulo },
          h('h2', { class: 'lateral__titulo', id: idTitulo },
            h('a', {
              class: 'lateral__espacio', href: `/projects/${encodeURIComponent(proyecto.id)}`,
              'aria-current': esActivo('espacio', proyecto.id) ? 'page' : null,
            }, proyecto.name)),
          ul ?? h('p', { class: 'lateral__nota' }, t('shell.sinTableros'))));
      });
    }
    vaciar(cuerpoLateral).append(...secciones);
    ordenarLateral(ordenables);
    if (enfocado) {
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
