// Actividad de la tarjeta: el texto de cada acción que registra el servidor (registrar_accion: createCard, moveCard,
// addMemberToCard, removeMemberFromCard, completeTask, uncompleteTask) y la mezcla de comentarios y acciones por
// fecha para "Mostrar detalles" (la sección vive en comentarios.js). Las acciones se piden por páginas de 50
// (GET /api/cards/:id/actions?beforeId=) y quedan en el store (`actions`), donde también llegan las nuevas por /changes.
// Lo puro (textoAccion, compararRecientes, mezclarActividad) se prueba en node.
import { h } from '../../nucleo/dom.js';
import { t as traducir } from '../../nucleo/i18n.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { avatar } from '../../componentes/avatar.js';

const valores = (estado, tipo) => (estado?.[tipo] ? [...estado[tipo].values()] : []);
const nombreDe = (u) => u?.name || u?.username || '';
const texto = (v) => (typeof v === 'string' && v.trim() ? v : null);

/** Nombre de una lista guardada en la acción ({id, type, name}): el guardado, el actual o el de la lista de sistema. */
function nombreLista(lista, estado, t) {
  if (!lista || typeof lista !== 'object') return t('actividad.sinNombre');
  if (texto(lista.name)) return lista.name;
  if (lista.type === 'archive') return t('actividad.listaArchivo');
  if (lista.type === 'trash') return t('actividad.listaPapelera');
  return texto(estado?.lists?.get?.(String(lista.id))?.name) ?? t('actividad.sinNombre');
}

/** Nombre de un usuario guardado en la acción ({id, name}): el actual del store si está, si no el guardado. */
function nombreUsuario(usuario, estado, t) {
  const actual = usuario?.id != null ? estado?.users?.get?.(String(usuario.id)) : null;
  return texto(nombreDe(actual)) ?? texto(usuario?.name) ?? t('actividad.alguien');
}

/**
 * Lo que hizo quien registró la acción, sin su nombre ("movió esta tarjeta de A a B"). `t` es el traductor (el de
 * i18n.js). Un tipo desconocido o datos rotos dan un texto genérico; nunca tira. Pura.
 */
export function textoAccion(accion, estado, t = traducir) {
  const data = accion?.data && typeof accion.data === 'object' ? accion.data : {};
  const actor = accion?.userId != null ? String(accion.userId) : null;
  const tarea = () => texto(data.task?.name) ?? t('actividad.sinNombre');
  switch (accion?.type) {
    case 'createCard':
      return t('actividad.crear', { lista: nombreLista(data.list, estado, t) });
    case 'moveCard':
      return t('actividad.mover', { desde: nombreLista(data.fromList, estado, t), hasta: nombreLista(data.toList, estado, t) });
    case 'addMemberToCard':
      if (actor != null && String(data.user?.id) === actor) return t('actividad.unirse');
      return t('actividad.agregarMiembro', { usuario: nombreUsuario(data.user, estado, t) });
    case 'removeMemberFromCard':
      if (actor != null && String(data.user?.id) === actor) return t('actividad.salir');
      return t('actividad.sacarMiembro', { usuario: nombreUsuario(data.user, estado, t) });
    case 'completeTask':
      return t('actividad.completar', { tarea: tarea() });
    case 'uncompleteTask':
      return t('actividad.descompletar', { tarea: tarea() });
    default:
      return t('actividad.generica');
  }
}

/** Orden de la actividad: más nuevo primero (createdAt, y a igual fecha el id más alto). Para Array#sort. Pura. */
export function compararRecientes(a, b) {
  const fa = String(a.createdAt ?? '');
  const fb = String(b.createdAt ?? '');
  if (fa !== fb) return fa < fb ? 1 : -1;
  const ia = String(a.id);
  const ib = String(b.id);
  if (ia.length !== ib.length) return ib.length - ia.length; // ids numéricos como texto
  return ia < ib ? 1 : ia > ib ? -1 : 0;
}

/**
 * Comentarios y acciones (o sólo comentarios si `acciones` es null) en una lista `{clase, item}`, más nuevos primero.
 * Si una de las dos tiene más páginas sin cargar, no se muestra nada más viejo que lo último cargado de esa: si no,
 * quedarían huecos (comentarios de marzo sin las acciones de marzo). Pura.
 */
export function mezclarActividad(comentarios, acciones, { masComentarios = false, masAcciones = false } = {}) {
  const com = [...comentarios].sort(compararRecientes);
  const acc = acciones ? [...acciones].sort(compararRecientes) : null;
  let corte = null; // el ítem más viejo que todavía se muestra
  const ajustar = (lista, mas) => {
    if (!mas || !lista?.length) return;
    const ultimo = lista.at(-1);
    if (!corte || compararRecientes(ultimo, corte) < 0) corte = ultimo;
  };
  if (acc) {
    ajustar(com, masComentarios);
    ajustar(acc, masAcciones);
  }
  const todo = [
    ...com.map((item) => ({ clase: 'comentario', item })),
    ...(acc ?? []).map((item) => ({ clase: 'accion', item })),
  ].sort((a, b) => compararRecientes(a.item, b.item));
  return corte ? todo.filter((x) => compararRecientes(x.item, corte) <= 0) : todo;
}

/** Acciones de la tarjeta que hay en el store. */
export function accionesDeTarjeta(estado, cardId) {
  return valores(estado, 'actions').filter((a) => String(a.cardId) === String(cardId));
}

/** Fecha de un ítem de actividad: relativa, con la completa en el title y en datetime. */
export function fechaActividad(iso) {
  return h('time', { class: 'actividad__fecha', dateTime: iso ?? '', title: formatearFecha(iso, 'larga') }, formatearFecha(iso, 'relativa'));
}

/** Fila de una acción: avatar, quién y qué hizo, y cuándo. */
export function filaAccion(accion, estado) {
  const usuario = accion.userId != null ? estado.users?.get(String(accion.userId)) : null;
  const nombre = nombreDe(usuario) || traducir('actividad.alguien');
  return h('li', { class: 'actividad__item actividad__item--accion', 'data-action-id': accion.id },
    h('span', { class: 'actividad__avatar' }, avatar(usuario ?? { id: accion.userId, name: nombre }, { tamano: 'chico' })),
    h('p', { class: 'actividad__accion' },
      h('strong', { class: 'actividad__autor' }, nombre), ' ', textoAccion(accion, estado), ' ',
      fechaActividad(accion.createdAt)));
}
