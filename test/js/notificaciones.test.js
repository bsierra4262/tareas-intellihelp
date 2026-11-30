import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { configurarApi } from '../../app/web/assets/js/nucleo/api.js';
import { iniciarIdioma, t } from '../../app/web/assets/js/nucleo/i18n.js';
import { textoNotificacion, noLeidas, contadorCampana, resumenAjustes, cargarNotificaciones, marcarLeida, marcarTodasLeidas }
  from '../../app/web/assets/js/pantallas/notificaciones.js';

iniciarIdioma('es-AR');

const estado = {
  users: new Map([['7', { id: '7', name: 'Brian Sierra' }]]),
  cards: new Map(),
  notifications: new Map(),
};
const base = { id: '1', userId: '1', creatorUserId: '7', boardId: '3', cardId: '9', isRead: false, createdAt: '2026-11-30T12:00:00.000Z' };

test('mentionInComment: "te mencionó" y el comentario sin la marca @[..](..)', () => {
  const r = textoNotificacion({ ...base, type: 'mentionInComment', data: { card: { name: 'Pagar' }, text: 'hola @[Ana](1)' } }, estado, t);
  assert.ok(r.texto.includes('te mencionó'), r.texto);
  assert.ok(r.texto.includes('Brian Sierra') && r.texto.includes('Pagar'), r.texto);
  assert.ok(r.texto.includes('hola @Ana'), r.texto);
  assert.ok(!r.texto.includes('@[') && !r.texto.includes('](1)'), r.texto);
  assert.equal(r.enlace, '/cards/9');
});

test('commentCard recorta el comentario largo y quita el Markdown de menciones', () => {
  const largo = 'x'.repeat(400);
  const r = textoNotificacion({ ...base, type: 'commentCard', data: { card: { name: 'Pagar' }, text: largo } }, estado, t);
  assert.ok(r.texto.includes('comentó'));
  assert.ok(r.texto.length < 260, String(r.texto.length));
  assert.ok(r.texto.endsWith('…'));
});

test('moveCard: de qué lista a cuál; las listas sin nombre usan el de su tipo', () => {
  const n = { ...base, type: 'moveCard', data: { card: { name: 'Pagar' }, fromList: { id: '1', type: 'active', name: 'Por hacer' }, toList: { id: '2', type: 'archive', name: null } } };
  const r = textoNotificacion(n, estado, t);
  assert.ok(r.texto.includes('Por hacer') && r.texto.includes('Archivo'), r.texto);
  assert.equal(r.enlace, '/cards/9');
});

test('addMemberToCard: "te agregó"', () => {
  const r = textoNotificacion({ ...base, type: 'addMemberToCard', data: { card: { name: 'Pagar' }, user: { id: '1', name: 'Yo' } } }, estado, t);
  assert.ok(r.texto.includes('te agregó') && r.texto.includes('Pagar'), r.texto);
});

test('tipo desconocido: texto genérico con enlace a la tarjeta; sin creador ni nombre de tarjeta no rompe', () => {
  const r = textoNotificacion({ ...base, type: 'algoNuevo', data: { card: { name: 'Pagar' } } }, estado, t);
  assert.ok(r.texto.includes('Pagar'));
  assert.equal(r.enlace, '/cards/9');
  const s = textoNotificacion({ ...base, creatorUserId: '404', type: 'algoNuevo', data: null }, estado, t);
  assert.ok(s.texto.length > 0 && !s.texto.includes('undefined') && !s.texto.includes('null'), s.texto);
  assert.equal(textoNotificacion({ ...base, cardId: null, type: 'moveCard', data: {} }, estado, t).enlace, null);
});

test('el nombre de la tarjeta sale de data, y si no del store', () => {
  const e = { ...estado, cards: new Map([['9', { id: '9', name: 'Del store' }]]) };
  assert.ok(textoNotificacion({ ...base, type: 'moveCard', data: {} }, e, t).texto.includes('Del store'));
});

test('noLeidas: sólo las sin leer, las más nuevas primero', () => {
  const e = { notifications: new Map([
    ['1', { id: '1', isRead: false, createdAt: '2026-11-30T10:00:00.000Z' }],
    ['2', { id: '2', isRead: true, createdAt: '2026-11-30T11:00:00.000Z' }],
    ['3', { id: '3', isRead: false, createdAt: '2026-11-30T12:00:00.000Z' }],
    ['10', { id: '10', isRead: false, createdAt: null }],
  ]) };
  assert.deepEqual(noLeidas(e).map((n) => n.id), ['10', '3', '1']);
});

test('contadorCampana: tope "9+", vacío si no hay', () => {
  assert.deepEqual([0, 1, 9, 10, 250].map(contadorCampana), ['', '1', '9', '9+', '9+']);
});

test('resumenAjustes: las preferencias del usuario y del correo para pintar los controles', () => {
  const r = resumenAjustes({ subscribeToOwnCards: true, subscribeToCardWhenCommenting: false, turnOffRecentCardHighlighting: null }, { emailNotifications: 'never' });
  assert.deepEqual(r, { subscribeToOwnCards: true, subscribeToCardWhenCommenting: false, turnOffRecentCardHighlighting: false, emailNotifications: 'never' });
  assert.equal(resumenAjustes({}, null).emailNotifications, 'instant');
});

// ---- datos: GET /api/notifications, PATCH :id, POST read-all ----
function conRed(responder) {
  const llamadas = [];
  globalThis.fetch = async (url, init) => {
    llamadas.push({ url, metodo: init.method, csrf: init.headers['X-CSRF-Token'], cuerpo: init.body });
    const r = await responder(url, init);
    return new Response(JSON.stringify(r.cuerpo ?? {}), { status: r.status ?? 200 });
  };
  configurarApi({ csrf: 'tok' });
  return llamadas;
}
const nueva = (id, isRead = false) => ({ ...base, id, isRead });

test('cargarNotificaciones: trae las no leídas con sus usuarios y pasa a leídas las que ya no vienen', async () => {
  const store = crearStore();
  store.upsert('notifications', nueva('5'));
  store.upsert('notifications', nueva('6'));
  const llamadas = conRed(() => ({ cuerpo: { items: [nueva('6'), nueva('7')], included: { users: [{ id: '7', name: 'Brian' }] } } }));
  await cargarNotificaciones({ store });
  assert.equal(llamadas[0].url, '/api/notifications');
  assert.deepEqual(noLeidas(store.estado).map((n) => n.id), ['7', '6']);
  assert.equal(store.estado.notifications.get('5').isRead, true); // se leyó en otro lado
  assert.equal(store.estado.users.get('7').name, 'Brian');
});

test('cargarNotificaciones: una que llegó por el feed mientras se pedía no se marca leída', async () => {
  const store = crearStore();
  const llamadas = conRed(async () => {
    store.upsert('notifications', nueva('9')); // notificationCreate del feed antes de la respuesta
    return { cuerpo: { items: [] } };
  });
  await cargarNotificaciones({ store });
  assert.equal(llamadas.length, 1);
  assert.equal(store.estado.notifications.get('9').isRead, false);
});

test('marcarLeida: PATCH {isRead:true} con CSRF y el cambio se ve ya', async () => {
  const store = crearStore();
  store.upsert('notifications', nueva('5'));
  const llamadas = conRed(() => ({ cuerpo: { item: nueva('5', true) } }));
  const p = marcarLeida({ store }, store.estado.notifications.get('5'));
  assert.equal(store.estado.notifications.get('5').isRead, true); // optimista
  await p;
  assert.deepEqual([llamadas[0].metodo, llamadas[0].url, llamadas[0].csrf, llamadas[0].cuerpo], ['PATCH', '/api/notifications/5', 'tok', '{"isRead":true}']);
});

test('marcarLeida: si falla vuelve a sin leer', async () => {
  const store = crearStore();
  store.upsert('notifications', nueva('5'));
  conRed(() => ({ status: 500, cuerpo: { message: 'x' } }));
  const aviso = console.error;
  console.error = () => {};
  let avisos = 0;
  try { await marcarLeida({ store }, store.estado.notifications.get('5'), () => { avisos++; }); } finally { console.error = aviso; }
  assert.deepEqual([store.estado.notifications.get('5').isRead, avisos], [false, 1]);
});

test('marcarTodasLeidas: una sola llamada POST read-all', async () => {
  const store = crearStore();
  for (const id of ['1', '2', '3']) store.upsert('notifications', nueva(id));
  const llamadas = conRed(() => ({ cuerpo: { items: [] } }));
  await marcarTodasLeidas({ store });
  assert.deepEqual(llamadas.map((l) => [l.metodo, l.url]), [['POST', '/api/notifications/read-all']]);
  assert.equal(noLeidas(store.estado).length, 0);
});
