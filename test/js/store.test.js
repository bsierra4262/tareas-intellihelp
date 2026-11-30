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
