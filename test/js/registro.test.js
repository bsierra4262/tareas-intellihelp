// Aviso "Hay una versión nueva — Recargar" (app/web/assets/js/pwa/registro.js): no se pierde lo que se está editando.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  recargarConCuidado, versionDeSw, hayVersionNueva, avisarVersionNueva, esFallaDeCarga, avisarFallaDeCarga,
  _reiniciarAviso,
} from '../../app/web/assets/js/pwa/registro.js';

test('versionDeSw lee el ?v= del script', () => {
  assert.equal(versionDeSw('/sw.js?v=abc'), 'abc');
  assert.equal(versionDeSw('/sw.js'), null);
});

test('recargarConCuidado: sin cambios sin guardar recarga sin preguntar', async () => {
  let preguntas = 0;
  let recargas = 0;
  const r = await recargarConCuidado({ hayCambios: () => false, preguntar: async () => { preguntas++; return true; }, recargar: () => { recargas++; } });
  assert.equal(r, true);
  assert.deepEqual([preguntas, recargas], [0, 1]);
});

test('recargarConCuidado: con un editor sin guardar pregunta antes y respeta el "no"', async () => {
  let recargas = 0;
  const recargar = () => { recargas++; };
  assert.equal(await recargarConCuidado({ hayCambios: () => true, preguntar: async () => false, recargar }), false);
  assert.equal(recargas, 0);
  assert.equal(await recargarConCuidado({ hayCambios: () => true, preguntar: async () => true, recargar }), true);
  assert.equal(recargas, 1);
});

test('hayVersionNueva: registra el SW de la versión nueva y avisa una sola vez', () => {
  _reiniciarAviso();
  const registros = [];
  const avisos = [];
  const sw = { register: (url, op) => { registros.push([url, op.scope]); return Promise.resolve({}); } };
  const mostrar = (texto, op) => avisos.push(op);
  hayVersionNueva('bbbbbbbbbb', { sw, seguro: true, mostrar });
  hayVersionNueva('bbbbbbbbbb', { sw, seguro: true, mostrar });
  assert.deepEqual(registros, [['/sw.js?v=bbbbbbbbbb', '/']]);
  assert.equal(avisos.length, 1);
  assert.equal(avisos[0].ms, 0); // queda hasta que la persona actúe
  assert.equal(typeof avisos[0].accion.alHacer, 'function');
  // Otra versión más (dos deploys seguidos) registra ese SW, pero el aviso ya está a la vista.
  hayVersionNueva('cccccccccc', { sw, seguro: true, mostrar });
  assert.equal(registros.length, 2);
  assert.equal(avisos.length, 1);
});

test('hayVersionNueva sin service worker (http, navegador viejo) igual avisa', () => {
  _reiniciarAviso();
  const avisos = [];
  hayVersionNueva('bbbbbbbbbb', { sw: undefined, seguro: false, mostrar: (t, op) => avisos.push(op) });
  assert.equal(avisos.length, 1);
});

test('avisarVersionNueva: "Recargar" con un editor sin guardar respeta el "no" y vuelve a avisar', async () => {
  _reiniciarAviso();
  const avisos = [];
  let recargas = 0;
  const mostrar = (t, op) => avisos.push(op);
  assert.equal(avisarVersionNueva(() => { recargas++; }, { mostrar, hayCambios: () => true, preguntar: async () => false }), true);
  assert.equal(avisarVersionNueva(() => { recargas++; }, { mostrar }), false); // ya está a la vista
  await avisos[0].accion.alHacer();
  assert.equal(recargas, 0);
  assert.equal(avisos.length, 2); // el aviso vuelve
});

test('esFallaDeCarga: import() roto por un deploy sí; un error cualquiera no', () => {
  assert.equal(esFallaDeCarga(new TypeError('Failed to fetch dynamically imported module: https://x/a.js')), true);
  assert.equal(esFallaDeCarga(new TypeError('error loading dynamically imported module')), true);
  assert.equal(esFallaDeCarga(new TypeError('Importing a module script failed.')), true);
  assert.equal(esFallaDeCarga(new SyntaxError("The requested module './x.js' does not provide an export named 'y'")), true);
  assert.equal(esFallaDeCarga(new TypeError("Cannot read properties of undefined (reading 'id')")), false);
  assert.equal(esFallaDeCarga(new Error('boom')), false);
});

test('avisarFallaDeCarga: un import roto ofrece recargar en vez del error genérico', () => {
  _reiniciarAviso();
  const errorOriginal = console.error;
  console.error = () => {};
  try {
    const avisos = [];
    const mostrar = (texto, op) => avisos.push(op);
    avisarFallaDeCarga(new TypeError("Cannot read properties of null (reading 'x')"), { mostrar });
    assert.equal(avisos[0].tipo, 'error'); // un bug: el genérico
    avisarFallaDeCarga(new TypeError('Failed to fetch dynamically imported module: /assets/v/x/js/a.js'), { mostrar });
    assert.equal(avisos[1].ms, 0); // el de versión nueva, con "Recargar"
    assert.equal(typeof avisos[1].accion.alHacer, 'function');
    // El aviso ya quedó tomado: otro avisarVersionNueva no muestra un segundo.
    assert.equal(avisarVersionNueva(() => {}, { mostrar: () => assert.fail('dos avisos') }), false);
  } finally { console.error = errorOriginal; }
});
