import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  tiempoCronometro, iniciar, pausar, reiniciar, formatearDuracion, opcionesPosicion, avisosDestino,
} from '../../app/web/assets/js/pantallas/tarjeta/acciones.js';

test('tiempoCronometro: total más lo corrido desde startedAt', () => {
  const ahora = new Date('2026-11-30T10:01:00Z');
  assert.equal(tiempoCronometro({ startedAt: '2026-11-30T10:00:00.000Z', total: 60 }, ahora), 120);
  assert.equal(tiempoCronometro({ startedAt: null, total: 60 }, ahora), 60);
  assert.equal(tiempoCronometro(null, ahora), 0);
  // el reloj del navegador atrasado nunca da negativo
  assert.equal(tiempoCronometro({ startedAt: '2026-11-30T10:05:00.000Z', total: 10 }, ahora), 10);
});

test('pausar deja startedAt null y suma lo corrido; iniciar lo arranca; reiniciar vuelve a cero', () => {
  const ahora = new Date('2026-11-30T10:01:00Z');
  assert.deepEqual(pausar({ startedAt: '2026-11-30T10:00:00.000Z', total: 60 }, ahora), { startedAt: null, total: 120 });
  assert.deepEqual(pausar({ startedAt: null, total: 60 }, ahora), { startedAt: null, total: 60 });
  assert.deepEqual(iniciar({ startedAt: null, total: 60 }, ahora), { startedAt: '2026-11-30T10:01:00.000Z', total: 60 });
  // ya corriendo: no se reinicia el arranque
  const corriendo = { startedAt: '2026-11-30T10:00:00.000Z', total: 5 };
  assert.deepEqual(iniciar(corriendo, ahora), corriendo);
  assert.deepEqual(reiniciar(), { startedAt: null, total: 0 });
});

test('formatearDuracion: h:mm:ss y m:ss', () => {
  assert.equal(formatearDuracion(3909), '1:05:09');
  assert.equal(formatearDuracion(65), '1:05');
  assert.equal(formatearDuracion(0), '0:00');
  assert.equal(formatearDuracion(-3), '0:00');
  assert.equal(formatearDuracion(86400 + 61), '24:01:01');
});

test('opcionesPosicion: 1..n+1 sin la tarjeta que se mueve', () => {
  const tarjetas = [{ id: 'a', position: 1 }, { id: 'b', position: 2 }, { id: 'c', position: 3 }];
  const o = opcionesPosicion(tarjetas, 'b');
  assert.deepEqual(o.map((x) => x.numero), [1, 2, 3]);
  assert.equal(o[0].position, 0.5);
  assert.equal(o[1].position, 2); // entre a(1) y c(3)
  assert.equal(o[2].position, 3 + 65536);
  assert.equal(opcionesPosicion([], null).length, 1);
  assert.equal(opcionesPosicion([], null)[0].position, 65536);
});

test('avisosDestino: etiquetas que se crean y miembros que se pierden', () => {
  const a = avisosDestino({
    etiquetas: ['Urgente', 'Cliente'], miembros: [{ id: '1', name: 'Ana' }, { id: '2', name: 'Beto' }],
    destinoEtiquetas: ['Cliente'], destinoMiembros: new Set(['1']),
  });
  assert.deepEqual(a.etiquetasNuevas, ['Urgente']);
  assert.deepEqual(a.miembrosFuera, ['Beto']);
  const b = avisosDestino({ etiquetas: [], miembros: [], destinoEtiquetas: [], destinoMiembros: new Set() });
  assert.deepEqual(b, { etiquetasNuevas: [], miembrosFuera: [], tareasSinResponsable: 0, camposPropios: false });
});
