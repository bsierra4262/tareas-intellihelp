// La base (GET /api/projects + estrellas + fondos) vuelta a cargar en un resync quita lo que ya no viene
// (app/web/assets/js/nucleo/base.js).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { aplicarBase, vigilarCarpetas } from '../../app/web/assets/js/nucleo/base.js';
import { capacidades } from '../../app/web/assets/js/nucleo/permisos.js';
import { datosLateral } from '../../app/web/assets/js/pantallas/shell.js';

const yo = { id: '1', role: 'boardUser' };

function respuesta({ proyectos = ['10', '20'], boards = [['100', '10'], ['101', '10'], ['200', '20']],
  managers = [['500', '10', '1']], membresias = [['600', '200', '20', '1']], imagenes = [['700', '10']] } = {}) {
  return {
    items: proyectos.map((id) => ({ id, name: `P${id}`, ownerProjectManagerId: null })),
    included: {
      boards: boards.map(([id, projectId]) => ({ id, projectId, name: `B${id}`, position: Number(id) })),
      projectManagers: managers.map(([id, projectId, userId]) => ({ id, projectId, userId })),
      boardMemberships: membresias.map(([id, boardId, projectId, userId]) => ({ id, boardId, projectId, userId, role: 'editor' })),
      backgroundImages: imagenes.map(([id, projectId]) => ({ id, projectId })),
      baseCustomFieldGroups: [],
    },
  };
}
const estrellas = (...boardIds) => ({ items: boardIds.map((boardId, i) => ({ boardId, position: i })) });
const fondos = (...ids) => ({ items: ids.map((id) => ({ id, background: null })) });

function cargada() {
  const store = crearStore();
  aplicarBase(store, { proyectos: respuesta(), estrellas: estrellas('100', '200'), fondos: fondos('100', '101', '200') }, yo.id);
  // Un tablero abierto trajo la membresía de otra persona (GET /api/boards/:id): no es de la base.
  store.upsert('boardMemberships', { id: '601', boardId: '200', projectId: '20', userId: '2', role: 'viewer' });
  store.upsert('xBoards', { id: '100', boardId: '100', background: null });
  return store;
}

test('carga inicial: todo lo que vino queda en el store', () => {
  const store = cargada();
  const e = store.estado;
  assert.deepEqual([...e.projects.keys()], ['10', '20']);
  assert.deepEqual([...e.boards.keys()], ['100', '101', '200']);
  assert.deepEqual([...e.stars.keys()], ['100', '200']);
  assert.equal(capacidades(e, '101', yo).administrar, true);
});

test('resync con un tablero menos y un manager menos: el lateral no lo muestra y ya no administra', () => {
  const store = cargada();
  // Me sacaron de manager del proyecto 10 (sigo viendo 100 por una membresía nueva) y se borró el 101.
  aplicarBase(store, {
    proyectos: respuesta({ boards: [['100', '10'], ['200', '20']], managers: [],
      membresias: [['600', '200', '20', '1'], ['602', '100', '10', '1']] }),
    estrellas: estrellas('100', '200'),
    fondos: fondos('100', '200'),
  }, yo.id);
  const e = store.estado;
  assert.equal(e.boards.has('101'), false);
  assert.equal(e.projectManagers.size, 0);
  assert.equal(capacidades(e, '100', yo).administrar, false);
  assert.equal(capacidades(e, '100', yo).ver, true);
  const lateral = datosLateral(e, yo).espacios.flatMap((x) => x.tableros.map((b) => b.id));
  assert.deepEqual(lateral.sort(), ['100', '200']);
  assert.equal(e.xBoards.has('101'), false);
});

test('resync sin un proyecto entero: se van el proyecto, sus tableros, managers, imágenes y mis membresías', () => {
  const store = cargada();
  aplicarBase(store, {
    proyectos: respuesta({ proyectos: ['10'], boards: [['100', '10'], ['101', '10']], membresias: [] }),
    estrellas: estrellas('100'),
    fondos: fondos('100', '101'),
  }, yo.id);
  const e = store.estado;
  assert.deepEqual([...e.projects.keys()], ['10']);
  assert.deepEqual([...e.boards.keys()], ['100', '101']);
  assert.equal(e.boardMemberships.has('600'), false); // la mía
  assert.equal(e.boardMemberships.has('601'), true); // la de otra persona: no se toca
  assert.deepEqual([...e.stars.keys()], ['100']); // la estrella quitada (también en otra pestaña) se va
  assert.equal(capacidades(e, '200', yo).ver, false);
  assert.deepEqual([...e.backgroundImages.keys()], ['700']);
});

test('si estrellas o fondos fallaron (null) no se purgan', () => {
  const store = cargada();
  aplicarBase(store, { proyectos: respuesta(), estrellas: null, fondos: null }, yo.id);
  assert.deepEqual([...store.estado.stars.keys()], ['100', '200']);
  assert.equal(store.estado.xBoards.has('100'), true);
});

test('lo creado acá y todavía sin respuesta (tmp-) no se purga', () => {
  const store = cargada();
  store.upsert('boards', { id: 'tmp-1', projectId: '10', name: 'Nuevo' });
  aplicarBase(store, { proyectos: respuesta(), estrellas: estrellas('100', '200'), fondos: fondos('100', '101', '200') }, yo.id);
  assert.equal(store.estado.boards.has('tmp-1'), true);
});

test('la purga y la carga avisan a los suscriptores una sola vez', async () => {
  const store = cargada();
  await Promise.resolve();
  let avisos = 0;
  store.suscribir(() => { avisos++; });
  aplicarBase(store, { proyectos: respuesta({ boards: [['100', '10']] }), estrellas: estrellas(), fondos: fondos('100') }, yo.id);
  await Promise.resolve();
  assert.equal(avisos, 1);
});

test('carpetas (GET /api/x/folders): entran al store; en un resync se va lo que no vino; si fallaron, no se tocan', () => {
  const store = cargada();
  const carpetas = (ids, ubic) => ({
    items: ids.map((id, i) => ({ id, name: `C${id}`, position: i })),
    included: { projectFolders: ubic.map(([projectId, folderId]) => ({ projectId, folderId })) },
  });
  aplicarBase(store, { proyectos: respuesta(), carpetas: carpetas(['1', '2'], [['10', '1'], ['20', '2']]) }, yo.id);
  const e = store.estado;
  assert.deepEqual([...e.xFolders.keys()], ['1', '2']);
  assert.deepEqual(e.xProjectFolders.get('10'), { id: '10', projectId: '10', folderId: '1' });
  aplicarBase(store, { proyectos: respuesta(), carpetas: carpetas(['1'], [['10', '1']]) }, yo.id);
  assert.deepEqual([...e.xFolders.keys()], ['1']);
  assert.deepEqual([...e.xProjectFolders.keys()], ['10']);
  aplicarBase(store, { proyectos: respuesta(), carpetas: null }, yo.id);
  assert.deepEqual([...e.xFolders.keys()], ['1']);
  assert.deepEqual([...e.xProjectFolders.keys()], ['10']);
});

test('vigilarCarpetas: un proyecto nuevo o una carpeta desconocida piden GET /api/x/folders una vez', async () => {
  const store = cargada();
  const pedidos = [];
  const respuesta = { items: [{ id: '7', name: 'Tareas ITHOS', position: 1 }], included: { projectFolders: [{ projectId: '30', folderId: '7' }] } };
  const pedir = async (m, ruta) => { pedidos.push(`${m} ${ruta}`); return respuesta; };
  const parar = vigilarCarpetas({ store, pedir, espera: 1 });
  const esperar = () => new Promise((ok) => setTimeout(ok, 20));
  store.upsert('stars', { id: '101', boardId: '101', position: 9 }); // nada que ver con carpetas
  await esperar();
  assert.deepEqual(pedidos, []);
  // Me sumaron a un tablero de un proyecto que ya estaba en una carpeta: el proyecto aparece (sin evento de carpeta).
  store.upsert('projects', { id: '30', name: 'Diciembre' });
  await esperar();
  assert.deepEqual(pedidos, ['GET /api/x/folders']);
  assert.equal(store.estado.xFolders.get('7').name, 'Tareas ITHOS');
  assert.equal(store.estado.xProjectFolders.get('30').folderId, '7');
  // Una ubicación con carpeta desconocida: un pedido; si sigue sin venir, no insiste.
  store.upsert('xProjectFolders', { id: '10', projectId: '10', folderId: '99' });
  await esperar();
  store.upsert('xProjectFolders', { id: '20', projectId: '20', folderId: '99' });
  await esperar();
  assert.equal(pedidos.length, 2);
  // Un proyecto temporal (creado acá, sin respuesta) no cuenta.
  store.upsert('projects', { id: 'tmp-1', name: 'x' });
  await esperar();
  assert.equal(pedidos.length, 2);
  parar();
  store.upsert('projects', { id: '31', name: 'Otro' });
  await esperar();
  assert.equal(pedidos.length, 2);
});
