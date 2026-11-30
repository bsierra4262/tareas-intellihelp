import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { insigniasTarjeta, indiceTablero, miembrosVisibles, accionDeClic } from '../../app/web/assets/js/pantallas/tablero/tarjeta_mini.js';

// Fixture: la tarjeta 30 tiene una checklist con 1 de 3 tareas hechas y vence el 2/12 a las 02:59 UTC.
function cargar() {
  const s = crearStore();
  s.aplicar(JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8')), 'boards');
  return s;
}
const DESPUES = new Date('2026-12-05T12:00:00.000Z');

test('insigniasTarjeta: vencida, 2 comentarios y 1/3 tareas, en ese orden', () => {
  const s = cargar();
  s.upsert('cards', { ...s.estado.cards.get('30'), commentsTotal: 2 });
  const ins = insigniasTarjeta(s.estado, s.estado.cards.get('30'), DESPUES);
  assert.deepEqual(ins.map((i) => i.tipo), ['vence', 'comentarios', 'checklist']);
  assert.equal(ins[0].estado, 'vencido');
  assert.equal(ins[1].texto, '2');
  assert.equal(ins[2].texto, '1/3');
  assert.equal(ins[2].completo, false);
});

test('insigniasTarjeta: una tarjeta sin nada no tiene insignias', () => {
  const s = cargar();
  assert.deepEqual(insigniasTarjeta(s.estado, s.estado.cards.get('31'), DESPUES), []);
});

test('insigniasTarjeta: orden completo con descripción, adjuntos, cronómetro y campos al frente', () => {
  const s = cargar();
  s.upsert('cards', {
    ...s.estado.cards.get('31'), description: 'algo', dueDate: '2026-12-20T15:00:00.000Z', isDueCompleted: true,
    commentsTotal: 1, stopwatch: { startedAt: '2026-12-05T11:00:00.000Z', total: 0 },
  });
  s.upsert('attachments', { id: '500', cardId: '31', type: 'link', name: 'x', data: {} });
  s.upsert('customFieldGroups', { id: '600', boardId: '10', cardId: null, name: 'Datos', position: 1 });
  s.upsert('customFields', { id: '601', customFieldGroupId: '600', name: 'Cliente', showOnFrontOfCard: true, position: 1 });
  s.upsert('customFields', { id: '602', customFieldGroupId: '600', name: 'Interno', showOnFrontOfCard: false, position: 2 });
  s.upsert('customFieldValues', { id: '603', cardId: '31', customFieldGroupId: '600', customFieldId: '601', content: 'ACME' });
  s.upsert('customFieldValues', { id: '604', cardId: '31', customFieldGroupId: '600', customFieldId: '602', content: 'oculto' });
  const ins = insigniasTarjeta(s.estado, s.estado.cards.get('31'), DESPUES);
  assert.deepEqual(ins.map((i) => i.tipo), ['vence', 'descripcion', 'comentarios', 'adjuntos', 'cronometro', 'campo']);
  assert.equal(ins[0].estado, 'hecho');
  assert.equal(ins[3].texto, '1');
  assert.equal(ins[5].texto, 'Cliente: ACME');
});

test('insigniasTarjeta: el cronómetro en pausa no cuenta y el índice da lo mismo que sin índice', () => {
  const s = cargar();
  s.upsert('cards', { ...s.estado.cards.get('33'), stopwatch: { startedAt: null, total: 120 } });
  const card = s.estado.cards.get('33');
  assert.deepEqual(insigniasTarjeta(s.estado, card, DESPUES).map((i) => i.tipo), ['comentarios']);
  const indice = indiceTablero(s.estado);
  for (const c of s.estado.cards.values()) {
    assert.deepEqual(insigniasTarjeta(s.estado, c, DESPUES, indice), insigniasTarjeta(s.estado, c, DESPUES));
  }
});

test('miembrosVisibles: hasta 3 y el resto como "+n"', () => {
  const u = (id) => ({ id });
  assert.deepEqual(miembrosVisibles([u(1), u(2)]), { visibles: [u(1), u(2)], resto: 0 });
  assert.deepEqual(miembrosVisibles([u(1), u(2), u(3), u(4), u(5)]), { visibles: [u(1), u(2), u(3)], resto: 2 });
});

test('insigniasTarjeta: la checklist que no se muestra en el frente no cuenta', () => {
  const s = cargar();
  s.upsert('taskLists', { ...s.estado.taskLists.get('90'), showOnFrontOfCard: false });
  assert.deepEqual(insigniasTarjeta(s.estado, s.estado.cards.get('30'), DESPUES).map((i) => i.tipo), ['vence']);
});

test('accionDeClic: clic común abre en la SPA; Ctrl/Cmd/Shift o botón del medio, aparte como el enlace', () => {
  const fuera = { closest: () => null };
  const sobreBoton = { closest: (sel) => (sel === 'a, button' ? {} : null) };
  const clic = (extra) => ({ defaultPrevented: false, target: fuera, button: 0, ctrlKey: false, metaKey: false, shiftKey: false, ...extra });
  assert.equal(accionDeClic(clic()), 'abrir');
  assert.equal(accionDeClic(clic({ ctrlKey: true })), 'pestana');
  assert.equal(accionDeClic(clic({ metaKey: true })), 'pestana');
  assert.equal(accionDeClic(clic({ shiftKey: true })), 'pestana');
  assert.equal(accionDeClic(clic({ button: 1 })), 'pestana'); // auxclick del medio
  assert.equal(accionDeClic(clic({ button: 2 })), null); // botón derecho: el menú del navegador
  assert.equal(accionDeClic(clic({ target: sobreBoton })), null); // el enlace o un botón ya hacen lo suyo
  assert.equal(accionDeClic(clic({ defaultPrevented: true })), null);
});
