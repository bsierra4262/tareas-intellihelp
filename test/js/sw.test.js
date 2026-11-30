// Service worker (app/web/sw.js): qué se cachea, qué se precachea y la página "Sin conexión".
// sw.js es un script clásico (los SW de módulo no andan en todos lados): se corre en un contexto vm con un `self`
// falso y expone lo que se prueba en self.PRECACHE, self.debeCachear y self.paginaSinConexion.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const RAIZ = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const WEB = path.join(RAIZ, 'app/web');
const ORIGEN = 'https://tareas.test';

function cargarSw(version = 'abc123') {
  const oyentes = {};
  const self = {
    location: new URL(`${ORIGEN}/sw.js?v=${version}`),
    navigator: { language: 'es-AR' },
    addEventListener: (tipo, fn) => { oyentes[tipo] = fn; },
  };
  const ctx = vm.createContext({ self, URL, Request, Response, Headers });
  vm.runInContext(fs.readFileSync(path.join(WEB, 'sw.js'), 'utf8'), ctx, { filename: 'sw.js' });
  return { self, oyentes };
}

test('debeCachear: sólo los assets versionados del propio origen, nunca la API ni los adjuntos', () => {
  const { self } = cargarSw();
  const r = (p, init) => new Request(new URL(p, ORIGEN), init);
  assert.equal(self.debeCachear(r('/api/projects')), false);
  assert.equal(self.debeCachear(r('/api/x/me/cards')), false);
  assert.equal(self.debeCachear(r('/attachments/1/download/a.png')), false);
  assert.equal(self.debeCachear(r('/assets/v/abc/js/main.js')), true);
  assert.equal(self.debeCachear(r('/assets/v/abc/css/base.css')), true);
  // Ni el HTML de la app (lleva el token CSRF y el usuario) ni assets sin versión.
  assert.equal(self.debeCachear(r('/')), false);
  assert.equal(self.debeCachear(r('/boards/1')), false);
  assert.equal(self.debeCachear(r('/assets/css/base.css')), false);
  // Otro origen o algo que no sea GET, nunca.
  assert.equal(self.debeCachear(new Request('https://otro.test/assets/v/abc/js/main.js')), false);
  assert.equal(self.debeCachear(r('/assets/v/abc/js/main.js', { method: 'POST' })), false);
});

test('PRECACHE: todo existe en app/web/assets y va bajo /assets/v/<versión>/', () => {
  const { self } = cargarSw('v1');
  assert.ok(self.PRECACHE.length > 10);
  for (const url of self.PRECACHE) {
    assert.match(url, /^\/assets\/v\/v1\//, url);
    const rel = url.replace(/^\/assets\/v\/[^/]+\//, '');
    assert.ok(fs.existsSync(path.join(WEB, 'assets', rel)), `no existe assets/${rel}`);
  }
  for (const imprescindible of ['css/base.css', 'js/main.js', 'js/nucleo/api.js', 'img/logo-192.png', 'img/logo-maskable-512.png']) {
    assert.ok(self.PRECACHE.includes(`/assets/v/v1/${imprescindible}`), imprescindible);
  }
  // Fuentes: sólo el subconjunto latin.
  assert.ok(self.PRECACHE.some((u) => u.endsWith('saira-latin-wght-normal.woff2')));
  assert.ok(!self.PRECACHE.some((u) => u.includes('latin-ext')));
});

test('PRECACHE: no le falta ninguna hoja de estilo ni archivo del núcleo o de los textos', () => {
  const { self } = cargarSw('v1');
  for (const dir of ['css', 'js/nucleo', 'js/i18n']) {
    for (const f of fs.readdirSync(path.join(WEB, 'assets', dir))) {
      if (!/\.(css|js)$/.test(f)) continue;
      assert.ok(self.PRECACHE.includes(`/assets/v/v1/${dir}/${f}`), `falta ${dir}/${f} en PRECACHE de sw.js`);
    }
  }
});

test('celular: todo :hover está bajo @media (hover: hover) (con el dedo se queda pegado)', () => {
  const dir = path.join(WEB, 'assets/css');
  for (const f of fs.readdirSync(dir).filter((x) => x.endsWith('.css'))) {
    const css = fs.readFileSync(path.join(dir, f), 'utf8').replace(/\/\*[\s\S]*?\*\//g, (c) => c.replace(/[^\n]/g, ' '));
    // Recorre los bloques: cada '{' apila su preludio; un :hover vale si algún bloque que lo envuelve es (hover: hover).
    const pila = [];
    let desde = 0;
    for (let i = 0; i < css.length; i++) {
      if (css[i] === '{') { pila.push(css.slice(desde, i)); desde = i + 1; }
      else if (css[i] === '}') { pila.pop(); desde = i + 1; }
      else if (css[i] === ';') desde = i + 1;
      else if (css.startsWith(':hover', i)) {
        const filtrado = pila.some((p) => p.includes('(hover: hover)'));
        const prel = css.slice(desde, css.indexOf('{', i));
        // Excepción a propósito: :is(:hover, :focus-within) (el foco también lo muestra; pegado no molesta).
        if (filtrado || /:is\(:hover, :focus-within\)/.test(prel)) continue;
        const linea = css.slice(0, i).split('\n').length;
        assert.fail(`${f}:${linea} tiene :hover fuera de @media (hover: hover)`);
      }
    }
  }
});

test('página Sin conexión: HTML propio, sin scripts y con CSP', async () => {
  const { self } = cargarSw('v1');
  const res = self.paginaSinConexion('https://tareas.test/boards/1?x="><b>');
  assert.equal(res.status, 503);
  assert.match(res.headers.get('Content-Type'), /text\/html/);
  assert.match(res.headers.get('Content-Security-Policy'), /script-src 'none'/);
  assert.equal(res.headers.get('Cache-Control'), 'no-store');
  const html = await res.text();
  assert.match(html, /Sin conexión/);
  assert.doesNotMatch(html, /<script/);
  assert.doesNotMatch(html, /"><b>/); // la URL va escapada
  assert.match(html, /\/assets\/v\/v1\/css\/base\.css/);
});

test('se registran install, activate y fetch', () => {
  const { oyentes } = cargarSw();
  for (const tipo of ['install', 'activate', 'fetch', 'message']) assert.equal(typeof oyentes[tipo], 'function', tipo);
});
