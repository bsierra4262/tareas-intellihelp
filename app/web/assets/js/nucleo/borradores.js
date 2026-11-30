// Borradores de texto (descripción, comentario) en localStorage, por usuario, tarjeta y campo. Vencen a los 7 días.
// Sirven para no perder lo escrito si se cierra la pestaña o vence la sesión (al volver, el detalle lo ofrece).
// Todo va en try/catch: sin almacenamiento (modo privado, cuota llena) simplemente no hay borradores.

const PREFIJO = 'tareas.borrador.';
const VIGENCIA = 7 * 24 * 3600e3;

function almacen() {
  try { return globalThis.localStorage ?? null; } catch { return null; }
}

/** Clave `tareas.borrador.<userId>.<cardId>.<campo>` (campo: 'descripcion', 'comentario'…). */
export function claveBorrador(userId, cardId, campo) {
  return `${PREFIJO}${userId}.${cardId}.${campo}`;
}

/** Guarda `texto` (vacío o sólo espacios = lo borra). `ahora` (ms) es para los tests. */
export function guardarBorrador(clave, texto, ahora = Date.now()) {
  if (!String(texto ?? '').trim()) { borrarBorrador(clave); return; }
  try { almacen()?.setItem(clave, JSON.stringify({ texto: String(texto), fecha: ahora })); } catch { /* sin lugar */ }
}

/** `{texto, fecha}` guardado, o null (no hay, está roto o venció; los vencidos se borran). */
export function leerBorradorCompleto(clave, ahora = Date.now()) {
  let crudo = null;
  try { crudo = almacen()?.getItem(clave) ?? null; } catch { return null; }
  if (crudo == null) return null;
  let b = null;
  try { b = JSON.parse(crudo); } catch { b = null; }
  if (!b || typeof b.texto !== 'string' || !Number.isFinite(b.fecha) || ahora - b.fecha > VIGENCIA) {
    borrarBorrador(clave);
    return null;
  }
  return { texto: b.texto, fecha: b.fecha };
}

/** El texto guardado, o null. */
export function leerBorrador(clave, ahora = Date.now()) {
  return leerBorradorCompleto(clave, ahora)?.texto ?? null;
}

export function borrarBorrador(clave) {
  try { almacen()?.removeItem(clave); } catch { /* sin almacenamiento */ }
}

/** Borra todos los borradores de `userId` (al salir a propósito; no al vencer la sesión: ahí sirven). */
export function borrarBorradoresDe(userId) {
  const prefijo = `${PREFIJO}${userId}.`;
  try {
    const a = almacen();
    if (!a) return;
    const claves = [];
    for (let i = 0; i < a.length; i++) {
      const k = a.key(i);
      if (k?.startsWith(prefijo)) claves.push(k);
    }
    for (const k of claves) borrarBorrador(k);
  } catch { /* sin almacenamiento */ }
}

/** Saca los borradores vencidos o rotos de todos los usuarios y tarjetas. */
export function purgarBorradores(ahora = Date.now()) {
  try {
    const a = almacen();
    if (!a) return;
    const claves = [];
    for (let i = 0; i < a.length; i++) {
      const k = a.key(i);
      if (k?.startsWith(PREFIJO)) claves.push(k);
    }
    for (const k of claves) leerBorradorCompleto(k, ahora);
  } catch { /* sin almacenamiento */ }
}

// ---------- editores abiertos ----------
// Además del borrador guardado, cada editor abierto se anota acá con una función que dice si tiene cambios sin
// guardar: así "Recargar" (versión nueva, pwa/registro.js) pregunta antes de tirar lo que se está escribiendo.

const ediciones = new Set();

/** Anota un editor abierto; `hayCambios()` dice si tiene algo sin guardar. Devuelve la función que lo da de baja. */
export function registrarEdicion(hayCambios) {
  ediciones.add(hayCambios);
  return () => { ediciones.delete(hayCambios); };
}

/** ¿Algún editor abierto tiene cambios sin guardar? */
export function hayEdicionesSinGuardar() {
  for (const hayCambios of ediciones) {
    try { if (hayCambios()) return true; } catch { /* un editor roto no frena la pregunta */ }
  }
  return false;
}
