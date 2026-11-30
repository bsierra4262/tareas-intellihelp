// Selector de etiquetas del tablero en un popover, con dos vistas:
// - lista: buscador, etiquetas que se tildan (aria-pressed) y, para quien edita, lápiz por etiqueta y "Crear";
// - formulario: nombre (opcional, como en Planka) y color (30 en una grilla de 6, radios nativos: se recorren con
//   las flechas), con vista previa; al editar, también Borrar (con confirmación en el mismo panel).
import { h, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { ETIQUETAS, textoSobre } from '../nucleo/colores.js';
import { abrirPopover } from './popover.js';
import { normalizar, navegarOpciones } from './selector_usuarios.js';

/** Los 30 colores de la grilla (los primeros de colores.js; los otros 12 se aceptan por paridad con Planka). */
export const COLORES_GRILLA = Object.keys(ETIQUETAS).slice(0, 30);
const CARBON = '#2A2A2A';

export function nombreColor(color) {
  return Object.hasOwn(ETIQUETAS, color) ? t(`etiquetas.colores.${color}`) : String(color ?? '');
}

/** Muestra de color de una etiqueta (fondo con su color; texto claro u oscuro según contraste). */
export function muestraEtiqueta(etiqueta, { clase = 'etiqueta' } = {}) {
  const color = Object.hasOwn(ETIQUETAS, etiqueta.color) ? etiqueta.color : null;
  const el = h('span', { class: [clase, color && textoSobre(ETIQUETAS[color]) === CARBON && `${clase}--clara`, !etiqueta.name && `${clase}--sin-nombre`] },
    etiqueta.name || '');
  if (color) el.style.setProperty('--etq', `var(--etq-${color})`);
  return el;
}

/** Etiquetas que coinciden con la búsqueda (por nombre o por nombre del color). Pura salvo por t(). */
export function filtrarEtiquetas(etiquetas, consulta) {
  const q = normalizar(consulta);
  if (!q) return etiquetas;
  return etiquetas.filter((l) => normalizar(l.name).includes(q) || normalizar(nombreColor(l.color)).includes(q));
}

/**
 * Abre el selector junto a `ancla`. `etiquetas()` y `marcadas()` (Set de ids) se releen en `refrescar()`.
 * `alAlternar(etiqueta, marcar)`; si `puedeEditar`: `alCrear({name, color})`, `alEditar(etiqueta, {name, color})`,
 * `alBorrar(etiqueta)` (async; si fallan, el formulario queda abierto). Devuelve `{cerrar, refrescar}`.
 */
export function abrirSelectorEtiquetas(ancla, {
  etiquetas, marcadas, alAlternar, puedeEditar = false, alCrear = null, alEditar = null, alBorrar = null, alCerrar = null,
}) {
  const panel = h('div', { class: 'selector selector--etiquetas' });
  let vista = 'lista';
  let consulta = '';
  let pop = null;

  // ---------- lista ----------
  function vistaLista() {
    vista = 'lista';
    const buscador = h('input', {
      type: 'search', class: 'selector__buscador', value: consulta, placeholder: t('etiquetas.buscar'),
      'aria-label': t('etiquetas.buscar'), autocomplete: 'off', spellcheck: false,
    });
    const lista = h('ul', { class: 'selector__lista', role: 'list' });
    const nada = h('p', { class: 'selector__vacio', hidden: true });
    const crear = puedeEditar
      ? h('button', { type: 'button', class: 'boton boton--chico selector__crear', onClick: () => vistaFormulario(null) },
        icono('plus'), t('etiquetas.crear'))
      : null;

    function pintarLista() {
      const conFoco = document.activeElement?.dataset?.labelId ?? null;
      const todas = etiquetas();
      const visibles = filtrarEtiquetas(todas, consulta);
      const tildadas = marcadas();
      lista.replaceChildren(...visibles.map((l) => {
        const marcada = tildadas.has(l.id);
        return h('li', { class: 'selector__fila' },
          h('button', {
            type: 'button', class: 'selector__opcion selector__opcion--etiqueta', 'aria-pressed': String(marcada),
            'data-label-id': l.id, 'aria-label': l.name ? `${l.name} (${nombreColor(l.color)})` : nombreColor(l.color),
            onClick: () => alAlternar(l, !marcada),
          }, muestraEtiqueta(l), h('span', { class: 'selector__marca' }, marcada ? icono('check') : null)),
          puedeEditar ? h('button', {
            type: 'button', class: 'boton-icono selector__editar', 'data-label-id': `editar-${l.id}`,
            'aria-label': t('etiquetas.editarUna', { nombre: l.name || nombreColor(l.color) }),
            onClick: () => vistaFormulario(l),
          }, icono('pencil')) : null);
      }));
      nada.hidden = visibles.length > 0;
      nada.textContent = todas.length ? t('selector.sinResultados') : t('etiquetas.ninguna');
      if (conFoco) lista.querySelector(`[data-label-id="${CSS.escape(conFoco)}"]`)?.focus();
    }

    buscador.addEventListener('input', () => { consulta = buscador.value; pintarLista(); });
    buscador.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      const primera = lista.querySelector('.selector__opcion');
      if (primera) primera.click();
      else if (puedeEditar && consulta.trim()) vistaFormulario(null); // sin coincidencias: crear con ese nombre
    });
    refrescar = pintarLista;
    panel.replaceChildren(h('p', { class: 'selector__titulo' }, t('etiquetas.titulo')), buscador, lista, nada, crear);
    pintarLista();
    buscador.focus();
    return buscador;
  }

  // ---------- formulario (crear o editar) ----------
  function vistaFormulario(etiqueta) {
    vista = 'formulario';
    refrescar = () => {};
    const editando = !!etiqueta;
    let color = etiqueta?.color ?? COLORES_GRILLA.find((c) => !etiquetas().some((l) => l.color === c)) ?? COLORES_GRILLA[0];
    const nombre = h('input', {
      type: 'text', class: 'selector__campo', maxLength: 128, autocomplete: 'off',
      value: editando ? (etiqueta.name ?? '') : consulta.trim(), placeholder: t('etiquetas.nombreOpcional'),
    });
    const idNombre = `etq-nombre-${Math.random().toString(36).slice(2, 8)}`;
    nombre.id = idNombre;
    const previa = h('div', { class: 'selector__previa', 'aria-hidden': 'true' });
    const pintarPrevia = () => previa.replaceChildren(muestraEtiqueta({ name: nombre.value.trim(), color }));
    nombre.addEventListener('input', pintarPrevia);

    const grupo = `etq-color-${Math.random().toString(36).slice(2, 8)}`;
    const colores = [...COLORES_GRILLA];
    if (!colores.includes(color)) colores.push(color); // uno de los 12 extra (etiqueta que vino de Planka)
    const grilla = h('div', { class: 'selector__colores' }, colores.map((c) => {
      const radio = h('input', { type: 'radio', name: grupo, value: c, checked: c === color, class: 'selector__radio',
        'aria-label': nombreColor(c), onChange: () => { color = c; pintarPrevia(); } });
      const muestra = h('label', { class: ['selector__color', textoSobre(ETIQUETAS[c]) === CARBON && 'selector__color--clara'], title: nombreColor(c) },
        radio, h('span', { class: 'selector__color-marca', 'aria-hidden': 'true' }, icono('check')));
      muestra.style.setProperty('--etq', `var(--etq-${c})`);
      return muestra;
    }));
    const error = h('p', { class: 'selector__error', role: 'alert', hidden: true });
    const guardar = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' },
      editando ? t('accion.guardar') : t('etiquetas.crearBoton'));
    const borrar = editando
      ? h('button', { type: 'button', class: 'boton boton--chico selector__borrar', onClick: () => pedirBorrado() }, t('accion.borrar'))
      : null;
    const confirmacion = h('div', { class: 'selector__confirmar', hidden: true });

    async function hacer(fn) {
      error.hidden = true;
      for (const b of form.querySelectorAll('button')) b.disabled = true;
      try {
        await fn();
        consulta = '';
        vistaLista();
      } catch (e) {
        console.error(e);
        error.textContent = e?.status === 403 ? t('error.sinPermiso') : t('error.generico');
        error.hidden = false;
        for (const b of form.querySelectorAll('button')) b.disabled = false;
      }
    }

    function pedirBorrado() {
      confirmacion.replaceChildren(
        h('p', {}, t('etiquetas.confirmarBorrar')),
        h('div', { class: 'selector__botones' },
          h('button', { type: 'button', class: 'boton boton--chico', onClick: () => {
            confirmacion.hidden = true; borrar.hidden = false; borrar.focus();
          } }, t('accion.cancelar')),
          h('button', { type: 'button', class: 'boton boton--peligro boton--chico', onClick: () => hacer(() => alBorrar(etiqueta)) },
            t('etiquetas.borrarSi'))));
      confirmacion.hidden = false;
      borrar.hidden = true;
      confirmacion.querySelector('button').focus();
    }

    const form = h('form', {
      class: 'selector__form',
      onSubmit: (e) => {
        e.preventDefault();
        const name = nombre.value.replace(/\s+/g, ' ').trim() || null;
        hacer(() => (editando ? alEditar(etiqueta, { name, color }) : alCrear({ name, color })));
      },
    },
    previa,
    h('label', { class: 'selector__etiqueta', htmlFor: idNombre }, t('etiquetas.nombre')), nombre,
    h('fieldset', { class: 'selector__fieldset' }, h('legend', { class: 'selector__etiqueta' }, t('etiquetas.color')), grilla),
    error,
    h('div', { class: 'selector__botones' }, guardar, borrar), confirmacion);

    const volver = h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.volver'), onClick: () => {
      const foco = vistaLista();
      foco?.focus();
    } }, icono('chevron-left'));
    panel.replaceChildren(h('div', { class: 'selector__cabecera' }, volver,
      h('p', { class: 'selector__titulo' }, editando ? t('etiquetas.editar') : t('etiquetas.nueva'))), form);
    pintarPrevia();
    nombre.focus();
  }

  let refrescar = () => {};
  panel.addEventListener('keydown', (e) => {
    if (vista !== 'lista') return;
    const buscador = panel.querySelector('.selector__buscador');
    navegarOpciones(e, { buscador, opciones: () => [...panel.querySelectorAll('.selector__opcion')] });
  });
  vistaLista();
  pop = abrirPopover(ancla, panel, { etiqueta: t('etiquetas.titulo'), clase: 'popover--selector', alCerrar });
  panel.querySelector('.selector__buscador')?.focus();
  return { cerrar: () => pop.cerrar(), refrescar: () => refrescar() };
}
