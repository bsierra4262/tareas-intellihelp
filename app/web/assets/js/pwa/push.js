// Notificaciones push del navegador (Task 29). El permiso se pide SÓLO cuando la persona prende el interruptor de los
// ajustes de notificaciones (nunca al cargar la página). La suscripción se guarda en el servidor
// (POST /api/x/push/subscriptions) y se borra al apagarlo y al salir de la sesión (DELETE + unsubscribe()).
// El service worker (sw.js) muestra cada aviso y, al tocarlo, abre la tarjeta.
// Todo recibe `entorno` (window) y `pedir` para probarse en node con un navegador falso.
import { pedir as pedirApi } from '../nucleo/api.js';

const ESPERA_SW_MS = 10000; // service worker listo
const ESPERA_SUSCRIPCION_MS = 30000; // subscribe() habla con el servicio de push del navegador

/** base64url → Uint8Array (la applicationServerKey que pide subscribe()). */
export function b64uABytes(s) {
  const b64 = String(s).replace(/-/g, '+').replace(/_/g, '/');
  const bin = atob(b64 + '='.repeat((4 - (b64.length % 4)) % 4));
  return Uint8Array.from(bin, (c) => c.charCodeAt(0));
}

/** ¿Las dos claves (ArrayBuffer/Uint8Array) son iguales? */
function mismosBytes(a, b) {
  if (!a || !b) return false;
  const x = new Uint8Array(a);
  const y = new Uint8Array(b);
  return x.length === y.length && x.every((v, i) => v === y[i]);
}

/** ¿Este navegador puede recibir push? (contexto seguro, service worker, PushManager y Notification). */
export function soportaPush(entorno = globalThis) {
  return !!(entorno?.isSecureContext && entorno.navigator?.serviceWorker && entorno.PushManager && entorno.Notification);
}

/** La registración del SW de la app (o null), sin quedarse esperando si no hay. */
async function registracion(entorno) {
  try { return (await entorno.navigator.serviceWorker.getRegistration('/')) ?? null; } catch { return null; }
}

/** `promesa`, o un error si tarda más de `ms` (el interruptor no puede quedar trabado esperando al navegador). */
function conTope(promesa, ms, motivo) {
  let reloj;
  const tope = new Promise((_, no) => { reloj = setTimeout(() => no(new Error(motivo)), ms); });
  return Promise.race([promesa, tope]).finally(() => clearTimeout(reloj));
}

/**
 * Estado de push en este navegador: 'no-soportado' | 'apagado' (el servidor no tiene claves VAPID) | 'bloqueado'
 * (permiso denegado) | 'activo' (hay suscripción y permiso) | 'inactivo'. No pide permiso.
 */
export async function estadoPush({ entorno = globalThis, clavePublica = null } = {}) {
  if (!soportaPush(entorno)) return 'no-soportado';
  if (!clavePublica) return 'apagado';
  if (entorno.Notification.permission === 'denied') return 'bloqueado';
  const reg = await registracion(entorno);
  const sub = await reg?.pushManager?.getSubscription?.().catch(() => null);
  return sub && entorno.Notification.permission === 'granted' ? 'activo' : 'inactivo';
}

/**
 * Prende push en este navegador: pide permiso (llamar sólo desde un gesto de la persona), se suscribe con la clave
 * VAPID del servidor y guarda la suscripción. Devuelve el estado final: 'activo', 'bloqueado' (no dio permiso),
 * 'inactivo' (cerró el diálogo), 'apagado' o 'no-soportado'. Si el servidor no la guarda, se desuscribe y tira.
 */
export async function activarPush({ entorno = globalThis, pedir = pedirApi } = {}) {
  if (!soportaPush(entorno)) return 'no-soportado';
  const permiso = await entorno.Notification.requestPermission();
  if (permiso === 'denied') return 'bloqueado';
  if (permiso !== 'granted') return 'inactivo';
  const clave = (await pedir('GET', '/api/x/push/key'))?.item?.publicKey;
  if (!clave) return 'apagado';
  const bytes = b64uABytes(clave);
  const reg = await conTope(entorno.navigator.serviceWorker.ready, ESPERA_SW_MS, 'service worker no disponible');
  let sub = await reg.pushManager.getSubscription();
  // Una suscripción hecha con otra clave (se cambió el par VAPID) no sirve: se rehace.
  if (sub && !mismosBytes(sub.options?.applicationServerKey, bytes)) {
    await sub.unsubscribe().catch(() => {});
    sub = null;
  }
  sub ??= await conTope(reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes }),
    ESPERA_SUSCRIPCION_MS, 'el servicio de push no respondió');
  const { endpoint, keys } = sub.toJSON();
  try {
    await pedir('POST', '/api/x/push/subscriptions', { endpoint, keys: { p256dh: keys?.p256dh, auth: keys?.auth } });
  } catch (e) {
    await sub.unsubscribe().catch(() => {});
    throw e;
  }
  return 'activo';
}

/**
 * Apaga push en este navegador: borra la suscripción del servidor (si falla, igual sigue) y se desuscribe.
 * Devuelve si había una.
 */
export async function desactivarPush({ entorno = globalThis, pedir = pedirApi } = {}) {
  if (!soportaPush(entorno)) return false;
  const reg = await registracion(entorno);
  const sub = await reg?.pushManager?.getSubscription?.().catch(() => null);
  if (!sub) return false;
  try {
    await pedir('DELETE', '/api/x/push/subscriptions', { endpoint: sub.endpoint });
  } catch (e) {
    console.warn('push: no se borró la suscripción del servidor:', e);
  }
  await sub.unsubscribe().catch(() => {});
  return true;
}

/** Lo que muestra el interruptor para un estado: {marcado, deshabilitado, ayuda (clave de i18n)}. Pura. */
export function resumenPush(estado) {
  switch (estado) {
    case 'activo': return { marcado: true, deshabilitado: false, ayuda: 'notif.pushAyuda' };
    case 'inactivo': return { marcado: false, deshabilitado: false, ayuda: 'notif.pushAyuda' };
    case 'bloqueado': return { marcado: false, deshabilitado: true, ayuda: 'notif.pushBloqueado' };
    case 'apagado': return { marcado: false, deshabilitado: true, ayuda: 'notif.pushApagado' };
    default: return { marcado: false, deshabilitado: true, ayuda: 'notif.pushNoSoportado' };
  }
}

/**
 * Al salir de la sesión (formulario de /logout): desuscribe este navegador antes de mandar el formulario, así otra
 * persona que use la misma computadora no recibe avisos ajenos. Como mucho `espera` ms; después sale igual.
 * Se manda una copia del formulario (el menú que lo tiene puede haberse cerrado mientras tanto).
 */
export function antesDeSalir(form, { entorno = globalThis, pedir = pedirApi, espera = 2000 } = {}) {
  const tope = new Promise((listo) => { setTimeout(listo, espera); });
  return Promise.race([desactivarPush({ entorno, pedir }).catch(() => {}), tope]).then(() => {
    const copia = form.cloneNode(true);
    copia.hidden = true;
    entorno.document.body.append(copia);
    copia.submit(); // submit() no dispara el evento 'submit': no vuelve a pasar por acá
  });
}
