// Menú del tablero: panel lateral (como el Archivo) con Actividad del tablero, Archivo, Fondo, Etiquetas, Campos
// personalizados del tablero, Ajustes, Seguir, Copiar tablero y Convertir en plantilla (Task 23), Ir al espacio y
// Borrar tablero, Automatización (Task 25: abre su panel en una modal) y Exportar (Task 28).
// - Exportar: cualquiera que ve el tablero. Enlaces GET a /api/x/boards/:id/export?format=json|csv (descarga con la
//   cookie, sin CSRF, ruling P22); el servidor arma el archivo sólo con lo que ese usuario ve.
// - Copiar: cualquiera que ve el tablero (el diálogo ofrece los espacios que administra). Plantilla: quien administra
//   el espacio y es editor del tablero (lo mismo que pide PATCH /api/x/boards/:id {isTemplate}).
// - Actividad: GET /api/boards/:id/actions?beforeId= (páginas de 50, más nuevas primero) al store (`actions`); las
//   nuevas llegan por /changes. Se muestran las del tablero que hay en el store.
// - Etiquetas: el selector de etiquetas marca las que filtran el tablero (tocar una filtra) y, a quien edita, le
//   deja crear, cambiar y borrar etiquetas del tablero.
// - Ajustes (sólo quien administra el espacio, como el servidor): PATCH /api/boards/:id optimista al cambiar;
//   "Envejecer tarjetas sin actividad" es board.displayCardAges (decisión 9). Votos (Task 27): xBoard.voting.
// - Borrar (manager): confirma escribiendo el nombre; DELETE /api/boards/:id y vuelve al espacio.
// - Correo a este tablero (Task 26): dirección, copiar, lista destino y regenerar (correo_tablero.js).
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { navegar } from '../../nucleo/rutas.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { posicionEntre, POS_GAP } from '../../nucleo/posiciones.js';
import { alternarValor } from '../../nucleo/filtros.js';
import { abrirModal } from '../../componentes/modal.js';
import { confirmar } from '../../componentes/confirmar.js';
import { avatar } from '../../componentes/avatar.js';
import { abrirSelectorEtiquetas } from '../../componentes/selector_etiquetas.js';
import { textoAccion, compararRecientes, fechaActividad } from '../tarjeta/actividad.js';
import { mensajeError } from './lista.js';
import { abrirCopiarTablero, marcarPlantillaTablero } from './plantillas.js';
import { abrirAutomatizacion } from '../automatizacion/reglas.js';
import { vistaCorreo } from './correo_tablero.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const POR_PAGINA = 50;
const AJUSTES = ['alwaysDisplayCardCreator', 'expandTaskListsByDefault', 'displayCardAges'];
const TIPOS_TARJETA = ['project', 'story'];

const FRASES_TABLERO = new Set(['crear', 'mover', 'agregarMiembro', 'unirse', 'sacarMiembro', 'salir', 'completar', 'descompletar', 'generica']);

let abierto = null;

/** Traductor para textoAccion en el tablero: las frases dicen el nombre de la tarjeta en vez de "esta tarjeta". */
function traductorTablero(accion, estado) {
  const tarjeta = accion?.data?.card?.name || estado.cards?.get(String(accion?.cardId))?.name || t('actividad.sinNombre');
  return (clave, p = {}) => {
    const corta = clave.replace(/^actividad\./, '');
    return FRASES_TABLERO.has(corta) ? t(`menuTablero.accion.${corta}`, { ...p, tarjeta }) : t(clave, p);
  };
}

/**
 * Abre el panel (o lo cierra, si ya estaba abierto en este tablero). `ctx` = {store, boardId, usuario, caps(),
 * anfitrion, disparador, filtro(), cambiarFiltro(f), abrirArchivo(), elegirFondo(ancla), seguir(bool)}.
 */
export function abrirMenuTablero(ctx) {
  if (abierto?.boardId === ctx.boardId) { abierto.cerrar(); return null; }
  abierto?.cerrar();
  const { store, boardId, caps } = ctx;
  const idTitulo = `menu-tablero-${boardId}`;
  let vista = 'inicio';
  let cerrado = false;
  const actividad = { ids: [], cargando: false, error: false, hayMas: false, cargado: false };

  const titulo = h('h2', { class: 'archivo__titulo', id: idTitulo, tabIndex: -1 });
  const volver = h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('menuTablero.volver'), hidden: true,
    onClick: () => irA('inicio') }, icono('arrow-left'));
  const cuerpo = h('div', { class: 'archivo__cuerpo menu-tablero__cuerpo' });
  const el = h('aside', { class: 'archivo menu-tablero', 'aria-labelledby': idTitulo, tabIndex: -1,
    onKeydown: (e) => {
      if (e.key !== 'Escape' || e.defaultPrevented || document.querySelector('dialog[open], .popover')) return;
      e.stopPropagation();
      if (vista !== 'inicio') irA('inicio'); else cerrar();
    } },
  h('header', { class: 'archivo__cabecera' },
    h('div', { class: 'menu-tablero__titulo' }, volver, titulo),
    h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.cerrar'), onClick: () => cerrar() }, icono('x'))),
  cuerpo);

  const board = () => store.estado.boards.get(boardId);

  // ---------- inicio ----------
  function item(texto, nombreIcono, accion, { deshabilitado = false, peligro = false, pronto = false, popup = null, destino = null } = {}) {
    return h('li', {}, h('button', {
      type: 'button', 'data-vista': destino, class: ['menu-tablero__item', peligro && 'menu-tablero__item--peligro'], disabled: deshabilitado || pronto,
      'aria-haspopup': popup, onClick: (e) => accion?.(e.currentTarget),
    }, icono(nombreIcono), h('span', { class: 'menu-tablero__texto' }, texto),
    pronto ? h('span', { class: 'menu-tablero__pronto' }, t('tablero.pronto')) : null));
  }

  function vistaInicio() {
    const b = board();
    const c = caps();
    const esMiembro = valores(store.estado, 'boardMemberships').some((m) => m.boardId === boardId && m.userId === ctx.usuario.id);
    const esPlantilla = !!store.estado.xBoards?.get(boardId)?.isTemplate;
    return h('ul', { class: 'menu-tablero__lista', role: 'list' },
      item(t('menuTablero.actividad'), 'clock', () => irA('actividad'), { destino: 'actividad' }),
      item(t('tablero.archivo'), 'archive', () => { cerrar({ devolverFoco: false }); ctx.abrirArchivo(); }),
      c.editar ? item(t('tablero.fondo'), 'image', (b2) => ctx.elegirFondo(b2), { popup: 'dialog' }) : null,
      item(t('menuTablero.etiquetas'), 'tag', (b2) => abrirEtiquetas(b2), { popup: 'dialog' }),
      item(t('menuTablero.campos'), 'sliders-horizontal', () => irA('campos'), { destino: 'campos' }),
      c.administrar ? item(t('menuTablero.ajustes'), 'settings', () => irA('ajustes'), { destino: 'ajustes' }) : null,
      item(t('correoTablero.titulo'), 'mail', () => irA('correo'), { destino: 'correo' }),
      esMiembro && b ? item(b.isSubscribed ? t('tablero.dejarSeguir') : t('tablero.seguir'), b.isSubscribed ? 'eye-off' : 'eye',
        () => ctx.seguir(!b.isSubscribed)) : null,
      h('li', { class: 'menu-tablero__separador', role: 'presentation' }),
      item(t('menuTablero.copiar'), 'copy', () => abrirCopiarTablero({ store, usuario: ctx.usuario }, { boardId }), { popup: 'dialog' }),
      c.administrar && c.editar ? item(esPlantilla ? t('plantillas.quitar') : t('plantillas.convertir'), 'bookmark',
        () => marcarPlantillaTablero(store, boardId, !esPlantilla)) : null,
      item(t('menuTablero.automatizacion'), 'zap', () => { cerrar({ devolverFoco: true }); abrirAutomatizacion({ store, boardId, caps }); },
        { popup: 'dialog' }),
      item(t('menuTablero.exportar'), 'download', () => irA('exportar'), { destino: 'exportar' }),
      b ? item(t('tablero.irEspacio'), 'folder', () => navegar(`/projects/${enc(b.projectId)}`)) : null,
      c.administrar ? h('li', { class: 'menu-tablero__separador', role: 'presentation' }) : null,
      c.administrar ? item(t('menuTablero.borrar'), 'trash-2', () => borrarTablero(), { peligro: true, popup: 'dialog' }) : null);
  }

  // ---------- etiquetas ----------
  const etiquetasTablero = () => valores(store.estado, 'labels').filter((l) => l.boardId === boardId).sort(porPosicion);

  function abrirEtiquetas(ancla) {
    let quitar = null;
    const sel = abrirSelectorEtiquetas(ancla, {
      etiquetas: etiquetasTablero,
      marcadas: () => new Set(ctx.filtro().etiquetas),
      alAlternar: (l) => {
        const f = ctx.filtro();
        ctx.cambiarFiltro({ ...f, etiquetas: alternarValor(f.etiquetas, l.id) });
        sel.refrescar();
      },
      puedeEditar: caps().editar,
      alCrear: async ({ name, color }) => {
        const ultima = etiquetasTablero().at(-1);
        const r = await pedir('POST', `/api/boards/${enc(boardId)}/labels`, { position: (ultima?.position ?? 0) + POS_GAP, name, color });
        store.aplicar(r, 'labels');
      },
      alEditar: async (l, cambios) => {
        const r = await store.optimista('labels', l.id, cambios, pedir('PATCH', `/api/labels/${enc(l.id)}`, cambios));
        if (r?.item) store.upsert('labels', { ...store.estado.labels.get(l.id), ...r.item });
      },
      alBorrar: async (l) => {
        await pedir('DELETE', `/api/labels/${enc(l.id)}`);
        store.lote(() => {
          for (const cl of valores(store.estado, 'cardLabels')) if (cl.labelId === l.id) store.quitar('cardLabels', cl.id);
          store.quitar('labels', l.id);
        });
        const f = ctx.filtro();
        if (f.etiquetas.includes(l.id)) ctx.cambiarFiltro({ ...f, etiquetas: f.etiquetas.filter((x) => x !== l.id) });
      },
      alCerrar: () => quitar?.(),
    });
    quitar = store.suscribir(() => sel.refrescar());
  }

  // ---------- actividad ----------
  async function cargarActividad(siguiente) {
    if (actividad.cargando) return;
    actividad.cargando = true;
    actividad.error = false;
    pintar();
    const ultima = siguiente ? actividad.ids.at(-1) : null;
    try {
      const r = await pedir('GET', `/api/boards/${enc(boardId)}/actions${ultima ? `?beforeId=${enc(ultima)}` : ''}`);
      if (cerrado) return;
      store.aplicar(r, 'actions');
      const nuevos = (r.items ?? []).map((a) => String(a.id));
      actividad.ids = siguiente ? [...actividad.ids, ...nuevos.filter((id) => !actividad.ids.includes(id))] : nuevos;
      actividad.hayMas = nuevos.length >= POR_PAGINA;
      actividad.cargado = true;
    } catch (e) {
      if (cerrado) return;
      console.error(e);
      actividad.error = true;
    } finally {
      actividad.cargando = false;
      if (!cerrado) pintar();
    }
  }

  function filaAccion(accion) {
    const estado = store.estado;
    const usuario = accion.userId != null ? estado.users?.get(String(accion.userId)) : null;
    const nombre = usuario?.name || usuario?.username || t('actividad.alguien');
    const tarjeta = accion.cardId != null && estado.cards?.get(String(accion.cardId))
      ? h('a', { class: 'menu-tablero__tarjeta', href: `/cards/${enc(accion.cardId)}` }, t('menuTablero.verTarjeta')) : null;
    return h('li', { class: 'actividad__item actividad__item--accion', 'data-action-id': accion.id },
      h('span', { class: 'actividad__avatar' }, avatar(usuario ?? { id: accion.userId, name: nombre }, { tamano: 'chico' })),
      h('p', { class: 'actividad__accion' },
        h('strong', { class: 'actividad__autor' }, nombre), ' ', textoAccion(accion, estado, traductorTablero(accion, estado)), ' ',
        fechaActividad(accion.createdAt), tarjeta ? ' · ' : null, tarjeta));
  }

  function vistaActividad() {
    const pedidas = new Set(actividad.ids);
    const acciones = valores(store.estado, 'actions')
      .filter((a) => pedidas.has(String(a.id)) || String(a.boardId) === boardId).sort(compararRecientes);
    const estadoTexto = actividad.cargando ? t('actividad.cargando') : actividad.error ? t('actividad.errorCarga')
      : actividad.cargado && !acciones.length ? t('menuTablero.sinActividad') : '';
    return [
      h('p', { class: 'archivo__estado', role: 'status' }, estadoTexto),
      actividad.error ? h('button', { type: 'button', class: 'boton archivo__reintentar', onClick: () => cargarActividad(false) }, t('accion.reintentar')) : null,
      h('ul', { class: 'actividad__lista menu-tablero__actividad', role: 'list' }, acciones.map(filaAccion)),
      actividad.hayMas ? h('button', { type: 'button', class: 'boton archivo__mas', disabled: actividad.cargando,
        onClick: () => cargarActividad(true) }, t('actividad.cargarMas')) : null,
    ];
  }

  // ---------- ajustes ----------
  async function guardarAjuste(cambios) {
    try {
      const r = await store.optimista('boards', boardId, cambios, pedir('PATCH', `/api/boards/${enc(boardId)}`, cambios));
      if (r?.item) store.upsert('boards', { ...store.estado.boards.get(boardId), ...r.item });
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
    }
  }

  function vistaAjustes() {
    const b = board() ?? {};
    const id = (k) => `menu-tablero-${boardId}-${k}`;
    const tipo = h('select', { id: id('tipo'), class: 'selector__campo', onChange: () => guardarAjuste({ defaultCardType: tipo.value }) },
      TIPOS_TARJETA.map((v) => h('option', { value: v, selected: (b.defaultCardType ?? 'project') === v }, t(`menuTablero.tipo.${v}`))));
    return h('form', { class: 'menu-tablero__ajustes', onSubmit: (e) => e.preventDefault() },
      AJUSTES.map((k) => h('div', { class: 'menu-tablero__ajuste' },
        h('label', { class: 'selector__check', htmlFor: id(k) },
          h('input', { type: 'checkbox', id: id(k), class: 'selector__casilla', checked: !!b[k],
            'aria-describedby': id(`${k}-ayuda`), onChange: (e) => guardarAjuste({ [k]: e.currentTarget.checked }) }),
          t(`menuTablero.ajuste.${k}`)),
        h('p', { class: 'menu-tablero__ayuda', id: id(`${k}-ayuda`) }, t(`menuTablero.ajuste.${k}Ayuda`)))),
      ajusteVotos(id),
      h('div', { class: 'campo' }, h('label', { htmlFor: tipo.id }, t('menuTablero.ajuste.defaultCardType')), tipo));
  }

  /**
   * Votos (Task 27): PATCH /api/x/boards/:id {voting} optimista sobre xBoards. El servidor pide manager del espacio
   * (ya lo es quien ve Ajustes) y editor del tablero: sin ser editor, la casilla queda deshabilitada y lo explica.
   */
  function ajusteVotos(id) {
    const x = store.estado.xBoards?.get(boardId);
    const editar = caps().editar;
    const guardar = async (activar) => {
      const voting = activar ? 'members' : 'disabled';
      if (!store.estado.xBoards?.has(boardId)) {
        store.upsert('xBoards', { id: boardId, boardId, background: null, voting: 'disabled', isTemplate: false, emailAddress: null });
      }
      try {
        const r = await store.optimista('xBoards', boardId, { voting }, pedir('PATCH', `/api/x/boards/${enc(boardId)}`, { voting }));
        if (r?.item) store.upsert('xBoards', { ...store.estado.xBoards.get(boardId), ...r.item });
      } catch (e) {
        console.error(e);
        avisar(mensajeError(e), { tipo: 'error' });
      }
    };
    return h('div', { class: 'menu-tablero__ajuste' },
      h('label', { class: 'selector__check', htmlFor: id('voting') },
        h('input', { type: 'checkbox', id: id('voting'), class: 'selector__casilla', checked: x?.voting === 'members', disabled: !editar,
          'aria-describedby': id('voting-ayuda'), onChange: (e) => guardar(e.currentTarget.checked) }),
        t('menuTablero.ajuste.voting')),
      h('p', { class: 'menu-tablero__ayuda', id: id('voting-ayuda') },
        t('menuTablero.ajuste.votingAyuda'), editar ? null : ` ${t('menuTablero.ajuste.votingSinEditar')}`));
  }

  // ---------- campos personalizados del tablero ----------
  const gruposTablero = () => valores(store.estado, 'customFieldGroups').filter((g) => g.boardId === boardId).sort(porPosicion);

  function nombreGrupo(g) {
    if (g.name) return g.name;
    return store.estado.baseCustomFieldGroups?.get(String(g.baseCustomFieldGroupId))?.name ?? t('actividad.sinNombre');
  }

  function pedirNombre(tituloModal, valor, alGuardar) {
    const campo = h('input', { type: 'text', id: `menu-tablero-grupo-${boardId}`, value: valor, maxLength: 128, required: true, autocomplete: 'off' });
    let modal = null;
    const form = h('form', { class: 'formulario', onSubmit: async (e) => {
      e.preventDefault();
      const nombre = campo.value.replace(/\s+/g, ' ').trim();
      if (!nombre) { campo.focus(); return; }
      modal.cerrar();
      if (nombre !== valor) await alGuardar(nombre);
    } },
    h('div', { class: 'campo' }, h('label', { htmlFor: campo.id }, t('menuTablero.nombreGrupo')), campo),
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')),
      h('button', { type: 'submit', class: 'boton boton--primario' }, t('accion.guardar'))));
    modal = abrirModal({ titulo: tituloModal, contenido: form, enfocar: campo });
    campo.select();
  }

  async function escribir(promesa) {
    try { return await promesa; } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
      return null;
    }
  }

  function vistaCampos() {
    const grupos = gruposTablero();
    const editar = caps().editar;
    const campos = (g) => valores(store.estado, 'customFields').filter((c) => c.customFieldGroupId === g.id).sort(porPosicion);
    return [
      h('p', { class: 'menu-tablero__ayuda' }, t('menuTablero.camposAyuda')),
      grupos.length ? h('ul', { class: 'archivo__lista', role: 'list' }, grupos.map((g) => {
        const nombre = nombreGrupo(g);
        const lista = campos(g).map((c) => c.name).join(' · ');
        return h('li', { class: 'archivo__item', 'data-key': g.id },
          h('div', { class: 'archivo__datos' },
            h('span', { class: 'archivo__nombre archivo__nombre--lista' }, nombre),
            h('span', { class: 'archivo__meta' }, lista || t('menuTablero.sinCampos'))),
          editar ? h('div', { class: 'archivo__acciones' },
            g.name ? h('button', { type: 'button', class: 'archivo__accion', 'aria-label': `${t('menuTablero.renombrar')}: ${nombre}`,
              onClick: () => pedirNombre(t('menuTablero.renombrar'), g.name, async (name) => {
                const r = await escribir(store.optimista('customFieldGroups', g.id, { name },
                  pedir('PATCH', `/api/custom-field-groups/${enc(g.id)}`, { name })));
                if (r?.item) store.upsert('customFieldGroups', { ...store.estado.customFieldGroups.get(g.id), ...r.item });
              }) }, icono('pencil'), h('span', { class: 'archivo__accion-texto' }, t('menuTablero.renombrar'))) : null,
            h('button', { type: 'button', class: 'archivo__accion archivo__accion--peligro', 'aria-label': `${t('menuTablero.borrarGrupo')}: ${nombre}`,
              onClick: async () => {
                if (!await confirmar(t('menuTablero.borrarGrupoTexto', { nombre }), { peligro: true, aceptar: t('menuTablero.borrarGrupo') })) return;
                const ok = await escribir(pedir('DELETE', `/api/custom-field-groups/${enc(g.id)}`));
                if (ok !== null) {
                  store.lote(() => {
                    for (const c of valores(store.estado, 'customFields')) if (c.customFieldGroupId === g.id) store.quitar('customFields', c.id);
                    for (const v of valores(store.estado, 'customFieldValues')) if (v.customFieldGroupId === g.id) store.quitar('customFieldValues', v.id);
                    store.quitar('customFieldGroups', g.id);
                  });
                }
                enfocarCuerpo();
              } }, icono('trash-2'), h('span', { class: 'archivo__accion-texto' }, t('menuTablero.borrarGrupo')))) : null);
      })) : h('p', { class: 'archivo__estado' }, t('menuTablero.sinGrupos')),
      editar ? h('button', { type: 'button', class: 'boton archivo__mas', 'aria-haspopup': 'dialog',
        onClick: () => pedirNombre(t('menuTablero.nuevoGrupo'), '', async (name) => {
          const r = await escribir(pedir('POST', `/api/boards/${enc(boardId)}/custom-field-groups`,
            { position: posicionEntre(gruposTablero().at(-1)?.position ?? null, null), name }));
          if (r) store.aplicar(r, 'customFieldGroups');
        }) }, icono('plus'), t('menuTablero.nuevoGrupo')) : null,
    ];
  }

  // ---------- exportar ----------
  function vistaExportar() {
    const enlace = (formato) => h('li', {}, h('a', {
      class: 'boton menu-tablero__descarga', href: `/api/x/boards/${enc(boardId)}/export?format=${formato}`, download: '',
    }, icono('download'), h('span', { class: 'menu-tablero__texto' }, t(`menuTablero.exportar${formato === 'json' ? 'Json' : 'Csv'}`)),
    h('span', { class: 'menu-tablero__meta' }, t(`menuTablero.exportar${formato === 'json' ? 'Json' : 'Csv'}Ayuda`))));
    return [
      h('p', { class: 'menu-tablero__ayuda' }, t('menuTablero.exportarAyuda')),
      h('ul', { class: 'menu-tablero__descargas', role: 'list' }, enlace('json'), enlace('csv')),
    ];
  }

  // ---------- borrar ----------
  function borrarTablero() {
    const b = board();
    if (!b) return;
    const campo = h('input', { type: 'text', id: `menu-tablero-borrar-${boardId}`, autocomplete: 'off', spellcheck: false });
    const boton = h('button', { type: 'submit', class: 'boton boton--peligro', disabled: true }, t('menuTablero.borrar'));
    campo.addEventListener('input', () => { boton.disabled = campo.value.trim() !== b.name.trim(); });
    let modal = null;
    const form = h('form', { class: 'formulario', onSubmit: async (e) => {
      e.preventDefault();
      if (campo.value.trim() !== b.name.trim()) return;
      boton.disabled = true;
      try {
        await pedir('DELETE', `/api/boards/${enc(boardId)}`);
        modal.cerrar();
        cerrar({ devolverFoco: false });
        navegar(`/projects/${enc(b.projectId)}`, { reemplazar: true });
        store.quitar('boards', boardId);
        avisar(t('menuTablero.borrado', { nombre: b.name }), { tipo: 'ok' });
      } catch (err) {
        console.error(err);
        boton.disabled = false;
        avisar(mensajeError(err), { tipo: 'error' });
      }
    } },
    h('p', {}, t('menuTablero.borrarTexto')),
    h('div', { class: 'campo' }, h('label', { htmlFor: campo.id }, t('menuTablero.borrarEscribi', { nombre: b.name })), campo),
    h('div', { class: 'modal__acciones' },
      h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')), boton));
    modal = abrirModal({ titulo: t('menuTablero.borrarTitulo', { nombre: b.name }), contenido: form, enfocar: campo });
  }

  // ---------- pintado ----------
  function irA(v) {
    const desde = vista;
    vista = v;
    if (v === 'actividad' && !actividad.cargado && !actividad.cargando) cargarActividad(false);
    pintar(true);
    if (v === 'inicio' && desde !== 'inicio') {
      cuerpo.querySelector(`[data-vista="${desde}"]`)?.focus();
    } else {
      titulo.focus();
    }
  }

  const enfocarCuerpo = () => { if (!el.contains(document.activeElement)) titulo.focus(); };

  let firma = '';
  const firmaCorreo = () => JSON.stringify([store.estado.xBoards?.get(boardId) ?? null, caps().editar,
    valores(store.estado, 'lists').filter((l) => l.boardId === boardId && l.type === 'active').sort(porPosicion).map((l) => [l.id, l.name])]);
  function pintar(forzar = false) {
    if (cerrado) return;
    // Los ajustes se repintan sólo al entrar: si no, un cambio que llega por /changes movería el foco del formulario.
    // El correo, en cambio, cuando cambia su xBoard (activar, regenerar) o las listas del tablero.
    const nueva = vista === 'ajustes' ? 'ajustes' : vista === 'correo' ? firmaCorreo() : null;
    if (!forzar && nueva && firma === nueva) return;
    firma = nueva ?? '';
    titulo.textContent = t(`menuTablero.vista.${vista}`);
    volver.hidden = vista === 'inicio';
    const foco = el.contains(document.activeElement) && cuerpo.contains(document.activeElement)
      ? [...cuerpo.querySelectorAll('button, a, input, select')].indexOf(document.activeElement) : -1;
    const contenido = vista === 'actividad' ? vistaActividad() : vista === 'ajustes' ? vistaAjustes()
      : vista === 'campos' ? vistaCampos() : vista === 'correo' ? vistaCorreo({ store, boardId, caps })
        : vista === 'exportar' ? vistaExportar() : vistaInicio();
    cuerpo.replaceChildren(...[contenido].flat().filter(Boolean));
    if (foco >= 0) {
      const controles = [...cuerpo.querySelectorAll('button, a, input, select')];
      (controles[foco] ?? controles.at(-1))?.focus();
    }
  }

  const desuscribir = store.suscribir(() => pintar());

  function cerrar({ devolverFoco = true } = {}) {
    if (cerrado) return;
    cerrado = true;
    desuscribir();
    const conFoco = el.contains(document.activeElement);
    el.remove();
    ctx.disparador?.setAttribute('aria-expanded', 'false');
    if (abierto?.el === el) abierto = null;
    if (devolverFoco && conFoco && ctx.disparador?.isConnected) ctx.disparador.focus();
  }

  ctx.anfitrion.append(el);
  ctx.disparador?.setAttribute('aria-expanded', 'true');
  abierto = { boardId, el, cerrar };
  pintar(true);
  titulo.focus();
  return abierto;
}

/** Cierra el panel si está abierto (al salir del tablero o al abrir el Archivo). */
export function cerrarMenuTablero() {
  abierto?.cerrar({ devolverFoco: false });
}
