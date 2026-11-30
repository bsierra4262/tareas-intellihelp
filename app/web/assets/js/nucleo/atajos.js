// Atajos de teclado. Hay un ámbito activo ('global', 'tablero' o 'tarjeta'): corren sus atajos y los globales
// (los del ámbito activo primero). Los de escritura (`escribe: true`) sólo corren si las capacidades del tablero
// abierto dicen `editar`. No toca `document` al importarse (se prueba en node); iniciarAtajos() engancha el teclado.

const registrados = [];
let ambitoActivo = 'global';
let capacidades = null;
let enganchado = false;
let prefijo = null; // {tecla, hasta}: primera tecla de una secuencia ("g i") esperando la segunda
const ESPERA_SECUENCIA = 1500;

const CAMPOS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const CONTROLES = 'button, a, [role=switch], [role=tab], [role=menuitem], [role=option], summary';

/**
 * ¿La tecla es para otra cosa? Foco en un campo o contenteditable, con Ctrl/Meta/Alt, o Espacio/Enter sobre un
 * botón, enlace u otro control (lo activan).
 * AltGr no cuenta: en teclados en español `[` sale con AltGr y Windows lo informa como Ctrl+Alt.
 */
export function debeIgnorar(evento) {
  const altGr = evento.getModifierState?.('AltGraph') === true;
  if (!altGr && (evento.ctrlKey || evento.metaKey || evento.altKey)) return true;
  const el = evento.target;
  if (!el) return false;
  if (CAMPOS.has(el.tagName) || el.isContentEditable === true) return true;
  // Espacio y Enter sobre un control enfocado son de ese control (activarlo), no un atajo.
  return (evento.key === ' ' || evento.key === 'Enter') && !!el.closest?.(CONTROLES);
}

/** Las dos teclas de una secuencia ('g i' → ['g', 'i']), o null si `tecla` es una sola ('n', ' ', 'Escape'). */
const secuencia = (tecla) => (tecla.length > 2 && / /.test(tecla) ? tecla.split(' ') : null);

/**
 * Registra `accion(evento)` para `tecla` (el `key` del evento: 'n', '/', '?', 'Escape'...). Una secuencia de dos
 * teclas se escribe separada por un espacio ('g i'): la primera queda esperando la segunda un momento (y no corre
 * como atajo suelto).
 * Devuelve una función que lo quita (las pantallas la llaman al desmontarse).
 */
export function registrarAtajo(tecla, accion, { ambito = 'global', descripcion = '', escribe = false } = {}) {
  const atajo = { tecla, accion, ambito, descripcion, escribe };
  registrados.push(atajo);
  return () => {
    const i = registrados.indexOf(atajo);
    if (i >= 0) registrados.splice(i, 1);
  };
}

export function activarAmbito(ambito) {
  ambitoActivo = ambito;
}

export function ambitoActual() {
  return ambitoActivo;
}

/** Capacidades del tablero abierto (permisos.js → capacidades()); null fuera de un tablero = no se escribe. */
export function fijarCapacidades(caps) {
  capacidades = caps ?? null;
}

/**
 * Capas abiertas: con un popover (menú, selector) no corre ningún atajo; con una modal (o con el foco adentro de
 * un <dialog>) sólo los del ámbito activo que no es 'global' (p. ej. 'tarjeta', si el detalle es una modal).
 * Devuelve 'popover' | 'modal' | null.
 */
function capaAbierta(evento) {
  const doc = globalThis.document;
  if (doc?.querySelector?.('.popover')) return 'popover';
  if (doc?.querySelector?.('dialog[open]') || evento.target?.closest?.('dialog')) return 'modal';
  return null;
}

const vigentes = () => [
  ...registrados.filter((a) => a.ambito === ambitoActivo && ambitoActivo !== 'global'),
  ...registrados.filter((a) => a.ambito === 'global'),
];

/** Corre el atajo que corresponda. Devuelve true si corrió uno (y le hizo preventDefault al evento). */
export function manejarTecla(evento) {
  if (evento.defaultPrevented || debeIgnorar(evento)) return false;
  const capa = capaAbierta(evento);
  if (capa === 'popover') { prefijo = null; return false; }
  const posibles = vigentes().filter((a) => (capa === null || a.ambito !== 'global')
    && (!a.escribe || capacidades?.editar === true));
  const ahora = Date.now();
  const antes = prefijo && prefijo.hasta >= ahora ? prefijo.tecla : null;
  prefijo = null;
  if (antes !== null) {
    const seguida = posibles.find((a) => { const s = secuencia(a.tecla); return s && s[0] === antes && s[1] === evento.key; });
    if (seguida) return correr(seguida, evento);
  }
  if (posibles.some((a) => secuencia(a.tecla)?.[0] === evento.key)) {
    prefijo = { tecla: evento.key, hasta: ahora + ESPERA_SECUENCIA };
    evento.preventDefault();
    return true;
  }
  const atajo = vigentes().find((a) => a.tecla === evento.key && (capa === null || a.ambito !== 'global'));
  if (!atajo) return false;
  if (atajo.escribe && capacidades?.editar !== true) return false;
  return correr(atajo, evento);
}

function correr(atajo, evento) {
  evento.preventDefault();
  try { atajo.accion(evento); } catch (e) { console.error(e); }
  return true;
}

/** Atajos que valen ahora (globales y del ámbito activo), sin repetir tecla, para la ayuda (`?`). */
export function listaDeAtajos() {
  const vistas = new Set();
  const lista = [];
  for (const a of vigentes()) {
    if (vistas.has(a.tecla) || !a.descripcion) continue;
    if (a.escribe && capacidades?.editar !== true) continue;
    vistas.add(a.tecla);
    lista.push({ tecla: a.tecla, descripcion: a.descripcion });
  }
  return lista.sort((x, y) => (x.tecla < y.tecla ? -1 : x.tecla > y.tecla ? 1 : 0));
}

/** Escucha el teclado del documento (una vez). */
export function iniciarAtajos() {
  if (enganchado) return;
  enganchado = true;
  document.addEventListener('keydown', manejarTecla);
}

/** Para los tests: borra todo lo registrado y vuelve al estado inicial. */
export function reiniciarAtajos() {
  registrados.length = 0;
  ambitoActivo = 'global';
  capacidades = null;
  prefijo = null;
}
