import { test } from 'node:test';
import assert from 'node:assert/strict';
import { iniciarIdioma, t } from '../../app/web/assets/js/nucleo/i18n.js';
import { textoAccion, mezclarActividad, compararRecientes } from '../../app/web/assets/js/pantallas/tarjeta/actividad.js';

const estado = {
  users: new Map([['8', { id: '8', name: 'Ana Pérez' }]]),
  lists: new Map([['30', { id: '30', name: 'Hecho (renombrada)' }]]),
};

test('moveCard: de una lista a otra, en es y en en', () => {
  const accion = { type: 'moveCard', data: { fromList: { name: 'A' }, toList: { name: 'B' } } };
  iniciarIdioma('es');
  assert.equal(textoAccion(accion, estado, t), 'movió esta tarjeta de A a B');
  iniciarIdioma('en');
  assert.equal(textoAccion(accion, estado, t), 'moved this card from A to B');
  iniciarIdioma('es');
});

test('tipo desconocido o datos rotos: texto genérico, no tira', () => {
  iniciarIdioma('es');
  assert.equal(textoAccion({ type: 'otraCosa', data: {} }, estado, t), 'hizo un cambio en esta tarjeta');
  assert.doesNotThrow(() => textoAccion({ type: 'moveCard', data: null }, estado, t));
  assert.doesNotThrow(() => textoAccion({}, {}, t));
  assert.equal(textoAccion({ type: 'moveCard', data: null }, estado, t), 'movió esta tarjeta de … a …');
});

test('createCard, miembros y tareas', () => {
  iniciarIdioma('es');
  assert.equal(textoAccion({ type: 'createCard', data: { list: { name: 'Entrada' } } }, estado, t), 'agregó esta tarjeta a Entrada');
  assert.equal(textoAccion({ type: 'addMemberToCard', userId: '1', data: { user: { id: '8', name: 'Ana' } } }, estado, t),
    'agregó a Ana Pérez a esta tarjeta');
  assert.equal(textoAccion({ type: 'addMemberToCard', userId: '8', data: { user: { id: '8', name: 'Ana' } } }, estado, t),
    'se unió a esta tarjeta');
  assert.equal(textoAccion({ type: 'removeMemberFromCard', userId: '1', data: { user: { id: '99', name: 'Otro' } } }, estado, t),
    'sacó a Otro de esta tarjeta');
  assert.equal(textoAccion({ type: 'removeMemberFromCard', userId: '8', data: { user: { id: '8' } } }, estado, t),
    'dejó esta tarjeta');
  assert.equal(textoAccion({ type: 'completeTask', data: { task: { name: 'Configurar SPF' } } }, estado, t), 'completó «Configurar SPF»');
  assert.equal(textoAccion({ type: 'uncompleteTask', data: { task: { name: 'x' } } }, estado, t), 'marcó «x» como no hecha');
  iniciarIdioma('en');
  assert.equal(textoAccion({ type: 'createCard', data: { list: { name: 'Inbox' } } }, estado, t), 'added this card to Inbox');
  assert.equal(textoAccion({ type: 'completeTask', data: { task: { name: 'SPF' } } }, estado, t), 'completed “SPF”');
  iniciarIdioma('es');
});

test('listas de sistema sin nombre: archivo y papelera', () => {
  iniciarIdioma('es');
  const accion = { type: 'moveCard', data: { fromList: { type: 'active', name: 'A' }, toList: { type: 'archive', name: null } } };
  assert.equal(textoAccion(accion, estado, t), 'movió esta tarjeta de A a Archivo');
  const papelera = { type: 'moveCard', data: { fromList: { id: '30', type: 'active', name: null }, toList: { type: 'trash' } } };
  assert.equal(textoAccion(papelera, estado, t), 'movió esta tarjeta de Hecho (renombrada) a Papelera');
});

test('compararRecientes: más nuevo primero; empate por id numérico', () => {
  const a = { id: '9', createdAt: '2026-11-30T10:00:00.000Z' };
  const b = { id: '10', createdAt: '2026-11-30T10:00:00.000Z' };
  const c = { id: '5', createdAt: '2026-11-30T11:00:00.000Z' };
  assert.deepEqual([a, b, c].sort(compararRecientes).map((x) => x.id), ['5', '10', '9']);
});

test('mezclarActividad: por fecha y sin huecos de lo que falta cargar', () => {
  const com = [
    { id: '1', createdAt: '2026-11-01T00:00:00.000Z' },
    { id: '3', createdAt: '2026-11-20T00:00:00.000Z' },
  ];
  const acc = [
    { id: '2', createdAt: '2026-11-10T00:00:00.000Z' },
    { id: '4', createdAt: '2026-11-25T00:00:00.000Z' },
  ];
  // Todo cargado: los cuatro, más nuevos primero, con su clase.
  const todo = mezclarActividad(com, acc, { masComentarios: false, masAcciones: false });
  assert.deepEqual(todo.map((x) => `${x.clase}:${x.item.id}`), ['accion:4', 'comentario:3', 'accion:2', 'comentario:1']);
  // Las acciones tienen más páginas: no se muestra nada más viejo que la última acción cargada (2026-11-10).
  const corte = mezclarActividad(com, acc, { masComentarios: false, masAcciones: true });
  assert.deepEqual(corte.map((x) => x.item.id), ['4', '3', '2']);
  // Sin acciones (detalles ocultos): sólo comentarios.
  assert.deepEqual(mezclarActividad(com, null, { masComentarios: true }).map((x) => x.item.id), ['3', '1']);
});
