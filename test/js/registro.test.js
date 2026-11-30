// Aviso "Hay una versión nueva — Recargar" (app/web/assets/js/pwa/registro.js): no se pierde lo que se está editando.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { recargarConCuidado, versionDeSw } from '../../app/web/assets/js/pwa/registro.js';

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
