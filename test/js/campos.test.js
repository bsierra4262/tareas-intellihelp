import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  valorAContenido, contenidoAValor, tipoCampo, opcionesDeTexto, camposDeGrupo, gruposDeTarjeta,
} from '../../app/web/assets/js/pantallas/tarjeta/campos.js';

test('número: punto decimal y nada que no sea un número', () => {
  assert.equal(valorAContenido('numero', 1234.5), '1234.5');
  assert.equal(valorAContenido('numero', -3), '-3');
  assert.equal(valorAContenido('numero', Number.NaN), null);
  assert.equal(valorAContenido('numero', ''), null);
  assert.equal(contenidoAValor('numero', 'abc'), null);
  assert.equal(contenidoAValor('numero', '1234.5'), 1234.5);
  assert.equal(contenidoAValor('numero', ' -0.25 '), -0.25);
  assert.equal(contenidoAValor('numero', '1,5'), null); // coma: no es el formato guardado
  assert.equal(contenidoAValor('numero', '0x10'), null);
  assert.equal(contenidoAValor('numero', ''), null);
});

test('casilla: "true" / "false"', () => {
  assert.equal(valorAContenido('casilla', true), 'true');
  assert.equal(valorAContenido('casilla', false), 'false');
  assert.equal(contenidoAValor('casilla', 'true'), true);
  assert.equal(contenidoAValor('casilla', 'false'), false);
  assert.equal(contenidoAValor('casilla', 'sí'), null);
});

test('fecha: ISO 8601 UTC', () => {
  assert.equal(valorAContenido('fecha', new Date(Date.UTC(2026, 11, 3, 21, 0))), '2026-12-03T21:00:00.000Z');
  assert.equal(valorAContenido('fecha', '2026-12-03T18:00:00-03:00'), '2026-12-03T21:00:00.000Z');
  assert.equal(valorAContenido('fecha', 'mañana'), null);
  assert.equal(contenidoAValor('fecha', '2026-12-03T21:00:00.000Z'), '2026-12-03T21:00:00.000Z');
  assert.equal(contenidoAValor('fecha', 'el martes'), null);
});

test('lista: el texto de la opción; una opción que ya no existe da null (el editor la muestra tachada)', () => {
  assert.equal(valorAContenido('lista', 'A'), 'A');
  assert.equal(valorAContenido('lista', ''), null);
  assert.equal(contenidoAValor('lista', 'Z', ['A', 'B']), null);
  assert.equal(contenidoAValor('lista', 'B', ['A', 'B']), 'B');
});

test('texto: tal cual; vacío = sin valor', () => {
  assert.equal(valorAContenido('texto', '  hola  '), '  hola  ');
  assert.equal(valorAContenido('texto', '   '), null);
  assert.equal(contenidoAValor('texto', 'hola'), 'hola');
});

test('tipoCampo traduce el tipo de /api/x (sin fila = texto)', () => {
  assert.equal(tipoCampo(undefined), 'texto');
  assert.equal(tipoCampo({ type: 'number' }), 'numero');
  assert.equal(tipoCampo({ type: 'date' }), 'fecha');
  assert.equal(tipoCampo({ type: 'checkbox' }), 'casilla');
  assert.equal(tipoCampo({ type: 'dropdown' }), 'lista');
  assert.equal(tipoCampo({ type: 'raro' }), 'texto');
});

test('opcionesDeTexto: una por línea, sin vacías ni repetidas', () => {
  assert.deepEqual(opcionesDeTexto(' Alta \n\nMedia\nAlta\n Baja'), ['Alta', 'Media', 'Baja']);
});

test('grupos de la tarjeta (del tablero y propios) y campos de cada uno (también de grupo base)', () => {
  const m = (arr) => new Map(arr.map((x) => [x.id, x]));
  const estado = {
    customFieldGroups: m([
      { id: 'g1', boardId: 'b1', cardId: null, name: 'Datos', position: 2 },
      { id: 'g2', boardId: null, cardId: 'c1', name: 'Propio', position: 1 },
      { id: 'g3', boardId: null, cardId: 'c9', name: 'Otra tarjeta', position: 0 },
      { id: 'g4', boardId: 'b2', cardId: null, name: 'Otro tablero', position: 0 },
      { id: 'g5', boardId: null, cardId: 'c1', name: null, baseCustomFieldGroupId: 'base1', position: 3 },
    ]),
    customFields: m([
      { id: 'f2', customFieldGroupId: 'g1', position: 2, name: 'B' },
      { id: 'f1', customFieldGroupId: 'g1', position: 1, name: 'A' },
      { id: 'f3', baseCustomFieldGroupId: 'base1', customFieldGroupId: null, position: 1, name: 'Base' },
    ]),
    baseCustomFieldGroups: m([{ id: 'base1', name: 'Plantilla' }]),
  };
  const grupos = gruposDeTarjeta(estado, { id: 'c1', boardId: 'b1' });
  assert.deepEqual(grupos.map((g) => g.id), ['g2', 'g1', 'g5']);
  assert.deepEqual(camposDeGrupo(estado, estado.customFieldGroups.get('g1')).map((f) => f.id), ['f1', 'f2']);
  assert.deepEqual(camposDeGrupo(estado, estado.customFieldGroups.get('g5')).map((f) => f.id), ['f3']);
});
