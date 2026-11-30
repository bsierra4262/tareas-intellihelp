// Inicio: Favoritos (estrellas), Recientes y cada espacio de trabajo con su grilla de tableros.
// También exporta lo que comparten Inicio y Espacio: el mosaico de tablero (180×96 con el fondo y el nombre)
// y poner/quitar la estrella.
import { avisarFallaDeCarga } from '../pwa/registro.js';
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t, plural } from '../nucleo/i18n.js';
import { pedir } from '../nucleo/api.js';
import { avisar } from '../nucleo/avisos.js';
import { porPosicion } from '../nucleo/selectores.js';
import { POS_GAP } from '../nucleo/posiciones.js';
import { recientes as idsRecientes } from '../nucleo/recientes.js';
import { datosLateral } from './shell.js';
import { estiloFondo, aplicarFondo } from './tablero/fondos.js';
import { ordenarTableros, hayArrastre, alTerminarArrastre } from './tablero/arrastre.js';

/**
 * Datos de Inicio (puro). Sólo tableros que el usuario ve (permisos.js), por `position`; espacios favoritos de
 * Planka primero y después por nombre (los mismos que el lateral). `recientes`: ids de tablero, el más nuevo
 * primero; se descartan los que ya no existen o no se ven.
 */
export function datosInicio(estado, userId, recientes = []) {
  const usuario = estado.users?.get(String(userId)) ?? { id: String(userId) };
  const { favoritos, espacios } = datosLateral(estado, usuario);
  const visibles = new Map(espacios.flatMap((e) => e.tableros).map((b) => [b.id, b]));
  return {
    estrellas: favoritos,
    recientes: recientes.map((id) => visibles.get(String(id))).filter(Boolean),
    espacios: espacios.map(({ proyecto, tableros, esManager }) => ({ proyecto, tableros, esManager })),
  };
}

const estrellasEnVuelo = new Set(); // un pedido por tablero a la vez: un doble clic no manda PUT y DELETE cruzados

/**
 * Pone o quita la estrella del tablero (optimista; si falla, vuelve atrás y avisa). Mientras hay un pedido en vuelo
 * para ese tablero, los clics siguientes no hacen nada. `deps` ({pedir, avisar}) se reemplaza en los tests.
 */
export async function alternarEstrella(store, board, deps = { pedir, avisar }) {
  const id = String(board.id);
  if (estrellasEnVuelo.has(id)) return;
  estrellasEnVuelo.add(id);
  const ruta = `/api/x/boards/${encodeURIComponent(id)}/star`;
  const actual = store.estado.stars?.get(id);
  try {
    if (actual) {
      store.quitar('stars', id);
      try {
        await deps.pedir('DELETE', ruta);
      } catch (e) {
        console.error(e);
        store.upsert('stars', actual);
        deps.avisar(t('inicio.errorEstrella'), { tipo: 'error' });
      }
      return;
    }
    const ultima = Math.max(0, ...[...(store.estado.stars?.values() ?? [])].map((s) => s.position ?? 0));
    store.upsert('stars', { id, boardId: id, position: ultima + POS_GAP });
    try {
      const r = await deps.pedir('PUT', ruta, {});
      if (r?.item) store.upsert('stars', { ...r.item, id: String(r.item.boardId) });
    } catch (e) {
      console.error(e);
      store.quitar('stars', id);
      deps.avisar(t('inicio.errorEstrella'), { tipo: 'error' });
    }
  } finally {
    estrellasEnVuelo.delete(id);
  }
}

/** Clave para saber si un mosaico cambió (nombre, fondo, estrella). */
export function firmaMosaico(estado, board) {
  const proyecto = estado.projects?.get(board.projectId);
  const fondo = estiloFondo(estado.xBoards?.get(board.id), proyecto, estado.backgroundImages, { miniatura: true });
  return [board.id, board.name, fondo.clase, fondo.variables['--tablero-fondo'], estado.stars?.has(board.id)];
}

/**
 * Mosaico de un tablero: enlace con el fondo y el nombre (Saira) y, aparte (no se anidan controles en un enlace),
 * el botón de estrella. `extra`: nodo opcional (p. ej. el menú del tablero en Espacio). `meta`: texto chico
 * debajo del nombre (p. ej. el espacio, en Favoritos y Recientes).
 */
export function mosaicoTablero(estado, store, board, { extra = null, meta = null } = {}) {
  const proyecto = estado.projects?.get(board.projectId);
  const estilo = estiloFondo(estado.xBoards?.get(board.id), proyecto, estado.backgroundImages, { miniatura: true });
  const conEstrella = estado.stars?.has(board.id);
  const enlace = h('a', { class: 'mosaico__enlace', href: `/boards/${encodeURIComponent(board.id)}` },
    h('span', { class: 'mosaico__pie' },
      h('span', { class: 'mosaico__nombre' }, board.name),
      meta ? h('span', { class: 'mosaico__meta' }, meta) : null));
  const estrella = h('button', {
    type: 'button', class: 'mosaico__estrella',
    'aria-pressed': String(!!conEstrella),
    'aria-label': t('inicio.favorito', { nombre: board.name }),
    title: conEstrella ? t('inicio.quitarFavorito') : t('inicio.marcarFavorito'),
    onClick: () => alternarEstrella(store, board),
  }, icono('star'));
  const caja = h('li', { class: 'mosaico', 'data-clave': board.id }, enlace, estrella, extra);
  aplicarFondo(caja, estilo);
  return caja;
}

/** Mosaico "Crear tablero" (sólo para quien administra el espacio). */
export function mosaicoCrear(alCrear) {
  return h('li', { class: 'mosaico mosaico--crear' },
    h('button', { type: 'button', class: 'mosaico__crear', onClick: alCrear },
      icono('plus'), h('span', {}, t('inicio.crearTablero'))));
}

/** Mosaicos grises mientras cargan los espacios. */
export function mosaicosCargando(n = 4) {
  return h('ul', { class: 'mosaicos', role: 'list', 'aria-hidden': 'true' },
    Array.from({ length: n }, () => h('li', { class: 'mosaico mosaico--cargando' })));
}

/** Rearma `contenedor` cuando cambia la firma, sin perder el foco (por data-clave + clase del control). */
export function pintarConFoco(contenedor, nodos) {
  const activo = document.activeElement;
  let pista = null;
  if (activo && contenedor.contains(activo)) {
    pista = { clave: activo.closest('[data-clave]')?.dataset.clave ?? null, clase: activo.className?.baseVal ?? activo.className, href: activo.getAttribute('href') };
  }
  vaciar(contenedor).append(...nodos);
  if (!pista) return;
  const candidatos = pista.href
    ? [...contenedor.querySelectorAll('[href]')].filter((el) => el.getAttribute('href') === pista.href)
    : [...contenedor.querySelectorAll('[data-clave]')].filter((el) => el.dataset.clave === pista.clave)
      .map((el) => [...el.querySelectorAll('button')].find((b) => b.className === pista.clase)).filter(Boolean);
  candidatos[0]?.focus();
}

export function montar(contenedor, ruta, { store, sesion, cargarBase, carga, alCambiarCarga }) {
  const usuario = sesion.usuario;
  const nombre = (usuario.name ?? '').split(' ')[0] || usuario.username || '';
  const cuerpo = h('div', { class: 'inicio__cuerpo' });
  contenedor.append(h('div', { class: 'pagina pagina--ancha inicio' },
    h('header', { class: 'inicio__cabecera' },
      h('h1', { class: 'pagina__titulo' }, t('shell.saludo', { nombre })),
      h('p', { class: 'pagina__texto' }, t('inicio.bajada'))),
    cuerpo));

  const crearTablero = (proyectoId) => import('./espacio.js')
    .then((m) => m.abrirCrearTablero({ store, sesion }, { proyectoId }))
    .catch(avisarFallaDeCarga);

  function grupo(id, titulo, iconoTitulo, nodos, { cabeceraExtra = null } = {}) {
    return h('section', { class: 'grupo', 'aria-labelledby': id },
      h('div', { class: 'grupo__cabecera' },
        h('h2', { class: 'grupo__titulo', id }, iconoTitulo ? icono(iconoTitulo) : null, titulo),
        cabeceraExtra),
      h('ul', { class: 'mosaicos', role: 'list' }, nodos));
  }

  function nombreEspacio(estado, board) {
    return estado.projects?.get(board.projectId)?.name ?? '';
  }

  let firma = '';

  function pintar() {
    if (hayArrastre()) return; // rearmar destruiría Sortables y cortaría el arrastre: se pinta al soltar
    const estado = store.estado;
    const estadoCarga = carga();
    const d = datosInicio(estado, usuario.id, idsRecientes());
    const nueva = JSON.stringify([estadoCarga, d.estrellas.map((b) => firmaMosaico(estado, b)),
      d.recientes.map((b) => firmaMosaico(estado, b)),
      d.espacios.map((e) => [e.proyecto.id, e.proyecto.name, e.proyecto.isHidden, e.esManager,
        e.tableros.map((b) => firmaMosaico(estado, b))])]);
    if (nueva === firma) return;
    firma = nueva;

    if (!d.espacios.length) {
      if (estadoCarga === 'cargando') {
        cuerpo.setAttribute('aria-busy', 'true');
        pintarConFoco(cuerpo, [h('section', { class: 'grupo' },
          h('div', { class: 'grupo__cabecera' }, h('p', { class: 'grupo__titulo grupo__titulo--cargando' }, t('app.cargando'))),
          mosaicosCargando())]);
        return;
      }
      cuerpo.removeAttribute('aria-busy');
      if (estadoCarga === 'error') {
        pintarConFoco(cuerpo, [h('div', { class: 'vacio', role: 'alert' },
          h('p', { class: 'vacio__titulo' }, t('shell.errorCarga')),
          h('button', { type: 'button', class: 'boton', onClick: () => cargarBase() }, t('accion.reintentar')))]);
        return;
      }
      const puedeCrear = ['admin', 'projectOwner'].includes(usuario.role);
      pintarConFoco(cuerpo, [h('div', { class: 'vacio' },
        h('span', { class: 'vacio__icono' }, icono('layout-grid')),
        h('p', { class: 'vacio__titulo' }, t('inicio.vacioTitulo')),
        h('p', { class: 'vacio__texto' }, puedeCrear ? t('inicio.vacioCrear') : t('inicio.vacioPedir')),
        puedeCrear ? h('button', {
          type: 'button', class: 'boton boton--primario',
          onClick: () => import('./espacio.js').then((m) => m.abrirCrearEspacio({ store, sesion })).catch(avisarFallaDeCarga),
        }, icono('plus'), t('inicio.crearEspacio')) : null)]);
      return;
    }
    cuerpo.removeAttribute('aria-busy');

    const secciones = [];
    if (d.estrellas.length) {
      secciones.push(grupo('inicio-favoritos', t('shell.favoritos'), 'star',
        d.estrellas.map((b) => mosaicoTablero(estado, store, b, { meta: nombreEspacio(estado, b) }))));
    }
    if (d.recientes.length) {
      secciones.push(grupo('inicio-recientes', t('inicio.recientes'), 'clock',
        d.recientes.map((b) => mosaicoTablero(estado, store, b, { meta: nombreEspacio(estado, b) }))));
    }
    const visibles = d.espacios.filter((e) => !e.proyecto.isHidden);
    const ocultos = d.espacios.filter((e) => e.proyecto.isHidden);
    const seccionEspacio = ({ proyecto, tableros, esManager }) => grupo(`inicio-espacio-${proyecto.id}`,
      h('a', { class: 'grupo__enlace', href: `/projects/${encodeURIComponent(proyecto.id)}` }, proyecto.name), null,
      [...tableros.map((b) => mosaicoTablero(estado, store, b)), esManager ? mosaicoCrear(() => crearTablero(proyecto.id)) : null],
      { cabeceraExtra: h('span', { class: 'grupo__cuenta' }, plural('inicio.tableros', tableros.length)) });
    if (visibles.length) {
      secciones.push(h('h2', { class: 'inicio__separador' }, t('inicio.tusEspacios')));
      secciones.push(...visibles.map(seccionEspacio));
    }
    if (ocultos.length) {
      const abierto = cuerpo.querySelector('.inicio__ocultos')?.open ?? false;
      const det = h('details', { class: 'inicio__ocultos' },
        h('summary', {}, icono('eye-off'), plural('inicio.ocultos', ocultos.length)),
        ocultos.map(seccionEspacio));
      det.open = abierto;
      secciones.push(det);
    }
    pintarConFoco(cuerpo, secciones);
    // Arrastre de tableros dentro de cada espacio que el usuario administra (Task 7).
    quitarOrden?.();
    quitarOrden = ordenarTableros(store, d.espacios.filter((e) => e.esManager).map((e) => [
      document.getElementById(`inicio-espacio-${e.proyecto.id}`)?.closest('.grupo')?.querySelector('.mosaicos'), e.proyecto.id]));
  }

  let quitarOrden = null;
  const quitar = [store.suscribir(pintar), alCambiarCarga(pintar), () => quitarOrden?.(),
    alTerminarArrastre(() => { firma = ''; pintar(); })];
  pintar();
  return () => { for (const fn of quitar) fn(); };
}
