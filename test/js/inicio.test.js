import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { datosInicio } from '../../app/web/assets/js/pantallas/inicio.js';
import { estiloFondo } from '../../app/web/assets/js/pantallas/tablero/fondos.js';

// Forma de GET /api/projects (Planka): 2 proyectos (el "Zeta" es favorito), 3 tableros. El usuario 1 es miembro
// de 101 y 102; 103 es de otro proyecto donde no es miembro ni manager.
const PROYECTOS = {
  items: [
    { id: '5', name: 'Alfa', description: null, ownerProjectManagerId: null, backgroundType: null,
      backgroundGradient: null, backgroundImageId: null, isHidden: false, isFavorite: false },
    { id: '6', name: 'Zeta', description: null, ownerProjectManagerId: '71', backgroundType: 'image',
      backgroundGradient: null, backgroundImageId: '90', isHidden: false, isFavorite: true },
  ],
  included: {
    projectManagers: [
      { id: '70', projectId: '5', userId: '9' },
      { id: '71', projectId: '6', userId: '9' },
    ],
    boards: [
      { id: '102', projectId: '5', position: 131072, name: 'Segundo' },
      { id: '101', projectId: '5', position: 65536, name: 'Primero' },
      { id: '103', projectId: '6', position: 65536, name: 'Ajeno' },
      { id: '104', projectId: '6', position: 131072, name: 'Del favorito' },
    ],
    boardMemberships: [
      { id: '80', projectId: '5', boardId: '101', userId: '1', role: 'editor', canComment: null },
      { id: '81', projectId: '5', boardId: '102', userId: '1', role: 'viewer', canComment: false },
      { id: '82', projectId: '6', boardId: '104', userId: '1', role: 'editor', canComment: null },
    ],
    backgroundImages: [
      { id: '90', projectId: '6', url: 'https://tareas.test/background-images/7/original.jpg',
        thumbnailUrls: { outside360: 'https://tareas.test/background-images/7/outside-360.jpg' } },
    ],
    users: [{ id: '9', name: 'Otra Persona' }],
  },
};

function estado({ estrellas = [] } = {}) {
  const s = crearStore();
  s.aplicar(PROYECTOS, 'projects');
  s.upsert('users', { id: '1', name: 'Ana', role: 'boardUser' });
  for (const e of estrellas) s.upsert('stars', { ...e, id: e.boardId });
  return s.estado;
}

const ids = (tableros) => tableros.map((b) => b.id);

test('datosInicio no devuelve tableros que el usuario no ve', () => {
  const d = datosInicio(estado({ estrellas: [{ boardId: '103', position: 1 }] }), '1', ['103']);
  const todos = d.espacios.flatMap((e) => ids(e.tableros));
  assert.ok(!todos.includes('103'));
  assert.deepEqual(ids(d.estrellas), []);
  assert.deepEqual(ids(d.recientes), []);
});

test('datosInicio: espacio favorito primero y tableros por posición', () => {
  const d = datosInicio(estado(), '1', []);
  assert.deepEqual(d.espacios.map((e) => e.proyecto.name), ['Zeta', 'Alfa']);
  assert.deepEqual(ids(d.espacios[0].tableros), ['104']);
  assert.deepEqual(ids(d.espacios[1].tableros), ['101', '102']);
});

test('datosInicio: recientes respeta el orden y descarta ids que ya no existen', () => {
  const d = datosInicio(estado(), '1', ['102', '999', '104', '101']);
  assert.deepEqual(ids(d.recientes), ['102', '104', '101']);
});

test('datosInicio: estrellas por posición', () => {
  const d = datosInicio(estado({ estrellas: [{ boardId: '101', position: 200 }, { boardId: '104', position: 100 }] }), '1', []);
  assert.deepEqual(ids(d.estrellas), ['104', '101']);
});

test('datosInicio: el manager ve el espacio aunque no tenga tableros', () => {
  const s = crearStore();
  s.aplicar({ items: [{ id: '7', name: 'Vacío', isFavorite: false }], included: { projectManagers: [{ id: '72', projectId: '7', userId: '1' }] } }, 'projects');
  s.upsert('users', { id: '1', role: 'boardUser' });
  const d = datosInicio(s.estado, '1', []);
  assert.deepEqual(d.espacios.map((e) => [e.proyecto.id, e.tableros.length]), [['7', 0]]);
});

test('estiloFondo: degradado propio del tablero', () => {
  const r = estiloFondo({ background: { type: 'gradient', value: 'ocean-dive' } }, PROYECTOS.items[0], []);
  assert.equal(r.variables['--tablero-fondo'], 'var(--degradado-ocean-dive)');
  assert.equal(r.clase, 'fondo-tablero--degradado');
});

test('estiloFondo: sin xBoard y proyecto con imagen → url de la imagen', () => {
  const r = estiloFondo(null, PROYECTOS.items[1], PROYECTOS.included.backgroundImages);
  assert.equal(r.variables['--tablero-fondo'], 'url("https://tareas.test/background-images/7/original.jpg")');
  assert.equal(r.clase, 'fondo-tablero--imagen');
  const mini = estiloFondo(null, PROYECTOS.items[1], new Map([['90', PROYECTOS.included.backgroundImages[0]]]), { miniatura: true });
  assert.equal(mini.variables['--tablero-fondo'], 'url("https://tareas.test/background-images/7/outside-360.jpg")');
});

test('estiloFondo: prioridad tablero → proyecto → --fondo', () => {
  const proyectoDegradado = { backgroundType: 'gradient', backgroundGradient: 'purple-rain' };
  assert.equal(estiloFondo({ background: { type: 'color', value: 'lima' } }, proyectoDegradado, []).variables['--tablero-fondo'], 'var(--fondo-lima)');
  assert.equal(estiloFondo({ background: { type: 'color', value: 'lima' } }, proyectoDegradado, []).clase, 'fondo-tablero--color fondo-tablero--claro');
  assert.equal(estiloFondo({ background: null }, proyectoDegradado, []).variables['--tablero-fondo'], 'var(--degradado-purple-rain)');
  const nada = estiloFondo(null, { backgroundType: null }, []);
  assert.deepEqual(nada, { clase: 'fondo-tablero--defecto', variables: { '--tablero-fondo': 'var(--fondo)' } });
});

test('estiloFondo: valores desconocidos o URL inseguras caen al siguiente', () => {
  const proyecto = { backgroundType: 'image', backgroundImageId: '91' };
  const imagenes = [{ id: '91', url: 'javascript:alert(1)' }];
  assert.equal(estiloFondo({ background: { type: 'gradient', value: 'x);background:red' } }, proyecto, imagenes).variables['--tablero-fondo'], 'var(--fondo)');
  // Imagen del tablero que ya no existe: cae al fondo del proyecto.
  const r = estiloFondo({ background: { type: 'image', imageId: '404' } }, PROYECTOS.items[1], PROYECTOS.included.backgroundImages);
  assert.equal(r.clase, 'fondo-tablero--imagen');
});

test('agruparMisTarjetas: por tablero, vencimiento primero y sin fecha al final', async () => {
  const { agruparMisTarjetas } = await import('../../app/web/assets/js/pantallas/mis_tarjetas.js');
  const g = agruparMisTarjetas({
    items: [
      { id: 'a', boardId: '101', listId: '1', name: 'sin fecha', dueDate: null, position: 1 },
      { id: 'b', boardId: '101', listId: '1', name: 'vence después', dueDate: '2026-12-10T12:00:00.000Z', position: 2 },
      { id: 'c', boardId: '101', listId: '1', name: 'vence antes', dueDate: '2026-12-01T12:00:00.000Z', position: 3 },
      { id: 'd', boardId: '104', listId: '2', name: 'otro tablero', dueDate: null, position: 1 },
      { id: 'e', boardId: '999', listId: '2', name: 'tablero que no vino', dueDate: null, position: 1 },
    ],
    included: {
      boards: [{ id: '101', projectId: '6', position: 1, name: 'B1' }, { id: '104', projectId: '5', position: 1, name: 'B4' }],
      lists: [{ id: '1', position: 1, name: 'L1' }, { id: '2', position: 1, name: 'L2' }],
      projects: [{ id: '5', name: 'Alfa' }, { id: '6', name: 'Zeta' }],
    },
  });
  assert.deepEqual(g.map((x) => x.board.id), ['104', '101']);
  assert.deepEqual(g[1].tarjetas.map((x) => x.card.id), ['c', 'b', 'a']);
  assert.equal(g[1].tarjetas[0].lista.name, 'L1');
});

test('aplicarFondosTableros: guarda el fondo y no pisa el resto del xBoard', async () => {
  const { aplicarFondosTableros } = await import('../../app/web/assets/js/pantallas/tablero/fondos.js');
  const s = crearStore();
  s.upsert('xBoards', { id: '101', boardId: '101', background: null, voting: 'members', isTemplate: false });
  aplicarFondosTableros(s, { items: [{ id: '101', background: { type: 'color', value: 'lima' } }, { id: 102, background: null }] });
  assert.deepEqual(s.estado.xBoards.get('101'), { id: '101', boardId: '101', background: { type: 'color', value: 'lima' }, voting: 'members', isTemplate: false });
  assert.deepEqual(s.estado.xBoards.get('102'), { id: '102', boardId: '102', background: null });
  aplicarFondosTableros(s, null); // falló el pedido: no hace nada
  assert.equal(s.estado.xBoards.size, 2);
});

test('alternarEstrella: optimista, un pedido por tablero a la vez y vuelve atrás si falla', async () => {
  const { alternarEstrella } = await import('../../app/web/assets/js/pantallas/inicio.js');
  const s = crearStore();
  const llamadas = [];
  const avisos = [];
  let fallar;
  const deps = {
    pedir: (metodo, ruta) => {
      llamadas.push(`${metodo} ${ruta}`);
      return new Promise((ok, falla) => { fallar = () => falla(new Error('500')); });
    },
    avisar: (texto) => avisos.push(texto),
  };
  const original = console.error;
  console.error = () => {};
  try {
    const primera = alternarEstrella(s, { id: '101' }, deps);
    assert.ok(s.estado.stars.has('101'), 'la estrella aparece antes de que conteste el servidor');
    await alternarEstrella(s, { id: '101' }, deps); // segundo clic con el pedido en vuelo: no hace nada
    assert.deepEqual(llamadas, ['PUT /api/x/boards/101/star']);
    assert.ok(s.estado.stars.has('101'));
    fallar();
    await primera;
    assert.ok(!s.estado.stars.has('101'), 'si falla, vuelve atrás');
    assert.equal(avisos.length, 1);
    // Terminado el pedido, se puede volver a intentar.
    const otra = alternarEstrella(s, { id: '101' }, deps);
    assert.equal(llamadas.length, 2);
    fallar();
    await otra;
  } finally {
    console.error = original;
  }
});
