import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { listasArchivadas, cursorSiguiente, paginaCompleta, tarjetasDePestana, terminoDeBusqueda, compararIds, busquedaDiferida } from '../../app/web/assets/js/pantallas/tablero/archivo.js';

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

test('tarjetasDePestana suma las del store aún no pedidas, quita las que se fueron y ordena por listChangedAt', () => {
  const store = crearStore();
  store.lote(() => {
    store.upsert('cards', { id: '1', listId: 'A', name: 'Vieja', listChangedAt: '2026-11-01T00:00:00.000Z' });
    store.upsert('cards', { id: '2', listId: 'A', name: 'Se fue', listChangedAt: '2026-11-05T00:00:00.000Z' });
    store.upsert('cards', { id: '3', listId: 'A', name: 'Nueva del tablero', listChangedAt: '2026-11-20T00:00:00.000Z' });
    store.upsert('cards', { id: '4', listId: 'B', name: 'Otra lista', listChangedAt: '2026-11-25T00:00:00.000Z' });
    store.upsert('cards', { id: '10', listId: 'A', name: 'Empate', listChangedAt: '2026-11-20T00:00:00.000Z' });
  });
  store.upsert('cards', { id: '2', listId: 'B', name: 'Se fue', listChangedAt: '2026-11-05T00:00:00.000Z' });
  assert.deepEqual(tarjetasDePestana(store.estado, 'A', ['1', '2', '9']).map((c) => c.id), ['10', '3', '1']);
  assert.deepEqual(tarjetasDePestana(store.estado, null, ['1']), []);
});

test('tarjetasDePestana con búsqueda sólo suma las que coinciden; la "/" inicial se ignora', () => {
  const store = crearStore();
  store.lote(() => {
    store.upsert('cards', { id: '1', listId: 'A', name: 'Factura Juan', listChangedAt: '2026-11-01T00:00:00.000Z' });
    store.upsert('cards', { id: '2', listId: 'A', name: 'Backup', listChangedAt: '2026-11-02T00:00:00.000Z' });
  });
  assert.deepEqual(tarjetasDePestana(store.estado, 'A', [], 'FACTURA').map((c) => c.id), ['1']);
  assert.deepEqual(tarjetasDePestana(store.estado, 'A', ['2'], '/fac').map((c) => c.id), ['2', '1']);
});

test('terminoDeBusqueda quita las barras iniciales (regex del servidor)', () => {
  assert.equal(terminoDeBusqueda('  /abc( '), 'abc(');
  assert.equal(terminoDeBusqueda('//'), '');
  assert.equal(terminoDeBusqueda('a/b'), 'a/b');
});

test('compararIds: ids numéricos grandes como texto, por valor (aunque traigan ceros a la izquierda)', () => {
  const orden = (ids) => [...ids].sort(compararIds);
  assert.deepEqual(orden(['10', '9', '123456789012345679', '123456789012345678']), ['9', '10', '123456789012345678', '123456789012345679']);
  assert.deepEqual(orden(['11', '010']), ['010', '11']);
  assert.equal(compararIds('7', '7'), 0);
  // Ids que no son números (pruebas, datos raros): como texto, sin romper.
  assert.deepEqual(orden(['b', 'a']), ['a', 'b']);
});

test('busquedaDiferida: carga la pestaña en la que se escribió, se cancela al cambiar de pestaña y nunca pide "listas"', (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const pedidas = [];
  const b = busquedaDiferida((p) => pedidas.push(p));
  b.programar('tarjetas');
  mock.timers.tick(299);
  assert.deepEqual(pedidas, []);
  mock.timers.tick(1);
  assert.deepEqual(pedidas, ['tarjetas']);
  b.programar('papelera');
  b.cancelar(); // cambió de pestaña antes de los 300 ms
  mock.timers.tick(1000);
  assert.deepEqual(pedidas, ['tarjetas']);
  b.programar('listas');
  mock.timers.tick(1000);
  assert.deepEqual(pedidas, ['tarjetas'], 'las listas se filtran sin pedir');
});
