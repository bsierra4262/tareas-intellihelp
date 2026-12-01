import { test } from 'node:test';
import assert from 'node:assert/strict';

// DOM falso mínimo (como dom.test.js): lo justo para h() e icono().
class Nodo {
  constructor(tag) { this.tagName = tag; this.childNodes = []; this.parentNode = null; this.atributos = {}; this.eventos = {}; }
  get children() { return this.childNodes.filter((n) => n instanceof Nodo); }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  insertBefore(el, ref) {
    if (el.parentNode) el.remove();
    const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    this.childNodes.splice(i, 0, el);
    el.parentNode = this;
  }
  append(...nodos) { for (const n of nodos) this.insertBefore(n, null); }
  appendChild(n) { this.insertBefore(n, null); return n; }
  remove() { this.parentNode.childNodes.splice(this.parentNode.childNodes.indexOf(this), 1); this.parentNode = null; }
  setAttribute(n, v) { this.atributos[n] = String(v); }
  addEventListener(e, fn) { this.eventos[e] = fn; }
}
class Texto { constructor(t) { this.textContent = t; this.parentNode = null; } }
globalThis.Node = Nodo;
globalThis.document = { createElement: (t) => new Nodo(t), createElementNS: (_ns, t) => new Nodo(t), createTextNode: (t) => new Texto(t) };

const { crearStore } = await import('../../app/web/assets/js/nucleo/store.js');
const { vistaCorreo } = await import('../../app/web/assets/js/pantallas/tablero/correo_tablero.js');

const todos = (nodos) => nodos.flatMap((n) => (n instanceof Nodo ? [n, ...todos(n.children)] : []));
const DIR = 'ithos+ta1b2c3d4e5f60718@intellihelp.tech';

function armar(xb, editar) {
  const store = crearStore();
  store.upsert('xBoards', { id: '10', boardId: '10', emailAvailable: true, emailEnabled: false, emailAddress: null, emailListId: null, ...xb });
  store.upsert('lists', { id: '21', boardId: '10', type: 'active', position: 2, name: 'Después' });
  store.upsert('lists', { id: '20', boardId: '10', type: 'active', position: 1, name: 'Entrada' });
  store.upsert('lists', { id: '22', boardId: '10', type: 'archive', position: null, name: null });
  store.upsert('lists', { id: '30', boardId: '11', type: 'active', position: 1, name: 'Ajena' });
  return todos(vistaCorreo({ store, boardId: '10', caps: () => ({ editar }) }));
}

test('vistaCorreo: apagado en el servidor sólo lo explica', () => {
  const n = armar({ emailAvailable: false, emailEnabled: true, emailAddress: null }, true);
  assert.equal(n.length, 1);
  assert.equal(n[0].tagName, 'p');
});

test('vistaCorreo: el editor ve el interruptor, la dirección, las listas activas del tablero y regenerar', () => {
  const n = armar({ emailEnabled: true, emailAddress: DIR, emailListId: '21' }, true);
  const caja = n.find((x) => x.type === 'checkbox');
  assert.equal(caja.checked, true);
  assert.equal(n.find((x) => x.tagName === 'input' && x.type === 'text').value, DIR);
  const opciones = n.filter((x) => x.tagName === 'option');
  assert.deepEqual(opciones.map((o) => o.value), ['', '20', '21']);
  assert.equal(opciones.find((o) => o.selected).value, '21');
  assert.equal(n.filter((x) => x.tagName === 'button').length, 2);   // copiar y regenerar
});

test('vistaCorreo: quien no edita ve la dirección para copiar, sin controles', () => {
  const n = armar({ emailEnabled: true, emailAddress: DIR }, false);
  assert.equal(n.some((x) => x.type === 'checkbox' || x.tagName === 'select'), false);
  assert.equal(n.filter((x) => x.tagName === 'button').length, 1);
  assert.equal(n.find((x) => x.tagName === 'input').readOnly, true);
});

test('vistaCorreo: desactivado, el editor sólo ve el interruptor apagado', () => {
  const n = armar({}, true);
  assert.equal(n.find((x) => x.type === 'checkbox').checked, false);
  assert.equal(n.some((x) => x.tagName === 'select' || x.type === 'text'), false);
});
