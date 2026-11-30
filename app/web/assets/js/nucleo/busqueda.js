// Búsqueda global: lógica pura sobre GET /api/search (ruling P19). El servidor busca en nombre y descripción de
// tarjetas (listas activas, cerradas y de archivo) y en nombre de tableros que el usuario ve; no busca comentarios
// ni espacios. Los espacios se filtran acá, sobre los que ya están en el store.
// Respuesta: {items: {cards, boards}, included: {lists, boards, projects}}. `q` de 2 a 128 caracteres, `limit` 1 a 50.

export const MIN_CONSULTA = 2;
export const MAX_CONSULTA = 128;
export const LIMITE_MAXIMO = 50;
export const LIMITE_DEFECTO = 20;

const sinAcentos = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

/** ¿Vale la pena (y se puede) consultar? Las consultas de menos de 2 caracteres dan 400 en el servidor. */
export function consultaValida(q) {
  const n = String(q ?? '').trim().length;
  return n >= MIN_CONSULTA && n <= MAX_CONSULTA;
}

/** Ruta de la consulta, con `q` codificada y `limit` entre 1 y 50. */
export function urlBusqueda(q, limite = LIMITE_DEFECTO) {
  const n = Math.min(LIMITE_MAXIMO, Math.max(1, Math.trunc(Number(limite)) || LIMITE_DEFECTO));
  return `/api/search?q=${encodeURIComponent(String(q ?? '').trim())}&limit=${n}`;
}

/** Espacios cuyo nombre contiene todas las palabras de `q` (sin acentos ni mayúsculas). */
export function espaciosQue(proyectos, q) {
  const palabras = sinAcentos(q).split(/\s+/).filter(Boolean);
  if (!palabras.length) return [];
  return [...(proyectos ?? [])].filter((p) => {
    const nombre = sinAcentos(p.name);
    return palabras.every((w) => nombre.includes(w));
  });
}

/**
 * Agrupa la respuesta: {tarjetas: [{card, board, list, proyecto, archivada}], tableros: [{board, proyecto}],
 * espacios: project[], comentarios: []}. Lo que no se puede ubicar (tablero o espacio ausentes de `included`) se
 * descarta; una tarjeta cuya lista no vino se muestra igual, sin lista. `opciones`: {q, proyectos} para los espacios.
 */
export function normalizarBusqueda(respuesta, { q = '', proyectos = [] } = {}) {
  const inc = respuesta?.included ?? {};
  const porId = (xs) => new Map((xs ?? []).map((x) => [String(x.id), x]));
  const boards = porId(inc.boards);
  const listas = porId(inc.lists);
  const espacios = porId(inc.projects);

  const tarjetas = [];
  for (const card of respuesta?.items?.cards ?? []) {
    const board = boards.get(String(card.boardId));
    if (!board) continue;
    const proyecto = espacios.get(String(board.projectId));
    if (!proyecto) continue;
    const list = listas.get(String(card.listId)) ?? null;
    tarjetas.push({ card, board, list, proyecto, archivada: list?.type === 'archive' });
  }

  const tableros = [];
  for (const b of respuesta?.items?.boards ?? []) {
    const board = boards.get(String(b.id)) ?? null;
    const proyecto = board ? espacios.get(String(board.projectId)) : null;
    if (board && proyecto) tableros.push({ board, proyecto });
  }

  return { tarjetas, tableros, espacios: espaciosQue(proyectos, q), comentarios: [] };
}

/** Deja sólo lo del espacio (`proyectoId`) y/o del tablero (`boardId`). Los espacios sólo se filtran por su id. */
export function filtrarBusqueda(res, { proyectoId = null, boardId = null } = {}) {
  const p = proyectoId == null || proyectoId === '' ? null : String(proyectoId);
  const b = boardId == null || boardId === '' ? null : String(boardId);
  const cumple = (board) => (!p || String(board.projectId) === p) && (!b || String(board.id) === b);
  return {
    tarjetas: res.tarjetas.filter((x) => cumple(x.board)),
    tableros: res.tableros.filter((x) => cumple(x.board)),
    espacios: res.espacios.filter((e) => !b && (!p || String(e.id) === p)),
    comentarios: res.comentarios,
  };
}

/** Fragmento de una línea de `texto` (de a lo sumo `max` caracteres, más "…") alrededor de la primera palabra de `q`. */
export function recortar(texto, q = '', max = 120) {
  const plano = String(texto ?? '').replace(/\s+/g, ' ').trim();
  if (plano.length <= max) return plano;
  // Se busca sin acentos ni mayúsculas; `donde[k]` = posición en `plano` del carácter k del texto normalizado.
  let baja = '';
  const donde = [];
  [...plano].reduce((pos, c) => {
    const n = sinAcentos(c);
    for (let k = 0; k < n.length; k++) donde.push(pos);
    baja += n;
    return pos + c.length;
  }, 0);
  let i = -1;
  for (const w of sinAcentos(q).split(/\s+/).filter(Boolean)) {
    const k = baja.indexOf(w);
    if (k >= 0) { i = donde[k]; break; }
  }
  const desde = i < 0 ? 0 : Math.max(0, i - Math.floor(max / 3));
  const hasta = Math.min(plano.length, desde + max);
  return `${desde > 0 ? '…' : ''}${plano.slice(desde, hasta).trim()}${hasta < plano.length ? '…' : ''}`;
}
