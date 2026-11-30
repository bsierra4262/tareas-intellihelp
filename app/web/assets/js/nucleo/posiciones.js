// Posiciones de listas, tarjetas, etiquetas y tareas: números con huecos (como Planka), así mover algo
// cambia una sola fila. El servidor renumera cuando los huecos se agotan.

export const POS_GAP = 65536;

/** Posición entre dos vecinas; `null` = no hay vecina de ese lado. */
export function posicionEntre(antes, despues) {
  if (antes == null && despues == null) return POS_GAP;
  if (antes == null) return despues / 2;
  if (despues == null) return antes + POS_GAP;
  return (antes + despues) / 2;
}

/** Posición para que un elemento nuevo quede en `indice` dentro de `posiciones` (ordenadas, sin el elemento). */
export function posicionParaIndice(posiciones, indice) {
  return posicionEntre(posiciones[indice - 1] ?? null, posiciones[indice] ?? null);
}
