import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cuadradoCentral, camposBloqueados, aNuloSiVacio, codigoIdioma, pareceIthos, mensajeErrorUsuario }
  from '../../app/web/assets/js/pantallas/perfil.js';
import { puedeCambiarEstado, textoEventos, eventosAParametros, ordenarUsuarios, usuarioParaTabla }
  from '../../app/web/assets/js/pantallas/admin.js';
import { ErrorApi } from '../../app/web/assets/js/nucleo/api.js';
import es from '../../app/web/assets/js/i18n/es.js';

test('cuadradoCentral: recorta el lado menor, centrado, y limita el tamaño final', () => {
  assert.deepEqual(cuadradoCentral(800, 600), { sx: 100, sy: 0, lado: 600, destino: 512 });
  assert.deepEqual(cuadradoCentral(300, 900), { sx: 0, sy: 300, lado: 300, destino: 300 });
  assert.deepEqual(cuadradoCentral(0, 10), null);
});

test('camposBloqueados: lockedFieldNames del servidor, nada si no vino', () => {
  const b = camposBloqueados({ lockedFieldNames: ['email', 'password', 'name', 'role', 'username'] });
  assert.ok(b.name && b.email && b.username && b.password);
  const libre = camposBloqueados({});
  assert.ok(!libre.name && !libre.username);
  // el correo no se edita nunca (viene de ITHub)
  assert.ok(libre.email);
});

test('aNuloSiVacio: texto vacío = null (la API no acepta vacío)', () => {
  assert.equal(aNuloSiVacio('  '), null);
  assert.equal(aNuloSiVacio(' Ana '), 'Ana');
  assert.equal(aNuloSiVacio(null), null);
});

test('codigoIdioma: es-* y en-* a los códigos que acepta la API', () => {
  assert.equal(codigoIdioma('es'), 'es-ES');
  assert.equal(codigoIdioma('en'), 'en-US');
});

test('pareceIthos: usuario, nombre o correo con "ithos"', () => {
  assert.ok(pareceIthos({ username: 'ithos' }));
  assert.ok(pareceIthos({ name: 'ITHOS Bot' }));
  assert.ok(pareceIthos({ email: 'ithos@intellihelp.tech' }));
  assert.ok(!pareceIthos({ name: 'Ana', username: 'ana', email: 'ana@x.com' }));
});

test('mensajeErrorUsuario: traduce conflictos conocidos', () => {
  const t = (k) => k;
  assert.equal(mensajeErrorUsuario(new ErrorApi('Username already in use', 409), t), 'perfil.usuarioEnUso');
  assert.equal(mensajeErrorUsuario(new ErrorApi('Invalid current password', 403), t), 'perfil.contrasenaMal');
  assert.equal(mensajeErrorUsuario(new Error('x'), t), 'perfil.errorGuardar');
});

test('puedeCambiarEstado: no a uno mismo', () => {
  assert.equal(puedeCambiarEstado({ id: '1' }, { id: '1' }), false);
  assert.equal(puedeCambiarEstado({ id: '2' }, { id: '1' }), true);
});

test('textoEventos / eventosAParametros: lista <-> texto separado por comas', () => {
  assert.equal(textoEventos(['a', 'b']), 'a,b');
  assert.equal(textoEventos('a,b'), 'a,b');
  assert.equal(textoEventos(null), '');
  assert.deepEqual(eventosAParametros(' cardCreate, cardUpdate ,', ''), { events: 'cardCreate,cardUpdate', excludedEvents: null });
  assert.deepEqual(eventosAParametros('', 'x'), { events: null, excludedEvents: 'x' });
  assert.deepEqual(eventosAParametros('', ''), { events: null, excludedEvents: null });
});

test('ordenarUsuarios: activos primero, por nombre', () => {
  const r = ordenarUsuarios([
    { id: '1', name: 'Zoe' }, { id: '2', name: 'ana', isDeactivated: true }, { id: '3', name: 'Beto' },
  ]).map((u) => u.id);
  assert.deepEqual(r, ['3', '1', '2']);
});

test('usuarioParaTabla: rol bloqueado y estado', () => {
  const u = usuarioParaTabla({ id: '2', name: 'Ana', role: 'admin', isSsoUser: true, lockedFieldNames: ['role'], isDeactivated: false }, { id: '1' });
  assert.equal(u.rolBloqueado, true);
  assert.equal(u.esYo, false);
  assert.equal(u.activo, true);
});

test('i18n: todas las claves del perfil y la administración existen en es', () => {
  for (const k of ['perfil', 'clave', 'admin']) assert.ok(es[k]);
});
