import { test } from 'node:test';
import assert from 'node:assert/strict';
import { resolverRuta } from '../../app/web/assets/js/nucleo/rutas.js';

test('resolverRuta: tablero con query', () => {
  assert.deepEqual(resolverRuta('/boards/123?vista=calendario'),
    { nombre: 'tablero', params: { id: '123' }, query: { vista: 'calendario' } });
});

test('resolverRuta: las pantallas de la Task 1', () => {
  const casos = {
    '/': 'inicio', '/projects/5': 'espacio', '/cards/9': 'tarjeta', '/mis-tarjetas': 'misTarjetas',
    '/buscar?q=hola': 'buscar', '/notificaciones': 'notificaciones', '/perfil': 'perfil', '/admin': 'admin',
    '/boards/7/': 'tablero',
  };
  for (const [path, nombre] of Object.entries(casos)) assert.equal(resolverRuta(path).nombre, nombre, path);
  assert.deepEqual(resolverRuta('/cards/9').params, { id: '9' });
  assert.deepEqual(resolverRuta('/buscar?q=hola%20mundo').query, { q: 'hola mundo' });
});

test('resolverRuta: lo desconocido es noEncontrada', () => {
  assert.equal(resolverRuta('/x/y').nombre, 'noEncontrada');
  assert.equal(resolverRuta('/boards').nombre, 'noEncontrada');
  assert.equal(resolverRuta('/boards/1/2').nombre, 'noEncontrada');
});
