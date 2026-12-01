import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { configurarApi, pedir, ErrorApi } from '../../app/web/assets/js/nucleo/api.js';

let llamadas;
let respuesta;
let vencida;
beforeEach(() => {
  llamadas = [];
  vencida = 0;
  configurarApi({ csrf: 'tok123', alNoAutorizado: () => { vencida++; } });
  globalThis.fetch = async (url, init) => {
    llamadas.push({ url, init });
    const { status, cuerpo } = respuesta;
    return new Response(cuerpo === undefined ? null : JSON.stringify(cuerpo), { status });
  };
});

test('GET sin CSRF, POST con CSRF y cuerpo JSON', async () => {
  respuesta = { status: 200, cuerpo: { item: { id: '1' } } };
  assert.deepEqual(await pedir('GET', '/api/boards/1'), { item: { id: '1' } });
  assert.equal(llamadas[0].init.headers['X-CSRF-Token'], undefined);
  assert.equal(llamadas[0].init.credentials, 'same-origin');
  await pedir('POST', '/api/lists/1/cards', { name: 'x' });
  assert.equal(llamadas[1].init.headers['X-CSRF-Token'], 'tok123');
  assert.equal(llamadas[1].init.headers['Content-Type'], 'application/json');
  assert.equal(llamadas[1].init.body, '{"name":"x"}');
});

test('error de la API es ErrorApi con status y code', async () => {
  respuesta = { status: 400, cuerpo: { code: 'E_MISSING_OR_INVALID_PARAMS', message: 'Invalid name' } };
  await assert.rejects(pedir('PATCH', '/api/cards/1', {}), (e) =>
    e instanceof ErrorApi && e.status === 400 && e.code === 'E_MISSING_OR_INVALID_PARAMS' && e.message === 'Invalid name');
  assert.equal(vencida, 0);
});

test('el 400 trae sus problems en ErrorApi; sin ellos queda []', async () => {
  respuesta = { status: 400, cuerpo: { code: 'E_MISSING_OR_INVALID_PARAMS', message: 'x', problems: ['Invalid "name": Value is required.', 3] } };
  await assert.rejects(pedir('POST', '/api/x/boards/1/rules', {}), (e) => e instanceof ErrorApi
    && JSON.stringify(e.problems) === JSON.stringify(['Invalid "name": Value is required.']));
  respuesta = { status: 422, cuerpo: { code: 'E_RULE_LIMIT', message: 'Too many rules in this board' } };
  await assert.rejects(pedir('POST', '/api/x/boards/1/rules', {}), (e) => e.code === 'E_RULE_LIMIT' && Array.isArray(e.problems) && !e.problems.length);
});

test('401 avisa sesión vencida; otro 403 no', async () => {
  respuesta = { status: 401, cuerpo: { code: 'E_UNAUTHORIZED', message: 'Access token is missing' } };
  await assert.rejects(pedir('GET', '/api/projects'), ErrorApi);
  assert.equal(vencida, 1);
  respuesta = { status: 403, cuerpo: { code: 'E_FORBIDDEN', message: 'Not enough rights' } };
  await assert.rejects(pedir('POST', '/api/projects', {}), ErrorApi);
  assert.equal(vencida, 1);
});

test('403 de CSRF avisa sesión vencida', async () => {
  respuesta = { status: 403, cuerpo: { code: 'E_FORBIDDEN', message: 'CSRF token missing or invalid' } };
  await assert.rejects(pedir('POST', '/api/projects', {}), ErrorApi);
  assert.equal(vencida, 1);
});

test('varias llamadas vencidas a la vez avisan una sola vez', async () => {
  respuesta = { status: 401, cuerpo: { code: 'E_UNAUTHORIZED', message: 'Access token is missing' } };
  const r = await Promise.allSettled([pedir('GET', '/a'), pedir('GET', '/b'), pedir('POST', '/c', {})]);
  assert.ok(r.every((x) => x.status === 'rejected' && x.reason instanceof ErrorApi));
  assert.equal(vencida, 1);
});

test('204 sin cuerpo da objeto vacío', async () => {
  respuesta = { status: 204, cuerpo: undefined };
  assert.deepEqual(await pedir('DELETE', '/api/x/stars/1'), {});
});

test('X-Tareas-Version distinto de la versión de la página avisa una sola vez', async () => {
  const nuevas = [];
  configurarApi({ csrf: 't', version: 'aaaaaaaaaa', alVersionNueva: (v) => nuevas.push(v) });
  let version = 'aaaaaaaaaa';
  globalThis.fetch = async () => new Response('{}', { status: 200, headers: { 'X-Tareas-Version': version } });
  await pedir('GET', '/api/changes');
  assert.deepEqual(nuevas, []);
  version = 'bbbbbbbbbb';
  await pedir('GET', '/api/changes');
  await pedir('GET', '/api/changes');
  assert.deepEqual(nuevas, ['bbbbbbbbbb']);
  // También en una respuesta de error (el deploy pudo romper la ruta vieja).
  version = 'cccccccccc';
  globalThis.fetch = async () => new Response('{"message":"x"}', { status: 404, headers: { 'X-Tareas-Version': version } });
  await assert.rejects(pedir('GET', '/api/x'), ErrorApi);
  assert.deepEqual(nuevas, ['bbbbbbbbbb', 'cccccccccc']);
});

test('sin X-Tareas-Version o sin versión propia no avisa', async () => {
  const nuevas = [];
  configurarApi({ csrf: 't', version: 'aaaaaaaaaa', alVersionNueva: (v) => nuevas.push(v) });
  globalThis.fetch = async () => new Response('{}', { status: 200 });
  await pedir('GET', '/api/changes');
  configurarApi({ csrf: 't', version: null, alVersionNueva: (v) => nuevas.push(v) });
  globalThis.fetch = async () => new Response('{}', { status: 200, headers: { 'X-Tareas-Version': 'bbbbbbbbbb' } });
  await pedir('GET', '/api/changes');
  assert.deepEqual(nuevas, []);
});
