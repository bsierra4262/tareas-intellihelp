// Tableros abiertos hace poco, por usuario, en localStorage (sólo ids: nada sensible), y la última vista elegida en
// cada tablero (Task 21). Si el navegador no deja usar localStorage (modo privado, cuota), se sigue sin recordar.

const MAX = 8;
const MAX_VISTAS = 200;
let clave = 'tareas.recientes.anonimo';
let claveVistas = 'tareas.vistas.anonimo';

export function iniciarRecientes(userId) {
  clave = `tareas.recientes.${userId}`;
  claveVistas = `tareas.vistas.${userId}`;
}

/** Ids de tablero, el más reciente primero (máx. 8). */
export function recientes() {
  try {
    const v = JSON.parse(localStorage.getItem(clave) ?? '[]');
    return Array.isArray(v) ? v.filter((id) => typeof id === 'string').slice(0, MAX) : [];
  } catch {
    return [];
  }
}

export function anotarReciente(boardId) {
  const id = String(boardId);
  const lista = [id, ...recientes().filter((x) => x !== id)].slice(0, MAX);
  try {
    localStorage.setItem(clave, JSON.stringify(lista));
  } catch { /* sin almacenamiento: no pasa nada */ }
}

/** [[boardId, vista], …], la usada hace más tiempo primero (un arreglo: las claves numéricas de un objeto no guardan el orden). */
function vistas() {
  try {
    const v = JSON.parse(localStorage.getItem(claveVistas) ?? '[]');
    return Array.isArray(v) ? v.filter((x) => Array.isArray(x) && typeof x[0] === 'string' && typeof x[1] === 'string') : [];
  } catch {
    return [];
  }
}

/** La última vista (`kanban`, `calendario`…) elegida en el tablero, o null. */
export function vistaRecordada(boardId) {
  const id = String(boardId);
  const v = vistas().find((x) => x[0] === id)?.[1];
  return typeof v === 'string' && /^[a-z]{1,20}$/.test(v) ? v : null;
}

/** Recuerda la vista del tablero (las de los tableros usados hace más tiempo se olvidan pasadas las 200). */
export function recordarVista(boardId, vista) {
  const id = String(boardId);
  const todas = vistas();
  if (todas.at(-1)?.[0] === id && todas.at(-1)?.[1] === vista) return;
  const nuevas = [...todas.filter((x) => x[0] !== id), [id, String(vista)]].slice(-MAX_VISTAS);
  try {
    localStorage.setItem(claveVistas, JSON.stringify(nuevas));
  } catch { /* sin almacenamiento: no pasa nada */ }
}
