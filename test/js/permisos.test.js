import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { capacidades } from '../../app/web/assets/js/nucleo/permisos.js';

// Reglas de app/web/app/permisos.php (ruling P16): editar = sólo membresía editor; administrar = manager.
function estado() {
  const s = crearStore();
  s.aplicar(JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8')), 'boards');
  s.upsert('projectManagers', { id: '50', projectId: '5', userId: '3' });
  return s;
}
const usuario = (id, role = 'boardUser') => ({ id, role });
const NADA = { ver: false, editar: false, comentar: false, administrar: false };

test('viewer sin canComment sólo ve', () => {
  const { estado: e } = estado();
  assert.deepEqual(capacidades(e, '10', usuario('2')), { ver: true, editar: false, comentar: false, administrar: false });
});

test('viewer con canComment comenta', () => {
  const s = estado();
  s.upsert('boardMemberships', { ...s.estado.boardMemberships.get('61'), canComment: true });
  assert.deepEqual(capacidades(s.estado, '10', usuario('2')), { ver: true, editar: false, comentar: true, administrar: false });
});

test('editor edita y comenta pero no administra', () => {
  const { estado: e } = estado();
  assert.deepEqual(capacidades(e, '10', usuario('1')), { ver: true, editar: true, comentar: true, administrar: false });
});

test('manager del proyecto sin membresía administra pero no edita', () => {
  const { estado: e } = estado();
  assert.deepEqual(capacidades(e, '10', usuario('3')), { ver: true, editar: false, comentar: false, administrar: true });
});

test('manager y editor: todo', () => {
  const s = estado();
  s.upsert('boardMemberships', { id: '62', role: 'editor', canComment: null, boardId: '10', userId: '3' });
  assert.deepEqual(capacidades(s.estado, '10', usuario('3')), { ver: true, editar: true, comentar: true, administrar: true });
});

test('admin ve sólo los proyectos compartidos', () => {
  const s = estado();
  assert.deepEqual(capacidades(s.estado, '10', usuario('9', 'admin')), NADA);
  s.upsert('projects', { ...s.estado.projects.get('5'), ownerProjectManagerId: null });
  assert.deepEqual(capacidades(s.estado, '10', usuario('9', 'admin')), { ver: true, editar: false, comentar: false, administrar: false });
});

test('sin usuario, sin tablero o ajeno: nada', () => {
  const { estado: e } = estado();
  assert.deepEqual(capacidades(e, '10', usuario('9')), NADA);
  assert.deepEqual(capacidades(e, '999', usuario('1')), NADA);
  assert.deepEqual(capacidades(e, '10', null), NADA);
});
