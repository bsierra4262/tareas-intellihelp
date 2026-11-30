import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import {
  guardarBorrador, leerBorrador, borrarBorrador, claveBorrador, purgarBorradores, borrarBorradoresDe,
  registrarEdicion, hayEdicionesSinGuardar,
} from '../../app/web/assets/js/nucleo/borradores.js';

/** localStorage falso (mismo contrato que el del navegador). */
function almacenFalso() {
  const datos = new Map();
  return {
    datos,
    getItem: (k) => (datos.has(k) ? datos.get(k) : null),
    setItem: (k, v) => { datos.set(k, String(v)); },
    removeItem: (k) => { datos.delete(k); },
    key: (i) => [...datos.keys()][i] ?? null,
    get length() { return datos.size; },
  };
}

const DIA = 24 * 3600e3;

beforeEach(() => {
  globalThis.localStorage = almacenFalso();
});

test('claveBorrador arma tareas.borrador.<userId>.<cardId>.<campo>', () => {
  assert.equal(claveBorrador('1', '55', 'descripcion'), 'tareas.borrador.1.55.descripcion');
});

test('guardar, leer y borrar', () => {
  const k = claveBorrador('1', '55', 'descripcion');
  assert.equal(leerBorrador(k), null);
  guardarBorrador(k, 'texto a medias');
  assert.equal(leerBorrador(k), 'texto a medias');
  assert.ok(localStorage.getItem(k).includes('texto a medias'));
  borrarBorrador(k);
  assert.equal(leerBorrador(k), null);
  assert.equal(localStorage.getItem(k), null);
});

test('guardar texto vacío borra el borrador', () => {
  const k = claveBorrador('1', '55', 'comentario');
  guardarBorrador(k, 'algo');
  guardarBorrador(k, '   ');
  assert.equal(leerBorrador(k), null);
});

test('uno de hace 8 días vence (devuelve null y se borra); uno de 6 días no', () => {
  const k = claveBorrador('1', '55', 'descripcion');
  const ahora = Date.now();
  guardarBorrador(k, 'viejo', ahora - 8 * DIA);
  assert.equal(leerBorrador(k, ahora), null);
  assert.equal(localStorage.getItem(k), null);
  guardarBorrador(k, 'reciente', ahora - 6 * DIA);
  assert.equal(leerBorrador(k, ahora), 'reciente');
});

test('purgarBorradores saca los vencidos y deja lo demás', () => {
  const ahora = Date.now();
  guardarBorrador(claveBorrador('1', '1', 'descripcion'), 'viejo', ahora - 9 * DIA);
  guardarBorrador(claveBorrador('1', '2', 'descripcion'), 'nuevo', ahora);
  localStorage.setItem('tareas.borrador.1.3.descripcion', '{roto');
  localStorage.setItem('otra.cosa', 'x');
  purgarBorradores(ahora);
  assert.deepEqual([...localStorage.datos.keys()].sort(), ['otra.cosa', 'tareas.borrador.1.2.descripcion']);
});

test('borrarBorradoresDe saca sólo los de ese usuario', () => {
  guardarBorrador(claveBorrador('1', '5', 'descripcion'), 'a');
  guardarBorrador(claveBorrador('1', '6', 'comentario'), 'b');
  guardarBorrador(claveBorrador('12', '5', 'descripcion'), 'c');
  borrarBorradoresDe('1');
  assert.deepEqual([...localStorage.datos.keys()], ['tareas.borrador.12.5.descripcion']);
});

test('valor que no es JSON válido se ignora', () => {
  localStorage.setItem('tareas.borrador.1.9.descripcion', 'no es json');
  assert.equal(leerBorrador('tareas.borrador.1.9.descripcion'), null);
});

test('si localStorage tira (o no existe), no rompe', () => {
  globalThis.localStorage = {
    getItem() { throw new Error('bloqueado'); },
    setItem() { throw new Error('QuotaExceededError'); },
    removeItem() { throw new Error('bloqueado'); },
    key() { throw new Error('bloqueado'); },
    get length() { throw new Error('bloqueado'); },
  };
  const k = claveBorrador('1', '55', 'descripcion');
  assert.doesNotThrow(() => guardarBorrador(k, 'x'));
  assert.equal(leerBorrador(k), null);
  assert.doesNotThrow(() => borrarBorrador(k));
  assert.doesNotThrow(() => purgarBorradores());
  assert.doesNotThrow(() => borrarBorradoresDe('1'));
  delete globalThis.localStorage;
  assert.doesNotThrow(() => guardarBorrador(k, 'x'));
  assert.equal(leerBorrador(k), null);
});

test('ediciones abiertas: hayEdicionesSinGuardar mira los editores registrados hasta que se dan de baja', () => {
  let sucio = false;
  const baja = registrarEdicion(() => sucio);
  assert.equal(hayEdicionesSinGuardar(), false);
  sucio = true;
  assert.equal(hayEdicionesSinGuardar(), true);
  baja();
  assert.equal(hayEdicionesSinGuardar(), false);
  // Un editor que falla al responder no rompe la pregunta.
  const baja2 = registrarEdicion(() => { throw new Error('x'); });
  assert.equal(hayEdicionesSinGuardar(), false);
  baja2();
});
