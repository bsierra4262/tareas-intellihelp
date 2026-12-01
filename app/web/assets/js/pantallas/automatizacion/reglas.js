// Automatización (Task 25): el panel "Automatización" del menú del tablero. Una modal con pestañas Reglas / Botones
// de tarjeta / Botón de tablero / Programados / Por vencimiento; cada pestaña lista lo suyo con la frase que se lee,
// activar/pausar, editar, borrar e historial de ejecuciones. Quien sólo ve el tablero lo ve todo pero no cambia nada.
//
// Datos: GET /api/x/boards/:id/rules al store (`xRules`, cargarReglas — también lo usa el tablero para sus botones);
// los cambios de otros llegan por /changes como xRuleUpdate / xRuleDelete. Escrituras: POST/PATCH/DELETE
// /api/x/rules… (editor_regla.js y acá); historial: GET /api/x/rules/:id/runs?limit=50.
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { navegar } from '../../nucleo/rutas.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { abrirModal } from '../../componentes/modal.js';
import { confirmar } from '../../componentes/confirmar.js';
import { mensajeError } from '../tablero/lista.js';
import { TIPOS_REGLA, fraseRegla, crearEditorRegla, esBoton, textoCorreComo } from './editor_regla.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const ICONO_TIPO = { regla: 'zap', boton_tarjeta: 'square-check-big', boton_tablero: 'layout-dashboard', programado: 'calendar', vencimiento: 'clock' };
const CORRIDAS = 50;
/** Máximo de automatizaciones por tablero (X_REGLAS_MAX_POR_TABLERO del servidor). */
export const MAX_REGLAS = 100;
const ESTADOS_CORRIDA = new Set(['ok', 'error', 'omitida']);
/** Textos fijos del servidor (en español, x/automatizacion/*.php) → clave de t(). */
const DETALLES = {
  'El creador de la regla ya no tiene permiso': 'creadorSinPermiso',
  'La tarjeta ya no está en el tablero': 'tarjetaFuera',
  'La tarjeta ya no existe': 'tarjetaNoExiste',
  'La lista ya no está en el tablero': 'listaFuera',
  'La lista no acepta tarjetas': 'listaNoAcepta',
  'La etiqueta ya no está en el tablero': 'etiquetaFuera',
  'El usuario no es miembro del tablero': 'usuarioFuera',
  'El tablero no tiene archivo': 'sinArchivo',
  'Cadena de automatizaciones demasiado larga': 'cadenaLarga',
  'Error interno': 'interno',
  'Acción desconocida': 'desconocida',
};

/**
 * El `detail` de una corrida en el idioma de la interfaz: los textos conocidos del servidor se traducen (también
 * dentro de "Acción N (tipo): …"); lo que no se conoce (p. ej. un "422 …" de la API) se muestra tal cual. Pura.
 */
export function textoDetalle(detalle, tr = t, pl = plural) {
  const d = String(detalle ?? '').trim();
  if (!d) return '';
  if (Object.hasOwn(DETALLES, d)) return tr(`automatizacion.detalle.${DETALLES[d]}`);
  let m = /^Límite de (\d+) ejecuciones por minuto en el tablero$/.exec(d);
  if (m) return tr('automatizacion.detalle.limiteTablero', { n: Number(m[1]) });
  m = /^Límite de (\d+) ejecuciones por minuto$/.exec(d);
  if (m) return tr('automatizacion.detalle.limiteRegla', { n: Number(m[1]) });
  m = /^(\d+) acci(?:ón|ones)$/.exec(d);
  if (m) return pl('automatizacion.detalle.acciones', Number(m[1]));
  m = /^Acción (\d+) \(([a-z_]+)\): (.*)$/s.exec(d);
  if (m) {
    const clave = `automatizacion.tipoAccion.${m[2]}`;
    const accion = tr(clave);
    return tr('automatizacion.detalle.accionFallo', { n: m[1], accion: accion === clave ? m[2] : accion, detalle: textoDetalle(m[3], tr, pl) });
  }
  return d;
}

/** Nombre del estado de una corrida; uno que no se conoce se muestra tal cual. */
export const textoEstado = (status, tr = t) => (ESTADOS_CORRIDA.has(status) ? tr(`automatizacion.corrida.${status}`) : String(status ?? ''));

/** Reglas del tablero (de un tipo, si se pide), en el orden en que se crearon. Pura. */
export function reglasDe(estado, boardId, tipo = null) {
  return valores(estado, 'xRules')
    .filter((r) => String(r.boardId) === String(boardId) && (tipo == null || r.type === tipo))
    .sort((a, b) => String(a.createdAt ?? '').localeCompare(String(b.createdAt ?? '')) || String(a.id).localeCompare(String(b.id)));
}

/** Trae las reglas del tablero al store y saca las que ya no están (borradas mientras no se miraba). */
export async function cargarReglas(store, boardId, { senal } = {}) {
  const r = await pedir('GET', `/api/x/boards/${enc(boardId)}/rules`, undefined, { senal });
  const vigentes = new Set((r?.items ?? []).map((x) => String(x.id)));
  store.lote(() => {
    for (const x of reglasDe(store.estado, boardId)) if (!vigentes.has(String(x.id)) && !store.esPendiente('xRules', x.id)) store.quitar('xRules', x.id);
    store.aplicar(r, 'xRules');
  });
  return r?.items ?? [];
}

let abierto = null;

/**
 * Abre el panel. `ctx` = {store, boardId, caps() (de permisos.js), tipo? (pestaña inicial)}. Si ya estaba abierto
 * para este tablero, lo trae a la pestaña pedida.
 */
export function abrirAutomatizacion({ store, boardId, caps, tipo = 'regla' }) {
  if (abierto?.boardId === String(boardId)) { abierto.elegir(tipo); return abierto; }
  abierto?.cerrar();
  const id = String(boardId);
  let pestana = TIPOS_REGLA.includes(tipo) ? tipo : 'regla';
  let vista = { modo: 'lista' }; // lista | {modo:'editor', editor, reglaId} | {modo:'historial', regla, corridas, cargando, error}
  let carga = { cargando: true, error: false };
  let cerrado = false;

  const tabs = h('div', { class: 'pestanas automatizacion__pestanas', role: 'tablist', 'aria-label': t('automatizacion.secciones') },
    TIPOS_REGLA.map((p) => h('button', {
      type: 'button', role: 'tab', id: `automatizacion-tab-${p}`, class: 'pestanas__tab', 'aria-controls': 'automatizacion-panel',
      onClick: () => elegir(p),
      onKeydown: (e) => {
        const todos = [...tabs.querySelectorAll('[role=tab]')];
        const i = todos.indexOf(e.currentTarget);
        const destino = e.key === 'ArrowRight' ? todos[(i + 1) % todos.length]
          : e.key === 'ArrowLeft' ? todos[(i - 1 + todos.length) % todos.length]
            : e.key === 'Home' ? todos[0] : e.key === 'End' ? todos.at(-1) : null;
        if (destino) { e.preventDefault(); destino.focus(); destino.click(); }
      },
    }, icono(ICONO_TIPO[p]), h('span', {}, t(`automatizacion.pestana.${p}`)))));
  const panel = h('div', { class: 'automatizacion__panel', id: 'automatizacion-panel', role: 'tabpanel', tabIndex: -1 });
  const raiz = h('div', { class: 'automatizacion' }, tabs, panel);

  const modal = abrirModal({
    titulo: t('automatizacion.titulo'),
    contenido: raiz,
    ancho: 'automatizacion',
    cerrarFuera: false,
    antesDeCerrar: async () => {
      if (vista.modo !== 'editor' || !vista.editor.sucio()) return true;
      return confirmar(t('automatizacion.editor.descartarTexto'), { peligro: true, aceptar: t('automatizacion.editor.descartar') });
    },
    alCerrar: () => {
      cerrado = true;
      quitar();
      if (abierto?.raiz === raiz) abierto = null;
    },
  });

  const reglaDe = (rid) => store.estado.xRules?.get(String(rid)) ?? null;

  // ---------- lista ----------
  function filaRegla(r) {
    const c = caps();
    const frase = fraseRegla(r, store.estado);
    const nombre = r.name || frase;
    // Lo que no es botón y se guardó sin nombre lleva la frase como nombre: no se repite.
    const soloFrase = nombre === frase;
    const correComo = textoCorreComo(r, store.estado);
    const interruptor = c.editar ? h('button', {
      type: 'button', role: 'switch', class: 'automatizacion__interruptor', 'aria-checked': String(!!r.isActive),
      'aria-label': t('automatizacion.interruptor', { nombre }), onClick: () => alternar(r),
    }, h('span', { class: 'automatizacion__interruptor-pista', 'aria-hidden': 'true' }),
    h('span', { class: 'automatizacion__interruptor-texto' }, r.isActive ? t('automatizacion.activa') : t('automatizacion.pausada'))) : null;
    if (interruptor) interruptor.dataset.foco = `${r.id}-activa`;
    const accion = (texto, ic, fn, clave, extra = {}) => {
      const b = h('button', { type: 'button', class: ['archivo__accion', extra.peligro && 'archivo__accion--peligro'], 'aria-label': `${texto}: ${nombre}`,
        onClick: fn, 'aria-haspopup': extra.popup ?? null }, icono(ic), h('span', { class: 'archivo__accion-texto' }, texto));
      b.dataset.foco = `${r.id}-${clave}`;
      return b;
    };
    return h('li', { class: ['automatizacion__regla', !r.isActive && 'automatizacion__regla--pausada'], 'data-rule-id': r.id },
      h('div', { class: 'automatizacion__regla-cabeza' },
        h('span', { class: 'automatizacion__regla-icono', 'aria-hidden': 'true' }, icono(esBoton(r.type) && r.trigger?.icono ? r.trigger.icono : ICONO_TIPO[r.type] ?? 'zap')),
        h('strong', { class: ['automatizacion__regla-nombre', soloFrase && 'automatizacion__regla-nombre--frase'] }, nombre),
        !c.editar ? h('span', { class: ['automatizacion__estado', r.isActive && 'automatizacion__estado--activa'] },
          r.isActive ? t('automatizacion.activa') : t('automatizacion.pausada')) : null,
        interruptor),
      soloFrase ? null : h('p', { class: 'automatizacion__frase' }, frase),
      h('div', { class: 'automatizacion__regla-pie' },
        h('span', { class: 'automatizacion__metas' },
          h('span', { class: 'automatizacion__meta' }, icono('clock'),
            r.lastRunAt ? t('automatizacion.corrio', { fecha: formatearFecha(r.lastRunAt, 'relativa') }) : t('automatizacion.nuncaCorrio')),
          correComo ? h('span', { class: 'automatizacion__meta' }, icono('user'), correComo) : null),
        h('span', { class: 'archivo__acciones automatizacion__acciones' },
          accion(t('automatizacion.historial'), 'list-checks', () => verHistorial(r), 'historial'),
          c.editar ? accion(t('automatizacion.editar'), 'pencil', () => editar(r), 'editar') : null,
          c.editar ? accion(t('automatizacion.borrar'), 'trash-2', () => borrar(r), 'borrar', { peligro: true, popup: 'dialog' }) : null)));
  }

  function vistaLista() {
    const c = caps();
    const reglas = reglasDe(store.estado, id, pestana);
    const lleno = reglasDe(store.estado, id).length >= MAX_REGLAS;   // el máximo es por tablero, de todos los tipos
    const nueva = c.editar ? h('button', { type: 'button', class: 'boton boton--primario automatizacion__nueva', onClick: () => editar(null),
      disabled: lleno, 'aria-describedby': lleno ? 'automatizacion-lleno' : null }, icono('plus'), t(`automatizacion.nueva.${pestana}`)) : null;
    if (nueva) nueva.dataset.foco = 'nueva';
    const estadoTexto = carga.cargando && !reglas.length ? t('automatizacion.cargando')
      : carga.error ? t('automatizacion.errorCarga') : !reglas.length ? t('automatizacion.vacio') : '';
    return [
      h('div', { class: 'automatizacion__intro' },
        h('p', { class: 'automatizacion__ayuda' }, t(`automatizacion.ayuda.${pestana}`)), nueva),
      !c.editar ? h('p', { class: 'automatizacion__lectura', role: 'note' }, icono('eye'), t('automatizacion.soloLectura')) : null,
      c.editar && lleno ? h('p', { class: 'automatizacion__lectura', id: 'automatizacion-lleno', role: 'note' }, icono('info'), t('regla.error.limite')) : null,
      h('p', { class: ['archivo__estado', !estadoTexto && 'solo-lectores'], role: 'status' }, estadoTexto),
      carga.error ? h('button', { type: 'button', class: 'boton', onClick: () => recargar() }, t('accion.reintentar')) : null,
      reglas.length ? h('ul', { class: 'automatizacion__lista', role: 'list' }, reglas.map(filaRegla)) : null,
    ];
  }

  async function alternar(r) {
    const isActive = !r.isActive;
    try {
      const resp = await store.optimista('xRules', r.id, { isActive }, pedir('PATCH', `/api/x/rules/${enc(r.id)}`, { isActive }));
      if (resp?.item) store.upsert('xRules', resp.item);
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  async function borrar(r) {
    const nombre = r.name || fraseRegla(r, store.estado);
    if (!await confirmar(t('automatizacion.borrarTexto', { nombre }), { peligro: true, titulo: t('automatizacion.borrarTitulo'), aceptar: t('automatizacion.borrar') })) return;
    try {
      await pedir('DELETE', `/api/x/rules/${enc(r.id)}`);
      store.quitar('xRules', r.id);
      avisar(t('automatizacion.borrada', { nombre }), { tipo: 'ok' });
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
    if (!cerrado) (panel.querySelector('[data-foco="nueva"]') ?? tabs.querySelector('[aria-selected=true]'))?.focus();
  }

  // ---------- editor ----------
  function editar(r) {
    const editor = crearEditorRegla({
      store, boardId: id, regla: r, tipo: pestana,
      alGuardar: (item) => {
        avisar(t('automatizacion.editor.guardada', { nombre: item?.name ?? '' }), { tipo: 'ok' });
        volverALista(item ? `${item.id}-editar` : 'nueva');
      },
      alCancelar: async () => {
        if (editor.sucio() && !await confirmar(t('automatizacion.editor.descartarTexto'), { peligro: true, aceptar: t('automatizacion.editor.descartar') })) return;
        volverALista(r ? `${r.id}-editar` : 'nueva');
      },
    });
    vista = { modo: 'editor', editor, reglaId: r?.id ?? null };
    pintar(true);
    editor.enfocar();
  }

  function volverALista(foco) {
    vista = { modo: 'lista' };
    pintar(true);
    (panel.querySelector(`[data-foco="${CSS.escape(foco)}"]`) ?? panel.querySelector('[data-foco="nueva"]') ?? panel).focus();
  }

  // ---------- historial ----------
  async function verHistorial(r) {
    vista = { modo: 'historial', regla: r, corridas: [], cargando: true, error: false };
    pintar(true);
    panel.querySelector('.automatizacion__titulo-vista')?.focus();
    await cargarCorridas();
  }

  async function cargarCorridas() {
    const v = vista;
    if (v.modo !== 'historial') return;
    v.cargando = true;
    v.error = false;
    pintar();
    try {
      const resp = await pedir('GET', `/api/x/rules/${enc(v.regla.id)}/runs?limit=${CORRIDAS}`);
      v.corridas = resp?.items ?? [];
    } catch (e) {
      console.error(e);
      v.error = true;
    } finally {
      v.cargando = false;
      if (!cerrado && vista === v) pintar();
    }
  }

  function filaCorrida(c) {
    const card = c.cardId != null ? store.estado.cards?.get(String(c.cardId)) : null;
    const ic = c.status === 'ok' ? 'check' : c.status === 'error' ? 'circle-alert' : 'info';
    const tarjeta = c.cardId == null ? h('span', { class: 'automatizacion__meta' }, t('automatizacion.corrida.sinTarjeta'))
      : card && String(card.boardId) === id
        ? h('a', { class: 'automatizacion__tarjeta', href: `/cards/${enc(card.id)}`, onClick: (e) => {
          if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
          e.preventDefault();
          modal.cerrar();
          navegar(`/cards/${enc(card.id)}`);
        } }, card.name)
        : h('span', { class: 'automatizacion__meta' }, t('automatizacion.corrida.tarjetaFuera'));
    return h('li', { class: ['automatizacion__corrida', `automatizacion__corrida--${c.status}`] },
      h('span', { class: 'automatizacion__corrida-estado' }, icono(ic), textoEstado(c.status)),
      h('div', { class: 'automatizacion__corrida-datos' },
        tarjeta,
        c.detail ? h('span', { class: 'automatizacion__corrida-detalle', title: c.detail }, textoDetalle(c.detail)) : null),
      h('time', { class: 'automatizacion__meta', dateTime: c.createdAt, title: formatearFecha(c.createdAt, 'larga') }, formatearFecha(c.createdAt, 'relativa')));
  }

  function vistaHistorial() {
    const v = vista;
    const regla = reglaDe(v.regla.id) ?? v.regla;
    const nombre = regla.name || fraseRegla(regla, store.estado);
    const estadoTexto = v.cargando ? t('automatizacion.cargando') : v.error ? t('automatizacion.errorCarga')
      : !v.corridas.length ? t('automatizacion.corrida.vacio') : '';
    return [
      h('div', { class: 'automatizacion__barra' },
        h('button', { type: 'button', class: 'boton', onClick: () => volverALista(`${regla.id}-historial`) }, icono('arrow-left'), t('accion.volver')),
        h('button', { type: 'button', class: 'boton', disabled: v.cargando, onClick: () => cargarCorridas() }, icono('refresh-cw'), t('automatizacion.corrida.actualizar'))),
      h('h3', { class: 'automatizacion__titulo-vista', tabIndex: -1 }, t('automatizacion.corrida.titulo', { nombre })),
      h('p', { class: 'automatizacion__ayuda' }, t('automatizacion.corrida.ayuda')),
      h('p', { class: ['archivo__estado', !estadoTexto && 'solo-lectores'], role: 'status' }, estadoTexto),
      v.corridas.length ? h('ul', { class: 'automatizacion__corridas', role: 'list' }, v.corridas.map(filaCorrida)) : null,
    ];
  }

  // ---------- pintado ----------
  function elegir(p) {
    if (!TIPOS_REGLA.includes(p)) return;
    if (vista.modo === 'editor' && vista.editor.sucio()) {
      confirmar(t('automatizacion.editor.descartarTexto'), { peligro: true, aceptar: t('automatizacion.editor.descartar') }).then((si) => {
        if (si) { vista = { modo: 'lista' }; pestana = p; pintar(true); tabs.querySelector(`#automatizacion-tab-${p}`)?.focus(); }
      });
      return;
    }
    pestana = p;
    vista = { modo: 'lista' };
    pintar(true);
  }

  function pintar(forzar = false) {
    if (cerrado) return;
    for (const tab of tabs.querySelectorAll('[role=tab]')) {
      const sel = tab.id === `automatizacion-tab-${pestana}`;
      tab.setAttribute('aria-selected', String(sel));
      tab.tabIndex = sel ? 0 : -1;
    }
    panel.setAttribute('aria-labelledby', `automatizacion-tab-${pestana}`);
    // El editor no se repinta por cambios del store (se perdería lo escrito); la lista y el historial sí.
    if (vista.modo === 'editor') {
      if (forzar || !panel.contains(vista.editor.el)) panel.replaceChildren(vista.editor.el);
      return;
    }
    const foco = panel.contains(document.activeElement) ? document.activeElement?.dataset?.foco : null;
    const contenido = vista.modo === 'historial' ? vistaHistorial() : vistaLista();
    panel.replaceChildren(...contenido.flat().filter(Boolean));
    if (foco) panel.querySelector(`[data-foco="${CSS.escape(foco)}"]`)?.focus();
  }

  async function recargar() {
    carga = { cargando: true, error: false };
    pintar();
    try {
      await cargarReglas(store, id);
      carga = { cargando: false, error: false };
    } catch (e) {
      console.error(e);
      carga = { cargando: false, error: true };
    }
    pintar();
  }

  const quitar = store.suscribir(() => pintar());
  abierto = { boardId: id, raiz, elegir, cerrar: () => modal.cerrar() };
  pintar(true);
  tabs.querySelector('[aria-selected=true]')?.focus();
  recargar();
  return abierto;
}
