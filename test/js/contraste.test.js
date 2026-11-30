import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { contraste, textoSobre, ETIQUETAS, COLORES_LISTA, FONDOS_COLOR, DEGRADADOS }
  from '../../app/web/assets/js/nucleo/colores.js';

const RAIZ = fileURLToPath(new URL('../../', import.meta.url));
const leer = (ruta) => readFileSync(RAIZ + ruta, 'utf8');
const CSS = 'app/web/assets/css/';
const tokens = leer(CSS + 'tokens.css');
const coloresCss = leer(CSS + 'colores.css');

/** Texto del bloque `{ ... }` que sigue al selector exacto (sin llaves anidadas). */
function bloque(css, selector) {
  const ini = css.indexOf(selector + ' {');
  assert.notEqual(ini, -1, `falta el bloque "${selector}"`);
  const abre = css.indexOf('{', ini);
  return css.slice(abre + 1, css.indexOf('}', abre));
}
/** Mapa nombre → valor de las declaraciones `--x: v;` de un texto. */
function variables(texto) {
  const m = new Map();
  for (const [, nombre, valor] of texto.matchAll(/--([\w-]+)\s*:\s*([^;]+);/g)) m.set(nombre, valor.trim());
  return m;
}

const claro = variables(bloque(tokens, ':root, [data-tema=claro]'));
const oscuro = variables(bloque(tokens, '[data-tema=oscuro]'));
const oscuroAuto = variables(bloque(tokens, ':root:not([data-tema=claro], [data-tema=oscuro])'));
const fijas = variables(bloque(tokens, ':root'));

test('tokens claro y oscuro definen lo mismo', () => {
  assert.deepEqual([...oscuro.keys()].sort(), [...claro.keys()].sort());
  assert.deepEqual([...oscuroAuto.entries()].sort(), [...oscuro.entries()].sort(), 'el modo automático repite el oscuro');
  for (const nombre of fijas.keys()) {
    assert.ok(!claro.has(nombre) && !oscuro.has(nombre), `--${nombre} no depende del tema y está en un tema`);
  }
  assert.match(tokens, /@media \(prefers-color-scheme: dark\)/);
  assert.match(tokens, /@media \(prefers-reduced-motion: reduce\)/);
});

for (const [tema, v] of [['claro', claro], ['oscuro', oscuro]]) {
  test(`texto sobre fondo >= 4.5 (${tema})`, () => {
    const c = (a, b) => contraste(v.get(a), v.get(b));
    for (const fondo of ['fondo', 'superficie', 'columna']) {
      assert.ok(c('texto', fondo) >= 4.5, `texto/${fondo} ${c('texto', fondo).toFixed(2)}`);
    }
    for (const [a, b] of [['texto-3', 'superficie'], ['acento-texto', 'superficie'], ['sobre-acento', 'acento'],
      ['sobre-senal', 'senal'], ['sobre-barra', 'barra']]) {
      assert.ok(c(a, b) >= 4.5, `${a}/${b} ${c(a, b).toFixed(2)}`);
    }
  });

  test(`borde de controles >= 3 (${tema})`, () => {
    for (const fondo of ['fondo', 'superficie', 'columna']) {
      const r = contraste(v.get('borde-control'), v.get(fondo));
      assert.ok(r >= 3, `borde-control/${fondo} ${r.toFixed(2)}`);
    }
  });
}

test('contraste WCAG: valores de referencia', () => {
  assert.equal(Math.round(contraste('#000000', '#FFFFFF')), 21);
  assert.equal(contraste('#663399', '#663399'), 1);
  assert.equal(textoSobre('#FFFFFF'), '#2A2A2A');
  assert.equal(textoSobre('#2A2A2A'), '#FFFFFF');
});

for (const [nombre, mapa, cantidad] of [['ETIQUETAS', ETIQUETAS, 42], ['COLORES_LISTA', COLORES_LISTA, 10], ['FONDOS_COLOR', FONDOS_COLOR, 10]]) {
  test(`${nombre} legibles`, () => {
    assert.equal(Object.keys(mapa).length, cantidad);
    for (const [clave, c] of Object.entries(mapa)) {
      assert.match(c, /^#[0-9A-F]{6}$/, clave);
      assert.ok(contraste(textoSobre(c), c) >= 4.5, `${clave} ${c}`);
    }
  });
}

test('colores.css y colores.js coinciden', () => {
  const css = variables(coloresCss);
  for (const [prefijo, mapa] of [['etq', ETIQUETAS], ['lista', COLORES_LISTA], ['fondo', FONDOS_COLOR]]) {
    const delCss = [...css.keys()].filter((k) => k.startsWith(prefijo + '-'));
    assert.deepEqual(delCss.map((k) => k.slice(prefijo.length + 1)).sort(), Object.keys(mapa).sort(), prefijo);
    for (const [clave, valor] of Object.entries(mapa)) {
      assert.equal(css.get(`${prefijo}-${clave}`).toUpperCase(), valor, `${prefijo}-${clave}`);
    }
  }
  const degradados = [...css.keys()].filter((k) => k.startsWith('degradado-')).map((k) => k.slice(10));
  assert.equal(degradados.length, 25);
  assert.deepEqual(degradados.sort(), [...DEGRADADOS].sort());
  for (const k of degradados) assert.match(css.get('degradado-' + k), /^linear-gradient\(135deg, #[0-9A-Fa-f]{6}, #[0-9A-Fa-f]{6}\)$/);
});

/** Nombres de una constante PHP `const X = [ 'a', 'b' ... ];` */
function constantePhp(archivo, nombre) {
  const fuente = leer('app/web/app/api/' + archivo);
  const ini = fuente.indexOf(`const ${nombre} = [`);
  assert.notEqual(ini, -1, `no se encontró ${nombre} en ${archivo}`);
  const m = [fuente.slice(ini, fuente.indexOf('];', ini))];
  return [...m[0].matchAll(/'([\w-]+)'/g)].map((x) => x[1]);
}

test('los nombres coinciden con los que valida el servidor (P11)', () => {
  assert.deepEqual(Object.keys(ETIQUETAS).sort(), constantePhp('etiquetas.php', 'COLORES_ETIQUETA').sort());
  assert.deepEqual(Object.keys(COLORES_LISTA).sort(), constantePhp('listas.php', 'COLORES_LISTA').sort());
  assert.deepEqual([...DEGRADADOS].sort(), constantePhp('proyectos.php', 'FONDOS_GRADIENTE').sort());
});

for (const [tema, v] of [['claro', claro], ['oscuro', oscuro]]) {
  test(`marco: barra, avisos y peligro legibles (${tema})`, () => {
    const c = (a, b) => contraste(v.get(a), v.get(b));
    assert.ok(c('barra-control', 'barra') >= 3, `barra-control/barra ${c('barra-control', 'barra').toFixed(2)}`);
    for (const [a, b] of [['barra-tenue', 'barra'], ['sobre-peligro', 'peligro'], ['sobre-aviso-caja', 'aviso-caja'],
      ['sobre-aviso-caja', 'aviso-caja-error']]) {
      assert.ok(c(a, b) >= 4.5, `${a}/${b} ${c(a, b).toFixed(2)}`);
    }
  });
}

test('avatares: iniciales legibles', () => {
  for (let i = 0; i < 8; i++) {
    const fondo = fijas.get(`avatar-${i}`);
    assert.ok(fondo, `falta --avatar-${i}`);
    const texto = i === 2 ? fijas.get('c-carbon') : fijas.get('c-blanco');
    assert.ok(contraste(texto, fondo) >= 4.5, `avatar-${i} ${contraste(texto, fondo).toFixed(2)}`);
  }
});

test('mosaicos: nombre y meta legibles sobre la banda aun con una foto blanca o negra debajo', () => {
  const css = leer(CSS + 'inicio.css');
  const m = /--banda-mosaico:\s*rgb\((\d+) (\d+) (\d+) \/ \.?(\d*\.?\d+)\)/.exec(css);
  assert.ok(m, 'falta --banda-mosaico en inicio.css');
  const [r, g, b] = m.slice(1, 4).map(Number);
  const alfa = Number(`0.${m[4].replace(/^0?\.?/, '')}`);
  const hex = (n) => n.toString(16).padStart(2, '0');
  const sobre = (fondo) => `#${[r, g, b].map((c) => hex(Math.round(alfa * c + (1 - alfa) * fondo))).join('')}`;
  const gris = /--c-gris:\s*(#[0-9A-Fa-f]{6})/.exec(tokens)[1];
  for (const fondo of [255, 0]) {
    assert.ok(contraste('#FFFFFF', sobre(fondo)) >= 4.5, `nombre sobre ${sobre(fondo)}`);
    assert.ok(contraste(gris, sobre(fondo)) >= 4.5, `meta ${gris} sobre ${sobre(fondo)}: ${contraste(gris, sobre(fondo)).toFixed(2)}`);
  }
});
