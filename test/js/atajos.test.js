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

test('debeIgnorar: Espacio y Enter sobre un control enfocado son del control', () => {
  const control = (sel) => ({ tagName: 'BUTTON', closest: (q) => (q.split(',').map((x) => x.trim()).includes(sel) ? {} : null) });
  assert.equal(debeIgnorar(tecla(' ', control('button'))), true);
  assert.equal(debeIgnorar(tecla('Enter', control('a'))), true);
  assert.equal(debeIgnorar(tecla(' ', control('[role=switch]'))), true);
  assert.equal(debeIgnorar(tecla(' ', control('[role=tab]'))), true);
  // Otra tecla sobre un botón sí es atajo; Espacio fuera de un control también.
  assert.equal(debeIgnorar(tecla('m', control('button'))), false);
  assert.equal(debeIgnorar(tecla(' ', { tagName: 'DIV', closest: () => null })), false);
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

/** Inyecta un `document` falso que dice si hay una modal o un popover abiertos. */
function conDocumento(ctx, { modal = false, popover = false }) {
  const previo = globalThis.document;
  globalThis.document = {
    querySelector: (sel) => ((sel.includes('dialog[open]') && modal) || (sel.includes('.popover') && popover) ? {} : null),
  };
  ctx.after(() => { globalThis.document = previo; });
}

test('con una modal abierta no corren los globales; los del ámbito activo sí', (ctx) => {
  conDocumento(ctx, { modal: true });
  const corridos = [];
  registrarAtajo('/', () => corridos.push('buscar'), { descripcion: 'Buscar' });
  registrarAtajo('m', () => corridos.push('miembros'), { ambito: 'tarjeta', descripcion: 'Miembros' });
  activarAmbito('tarjeta');
  assert.equal(manejarTecla(tecla('/')), false);
  const enModal = { tagName: 'BUTTON', closest: (sel) => (sel === 'dialog' ? {} : null) };
  assert.equal(manejarTecla(tecla('m', enModal)), true);
  assert.deepEqual(corridos, ['miembros']);
});

test('dentro de un diálogo, aunque no haya document, los globales no corren', () => {
  let veces = 0;
  registrarAtajo('?', () => { veces++; }, { descripcion: 'Ayuda' });
  const enModal = { tagName: 'DIV', closest: (sel) => (sel === 'dialog' ? {} : null) };
  assert.equal(manejarTecla(tecla('?', enModal)), false);
  assert.equal(veces, 0);
});

test('con un popover abierto no corre ningún atajo', (ctx) => {
  conDocumento(ctx, { popover: true });
  let veces = 0;
  registrarAtajo('/', () => { veces++; }, { descripcion: 'Buscar' });
  registrarAtajo('m', () => { veces++; }, { ambito: 'tarjeta', descripcion: 'Miembros' });
  activarAmbito('tarjeta');
  assert.equal(manejarTecla(tecla('/')), false);
  assert.equal(manejarTecla(tecla('m')), false);
  assert.equal(veces, 0);
});

test('secuencias de dos teclas ("g i"): la primera espera, la segunda corre; otra tecla corta la espera', () => {
  let n = 0;
  let g = 0;
  registrarAtajo('g i', () => n++, { descripcion: 'Ir a Inicio' });
  assert.equal(manejarTecla(tecla('g')), true);
  assert.equal(manejarTecla(tecla('i')), true);
  assert.equal(n, 1);
  // Sin la g antes, la i sola no hace nada.
  assert.equal(manejarTecla(tecla('i')), false);
  // g, otra tecla, i: no corre.
  manejarTecla(tecla('g'));
  manejarTecla(tecla('x'));
  assert.equal(manejarTecla(tecla('i')), false);
  assert.equal(n, 1);
  // Una tecla que empieza una secuencia sólo espera: un atajo suelto con la misma tecla ('g') nunca corre.
  registrarAtajo('g', () => g++, {});
  assert.equal(manejarTecla(tecla('g')), true);
  assert.equal(g, 0);
  manejarTecla(tecla('i'));
  assert.equal(n, 2);
  manejarTecla(tecla('g'));
  manejarTecla(tecla('Escape'));
  assert.equal(g, 0);
  assert.ok(listaDeAtajos().some((a) => a.tecla === 'g i'));
});
