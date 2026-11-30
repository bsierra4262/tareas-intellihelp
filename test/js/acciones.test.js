import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { iniciarIdioma } from '../../app/web/assets/js/nucleo/i18n.js';
import {
  tiempoCronometro, opcionesPosicion, avisosDestino, tablerosEditables, indicePosicionInicial,
  mandarASistema, restaurarTarjeta,
} from '../../app/web/assets/js/pantallas/tarjeta/acciones.js';

test('etiquetas: se empareja sólo por nombre exacto; las sin nombre caen en la primera sin nombre del destino', () => {
  const vacio = new Set();
  const conSinNombre = avisosDestino({ etiquetas: ['', ''], miembros: [], destinoEtiquetas: ['', 'X'], destinoMiembros: vacio });
  assert.deepEqual(conSinNombre.etiquetasNuevas, []);
  const sinSinNombre = avisosDestino({ etiquetas: ['', null], miembros: [], destinoEtiquetas: ['X'], destinoMiembros: vacio });
  assert.deepEqual(sinSinNombre.etiquetasNuevas, ['']);
  const mayusculas = avisosDestino({ etiquetas: ['Cliente'], miembros: [], destinoEtiquetas: ['cliente'], destinoMiembros: vacio });
  assert.deepEqual(mayusculas.etiquetasNuevas, ['Cliente']);
});

test('avisosDestino: tareas sin responsable y campos propios', () => {
  const a = avisosDestino({ etiquetas: [], miembros: [], destinoEtiquetas: [], destinoMiembros: new Set(['1']),
    asignados: ['1', '2', '3'], camposDelTablero: true });
  assert.equal(a.tareasSinResponsable, 2);
  assert.equal(a.camposPropios, true);
});

test('copiar: las posiciones incluyen la tarjeta original y arranca al final', () => {
  const tarjetas = [{ id: 'a', position: 1 }, { id: 'b', position: 2 }, { id: 'c', position: 3 }];
  const opciones = opcionesPosicion(tarjetas, null);
  assert.equal(opciones.length, 4);
  const i = indicePosicionInicial({ copiar: true, mismaLista: true, tarjetas, card: tarjetas[1] });
  assert.equal(i, 3);
  assert.equal(opciones[i].position, 3 + 65536);
  // mover dentro de la misma lista: se queda donde está (b es la 2ª)
  assert.equal(indicePosicionInicial({ copiar: false, mismaLista: true, tarjetas, card: tarjetas[1] }), 1);
  // mover a otra lista: al final
  assert.equal(indicePosicionInicial({ copiar: false, mismaLista: false, tarjetas: [{ id: 'z', position: 1 }], card: tarjetas[1] }), 1);
});

test('tablerosEditables: con membresías cargadas filtra; sin ellas deja el tablero', () => {
  const estado = { boardMemberships: new Map([
    ['m1', { id: 'm1', boardId: '1', userId: 'yo', role: 'editor' }],
    ['m2', { id: 'm2', boardId: '2', userId: 'yo', role: 'viewer' }],
  ]) };
  const tableros = [{ id: '1' }, { id: '2' }, { id: '3' }, { id: '4' }];
  assert.deepEqual(tablerosEditables(estado, tableros, 'yo').map((b) => b.id), ['1', '3', '4']);
  assert.deepEqual(tablerosEditables(estado, tableros, 'yo', '2').map((b) => b.id), ['1', '2', '3', '4']);
});

test('startedAt sin zona se toma como UTC', () => {
  const ahora = new Date('2026-11-30T10:01:00Z');
  assert.equal(tiempoCronometro({ startedAt: '2026-11-30T10:00:00.000', total: 0 }, ahora), 60);
  assert.equal(tiempoCronometro({ startedAt: '2026-11-30T10:00:00', total: 0 }, ahora), 60);
});

function mundo() {
  const store = crearStore();
  store.upsert('lists', { id: 'L1', boardId: 'B', type: 'active', name: 'Entrada', position: 1 });
  store.upsert('lists', { id: 'AR', boardId: 'B', type: 'archive', name: null });
  store.upsert('lists', { id: 'TR', boardId: 'B', type: 'trash', name: null });
  store.upsert('cards', { id: 'C', boardId: 'B', listId: 'L1', position: 5, name: 'Tarea', prevListId: null });
  store.upsert('cards', { id: 'D', boardId: 'B', listId: 'L1', position: 9, name: 'Otra', prevListId: null });
  const llamadas = [];
  const avisos = [];
  const deps = {
    pedir: async (metodo, ruta, cuerpo) => { llamadas.push([metodo, ruta, cuerpo]); return { item: { id: 'C', ...cuerpo } }; },
    avisar: (texto, o) => avisos.push([texto, o]),
  };
  return { store, llamadas, avisos, deps };
}
const esperar = () => new Promise((r) => setTimeout(r, 0));

test('archivar y Deshacer vuelve a la lista de antes, en su posición', async () => {
  iniciarIdioma('es');
  const { store, llamadas, avisos, deps } = mundo();
  assert.equal(await mandarASistema(store, 'C', 'archive', deps), true);
  assert.deepEqual(llamadas[0], ['PATCH', '/api/cards/C', { listId: 'AR' }]);
  assert.equal(store.estado.cards.get('C').listId, 'AR');
  avisos.at(-1)[1].deshacer();
  await esperar();
  assert.deepEqual(llamadas[1], ['PATCH', '/api/cards/C', { listId: 'L1', position: 5 }]);
});

test('archivo -> papelera -> Deshacer vuelve al archivo, sin posición, no a la primera lista', async () => {
  iniciarIdioma('es');
  const { store, llamadas, avisos, deps } = mundo();
  await mandarASistema(store, 'C', 'archive', deps);
  await mandarASistema(store, 'C', 'trash', deps);
  avisos.at(-1)[1].deshacer();
  await esperar();
  assert.deepEqual(llamadas.at(-1), ['PATCH', '/api/cards/C', { listId: 'AR' }]);
  assert.equal(store.estado.cards.get('C').listId, 'AR');
});

test('restaurar con prevListId = archivo va al archivo; con la lista borrada, a la primera visible, al final', async () => {
  iniciarIdioma('es');
  const a = mundo();
  a.store.upsert('cards', { ...a.store.estado.cards.get('C'), listId: 'TR', prevListId: 'AR', position: null });
  await restaurarTarjeta(a.store, 'C', null, a.deps);
  assert.deepEqual(a.llamadas[0][2], { listId: 'AR' });
  const b = mundo();
  b.store.upsert('cards', { ...b.store.estado.cards.get('C'), listId: 'AR', prevListId: 'BORRADA', position: null });
  await restaurarTarjeta(b.store, 'C', null, b.deps);
  assert.equal(b.llamadas[0][2].listId, 'L1');
  assert.equal(b.llamadas[0][2].position, 9 + 65536);
});

test('si falla el PATCH, avisa el error, devuelve false y revierte', async () => {
  iniciarIdioma('es');
  const { store, avisos } = mundo();
  const deps = { pedir: async () => { throw Object.assign(new Error('x'), { status: 403 }); }, avisar: (texto, o) => avisos.push([texto, o]) };
  const original = console.error;
  console.error = () => {};
  const ok = await mandarASistema(store, 'C', 'archive', deps);
  console.error = original;
  assert.equal(ok, false);
  assert.equal(avisos.at(-1)[1].tipo, 'error');
  assert.equal(store.estado.cards.get('C').listId, 'L1');
});
