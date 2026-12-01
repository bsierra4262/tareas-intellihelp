// Vistas Calendario y Tabla (Task 21): lo puro de pantallas/vistas/*.js. Fechas en la zona de bin/test-js.sh (UTC-3).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { diasDelMes, diasDeSemana, tarjetasPorDia, nuevoVencimiento, sumarDias } from '../../app/web/assets/js/pantallas/vistas/calendario.js';
import { filasTabla } from '../../app/web/assets/js/pantallas/vistas/tabla.js';
import { claveDia, vistaDeQuery, VISTAS_TABLERO } from '../../app/web/assets/js/pantallas/vistas/comun.js';

const local = (a, m, d, hh = 0, mm = 0) => new Date(a, m, d, hh, mm).toISOString();

function estadoBase() {
  const store = crearStore();
  store.lote(() => {
    store.upsert('projects', { id: 'p', name: 'Espacio' });
    store.upsert('boards', { id: 'b', projectId: 'p', name: 'Tablero', position: 1 });
    store.upsert('boards', { id: 'b2', projectId: 'p', name: 'Otro', position: 2 });
    store.upsert('lists', { id: 'l1', boardId: 'b', type: 'active', position: 1, name: 'Entrada' });
    store.upsert('lists', { id: 'l2', boardId: 'b', type: 'closed', position: 2, name: 'Hecho' });
    store.upsert('lists', { id: 'arch', boardId: 'b', type: 'archive', position: null, name: null });
    store.upsert('lists', { id: 'l3', boardId: 'b', type: 'active', position: 3, name: 'Vieja' });
    store.upsert('xLists', { id: 'l3', listId: 'l3', archivedAt: '2026-11-01T00:00:00.000Z' });
    store.upsert('lists', { id: 'm1', boardId: 'b2', type: 'active', position: 1, name: 'Cola' });
    // Inicio 1/12 09:00 y vencimiento 3/12 18:00 (hora local).
    store.upsert('cards', { id: 'c1', boardId: 'b', listId: 'l1', name: 'Barra', position: 1, dueDate: local(2026, 11, 3, 18) });
    store.upsert('xCards', { id: 'c1', cardId: 'c1', startDate: local(2026, 11, 1, 9) });
    store.upsert('cards', { id: 'c2', boardId: 'b', listId: 'l1', name: 'Sin fecha', position: 2, dueDate: null });
    store.upsert('cards', { id: 'c3', boardId: 'b', listId: 'l2', name: 'Antes', position: 1, dueDate: local(2026, 11, 2, 10), isDueCompleted: true });
    store.upsert('cards', { id: 'c4', boardId: 'b', listId: 'arch', name: 'Archivada', position: 1, dueDate: local(2026, 11, 2, 10) });
    store.upsert('cards', { id: 'c5', boardId: 'b', listId: 'l3', name: 'En lista archivada', position: 1, dueDate: local(2026, 11, 2, 10) });
    store.upsert('cards', { id: 'c6', boardId: 'b2', listId: 'm1', name: 'Del otro', position: 1, dueDate: local(2026, 11, 1, 8) });
    store.upsert('labels', { id: 'L1', boardId: 'b', name: 'Urgente', color: 'berry-red', position: 1 });
    store.upsert('cardLabels', { id: 'cl1', cardId: 'c1', labelId: 'L1' });
    store.upsert('users', { id: 'u1', name: 'Ana' });
    store.upsert('cardMemberships', { id: 'cm1', cardId: 'c3', userId: 'u1' });
    store.upsert('taskLists', { id: 'tl1', cardId: 'c1', showOnFrontOfCard: false });
    store.upsert('tasks', { id: 't1', taskListId: 'tl1', isCompleted: true });
    store.upsert('tasks', { id: 't2', taskListId: 'tl1', isCompleted: false });
  });
  return store.estado;
}

test('diasDelMes: 42 días desde el lunes (es) o el domingo (en) de la semana del día 1', () => {
  const dias = diasDelMes(2026, 11, 1);
  assert.equal(dias.length, 42);
  assert.equal(dias[0].getDay(), 1);
  assert.equal(claveDia(dias[0]), '2026-11-30');
  assert.equal(claveDia(dias[41]), '2027-01-10');
  const domingo = diasDelMes(2026, 11, 0);
  assert.equal(domingo[0].getDay(), 0);
  assert.equal(claveDia(domingo[0]), '2026-11-29');
  // Un mes que empieza el mismo día de la semana arranca en el 1 (febrero 2027 empieza lunes).
  assert.equal(claveDia(diasDelMes(2027, 1, 1)[0]), '2027-02-01');
  // Días seguidos, sin saltos ni repetidos (también al cambiar la hora, si la zona la cambiara).
  for (let i = 1; i < dias.length; i++) assert.equal(claveDia(sumarDias(dias[i - 1], 1)), claveDia(dias[i]));
});

test('diasDeSemana: los 7 días de la semana de una fecha', () => {
  const s = diasDeSemana(new Date(2026, 11, 3), 1).map(claveDia);
  assert.deepEqual(s, ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06']);
  assert.equal(claveDia(diasDeSemana(new Date(2026, 11, 6), 0)[0]), '2026-12-06');
});

test('tarjetasPorDia: por vencimiento; con inicio ocupa los días del medio, marcando inicio y fin', () => {
  const estado = estadoBase();
  const m = tarjetasPorDia(estado, 'b', new Date(2026, 10, 30), new Date(2026, 11, 6), null);
  const dias = (id) => [...m].filter(([, xs]) => xs.some((x) => x.card.id === id)).map(([k]) => k);
  assert.deepEqual(dias('c1'), ['2026-12-01', '2026-12-02', '2026-12-03']);
  const tramo = (k) => m.get(k).find((x) => x.card.id === 'c1');
  assert.deepEqual([tramo('2026-12-01').inicio, tramo('2026-12-01').fin], [true, false]);
  assert.deepEqual([tramo('2026-12-02').inicio, tramo('2026-12-02').fin], [false, false]);
  assert.deepEqual([tramo('2026-12-03').inicio, tramo('2026-12-03').fin], [false, true]);
  assert.deepEqual(dias('c3'), ['2026-12-02']);
  // Ni sin fecha, ni archivadas (lista de sistema o lista archivada), ni de otro tablero.
  for (const id of ['c2', 'c4', 'c5', 'c6']) assert.deepEqual(dias(id), [], id);
  // Las de varios días van primero.
  assert.equal(m.get('2026-12-02')[0].card.id, 'c1');
});

test('tarjetasPorDia: recorta al rango y respeta el filtro', () => {
  const estado = estadoBase();
  const m = tarjetasPorDia(estado, 'b', new Date(2026, 11, 2), new Date(2026, 11, 2), null);
  assert.deepEqual([...m.keys()], ['2026-12-02']);
  const c1 = m.get('2026-12-02').find((x) => x.card.id === 'c1');
  assert.deepEqual([c1.inicio, c1.fin], [false, false]); // sigue antes y después del rango
  const filtrado = tarjetasPorDia(estado, 'b', new Date(2026, 10, 30), new Date(2026, 11, 6), (c) => c.id !== 'c1');
  assert.ok(![...filtrado.values()].flat().some((x) => x.card.id === 'c1'));
  assert.ok(filtrado.get('2026-12-02').some((x) => x.card.id === 'c3'));
  // Inicio después del vencimiento (dato raro): sólo el día del vencimiento.
  const store = crearStore();
  store.lote(() => {
    store.upsert('lists', { id: 'l', boardId: 'z', type: 'active', position: 1 });
    store.upsert('cards', { id: 'r', boardId: 'z', listId: 'l', dueDate: local(2026, 11, 2, 10) });
    store.upsert('xCards', { id: 'r', cardId: 'r', startDate: local(2026, 11, 5, 10) });
  });
  assert.deepEqual([...tarjetasPorDia(store.estado, 'z', new Date(2026, 10, 30), new Date(2026, 11, 6), null).keys()], ['2026-12-02']);
});

test('nuevoVencimiento: otro día con la misma hora; sin vencimiento, a las 12:00', () => {
  assert.equal(nuevoVencimiento(local(2026, 11, 3, 18, 30), '2026-12-10'), local(2026, 11, 10, 18, 30));
  assert.equal(nuevoVencimiento(null, '2026-12-10'), local(2026, 11, 10, 12, 0));
  assert.equal(nuevoVencimiento(local(2026, 11, 3, 18, 30), 'cualquiera'), null);
});

test('filasTabla: columnas de cada tarjeta y orden por vencimiento con las sin fecha al final', () => {
  const estado = estadoBase();
  const filas = filasTabla(estado, ['b'], null, { campo: 'vencimiento', dir: 'asc' });
  assert.deepEqual(filas.map((f) => f.card.id), ['c3', 'c1', 'c2']);
  const desc = filasTabla(estado, ['b'], null, { campo: 'vencimiento', dir: 'desc' });
  assert.deepEqual(desc.map((f) => f.card.id), ['c1', 'c3', 'c2']);
  const c1 = filas.find((f) => f.card.id === 'c1');
  assert.equal(c1.lista.name, 'Entrada');
  assert.equal(c1.tablero.name, 'Tablero');
  assert.deepEqual(c1.etiquetas.map((l) => l.id), ['L1']);
  assert.deepEqual(c1.miembros, []);
  assert.equal(c1.inicio, local(2026, 11, 1, 9));
  assert.equal(c1.vencimiento, local(2026, 11, 3, 18));
  assert.equal(c1.hecho, false);
  assert.deepEqual(c1.checklist, { hechas: 1, total: 2 });
  const c3 = filas.find((f) => f.card.id === 'c3');
  assert.equal(c3.hecho, true);
  assert.deepEqual(c3.miembros.map((u) => u.name), ['Ana']);
});

test('filasTabla: varios tableros, filtro, orden natural y por texto', () => {
  const estado = estadoBase();
  // Sin orden: tablero, lista y posición (como se ven en el tablero).
  assert.deepEqual(filasTabla(estado, ['b2', 'b'], null, null).map((f) => f.card.id), ['c1', 'c2', 'c3', 'c6']);
  assert.deepEqual(filasTabla(estado, ['b'], (c) => c.id !== 'c2', null).map((f) => f.card.id), ['c1', 'c3']);
  assert.deepEqual(filasTabla(estado, ['b'], null, { campo: 'tarjeta', dir: 'asc' }).map((f) => f.card.name), ['Antes', 'Barra', 'Sin fecha']);
  assert.deepEqual(filasTabla(estado, ['b'], null, { campo: 'tarjeta', dir: 'desc' }).map((f) => f.card.name), ['Sin fecha', 'Barra', 'Antes']);
  // Inicio: las sin inicio al final también en descendente.
  assert.deepEqual(filasTabla(estado, ['b'], null, { campo: 'inicio', dir: 'desc' }).map((f) => f.card.id)[0], 'c1');
  assert.deepEqual(filasTabla(estado, ['b'], null, { campo: 'checklist', dir: 'desc' }).map((f) => f.card.id)[0], 'c1');
});

test('vistaDeQuery: la de la URL si existe; si no, la recordada; si no, tablero', () => {
  assert.deepEqual(VISTAS_TABLERO.map((v) => v.id), ['kanban', 'calendario', 'tabla', 'panel', 'cronograma']);
  assert.equal(vistaDeQuery({ vista: 'tabla' }, 'calendario'), 'tabla');
  assert.equal(vistaDeQuery({}, 'calendario'), 'calendario');
  assert.equal(vistaDeQuery({ vista: 'cualquiera' }, null), 'kanban');
  // Panel y cronograma (Task 22) ya existen.
  assert.equal(vistaDeQuery({ vista: 'panel' }, null), 'panel');
  assert.equal(vistaDeQuery({}, 'cronograma'), 'cronograma');
  assert.ok(VISTAS_TABLERO.every((v) => v.lista));
});

test('urlConVista: cambia la vista y deja los filtros', async () => {
  const { urlConVista } = await import('../../app/web/assets/js/pantallas/tablero/tablero.js');
  assert.equal(urlConVista('100', { miembros: 'yo,12', vista: 'tabla' }, 'calendario'), '/boards/100?miembros=yo,12&vista=calendario');
  assert.equal(urlConVista('100', { vista: 'tabla', texto: 'a b' }, 'kanban'), '/boards/100?texto=a+b');
  assert.equal(urlConVista('100', {}, 'kanban'), '/boards/100');
});

test('zona horaria: un vencimiento a las 23:30 locales (02:30 UTC del día siguiente) va en su día local', async () => {
  const { tarjetasPorDia: porDia } = await import('../../app/web/assets/js/pantallas/vistas/calendario.js');
  const store = crearStore();
  const tarde = local(2026, 11, 3, 23, 30);
  assert.equal(tarde, '2026-12-04T02:30:00.000Z'); // UTC-3 (bin/test-js.sh)
  store.lote(() => {
    store.upsert('lists', { id: 'l', boardId: 'z', type: 'active', position: 1 });
    store.upsert('cards', { id: 'n', boardId: 'z', listId: 'l', dueDate: tarde });
  });
  assert.deepEqual([...porDia(store.estado, 'z', new Date(2026, 11, 1), new Date(2026, 11, 7), null).keys()], ['2026-12-03']);
  // Moverla conserva las 23:30 locales en el día nuevo.
  assert.equal(nuevoVencimiento(tarde, '2026-12-10'), local(2026, 11, 10, 23, 30));
  assert.equal(nuevoVencimiento(tarde, '2026-12-10'), '2026-12-11T02:30:00.000Z');
});

test('vencimientoMovido: corre los días del tramo, conserva la hora y corre el inicio sólo si hace falta', async () => {
  const { vencimientoMovido } = await import('../../app/web/assets/js/pantallas/vistas/calendario.js');
  const vence = local(2026, 11, 3, 23, 30);
  const inicio = local(2026, 11, 1, 9);
  // El día del vencimiento al 10: misma hora; el inicio queda antes, no se toca.
  assert.deepEqual(vencimientoMovido({ dueDate: vence, startDate: inicio }, '2026-12-03', '2026-12-10'), { dueDate: local(2026, 11, 10, 23, 30) });
  // Agarrada del medio (2/12) y soltada el 4/12: dos días más.
  assert.deepEqual(vencimientoMovido({ dueDate: vence, startDate: inicio }, '2026-12-02', '2026-12-04'), { dueDate: local(2026, 11, 5, 23, 30) });
  // Hacia atrás, antes del inicio: el inicio se corre lo mismo (3 días antes).
  assert.deepEqual(vencimientoMovido({ dueDate: vence, startDate: inicio }, '2026-12-03', '2026-11-28'),
    { dueDate: local(2026, 10, 28, 23, 30), startDate: local(2026, 10, 26, 9) });
  // Sin vencimiento: a las 12:00; un inicio posterior se saca.
  assert.deepEqual(vencimientoMovido({ dueDate: null, startDate: null }, '', '2026-12-10'), { dueDate: local(2026, 11, 10, 12) });
  assert.deepEqual(vencimientoMovido({ dueDate: null, startDate: local(2026, 11, 20, 9) }, '', '2026-12-10'),
    { dueDate: local(2026, 11, 10, 12), startDate: null });
  assert.equal(vencimientoMovido({ dueDate: vence }, '2026-12-03', 'nada'), null);
});

test('contarSinFecha cuenta lo mismo que tarjetasSinFecha', async () => {
  const { contarSinFecha, tarjetasSinFecha } = await import('../../app/web/assets/js/pantallas/vistas/calendario.js');
  const estado = estadoBase();
  assert.deepEqual(tarjetasSinFecha(estado, 'b', null).map((c) => c.id), ['c2']);
  assert.equal(contarSinFecha(estado, 'b', null), 1);
  assert.equal(contarSinFecha(estado, 'b', (c) => c.id !== 'c2'), 0);
});

test('escrituraTarjeta: si el PATCH falla, el store vuelve atrás, avisa y tira el error', async () => {
  const { escrituraTarjeta } = await import('../../app/web/assets/js/pantallas/tarjeta/contexto.js');
  const store = crearStore();
  const antes = { id: 'c', boardId: 'b', listId: 'l', name: 'A', dueDate: '2026-12-01T15:00:00.000Z' };
  store.upsert('cards', antes);
  const errores = [];
  let rechazar;
  const pedidos = [];
  const pedir = (metodo, ruta, cuerpo) => { pedidos.push([metodo, ruta, cuerpo]); return new Promise((_, no) => { rechazar = no; }); };
  const escribir = escrituraTarjeta({ store, cardId: 'c', error: (e) => errores.push(e), pedir });
  const viejoConsole = console.error;
  console.error = () => {};
  try {
    const promesa = escribir.actualizar({ dueDate: '2026-12-09T15:00:00.000Z' });
    assert.equal(store.estado.cards.get('c').dueDate, '2026-12-09T15:00:00.000Z'); // optimista: ya se ve
    assert.deepEqual(pedidos[0], ['PATCH', '/api/cards/c', { dueDate: '2026-12-09T15:00:00.000Z' }]);
    const falla = Object.assign(new Error('no'), { status: 403 });
    rechazar(falla);
    await assert.rejects(promesa, (e) => e === falla);
    assert.equal(store.estado.cards.get('c').dueDate, antes.dueDate);
    assert.equal(store.esPendiente('cards', 'c'), false);
    assert.deepEqual(errores, [falla]);
    // actualizarX: sin fila previa crea la de valores por defecto y, si falla, vuelve a ella.
    const px = escribir.actualizarX({ startDate: '2026-12-01T12:00:00.000Z' });
    assert.equal(store.estado.xCards.get('c').startDate, '2026-12-01T12:00:00.000Z');
    rechazar(falla);
    await assert.rejects(px);
    assert.equal(store.estado.xCards.get('c').startDate, null);
  } finally {
    console.error = viejoConsole;
  }
});

// ---------------------------------------------------------------------------------------------------------------
// I1 (revisión final de la fase 2): la Tabla del espacio no puede pasar el tope de Hostinger (20 conexiones MySQL
// nuevas por segundo; cada request abre una). Cada tablero son 2 GET: con 2 cargas a la vez y arranques separados
// por ESPACIADO_MS, una pestaña queda muy por debajo de 10 requests por segundo.

/** Reloj virtual: `esperar` y las cargas falsas se resuelven en orden de tiempo, sin timers reales. */
function relojVirtual() {
  let ahora = 0;
  const pendientes = [];
  const despues = (ms, fn) => pendientes.push({ t: ahora + ms, fn });
  return {
    ahora: () => ahora,
    esperar: (ms) => new Promise((listo) => despues(ms, listo)),
    despues,
    async correr(promesa) {
      let fin = false;
      promesa.finally(() => { fin = true; });
      while (!fin) {
        await new Promise((r) => setImmediate(r));
        if (fin) break;
        pendientes.sort((a, b) => a.t - b.t);
        const p = pendientes.shift();
        if (!p) continue;
        ahora = Math.max(ahora, p.t);
        p.fn();
      }
      return promesa;
    },
  };
}

function cargasFalsas(reloj, duracion, fallan = new Set()) {
  const r = { arranques: [], enVuelo: 0, maximo: 0 };
  r.cargar = (id) => new Promise((listo, falla) => {
    r.arranques.push({ id, t: reloj.ahora() });
    r.enVuelo++;
    r.maximo = Math.max(r.maximo, r.enVuelo);
    reloj.despues(typeof duracion === 'function' ? duracion(id) : duracion, () => {
      r.enVuelo--;
      if (fallan.has(id)) falla(new Error('500')); else listo();
    });
  });
  return r;
}

const tablerosDe = (n) => Array.from({ length: n }, (_, i) => `b${i + 1}`);

test('reservarTurno: el primero sale ya; los siguientes, ESPACIADO_MS después del anterior', async () => {
  const { reservarTurno, ESPACIADO_MS } = await import('../../app/web/assets/js/pantallas/vistas/tabla.js');
  assert.deepEqual(reservarTurno(-Infinity, 1000), { espera: 0, proximo: 1000 + ESPACIADO_MS });
  assert.deepEqual(reservarTurno(1300, 1000, 300), { espera: 300, proximo: 1600 });
  assert.deepEqual(reservarTurno(1300, 5000, 300), { espera: 0, proximo: 5300 }, 'si ya pasó el turno, sale ya');
});

test('cargarTableros: a lo sumo 2 a la vez, arranques separados y menos de 10 requests por segundo (12+ tableros)', async () => {
  const { cargarTableros, CONCURRENCIA, ESPACIADO_MS } = await import('../../app/web/assets/js/pantallas/vistas/tabla.js');
  assert.ok(CONCURRENCIA <= 2);
  for (const duracion of [20, 250, 2000, (id) => (Number(id.slice(1)) % 3) * 400 + 30]) {
    const reloj = relojVirtual();
    const c = cargasFalsas(reloj, duracion);
    let avances = 0;
    const fallidos = await reloj.correr(cargarTableros(null, tablerosDe(15), { cargar: c.cargar, esperar: reloj.esperar, reloj: reloj.ahora, alAvanzar: () => avances++ }));
    assert.deepEqual(fallidos, []);
    assert.equal(avances, 15);
    assert.deepEqual(c.arranques.map((a) => a.id).sort(), tablerosDe(15).sort(), 'carga todos, una vez cada uno');
    assert.ok(c.maximo <= 2, `nunca más de 2 en vuelo (hubo ${c.maximo})`);
    const t = c.arranques.map((a) => a.t);
    for (let i = 1; i < t.length; i++) assert.ok(t[i] - t[i - 1] >= ESPACIADO_MS, `arranques separados: ${t[i - 1]} → ${t[i]}`);
    // En cualquier ventana de 1 s: tableros que arrancan × 2 GET.
    for (const inicio of t) {
      const requests = 2 * t.filter((x) => x >= inicio && x < inicio + 1000).length;
      assert.ok(requests <= 8, `${requests} requests en el segundo desde ${inicio}`);
    }
  }
});

test('cargarTableros: devuelve los que fallaron y sigue con el resto; con la señal abortada no arranca más', async () => {
  const { cargarTableros } = await import('../../app/web/assets/js/pantallas/vistas/tabla.js');
  const viejo = console.error;
  console.error = () => {};
  try {
    const reloj = relojVirtual();
    const c = cargasFalsas(reloj, 100, new Set(['b2', 'b5']));
    const fallidos = await reloj.correr(cargarTableros(null, tablerosDe(6), { cargar: c.cargar, esperar: reloj.esperar, reloj: reloj.ahora }));
    assert.deepEqual(fallidos.sort(), ['b2', 'b5']);
    assert.equal(c.arranques.length, 6);

    const control = new AbortController();
    const reloj2 = relojVirtual();
    const c2 = cargasFalsas(reloj2, 100);
    const cargar = (id) => { if (c2.arranques.length === 2) control.abort(); return c2.cargar(id); };
    await reloj2.correr(cargarTableros(null, tablerosDe(12), { senal: control.signal, cargar, esperar: reloj2.esperar, reloj: reloj2.ahora }));
    assert.ok(c2.arranques.length <= 3, `abortada, no sigue arrancando (${c2.arranques.length})`);
  } finally {
    console.error = viejo;
  }
});

test('debeRefrescarTabla: sólo con la pestaña visible y cada 5 min; al entrar o con Actualizar, siempre', async () => {
  const { debeRefrescarTabla, REFRESCO_TABLA_MS } = await import('../../app/web/assets/js/pantallas/vistas/tabla.js');
  assert.equal(REFRESCO_TABLA_MS, 5 * 60 * 1000);
  const ahora = 10_000_000;
  const base = { visible: true, enCurso: false, ultimoInicio: ahora - 60_000, ahora };
  // Al montar la tabla y con el botón (Actualizar / Reintentar): siempre, aunque haya pasado poco.
  assert.equal(debeRefrescarTabla({ ...base, motivo: 'inicial', ultimoInicio: null }), true);
  assert.equal(debeRefrescarTabla({ ...base, motivo: 'manual' }), true);
  // Reloj, vuelta a la pestaña y resync: no si hubo una ronda hace menos de 5 min.
  for (const motivo of ['reloj', 'volver', 'resync']) {
    assert.equal(debeRefrescarTabla({ ...base, motivo }), false, `${motivo}: ronda hace 1 min`);
    assert.equal(debeRefrescarTabla({ ...base, motivo, ultimoInicio: ahora - REFRESCO_TABLA_MS + 1 }), false, `${motivo}: casi 5 min`);
    assert.equal(debeRefrescarTabla({ ...base, motivo, ultimoInicio: ahora - REFRESCO_TABLA_MS }), true, `${motivo}: 5 min`);
    assert.equal(debeRefrescarTabla({ ...base, motivo, ultimoInicio: ahora - REFRESCO_TABLA_MS, visible: false }), false, `${motivo}: en segundo plano nunca`);
  }
  // Con una ronda en curso, nada (tampoco el botón).
  for (const motivo of ['inicial', 'manual', 'reloj', 'volver', 'resync']) {
    assert.equal(debeRefrescarTabla({ ...base, motivo, ultimoInicio: null, enCurso: true }), false, `${motivo} en curso`);
  }
});
