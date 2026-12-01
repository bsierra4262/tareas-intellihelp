// Carpetas de proyectos del lateral (GET /api/x/folders; en el store: `xFolders` y `xProjectFolders`, ésta indexada por
// projectId). Lógica pura: cómo se agrupan y ordenan los espacios, qué arranca plegado y qué recuerda cada navegador.
// Se usan como los espacios de trabajo del lateral de Trello: bloque con flechita, menú "…" y mover.
import { POS_GAP } from './posiciones.js';

const CLAVE_PLIEGUES = 'tareas.lateralPliegues';

const texto = (v) => String(v ?? '');
/** Ids numéricos como texto: más largo = más grande; si no, orden de texto. */
const compararIds = (a, b) => texto(a).length - texto(b).length || (texto(a) < texto(b) ? -1 : texto(a) > texto(b) ? 1 : 0);

/** Carpetas por posición; empate, por nombre. */
function porPosicionYNombre(a, b) {
  return (Number(a.position) || 0) - (Number(b.position) || 0)
    || texto(a.name).localeCompare(texto(b.name), undefined, { sensitivity: 'base' });
}

/** Espacios del más nuevo al más viejo (createdAt ISO; sin fecha, al final); empate, el id más alto primero. */
function masNuevoPrimero(a, b) {
  const fa = texto(a.proyecto.createdAt);
  const fb = texto(b.proyecto.createdAt);
  if (fa !== fb) return fa < fb ? 1 : -1;
  return compararIds(b.proyecto.id, a.proyecto.id);
}

/**
 * Agrupa los espacios del lateral (los de datosLateral, ya en su orden) en carpetas.
 * `carpetas` = [{id, name, position}], `ubicaciones` = [{projectId, folderId}], `administra` = puede administrar
 * carpetas (entonces ve también las vacías). Devuelve {carpetas: [{carpeta, espacios}], sueltos: espacios}.
 * Un proyecto en una carpeta que ya no está queda suelto.
 */
export function agruparLateral(espacios, { carpetas = [], ubicaciones = [], administra = false } = {}) {
  const porId = new Map(carpetas.map((c) => [texto(c.id), c]));
  const dondeEsta = new Map();
  for (const u of ubicaciones) if (porId.has(texto(u.folderId))) dondeEsta.set(texto(u.projectId), texto(u.folderId));
  const dentro = new Map(carpetas.map((c) => [texto(c.id), []]));
  const sueltos = [];
  for (const e of espacios) {
    const carpeta = dondeEsta.get(texto(e.proyecto.id));
    if (carpeta) dentro.get(carpeta).push(e);
    else sueltos.push(e);
  }
  const grupos = [...carpetas].sort(porPosicionYNombre)
    .map((carpeta) => ({ carpeta, espacios: dentro.get(texto(carpeta.id)).sort(masNuevoPrimero) }))
    .filter((g) => administra || g.espacios.length > 0);
  return { carpetas: grupos, sueltos };
}

/** Cómo arranca un bloque: las carpetas abiertas; dentro de una carpeta, sólo el primer proyecto (el más nuevo). */
export function plegadoPorDefecto(tipo, indice = 0) {
  return tipo === 'proyecto' ? indice > 0 : false;
}

/**
 * ¿El bloque `clave` ('c:<id>' carpeta, 'p:<id>' proyecto) se ve plegado? Lo que eligió el usuario gana; si no eligió,
 * el que tiene el tablero abierto se despliega; si no, `porDefecto`.
 */
export function estaPlegado(pliegues, clave, porDefecto, { contieneAbierto = false } = {}) {
  const elegido = pliegues?.[clave];
  if (typeof elegido === 'boolean') return elegido;
  return contieneAbierto ? false : porDefecto;
}

const almacenPorDefecto = () => { try { return globalThis.localStorage ?? null; } catch { return null; } };

/** Pliegues guardados en este navegador ({clave: bool}); roto o sin almacenamiento, {}. */
export function leerPliegues(almacen = almacenPorDefecto()) {
  try {
    const v = JSON.parse(almacen?.getItem(CLAVE_PLIEGUES) ?? '{}');
    return v && typeof v === 'object' && !Array.isArray(v) ? v : {};
  } catch {
    return {};
  }
}

/** Guarda los pliegues; sin almacenamiento no pasa nada. */
export function guardarPliegues(pliegues, almacen = almacenPorDefecto()) {
  try { almacen?.setItem(CLAVE_PLIEGUES, JSON.stringify(pliegues)); } catch { /* sin almacenamiento */ }
}

/**
 * Posición nueva para mover la carpeta `id` un lugar (`paso` -1 arriba, +1 abajo) dentro de `lista` (ya ordenada).
 * null si ya está en el borde o no está.
 */
export function posicionAlMover(lista, id, paso) {
  const i = lista.findIndex((c) => texto(c.id) === texto(id));
  const j = i + paso;
  if (i < 0 || j < 0 || j >= lista.length) return null;
  const pos = (k) => Number(lista[k]?.position);
  if (paso < 0) return j === 0 ? pos(0) / 2 : (pos(j - 1) + pos(j)) / 2;
  return j === lista.length - 1 ? pos(j) + POS_GAP : (pos(j) + pos(j + 1)) / 2;
}

/**
 * Qué carpetas hay que guardar ([{id, position}]) para mover `id` un lugar (`paso` -1 / +1) en `lista` (ya ordenada).
 * Normalmente una sola (posicionAlMover); si las posiciones están empatadas (o en 0) y el punto medio no la separa de
 * sus vecinas, se renumera todo en el orden nuevo y van sólo las que cambian. [] si no se puede mover.
 */
export function cambiosAlMover(lista, id, paso) {
  const pos = posicionAlMover(lista, id, paso);
  if (pos === null) return [];
  const i = lista.findIndex((c) => texto(c.id) === texto(id));
  const j = i + paso;
  const p = (k) => (k < 0 || k >= lista.length ? null : Number(lista[k].position));
  const [antes, despues] = paso < 0 ? [p(j - 1), p(j)] : [p(j), p(j + 1)];
  if ((antes === null || pos > antes) && (despues === null || pos < despues)) return [{ id: lista[i].id, position: pos }];
  const orden = [...lista];
  [orden[i], orden[j]] = [orden[j], orden[i]];
  return orden.map((c, k) => ({ id: c.id, position: (k + 1) * POS_GAP }))
    .filter((c, k) => Number(orden[k].position) !== c.position);
}

/** Los pliegues sin las claves de carpetas o proyectos que ya no están (así no crecen para siempre). */
export function podarPliegues(pliegues, idsCarpetas, idsProyectos) {
  const carpetas = new Set([...idsCarpetas].map(texto));
  const proyectos = new Set([...idsProyectos].map(texto));
  return Object.fromEntries(Object.entries(pliegues ?? {}).filter(([k]) => (k.startsWith('c:') && carpetas.has(k.slice(2)))
    || (k.startsWith('p:') && proyectos.has(k.slice(2)))));
}

/** ¿Puede cambiar de carpeta el proyecto? Manager del proyecto, o admin si es compartido (como el servidor). */
export function puedeMoverProyecto(proyecto, managers, usuario) {
  if (managers.some((pm) => texto(pm.projectId) === texto(proyecto.id) && texto(pm.userId) === texto(usuario.id))) return true;
  return usuario.role === 'admin' && proyecto.ownerProjectManagerId == null;
}

/** ¿Puede crear, renombrar, ordenar y borrar carpetas? */
export function administraCarpetas(usuario) {
  return usuario?.role === 'admin' || usuario?.role === 'projectOwner';
}
