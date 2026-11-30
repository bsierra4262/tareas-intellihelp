import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { insigniasTarjeta } from '../../app/web/assets/js/pantallas/tablero/tarjeta_mini.js';
import { plantillasDeTarjeta } from '../../app/web/assets/js/pantallas/tablero/plantillas.js';

function cargar() {
  const s = crearStore();
  s.aplicar(JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8')), 'boards');
  return s;
}
const xCard = (id, isTemplate) => ({ id, cardId: id, startDate: null, coverColor: null, isTemplate });

test('plantillasDeTarjeta: las tarjetas plantilla del tablero, por nombre, sin archivo ni papelera ni otros tableros', () => {
  const s = cargar();
  s.upsert('lists', { id: '29', boardId: '10', type: 'trash', position: null, name: null });
  s.upsert('cards', { ...s.estado.cards.get('35'), listId: '29' });   // en la papelera
  s.upsert('cards', { id: '90', boardId: '11', listId: '99', name: 'Ajena', position: 1 });
  for (const id of ['32', '30', '35', '90']) s.upsert('xCards', xCard(id, true));
  s.upsert('xCards', xCard('31', false));
  assert.deepEqual(plantillasDeTarjeta(s.estado, '10').map((c) => c.id), ['30', '32']);   // Preparar…, Revisar…
  assert.deepEqual(plantillasDeTarjeta(s.estado, '12'), []);
});

test('insigniasTarjeta: una tarjeta plantilla lleva la insignia primero', () => {
  const s = cargar();
  s.upsert('xCards', xCard('31', true));
  assert.deepEqual(insigniasTarjeta(s.estado, s.estado.cards.get('31')).map((i) => i.tipo), ['plantilla']);
  s.upsert('xCards', xCard('31', false));
  assert.deepEqual(insigniasTarjeta(s.estado, s.estado.cards.get('31')), []);
});
