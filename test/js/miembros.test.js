import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import {
  esEmail, puedeAgregarOtros, candidatosTablero, candidatosGerente, cambiosDeRol, miembrosDeTablero, tablerosConMiembros,
  puedeAdministrarGerentes, claveErrorMiembros,
} from '../../app/web/assets/js/pantallas/tablero/miembros.js';

function estadoCon() {
  const store = crearStore();
  store.lote(() => {
    store.upsert('projects', { id: 'p', name: 'Soporte', ownerProjectManagerId: null });
    store.upsert('projects', { id: 'priv', name: 'Privado', ownerProjectManagerId: 'pm9' });
    store.upsert('boards', { id: 'b1', projectId: 'p', name: 'Mesa', position: 2 });
    store.upsert('boards', { id: 'b2', projectId: 'p', name: 'Incidentes', position: 1 });
    store.upsert('boards', { id: 'b3', projectId: 'otro', name: 'Ajeno', position: 1 });
    store.upsert('users', { id: 'u1', name: 'Ana Pérez', username: 'ana', role: 'admin' });
    store.upsert('users', { id: 'u2', name: 'Bruno Díaz', username: 'bruno', role: 'boardUser' });
    store.upsert('users', { id: 'u3', name: 'Carla Gómez', username: 'carla', role: 'projectOwner' });
    store.upsert('users', { id: 'u4', name: 'Dora', username: 'dora', role: 'boardUser', isDeactivated: true });
    store.upsert('boardMemberships', { id: 'm1', boardId: 'b1', userId: 'u1', role: 'editor', canComment: null });
    store.upsert('boardMemberships', { id: 'm2', boardId: 'b1', userId: 'u2', role: 'viewer', canComment: false });
    store.upsert('boardMemberships', { id: 'm3', boardId: 'b2', userId: 'u2', role: 'editor', canComment: null });
    store.upsert('projectManagers', { id: 'pm1', projectId: 'p', userId: 'u1' });
  });
  return store.estado;
}

test('esEmail acepta correos razonables y rechaza el resto', () => {
  assert.equal(esEmail('prueba+humo@intellihelp.tech'), true);
  assert.equal(esEmail('  ana@x.com '), true);
  for (const mal of ['', 'ana', 'ana@', '@x.com', 'a b@x.com', 'ana@x', 'a@@x.com']) assert.equal(esEmail(mal), false, mal);
});

test('sólo un manager admin o projectOwner agrega a otras personas', () => {
  assert.equal(puedeAgregarOtros({ role: 'admin' }, { administrar: true }), true);
  assert.equal(puedeAgregarOtros({ role: 'projectOwner' }, { administrar: true }), true);
  assert.equal(puedeAgregarOtros({ role: 'boardUser' }, { administrar: true }), false);
  assert.equal(puedeAgregarOtros({ role: 'admin' }, { administrar: false }), false);
});

test('cambiosDeRol: editor no comenta (null); lector comenta sólo si se pide', () => {
  assert.deepEqual(cambiosDeRol('editor', true), { role: 'editor', canComment: null });
  assert.deepEqual(cambiosDeRol('viewer', true), { role: 'viewer', canComment: true });
  assert.deepEqual(cambiosDeRol('viewer', false), { role: 'viewer', canComment: false });
  assert.deepEqual(cambiosDeRol('viewer', undefined), { role: 'viewer', canComment: false });
});

test('miembrosDeTablero ordena por nombre y descarta membresías sin usuario cargado', () => {
  const e = estadoCon();
  e.boardMemberships.set('m9', { id: 'm9', boardId: 'b1', userId: 'nadie', role: 'viewer', canComment: false });
  assert.deepEqual(miembrosDeTablero(e, 'b1').map((x) => x.u.id), ['u1', 'u2']);
});

test('candidatosTablero: usuarios conocidos, activos, que no son miembros; suma los extra sin repetir', () => {
  const e = estadoCon();
  assert.deepEqual(candidatosTablero(e, 'b1').map((u) => u.id), ['u3']);
  assert.deepEqual(candidatosTablero(e, 'b2').map((u) => u.id), ['u1', 'u3']);
  const extra = [{ id: 'u5', name: 'Alba', username: 'alba' }, { id: 'u3', name: 'Carla Gómez' }, { id: 'u6', name: 'X', isDeactivated: true }];
  assert.deepEqual(candidatosTablero(e, 'b1', extra).map((u) => u.id), ['u5', 'u3']);
});

test('candidatosGerente: sólo admin o projectOwner activos que no son gerentes del espacio', () => {
  const e = estadoCon();
  assert.deepEqual(candidatosGerente(e, 'p').map((u) => u.id), ['u3']);
  assert.deepEqual(candidatosGerente(e, 'p', [{ id: 'u7', name: 'Zoe', role: 'admin' }, { id: 'u8', name: 'Y', role: 'boardUser' }]).map((u) => u.id), ['u3', 'u7']);
});

test('puedeAdministrarGerentes: admin o manager, y nunca en un espacio privado', () => {
  const e = estadoCon();
  assert.equal(puedeAdministrarGerentes(e, 'p', { id: 'u1', role: 'boardUser' }), true); // manager
  assert.equal(puedeAdministrarGerentes(e, 'p', { id: 'u3', role: 'admin' }), true);
  assert.equal(puedeAdministrarGerentes(e, 'p', { id: 'u2', role: 'projectOwner' }), false);
  assert.equal(puedeAdministrarGerentes(e, 'priv', { id: 'u3', role: 'admin' }), false);
  assert.equal(puedeAdministrarGerentes(e, 'nada', { id: 'u3', role: 'admin' }), false);
});

test('tablerosConMiembros: los tableros del espacio por posición, con sus miembros', () => {
  const e = estadoCon();
  const r = tablerosConMiembros(e, 'p');
  assert.deepEqual(r.map((x) => x.board.id), ['b2', 'b1']);
  assert.deepEqual(r[1].miembros.map((x) => x.u.id), ['u1', 'u2']);
});

test('claveErrorMiembros traduce los mensajes conocidos de la API', () => {
  assert.equal(claveErrorMiembros({ status: 409, message: 'User already board member' }), 'miembros.error.yaMiembro');
  assert.equal(claveErrorMiembros({ status: 409, message: 'Active limit reached' }), 'miembros.error.limite');
  assert.equal(claveErrorMiembros({ status: 422, message: 'User is deactivated' }), 'miembros.error.desactivado');
  assert.equal(claveErrorMiembros({ status: 422, message: 'Must not be last' }), 'miembros.error.ultimoGerente');
  assert.equal(claveErrorMiembros({ status: 422, message: 'User must be admin or project owner' }), 'miembros.error.soloAdmins');
  assert.equal(claveErrorMiembros({ status: 500, message: 'x' }), null);
});

test('cargarMiembrosDelEspacio: de a 4, sin repetir tableros ya pedidos, y devuelve los que fallan', async () => {
  const { cargarMiembrosDelEspacio } = await import('../../app/web/assets/js/pantallas/tablero/miembros.js');
  const store = crearStore();
  for (let i = 1; i <= 9; i++) store.upsert('boards', { id: `x${i}`, projectId: 'px', name: `B${i}`, position: i });
  let activas = 0; let maxima = 0; const pedidos = [];
  const original = globalThis.fetch;
  globalThis.fetch = async (url) => {
    const id = /boards\/(\w+)/.exec(String(url))[1];
    pedidos.push(id);
    activas++; maxima = Math.max(maxima, activas);
    await new Promise((r) => setTimeout(r, 5));
    activas--;
    const ok = id !== 'x3';
    return { ok, status: ok ? 200 : 500, text: async () => JSON.stringify(ok ? { item: { id }, included: { boardMemberships: [], users: [] } } : { code: 'E', message: 'x' }) };
  };
  try {
    const silencio = console.error; console.error = () => {};
    const fallidos = await cargarMiembrosDelEspacio(store, 'px');
    assert.ok(maxima <= 4, `concurrencia ${maxima}`);
    assert.deepEqual(fallidos, ['x3']);
    pedidos.length = 0;
    assert.deepEqual(await cargarMiembrosDelEspacio(store, 'px'), ['x3']);
    assert.deepEqual(pedidos, ['x3']); // sólo reintenta el que falló
    console.error = silencio;
  } finally { globalThis.fetch = original; }
});
