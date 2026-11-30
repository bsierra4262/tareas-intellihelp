// Tableros abiertos hace poco, por usuario, en localStorage (sólo ids: nada sensible). Si el navegador no deja
// usar localStorage (modo privado, cuota), se sigue sin recientes.

const MAX = 8;
let clave = 'tareas.recientes.anonimo';

export function iniciarRecientes(userId) {
  clave = `tareas.recientes.${userId}`;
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
