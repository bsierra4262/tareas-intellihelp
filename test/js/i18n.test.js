import { test } from 'node:test';
import assert from 'node:assert/strict';
import es from '../../app/web/assets/js/i18n/es.js';
import en from '../../app/web/assets/js/i18n/en.js';
import { iniciarIdioma, t, idioma, plural } from '../../app/web/assets/js/nucleo/i18n.js';

/** Mapa clave.punteada → texto de un diccionario anidado. */
function aplanar(obj, prefijo = '', fuera = new Map()) {
  for (const [k, v] of Object.entries(obj)) {
    const clave = prefijo ? `${prefijo}.${k}` : k;
    if (v !== null && typeof v === 'object') aplanar(v, clave, fuera);
    else fuera.set(clave, v);
  }
  return fuera;
}
const marcadores = (texto) => [...String(texto).matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();

test('es y en tienen las mismas claves y los mismos marcadores', () => {
  const a = aplanar(es);
  const b = aplanar(en);
  assert.deepEqual([...a.keys()].sort(), [...b.keys()].sort());
  for (const [clave, texto] of a) {
    assert.equal(typeof texto, 'string', clave);
    assert.ok(texto.trim() !== '' && b.get(clave).trim() !== '', `texto vacío en ${clave}`);
    assert.deepEqual(marcadores(texto), marcadores(b.get(clave)), `marcadores de ${clave}`);
  }
});

test('t reemplaza marcadores y cambia de idioma', () => {
  iniciarIdioma('es-AR');
  assert.equal(idioma(), 'es');
  assert.equal(t('tarjeta.vence', { fecha: '1/12' }), 'Vence el 1/12');
  iniciarIdioma('en-US');
  assert.equal(idioma(), 'en');
  assert.equal(t('tarjeta.vence', { fecha: '12/1' }), 'Due 12/1');
  iniciarIdioma(null);
  assert.equal(idioma(), 'es');
});

test('clave faltante devuelve la clave y avisa', (ctx) => {
  iniciarIdioma('es');
  const aviso = ctx.mock.method(console, 'warn', () => {});
  assert.equal(t('no.existe'), 'no.existe');
  assert.equal(aviso.mock.callCount(), 1);
});

test('plural', () => {
  iniciarIdioma('es');
  assert.equal(plural('tarjeta.cantidad', 1), '1 tarjeta');
  assert.equal(plural('tarjeta.cantidad', 3), '3 tarjetas');
  assert.equal(plural('tarjeta.cantidad', 0), '0 tarjetas');
  iniciarIdioma('en');
  assert.equal(plural('tarjeta.cantidad', 1), '1 card');
  iniciarIdioma('es');
});
