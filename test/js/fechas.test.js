import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isoALocalInput, localInputAIso, formatearFecha, mismoDia, inicioDeDia }
  from '../../app/web/assets/js/nucleo/fechas.js';
import { iniciarIdioma } from '../../app/web/assets/js/nucleo/i18n.js';

// bin/test-js.sh corre con TZ=America/Argentina/Buenos_Aires (UTC-3, sin horario de verano).
test('la batería corre en hora de Argentina', () => {
  assert.equal(new Date('2026-12-02T02:59:00.000Z').getTimezoneOffset(), 180);
});

test('23:59 local ida y vuelta', () => {
  assert.equal(localInputAIso('2026-12-01T23:59'), '2026-12-02T02:59:00.000Z');
  assert.equal(isoALocalInput('2026-12-02T02:59:00.000Z'), '2026-12-01T23:59');
  assert.equal(isoALocalInput(null), '');
  assert.equal(localInputAIso(''), null);
  assert.equal(localInputAIso('cualquier cosa'), null);
  assert.equal(localInputAIso('2026-12-01'), '2026-12-01T03:00:00.000Z');
});

test('mismoDia e inicioDeDia en la zona local', () => {
  assert.equal(mismoDia('2026-12-02T02:59:00.000Z', new Date(2026, 11, 1, 10)), true);
  assert.equal(mismoDia('2026-12-02T03:00:00.000Z', new Date(2026, 11, 1, 10)), false);
  assert.equal(inicioDeDia('2026-12-02T02:59:00.000Z').toISOString(), '2026-12-01T03:00:00.000Z');
});

test('formatearFecha en los dos idiomas', () => {
  const iso = '2026-12-02T02:59:00.000Z';
  const ahora = new Date('2026-11-30T12:00:00.000Z');
  iniciarIdioma('es');
  assert.match(formatearFecha(iso, 'corta', ahora), /^1 dic/);
  assert.match(formatearFecha(iso, 'larga', ahora), /1 de diciembre de 2026.*23:59/);
  assert.equal(formatearFecha(new Date(ahora.getTime() - 3 * 3600e3).toISOString(), 'relativa', ahora), 'hace 3 horas');
  assert.equal(formatearFecha(ahora.toISOString(), 'relativa', ahora), 'ahora');
  assert.match(formatearFecha('2025-03-04T15:00:00.000Z', 'corta', ahora), /2025/);
  iniciarIdioma('en');
  assert.match(formatearFecha(iso, 'corta', ahora), /^Dec 1/);
  assert.equal(formatearFecha(new Date(ahora.getTime() + 2 * 86400e3).toISOString(), 'relativa', ahora), 'in 2 days');
  iniciarIdioma('es');
  assert.equal(formatearFecha(null, 'corta'), '');
});
