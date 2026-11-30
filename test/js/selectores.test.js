import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import {
  listasVisibles, listaDeSistema, tarjetasDeLista, etiquetasDeTarjeta, miembrosDeTarjeta, progresoChecklists,
  estadoVencimiento, edadTarjeta, miMembresia,
} from '../../app/web/assets/js/nucleo/selectores.js';

function estado() {
  const s = crearStore();
  s.aplicar(JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8')), 'boards');
  return s;
}
const HORA = 3600e3;
const DIA = 24 * HORA;

test('listasVisibles ordena por position y excluye las archivadas', () => {
  const s = estado();
  assert.deepEqual(listasVisibles(s.estado, '10').map((l) => l.id), ['21', '20', '22']);
  s.upsert('xLists', { id: '20', archivedAt: '2026-11-29T10:00:00.000Z' });
  assert.deepEqual(listasVisibles(s.estado, '10').map((l) => l.id), ['21', '22']);
  s.upsert('xLists', { id: '20', archivedAt: null });
  assert.deepEqual(listasVisibles(s.estado, '10').map((l) => l.id), ['21', '20', '22']);
  s.upsert('lists', { id: '23', type: 'archive', position: null, boardId: '10' });
  assert.deepEqual(listasVisibles(s.estado, '10').map((l) => l.id), ['21', '20', '22']);
  assert.equal(listaDeSistema(s.estado, '10', 'archive').id, '23');
  assert.equal(listaDeSistema(s.estado, '10', 'trash'), null);
});

test('tarjetas, etiquetas y miembros de una tarjeta', () => {
  const { estado: e } = estado();
  assert.deepEqual(tarjetasDeLista(e, '20').map((c) => c.id), ['32', '30', '31']);
  assert.deepEqual(etiquetasDeTarjeta(e, '30').map((l) => l.name), ['Cliente', 'Urgente']);
  assert.deepEqual(miembrosDeTarjeta(e, '30').map((u) => u.name), ['Ana Pérez', 'Bruno Díaz']);
  assert.deepEqual(miembrosDeTarjeta(e, '31'), []);
  assert.equal(miMembresia(e, '10', '2').role, 'viewer');
  assert.equal(miMembresia(e, '10', '99'), null);
});

test('progresoChecklists', () => {
  const { estado: e } = estado();
  assert.deepEqual(progresoChecklists(e, '30'), { hechas: 1, total: 3 });
  assert.deepEqual(progresoChecklists(e, '31'), { hechas: 0, total: 0 });
});

test('estadoVencimiento', () => {
  const ahora = new Date('2026-12-01T12:00:00.000Z');
  const en = (ms) => new Date(ahora.getTime() + ms).toISOString();
  assert.equal(estadoVencimiento({ dueDate: en(-60e3), isDueCompleted: true }, ahora), 'hecho');
  assert.equal(estadoVencimiento({ dueDate: en(-60e3), isDueCompleted: false }, ahora), 'vencido');
  assert.equal(estadoVencimiento({ dueDate: en(23 * HORA), isDueCompleted: null }, ahora), 'pronto');
  assert.equal(estadoVencimiento({ dueDate: en(25 * HORA), isDueCompleted: false }, ahora), 'futuro');
  assert.equal(estadoVencimiento({ dueDate: null, isDueCompleted: null }, ahora), null);
});

test('edadTarjeta a los 6, 8, 15 y 30 días', () => {
  const ahora = new Date('2026-12-01T12:00:00.000Z');
  const hace = (d) => new Date(ahora.getTime() - d * DIA).toISOString();
  const card = (d) => ({ createdAt: hace(40), updatedAt: null, listChangedAt: hace(d) });
  assert.deepEqual([6, 8, 15, 30].map((d) => edadTarjeta(card(d), ahora)), [0, 1, 2, 3]);
  assert.equal(edadTarjeta({ createdAt: hace(40), updatedAt: hace(2), listChangedAt: hace(30) }, ahora), 0);
});
