// Modal: a dónde vuelve el foco al cerrar (componentes/modal.js).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { focoAlCerrar } from '../../app/web/assets/js/componentes/modal.js';

const nodo = (isConnected) => ({ isConnected, focus() {} });

test('focoAlCerrar: vuelve al disparador si sigue en la página', () => {
  const disparador = nodo(true);
  assert.equal(focoAlCerrar(disparador, () => nodo(true)), disparador);
});

test('focoAlCerrar: si el disparador se fue (la tarjeta se movió o archivó), usa el respaldo', () => {
  const respaldo = nodo(true);
  assert.equal(focoAlCerrar(nodo(false), () => respaldo), respaldo);
  assert.equal(focoAlCerrar(null, () => respaldo), respaldo);
  // Sin respaldo, o con un respaldo que tampoco está: nada (el navegador deja el foco en body).
  assert.equal(focoAlCerrar(nodo(false), null), null);
  assert.equal(focoAlCerrar(nodo(false), () => nodo(false)), null);
  assert.equal(focoAlCerrar(nodo(false), () => { throw new Error('x'); }), null);
});
