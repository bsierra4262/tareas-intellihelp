import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import {
  filtroDesdeQuery, filtroAQuery, cumpleFiltro, hayFiltro, filtroVacio, alternarValor, conFiltro, CLAVES_FILTRO,
} from '../../app/web/assets/js/nucleo/filtros.js';

function estadoCon() {
  const store = crearStore();
  store.lote(() => {
    store.upsert('cards', { id: 'c1', boardId: 'b', listId: 'l', name: 'Café con ITHOS', description: null, dueDate: null });
    store.upsert('cards', { id: 'c2', boardId: 'b', listId: 'l', name: 'Otra', description: 'Hablar del CAFÉ', dueDate: '2026-12-02T02:30:00.000Z' });
    store.upsert('cards', { id: 'c3', boardId: 'b', listId: 'l', name: 'Sin nada', description: null, dueDate: '2026-11-30T12:00:00.000Z' });
    store.upsert('cards', { id: 'c4', boardId: 'b', listId: 'l', name: 'Hecha', description: null, dueDate: '2026-11-30T12:00:00.000Z', isDueCompleted: true });
    store.upsert('cardMemberships', { id: 'm1', cardId: 'c1', userId: '12' });
    store.upsert('cardMemberships', { id: 'm2', cardId: 'c2', userId: '1' });
    store.upsert('cardLabels', { id: 'x1', cardId: 'c1', labelId: 'L1' });
    store.upsert('cardLabels', { id: 'x2', cardId: 'c2', labelId: 'L2' });
    store.upsert('cardLabels', { id: 'x3', cardId: 'c3', labelId: 'L1' });
    store.upsert('cardLabels', { id: 'x4', cardId: 'c3', labelId: 'L2' });
  });
  return store.estado;
}

const AHORA = new Date(2026, 11, 1, 15, 0, 0); // 1/12 15:00 hora local (TZ Argentina en bin/test-js.sh)
const pasan = (estado, f, yo = '1') => [...estado.cards.values()].filter((c) => cumpleFiltro(estado, c, f, AHORA, yo)).map((c) => c.id);
const filtro = (parcial) => ({ ...filtroVacio(), ...parcial });

test('filtroDesdeQuery / filtroAQuery: ida y vuelta', () => {
  const f = filtroDesdeQuery('miembros=yo,12&etiquetas=ninguna&vence=hoy&texto=café');
  assert.deepEqual(f, { texto: 'café', miembros: ['yo', '12'], etiquetas: ['ninguna'], vence: 'hoy', modo: 'y' });
  const q = filtroAQuery(f);
  assert.deepEqual(filtroDesdeQuery(q), f);
  assert.equal(new URLSearchParams(q).get('texto'), 'café');
  assert.equal(new URLSearchParams(q).get('miembros'), 'yo,12');
  // También acepta el objeto `query` de resolverRuta y descarta lo que no entiende.
  assert.deepEqual(filtroDesdeQuery({ vence: 'nunca', modo: 'o', etiquetas: ',L1,,', vista: 'kanban' }),
    { texto: '', miembros: [], etiquetas: ['L1'], vence: '', modo: 'o' });
  assert.equal(filtroAQuery(filtroVacio()), '');
  assert.equal(filtroAQuery(filtro({ etiquetas: ['L1'], modo: 'o' })), 'etiquetas=L1&modo=o');
  assert.ok(CLAVES_FILTRO.includes('miembros') && !CLAVES_FILTRO.includes('vista'));
  // Personas y etiquetas: a lo sumo 50 valores cada una (una URL armada a mano no infla el filtro).
  const muchos = Array.from({ length: 80 }, (_, i) => String(i + 1)).join(',');
  const grande = filtroDesdeQuery(`miembros=${muchos}&etiquetas=${muchos}`);
  assert.equal(grande.miembros.length, 50);
  assert.equal(grande.etiquetas.length, 50);
});

test('hayFiltro', () => {
  assert.equal(hayFiltro(filtroVacio()), false);
  assert.equal(hayFiltro(filtro({ modo: 'o' })), false);
  assert.equal(hayFiltro(filtro({ texto: '  ' })), false);
  assert.equal(hayFiltro(filtro({ texto: 'a' })), true);
  assert.equal(hayFiltro(filtro({ vence: 'sin' })), true);
  assert.equal(hayFiltro(filtro({ miembros: ['yo'] })), true);
});

test('texto: sin acentos ni mayúsculas, en nombre y descripción', () => {
  const e = estadoCon();
  assert.deepEqual(pasan(e, filtro({ texto: 'cafe' })), ['c1', 'c2']);
  assert.deepEqual(pasan(e, filtro({ texto: 'CAFÉ ithos' })), ['c1']);
  assert.deepEqual(pasan(e, filtro({ texto: 'zzz' })), []);
});

test('miembros: yo, ninguno e ids', () => {
  const e = estadoCon();
  assert.deepEqual(pasan(e, filtro({ miembros: ['ninguno'] })), ['c3', 'c4']);
  assert.deepEqual(pasan(e, filtro({ miembros: ['yo'] })), ['c2']);
  assert.deepEqual(pasan(e, filtro({ miembros: ['yo'] }), '12'), ['c1']);
  assert.deepEqual(pasan(e, filtro({ miembros: ['yo', '12'], modo: 'o' })), ['c1', 'c2']);
  assert.deepEqual(pasan(e, filtro({ miembros: ['yo', '12'], modo: 'y' })), []);
});

test('vence: hoy con la zona local, vencidas, sin, hechas y no hechas', () => {
  const e = estadoCon();
  // 2026-12-02T02:30Z = 1/12 23:30 en Argentina: vence hoy.
  assert.deepEqual(pasan(e, filtro({ vence: 'hoy' })), ['c2']);
  assert.deepEqual(pasan(e, filtro({ vence: 'vencidas' })), ['c3']);
  assert.deepEqual(pasan(e, filtro({ vence: 'sin' })), ['c1']);
  assert.deepEqual(pasan(e, filtro({ vence: 'hechas' })), ['c4']);
  assert.deepEqual(pasan(e, filtro({ vence: 'no_hechas' })), ['c2', 'c3']);
  assert.deepEqual(pasan(e, filtro({ vence: 'semana' })), ['c2']);
  assert.deepEqual(pasan(e, filtro({ vence: 'mes' })), ['c2']);
});

test('etiquetas: modo o pasa con cualquiera, modo y sólo con todas; ninguna', () => {
  const e = estadoCon();
  assert.deepEqual(pasan(e, filtro({ etiquetas: ['L1', 'L2'], modo: 'o' })), ['c1', 'c2', 'c3']);
  assert.deepEqual(pasan(e, filtro({ etiquetas: ['L1', 'L2'], modo: 'y' })), ['c3']);
  assert.deepEqual(pasan(e, filtro({ etiquetas: ['ninguna'] })), ['c4']);
  assert.deepEqual(pasan(e, filtro({ etiquetas: ['ninguna', 'L2'], modo: 'o' })), ['c2', 'c3', 'c4']);
});

test('entre grupos siempre Y', () => {
  const e = estadoCon();
  assert.deepEqual(pasan(e, filtro({ etiquetas: ['L1', 'L2'], modo: 'o', miembros: ['ninguno'] })), ['c3']);
  assert.deepEqual(pasan(e, filtro({ texto: 'cafe', vence: 'hoy' })), ['c2']);
});

test('alternarValor y conFiltro arman la URL sin perder lo demás', () => {
  assert.deepEqual(alternarValor(['a', 'b'], 'a'), ['b']);
  assert.deepEqual(alternarValor(['b'], 'a'), ['b', 'a']);
  assert.equal(conFiltro('/boards/7', { vista: 'kanban', texto: 'viejo' }, filtro({ texto: 'nuevo' })), '/boards/7?vista=kanban&texto=nuevo');
  assert.equal(conFiltro('/boards/7', { miembros: 'yo' }, filtroVacio()), '/boards/7');
});
