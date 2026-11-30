import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { aplicarTema, elegirTema, temaElegido } from '../../app/web/assets/js/nucleo/tema.js';
import { configurarApi } from '../../app/web/assets/js/nucleo/api.js';

let raiz;
let pedidos;

beforeEach(() => {
  const attrs = new Map();
  raiz = {
    attrs,
    setAttribute: (n, v) => attrs.set(n, v),
    removeAttribute: (n) => attrs.delete(n),
  };
  globalThis.document = { documentElement: raiz };
  pedidos = [];
  configurarApi({ csrf: 'tok' });
});

const responder = (status, cuerpo) => {
  globalThis.fetch = async (url, op) => {
    pedidos.push({ url, metodo: op.method, cuerpo: JSON.parse(op.body), csrf: op.headers['X-CSRF-Token'] });
    return { status, text: async () => JSON.stringify(cuerpo) };
  };
};

test('aplicarTema: sistema quita el atributo; desconocido cuenta como sistema', () => {
  aplicarTema('oscuro');
  assert.equal(raiz.attrs.get('data-tema'), 'oscuro');
  aplicarTema('sistema');
  assert.equal(raiz.attrs.has('data-tema'), false);
  aplicarTema('toString');
  assert.equal(temaElegido(), 'sistema');
});

test('elegirTema guarda en inglés con CSRF', async () => {
  aplicarTema('claro');
  responder(200, { item: { theme: 'dark', emailNotifications: 'instant' } });
  await elegirTema('oscuro');
  assert.deepEqual(pedidos, [{ url: '/api/x/me/preferences', metodo: 'PATCH', cuerpo: { theme: 'dark' }, csrf: 'tok' }]);
  assert.equal(raiz.attrs.get('data-tema'), 'oscuro');
});

test('si el guardado falla vuelve al tema anterior y tira el error', async () => {
  aplicarTema('claro');
  responder(500, { code: 'E_INTERNAL', message: 'boom' });
  await assert.rejects(elegirTema('oscuro'), { name: 'ErrorApi', status: 500 });
  assert.equal(temaElegido(), 'claro');
  assert.equal(raiz.attrs.get('data-tema'), 'claro');
});
