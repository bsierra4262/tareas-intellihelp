import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  agruparLateral, plegadoPorDefecto, estaPlegado, leerPliegues, guardarPliegues, posicionAlMover, puedeMoverProyecto,
  cambiosAlMover, podarPliegues,
} from '../../app/web/assets/js/nucleo/carpetas.js';

const esp = (id, createdAt, extra = {}) => ({ proyecto: { id, name: `P${id}`, createdAt, ...extra }, tableros: [], esManager: false });

// datosLateral ya los da ordenados (favoritos primero, después por nombre): los sueltos conservan ese orden.
const espacios = [
  esp('1', '2026-07-01T10:00:00.000Z', { isFavorite: true }),
  esp('2', '2026-08-01T10:00:00.000Z'),
  esp('3', '2026-06-01T10:00:00.000Z'),
  esp('4', '2026-01-01T10:00:00.000Z'),
  esp('5', null),
];
const carpetas = [
  { id: 'b', name: 'Beta', position: 2 },
  { id: 'a', name: 'Tareas ITHOS', position: 1 },
  { id: 'v', name: 'Vacía', position: 3 },
];
const ubicaciones = [
  { id: '1', projectId: '1', folderId: 'a' },
  { id: '2', projectId: '2', folderId: 'a' },
  { id: '3', projectId: '3', folderId: 'a' },
  { id: '9', projectId: '9', folderId: 'b' }, // proyecto que no veo
  { id: '5', projectId: '5', folderId: 'zz' }, // carpeta que ya no está: queda suelto
];

test('agruparLateral: carpetas por posición con sus proyectos del más nuevo al más viejo; el resto suelto en su orden', () => {
  const r = agruparLateral(espacios, { carpetas, ubicaciones });
  assert.deepEqual(r.carpetas.map((c) => c.carpeta.id), ['a']);
  assert.deepEqual(r.carpetas[0].espacios.map((e) => e.proyecto.id), ['2', '1', '3']);
  assert.deepEqual(r.sueltos.map((e) => e.proyecto.id), ['4', '5']);
});

test('agruparLateral: quien administra carpetas ve también las vacías (o con proyectos que no ve)', () => {
  const r = agruparLateral(espacios, { carpetas, ubicaciones, administra: true });
  assert.deepEqual(r.carpetas.map((c) => [c.carpeta.id, c.espacios.length]), [['a', 3], ['b', 0], ['v', 0]]);
});

test('agruparLateral: empate de posición por nombre; empate de fecha, el id más alto primero', () => {
  const r = agruparLateral([esp('10', 'x'), esp('9', 'x'), esp('100', 'x')], {
    carpetas: [{ id: 'z', name: 'zeta', position: 1 }, { id: 'y', name: 'Alfa', position: 1 }],
    ubicaciones: [{ projectId: '10', folderId: 'z' }, { projectId: '9', folderId: 'z' }, { projectId: '100', folderId: 'z' }],
    administra: true,
  });
  assert.deepEqual(r.carpetas.map((c) => c.carpeta.id), ['y', 'z']);
  assert.deepEqual(r.carpetas[1].espacios.map((e) => e.proyecto.id), ['100', '10', '9']);
});

test('agruparLateral: sin carpetas todo queda suelto, igual que antes', () => {
  assert.deepEqual(agruparLateral(espacios), { carpetas: [], sueltos: espacios });
});

test('plegadoPorDefecto: carpetas abiertas; en una carpeta, sólo el primero (el más nuevo) abierto', () => {
  assert.equal(plegadoPorDefecto('carpeta', 0), false);
  assert.equal(plegadoPorDefecto('proyecto', 0), false);
  assert.equal(plegadoPorDefecto('proyecto', 1), true);
  assert.equal(plegadoPorDefecto('proyecto', 5), true);
});

test('estaPlegado: lo que eligió el usuario gana; si no, el abierto se despliega; si no, el valor por defecto', () => {
  assert.equal(estaPlegado({}, 'p:1', true), true);
  assert.equal(estaPlegado({ 'p:1': false }, 'p:1', true), false);
  assert.equal(estaPlegado({ 'p:1': true }, 'p:1', false, { contieneAbierto: true }), true);
  assert.equal(estaPlegado({}, 'p:1', true, { contieneAbierto: true }), false);
  assert.equal(estaPlegado(null, 'c:1', false), false);
});

test('leerPliegues / guardarPliegues: JSON en el almacenamiento; roto o sin almacenamiento, vacío', () => {
  const datos = new Map();
  const almacen = { getItem: (k) => datos.get(k) ?? null, setItem: (k, v) => datos.set(k, String(v)) };
  assert.deepEqual(leerPliegues(almacen), {});
  guardarPliegues({ 'c:a': true, 'p:2': false }, almacen);
  assert.deepEqual(leerPliegues(almacen), { 'c:a': true, 'p:2': false });
  datos.set('tareas.lateralPliegues', '{roto');
  assert.deepEqual(leerPliegues(almacen), {});
  datos.set('tareas.lateralPliegues', '[1,2]');
  assert.deepEqual(leerPliegues(almacen), {});
  const explota = { getItem: () => { throw new Error('bloqueado'); }, setItem: () => { throw new Error('bloqueado'); } };
  assert.deepEqual(leerPliegues(explota), {});
  assert.doesNotThrow(() => guardarPliegues({ x: true }, explota));
  assert.deepEqual(leerPliegues(null), {});
});

test('posicionAlMover: subir y bajar una carpeta entre sus vecinas; en el borde, null', () => {
  const lista = [{ id: 'a', position: 100 }, { id: 'b', position: 200 }, { id: 'c', position: 300 }];
  assert.equal(posicionAlMover(lista, 'b', -1), 50);
  assert.equal(posicionAlMover(lista, 'b', 1), 300 + 65536);
  assert.equal(posicionAlMover(lista, 'a', 1), 250);
  assert.equal(posicionAlMover(lista, 'c', -1), 150);
  assert.equal(posicionAlMover(lista, 'a', -1), null);
  assert.equal(posicionAlMover(lista, 'c', 1), null);
  assert.equal(posicionAlMover(lista, 'nada', 1), null);
});

test('puedeMoverProyecto: manager del proyecto, o admin si el proyecto es compartido', () => {
  const managers = [{ projectId: '1', userId: '7' }];
  assert.equal(puedeMoverProyecto({ id: '1', ownerProjectManagerId: 'x' }, managers, { id: '7', role: 'boardUser' }), true);
  assert.equal(puedeMoverProyecto({ id: '1', ownerProjectManagerId: 'x' }, managers, { id: '8', role: 'admin' }), false);
  assert.equal(puedeMoverProyecto({ id: '1', ownerProjectManagerId: null }, managers, { id: '8', role: 'admin' }), true);
  assert.equal(puedeMoverProyecto({ id: '1', ownerProjectManagerId: null }, managers, { id: '8', role: 'projectOwner' }), false);
});

test('cambiosAlMover: entre vecinas, una sola carpeta; con posiciones empatadas, renumera las que hagan falta', () => {
  const lista = [{ id: 'a', position: 100 }, { id: 'b', position: 200 }, { id: 'c', position: 300 }];
  assert.deepEqual(cambiosAlMover(lista, 'b', -1), [{ id: 'b', position: 50 }]);
  assert.deepEqual(cambiosAlMover(lista, 'a', -1), []);
  // Tres creadas en el mismo instante (misma posición): el punto medio no separa la del medio.
  const empate = [{ id: 'a', position: 65536 }, { id: 'b', position: 65536 }, { id: 'c', position: 65536 }];
  // Se renumera en el orden nuevo (a, c, b); las que ya tienen su número no se mandan.
  assert.deepEqual(cambiosAlMover(empate, 'c', -1), [{ id: 'c', position: 131072 }, { id: 'b', position: 196608 }]);
  assert.deepEqual(cambiosAlMover(empate, 'a', 1), [{ id: 'a', position: 131072 }, { id: 'c', position: 196608 }]);
  // Arriba de todo con posición 0: 0/2 = 0 no la separa.
  const cero = [{ id: 'a', position: 0 }, { id: 'b', position: 5 }];
  assert.deepEqual(cambiosAlMover(cero, 'b', -1), [{ id: 'b', position: 65536 }, { id: 'a', position: 131072 }]);
});

test('podarPliegues: sólo quedan las claves de carpetas y proyectos que existen', () => {
  assert.deepEqual(podarPliegues({ 'c:1': true, 'c:2': false, 'p:9': true, 'p:10': false, raro: true }, ['1'], ['10']),
    { 'c:1': true, 'p:10': false });
});
