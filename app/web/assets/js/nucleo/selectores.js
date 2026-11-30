// Lecturas derivadas del store. Funciones puras sobre `estado` (el objeto de Maps de store.js).

const HORA = 3600e3;
const DIA = 24 * HORA;

const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);

/** Compara ids numéricos en texto (BIGINT) sin perder precisión. */
function compararId(a, b) {
  const x = String(a);
  const y = String(b);
  return x.length - y.length || (x < y ? -1 : x > y ? 1 : 0);
}

/** Orden por `position` (null al final) y, a igualdad, por id. */
export function porPosicion(a, b) {
  const pa = a.position ?? Infinity;
  const pb = b.position ?? Infinity;
  return pa === pb ? compararId(a.id, b.id) : pa - pb;
}

/** Listas que se muestran en el tablero: `active` y `closed`, sin las archivadas (`xLists`), por posición. */
export function listasVisibles(estado, boardId) {
  return valores(estado, 'lists')
    .filter((l) => l.boardId === boardId && (l.type === 'active' || l.type === 'closed')
      && !estado.xLists?.get(l.id)?.archivedAt)
    .sort(porPosicion);
}

/** La lista de sistema `archive` o `trash` del tablero, o null. */
export function listaDeSistema(estado, boardId, tipo) {
  return valores(estado, 'lists').find((l) => l.boardId === boardId && l.type === tipo) ?? null;
}

export function tarjetasDeLista(estado, listId) {
  return valores(estado, 'cards').filter((c) => c.listId === listId).sort(porPosicion);
}

export function etiquetasDeTarjeta(estado, cardId) {
  return valores(estado, 'cardLabels')
    .filter((cl) => cl.cardId === cardId)
    .map((cl) => estado.labels?.get(cl.labelId))
    .filter(Boolean)
    .sort(porPosicion);
}

/** Usuarios miembros de la tarjeta, en el orden en que se sumaron. */
export function miembrosDeTarjeta(estado, cardId) {
  return valores(estado, 'cardMemberships')
    .filter((m) => m.cardId === cardId)
    .sort((a, b) => compararId(a.id, b.id))
    .map((m) => estado.users?.get(m.userId))
    .filter(Boolean);
}

export function progresoChecklists(estado, cardId) {
  const listas = new Set(valores(estado, 'taskLists').filter((tl) => tl.cardId === cardId).map((tl) => tl.id));
  let hechas = 0;
  let total = 0;
  for (const t of valores(estado, 'tasks')) {
    if (!listas.has(t.taskListId)) continue;
    total++;
    if (t.isCompleted) hechas++;
  }
  return { hechas, total };
}

/** 'hecho' | 'vencido' | 'pronto' (vence en 24 h o menos) | 'futuro' | null (sin vencimiento). */
export function estadoVencimiento(card, ahora = new Date()) {
  if (!card?.dueDate) return null;
  if (card.isDueCompleted) return 'hecho';
  const falta = new Date(card.dueDate).getTime() - ahora.getTime();
  if (falta < 0) return 'vencido';
  return falta <= DIA ? 'pronto' : 'futuro';
}

/** Edad de una tarjeta sin movimiento: 0 (< 7 días), 1 (7), 2 (14), 3 (28 o más). */
export function edadTarjeta(card, ahora = new Date()) {
  const ultima = Math.max(...[card?.createdAt, card?.updatedAt, card?.listChangedAt]
    .filter(Boolean).map((f) => new Date(f).getTime()));
  if (!Number.isFinite(ultima)) return 0;
  const dias = (ahora.getTime() - ultima) / DIA;
  return dias >= 28 ? 3 : dias >= 14 ? 2 : dias >= 7 ? 1 : 0;
}

/** La membresía del usuario en el tablero, o null. */
export function miMembresia(estado, boardId, userId) {
  return valores(estado, 'boardMemberships').find((m) => m.boardId === boardId && m.userId === userId) ?? null;
}
