import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { ordenarConEspejos, espejosPorLista, datosEspejo } from '../../app/web/assets/js/pantallas/tablero/espejos.js';
import { votosDeTarjeta, votacionActiva } from '../../app/web/assets/js/pantallas/tarjeta/votos.js';
import { calcularMovimiento } from '../../app/web/assets/js/pantallas/tablero/arrastre.js';
import { aplicarCambios, normalizarCambios, aplicarExtras } from '../../app/web/assets/js/nucleo/cambios.js';
import { insigniasTarjeta } from '../../app/web/assets/js/pantallas/tablero/tarjeta_mini.js';

const tarjeta = (id, position, listId = 'L1') => ({ id, listId, boardId: 'B', position, name: `T${id}` });
const espejo = (id, position, listId = 'L1', extra = {}) => ({ id, cardId: `o${id}`, boardId: 'B', listId, position, ...extra });

test('ordenarConEspejos intercala tarjetas y espejos por posición', () => {
  const items = ordenarConEspejos([tarjeta('1', 100), tarjeta('2', 300)], [espejo('9', 200), espejo('8', 50)]);
  assert.deepEqual(items.map((x) => `${x.tipo}:${x.id}`), ['espejo:8', 'tarjeta:1', 'espejo:9', 'tarjeta:2']);
  assert.equal(items[1].card.name, 'T1');
  assert.equal(items[0].espejo.cardId, 'o8');
});

test('ordenarConEspejos: a igual posición va primero la tarjeta; sin espejos devuelve las tarjetas en su orden', () => {
  const items = ordenarConEspejos([tarjeta('1', 100)], [espejo('9', 100)]);
  assert.deepEqual(items.map((x) => x.tipo), ['tarjeta', 'espejo']);
  const solas = ordenarConEspejos([tarjeta('2', 5), tarjeta('1', 1)], []);
  assert.deepEqual(solas.map((x) => x.id), ['2', '1'], 'respeta el orden que ya traen las tarjetas');
  assert.deepEqual(ordenarConEspejos([], null), []);
});

test('espejosPorLista agrupa los espejos del tablero por lista', () => {
  const s = crearStore();
  s.upsert('mirrors', espejo('9', 1, 'L1'));
  s.upsert('mirrors', espejo('8', 1, 'L2'));
  s.upsert('mirrors', espejo('7', 1, 'L9', { boardId: 'OTRO' }));
  const m = espejosPorLista(s.estado, 'B');
  assert.deepEqual([...m.keys()].sort(), ['L1', 'L2']);
  assert.equal(m.get('L1')[0].id, '9');
});

test('datosEspejo: con origen muestra nombre, tablero y lista; sin acceso, sinAcceso y ningún dato del origen', () => {
  const con = datosEspejo(espejo('9', 1, 'L1', { source: { card: { id: 'o9', name: 'Origen', dueDate: null }, labels: [{ id: 'l', name: 'Rojo', color: 'berry-red' }],
    users: [{ id: 'u', name: 'Ana' }], boardName: 'Otro tablero', listName: 'Hacer' } }));
  assert.equal(con.sinAcceso, false);
  assert.equal(con.nombre, 'Origen');
  assert.equal(con.cardId, 'o9');
  assert.equal(con.origen, 'Otro tablero · Hacer');
  assert.deepEqual(con.etiquetas.map((l) => l.nombre), ['Rojo']);
  const sin = datosEspejo(espejo('9', 1, 'L1', { source: null }));
  assert.equal(sin.sinAcceso, true);
  assert.equal(sin.nombre, '');
  assert.deepEqual(sin.etiquetas, []);
  const cargando = datosEspejo(espejo('9', 1));
  assert.equal(cargando.cargando, true, 'sin la clave source (llegó por /changes): se está completando');
});

test('votos: quiénes votaron, si voté yo y si el tablero los tiene activados', () => {
  const s = crearStore();
  s.upsert('cards', tarjeta('1', 1));
  s.upsert('votes', { id: '1:u1', cardId: '1', userId: 'u1', boardId: 'B' });
  s.upsert('votes', { id: '1:u2', cardId: '1', userId: 'u2', boardId: 'B' });
  s.upsert('votes', { id: '2:u1', cardId: '2', userId: 'u1', boardId: 'B' });
  assert.deepEqual(votosDeTarjeta(s.estado, '1', 'u2'), { total: 2, mio: true, usuarios: ['u1', 'u2'] });
  assert.deepEqual(votosDeTarjeta(s.estado, '1', 'u3'), { total: 2, mio: false, usuarios: ['u1', 'u2'] });
  assert.equal(votacionActiva(s.estado, 'B'), false, 'sin xBoard: desactivada');
  s.upsert('xBoards', { id: 'B', boardId: 'B', voting: 'members' });
  assert.equal(votacionActiva(s.estado, 'B'), true);
});

test('insigniasTarjeta: los votos se ven sólo si el tablero tiene la votación activada', () => {
  const s = crearStore();
  s.upsert('cards', tarjeta('1', 1));
  s.upsert('votes', { id: '1:u1', cardId: '1', userId: 'u1', boardId: 'B' });
  const tipos = () => insigniasTarjeta(s.estado, s.estado.cards.get('1')).map((i) => i.tipo);
  assert.deepEqual(tipos(), []);
  s.upsert('xBoards', { id: 'B', boardId: 'B', voting: 'members' });
  assert.deepEqual(tipos(), ['votos']);
});

test('calcularMovimiento: un espejo se mueve con PATCH /api/x/mirrors/:id y cuenta las tarjetas como hermanas', () => {
  const s = crearStore();
  s.upsert('lists', { id: 'L1', boardId: 'B', type: 'active', position: 1 });
  s.upsert('cards', tarjeta('1', 100));
  s.upsert('cards', tarjeta('2', 300));
  s.upsert('mirrors', espejo('9', 500));
  const mov = calcularMovimiento({ estado: s.estado, tipo: 'espejo', id: '9', destinoId: 'L1', indice: 1 });
  assert.equal(mov.ruta, '/api/x/mirrors/9');
  assert.deepEqual(mov.cuerpo, { listId: 'L1', position: 200 });
  // Y una tarjeta que se suelta entre dos espejos cae entre ellos (los espejos cuentan como hermanos).
  s.upsert('mirrors', espejo('8', 400));
  const mt = calcularMovimiento({ estado: s.estado, tipo: 'tarjeta', id: '1', destinoId: 'L1', indice: 2,
    visibles: ['2', 'espejo:8', 'espejo:9'] });
  assert.deepEqual(mt.cuerpo, { listId: 'L1', position: 450 });
});

test('cambios: xMirrorUpdate del feed (sin source) conserva el source que ya había', () => {
  const s = crearStore();
  const fuente = { card: { id: 'o9', name: 'Origen' }, labels: [], users: [], boardName: 'X', listName: 'Y' };
  s.upsert('mirrors', espejo('9', 1, 'L1', { source: fuente }));
  const r = normalizarCambios({ items: [{ id: '1', event: 'xMirrorUpdate', data: { item: espejo('9', 7, 'L2') } }], cursor: '1' });
  aplicarCambios(s, r.cambios, { boardId: 'B' });
  const m = s.estado.mirrors.get('9');
  assert.equal(m.listId, 'L2');
  assert.equal(m.position, 7);
  assert.equal(m.source, fuente);
});

test('aplicarExtras purga los espejos del tablero que ya no vienen', () => {
  const s = crearStore();
  s.upsert('mirrors', espejo('9', 1));
  s.upsert('mirrors', espejo('7', 1, 'L9', { boardId: 'OTRO' }));
  aplicarExtras(s, 'B', { item: { boardId: 'B' }, included: { mirrors: [], votes: [] } });
  assert.deepEqual([...s.estado.mirrors.keys()], ['7']);
});

test('convertirEnTarjeta (decisión 8): crea la tarjeta, un ítem vinculado en la misma posición y borra el original', async () => {
  const { convertirEnTarjeta } = await import('../../app/web/assets/js/pantallas/tarjeta/checklists.js');
  const s = crearStore();
  s.upsert('lists', { id: 'L1', boardId: 'B', type: 'active', position: 1, name: 'Hacer' });
  s.upsert('cards', tarjeta('1', 100));
  s.upsert('tasks', { id: 't1', taskListId: 'tl', name: 'Llamar', position: 42, isCompleted: false, linkedCardId: null });
  s.upsert('xTasks', { id: 't1', taskId: 't1', dueDate: null });
  const llamadas = [];
  const pedir = async (metodo, ruta, cuerpo) => {
    llamadas.push([metodo, ruta, cuerpo]);
    if (ruta === '/api/lists/L1/cards') return { item: { ...tarjeta('50', cuerpo.position), name: cuerpo.name } };
    if (ruta === '/api/task-lists/tl/tasks') return { item: { id: 't2', taskListId: 'tl', position: cuerpo.position, linkedCardId: cuerpo.linkedCardId, name: null, isCompleted: false } };
    return { item: { id: 't1' } };
  };
  const nuevo = await convertirEnTarjeta({ store: s, boardId: () => 'B' }, s.estado.tasks.get('t1'), s.estado.lists.get('L1'), { pedir, avisar: () => {} });
  assert.equal(nuevo, 't2', 'devuelve el ítem vinculado nuevo');
  assert.deepEqual(llamadas.map(([m, r]) => `${m} ${r}`), ['POST /api/lists/L1/cards', 'POST /api/task-lists/tl/tasks', 'DELETE /api/tasks/t1']);
  assert.equal(llamadas[0][2].name, 'Llamar');
  assert.ok(llamadas[0][2].position > 100, 'al final de la lista destino');
  assert.deepEqual(llamadas[1][2], { position: 42, linkedCardId: '50' });
  assert.equal(s.estado.tasks.has('t1'), false);
  assert.equal(s.estado.tasks.get('t2').linkedCardId, '50');
  assert.equal(s.estado.cards.get('50').listId, 'L1');
});

test('convertirEnTarjeta pasa el vencimiento del ítem y su responsable como miembro (si es miembro del tablero)', async () => {
  const { convertirEnTarjeta } = await import('../../app/web/assets/js/pantallas/tarjeta/checklists.js');
  const armar = (assigneeUserId) => {
    const s = crearStore();
    s.upsert('lists', { id: 'L1', boardId: 'B', type: 'active', position: 1, name: 'Hacer' });
    s.upsert('boardMemberships', { id: 'bm1', boardId: 'B', userId: 'u7', role: 'editor' });
    s.upsert('boardMemberships', { id: 'bm2', boardId: 'OTRO', userId: 'u9', role: 'editor' });
    s.upsert('tasks', { id: 't1', taskListId: 'tl', name: 'Enviar presupuesto', position: 42, isCompleted: false, linkedCardId: null, assigneeUserId });
    s.upsert('xTasks', { id: 't1', taskId: 't1', dueDate: '2026-12-15T12:00:00.000Z' });
    return s;
  };
  const llamadasDe = async (s) => {
    const llamadas = [];
    const pedir = async (metodo, ruta, cuerpo) => {
      llamadas.push([metodo, ruta, cuerpo]);
      if (ruta === '/api/lists/L1/cards') return { item: { ...tarjeta('50', cuerpo.position), name: cuerpo.name, dueDate: cuerpo.dueDate ?? null } };
      if (ruta === '/api/cards/50/card-memberships') return { item: { id: 'cm1', cardId: '50', userId: cuerpo.userId } };
      if (ruta === '/api/task-lists/tl/tasks') return { item: { id: 't2', taskListId: 'tl', position: cuerpo.position, linkedCardId: cuerpo.linkedCardId, name: null, isCompleted: false } };
      return { item: { id: 't1' } };
    };
    const nuevo = await convertirEnTarjeta({ store: s, boardId: () => 'B' }, s.estado.tasks.get('t1'), s.estado.lists.get('L1'), { pedir, avisar: () => {} });
    return { nuevo, llamadas };
  };
  const s = armar('u7');
  const { nuevo, llamadas } = await llamadasDe(s);
  assert.equal(nuevo, 't2');
  assert.deepEqual(llamadas.map(([m, r]) => `${m} ${r}`),
    ['POST /api/lists/L1/cards', 'POST /api/cards/50/card-memberships', 'POST /api/task-lists/tl/tasks', 'DELETE /api/tasks/t1'],
    'el miembro se suma antes de borrar el ítem');
  assert.equal(llamadas[0][2].dueDate, '2026-12-15T12:00:00.000Z', 'la tarjeta nace con el vencimiento del ítem');
  assert.deepEqual(llamadas[1][2], { userId: 'u7' });
  assert.equal(s.estado.cardMemberships.get('cm1')?.userId, 'u7');
  assert.equal(s.estado.cards.get('50').dueDate, '2026-12-15T12:00:00.000Z');

  const otro = await llamadasDe(armar('u9'));
  assert.deepEqual(otro.llamadas.map(([m, r]) => `${m} ${r}`), ['POST /api/lists/L1/cards', 'POST /api/task-lists/tl/tasks', 'DELETE /api/tasks/t1'],
    'un responsable que no es miembro del tablero no se suma');

  const sin = armar(null);
  sin.upsert('xTasks', { id: 't1', taskId: 't1', dueDate: null });
  const nada = await llamadasDe(sin);
  assert.equal('dueDate' in nada.llamadas[0][2], false, 'sin vencimiento no se manda dueDate');
  assert.equal(nada.llamadas.length, 3);
});

test('tareaVinculada: nombre y lista de la tarjeta, y la casilla sigue su isDueCompleted', async () => {
  const { tareaVinculada } = await import('../../app/web/assets/js/pantallas/tarjeta/checklists.js');
  const s = crearStore();
  s.upsert('lists', { id: 'L1', boardId: 'B', type: 'active', name: 'Hacer' });
  s.upsert('cards', { ...tarjeta('50', 1), name: 'Llamar', isDueCompleted: true });
  assert.deepEqual(tareaVinculada(s.estado, { linkedCardId: '50', isCompleted: false, name: null }),
    { nombre: 'Llamar', lista: 'Hacer', hecha: true });
  assert.deepEqual(tareaVinculada(s.estado, { linkedCardId: '99', isCompleted: true, name: 'Otra' }),
    { nombre: 'Otra', lista: null, hecha: true }, 'tarjeta fuera del store: lo que dice el ítem');
});
