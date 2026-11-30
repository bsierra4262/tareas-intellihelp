// Filtros del tablero (persona, etiqueta, vencimiento y texto). Viven en la URL (decisión 2 del plan):
// ?texto=…&miembros=yo,12&etiquetas=ninguna,34&vence=hoy&modo=o. Entre grupos siempre Y; dentro de un grupo
// (miembros, etiquetas), `modo`: 'y' (todas) u 'o' (cualquiera). Puro: se prueba en node.
import { mismoDia, inicioDeDia } from './fechas.js';

/** Claves de la query que son del filtro (el resto, p. ej. `vista`, no se toca). */
export const CLAVES_FILTRO = ['texto', 'miembros', 'etiquetas', 'vence', 'modo'];
export const VENCIMIENTOS = ['sin', 'vencidas', 'hoy', 'semana', 'mes', 'hechas', 'no_hechas'];
const MAX_TEXTO = 128;
const MAX_VALORES = 50; // por grupo (personas, etiquetas): una URL armada a mano no infla el filtro
const DIA = 24 * 3600 * 1000;

const valores = (estado, tipo) => (estado?.[tipo] ? [...estado[tipo].values()] : []);
const normalizar = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const lista = (v) => [...new Set(String(v ?? '').split(',').map((x) => x.trim()).filter(Boolean))].slice(0, MAX_VALORES);

/** Filtro sin nada. */
export function filtroVacio() {
  return { texto: '', miembros: [], etiquetas: [], vence: '', modo: 'y' };
}

/** Filtro desde la query (string con o sin `?`, URLSearchParams u objeto como `ruta.query`). Lo inválido se descarta. */
export function filtroDesdeQuery(query) {
  const p = query instanceof URLSearchParams ? query
    : typeof query === 'string' ? new URLSearchParams(query.replace(/^\?/, ''))
      : new URLSearchParams(Object.entries(query ?? {}).filter(([, v]) => typeof v === 'string'));
  const vence = p.get('vence') ?? '';
  return {
    texto: String(p.get('texto') ?? '').slice(0, MAX_TEXTO),
    miembros: lista(p.get('miembros')),
    etiquetas: lista(p.get('etiquetas')),
    vence: VENCIMIENTOS.includes(vence) ? vence : '',
    modo: p.get('modo') === 'o' ? 'o' : 'y',
  };
}

/** Query del filtro, sin `?` ('' si no hay nada). Las comas de las listas quedan legibles. */
export function filtroAQuery(f) {
  const partes = [];
  const par = (k, v) => partes.push(`${k}=${encodeURIComponent(v).replace(/%2C/gi, ',')}`);
  if (f.texto?.trim()) par('texto', f.texto.trim());
  if (f.miembros?.length) par('miembros', f.miembros.join(','));
  if (f.etiquetas?.length) par('etiquetas', f.etiquetas.join(','));
  if (f.vence) par('vence', f.vence);
  if (partes.length && f.modo === 'o') par('modo', 'o');
  return partes.join('&');
}

/** ¿Filtra algo? (`modo` solo no cuenta). */
export function hayFiltro(f) {
  return !!(f && (f.texto?.trim() || f.miembros?.length || f.etiquetas?.length || f.vence));
}

/** Agrega `valor` a la lista o lo saca si ya está (para los botones del filtro). */
export function alternarValor(lista, valor) {
  return lista.includes(valor) ? lista.filter((x) => x !== valor) : [...lista, valor];
}

/** URL de `path` con la query de `queryActual` (objeto) sin las claves del filtro, más el filtro `f`. */
export function conFiltro(path, queryActual, f) {
  const p = new URLSearchParams(Object.entries(queryActual ?? {}).filter(([k, v]) => !CLAVES_FILTRO.includes(k) && typeof v === 'string'));
  const resto = p.toString();
  const filtro = filtroAQuery(f);
  const q = [resto, filtro].filter(Boolean).join('&');
  return q ? `${path}?${q}` : path;
}

/**
 * Índice de miembros y etiquetas por tarjeta (ids), para no recorrer el store por cada tarjeta. Se arma una vez
 * por pintada; cumpleFiltro lo arma solo si no se lo pasan.
 */
export function indiceFiltro(estado) {
  const miembros = new Map();
  const etiquetas = new Map();
  const sumar = (mapa, k, v) => { const s = mapa.get(k); if (s) s.add(v); else mapa.set(k, new Set([v])); };
  for (const m of valores(estado, 'cardMemberships')) sumar(miembros, m.cardId, String(m.userId));
  for (const cl of valores(estado, 'cardLabels')) sumar(etiquetas, cl.cardId, String(cl.labelId));
  return { miembros, etiquetas };
}

/** ¿Pasa el grupo? `valores`: lo que pide el filtro; `tiene`: Set de la tarjeta; `vacio`: el valor "sin ninguno". */
function cumpleGrupo(pedidos, tiene, vacio, modo, traducir = (x) => x) {
  if (!pedidos.length) return true;
  const prueba = (v) => (v === vacio ? tiene.size === 0 : tiene.has(traducir(v)));
  return modo === 'o' ? pedidos.some(prueba) : pedidos.every(prueba);
}

function cumpleVence(card, vence, ahora) {
  if (!vence) return true;
  const due = card.dueDate ? new Date(card.dueDate) : null;
  if (vence === 'sin') return !due;
  if (!due || Number.isNaN(due.getTime())) return false;
  const hecha = !!card.isDueCompleted;
  switch (vence) {
    case 'vencidas': return !hecha && due.getTime() < ahora.getTime();
    case 'hoy': return mismoDia(due, ahora);
    case 'semana':
    case 'mes': {
      const desde = inicioDeDia(ahora).getTime();
      return due.getTime() >= desde && due.getTime() < desde + (vence === 'semana' ? 7 : 30) * DIA;
    }
    case 'hechas': return hecha;
    case 'no_hechas': return !hecha;
    default: return true;
  }
}

/**
 * ¿La tarjeta pasa el filtro? `ahora`: Date (vencimientos en la zona local); `yoId`: el usuario ('yo').
 * `indice` (de indiceFiltro) es opcional.
 */
export function cumpleFiltro(estado, card, f, ahora = new Date(), yoId = null, indice = null) {
  if (!hayFiltro(f)) return true;
  const palabras = normalizar(f.texto).split(/\s+/).filter(Boolean);
  if (palabras.length) {
    const texto = `${normalizar(card.name)}\n${normalizar(card.description)}`;
    if (!palabras.every((w) => texto.includes(w))) return false;
  }
  if (!cumpleVence(card, f.vence, ahora)) return false;
  if (!f.miembros.length && !f.etiquetas.length) return true;
  const ix = indice ?? indiceFiltro(estado);
  const vacio = new Set();
  if (!cumpleGrupo(f.miembros, ix.miembros.get(card.id) ?? vacio, 'ninguno', f.modo, (v) => (v === 'yo' ? String(yoId) : v))) return false;
  return cumpleGrupo(f.etiquetas, ix.etiquetas.get(card.id) ?? vacio, 'ninguna', f.modo);
}
