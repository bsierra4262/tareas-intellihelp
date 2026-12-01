import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { normalizarCambios, aplicarCambios, iniciarSondeo, tipoDeEvento, planLlegadas, aplicarExtras, fotoExtras } from '../../app/web/assets/js/nucleo/cambios.js';

const leer = (n) => JSON.parse(readFileSync(new URL(`./fixtures/${n}.json`, import.meta.url), 'utf8'));
const conTablero = () => {
  const s = crearStore();
  s.aplicar(leer('tablero'), 'boards');
  return s;
};

test('tipoDeEvento: evento de /changes → clave del store', () => {
  assert.deepEqual(tipoDeEvento('cardCreate'), { tipo: 'cards', accion: 'crear' });
  assert.deepEqual(tipoDeEvento('customFieldUpdate'), { tipo: 'customFields', accion: 'actualizar' });
  assert.deepEqual(tipoDeEvento('listClear'), { tipo: 'lists', accion: 'vaciar' });
  assert.deepEqual(tipoDeEvento('taskListDelete'), { tipo: 'taskLists', accion: 'borrar' });
  assert.deepEqual(tipoDeEvento('xCardUpdate'), { tipo: 'xCards', accion: 'reemplazar' });
  assert.deepEqual(tipoDeEvento('xMirrorDelete'), { tipo: 'mirrors', accion: 'borrar' });
  assert.deepEqual(tipoDeEvento('xVoteUpdate'), { tipo: 'votes', accion: 'reemplazar' });
  assert.equal(tipoDeEvento('webhookUpdate'), null);
  assert.equal(tipoDeEvento('configUpdate'), null);
  assert.equal(tipoDeEvento('algoRaro'), null);
});

test('normalizarCambios da el cursor y los cambios (sin los que la interfaz ignora)', () => {
  const r = normalizarCambios(leer('cambios'));
  assert.equal(r.cursor, '1208');
  assert.equal(r.reset, false);
  assert.equal(r.cambios.length, 7, 'webhookUpdate no cuenta');
  assert.deepEqual(r.cambios.map((c) => [c.tipo, c.id, c.borrado]), [
    ['cards', '36', false], ['cards', '31', false], ['cards', '32', true], ['cards', '33', false],
    ['labels', '40', false], ['xCards', '30', false], ['notifications', '500', false],
  ]);
  assert.equal(r.cambios[0].included.lists[0].id, '20');
});

test('normalizarCambios: resync y respuestas raras', () => {
  assert.deepEqual(normalizarCambios({ items: [], cursor: '99', resync: true }), { cursor: '99', cambios: [], reset: true });
  assert.deepEqual(normalizarCambios(null), { cursor: null, cambios: [], reset: false });
  const r = normalizarCambios({ items: [{ id: '1', event: 'cardUpdate', data: {} }, { id: '2', event: 'cardUpdate' }], cursor: 7 });
  assert.equal(r.cursor, '7');
  assert.equal(r.cambios.length, 0, 'sin item con id no hay cambio');
});

test('aplicarCambios agrega la tarjeta creada por otro, borra la borrada y saca la que se fue a otro tablero', () => {
  const s = conTablero();
  const antesLista = s.estado.lists.get('20');
  const r = aplicarCambios(s, normalizarCambios(leer('cambios')).cambios, { boardId: '10' });
  const e = s.estado;
  assert.equal(e.cards.get('36')?.name, 'Llamar al proveedor');
  assert.equal(e.cards.has('32'), false);
  assert.equal(e.cards.has('33'), false, 'boardId null = se fue');
  assert.equal(e.cards.get('31').name, 'Pedir tres cotizaciones');
  assert.equal(e.labels.get('40').position, 300000, 'parcial: merge');
  assert.equal(e.labels.get('40').name, leer('tablero').included.labels[0].name, 'el merge conserva lo demás');
  assert.equal(e.xCards.get('30').coverColor, 'berry-red');
  assert.equal(e.notifications.get('500').type, 'addMemberToCard');
  assert.equal(e.users.get('2').name, 'Ana Pérez');
  assert.equal(e.lists.get('20').name, antesLista.name);
  assert.equal(r.aplicados, 7);
  assert.equal(r.omitidos, 0);
  assert.deepEqual(r.quitadas.cards.sort(), ['32', '33']);
});

test('aplicarCambios es idempotente (la misma fila por el board y por el usuario)', () => {
  const s = conTablero();
  const cambios = normalizarCambios(leer('cambios')).cambios;
  aplicarCambios(s, cambios, { boardId: '10' });
  const foto = JSON.stringify(Object.fromEntries(Object.entries(s.estado).map(([k, m]) => [k, [...m.entries()]])));
  aplicarCambios(s, cambios, { boardId: '10' });
  const otra = JSON.stringify(Object.fromEntries(Object.entries(s.estado).map(([k, m]) => [k, [...m.entries()]])));
  assert.equal(otra, foto);
});

test('Update de algo que no está se ignora; Update completo de una tarjeta que llega de otro tablero la agrega', () => {
  const s = conTablero();
  const r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: { id: '777', isSubscribed: true } } },
    { id: '2', event: 'cardUpdate', data: { item: { id: '778', boardId: '10', listId: '20', name: 'Vino de otro', position: 5 } } },
    { id: '3', event: 'cardUpdate', data: { item: { id: '779', boardId: '11', listId: '500', name: 'De otro tablero' } } },
  ], cursor: '3' }).cambios, { boardId: '10' });
  assert.equal(s.estado.cards.has('777'), false);
  assert.equal(s.estado.cards.get('778')?.name, 'Vino de otro');
  assert.equal(s.estado.cards.has('779'), false);
  assert.equal(r.aplicados, 1);
});

test('renumeración: cardUpdate/listUpdate parciales {id, position} se mezclan sobre lo cargado', () => {
  const s = conTablero();
  const antes = s.estado.cards.get('31');
  const listaAntes = s.estado.lists.get('21');
  const r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: { id: '31', position: 16384 } } },
    { id: '2', event: 'listUpdate', data: { item: { id: '21', position: 32768 } } },
    { id: '3', event: 'cardUpdate', data: { item: { id: '888', position: 1 } } },
  ], cursor: '3' }).cambios, { boardId: '10' });
  assert.deepEqual(s.estado.cards.get('31'), { ...antes, position: 16384 });
  assert.deepEqual(s.estado.lists.get('21'), { ...listaAntes, position: 32768 });
  assert.equal(s.estado.cards.has('888'), false, 'parcial de algo que no está: nada');
  assert.equal(r.aplicados, 2);
});

test('listUpdate con boardId null saca la lista y sus tarjetas; listClear vacía la papelera; listDelete también', () => {
  const s = conTablero();
  s.upsert('lists', { id: '29', boardId: '10', type: 'trash', position: null });
  s.upsert('cards', { id: '290', boardId: '10', listId: '29', name: 'En la papelera' });
  aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'listUpdate', data: { item: { id: '21', boardId: null } } },
    { id: '2', event: 'listClear', data: { item: { id: '29', boardId: '10', type: 'trash' } } },
  ], cursor: '2' }).cambios, { boardId: '10' });
  const e = s.estado;
  assert.equal(e.lists.has('21'), false);
  assert.equal([...e.cards.values()].some((c) => c.listId === '21'), false);
  assert.equal(e.lists.has('29'), true, 'la papelera queda');
  assert.equal(e.cards.has('290'), false);
  aplicarCambios(s, normalizarCambios({ items: [{ id: '3', event: 'listDelete', data: { item: { id: '20' } } }], cursor: '3' }).cambios);
  assert.equal(e.lists.has('20'), false);
  assert.equal([...e.cards.values()].some((c) => c.listId === '20'), false);
});

test('cambio no pisa una entidad pendiente', () => {
  const s = conTablero();
  s.upsert('cards', { ...s.estado.cards.get('30'), position: 999 });
  s.marcarPendiente('cards', '30');
  const r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: { ...s.estado.cards.get('30'), position: 65536 } } },
  ], cursor: '1' }).cambios, { boardId: '10' });
  assert.equal(r.omitidos, 1);
  assert.equal(r.aplicados, 0);
  assert.equal(r.diferidos.length, 1, 'se devuelve para reintentar');
  assert.equal(s.estado.cards.get('30').position, 999, 'la posición local queda');
});

test('un borrado remoto gana aunque haya una escritura pendiente', () => {
  const s = conTablero();
  s.marcarPendiente('cards', '30');
  aplicarCambios(s, normalizarCambios({ items: [{ id: '1', event: 'cardDelete', data: { item: { id: '30' } } }], cursor: '1' }).cambios);
  assert.equal(s.estado.cards.has('30'), false);
  assert.equal(s.esPendiente('cards', '30'), false);
});

test('una versión más vieja que la del store no la pisa (eco atrasado)', () => {
  const s = conTablero();
  s.upsert('cards', { ...s.estado.cards.get('31'), name: 'Nuevo', updatedAt: '2026-11-30T15:00:10.000Z' });
  const r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: { ...s.estado.cards.get('31'), name: 'Viejo', updatedAt: '2026-11-30T15:00:05.000Z' } } },
  ], cursor: '1' }).cambios);
  assert.equal(s.estado.cards.get('31').name, 'Nuevo');
  assert.equal(r.omitidos, 1);
  assert.equal(r.diferidos.length, 0);
});

const filas = (...xs) => normalizarCambios({ items: xs.map(([event, item], i) => ({ id: String(i + 1), event, data: { item } })), cursor: '9' }).cambios;
const comentario = (id, extra = {}) => ({ id, cardId: '31', userId: '2', text: 'hola', createdAt: '2026-11-30T15:00:00.000Z', updatedAt: null, ...extra });

test('eco de un Create (updatedAt null) no pisa la versión editada del store', () => {
  const s = conTablero();
  s.upsert('comments', comentario('700', { text: 'editado', updatedAt: '2026-11-30T15:01:00.000Z' }));
  const r = aplicarCambios(s, filas(['commentCreate', comentario('700')]));
  assert.equal(s.estado.comments.get('700').text, 'editado');
  assert.equal(r.omitidos, 1);
  // Un parcial sin updatedAt ({id, position}) no es un eco viejo: se mezcla.
  s.upsert('cards', { ...s.estado.cards.get('31'), updatedAt: '2026-11-30T15:00:10.000Z' });
  aplicarCambios(s, filas(['cardUpdate', { id: '31', position: 123 }]));
  assert.equal(s.estado.cards.get('31').position, 123);
});

test('lo borrado acá no revive con un Create atrasado (30 s); pasado ese tiempo o restaurado, sí', () => {
  const s = conTablero();
  s.upsert('comments', comentario('701'));
  s.quitar('comments', '701');
  aplicarCambios(s, filas(['commentCreate', comentario('701')]));
  assert.equal(s.estado.comments.has('701'), false);
  aplicarCambios(s, filas(['commentCreate', comentario('701')]), { ahora: Date.now() + 31000 });
  assert.equal(s.estado.comments.has('701'), true);
  // Restaurar a propósito (falló el DELETE) limpia la marca.
  s.upsert('attachments', { id: 'a1', cardId: '31' });
  s.quitar('attachments', 'a1');
  s.upsert('attachments', { id: 'a1', cardId: '31' });
  assert.equal(s.borradoReciente('attachments', 'a1'), false);
});

test('comentarios de otros por /changes ajustan commentsTotal de la tarjeta, una sola vez', () => {
  const s = conTablero();
  s.upsert('cards', { ...s.estado.cards.get('31'), commentsTotal: 2 });
  const total = () => s.estado.cards.get('31').commentsTotal;
  aplicarCambios(s, filas(['commentCreate', comentario('702')]));
  assert.equal(total(), 3);
  aplicarCambios(s, filas(['commentCreate', comentario('702')], ['commentCreate', comentario('702')])); // por el board y por el usuario
  assert.equal(total(), 3);
  aplicarCambios(s, filas(['commentDelete', comentario('702')], ['commentDelete', comentario('702')]));
  assert.equal(total(), 2);
  // Uno que nunca se cargó (página vieja) también resta.
  aplicarCambios(s, filas(['commentDelete', comentario('650')]));
  assert.equal(total(), 1);
  aplicarCambios(s, filas(['commentDelete', comentario('650')]), { ahora: Date.now() + 60000 });
  assert.equal(total(), 1);
});

test('los ecos de lo propio no cuentan dos veces', () => {
  const s = conTablero();
  s.upsert('cards', { ...s.estado.cards.get('31'), commentsTotal: 5 });
  const total = () => s.estado.cards.get('31').commentsTotal;
  // Comentario propio: ya está en el store (respuesta del POST, que sumó en la pantalla).
  s.upsert('comments', comentario('703', { userId: '1' }));
  aplicarCambios(s, filas(['commentCreate', comentario('703', { userId: '1' })]));
  assert.equal(total(), 5);
  // Borrado propio: el store ya lo quitó (y restó en la pantalla).
  s.quitar('comments', '703');
  aplicarCambios(s, filas(['commentDelete', comentario('703', { userId: '1' })]));
  assert.equal(total(), 5);
});

// ---------- sondeo ----------

function documentoFalso(estado = 'visible') {
  const d = new EventTarget();
  d.visibilityState = estado;
  d.cambiar = (v) => { d.visibilityState = v; d.dispatchEvent(new Event('visibilitychange')); };
  return d;
}

/** pedir falso: anota las rutas; `fallar` = cantidad de consultas siguientes que fallan. */
function pedirFalso() {
  const f = async (metodo, ruta) => {
    f.rutas.push(ruta);
    if (ruta.includes('/changes') && ruta.includes('since=') && f.fallar > 0) {
      f.fallar--;
      const e = new Error('red');
      e.status = 0;
      throw e;
    }
    if (ruta.includes('/changes')) return f.respuesta ?? { items: [], cursor: '50', resync: false };
    return { item: {}, included: {} };
  };
  f.rutas = [];
  f.fallar = 0;
  f.consultas = () => f.rutas.filter((r) => r.includes('since=')).length;
  return f;
}

const vaciar = () => new Promise((ok) => setImmediate(ok));

async function avanzar(ms) {
  mock.timers.tick(ms);
  await vaciar();
  await vaciar();
}

test('sondeo: pide el cursor ya, consulta a los 4000 ms visible y a los 30000 oculto', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const pedir = pedirFalso();
  const documento = documentoFalso();
  const detener = iniciarSondeo({ boardId: '10', store: crearStore(), pedir, documento, espejos: 0 });
  await detener.listo;
  await vaciar();
  assert.deepEqual(pedir.rutas, ['/api/boards/10/changes']);
  await avanzar(3999);
  assert.equal(pedir.consultas(), 0);
  await avanzar(1);
  assert.equal(pedir.consultas(), 1);
  assert.equal(pedir.rutas.at(-1), '/api/boards/10/changes?since=50');
  documento.cambiar('hidden');
  await avanzar(29999);
  assert.equal(pedir.consultas(), 1);
  await avanzar(1);
  assert.equal(pedir.consultas(), 2);
  documento.cambiar('visible'); // al volver: consulta ya
  await vaciar();
  assert.equal(pedir.consultas(), 3);
  await avanzar(4000);
  assert.equal(pedir.consultas(), 4);
  detener();
  await avanzar(60000);
  assert.equal(pedir.consultas(), 4, 'detenido no consulta más');
});

test('sondeo: dos errores seguidos llevan la espera a 16000 y un éxito la vuelve a 4000', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const pedir = pedirFalso();
  const detener = iniciarSondeo({ store: crearStore(), pedir, documento: documentoFalso() });
  await detener.listo;
  assert.equal(pedir.rutas[0], '/api/changes', 'fuera de un tablero: el feed general');
  pedir.fallar = 2;
  await avanzar(4000); // error 1 → 8000
  assert.equal(pedir.consultas(), 1);
  await avanzar(7999);
  assert.equal(pedir.consultas(), 1);
  await avanzar(1); // error 2 → 16000
  assert.equal(pedir.consultas(), 2);
  await avanzar(15999);
  assert.equal(pedir.consultas(), 2);
  await avanzar(1); // éxito → 4000
  assert.equal(pedir.consultas(), 3);
  await avanzar(4000);
  assert.equal(pedir.consultas(), 4);
  detener();
});

test('sondeo: la espera con errores no pasa de 60000', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const pedir = pedirFalso();
  const detener = iniciarSondeo({ store: crearStore(), pedir, documento: documentoFalso() });
  await detener.listo;
  pedir.fallar = 100;
  await avanzar(4000);
  for (const espera of [8000, 16000, 32000, 60000, 60000]) {
    await avanzar(espera);
  }
  assert.equal(pedir.consultas(), 6);
  detener();
});

test('sondeo: un solo pedido en vuelo', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  let soltar;
  let consultas = 0;
  const pedir = async (m, ruta) => {
    if (!ruta.includes('since=')) return { items: [], cursor: '1', resync: false };
    consultas++;
    await new Promise((ok) => { soltar = ok; });
    return { items: [], cursor: '1', resync: false };
  };
  const documento = documentoFalso();
  const detener = iniciarSondeo({ store: crearStore(), pedir, documento });
  await detener.listo;
  await avanzar(4000);
  assert.equal(consultas, 1);
  documento.cambiar('hidden');
  documento.cambiar('visible'); // quiere consultar ya, pero hay una en vuelo
  await avanzar(60000);
  assert.equal(consultas, 1);
  soltar();
  await vaciar();
  await avanzar(4000);
  assert.equal(consultas, 2);
  detener();
});

test('sondeo: aplica los cambios, sigue desde el cursor y con resync llama a alReset', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const s = conTablero();
  const pedir = pedirFalso();
  let resets = 0;
  const aplicados = [];
  const detener = iniciarSondeo({ boardId: '10', store: s, pedir, documento: documentoFalso(), espejos: 0,
    alReset: () => { resets++; }, alAplicar: (r) => aplicados.push(r) });
  await detener.listo;
  pedir.respuesta = leer('cambios');
  await avanzar(4000);
  assert.equal(s.estado.cards.get('36')?.name, 'Llamar al proveedor');
  assert.deepEqual(aplicados[0].quitadas.cards.sort(), ['32', '33']);
  pedir.respuesta = { items: [], cursor: '2000', resync: true };
  await avanzar(4000);
  assert.equal(pedir.rutas.at(-1), '/api/boards/10/changes?since=1208');
  assert.equal(resets, 1);
  pedir.respuesta = { items: [], cursor: '2000', resync: false };
  await avanzar(4000);
  assert.equal(pedir.rutas.at(-1), '/api/boards/10/changes?since=2000');
  assert.equal(resets, 1);
  detener();
});

test('sondeo: lo diferido por pendiente se aplica cuando la escritura termina', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const s = conTablero();
  const pedir = pedirFalso();
  const detener = iniciarSondeo({ boardId: '10', store: s, pedir, documento: documentoFalso(), espejos: 0 });
  await detener.listo;
  s.marcarPendiente('cards', '31');
  pedir.respuesta = { items: [{ id: '60', event: 'cardUpdate', data: { item: { ...s.estado.cards.get('31'), name: 'Remoto' } } }], cursor: '60', resync: false };
  await avanzar(4000);
  assert.notEqual(s.estado.cards.get('31').name, 'Remoto');
  s.liberarPendiente('cards', '31');
  pedir.respuesta = { items: [], cursor: '60', resync: false };
  await avanzar(4000);
  assert.equal(s.estado.cards.get('31').name, 'Remoto');
  detener();
});

test('sondeo: si el primer cursor falla, al conseguirlo pide recargar (los datos pueden ser de antes)', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  let fallas = 1;
  let resets = 0;
  const pedir = async () => {
    if (fallas-- > 0) throw Object.assign(new Error('red'), { status: 0 });
    return { items: [], cursor: '5', resync: false };
  };
  const detener = iniciarSondeo({ store: crearStore(), pedir, documento: documentoFalso(), alReset: () => { resets++; } });
  await detener.listo; // no se queda colgado aunque falle
  assert.equal(resets, 0);
  await avanzar(8000);
  assert.equal(resets, 1);
  detener();
});

test('sondeo del tablero: espejos y extras cada 60 s, sólo visible', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const pedir = pedirFalso();
  const documento = documentoFalso();
  const detener = iniciarSondeo({ boardId: '10', store: crearStore(), pedir, documento });
  await detener.listo;
  const extras = () => pedir.rutas.filter((r) => r === '/api/x/boards/10').length;
  await avanzar(59999);
  assert.equal(extras(), 0);
  await avanzar(1);
  assert.equal(extras(), 1);
  documento.cambiar('hidden');
  await avanzar(120000);
  assert.equal(extras(), 1);
  detener();
});

// ---------- ronda 1 de revisión ----------

test('fantasma: un borrado olvida los diferidos de esa tarjeta (del mismo lote y de los anteriores)', () => {
  const s = conTablero();
  s.marcarPendiente('cards', '30');
  const viejo = { ...s.estado.cards.get('30'), name: 'y' };
  let r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: viejo } },
    { id: '2', event: 'cardDelete', data: { item: { id: '30' } } },
  ], cursor: '2' }).cambios, { boardId: '10' });
  assert.equal(r.diferidos.length, 0);
  r = aplicarCambios(s, r.diferidos, { boardId: '10' });
  assert.equal(s.estado.cards.has('30'), false, 'no reaparece');

  // Diferido en una vuelta; en la siguiente llega que se fue a otro tablero.
  s.marcarPendiente('cards', '31');
  r = aplicarCambios(s, normalizarCambios({ items: [{ id: '3', event: 'cardUpdate', data: { item: { ...s.estado.cards.get('31'), name: 'z' } } }], cursor: '3' }).cambios, { boardId: '10' });
  assert.equal(r.diferidos.length, 1);
  r = aplicarCambios(s, [...r.diferidos, ...normalizarCambios({ items: [{ id: '4', event: 'cardUpdate', data: { item: { id: '31', boardId: null } } }], cursor: '4' }).cambios], { boardId: '10' });
  assert.equal(r.diferidos.length, 0);
  assert.equal(s.estado.cards.has('31'), false);

  // Una lista que se va se lleva los diferidos de sus tarjetas.
  s.marcarPendiente('cards', '34');
  const listaDe34 = s.estado.cards.get('34').listId;
  r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '5', event: 'cardUpdate', data: { item: { ...s.estado.cards.get('34'), name: 'w' } } },
    { id: '6', event: 'listUpdate', data: { item: { id: listaDe34, boardId: null } } },
  ], cursor: '6' }).cambios, { boardId: '10' });
  assert.equal(r.diferidos.length, 0);
});

test('customFieldValueUpdate es un upsert (el servidor no manda Create)', () => {
  assert.deepEqual(tipoDeEvento('customFieldValueUpdate'), { tipo: 'customFieldValues', accion: 'reemplazar' });
  const s = conTablero();
  const r = aplicarCambios(s, normalizarCambios({ items: [{ id: '1', event: 'customFieldValueUpdate',
    data: { item: { id: '900', cardId: '30', customFieldGroupId: '3', customFieldId: '4', content: 'hola' } } }], cursor: '1' }).cambios, { boardId: '10' });
  assert.equal(s.estado.customFieldValues.get('900')?.content, 'hola');
  assert.equal(r.aplicados, 1);
});

test('listDelete: las tarjetas que pasaron a la papelera se actualizan, no se quitan', () => {
  const s = conTablero();
  const enLista = [...s.estado.cards.values()].filter((c) => c.listId === '20');
  assert.ok(enLista.length > 0);
  const movidas = enLista.map((c) => ({ ...c, listId: '29', position: null }));
  aplicarCambios(s, normalizarCambios({ items: [{ id: '1', event: 'listDelete', data: { item: { id: '20', boardId: '10' },
    included: { cards: movidas, boards: [{ id: '10', name: s.estado.boards.get('10').name }] } } }], cursor: '1' }).cambios, { boardId: '10' });
  assert.equal(s.estado.lists.has('20'), false);
  for (const c of enLista) assert.equal(s.estado.cards.get(c.id)?.listId, '29');
});

test('planLlegadas: pocas tarjetas una por una; una lista o muchas tarjetas, recarga', () => {
  const t = (id) => ({ tipo: 'cards', id });
  assert.deepEqual(planLlegadas([]), { tarjetas: [], recargar: false });
  assert.deepEqual(planLlegadas([t('1'), t('2'), t('1')]), { tarjetas: ['1', '2'], recargar: false });
  assert.deepEqual(planLlegadas([t('1'), t('2'), t('3')]), { tarjetas: ['1', '2', '3'], recargar: false });
  assert.deepEqual(planLlegadas([t('1'), t('2'), t('3'), t('4')]), { tarjetas: [], recargar: true });
  assert.deepEqual(planLlegadas([{ tipo: 'lists', id: '9' }, t('1')]), { tarjetas: [], recargar: true });
  const s = conTablero();
  const r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: { id: '778', boardId: '10', listId: '20', name: 'Vino', position: 5 } } },
    { id: '2', event: 'listUpdate', data: { item: { id: '779', boardId: '10', type: 'active', name: 'Lista que vino', position: 9 } } },
  ], cursor: '2' }).cambios, { boardId: '10' });
  assert.deepEqual(r.llegadas, [{ tipo: 'cards', id: '778' }, { tipo: 'lists', id: '779' }]);
});

test('sondeo: una tarjeta que llega de otro tablero se completa con GET /api/cards/:id', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const s = conTablero();
  const pedir = pedirFalso();
  const conTarjeta = async (m, ruta, ...resto) => {
    if (ruta === '/api/cards/778') {
      pedir.rutas.push(ruta);
      return { item: { id: '778', boardId: '10', listId: '20', name: 'Vino', position: 5, isSubscribed: true },
        included: { cardLabels: [{ id: '880', cardId: '778', labelId: '40' }] } };
    }
    return pedir(m, ruta, ...resto);
  };
  const detener = iniciarSondeo({ boardId: '10', store: s, pedir: conTarjeta, documento: documentoFalso(), espejos: 0 });
  await detener.listo;
  pedir.respuesta = { items: [{ id: '1', event: 'cardUpdate', data: { item: { id: '778', boardId: '10', listId: '20', name: 'Vino', position: 5 } } }], cursor: '1', resync: false };
  await avanzar(4000);
  assert.ok(pedir.rutas.includes('/api/cards/778'));
  assert.equal(s.estado.cards.get('778').isSubscribed, true);
  assert.equal(s.estado.cardLabels.get('880')?.labelId, '40');
  detener();
});

test('sondeo: muchas llegadas juntas → una sola recarga, con espera', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const pedir = pedirFalso();
  let resets = 0;
  const detener = iniciarSondeo({ boardId: '10', store: conTablero(), pedir, documento: documentoFalso(), espejos: 0, alReset: () => { resets++; } });
  await detener.listo;
  pedir.respuesta = { items: ['701', '702', '703', '704'].map((id, i) => ({ id: String(i + 1), event: 'cardUpdate',
    data: { item: { id, boardId: '10', listId: '20', name: id, position: i } } })), cursor: '4', resync: false };
  await avanzar(4000);
  assert.equal(resets, 0);
  await avanzar(500);
  assert.equal(resets, 1);
  assert.equal(pedir.rutas.some((r) => r.startsWith('/api/cards/')), false);
  detener();
});

test('sondeo: el tablero que da 404 deja de consultarse', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  let consultas = 0;
  let resets = 0;
  const pedir = async (m, ruta) => {
    if (!ruta.includes('since=')) return { items: [], cursor: '1', resync: false };
    consultas++;
    throw Object.assign(new Error('Board not found'), { status: 404 });
  };
  const detener = iniciarSondeo({ boardId: '10', store: crearStore(), pedir, documento: documentoFalso(), alReset: () => { resets++; } });
  await detener.listo;
  await avanzar(4000);
  assert.equal(consultas, 1);
  assert.equal(resets, 1);
  await avanzar(300000);
  assert.equal(consultas, 1);
  detener();
});

test('aplicarExtras saca los extras del tablero que ya no vienen y deja los de otros', () => {
  const s = conTablero();
  s.upsert('mirrors', { id: 'm1', boardId: '10', cardId: '999' });
  s.upsert('mirrors', { id: 'm2', boardId: '11', cardId: '998' });
  s.upsert('xCards', { id: '30', cardId: '30', coverColor: 'berry-red' });
  s.upsert('xCards', { id: '500', cardId: '500' }); // de una tarjeta que no está: no se sabe el tablero
  aplicarExtras(s, '10', { item: { boardId: '10' }, included: { xBoards: [{ id: '10', boardId: '10' }], xCards: [], mirrors: [] } });
  assert.equal(s.estado.mirrors.has('m1'), false);
  assert.equal(s.estado.mirrors.has('m2'), true);
  assert.equal(s.estado.xCards.has('30'), false);
  assert.equal(s.estado.xCards.has('500'), true);
  assert.equal(s.estado.xBoards.get('10')?.boardId, '10');
});

// ---------- arrastre a T20 ----------

test('una tarjeta que llega y se va en el mismo lote no queda en llegadas', () => {
  const s = conTablero();
  const r = aplicarCambios(s, normalizarCambios({ items: [
    { id: '1', event: 'cardUpdate', data: { item: { id: '778', boardId: '10', listId: '20', name: 'Vino', position: 5 } } },
    { id: '2', event: 'cardDelete', data: { item: { id: '778' } } },
    { id: '3', event: 'listUpdate', data: { item: { id: '779', boardId: '10', type: 'active', name: 'L', position: 9 } } },
    { id: '4', event: 'listUpdate', data: { item: { id: '779', boardId: null } } },
  ], cursor: '4' }).cambios, { boardId: '10' });
  assert.deepEqual(r.llegadas, []);
  assert.equal(s.estado.cards.has('778'), false);
});

test('sondeo: la respuesta de GET /api/cards/:id de otro tablero o de una tarjeta que ya se fue se descarta', async (t) => {
  mock.timers.enable({ apis: ['setTimeout'] });
  t.after(() => mock.timers.reset());
  const s = conTablero();
  const pedir = pedirFalso();
  const esperas = {};
  const conTarjeta = async (m, ruta, ...resto) => {
    const id = /^\/api\/cards\/(\d+)$/.exec(ruta)?.[1];
    if (id) return new Promise((ok) => { esperas[id] = ok; });
    return pedir(m, ruta, ...resto);
  };
  const detener = iniciarSondeo({ boardId: '10', store: s, pedir: conTarjeta, documento: documentoFalso(), espejos: 0 });
  await detener.listo;
  const llega = (id) => ({ id, event: 'cardUpdate', data: { item: { id, boardId: '10', listId: '20', name: id, position: 5 } } });
  pedir.respuesta = { items: [llega('778'), llega('779')], cursor: '2', resync: false };
  await avanzar(4000);
  assert.ok(esperas['778'] && esperas['779']);
  // 778 se va antes de que vuelva su GET; 779 ya se movió a otro tablero cuando el servidor contestó.
  pedir.respuesta = { items: [{ id: '3', event: 'cardDelete', data: { item: { id: '778' } } }], cursor: '3', resync: false };
  await avanzar(4000);
  esperas['778']({ item: { id: '778', boardId: '10', listId: '20', name: 'revive' }, included: { cardLabels: [{ id: '881', cardId: '778', labelId: '40' }] } });
  esperas['779']({ item: { id: '779', boardId: '11', listId: '99', name: 'otro' }, included: { cardLabels: [{ id: '882', cardId: '779', labelId: '40' }] } });
  await vaciar();
  assert.equal(s.estado.cards.has('778'), false, 'no revive');
  assert.equal(s.estado.cardLabels.has('881'), false);
  assert.equal(s.estado.cards.get('779')?.boardId, '10', 'no se pisa con la de otro tablero');
  assert.equal(s.estado.cardLabels.has('882'), false);
  detener();
});

test('aplicarExtras no purga ni pisa lo que cambió en el store mientras se hacía el pedido', () => {
  const s = conTablero();
  s.upsert('xCards', { id: '30', cardId: '30', coverColor: 'berry-red' });
  s.upsert('xCards', { id: '31', cardId: '31', coverColor: 'sky' });
  const antes = fotoExtras(s);
  // Durante el pedido: se crea el xCard de 34 y se edita el de 31 (el GET ya no los ve así).
  s.upsert('xCards', { id: '34', cardId: '34', coverColor: 'lime' });
  s.upsert('xCards', { id: '31', cardId: '31', coverColor: 'pink' });
  aplicarExtras(s, '10', { item: { boardId: '10' }, included: { xCards: [{ id: '31', cardId: '31', coverColor: 'sky' }] } }, antes);
  assert.equal(s.estado.xCards.has('30'), false, 'lo que no cambió y no vino se purga');
  assert.equal(s.estado.xCards.get('34')?.coverColor, 'lime', 'lo nuevo no se purga');
  assert.equal(s.estado.xCards.get('31')?.coverColor, 'pink', 'lo editado no se pisa con lo viejo');
});

test('aplicarExtras: el tablero de un extra se compara como texto en todas las ramas', () => {
  const s = crearStore();
  s.upsert('cards', { id: '50', boardId: 10, listId: '60' });
  s.upsert('lists', { id: '60', boardId: 10 });
  s.upsert('taskLists', { id: '70', cardId: '50' });
  s.upsert('tasks', { id: '71', taskListId: '70' });
  s.upsert('customFieldGroups', { id: '80', cardId: '50' });
  s.upsert('customFields', { id: '81', customFieldGroupId: '80' });
  s.upsert('xCards', { id: 'a', cardId: '50' });
  s.upsert('xLists', { id: 'b', listId: '60' });
  s.upsert('xTasks', { id: 'c', taskId: '71' });
  s.upsert('xFields', { id: 'd', customFieldId: '81' });
  aplicarExtras(s, '10', { included: { xCards: [], xLists: [], xTasks: [], xFields: [] } });
  for (const [tipo, id] of [['xCards', 'a'], ['xLists', 'b'], ['xTasks', 'c'], ['xFields', 'd']]) {
    assert.equal(s.estado[tipo].has(id), false, `${tipo} purgado`);
  }
});

test('carpetas del lateral: xFolder* y xProjectFolder* (indexada por projectId) se aplican al store', () => {
  assert.deepEqual(tipoDeEvento('xFolderUpdate'), { tipo: 'xFolders', accion: 'reemplazar' });
  assert.deepEqual(tipoDeEvento('xProjectFolderDelete'), { tipo: 'xProjectFolders', accion: 'borrar' });
  const store = crearStore();
  const { cambios } = normalizarCambios({ cursor: '3', items: [
    { id: '1', event: 'xFolderUpdate', data: { item: { id: '7', name: 'Tareas ITHOS', position: 1 } } },
    { id: '2', event: 'xProjectFolderUpdate', data: { item: { id: '10', projectId: '10', folderId: '7' } } },
    { id: '3', event: 'xProjectFolderUpdate', data: { item: { id: '11', projectId: '11', folderId: '7' } } },
  ] });
  aplicarCambios(store, cambios);
  assert.equal(store.estado.xFolders.get('7').name, 'Tareas ITHOS');
  assert.deepEqual([...store.estado.xProjectFolders.keys()], ['10', '11']);
  aplicarCambios(store, normalizarCambios({ cursor: '5', items: [
    { id: '4', event: 'xProjectFolderDelete', data: { item: { id: '11' } } },
    { id: '5', event: 'xFolderDelete', data: { item: { id: '7' } } },
  ] }).cambios);
  assert.equal(store.estado.xFolders.size, 0);
  assert.deepEqual([...store.estado.xProjectFolders.keys()], ['10']); // huérfana: agruparLateral la deja suelta
});

test('xProjectFolderUpdate con included.xFolders: la carpeta que no tenía llega con la ubicación', () => {
  const store = crearStore();
  aplicarCambios(store, normalizarCambios({ cursor: '1', items: [{ id: '1', event: 'xProjectFolderUpdate', data: {
    item: { id: '10', projectId: '10', folderId: '7' }, included: { xFolders: [{ id: '7', name: 'Tareas ITHOS', position: 1 }] },
  } }] }).cambios);
  assert.deepEqual(store.estado.xFolders.get('7'), { id: '7', name: 'Tareas ITHOS', position: 1 });
  assert.equal(store.estado.xProjectFolders.get('10').folderId, '7');
});
