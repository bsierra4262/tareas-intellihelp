// Qué puede hacer el usuario en un tablero. Mismas reglas que app/web/app/permisos.php (ruling P16):
// - ver: manager del proyecto, miembro del tablero, o admin si el proyecto es compartido (sin dueño);
// - editar: sólo la membresía `editor` (ni admin ni manager editan sin ser miembros);
// - comentar: editor, o viewer con `canComment`;
// - administrar (miembros, ajustes del tablero): manager del proyecto.
// Ojo: `ver` y `administrar` dependen de que `projectManagers` esté cargado en el store (GET /api/boards/:id no lo
// trae; viene de GET /api/projects). Una pantalla de tablero abierta directo debe cargar también los proyectos,
// si no un manager sin membresía se ve como "sin acceso".
import { miMembresia } from './selectores.js';

const NADA = Object.freeze({ ver: false, editar: false, comentar: false, administrar: false });

export function capacidades(estado, boardId, usuario) {
  const board = estado.boards?.get(boardId);
  if (!board || !usuario) return { ...NADA };
  const proyecto = estado.projects?.get(board.projectId);
  const esManager = [...(estado.projectManagers?.values() ?? [])]
    .some((pm) => pm.projectId === board.projectId && pm.userId === usuario.id);
  const m = miMembresia(estado, boardId, usuario.id);
  const adminCompartido = usuario.role === 'admin' && !!proyecto && proyecto.ownerProjectManagerId == null;
  const editar = m?.role === 'editor';
  return {
    ver: esManager || !!m || adminCompartido,
    editar,
    comentar: editar || (m?.role === 'viewer' && !!m.canComment),
    administrar: esManager,
  };
}
