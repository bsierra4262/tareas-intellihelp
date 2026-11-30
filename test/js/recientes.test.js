import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { iniciarRecientes, anotarReciente, recientes, vistaRecordada, recordarVista } from '../../app/web/assets/js/nucleo/recientes.js';

/** localStorage falso en memoria. */
function almacen() {
  const datos = new Map();
  return {
    datos,
    getItem: (k) => (datos.has(k) ? datos.get(k) : null),
    setItem: (k, v) => { datos.set(k, String(v)); },
  };
}

beforeEach(() => {
  globalThis.localStorage = almacen();
  iniciarRecientes('7');
});

test('el más reciente primero, sin repetir, máximo 8', () => {
  for (const id of ['1', '2', '3', '2']) anotarReciente(id);
  assert.deepEqual(recientes(), ['2', '3', '1']);
  for (let i = 10; i < 20; i++) anotarReciente(String(i));
  assert.equal(recientes().length, 8);
  assert.equal(recientes()[0], '19');
});

test('la clave es por usuario', () => {
  anotarReciente(5);
  assert.deepEqual([...localStorage.datos.keys()], ['tareas.recientes.7']);
  iniciarRecientes('8');
  assert.deepEqual(recientes(), []);
});

test('datos rotos o sin localStorage: lista vacía y sin errores', () => {
  localStorage.setItem('tareas.recientes.7', '{no es json');
  assert.deepEqual(recientes(), []);
  localStorage.setItem('tareas.recientes.7', JSON.stringify(['1', 2, null]));
  assert.deepEqual(recientes(), ['1']);
  globalThis.localStorage = { getItem() { throw new Error('bloqueado'); }, setItem() { throw new Error('bloqueado'); } };
  assert.deepEqual(recientes(), []);
  assert.doesNotThrow(() => anotarReciente('1'));
});

test('vista recordada por tablero y por usuario (Task 21)', () => {
  assert.equal(vistaRecordada('5'), null);
  recordarVista('5', 'calendario');
  recordarVista(6, 'tabla');
  assert.equal(vistaRecordada(5), 'calendario');
  assert.equal(vistaRecordada('6'), 'tabla');
  recordarVista('5', 'kanban');
  assert.equal(vistaRecordada('5'), 'kanban');
  assert.ok(localStorage.datos.has('tareas.vistas.7'));
  iniciarRecientes('8');
  assert.equal(vistaRecordada('5'), null);
  // Basura en el almacenamiento: no rompe.
  localStorage.setItem('tareas.vistas.8', '{"5":"tabla"}');
  assert.equal(vistaRecordada('5'), null);
  localStorage.setItem('tareas.vistas.8', JSON.stringify([['5', '<script>'], 3]));
  assert.equal(vistaRecordada('5'), null);
  // Se olvidan las más viejas pasadas las 200.
  for (let i = 0; i < 205; i++) recordarVista(String(1000 - i), 'tabla');
  assert.equal(vistaRecordada('1000'), null);
  assert.equal(vistaRecordada('796'), 'tabla');
  recordarVista('796', 'calendario');
  assert.equal(vistaRecordada('796'), 'calendario');
});
