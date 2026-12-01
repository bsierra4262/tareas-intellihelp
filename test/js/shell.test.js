import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { datosLateral, carpetasLateral } from '../../app/web/assets/js/pantallas/shell.js';

const yo = { id: '1', role: 'boardUser' };

function estadoDePrueba() {
  const store = crearStore();
  store.aplicar({
    items: [
      { id: '10', name: 'Zeta', isFavorite: true, ownerProjectManagerId: '50' },
      { id: '11', name: 'alfa', isFavorite: false, ownerProjectManagerId: '50' },
      { id: '12', name: 'Beta', isFavorite: false, ownerProjectManagerId: '50' },
      { id: '13', name: 'Ajeno', isFavorite: false, ownerProjectManagerId: '50' },
    ],
    included: {
      projectManagers: [{ id: '50', projectId: '12', userId: '1' }],
      boards: [
        { id: '100', projectId: '10', name: 'Segundo', position: 2 },
        { id: '101', projectId: '10', name: 'Primero', position: 1 },
        { id: '102', projectId: '11', name: 'Ventas', position: 1 },
        { id: '103', projectId: '13', name: 'Sin acceso', position: 1 },
      ],
      boardMemberships: [
        { id: '200', boardId: '100', userId: '1', role: 'editor' },
        { id: '201', boardId: '101', userId: '1', role: 'viewer' },
        { id: '202', boardId: '102', userId: '1', role: 'editor' },
        { id: '203', boardId: '103', userId: '2', role: 'editor' },
      ],
    },
  }, 'projects');
  for (const s of [{ boardId: '102', position: 2 }, { boardId: '100', position: 1 }, { boardId: '103', position: 0 }]) {
    store.upsert('stars', { ...s, id: s.boardId });
  }
  return store.estado;
}

test('datosLateral: favoritos por posición y sólo de tableros que veo', () => {
  const { favoritos } = datosLateral(estadoDePrueba(), yo);
  assert.deepEqual(favoritos.map((b) => b.id), ['100', '102']);
});

test('datosLateral: espacios favoritos primero, después por nombre; tableros por posición', () => {
  const { espacios } = datosLateral(estadoDePrueba(), yo);
  assert.deepEqual(espacios.map((e) => e.proyecto.id), ['10', '11', '12']);
  assert.deepEqual(espacios[0].tableros.map((b) => b.id), ['101', '100']);
  // Sin tableros visibles, el espacio aparece sólo si soy manager (12 sí, 13 no).
  assert.deepEqual(espacios[2].tableros, []);
  assert.equal(espacios[2].esManager, true);
});

test('datosLateral: estado vacío', () => {
  assert.deepEqual(datosLateral(crearStore().estado, yo), { favoritos: [], espacios: [] });
});

test('carpetasLateral: agrupa los espacios del lateral con las carpetas del store', () => {
  const estado = estadoDePrueba();
  const store = { estado };
  estado.xFolders = new Map([['7', { id: '7', name: 'Tareas ITHOS', position: 1 }], ['8', { id: '8', name: 'Vacía', position: 2 }]]);
  estado.xProjectFolders = new Map([['11', { id: '11', projectId: '11', folderId: '7' }]]);
  const { espacios } = datosLateral(store.estado, yo);
  const r = carpetasLateral(store.estado, espacios, yo);
  assert.deepEqual(r.carpetas.map((g) => [g.carpeta.id, g.espacios.map((e) => e.proyecto.id)]), [['7', ['11']]]);
  assert.deepEqual(r.sueltos.map((e) => e.proyecto.id), ['10', '12']);
  // Quien administra carpetas ve también la vacía.
  assert.deepEqual(carpetasLateral(store.estado, espacios, { id: '1', role: 'projectOwner' }).carpetas.map((g) => g.carpeta.id), ['7', '8']);
});
