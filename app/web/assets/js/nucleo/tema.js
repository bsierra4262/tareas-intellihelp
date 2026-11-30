// Tema claro/oscuro. En <html>: data-tema="claro|oscuro"; sin atributo sigue al sistema (prefers-color-scheme).
// Se guarda por usuario en /api/x/me/preferences (la API habla en inglés: system|light|dark).
import { pedir } from './api.js';

const A_API = { sistema: 'system', claro: 'light', oscuro: 'dark' };
let elegido = 'sistema';

/** 'sistema' | 'claro' | 'oscuro' */
export function temaElegido() {
  return elegido;
}

/** El que se ve: 'claro' | 'oscuro' (resuelve 'sistema' con la preferencia del sistema). */
export function temaEfectivo() {
  if (elegido !== 'sistema') return elegido;
  return globalThis.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'oscuro' : 'claro';
}

/** Pone o quita data-tema en <html>. Un valor desconocido cuenta como 'sistema'. */
export function aplicarTema(tema) {
  elegido = typeof tema === 'string' && Object.hasOwn(A_API, tema) ? tema : 'sistema';
  const raiz = document.documentElement;
  if (elegido === 'sistema') raiz.removeAttribute('data-tema');
  else raiz.setAttribute('data-tema', elegido);
}

/** Aplica `tema` ya y lo guarda. Si falla el guardado, vuelve al anterior y tira el error. */
export async function elegirTema(tema) {
  const anterior = elegido;
  aplicarTema(tema);
  try {
    await pedir('PATCH', '/api/x/me/preferences', { theme: A_API[elegido] });
  } catch (e) {
    aplicarTema(anterior);
    throw e;
  }
}

/** Pasa de claro a oscuro o al revés (según lo que se ve) y lo guarda. */
export function alternarTema() {
  return elegirTema(temaEfectivo() === 'oscuro' ? 'claro' : 'oscuro');
}
