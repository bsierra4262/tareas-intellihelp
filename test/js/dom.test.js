import { test } from 'node:test';
import assert from 'node:assert/strict';

// DOM falso mínimo (sin jsdom): lo justo para h(), reconciliar() e icono().
class Nodo {
  constructor(tag) {
    this.tagName = tag;
    this.childNodes = [];
    this.parentNode = null;
    this.atributos = {};
    this.eventos = {};
  }
  get children() { return this.childNodes.filter((n) => n instanceof Nodo); }
  get firstElementChild() { return this.children[0] ?? null; }
  get nextElementSibling() {
    const hermanos = this.parentNode.children;
    return hermanos[hermanos.indexOf(this) + 1] ?? null;
  }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  insertBefore(el, ref) {
    if (el.parentNode) {
      // Como el navegador: mover un nodo en el DOM le saca el foco.
      movidos.push(el);
      if (globalThis.document.activeElement === el) globalThis.document.activeElement = null;
      el.remove();
    }
    const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    this.childNodes.splice(i, 0, el);
    el.parentNode = this;
  }
  append(...nodos) { for (const n of nodos) this.insertBefore(n, null); }
  remove() {
    this.parentNode.childNodes.splice(this.parentNode.childNodes.indexOf(this), 1);
    this.parentNode = null;
  }
  replaceChildren() { for (const n of [...this.childNodes]) n.remove(); }
  setAttribute(n, v) { this.atributos[n] = String(v); }
  addEventListener(e, fn) { this.eventos[e] = fn; }
}
class Texto {
  constructor(t) { this.textContent = t; this.parentNode = null; }
  remove() { this.parentNode.childNodes.splice(this.parentNode.childNodes.indexOf(this), 1); this.parentNode = null; }
}
const movidos = [];
globalThis.Node = Nodo;
globalThis.document = {
  createElement: (t) => new Nodo(t),
  createElementNS: (_ns, t) => new Nodo(t),
  createTextNode: (t) => new Texto(t),
};
const { h, reconciliar, icono, configurarDom, vaciar } = await import('../../app/web/assets/js/nucleo/dom.js');

test('h arma clases, atributos, eventos e hijos como texto', () => {
  const clic = () => {};
  const el = h('button', { class: ['boton', null, 'primario'], 'aria-label': 'Cerrar', 'data-id': 7, onClick: clic,
    onKeydown: null, type: 'button', attrs: { title: 'x' } }, '<b>hola</b>', [' ', 2, null, false]);
  assert.equal(el.className, 'boton primario');
  assert.deepEqual(el.atributos, { 'aria-label': 'Cerrar', 'data-id': '7', title: 'x' });
  assert.equal(el.eventos.click, clic);
  assert.equal(el.type, 'button');
  assert.equal(el.textContent, '<b>hola</b> 2');
  assert.ok(el.childNodes.every((n) => n instanceof Texto), 'el texto nunca se interpreta como HTML');
  assert.equal(h('p', 'solo texto').textContent, 'solo texto');
  assert.equal(vaciar(el).childNodes.length, 0);
});

test('h rechaza style, innerHTML, srcdoc y on* como texto, en cualquier mayúscula', () => {
  for (const props of [{ style: 'color:red' }, { Style: 'x' }, { innerHTML: '<img>' }, { outerHTML: 'x' },
    { attrs: { style: 'x' } }, { attrs: { SrcDoc: 'x' } }, { attrs: { onclick: 'alert(1)' } },
    { attrs: { ONERROR: 'x' } }, { onclick: 'alert(1)' }, { onClick: 'alert(1)' }]) {
    assert.throws(() => h('div', props), /no permitid/, JSON.stringify(props));
  }
});

test('h sólo acepta URL seguras en href, src y formaction', () => {
  for (const href of ['https://a.com/x', 'http://a.com', 'mailto:a@b.com', '/boards/1', '#arriba', 'blob:https://a/1']) {
    assert.equal(h('a', { href }).href, href);
  }
  for (const href of ['javascript:alert(1)', ' JavaScript:alert(1)', 'java\tscript:x', 'data:text/html,x', '//evil.com',
    'vbscript:x', 'relativo']) {
    assert.throws(() => h('a', { href }), /URL no permitida/, href);
    assert.throws(() => h('a', { attrs: { HREF: href } }), /URL no permitida/, href);
  }
  assert.equal(h('img', { src: 'data:image/png;base64,AAAA' }).src, 'data:image/png;base64,AAAA');
  assert.throws(() => h('img', { src: 'data:image/svg+xml,<svg>' }), /URL no permitida/);
  assert.throws(() => h('a', { href: 'data:image/png;base64,AAAA' }), /URL no permitida/);
  assert.throws(() => h('button', { attrs: { formaction: 'javascript:x' } }), /URL no permitida/);
});

test('reconciliar crea, reusa, reordena y quita por clave', () => {
  const padre = h('ul');
  let creados = 0;
  let actualizados = 0;
  const crear = (it) => { creados++; const li = h('li', it.n); li.item = it; return li; };
  const actualizar = (li, it) => { actualizados++; li.item = it; };
  const orden = () => padre.children.map((li) => li.item.id).join(',');
  reconciliar(padre, [{ id: 1 }, { id: 2 }, { id: 3 }], (it) => it.id, crear, actualizar);
  assert.equal(orden(), '1,2,3');
  const primero = padre.children[0];
  reconciliar(padre, [{ id: 3 }, { id: 1 }, { id: 4 }, { id: 2 }], (it) => it.id, crear, actualizar);
  assert.equal(orden(), '3,1,4,2');
  assert.equal(padre.children[1], primero, 'reusa el elemento');
  assert.deepEqual([creados, actualizados], [4, 3]);
  reconciliar(padre, [{ id: 2 }], (it) => it.id, crear, actualizar);
  assert.equal(orden(), '2');
  reconciliar(padre, [], (it) => it.id, crear, actualizar);
  assert.equal(padre.children.length, 0);
});

test('reconciliar no mueve los nodos que ya están en orden (identidad y foco)', () => {
  const padre = h('ul');
  const crear = (it) => { const li = h('li', it.id); li.item = it; return li; };
  reconciliar(padre, ['a', 'b', 'c', 'd'].map((id) => ({ id, v: 1 })), (it) => `${it.id}:${it.v}`, crear);
  const [, b, , d] = padre.children;
  globalThis.document.activeElement = d;
  movidos.length = 0;
  // Se quita el primero y cambia la clave del del medio ("c" se rearma).
  reconciliar(padre, [{ id: 'b', v: 1 }, { id: 'c', v: 2 }, { id: 'd', v: 1 }], (it) => `${it.id}:${it.v}`, crear);
  assert.deepEqual(padre.children.map((li) => li.item.id), ['b', 'c', 'd']);
  assert.equal(padre.children[0], b);
  assert.equal(padre.children[2], d);
  assert.deepEqual(movidos, [], 'ningún nodo existente se movió');
  assert.equal(globalThis.document.activeElement, d, 'el foco sigue donde estaba');
  globalThis.document.activeElement = null;
});

test('icono usa el sprite versionado y los atributos de trazo', () => {
  configurarDom({ version: 'abc123' });
  const svg = icono('plus');
  assert.equal(svg.children[0].atributos.href, '/assets/v/abc123/img/iconos.svg#i-plus');
  for (const [n, v] of Object.entries({ fill: 'none', stroke: 'currentColor', 'stroke-width': '2',
    'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' })) {
    assert.equal(svg.atributos[n], v, n);
  }
});
