import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  listasDeTarjeta, tareasDeLista, progreso, posicionDestino, vencimientoTarea,
} from '../../app/web/assets/js/pantallas/tarjeta/checklists.js';

const m = (arr) => new Map(arr.map((x) => [x.id, x]));

test('checklists de la tarjeta e ítems de cada una, por posición', () => {
  const estado = {
    taskLists: m([{ id: 'l2', cardId: 'c1', position: 2 }, { id: 'l1', cardId: 'c1', position: 1 }, { id: 'l3', cardId: 'c2', position: 0 }]),
    tasks: m([{ id: 't2', taskListId: 'l1', position: 20 }, { id: 't1', taskListId: 'l1', position: 10 }, { id: 't3', taskListId: 'l2', position: 5 }]),
  };
  assert.deepEqual(listasDeTarjeta(estado, 'c1').map((x) => x.id), ['l1', 'l2']);
  assert.deepEqual(tareasDeLista(estado, 'l1').map((x) => x.id), ['t1', 't2']);
});

test('progreso: porcentaje entero y completa sólo con todo hecho', () => {
  assert.deepEqual(progreso([]), { hechas: 0, total: 0, porcentaje: 0, completa: false });
  assert.deepEqual(progreso([{ isCompleted: true }, { isCompleted: false }, { isCompleted: false }]),
    { hechas: 1, total: 3, porcentaje: 33, completa: false });
  assert.equal(progreso([{ isCompleted: true }, { isCompleted: true }]).completa, true);
});

test('posicionDestino: entre vecinos visibles, sin saltar a los ocultos', () => {
  const todas = [{ id: 'a', position: 100 }, { id: 'b', position: 200 }, { id: 'c', position: 300 }];
  assert.equal(posicionDestino(todas, ['a', 'b', 'c'], 0), 50);
  assert.equal(posicionDestino(todas, ['a', 'b', 'c'], 1), 150);
  assert.equal(posicionDestino(todas, ['a', 'b', 'c'], 3), 300 + 65536);
  // 'b' oculto (hecho): soltar debajo de 'a' queda justo después de 'a'.
  assert.equal(posicionDestino(todas, ['a', 'c'], 1), 150);
  // Lista vacía.
  assert.equal(posicionDestino([], [], 0), 65536);
});

test('vencimientoTarea: como el de la tarjeta, con el ítem tildado = hecho', () => {
  const ahora = new Date('2026-12-01T12:00:00Z');
  assert.equal(vencimientoTarea({ isCompleted: false }, null, ahora), null);
  assert.equal(vencimientoTarea({ isCompleted: false }, { dueDate: '2026-11-30T12:00:00Z' }, ahora), 'vencido');
  assert.equal(vencimientoTarea({ isCompleted: true }, { dueDate: '2026-11-30T12:00:00Z' }, ahora), 'hecho');
  assert.equal(vencimientoTarea({ isCompleted: false }, { dueDate: '2026-12-10T12:00:00Z' }, ahora), 'futuro');
});
