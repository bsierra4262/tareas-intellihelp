// Pregunta de sí/no en una modal chica. Con `peligro`, el botón de confirmar es rojo y el foco arranca en Cancelar.
import { h } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { abrirModal } from './modal.js';

/** Resuelve true si confirma; false si cancela o cierra (Esc, X, clic afuera). */
export function confirmar(texto, { peligro = false, titulo = null, aceptar = null } = {}) {
  return new Promise((resolver) => {
    let respuesta = false;
    let modal = null;
    const cancelar = h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar'));
    const si = h('button', {
      type: 'button',
      class: ['boton', peligro ? 'boton--peligro' : 'boton--primario'],
      onClick: () => { respuesta = true; modal.cerrar(); },
    }, aceptar ?? t('accion.aceptar'));
    modal = abrirModal({
      titulo: titulo ?? t('confirmar.titulo'),
      contenido: [h('p', { class: 'confirmar__texto' }, texto), h('div', { class: 'modal__acciones' }, cancelar, si)],
      ancho: 'chico',
      alCerrar: () => resolver(respuesta),
      enfocar: peligro ? cancelar : si,
    });
  });
}
