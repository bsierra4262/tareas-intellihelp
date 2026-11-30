import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import {
  debeIgnorar, registrarAtajo, activarAmbito, fijarCapacidades, manejarTecla, listaDeAtajos, reiniciarAtajos,
} from '../../app/web/assets/js/nucleo/atajos.js';

/** Evento de teclado falso: lo justo que mira atajos.js. */
function tecla(key, target = { tagName: 'BODY' }, extra = {}) {
  return { key, target, ctrlKey: false, metaKey: false, altKey: false, defaultPrevented: false,
    preventDefault() { this.defaultPrevented = true; }, ...extra };
}

beforeEach(() => reiniciarAtajos());

test('debeIgnorar: campos de texto, contenteditable y modificadores', () => {
  assert.equal(debeIgnorar(tecla('a', { tagName: 'TEXTAREA' })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'INPUT' })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'SELECT' })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'DIV', isContentEditable: true })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'BODY' }, { ctrlKey: true })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'BODY' }, { metaKey: true })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'BODY' }, { altKey: true })), true);
  assert.equal(debeIgnorar(tecla('a', { tagName: 'BODY' })), false);
  assert.equal(debeIgnorar(tecla('a', null)), false);
  // AltGr (Windows: Ctrl+Alt) arma `[` en teclados en español: no es un modificador.
  const altGr = { ctrlKey: true, altKey: true, getModifierState: (m) => m === 'AltGraph' };
  assert.equal(debeIgnorar(tecla('[', { tagName: 'BODY' }, altGr)), false);
});

test('un atajo de escritura no corre si no se puede editar', () => {
  let veces = 0;
  registrarAtajo('e', () => { veces++; }, { ambito: 'global', descripcion: 'Editar', escribe: true });
  fijarCapacidades({ ver: true, editar: false, comentar: false, administrar: false });
  const ev = tecla('e');
  assert.equal(manejarTecla(ev), false);
  assert.equal(veces, 0);
  assert.equal(ev.defaultPrevented, false);
  fijarCapacidades({ ver: true, editar: true, comentar: true, administrar: false });
  assert.equal(manejarTecla(tecla('e')), true);
  assert.equal(veces, 1);
});

test('sólo corren los atajos globales y los del ámbito activo', () => {
  const corridos = [];
  registrarAtajo('/', () => corridos.push('buscar'), { ambito: 'global', descripcion: 'Buscar' });
  registrarAtajo('f', () => corridos.push('filtrar'), { ambito: 'tablero', descripcion: 'Filtrar' });
  assert.equal(manejarTecla(tecla('f')), false);
  activarAmbito('tablero');
  assert.equal(manejarTecla(tecla('f')), true);
  assert.equal(manejarTecla(tecla('/')), true);
  assert.equal(manejarTecla(tecla('/', { tagName: 'INPUT' })), false);
  assert.deepEqual(corridos, ['filtrar', 'buscar']);
  assert.deepEqual(listaDeAtajos().map((a) => a.tecla), ['/', 'f']);
  activarAmbito('global');
  assert.deepEqual(listaDeAtajos(), [{ tecla: '/', descripcion: 'Buscar' }]);
});

test('registrarAtajo devuelve cómo quitarlo', () => {
  let veces = 0;
  const quitar = registrarAtajo('[', () => { veces++; }, { descripcion: 'Plegar' });
  quitar();
  assert.equal(manejarTecla(tecla('[')), false);
  assert.equal(veces, 0);
});
