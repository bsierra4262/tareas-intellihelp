import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { purgarTablero } from '../../app/web/assets/js/pantallas/tablero/tablero.js';

const fixture = () => JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8'));

test('purgarTablero saca lo borrado del tablero y deja lo demás', () => {
  const s = crearStore();
  const viejo = fixture();
  viejo.included.customFieldGroups = [{ id: '700', boardId: '10', cardId: null, name: 'G', position: 1 },
    { id: '701', boardId: null, cardId: '30', name: 'De tarjeta', position: 1 }];
  viejo.included.customFields = [{ id: '710', customFieldGroupId: '700', name: 'A', position: 1 },
    { id: '711', customFieldGroupId: '701', name: 'B', position: 1 }];
  s.aplicar(viejo, 'boards');
  // Otro tablero y una tarjeta del archivo (no vienen en GET /api/boards/:id): no se tocan.
  s.upsert('lists', { id: '99', boardId: '10', type: 'archive', position: null });
  s.upsert('cards', { id: '98', boardId: '10', listId: '99', name: 'Archivada' });
  s.upsert('cards', { id: '97', boardId: '11', listId: '500', name: 'De otro tablero' });

  const nuevo = fixture();
  const inc = nuevo.included;
  inc.lists = inc.lists.filter((l) => l.id !== '21').concat({ id: '99', boardId: '10', type: 'archive', position: null });
  inc.cards = inc.cards.filter((c) => c.id !== '30' && c.listId !== '21');
  const vivas = new Set(inc.cards.map((c) => c.id));
  for (const tipo of ['cardLabels', 'cardMemberships', 'taskLists']) inc[tipo] = inc[tipo].filter((x) => vivas.has(x.cardId));
  const checklists = new Set(inc.taskLists.map((tl) => tl.id));
  inc.tasks = inc.tasks.filter((x) => checklists.has(x.taskListId));
  inc.labels = inc.labels.filter((l) => l.id !== '41');
  inc.cardLabels = inc.cardLabels.filter((x) => x.labelId !== '41');
  inc.customFieldGroups = [];
  inc.customFields = [];
  s.lote(() => { purgarTablero(s, '10', nuevo); s.aplicar(nuevo, 'boards'); });

  const e = s.estado;
  assert.equal(e.lists.has('21'), false, 'lista borrada');
  assert.equal(e.cards.has('30'), false, 'tarjeta borrada');
  assert.equal(e.cards.has('33'), false, 'tarjeta de la lista borrada');
  assert.equal(e.labels.has('41'), false, 'etiqueta borrada');
  assert.equal([...e.cardLabels.values()].some((x) => x.cardId === '30'), false, 'etiquetas de la tarjeta borrada');
  assert.equal(e.taskLists.has('90'), false, 'checklist de la tarjeta borrada');
  assert.equal(e.tasks.has('91'), false, 'tareas de esa checklist');
  assert.deepEqual([e.customFieldGroups.has('700'), e.customFieldGroups.has('701')], [false, false], 'grupos de campos borrados');
  assert.deepEqual([e.customFields.has('710'), e.customFields.has('711')], [false, false], 'campos de esos grupos');
  assert.ok(e.cards.has('31') && e.cards.has('98') && e.cards.has('97'), 'lo vigente, lo archivado y lo ajeno quedan');
});
