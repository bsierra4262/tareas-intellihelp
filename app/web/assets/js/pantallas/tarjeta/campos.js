// Campos personalizados de la tarjeta: los grupos del tablero (valen para todas sus tarjetas) y los propios de la
// tarjeta, cada uno con sus campos. Planka guarda todo valor como texto (`content`, máx. 512); el tipo de cada campo
// (texto, número, fecha, casilla, lista) es extensión propia: PATCH /api/x/custom-fields/:id {type, options}.
// Contenido por tipo (puro: valorAContenido / contenidoAValor): número con punto decimal, fecha ISO 8601 UTC,
// casilla 'true'/'false', lista = el texto de la opción. Un contenido que no encaja con el tipo (p. ej. una opción
// que ya no existe, o texto viejo en un campo que pasó a número) no se pierde: se muestra tachado hasta que se
// elige otro valor.
// Quien edita el tablero agrega grupos y campos, los renombra, cambia su tipo y los borra. Los campos de un grupo
// base (plantilla del espacio) sólo los configura quien administra el espacio.
import { h, icono, reconciliar } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { posicionEntre } from '../../nucleo/posiciones.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { isoALocalInput, localInputAIso } from '../../nucleo/fechas.js';
import { abrirMenu } from '../../componentes/menu.js';
import { abrirPopover } from '../../componentes/popover.js';
import { confirmar } from '../../componentes/confirmar.js';
import { mensajeError } from '../tablero/lista.js';
import { textoFecha } from './fechas.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const MAX_CONTENIDO = 512;
const MAX_NOMBRE = 128;
const MAX_OPCIONES = 50;

/** Tipo de /api/x (inglés, como Planka) → tipo de la interfaz. */
const DE_API = { text: 'texto', number: 'numero', date: 'fecha', checkbox: 'casilla', dropdown: 'lista' };
const A_API = Object.fromEntries(Object.entries(DE_API).map(([a, b]) => [b, a]));
export const TIPOS = Object.values(DE_API);

const NUMERO = /^[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?$/;

// ---------------------------------------------------------------------------------------------------------------
// Puro

/** Tipo de la interfaz de un campo según su xCustomField (sin fila o desconocido: 'texto'). */
export function tipoCampo(xCampo) {
  return DE_API[xCampo?.type] ?? 'texto';
}

/**
 * Contenido (texto para la API) de un valor del editor. null = sin valor (se borra) o valor inválido.
 * numero: número finito → '1234.5'; fecha: Date o texto de fecha → ISO UTC; casilla: 'true'/'false';
 * lista: el texto de la opción; texto: tal cual (sólo espacios = sin valor).
 */
export function valorAContenido(tipo, valor) {
  if (tipo === 'casilla') return valor ? 'true' : 'false';
  if (valor == null) return null;
  if (tipo === 'numero') {
    if (valor === '' || typeof valor === 'boolean') return null;
    const n = typeof valor === 'number' ? valor : contenidoAValor('numero', String(valor));
    return n != null && Number.isFinite(n) ? String(n) : null;
  }
  if (tipo === 'fecha') {
    const d = valor instanceof Date ? valor : new Date(String(valor));
    return Number.isNaN(d.getTime()) || (typeof valor === 'string' && !/\d{4}-\d{2}-\d{2}/.test(valor)) ? null : d.toISOString();
  }
  const texto = String(valor);
  return texto.trim() ? texto : null;
}

/**
 * Valor del editor para un contenido guardado; null si no hay o no encaja con el tipo (`opciones` para 'lista').
 * numero → number; fecha → ISO UTC; casilla → boolean; lista → la opción; texto → el texto.
 */
export function contenidoAValor(tipo, contenido, opciones = []) {
  if (contenido == null || contenido === '') return null;
  const c = String(contenido);
  if (tipo === 'numero') return NUMERO.test(c.trim()) ? Number(c.trim()) : null;
  if (tipo === 'fecha') {
    if (!/^\d{4}-\d{2}-\d{2}/.test(c)) return null;
    const d = new Date(c);
    return Number.isNaN(d.getTime()) ? null : d.toISOString();
  }
  if (tipo === 'casilla') return c === 'true' ? true : c === 'false' ? false : null;
  if (tipo === 'lista') return opciones.includes(c) ? c : null;
  return c;
}

/** Opciones de una lista escritas una por línea: sin vacías ni repetidas, recortadas. */
export function opcionesDeTexto(texto) {
  const vistas = new Set();
  for (const linea of String(texto ?? '').split('\n')) {
    const o = linea.trim().slice(0, MAX_NOMBRE);
    if (o) vistas.add(o);
  }
  return [...vistas];
}

/** Grupos que ve la tarjeta: los de su tablero y los propios, por posición (los propios primero si empatan). */
export function gruposDeTarjeta(estado, card) {
  return valores(estado, 'customFieldGroups')
    .filter((g) => (g.boardId != null && g.boardId === card.boardId) || (g.boardId == null && g.cardId === card.id))
    .sort((a, b) => porPosicion(a, b) || (a.cardId ? -1 : 0) - (b.cardId ? -1 : 0));
}

/** Campos de un grupo, por posición: los suyos o, si sale de un grupo base, los del grupo base. */
export function camposDeGrupo(estado, grupo) {
  const base = grupo.baseCustomFieldGroupId ?? null;
  return valores(estado, 'customFields')
    .filter((f) => (base != null ? f.baseCustomFieldGroupId === base : f.customFieldGroupId === grupo.id))
    .sort(porPosicion);
}

/** Nombre de un grupo (el del grupo base si no tiene propio). */
export function nombreGrupo(estado, grupo) {
  return grupo.name ?? estado.baseCustomFieldGroups?.get(grupo.baseCustomFieldGroupId)?.name ?? '';
}

/** El valor guardado del campo en la tarjeta (o null). */
export function valorDe(estado, cardId, grupoId, campoId) {
  return valores(estado, 'customFieldValues')
    .find((v) => v.cardId === cardId && v.customFieldGroupId === grupoId && v.customFieldId === campoId) ?? null;
}

// ---------------------------------------------------------------------------------------------------------------
// Escrituras

const rutaValor = (cardId, grupoId, campoId) =>
  `/api/cards/${enc(cardId)}/custom-field-values/customFieldGroupId:${enc(grupoId)}:customFieldId:${enc(campoId)}`;

/** Guarda (`contenido`) o borra (null) el valor del campo en la tarjeta. */
async function guardarValor(ctx, grupo, campo, contenido) {
  const { store, cardId } = ctx;
  const actual = valorDe(store.estado, cardId, grupo.id, campo.id);
  if ((actual?.content ?? null) === contenido) return;
  const ruta = rutaValor(cardId, grupo.id, campo.id);
  try {
    if (contenido == null) {
      store.quitar('customFieldValues', actual.id);
      try {
        await pedir('DELETE', ruta);
      } catch (e) {
        if (e?.status === 404) return;
        store.upsert('customFieldValues', actual);
        throw e;
      }
      return;
    }
    const r = await pedir('PATCH', ruta, { content: contenido });
    if (r?.item) {
      // El servidor hace upsert: el id puede ser otro que el de una fila vieja de la misma terna.
      store.lote(() => {
        const viejo = valorDe(store.estado, cardId, grupo.id, campo.id);
        if (viejo && String(viejo.id) !== String(r.item.id)) store.quitar('customFieldValues', viejo.id);
        store.upsert('customFieldValues', r.item);
      });
    }
  } catch (e) {
    console.error(e);
    ctx.error(e);
    throw e;
  }
}

/** PATCH /api/x/custom-fields/:id {type, options}. */
async function guardarTipo(ctx, campoId, tipo, opciones) {
  const cuerpo = { type: A_API[tipo] };
  if (tipo === 'lista') cuerpo.options = opciones;
  const r = await pedir('PATCH', `/api/x/custom-fields/${enc(campoId)}`, cuerpo);
  if (r?.item) ctx.store.upsert('xCustomFields', { ...r.item, id: String(r.item.id ?? campoId) });
}

// ---------------------------------------------------------------------------------------------------------------
// Formularios (popovers)

/** Campo de formulario con su etiqueta visible. */
function filaForm(texto, control) {
  return h('label', { class: 'selector__etiqueta campos__fila-form' }, h('span', {}, texto), control);
}

function selectTipo(actual) {
  return h('select', { class: 'selector__campo' },
    TIPOS.map((tp) => h('option', { value: tp, selected: tp === actual }, t(`campos.tipo.${tp}`))));
}

function errorForm() {
  return h('p', { class: 'selector__error', role: 'alert', hidden: true });
}

function mostrarError(error, e) {
  console.error(e);
  error.textContent = mensajeError(e);
  error.hidden = false;
}

/** Popover para crear un grupo de campos (en la tarjeta o en todo el tablero, propio o desde un grupo base). */
export function abrirNuevoGrupo(ancla, ctx, alCrear = null) {
  const { store, cardId } = ctx;
  const card = ctx.card();
  if (!card) return;
  const board = store.estado.boards.get(card.boardId);
  const bases = valores(store.estado, 'baseCustomFieldGroups').filter((b) => board && b.projectId === board.projectId)
    .sort((a, b) => String(a.name).localeCompare(String(b.name)));
  const sufijo = Math.random().toString(36).slice(2, 8);
  const radio = (valor, texto, marcado) => h('label', { class: 'selector__check' },
    h('input', { type: 'radio', name: `donde-${sufijo}`, value: valor, checked: marcado, class: 'selector__casilla' }), texto);
  const donde = h('fieldset', { class: 'selector__fieldset campos__donde' },
    h('legend', { class: 'selector__etiqueta' }, t('campos.donde')),
    radio('tarjeta', t('campos.soloTarjeta'), true), radio('tablero', t('campos.todoTablero'), false));
  const base = bases.length ? h('select', { class: 'selector__campo' },
    h('option', { value: '' }, t('campos.sinPlantilla')), bases.map((b) => h('option', { value: b.id }, b.name))) : null;
  const nombre = h('input', { type: 'text', class: 'selector__campo', maxLength: MAX_NOMBRE, autocomplete: 'off',
    value: t('campos.nombreDefecto') });
  const filaNombre = filaForm(t('campos.nombreGrupo'), nombre);
  base?.addEventListener('change', () => { filaNombre.hidden = !!base.value; });
  const error = errorForm();
  const crear = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('accion.agregar'));
  const form = h('form', { class: 'selector selector__form', onSubmit: async (e) => {
    e.preventDefault();
    const enTablero = form.querySelector('input[type=radio]:checked')?.value === 'tablero';
    const baseId = base?.value || null;
    const name = nombre.value.replace(/\s+/g, ' ').trim();
    if (!baseId && !name) { nombre.focus(); return; }
    const hermanos = valores(store.estado, 'customFieldGroups')
      .filter((g) => (enTablero ? g.boardId === card.boardId : g.boardId == null && g.cardId === cardId)).sort(porPosicion);
    const cuerpo = { position: posicionEntre(hermanos.at(-1)?.position ?? null, null), ...(baseId ? { baseCustomFieldGroupId: baseId } : { name }) };
    crear.disabled = true;
    try {
      const ruta = enTablero ? `/api/boards/${enc(card.boardId)}/custom-field-groups` : `/api/cards/${enc(cardId)}/custom-field-groups`;
      const r = await pedir('POST', ruta, cuerpo);
      store.aplicar(r, 'customFieldGroups');
      pop.cerrar();
      if (r?.item?.id != null) alCrear?.(String(r.item.id));
    } catch (err) {
      mostrarError(error, err);
      crear.disabled = false;
    }
  } },
  h('p', { class: 'selector__titulo' }, t('campos.nuevoGrupo')),
  donde,
  base ? filaForm(t('campos.plantilla'), base) : null,
  filaNombre, error,
  h('div', { class: 'selector__botones' }, crear));
  const pop = abrirPopover(ancla, form, { etiqueta: t('campos.nuevoGrupo'), clase: 'popover--selector' });
  nombre.focus();
  nombre.select();
}

/**
 * Formulario de un campo: nombre, tipo, opciones (lista) y "mostrar en el frente". `campo` null = nuevo (en
 * `grupo`). Al guardar: POST/PATCH de Planka para nombre y frente, PATCH /api/x para tipo y opciones.
 */
function abrirFormCampo(ancla, ctx, grupo, campo = null) {
  const { store } = ctx;
  const xCampo = campo ? store.estado.xCustomFields?.get(campo.id) : null;
  const tipoActual = tipoCampo(xCampo);
  const opcionesActuales = xCampo?.options ?? [];
  const nombre = h('input', { type: 'text', class: 'selector__campo', maxLength: MAX_NOMBRE, autocomplete: 'off', required: true,
    value: campo?.name ?? '' });
  const tipo = selectTipo(tipoActual);
  const opciones = h('textarea', { class: 'selector__campo campos__opciones', rows: 4, value: opcionesActuales.join('\n'),
    placeholder: t('campos.opcionesAyuda') });
  const filaOpciones = filaForm(t('campos.opciones'), opciones);
  const frente = h('input', { type: 'checkbox', class: 'selector__casilla', checked: !!campo?.showOnFrontOfCard });
  const error = errorForm();
  const actualizarVista = () => { filaOpciones.hidden = tipo.value !== 'lista'; };
  tipo.addEventListener('change', actualizarVista);
  actualizarVista();
  const guardar = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, campo ? t('accion.guardar') : t('accion.agregar'));
  // Campo nuevo ya creado en un intento anterior (falló el tipo): reintentar no lo vuelve a crear.
  let creadoId = null;
  const borrar = campo ? h('button', { type: 'button', class: 'boton boton--chico campos__borrar', onClick: async () => {
    pop.cerrar();
    const ok = await confirmar(t('campos.confirmarBorrarCampo', { nombre: campo.name }), { peligro: true, aceptar: t('accion.borrar') });
    if (ok) borrarCampo(ctx, campo);
  } }, icono('trash-2'), t('accion.borrar')) : null;

  const form = h('form', { class: 'selector selector__form', onSubmit: async (e) => {
    e.preventDefault();
    const name = nombre.value.replace(/\s+/g, ' ').trim();
    if (!name) { nombre.focus(); return; }
    const tp = tipo.value;
    const ops = opcionesDeTexto(opciones.value);
    if (tp === 'lista' && ops.length > MAX_OPCIONES) {
      error.textContent = t('campos.muchasOpciones', { n: MAX_OPCIONES });
      error.hidden = false;
      return;
    }
    guardar.disabled = true;
    try {
      const existente = campo ?? (creadoId ? store.estado.customFields.get(creadoId) ?? null : null);
      let id = existente?.id ?? creadoId;
      if (!id) {
        const hermanos = camposDeGrupo(store.estado, grupo);
        const r = await pedir('POST', `/api/custom-field-groups/${enc(grupo.id)}/custom-fields`,
          { position: posicionEntre(hermanos.at(-1)?.position ?? null, null), name, showOnFrontOfCard: frente.checked });
        store.aplicar(r, 'customFields');
        id = creadoId = String(r.item.id);
      } else if (existente && (name !== existente.name || frente.checked !== !!existente.showOnFrontOfCard)) {
        const cambios = { name, showOnFrontOfCard: frente.checked };
        const r = await store.optimista('customFields', id, cambios, pedir('PATCH', `/api/custom-fields/${enc(id)}`, cambios));
        if (r?.item) store.upsert('customFields', r.item);
      }
      const mismasOpciones = JSON.stringify(ops) === JSON.stringify(opcionesActuales);
      if (tp !== tipoActual || (tp === 'lista' && !mismasOpciones)) await guardarTipo(ctx, id, tp, ops);
      pop.cerrar();
      // Con otro tipo u opciones la fila se arma de nuevo: el foco va al botón de configurar de la fila nueva.
      if (!ancla.isConnected) {
        document.querySelector(`.campo[data-field-id="${CSS.escape(String(id))}"] .campo__configurar`)?.focus();
      }
    } catch (err) {
      mostrarError(error, err);
      guardar.disabled = false;
    }
  } },
  h('p', { class: 'selector__titulo' }, campo ? t('campos.configurar') : t('campos.nuevoCampo')),
  filaForm(t('campos.nombreCampo'), nombre),
  filaForm(t('campos.tipoCampo'), tipo),
  filaOpciones,
  h('label', { class: 'selector__check' }, frente, t('campos.enFrente')),
  error,
  h('div', { class: 'selector__botones' }, guardar, borrar));
  const pop = abrirPopover(ancla, form, { etiqueta: campo ? t('campos.configurar') : t('campos.nuevoCampo'), clase: 'popover--selector' });
  nombre.focus();
}

async function borrarCampo(ctx, campo) {
  const { store } = ctx;
  const sus = valores(store.estado, 'customFieldValues').filter((v) => v.customFieldId === campo.id);
  store.lote(() => {
    store.quitar('customFields', campo.id);
    for (const v of sus) store.quitar('customFieldValues', v.id);
  });
  try {
    await pedir('DELETE', `/api/custom-fields/${enc(campo.id)}`);
  } catch (e) {
    if (e?.status === 404) return;
    store.lote(() => {
      store.upsert('customFields', campo);
      for (const v of sus) store.upsert('customFieldValues', v);
    });
    console.error(e);
    ctx.error(e);
  }
}

async function borrarGrupo(ctx, grupo) {
  const { store } = ctx;
  const campos = grupo.baseCustomFieldGroupId == null ? camposDeGrupo(store.estado, grupo) : [];
  const sus = valores(store.estado, 'customFieldValues').filter((v) => v.customFieldGroupId === grupo.id);
  store.lote(() => {
    store.quitar('customFieldGroups', grupo.id);
    for (const f of campos) store.quitar('customFields', f.id);
    for (const v of sus) store.quitar('customFieldValues', v.id);
  });
  try {
    await pedir('DELETE', `/api/custom-field-groups/${enc(grupo.id)}`);
  } catch (e) {
    if (e?.status === 404) return;
    store.lote(() => {
      store.upsert('customFieldGroups', grupo);
      for (const f of campos) store.upsert('customFields', f);
      for (const v of sus) store.upsert('customFieldValues', v);
    });
    console.error(e);
    ctx.error(e);
  }
}

function abrirRenombrarGrupo(ancla, ctx, grupo) {
  const { store } = ctx;
  const nombre = h('input', { type: 'text', class: 'selector__campo', maxLength: MAX_NOMBRE, autocomplete: 'off', required: true,
    value: nombreGrupo(store.estado, grupo) });
  const error = errorForm();
  const guardar = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('accion.guardar'));
  const form = h('form', { class: 'selector selector__form', onSubmit: async (e) => {
    e.preventDefault();
    const name = nombre.value.replace(/\s+/g, ' ').trim();
    if (!name) { nombre.focus(); return; }
    if (name === grupo.name) { pop.cerrar(); return; }
    guardar.disabled = true;
    try {
      const r = await store.optimista('customFieldGroups', grupo.id, { name },
        pedir('PATCH', `/api/custom-field-groups/${enc(grupo.id)}`, { name }));
      if (r?.item) store.upsert('customFieldGroups', r.item);
      pop.cerrar();
    } catch (err) {
      mostrarError(error, err);
      guardar.disabled = false;
    }
  } },
  h('p', { class: 'selector__titulo' }, t('campos.renombrarGrupo')),
  filaForm(t('campos.nombreGrupo'), nombre), error,
  h('div', { class: 'selector__botones' }, guardar));
  const pop = abrirPopover(ancla, form, { etiqueta: t('campos.renombrarGrupo'), clase: 'popover--selector' });
  nombre.focus();
  nombre.select();
}

// ---------------------------------------------------------------------------------------------------------------
// Editor de un valor

/** Texto para leer un contenido según el tipo (lector y valores que no encajan). */
function textoContenido(tipo, contenido) {
  if (tipo === 'fecha') {
    const iso = contenidoAValor('fecha', contenido);
    return iso ? textoFecha(iso) : String(contenido);
  }
  if (tipo === 'casilla') {
    const v = contenidoAValor('casilla', contenido);
    return v == null ? String(contenido) : v ? t('campos.si') : t('campos.no');
  }
  return String(contenido);
}

/**
 * Control del valor de un campo según su tipo. `guardar(contenido|null)` devuelve una promesa (si falla, el control
 * vuelve a lo guardado con `poner`). Devuelve {el, control, poner(contenido)}.
 */
function crearControl({ tipo, opciones, id, etiqueta, guardar }) {
  let guardado; // undefined hasta el primer sincronizar()
  const viejo = h('s', { class: 'campo__viejo', hidden: true, title: t('campos.valorViejo') });
  const errorEl = h('span', { class: 'campo__error', role: 'alert', hidden: true });
  let control;

  const enviar = (contenido) => {
    errorEl.hidden = true;
    guardar(contenido).catch(() => poner(guardado));
  };

  if (tipo === 'casilla') {
    control = h('input', { type: 'checkbox', id, class: 'campo__casilla', onChange: () => enviar(valorAContenido('casilla', control.checked)) });
  } else if (tipo === 'lista') {
    control = h('select', { id, class: 'campo__control', onChange: () => enviar(valorAContenido('lista', control.value)) },
      h('option', { value: '' }, t('campos.ninguna')), opciones.map((o) => h('option', { value: o }, o)));
  } else {
    const tipoInput = tipo === 'numero' ? 'number' : tipo === 'fecha' ? 'datetime-local' : 'text';
    control = h('input', { type: tipoInput, id, class: 'campo__control', autocomplete: 'off',
      ...(tipo === 'numero' ? { step: 'any', inputMode: 'decimal' } : {}),
      ...(tipo === 'texto' ? { maxLength: MAX_CONTENIDO } : {}) });
    control.addEventListener('change', () => {
      if (tipo === 'numero') {
        if (control.value === '' && control.validity.badInput) {
          errorEl.textContent = t('campos.noEsNumero');
          errorEl.hidden = false;
          return;
        }
        enviar(control.value === '' ? null : valorAContenido('numero', control.valueAsNumber));
      } else if (tipo === 'fecha') {
        enviar(control.value ? valorAContenido('fecha', localInputAIso(control.value)) : null);
      } else {
        enviar(valorAContenido('texto', control.value));
      }
    });
    control.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && control.value !== valorInput(guardado)) {
        e.preventDefault();
        e.stopPropagation();
        poner(guardado);
      } else if (e.key === 'Enter') {
        e.preventDefault();
        control.blur();
        control.focus();
      }
    });
  }
  control.setAttribute('aria-label', etiqueta);

  function valorInput(contenido) {
    const v = contenidoAValor(tipo, contenido, opciones);
    if (v == null) return '';
    if (tipo === 'fecha') return isoALocalInput(v);
    return String(v);
  }

  /** Pone el contenido guardado en el control (si encaja) o lo muestra tachado al lado. */
  function poner(contenido) {
    guardado = contenido ?? null;
    const v = contenidoAValor(tipo, guardado, opciones);
    if (tipo === 'casilla') control.checked = v === true;
    else control.value = valorInput(guardado);
    const noEncaja = guardado != null && guardado !== '' && v == null;
    viejo.hidden = !noEncaja;
    viejo.textContent = noEncaja ? guardado : '';
    control.toggleAttribute('aria-describedby', false);
    if (noEncaja) {
      viejo.id = `${id}-viejo`;
      control.setAttribute('aria-describedby', viejo.id);
    }
  }

  /** Lo guardado cambió (en el store): se muestra, salvo que se esté escribiendo otra cosa en el campo. */
  function sincronizar(contenido) {
    const c = contenido ?? null;
    if (c === guardado) return;
    const escribiendo = document.activeElement === control && tipo !== 'casilla' && tipo !== 'lista'
      && control.value !== valorInput(c);
    if (!escribiendo) poner(c);
  }

  const el = h('div', { class: ['campo__editor', `campo__editor--${tipo}`] }, control, viejo, errorEl);
  return { el, control, sincronizar };
}

// ---------------------------------------------------------------------------------------------------------------
// Sección

/** Los campos de la tarjeta. Devuelve {el, pintar(estado, card, caps), destruir()}. */
export function crearCampos(ctx) {
  const { store, cardId } = ctx;
  const grupos = h('div', { class: 'campos__grupos' });
  const el = h('section', { class: 'detalle__seccion campos', 'aria-label': t('campos.titulo') },
    h('div', { class: 'detalle__seccion-cabecera' },
      h('span', { class: 'detalle__seccion-icono' }, icono('sliders-horizontal')),
      h('h3', { class: 'detalle__seccion-titulo' }, t('campos.titulo'))),
    grupos);
  const controladores = new WeakMap();
  let caps = { editar: false, administrar: false };
  const sufijo = Math.random().toString(36).slice(2, 8);

  function pintar(estado, card, nuevasCaps) {
    caps = nuevasCaps;
    const lista = gruposDeTarjeta(estado, card);
    el.hidden = !lista.length;
    reconciliar(grupos, lista, (g) => g.id, (g) => {
      const c = crearGrupo(g);
      controladores.set(c.el, c);
      c.pintar(g);
      return c.el;
    }, (elG, g) => controladores.get(elG)?.pintar(g));
  }

  function crearGrupo(grupoInicial) {
    let grupo = grupoInicial;
    const titulo = h('h4', { class: 'campos__grupo-titulo' });
    const alcance = h('span', { class: 'campos__alcance' });
    const agregar = h('button', { type: 'button', class: 'boton-icono campos__agregar', 'aria-haspopup': 'dialog',
      onClick: () => abrirFormCampo(agregar, ctx, grupo) }, icono('plus'));
    const menu = h('button', { type: 'button', class: 'boton-icono campos__menu', 'aria-haspopup': 'menu',
      onClick: () => abrirMenuGrupo() }, icono('ellipsis'));
    const filas = h('div', { class: 'campos__filas' });
    const vacio = h('p', { class: 'campos__vacio', hidden: true });
    const elG = h('div', { class: 'campos__grupo', role: 'group' },
      h('div', { class: 'campos__grupo-cabecera' }, titulo, alcance, agregar, menu), filas, vacio);
    const ctrlFilas = new WeakMap();

    function pintarG(g) {
      grupo = g;
      const estado = store.estado;
      const nombre = nombreGrupo(estado, g);
      titulo.textContent = nombre;
      elG.setAttribute('aria-label', nombre);
      alcance.textContent = g.boardId != null ? t('campos.delTablero') : '';
      alcance.hidden = g.boardId == null;
      const desdeBase = g.baseCustomFieldGroupId != null;
      agregar.hidden = !caps.editar || desdeBase;
      agregar.setAttribute('aria-label', t('campos.agregarCampoA', { nombre }));
      agregar.title = agregar.getAttribute('aria-label');
      menu.hidden = !caps.editar;
      menu.setAttribute('aria-label', t('campos.accionesGrupo', { nombre }));
      menu.title = menu.getAttribute('aria-label');
      const campos = camposDeGrupo(estado, g);
      const items = campos.map((f) => {
        const x = estado.xCustomFields?.get(f.id);
        return { campo: f, tipo: tipoCampo(x), opciones: x?.options ?? [] };
      });
      // Si la fila con foco se arma de nuevo (o el popover que se cerró devolvió el foco a su botón viejo), el
      // foco pasa al mismo control de la fila nueva.
      const activo = document.activeElement;
      const foco = filas.contains(activo) ? {
        campoId: activo.closest('.campo')?.dataset.fieldId,
        clase: activo.classList.contains('campo__configurar') ? '.campo__configurar' : '.campo__control, .campo__casilla',
      } : null;
      // La clave incluye tipo, opciones y permiso: si cambian, el control se arma de nuevo.
      reconciliar(filas, items, (it) => `${it.campo.id}|${it.tipo}|${JSON.stringify(it.opciones)}|${caps.editar ? 1 : 0}`, (it) => {
        const c = crearFila(it);
        ctrlFilas.set(c.el, c);
        c.pintar(it);
        return c.el;
      }, (elF, it) => ctrlFilas.get(elF)?.pintar(it));
      if (foco?.campoId && !activo.isConnected) {
        filas.querySelector(`.campo[data-field-id="${CSS.escape(foco.campoId)}"]`)?.querySelector(foco.clase)?.focus();
      }
      vacio.hidden = campos.length > 0;
      vacio.textContent = caps.editar && !desdeBase ? t('campos.grupoVacioEditor') : t('campos.grupoVacio');
    }

    function abrirMenuGrupo() {
      const nombre = nombreGrupo(store.estado, grupo);
      abrirMenu(menu, [
        { texto: t('campos.renombrarGrupo'), icono: 'pencil', accion: () => abrirRenombrarGrupo(menu, ctx, grupo) },
        grupo.baseCustomFieldGroupId == null
          ? { texto: t('campos.nuevoCampo'), icono: 'plus', accion: () => abrirFormCampo(agregar.hidden ? menu : agregar, ctx, grupo) } : null,
        { tipo: 'separador' },
        { texto: t('campos.borrarGrupo'), icono: 'trash-2', peligro: true, accion: async () => {
          const texto = grupo.boardId != null ? t('campos.confirmarBorrarGrupoTablero', { nombre }) : t('campos.confirmarBorrarGrupo', { nombre });
          if (await confirmar(texto, { peligro: true, aceptar: t('accion.borrar') })) borrarGrupo(ctx, grupo);
        } },
      ], { etiqueta: t('campos.accionesGrupo', { nombre }) });
    }

    function crearFila({ campo: campoInicial, tipo, opciones }) {
      let campo = campoInicial;
      const id = `campo-${sufijo}-${grupo.id}-${campo.id}`;
      const etiqueta = h('label', { class: 'campo__nombre', htmlFor: id });
      const configurar = h('button', { type: 'button', class: 'boton-icono campo__configurar', 'aria-haspopup': 'dialog',
        onClick: () => abrirFormCampo(configurar, ctx, grupo, store.estado.customFields.get(campo.id) ?? campo) }, icono('settings'));
      const valorFijo = h('span', { class: 'campo__valor' });
      const control = caps.editar ? crearControl({
        tipo, opciones, id, etiqueta: campo.name,
        guardar: (contenido) => guardarValor(ctx, grupo, campo, contenido),
      }) : null;
      const elF = h('div', { class: 'campo', 'data-field-id': campo.id }, etiqueta, control ? control.el : valorFijo, configurar);

      function pintarF({ campo: f }) {
        campo = f;
        const estado = store.estado;
        etiqueta.replaceChildren(f.name, f.showOnFrontOfCard
          ? h('span', { class: 'campo__frente', title: t('campos.enFrente') }, icono('eye'), h('span', { class: 'solo-lectores' }, t('campos.enFrente')))
          : '');
        const v = valorDe(estado, cardId, grupo.id, f.id);
        const contenido = v?.content ?? null;
        if (control) {
          control.control.setAttribute('aria-label', f.name);
          control.sincronizar(contenido);
        } else {
          const encaja = contenido == null || contenidoAValor(tipo, contenido, opciones) != null;
          valorFijo.className = ['campo__valor', contenido == null && 'campo__valor--vacio'].filter(Boolean).join(' ');
          valorFijo.replaceChildren(contenido == null ? '—'
            : encaja ? textoContenido(tipo, contenido) : h('s', { class: 'campo__viejo', title: t('campos.valorViejo') }, contenido));
        }
        const desdeBase = grupo.baseCustomFieldGroupId != null;
        // Lector: sin columna. Quien edita pero no puede configurar (campo de plantilla): el lugar queda vacío.
        configurar.hidden = !caps.editar;
        const sinPermiso = desdeBase && !caps.administrar;
        configurar.classList.toggle('campo__configurar--oculto', sinPermiso);
        configurar.disabled = sinPermiso;
        configurar.setAttribute('aria-label', t('campos.configurarCampo', { nombre: f.name }));
        configurar.title = configurar.getAttribute('aria-label');
      }

      return { el: elF, pintar: pintarF };
    }

    return { el: elG, pintar: pintarG };
  }

  return { el, pintar };
}

