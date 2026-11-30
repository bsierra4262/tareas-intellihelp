import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { listasArchivadas, cursorSiguiente, paginaCompleta } from '../../app/web/assets/js/pantallas/tablero/archivo.js';

function estadoCon() {
  const store = crearStore();
  store.lote(() => {
    store.upsert('lists', { id: '1', boardId: 'b', type: 'active', name: 'Por hacer', position: 1 });
    store.upsert('lists', { id: '2', boardId: 'b', type: 'closed', name: 'Hecho', position: 2 });
    store.upsert('lists', { id: '3', boardId: 'b', type: 'active', name: 'Ideas', position: 3 });
    store.upsert('lists', { id: '4', boardId: 'otro', type: 'active', name: 'Ajena', position: 1 });
    store.upsert('lists', { id: '5', boardId: 'b', type: 'archive', name: '', position: null });
    store.upsert('xLists', { id: '1', listId: '1', archivedAt: '2026-11-01T10:00:00.000Z' });
    store.upsert('xLists', { id: '2', listId: '2', archivedAt: '2026-11-20T10:00:00.000Z' });
    store.upsert('xLists', { id: '3', listId: '3', archivedAt: null });
    store.upsert('xLists', { id: '4', listId: '4', archivedAt: '2026-11-25T10:00:00.000Z' });
    store.upsert('xLists', { id: '5', listId: '5', archivedAt: '2026-11-25T10:00:00.000Z' });
  });
  return store.estado;
}

test('listasArchivadas: sólo las del tablero con archivedAt, la más reciente primero', () => {
  assert.deepEqual(listasArchivadas(estadoCon(), 'b').map((l) => l.id), ['2', '1']);
});

test('listasArchivadas filtra por nombre sin importar mayúsculas ni tildes', () => {
  assert.deepEqual(listasArchivadas(estadoCon(), 'b', 'POR').map((l) => l.id), ['1']);
  assert.deepEqual(listasArchivadas(estadoCon(), 'b', 'hecó').map((l) => l.id), []);
  assert.deepEqual(listasArchivadas(estadoCon(), 'b', 'héCHO').map((l) => l.id), ['2']);
});

test('cursorSiguiente arma el before de la última tarjeta; paginaCompleta es de 50', () => {
  const items = [{ id: '9', listChangedAt: '2026-11-30T10:00:00.000Z' }, { id: '7', listChangedAt: '2026-11-29T10:00:00.000Z' }];
  assert.deepEqual(cursorSiguiente(items), { listChangedAt: '2026-11-29T10:00:00.000Z', id: '7' });
  assert.equal(cursorSiguiente([]), null);
  assert.equal(paginaCompleta(new Array(50).fill({})), true);
  assert.equal(paginaCompleta(new Array(49).fill({})), false);
});
