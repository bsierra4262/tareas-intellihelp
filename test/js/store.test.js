import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';

const fixture = () => JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8'));
const tick = () => new Promise((r) => setTimeout(r, 0));

test('aplicar carga el item principal y todo el included', () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  assert.equal(s.estado.lists.size, 3);
  assert.equal(s.estado.cards.size, 6);
  assert.equal(s.estado.boards.get('10').name, 'Tablero de prueba');
  assert.equal(s.estado.tasks.size, 3);
  assert.equal(s.estado.users.size, 2);
  for (const tipo of ['xBoards', 'xLists', 'xCards', 'xTasks', 'xCustomFields', 'stars', 'votes', 'mirrors',
    'notifications', 'comments', 'actions', 'preferences', 'projectManagers']) {
    assert.ok(s.estado[tipo] instanceof Map, `falta el tipo ${tipo}`);
  }
});

test('aplicar con items (lista) y tipo desconocido en included', () => {
  const s = crearStore();
  s.aplicar({ items: [{ id: '1', isRead: false }, { id: '2', isRead: false }], included: { cosasNuevas: [{ id: '9' }] } },
    'notifications');
  assert.equal(s.estado.notifications.size, 2);
  assert.equal(s.estado.cosasNuevas.get('9').id, '9');
});

test('suscribir avisa una sola vez por lote', async () => {
  const s = crearStore();
  let avisos = 0;
  const desuscribir = s.suscribir(() => { avisos++; });
  s.lote(() => {
    s.upsert('cards', { id: '1', name: 'a' });
    s.upsert('cards', { id: '2', name: 'b' });
    s.upsert('cards', { id: '3', name: 'c' });
  });
  await tick();
  assert.equal(avisos, 1);
  s.quitar('cards', '1');
  await tick();
  assert.equal(avisos, 2);
  desuscribir();
  s.upsert('cards', { id: '4' });
  await tick();
  assert.equal(avisos, 2);
});

test('optimista con promesa rechazada revierte y libera', async () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  const antes = s.estado.cards.get('30');
  let rechazar;
  const p = s.optimista('cards', '30', { name: 'Cambiado' }, new Promise((_, r) => { rechazar = r; }));
  assert.equal(s.estado.cards.get('30').name, 'Cambiado');
  assert.equal(s.esPendiente('cards', '30'), true);
  rechazar(new Error('falló'));
  await assert.rejects(p, /falló/);
  assert.deepEqual(s.estado.cards.get('30'), antes);
  assert.equal(s.esPendiente('cards', '30'), false);
});

test('optimista con promesa cumplida deja el cambio', async () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  const r = await s.optimista('cards', '30', { position: 1 }, Promise.resolve({ item: { id: '30' } }));
  assert.deepEqual(r, { item: { id: '30' } });
  assert.equal(s.estado.cards.get('30').position, 1);
  assert.equal(s.estado.cards.get('30').name, 'Preparar presupuesto');
  assert.equal(s.esPendiente('cards', '30'), false);
});

test('pendientes se cuentan: dos escrituras sobre la misma entidad', () => {
  const s = crearStore();
  s.marcarPendiente('cards', '1');
  s.marcarPendiente('cards', '1');
  s.liberarPendiente('cards', '1');
  assert.equal(s.esPendiente('cards', '1'), true);
  s.liberarPendiente('cards', '1');
  assert.equal(s.esPendiente('cards', '1'), false);
});

/** Promesa con sus funciones de resolver/rechazar a mano. */
function diferida() {
  let ok;
  let falla;
  const promesa = new Promise((a, b) => { ok = a; falla = b; });
  return { promesa, ok, falla };
}
const nombre = (s) => s.estado.cards.get('30')?.name;
const pos = (s) => s.estado.cards.get('30')?.position;

test('dos escrituras: falla la primera, se cumple la segunda', async () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  const a = diferida();
  const b = diferida();
  const pa = s.optimista('cards', '30', { name: 'A' }, a.promesa);
  const pb = s.optimista('cards', '30', { position: 7 }, b.promesa);
  a.falla(new Error('A'));
  await assert.rejects(pa);
  assert.equal(nombre(s), 'Preparar presupuesto');
  assert.equal(pos(s), 7, 'el parche de B sigue');
  assert.equal(s.esPendiente('cards', '30'), true);
  b.ok({});
  await pb;
  assert.equal(pos(s), 7);
  assert.equal(nombre(s), 'Preparar presupuesto');
  assert.equal(s.esPendiente('cards', '30'), false);
});

test('dos escrituras: fallan las dos', async () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  const antes = s.estado.cards.get('30');
  const a = diferida();
  const b = diferida();
  const pa = s.optimista('cards', '30', { name: 'A' }, a.promesa);
  const pb = s.optimista('cards', '30', { name: 'B' }, b.promesa);
  a.falla(new Error('A'));
  await assert.rejects(pa);
  assert.equal(nombre(s), 'B');
  b.falla(new Error('B'));
  await assert.rejects(pb);
  assert.deepEqual(s.estado.cards.get('30'), antes);
  assert.equal(s.esPendiente('cards', '30'), false);
});

test('dos escrituras: se cumple la primera, falla la segunda', async () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  const a = diferida();
  const b = diferida();
  const pa = s.optimista('cards', '30', { name: 'A' }, a.promesa);
  const pb = s.optimista('cards', '30', { name: 'B', position: 9 }, b.promesa);
  a.ok({});
  await pa;
  assert.equal(nombre(s), 'B');
  b.falla(new Error('B'));
  await assert.rejects(pb);
  assert.equal(nombre(s), 'A');
  assert.equal(pos(s), 65536);
  assert.equal(s.esPendiente('cards', '30'), false);
});

test('cambio remoto durante una escritura: queda en la base y el parche encima', async () => {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  const a = diferida();
  const pa = s.optimista('cards', '30', { position: 1 }, a.promesa);
  s.upsert('cards', { ...s.estado.cards.get('30'), position: 65536, name: 'Remoto' });
  assert.equal(nombre(s), 'Remoto');
  assert.equal(pos(s), 1, 'el parche en vuelo sigue arriba');
  a.falla(new Error('A'));
  await assert.rejects(pa);
  assert.equal(nombre(s), 'Remoto', 'revertir no pisa lo que llegó de afuera');
  assert.equal(pos(s), 65536);
});

test('optimista sobre una entidad nueva que falla la quita', async () => {
  const s = crearStore();
  await assert.rejects(s.optimista('cards', 'nueva', { name: 'x' }, Promise.reject(new Error('no'))));
  assert.equal(s.estado.cards.has('nueva'), false);
  assert.equal(s.esPendiente('cards', 'nueva'), false);
});
