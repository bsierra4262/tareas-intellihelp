// Ventana modal sobre <dialog> nativo (showModal: foco atrapado, Esc y capa superior los da el navegador).
// Al cerrarse se quita del DOM y el foco vuelve a lo que estaba enfocado al abrir.
import { h, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { sacarAvisosDe } from '../nucleo/avisos.js';

let contador = 0;

/**
 * Abre una modal. `contenido`: nodo (o arreglo de nodos). ancho: 'chico' | 'grande'.
 * Foco inicial: `enfocar` (elemento o selector dentro de la modal); si no, el primer [autofocus] del contenido;
 * si no, el primer control (lo que hace showModal). `alCerrar()` corre una vez, cierre como se cierre.
 * `cerrarFuera: false`: el clic en el fondo no cierra. `antesDeCerrar()` (puede ser async) corre al cerrar con Esc o la X;
 * si devuelve false no se cierra. `cerrar()` cierra sin preguntar.
 * Devuelve `{cerrar, dialogo}`.
 */
export function abrirModal({ titulo, contenido, ancho = 'chico', alCerrar = null, enfocar = null, cerrarFuera = true, antesDeCerrar = null }) {
  const disparador = document.activeElement;
  const idTitulo = `modal-titulo-${++contador}`;
  const dialogo = h('dialog', { class: ['modal', `modal--${ancho}`], 'aria-labelledby': idTitulo },
    h('header', { class: 'modal__cabecera' },
      h('h2', { class: 'modal__titulo', id: idTitulo }, titulo),
      h('button', { type: 'button', class: 'boton-icono', 'aria-label': t('accion.cerrar'), onClick: () => pedirCierre() },
        icono('x'))),
    h('div', { class: 'modal__cuerpo' }, contenido),
  );
  // Clic en el fondo (fuera de la caja): el evento llega con target = el propio <dialog>.
  let abajoEnFondo = false;
  dialogo.addEventListener('pointerdown', (e) => { abajoEnFondo = e.target === dialogo; });
  dialogo.addEventListener('click', (e) => {
    if (cerrarFuera && e.target === dialogo && abajoEnFondo) pedirCierre();
  });
  dialogo.addEventListener('cancel', (e) => {
    if (!antesDeCerrar) return;
    e.preventDefault();
    pedirCierre();
  });
  dialogo.addEventListener('close', () => {
    sacarAvisosDe(dialogo); // los avisos que estaban adentro siguen a la vista
    dialogo.remove();
    try { alCerrar?.(); } catch (e) { console.error(e); }
    if (disparador?.isConnected && typeof disparador.focus === 'function') disparador.focus();
  }, { once: true });

  function cerrar() {
    if (dialogo.open) dialogo.close();
  }

  let preguntando = false;
  async function pedirCierre() {
    if (!antesDeCerrar) { cerrar(); return; }
    if (preguntando) return;
    preguntando = true;
    try {
      if ((await antesDeCerrar()) !== false) cerrar();
    } finally {
      preguntando = false;
    }
  }

  document.body.append(dialogo);
  dialogo.showModal();
  const inicial = typeof enfocar === 'string' ? dialogo.querySelector(enfocar)
    : enfocar ?? dialogo.querySelector('.modal__cuerpo [autofocus]');
  inicial?.focus();
  return { cerrar, dialogo };
}
