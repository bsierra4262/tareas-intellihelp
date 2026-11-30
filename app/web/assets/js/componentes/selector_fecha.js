// Selector de fechas de una tarjeta en un popover: inicio (extensión x) y vencimiento (Planka), cada uno con su
// casilla para tenerlo o no y un `datetime-local` (hora del navegador); "Hecho" (isDueCompleted) y atajos para el
// vencimiento (hoy, mañana, en una semana). Valida que el inicio no quede después del vencimiento.
import { h } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { isoALocalInput, localInputAIso } from '../nucleo/fechas.js';
import { abrirPopover } from './popover.js';

const dos = (n) => String(n).padStart(2, '0');

/** `YYYY-MM-DDTHH:mm` local de `fecha` (Date). */
function aLocal(fecha) {
  return `${fecha.getFullYear()}-${dos(fecha.getMonth() + 1)}-${dos(fecha.getDate())}T${dos(fecha.getHours())}:${dos(fecha.getMinutes())}`;
}

/** Un día a `dias` de `ahora` (local), a la hora `hora`:00. Pura. */
export function diaA(ahora, dias, hora) {
  const d = new Date(ahora.getFullYear(), ahora.getMonth(), ahora.getDate() + dias, hora, 0, 0, 0);
  return aLocal(d);
}

/**
 * ¿Se puede guardar? `{inicio, vencimiento}` en ISO o null. Devuelve null si está bien o la clave del error.
 * Pura.
 */
export function validarFechas({ inicio, vencimiento }) {
  if (inicio && vencimiento && new Date(inicio).getTime() > new Date(vencimiento).getTime()) return 'fechas.errorOrden';
  return null;
}

/**
 * Abre el selector junto a `ancla`. Valores actuales: `inicio`, `vencimiento` (ISO o null), `hecho` (bool).
 * `conInicio`: mostrar la fecha de inicio (sale de /api/x). `alGuardar({inicio, vencimiento, hecho})` (async; si
 * falla, el panel queda abierto con el error). Devuelve `{cerrar}`.
 */
export function abrirSelectorFecha(ancla, { inicio = null, vencimiento = null, hecho = false, conInicio = true, alGuardar, alCerrar = null }) {
  const sufijo = Math.random().toString(36).slice(2, 8);
  const ahora = new Date();

  function bloque({ clave, valor, defecto }) {
    const id = `fecha-${clave}-${sufijo}`;
    const activo = h('input', { type: 'checkbox', id: `${id}-si`, checked: !!valor, class: 'selector__casilla' });
    const campo = h('input', { type: 'datetime-local', id, class: 'selector__campo', value: isoALocalInput(valor),
      disabled: !valor, 'aria-label': t(`fechas.${clave}`) });
    activo.addEventListener('change', () => {
      campo.disabled = !activo.checked;
      if (activo.checked && !campo.value) campo.value = defecto();
      if (activo.checked) campo.focus();
      cambio();
    });
    campo.addEventListener('input', cambio);
    const el = h('div', { class: 'selector__fecha' },
      h('label', { class: 'selector__check', htmlFor: `${id}-si` }, activo, t(`fechas.${clave}`)),
      campo);
    return { el, activo, campo, iso: () => (activo.checked ? localInputAIso(campo.value) : null) };
  }

  const ini = bloque({ clave: 'inicio', valor: inicio, defecto: () => diaA(ahora, 0, 9) });
  const ven = bloque({ clave: 'vencimiento', valor: vencimiento, defecto: () => diaA(ahora, 1, 18) });
  const rapidos = h('div', { class: 'selector__rapidos', role: 'group', 'aria-label': t('fechas.rapidos') },
    [['hoy', 0], ['manana', 1], ['semana', 7]].map(([clave, dias]) => h('button', {
      type: 'button', class: 'selector__chip', onClick: () => {
        ven.activo.checked = true;
        ven.campo.disabled = false;
        ven.campo.value = diaA(ahora, dias, 18);
        cambio();
      },
    }, t(`fechas.${clave}`))));
  const idHecho = `fecha-hecho-${sufijo}`;
  const casillaHecho = h('input', { type: 'checkbox', id: idHecho, checked: !!hecho, class: 'selector__casilla' });
  const filaHecho = h('label', { class: 'selector__check selector__check--hecho', htmlFor: idHecho }, casillaHecho, t('fechas.hecho'));
  const error = h('p', { class: 'selector__error', role: 'alert', hidden: true });
  const guardar = h('button', { type: 'submit', class: 'boton boton--primario boton--chico' }, t('accion.guardar'));
  const quitar = ((conInicio && inicio) || vencimiento)
    ? h('button', { type: 'button', class: 'boton boton--chico', onClick: () => enviar({ inicio: conInicio ? null : inicio, vencimiento: null, hecho: false }) },
      t('fechas.quitar'))
    : null;

  function cambio() {
    filaHecho.hidden = !ven.activo.checked;
    error.hidden = true;
  }

  async function enviar(valores) {
    const clave = validarFechas(valores);
    if (clave) {
      error.textContent = t(clave);
      error.hidden = false;
      return;
    }
    for (const b of form.querySelectorAll('button')) b.disabled = true;
    try {
      await alGuardar(valores);
      pop.cerrar();
    } catch (e) {
      console.error(e);
      error.textContent = e?.status === 403 ? t('error.sinPermiso') : t('error.generico');
      error.hidden = false;
      for (const b of form.querySelectorAll('button')) b.disabled = false;
    }
  }

  const form = h('form', {
    class: 'selector selector__form selector--fechas',
    onSubmit: (e) => {
      e.preventDefault();
      // Un campo activo pero vacío o inválido: se avisa en vez de borrar la fecha sin querer.
      for (const b of [conInicio ? ini : null, ven].filter(Boolean)) {
        if (b.activo.checked && !b.iso()) {
          error.textContent = t('fechas.errorFormato');
          error.hidden = false;
          b.campo.focus();
          return;
        }
      }
      enviar({ inicio: conInicio ? ini.iso() : inicio, vencimiento: ven.iso(), hecho: ven.activo.checked && casillaHecho.checked });
    },
  },
  h('p', { class: 'selector__titulo' }, t('fechas.titulo')),
  conInicio ? ini.el : null,
  ven.el, rapidos, filaHecho, error,
  h('div', { class: 'selector__botones' }, guardar, quitar));
  cambio();
  const pop = abrirPopover(ancla, form, { etiqueta: t('fechas.titulo'), clase: 'popover--selector', alCerrar });
  (conInicio && !vencimiento && inicio ? ini.campo : ven.activo.checked ? ven.campo : ven.activo).focus();
  return { cerrar: () => pop.cerrar() };
}
