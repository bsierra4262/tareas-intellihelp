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

/** CacheStorage falso: nombre → Map(url → Response). */
function cachesFalsos(nombres = []) {
  const todos = new Map(nombres.map((n) => [n, new Map()]));
  const abrir = (n) => {
    if (!todos.has(n)) todos.set(n, new Map());
    const m = todos.get(n);
    return {
      match: async (req) => m.get(new URL(req.url ?? req, ORIGEN).href)?.clone(),
      put: async (req, res) => { m.set(new URL(req.url ?? req, ORIGEN).href, res); },
      addAll: async (urls) => { for (const u of urls) m.set(new URL(u, ORIGEN).href, new Response('pre')); },
    };
  };
  return {
    todos,
    open: async (n) => abrir(n),
    keys: async () => [...todos.keys()],
    delete: async (n) => todos.delete(n),
  };
}

/** Evento de fetch falso: anota si el SW respondió y con qué. */
function eventoFetch(url, init = {}) {
  const ev = { request: new Request(new URL(url, ORIGEN), init), respuesta: null };
  ev.respondWith = (p) => { ev.respuesta = Promise.resolve(p); };
  return ev;
}

/** Response con `type` a gusto (las de node son siempre 'default'). */
function respuesta(cuerpo, { status = 200, type = 'basic' } = {}) {
  const r = new Response(cuerpo, { status });
  Object.defineProperty(r, 'type', { value: type });
  return r;
}

function cargarSw(version = 'abc123', { caches = cachesFalsos(), fetch = async () => new Response('red') } = {}) {
  const oyentes = {};
  const self = {
    location: new URL(`${ORIGEN}/sw.js?v=${version}`),
    navigator: { language: 'es-AR' },
    addEventListener: (tipo, fn) => { oyentes[tipo] = fn; },
    clients: { claim: async () => {} },
    skipWaiting: () => {},
  };
  const ctx = vm.createContext({ self, URL, Request, Response, Headers, caches, fetch });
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

// ---------- comportamiento (caches y fetch falsos) ----------

test('activate borra sólo los cachés tareas-* de otra versión', async () => {
  const caches = cachesFalsos(['tareas-v0', 'tareas-v1', 'otra-app', 'tareas-viejisima']);
  const { oyentes } = cargarSw('v1', { caches });
  let espera = null;
  oyentes.activate({ waitUntil: (p) => { espera = p; } });
  await espera;
  assert.deepEqual([...caches.todos.keys()].sort(), ['otra-app', 'tareas-v1']);
});

test('install precachea el shell en el caché de su versión', async () => {
  const caches = cachesFalsos();
  const { oyentes, self } = cargarSw('v1', { caches });
  let espera = null;
  oyentes.install({ waitUntil: (p) => { espera = p; } });
  await espera;
  assert.equal(caches.todos.get('tareas-v1').size, self.PRECACHE.length);
});

test('fetch de un asset: lo guarda sólo si es de esta versión, ok y del propio origen (basic)', async () => {
  const casos = [
    ['/assets/v/v1/js/a.js', respuesta('a'), true],
    ['/assets/v/v1/js/b.js', respuesta('b', { status: 404 }), false],
    ['/assets/v/v1/js/c.js', respuesta('c', { type: 'opaque' }), false],
    ['/assets/v/v1/js/d.js', respuesta('d', { type: 'cors' }), false],
    ['/assets/v/v0/js/e.js', respuesta('e'), false], // una página vieja pidiendo la versión anterior
  ];
  for (const [ruta, res, guarda] of casos) {
    const caches = cachesFalsos();
    let pedidos = 0;
    const { oyentes } = cargarSw('v1', { caches, fetch: async () => { pedidos++; return res; } });
    const ev = eventoFetch(ruta);
    oyentes.fetch(ev);
    assert.ok(ev.respuesta, `${ruta}: responde el SW`);
    assert.equal(await ev.respuesta, res);
    await new Promise((ok) => setImmediate(ok));
    assert.equal(caches.todos.get('tareas-v1')?.has(`${ORIGEN}${ruta}`) ?? false, guarda, ruta);
    assert.equal(pedidos, 1);
  }
});

test('fetch de un asset ya guardado sale del caché sin ir a la red', async () => {
  const caches = cachesFalsos();
  let pedidos = 0;
  const { oyentes } = cargarSw('v1', { caches, fetch: async () => { pedidos++; return respuesta('red'); } });
  (await caches.open('tareas-v1')).put(`${ORIGEN}/assets/v/v1/js/a.js`, new Response('cache'));
  const ev = eventoFetch('/assets/v/v1/js/a.js');
  oyentes.fetch(ev);
  assert.equal(await (await ev.respuesta).text(), 'cache');
  assert.equal(pedidos, 0);
});

test('fetch: /api, /attachments, otros orígenes y no-GET siguen de largo (el SW no responde)', () => {
  const { oyentes } = cargarSw('v1', { fetch: async () => { throw new Error('no debería pedir'); } });
  for (const [url, init] of [['/api/projects'], ['/api/cards/1', { method: 'PATCH', body: '{}' }], ['/attachments/1/download/a.png'],
    ['https://otro.test/assets/v/v1/js/a.js'], ['/assets/v/v1/js/a.js', { method: 'POST', body: 'x' }]]) {
    const ev = eventoFetch(url, init);
    oyentes.fetch(ev);
    assert.equal(ev.respuesta, null, url);
  }
});

test('fetch de una navegación sin red → página Sin conexión; con red, la de la red (sin cachear)', async () => {
  const caches = cachesFalsos();
  const { oyentes } = cargarSw('v1', { caches, fetch: async () => { throw new TypeError('sin red'); } });
  const ev = eventoFetch('/boards/1');
  // Request de node no deja crear mode 'navigate': se lo pone a mano.
  Object.defineProperty(ev.request, 'mode', { value: 'navigate' });
  oyentes.fetch(ev);
  assert.equal((await ev.respuesta).status, 503);
  const red = respuesta('<html>');
  const { oyentes: o2 } = cargarSw('v1', { caches, fetch: async () => red });
  const ev2 = eventoFetch('/boards/1');
  Object.defineProperty(ev2.request, 'mode', { value: 'navigate' });
  o2.fetch(ev2);
  assert.equal(await ev2.respuesta, red);
  assert.equal(caches.todos.size, 0);
});

test('página Sin conexión: el enlace Reintentar nunca empieza con // ni /\\ (sería otro origen)', async () => {
  const { self } = cargarSw('v1');
  for (const pedida of ['https://tareas.test//evil.test/x?y=1', 'https://tareas.test/%5Cevil.test', 'https://tareas.test///a']) {
    const html = await self.paginaSinConexion(pedida).text();
    const href = /<a class="boton boton--primario" href="([^"]*)"/.exec(html)[1];
    assert.match(href, /^\/(?![/\\])/, `${pedida} → ${href}`);
  }
  const normal = await self.paginaSinConexion('https://tareas.test/boards/1?x=2').text();
  assert.match(normal, /href="\/boards\/1\?x=2"/);
});

// ---------- push (Task 29) ----------

test('se registran push y notificationclick (sin tocar las reglas del caché)', () => {
  const { oyentes } = cargarSw();
  for (const tipo of ['push', 'notificationclick']) assert.equal(typeof oyentes[tipo], 'function', tipo);
});

test('destinoPush: sólo rutas propias; cualquier otra cosa va a /', () => {
  const { self } = cargarSw('v1');
  assert.equal(self.destinoPush('/cards/123'), '/cards/123');
  assert.equal(self.destinoPush('/cards/1?x=2#c'), '/cards/1?x=2#c');
  for (const malo of ['https://evil.test/x', '//evil.test/x', '/\\evil.test', 'javascript:alert(1)', '', null, 42, 'cards/1']) {
    assert.equal(self.destinoPush(malo), '/', String(malo));
  }
});

test('push: muestra título, texto e ícono; un mensaje roto igual muestra algo', async () => {
  const { self, oyentes } = cargarSw('v1');
  const mostradas = [];
  self.registration = { showNotification: async (titulo, opciones) => { mostradas.push([titulo, opciones]); } };
  const evento = (data) => {
    const ev = { data, espera: null };
    ev.waitUntil = (p) => { ev.espera = p; };
    return ev;
  };
  const ev = evento({ json: () => ({ title: 'Nuevo comentario', body: 'Ana comentó en «X»', url: '/cards/9' }) });
  oyentes.push(ev);
  await ev.espera;
  assert.equal(mostradas[0][0], 'Nuevo comentario');
  assert.equal(mostradas[0][1].body, 'Ana comentó en «X»');
  assert.equal(mostradas[0][1].icon, '/assets/v/v1/img/logo-192.png');
  assert.deepEqual({ ...mostradas[0][1].data }, { url: '/cards/9' });
  const roto = evento({ json: () => { throw new SyntaxError('no es JSON'); } });
  oyentes.push(roto);
  await roto.espera;
  assert.equal(mostradas[1][0], 'Tareas IntelliHelp');
  assert.equal(mostradas[1][1].data.url, '/');
  const ajeno = evento({ json: () => ({ title: 'x', body: 'y', url: 'https://evil.test/' }) });
  oyentes.push(ajeno);
  await ajeno.espera;
  assert.equal(mostradas[2][1].data.url, '/');
});

test('notificationclick: cierra, trae al frente una ventana de la app y la lleva a la tarjeta; si no hay, abre una', async () => {
  const { self, oyentes } = cargarSw('v1');
  const hechos = [];
  const ventana = (url) => ({
    url,
    focus: async () => { hechos.push(['focus', url]); },
    navigate: async (destino) => { hechos.push(['navigate', destino]); return {}; },
  });
  let abiertas = [ventana('https://otro.test/'), ventana(`${ORIGEN}/boards/1`)];
  self.clients.matchAll = async () => abiertas;
  self.clients.openWindow = async (url) => { hechos.push(['open', url]); };
  const clic = (url) => {
    const ev = { notification: { data: { url }, close: () => hechos.push(['close']) }, espera: null };
    ev.waitUntil = (p) => { ev.espera = p; };
    return ev;
  };
  let ev = clic('/cards/9');
  oyentes.notificationclick(ev);
  await ev.espera;
  assert.deepEqual(hechos, [['close'], ['focus', `${ORIGEN}/boards/1`], ['navigate', '/cards/9']]);
  hechos.length = 0;
  abiertas = [];
  ev = clic('//evil.test/');
  oyentes.notificationclick(ev);
  await ev.espera;
  assert.deepEqual(hechos, [['close'], ['open', '/']]);
});
