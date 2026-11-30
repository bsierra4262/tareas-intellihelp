// Ventana modal sobre <dialog> nativo (showModal: foco atrapado, Esc y capa superior los da el navegador).
// Al cerrarse se quita del DOM y el foco vuelve a lo que estaba enfocado al abrir.
import { h, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { sacarAvisosDe } from '../nucleo/avisos.js';

let contador = 0;

/**
 * A dónde va el foco al cerrar: al disparador si sigue en la página; si no (lo que lo abrió se repintó o se fue,
 * p. ej. una tarjeta que se movió o archivó desde su detalle), a lo que diga `respaldo()`. null = no se mueve.
 */
export function focoAlCerrar(disparador, respaldo) {
  if (disparador?.isConnected && typeof disparador.focus === 'function') return disparador;
  let otro = null;
  try { otro = respaldo?.() ?? null; } catch { otro = null; }
  return otro?.isConnected && typeof otro.focus === 'function' ? otro : null;
}

/**
 * Abre una modal. `contenido`: nodo (o arreglo de nodos). ancho: 'chico' | 'grande'.
 * Foco inicial: `enfocar` (elemento o selector dentro de la modal); si no, el primer [autofocus] del contenido;
 * si no, el primer control (lo que hace showModal). `alCerrar()` corre una vez, cierre como se cierre.
 * `cerrarFuera: false`: el clic en el fondo no cierra. `antesDeCerrar()` (puede ser async) corre al cerrar con Esc o la X;
 * si devuelve false no se cierra. `cerrar()` cierra sin preguntar. `respaldoFoco()`: a dónde va el foco al cerrar si lo
 * que abrió la modal ya no está en la página.
 * Devuelve `{cerrar, dialogo}`.
 */
export function abrirModal({ titulo, contenido, ancho = 'chico', alCerrar = null, enfocar = null, cerrarFuera = true, antesDeCerrar = null, respaldoFoco = null }) {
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
    focoAlCerrar(disparador, respaldoFoco)?.focus();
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
