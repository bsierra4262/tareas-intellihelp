// Automatización (Task 25): la frase de una regla (fraseRegla) y su validación en el cliente (reglaValida).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { iniciarIdioma, t } from '../../app/web/assets/js/nucleo/i18n.js';
import { fraseRegla, reglaValida, accionesPermitidas, reglaNueva, limpiarRegla, textoCorreComo, problemaLegible } from '../../app/web/assets/js/pantallas/automatizacion/editor_regla.js';
import { reglasDe, textoDetalle, textoEstado } from '../../app/web/assets/js/pantallas/automatizacion/reglas.js';
import { botonesActivos } from '../../app/web/assets/js/pantallas/automatizacion/botones.js';

function estado() {
  const s = crearStore();
  s.aplicar(JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8')), 'boards');
  return s.estado;   // listas 20 Por hacer, 21 Haciendo, 22 Hecho; etiqueta 40 Urgente; usuario 1 Ana Pérez
}

const REGLAS = {
  regla: { type: 'regla', name: 'Hecho', trigger: { evento: 'tarjeta_movida', listId: '22' },
    actions: [{ tipo: 'marcar_hecho', valor: true }, { tipo: 'comentar', texto: 'Listo' }] },
  boton_tarjeta: { type: 'boton_tarjeta', name: 'Urgente', trigger: {},
    actions: [{ tipo: 'agregar_etiqueta', labelId: '40' }, { tipo: 'agregar_miembro', userId: '@actor' }] },
  boton_tablero: { type: 'boton_tablero', name: 'Ordenar', trigger: { icono: 'zap' },
    actions: [{ tipo: 'ordenar_lista', listId: '20', fieldName: 'dueDate' }] },
  programado: { type: 'programado', name: 'Parte', trigger: { frecuencia: 'semanal', dias: [1, 3], hora: '09:00' },
    actions: [{ tipo: 'crear_tarjeta', listId: '20', nombre: 'Parte {fecha}' }] },
  vencimiento: { type: 'vencimiento', name: 'Aviso', trigger: { cuando: 'antes', cantidad: 2, unidad: 'dias' },
    actions: [{ tipo: 'mover', listId: '21', arriba: true }, { tipo: 'agregar_miembro', userId: '1' }, { tipo: 'seguir' }] },
};

const ESPERADO = {
  es: {
    regla: 'Cuando una tarjeta entra en «Hecho», marcarla como hecha y comentar «Listo»',
    boton_tarjeta: 'Al apretar «Urgente» en una tarjeta, ponerle la etiqueta «Urgente» y sumar a quien aprieta el botón',
    boton_tablero: 'Al apretar «Ordenar» en el tablero, ordenar «Por hacer» por vencimiento',
    programado: 'Cada lunes y miércoles a las 09:00, crear la tarjeta «Parte {fecha}» en «Por hacer»',
    vencimiento: '2 días antes de que venza una tarjeta, moverla al principio de «Haciendo», sumar a Ana Pérez y seguirla',
  },
  en: {
    regla: 'When a card is moved to “Hecho”, mark it as done and comment “Listo”',
    boton_tarjeta: 'When “Urgente” is pressed on a card, add the label “Urgente” and add whoever presses the button',
    boton_tablero: 'When “Ordenar” is pressed on the board, sort “Por hacer” by due date',
    programado: 'Every Monday and Wednesday at 09:00, create the card “Parte {fecha}” in “Por hacer”',
    vencimiento: '2 days before a card is due, move it to the top of “Haciendo”, add Ana Pérez and follow it',
  },
};

for (const idioma of ['es', 'en']) {
  test(`fraseRegla (${idioma}): una regla de cada tipo`, () => {
    iniciarIdioma(idioma);
    const e = estado();
    for (const [tipo, regla] of Object.entries(REGLAS)) assert.equal(fraseRegla(regla, e, t), ESPERADO[idioma][tipo], tipo);
    iniciarIdioma('es');
  });
}

test('fraseRegla: variantes de disparador, lista borrada y sin acciones', () => {
  iniciarIdioma('es');
  const e = estado();
  const f = (trigger, actions = [{ tipo: 'archivar' }], type = 'regla') => fraseRegla({ type, name: 'x', trigger, actions }, e, t);
  assert.equal(f({ evento: 'tarjeta_movida' }), 'Cuando una tarjeta cambia de lista, archivarla');
  assert.equal(f({ evento: 'tarjeta_movida', listId: '999' }), 'Cuando una tarjeta entra en «(lista borrada)», archivarla');
  assert.equal(f({ evento: 'comentario', contiene: 'urgente', porMi: true }),
    'Cuando se comenta una tarjeta con «urgente» (sólo cuando lo hago yo), archivarla');
  assert.equal(f({ evento: 'tarjeta_creada' }, []), 'Cuando se crea una tarjeta, …');
  assert.equal(f({ frecuencia: 'diaria', hora: '08:30' }, [{ tipo: 'ordenar_lista', listId: '20', fieldName: 'name', order: 'desc' }], 'programado'),
    'Todos los días a las 08:30, ordenar «Por hacer» por nombre (de la Z a la A)');
  assert.equal(f({ frecuencia: 'mensual', dia: 1, hora: '07:00' }, [{ tipo: 'crear_tarjeta', listId: '20', nombre: 'Cierre' }], 'programado'),
    'El día 1 de cada mes a las 07:00, crear la tarjeta «Cierre» en «Por hacer»');
  assert.equal(f({ cuando: 'despues', cantidad: 1, unidad: 'horas', listId: '21' }, [{ tipo: 'quitar_vencimiento' }], 'vencimiento'),
    '1 hora después de que venza una tarjeta en «Haciendo», quitarle el vencimiento');
  assert.equal(f({ evento: 'tarjeta_movida' }, [{ tipo: 'fijar_vencimiento', dias: 0, hora: '18:00' }, { tipo: 'fijar_vencimiento', dias: 3, hora: '09:00' }]),
    'Cuando una tarjeta cambia de lista, ponerle vencimiento hoy a las 18:00 y ponerle vencimiento en 3 días a las 09:00');
});

test('reglaValida: sin acciones', () => {
  assert.deepEqual(reglaValida({ type: 'regla', name: 'R', trigger: { evento: 'tarjeta_movida' }, actions: [] }), ['regla.error.sinAcciones']);
});

test('reglaValida: programado semanal sin días', () => {
  const r = { type: 'programado', name: 'P', trigger: { frecuencia: 'semanal', dias: [], hora: '09:00' },
    actions: [{ tipo: 'crear_tarjeta', listId: '20', nombre: 'Parte' }] };
  assert.deepEqual(reglaValida(r), ['regla.error.sinDias']);
  assert.deepEqual(reglaValida({ ...r, trigger: { ...r.trigger, dias: [5] } }), []);
});

test('reglaValida: las de cada tipo del ejemplo son válidas', () => {
  for (const [tipo, regla] of Object.entries(REGLAS)) assert.deepEqual(reglaValida(regla), [], tipo);
});

test('reglaValida: campos que faltan, sin nombre, acción que pide tarjeta, límites', () => {
  const base = { type: 'regla', name: 'R', trigger: { evento: 'tarjeta_movida' } };
  assert.deepEqual(reglaValida({ ...base, name: '  ', actions: [{ tipo: 'archivar' }] }), ['regla.error.sinNombre']);
  assert.deepEqual(reglaValida({ ...base, trigger: {}, actions: [{ tipo: 'archivar' }] }), ['regla.error.sinEvento']);
  assert.deepEqual(reglaValida({ ...base, actions: [{ tipo: 'mover', listId: '', arriba: false }, { tipo: 'agregar_etiqueta', labelId: '' },
    { tipo: 'agregar_miembro', userId: '' }, { tipo: 'comentar', texto: ' ' }] }),
  ['regla.error.faltaLista', 'regla.error.faltaEtiqueta', 'regla.error.faltaMiembro', 'regla.error.faltaTexto']);
  assert.deepEqual(reglaValida({ ...base, actions: Array.from({ length: 11 }, () => ({ tipo: 'archivar' })) }), ['regla.error.muchasAcciones']);
  assert.deepEqual(reglaValida({ type: 'boton_tablero', name: 'B', trigger: {}, actions: [{ tipo: 'archivar' }] }), ['regla.error.accionSinTarjeta']);
  assert.deepEqual(reglaValida({ type: 'programado', name: 'P', trigger: { frecuencia: 'mensual', dia: 32, hora: '25:00' },
    actions: [{ tipo: 'ordenar_lista', listId: '20', fieldName: 'name' }] }), ['regla.error.hora', 'regla.error.dia']);
  assert.deepEqual(reglaValida({ type: 'vencimiento', name: 'V', trigger: { cuando: 'antes', cantidad: 400, unidad: 'dias' },
    actions: [{ tipo: 'fijar_vencimiento', dias: -1, hora: '09:00' }] }), ['regla.error.cantidad', 'regla.error.dias']);
  assert.deepEqual(reglaValida({ ...base, actions: [{ tipo: 'agregar_checklist', nombre: '', items: [] }, { tipo: 'crear_tarjeta', listId: '20', nombre: '' }] }),
    ['regla.error.faltaNombre']);
});

test('accionesPermitidas y reglaNueva', () => {
  assert.deepEqual(accionesPermitidas('boton_tablero'), ['crear_tarjeta', 'ordenar_lista']);
  assert.deepEqual(accionesPermitidas('programado'), ['crear_tarjeta', 'ordenar_lista']);
  assert.ok(accionesPermitidas('regla').includes('mover'));
  const n = reglaNueva('programado');
  assert.deepEqual(n, { type: 'programado', name: '', trigger: { frecuencia: 'diaria', hora: '09:00' }, actions: [] });
  assert.deepEqual(reglaNueva('regla').trigger, { evento: 'tarjeta_movida' });
  assert.deepEqual(reglaNueva('vencimiento').trigger, { cuando: 'antes', cantidad: 1, unidad: 'dias' });
});

test('limpiarRegla: saca filtros vacíos, lo que no va con el evento o la frecuencia, y renglones vacíos', () => {
  assert.deepEqual(limpiarRegla({ type: 'regla', name: ' R ', trigger: { evento: 'comentario', listId: '20', contiene: '', porMi: false },
    actions: [{ tipo: 'agregar_checklist', nombre: 'QA', items: ['a', ' ', 'b '] }] }),
  { type: 'regla', name: 'R', trigger: { evento: 'comentario' }, actions: [{ tipo: 'agregar_checklist', nombre: 'QA', items: ['a', 'b'] }] });
  assert.deepEqual(limpiarRegla({ type: 'programado', name: 'P', trigger: { frecuencia: 'diaria', hora: '09:00', dias: [2], dia: 3 }, actions: [] }).trigger,
    { frecuencia: 'diaria', hora: '09:00' });
  assert.deepEqual(limpiarRegla({ type: 'programado', name: 'P', trigger: { frecuencia: 'semanal', hora: '09:00', dias: [5, 1, 5] }, actions: [] }).trigger,
    { frecuencia: 'semanal', hora: '09:00', dias: [1, 5] });
  assert.deepEqual(limpiarRegla({ type: 'regla', name: 'R', trigger: { evento: 'vencimiento_hecho', valor: false }, actions: [] }).trigger,
    { evento: 'vencimiento_hecho', valor: false });
});

test('textoCorreComo, reglasDe y botonesActivos', () => {
  iniciarIdioma('es');
  const s = crearStore();
  s.aplicar(JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8')), 'boards');
  assert.equal(textoCorreComo({ creatorUserId: '2', creatorUserName: 'Bruno' }, s.estado), 'Corre como Bruno');
  assert.equal(textoCorreComo({ creatorUserId: '1' }, s.estado), 'Corre como Ana Pérez');
  assert.equal(textoCorreComo({ creatorUserId: null }, s.estado), null);
  const r = (id, type, isActive, createdAt, boardId = '10') => ({ id, boardId, type, name: id, trigger: {}, actions: [], isActive, createdAt });
  s.aplicar({ items: [r('3', 'boton_tarjeta', true, '2026-11-30T10:00:02.000Z'), r('1', 'boton_tarjeta', true, '2026-11-30T10:00:00.000Z'),
    r('2', 'boton_tarjeta', false, '2026-11-30T10:00:01.000Z'), r('4', 'boton_tablero', true, '2026-11-30T10:00:03.000Z'),
    r('5', 'boton_tarjeta', true, '2026-11-30T10:00:04.000Z', '11')] }, 'xRules');
  assert.deepEqual(reglasDe(s.estado, '10').map((x) => x.id), ['1', '2', '3', '4']);
  assert.deepEqual(botonesActivos(s.estado, '10', 'boton_tarjeta').map((x) => x.id), ['1', '3']);
});

test('reglaValida: «que diga» sólo espacios o largo, e ítems de checklist de más de 1024 (como x_texto del servidor)', () => {
  const base = { type: 'regla', name: 'R', actions: [{ tipo: 'archivar' }] };
  assert.deepEqual(reglaValida({ ...base, trigger: { evento: 'comentario', contiene: '   ' } }), ['regla.error.contiene']);
  assert.deepEqual(reglaValida({ ...base, trigger: { evento: 'comentario', contiene: 'x'.repeat(201) } }), ['regla.error.contiene']);
  assert.deepEqual(reglaValida({ ...base, trigger: { evento: 'comentario', contiene: 'urgente' } }), []);
  assert.deepEqual(reglaValida(limpiarRegla({ ...base, trigger: { evento: 'comentario', contiene: '  ' } })), ['regla.error.contiene']);
  assert.deepEqual(reglaValida({ ...base, trigger: { evento: 'tarjeta_movida' },
    actions: [{ tipo: 'agregar_checklist', nombre: 'QA', items: ['ok', 'y'.repeat(1025)] }] }), ['regla.error.itemLargo']);
});

test('problemaLegible: el campo del 400 en palabras de la interfaz', () => {
  iniciarIdioma('es');
  assert.equal(problemaLegible('Invalid "actions[1].listId": List not found in this board.'), 'Acción 2 · listId · List not found in this board.');
  assert.equal(problemaLegible('Invalid "trigger.labelId": Label not found in this board.'), 'Cuando… · labelId · Label not found in this board.');
  assert.equal(problemaLegible('Invalid "actions": At least one action is required.'), 'actions · At least one action is required.');
  assert.equal(problemaLegible('raro'), 'raro');
});

test('textoDetalle y textoEstado: los textos del servidor se traducen; lo desconocido queda tal cual', () => {
  iniciarIdioma('en');
  assert.equal(textoDetalle('La lista ya no está en el tablero'), 'The list is no longer on the board.');
  assert.equal(textoDetalle('Acción 2 (mover): La lista ya no está en el tablero'), 'Action 2 (Move the card): The list is no longer on the board.');
  assert.equal(textoDetalle('Acción 1 (comentar): 403 Not enough rights'), 'Action 1 (Comment): 403 Not enough rights');
  assert.equal(textoDetalle('Límite de 30 ejecuciones por minuto'), 'It hit the limit of 30 runs per minute.');
  assert.equal(textoDetalle('Límite de 300 ejecuciones por minuto en el tablero'), 'The board hit the limit of 300 runs per minute.');
  assert.equal(textoDetalle('1 acción'), '1 action done.');
  assert.equal(textoDetalle('3 acciones'), '3 actions done.');
  assert.equal(textoDetalle('Algo nuevo del servidor'), 'Algo nuevo del servidor');
  assert.equal(textoDetalle(null), '');
  assert.equal(textoEstado('error'), 'Error');
  assert.equal(textoEstado('omitida'), 'Skipped');
  assert.equal(textoEstado('rara'), 'rara');
  iniciarIdioma('es');
  assert.equal(textoDetalle('El creador de la regla ya no tiene permiso'), 'Quien es responsable de la regla ya no puede editar el tablero.');
});
