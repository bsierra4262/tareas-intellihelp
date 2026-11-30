import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { calcularMovimiento, destinoTeclado, aplicarMovimiento } from '../../app/web/assets/js/pantallas/tablero/arrastre.js';

// Tablero 1 con tres listas: L1 [A 65536, B 131072], L2 vacía, L3 [C 65536]; X es la tarjeta que se mueve.
function crear() {
  const s = crearStore();
  s.lote(() => {
    s.upsert('boards', { id: '1', projectId: '9', position: 65536, name: 'T' });
    s.upsert('boards', { id: '2', projectId: '9', position: 131072, name: 'U' });
    s.upsert('lists', { id: 'L1', boardId: '1', type: 'active', position: 65536, name: 'Uno' });
    s.upsert('lists', { id: 'L2', boardId: '1', type: 'closed', position: 131072, name: 'Dos' });
    s.upsert('lists', { id: 'L3', boardId: '1', type: 'active', position: 196608, name: 'Tres' });
    s.upsert('lists', { id: 'AR', boardId: '1', type: 'archive', position: null, name: null });
    s.upsert('cards', { id: 'A', boardId: '1', listId: 'L1', position: 65536 });
    s.upsert('cards', { id: 'B', boardId: '1', listId: 'L1', position: 131072 });
    s.upsert('cards', { id: 'C', boardId: '1', listId: 'L3', position: 65536 });
    s.upsert('cards', { id: 'X', boardId: '1', listId: 'L3', position: 131072 });
  });
  return s;
}
const estado = () => crear().estado;

const tarjeta = (e, destinoId, indice, visibles) =>
  calcularMovimiento({ estado: e, tipo: 'tarjeta', id: 'X', destinoId, indice, visibles });

test('soltar una tarjeta en el índice 0 de una lista [65536, 131072] → 32768', () => {
  assert.deepEqual(tarjeta(estado(), 'L1', 0), { ruta: '/api/cards/X', cuerpo: { listId: 'L1', position: 32768 } });
});

test('soltar una tarjeta en el medio → 98304', () => {
  assert.deepEqual(tarjeta(estado(), 'L1', 1).cuerpo, { listId: 'L1', position: 98304 });
});

test('soltar una tarjeta en una lista vacía → 65536', () => {
  assert.deepEqual(tarjeta(estado(), 'L2', 0).cuerpo, { listId: 'L2', position: 65536 });
});

test('soltar al final → última + 65536', () => {
  assert.equal(tarjeta(estado(), 'L1', 2).cuerpo.position, 196608);
});

test('con filtro que oculta la de 131072, soltar después de la de 65536 (índice visible 1) → 98304', () => {
  assert.equal(tarjeta(estado(), 'L1', 1, ['A']).cuerpo.position, 98304);
});

test('con filtro que oculta la primera, el índice visible 0 cae justo antes de la primera visible', () => {
  assert.equal(tarjeta(estado(), 'L1', 0, ['B']).cuerpo.position, 98304);
});

test('lista con todas sus tarjetas ocultas: va al final', () => {
  assert.equal(tarjeta(estado(), 'L1', 0, []).cuerpo.position, 196608);
});

test('dentro de la misma lista, la tarjeta que se mueve no cuenta', () => {
  // L3 = [C 65536, X 131072]: X al índice 0 → antes de C.
  assert.equal(tarjeta(estado(), 'L3', 0).cuerpo.position, 32768);
});

test('lista: PATCH /api/lists/:id {position}, sin las de sistema ni la propia', () => {
  const e = estado();
  assert.deepEqual(calcularMovimiento({ estado: e, tipo: 'lista', id: 'L3', destinoId: '1', indice: 0 }),
    { ruta: '/api/lists/L3', cuerpo: { position: 32768 } });
  assert.equal(calcularMovimiento({ estado: e, tipo: 'lista', id: 'L1', destinoId: '1', indice: 1 }).cuerpo.position, 163840);
});

test('lista: una archivada (oculta) entre medio se respeta', () => {
  const e = estado();
  // Visibles L1 y L3 (L2 archivada): L3 al índice 1 = después de L1 → entre L1 y L2.
  assert.equal(calcularMovimiento({ estado: e, tipo: 'lista', id: 'L3', destinoId: '1', indice: 1, visibles: ['L1'] }).cuerpo.position, 98304);
});

test('tablero: PATCH /api/boards/:id {position} entre los del espacio', () => {
  assert.deepEqual(calcularMovimiento({ estado: estado(), tipo: 'tablero', id: '2', destinoId: '9', indice: 0 }),
    { ruta: '/api/boards/2', cuerpo: { position: 32768 } });
});

test('destinoTeclado: , y . pasan a la lista anterior o siguiente (al final); Alt+↑/↓ suben y bajan', () => {
  const e = estado();
  const listas = ['L1', 'L2', 'L3'];
  assert.deepEqual(destinoTeclado({ estado: e, listas, cardId: 'X', direccion: 'izquierda' }), { listId: 'L2', indice: 0 });
  assert.deepEqual(destinoTeclado({ estado: e, listas, cardId: 'A', direccion: 'derecha' }), { listId: 'L2', indice: 0 });
  assert.deepEqual(destinoTeclado({ estado: e, listas, cardId: 'C', direccion: 'izquierda' }), { listId: 'L2', indice: 0 });
  assert.equal(destinoTeclado({ estado: e, listas, cardId: 'A', direccion: 'izquierda' }), null);
  assert.equal(destinoTeclado({ estado: e, listas, cardId: 'X', direccion: 'derecha' }), null);
  assert.deepEqual(destinoTeclado({ estado: e, listas, cardId: 'X', direccion: 'arriba' }), { listId: 'L3', indice: 0 });
  assert.equal(destinoTeclado({ estado: e, listas, cardId: 'X', direccion: 'abajo' }), null);
  assert.deepEqual(destinoTeclado({ estado: e, listas, cardId: 'A', direccion: 'abajo' }), { listId: 'L1', indice: 1 });
  // con filtro: B oculta → A no tiene a nadie visible abajo
  assert.equal(destinoTeclado({ estado: e, listas, cardId: 'A', direccion: 'abajo', visibles: () => ['A'] }), null);
});

test('destinoTeclado + calcularMovimiento: a la derecha queda al final de la lista destino', () => {
  const e = estado();
  const d = destinoTeclado({ estado: e, listas: ['L1', 'L2', 'L3'], cardId: 'B', direccion: 'derecha' });
  // L2 vacía
  assert.equal(calcularMovimiento({ estado: e, tipo: 'tarjeta', id: 'B', destinoId: d.listId, indice: d.indice }).cuerpo.position, 65536);
  const d2 = destinoTeclado({ estado: e, listas: ['L1', 'L3'], cardId: 'B', direccion: 'derecha' });
  assert.deepEqual(d2, { listId: 'L3', indice: 2 });
  assert.equal(calcularMovimiento({ estado: e, tipo: 'tarjeta', id: 'B', destinoId: 'L3', indice: d2.indice }).cuerpo.position, 196608);
});

test('aplicarMovimiento: optimista, PATCH con la posición y el item del servidor queda en el store', async () => {
  const s = crear();
  const llamadas = [];
  const avisos = [];
  const deps = {
    pedir: async (metodo, ruta, cuerpo) => {
      llamadas.push([metodo, ruta, cuerpo]);
      return { item: { id: 'X', listId: 'L1', position: 32768.5 } }; // el servidor renumeró
    },
    avisar: (texto) => avisos.push(texto),
  };
  const promesa = aplicarMovimiento(s, 'tarjeta', 'X', 'L1', 0, null, deps);
  assert.deepEqual([s.estado.cards.get('X').listId, s.estado.cards.get('X').position], ['L1', 32768]); // ya, antes de responder
  assert.equal(await promesa, true);
  assert.deepEqual(llamadas, [['PATCH', '/api/cards/X', { listId: 'L1', position: 32768 }]]);
  assert.equal(s.estado.cards.get('X').position, 32768.5);
  assert.equal(s.esPendiente('cards', 'X'), false);
  assert.deepEqual(avisos, []);
});

test('aplicarMovimiento: si el PATCH falla, vuelve a su lugar y avisa', async () => {
  const s = crear();
  const avisos = [];
  const deps = {
    pedir: async () => { throw Object.assign(new Error('Network error'), { status: 0 }); },
    avisar: (texto, op) => avisos.push(op.tipo),
  };
  const errorConsola = console.error;
  console.error = () => {};
  try {
    const promesa = aplicarMovimiento(s, 'tarjeta', 'X', 'L2', 0, null, deps);
    assert.equal(s.estado.cards.get('X').listId, 'L2');
    assert.equal(await promesa, false);
  } finally {
    console.error = errorConsola;
  }
  assert.deepEqual([s.estado.cards.get('X').listId, s.estado.cards.get('X').position], ['L3', 131072]);
  assert.deepEqual(avisos, ['error']);
});

test('aplicarMovimiento: sin cambios no pide nada y devuelve null', () => {
  const s = crear();
  const deps = { pedir: () => { throw new Error('no debería pedir'); }, avisar: () => {} };
  // X ya está última en L3 (después de C)
  assert.equal(aplicarMovimiento(s, 'tarjeta', 'X', 'L3', 1, null, deps), null);
});
