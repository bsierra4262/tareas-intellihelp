// Ventana modal sobre <dialog> nativo (showModal: foco atrapado, Esc y capa superior los da el navegador).
// Al cerrarse se quita del DOM y el foco vuelve a lo que estaba enfocado al abrir.
import { h, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';

let contador = 0;

/**
 * Abre una modal. `contenido`: nodo (o arreglo de nodos). ancho: 'chico' | 'grande'.
 * `alCerrar()` corre una vez, cierre como se cierre. Devuelve `{cerrar, dialogo}`.
 */
export function abrirModal({ titulo, contenido, ancho = 'chico', alCerrar = null }) {
  const disparador = document.activeElement;
  const idTitulo = `modal-titulo-${++contador}`;
  const dialogo = h('dialog', { class: ['modal', `modal--${ancho}`], 'aria-labelledby': idTitulo },
    h('header', { class: 'modal__cabecera' },
      h('h2', { class: 'modal__titulo', id: idTitulo }, titulo),
      h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.cerrar'), onClick: () => cerrar() },
        icono('x'))),
    h('div', { class: 'modal__cuerpo' }, contenido),
  );
  // Clic en el fondo (fuera de la caja): el evento llega con target = el propio <dialog>.
  let abajoEnFondo = false;
  dialogo.addEventListener('pointerdown', (e) => { abajoEnFondo = e.target === dialogo; });
  dialogo.addEventListener('click', (e) => {
    if (e.target === dialogo && abajoEnFondo) cerrar();
  });
  dialogo.addEventListener('close', () => {
    dialogo.remove();
    try { alCerrar?.(); } catch (e) { console.error(e); }
    if (disparador?.isConnected && typeof disparador.focus === 'function') disparador.focus();
  }, { once: true });

  function cerrar() {
    if (dialogo.open) dialogo.close();
  }

  document.body.append(dialogo);
  dialogo.showModal();
  return { cerrar, dialogo };
}
