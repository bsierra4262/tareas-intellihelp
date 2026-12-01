// Notificaciones push del navegador (pwa/push.js): permiso sólo al prender, suscripción guardada en el servidor,
// desuscripción al apagar y al salir. Navegador falso: nunca se toca un servicio de push real.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { b64uABytes, soportaPush, estadoPush, activarPush, desactivarPush, resumenPush, antesDeSalir }
  from '../../app/web/assets/js/pwa/push.js';
import es from '../../app/web/assets/js/i18n/es.js';
import en from '../../app/web/assets/js/i18n/en.js';

const CLAVE = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';

/** Navegador falso con Notification, PushManager y un SW registrado. `permiso` = el que tiene; `responde` = el del diálogo. */
function navegadorFalso({ permiso = 'default', responde = 'granted', suscripcion = null, seguro = true } = {}) {
  const hechos = [];
  let sub = suscripcion;
  const crearSub = (opciones) => ({
    endpoint: 'https://push.example.net/nuevo',
    options: { applicationServerKey: opciones.applicationServerKey.buffer },
    toJSON() { return { endpoint: this.endpoint, keys: { p256dh: 'P256', auth: 'AUTH' } }; },
    unsubscribe: async () => { hechos.push(['unsubscribe']); sub = null; return true; },
  });
  const pushManager = {
    getSubscription: async () => sub,
    subscribe: async (opciones) => { hechos.push(['subscribe', opciones.userVisibleOnly]); sub = crearSub(opciones); return sub; },
  };
  const reg = { pushManager };
  const entorno = {
    isSecureContext: seguro,
    PushManager: function PushManager() {},
    Notification: {
      permission: permiso,
      requestPermission: async () => { hechos.push(['permiso']); entorno.Notification.permission = responde; return responde; },
    },
    navigator: { serviceWorker: { ready: Promise.resolve(reg), getRegistration: async () => reg } },
    document: { body: { append: (n) => hechos.push(['append', n.hidden]) } },
  };
  return { entorno, hechos, sub: () => sub, crearSub };
}

/** pedir() falso: anota las llamadas; `GET key` devuelve `clave`. */
function pedirFalso({ clave = CLAVE, fallaPost = false } = {}) {
  const llamadas = [];
  const pedir = async (metodo, ruta, cuerpo) => {
    llamadas.push([metodo, ruta, cuerpo]);
    if (metodo === 'GET' && ruta === '/api/x/push/key') return { item: { publicKey: clave } };
    if (metodo === 'POST' && fallaPost) throw new Error('500');
    return { item: { endpoint: cuerpo?.endpoint } };
  };
  return { pedir, llamadas };
}

test('b64uABytes: base64url sin relleno a bytes', () => {
  const b = b64uABytes(CLAVE);
  assert.equal(b.length, 65);
  assert.equal(b[0], 4);
  assert.deepEqual([...b64uABytes('_-8')], [0xff, 0xef]);
});

test('soportaPush: hace falta contexto seguro, service worker, PushManager y Notification', () => {
  assert.equal(soportaPush(navegadorFalso().entorno), true);
  assert.equal(soportaPush(navegadorFalso({ seguro: false }).entorno), false);
  const { entorno } = navegadorFalso();
  delete entorno.PushManager;
  assert.equal(soportaPush(entorno), false);
  assert.equal(soportaPush({}), false);
});

test('estadoPush: no pide permiso y distingue no soportado, apagado, bloqueado, activo e inactivo', async () => {
  const n = navegadorFalso();
  assert.equal(await estadoPush({ entorno: n.entorno, clavePublica: CLAVE }), 'inactivo');
  assert.deepEqual(n.hechos, [], 'no pidió permiso');
  assert.equal(await estadoPush({ entorno: navegadorFalso({ seguro: false }).entorno, clavePublica: CLAVE }), 'no-soportado');
  assert.equal(await estadoPush({ entorno: n.entorno, clavePublica: null }), 'apagado');
  assert.equal(await estadoPush({ entorno: navegadorFalso({ permiso: 'denied' }).entorno, clavePublica: CLAVE }), 'bloqueado');
  const conSub = navegadorFalso({ permiso: 'granted' });
  await activarPush({ entorno: conSub.entorno, pedir: pedirFalso().pedir });
  assert.equal(await estadoPush({ entorno: conSub.entorno, clavePublica: CLAVE }), 'activo');
});

test('activarPush: pide permiso, se suscribe con la clave del servidor y guarda {endpoint, keys}', async () => {
  const n = navegadorFalso();
  const p = pedirFalso();
  assert.equal(await activarPush({ entorno: n.entorno, pedir: p.pedir }), 'activo');
  assert.deepEqual(n.hechos, [['permiso'], ['subscribe', true]]);
  assert.deepEqual(p.llamadas, [
    ['GET', '/api/x/push/key', undefined],
    ['POST', '/api/x/push/subscriptions', { endpoint: 'https://push.example.net/nuevo', keys: { p256dh: 'P256', auth: 'AUTH' } }],
  ]);
  assert.deepEqual([...new Uint8Array(n.sub().options.applicationServerKey)], [...b64uABytes(CLAVE)]);
});

test('activarPush: permiso negado o diálogo cerrado no suscribe ni llama al servidor', async () => {
  for (const [responde, esperado] of [['denied', 'bloqueado'], ['default', 'inactivo']]) {
    const n = navegadorFalso({ responde });
    const p = pedirFalso();
    assert.equal(await activarPush({ entorno: n.entorno, pedir: p.pedir }), esperado);
    assert.deepEqual(n.hechos, [['permiso']]);
    assert.deepEqual(p.llamadas, []);
  }
});

test('activarPush: servidor sin claves → apagado, sin suscribir', async () => {
  const n = navegadorFalso();
  assert.equal(await activarPush({ entorno: n.entorno, pedir: pedirFalso({ clave: null }).pedir }), 'apagado');
  assert.equal(n.sub(), null);
});

test('activarPush: si el servidor no la guarda, se desuscribe y el error sube', async () => {
  const n = navegadorFalso();
  await assert.rejects(activarPush({ entorno: n.entorno, pedir: pedirFalso({ fallaPost: true }).pedir }));
  assert.equal(n.sub(), null);
  assert.deepEqual(n.hechos.at(-1), ['unsubscribe']);
});

test('activarPush: una suscripción vieja con otra clave se rehace; con la misma se reusa', async () => {
  const n = navegadorFalso({ permiso: 'granted' });
  const vieja = n.crearSub({ applicationServerKey: new Uint8Array(65) });
  const m = navegadorFalso({ permiso: 'granted', suscripcion: vieja });
  await activarPush({ entorno: m.entorno, pedir: pedirFalso().pedir });
  assert.deepEqual(n.hechos, [['unsubscribe']], 'la vieja se dio de baja');
  assert.deepEqual(m.hechos, [['permiso'], ['subscribe', true]], 'y se suscribió con la clave nueva');
  const misma = navegadorFalso({ permiso: 'granted' });
  await activarPush({ entorno: misma.entorno, pedir: pedirFalso().pedir });
  misma.hechos.length = 0;
  await activarPush({ entorno: misma.entorno, pedir: pedirFalso().pedir });
  assert.deepEqual(misma.hechos, [['permiso']], 'con la misma clave no se rehace');
});

test('desactivarPush: borra del servidor y se desuscribe; sin suscripción no hace nada', async () => {
  const n = navegadorFalso({ permiso: 'granted' });
  await activarPush({ entorno: n.entorno, pedir: pedirFalso().pedir });
  const p = pedirFalso();
  assert.equal(await desactivarPush({ entorno: n.entorno, pedir: p.pedir }), true);
  assert.deepEqual(p.llamadas, [['DELETE', '/api/x/push/subscriptions', { endpoint: 'https://push.example.net/nuevo' }]]);
  assert.equal(n.sub(), null);
  assert.equal(await desactivarPush({ entorno: n.entorno, pedir: p.pedir }), false);
  assert.equal(p.llamadas.length, 1);
});

test('desactivarPush: si el servidor falla, igual se desuscribe del navegador', async () => {
  const n = navegadorFalso({ permiso: 'granted' });
  await activarPush({ entorno: n.entorno, pedir: pedirFalso().pedir });
  const aviso = console.warn;
  console.warn = () => {};
  try {
    await desactivarPush({ entorno: n.entorno, pedir: async () => { throw new Error('red'); } });
  } finally {
    console.warn = aviso;
  }
  assert.equal(n.sub(), null);
});

test('antesDeSalir: desuscribe y después manda una copia oculta del formulario', async () => {
  const n = navegadorFalso({ permiso: 'granted' });
  await activarPush({ entorno: n.entorno, pedir: pedirFalso().pedir });
  const p = pedirFalso();
  let enviado = 0;
  const form = { cloneNode: () => ({ hidden: false, submit: () => { enviado++; } }) };
  await antesDeSalir(form, { entorno: n.entorno, pedir: p.pedir });
  assert.equal(n.sub(), null);
  assert.equal(p.llamadas[0][0], 'DELETE');
  assert.equal(enviado, 1);
  assert.deepEqual(n.hechos.at(-1), ['append', true]);
});

test('antesDeSalir: si el servidor no contesta, sale igual al vencer la espera', async () => {
  const n = navegadorFalso({ permiso: 'granted' });
  await activarPush({ entorno: n.entorno, pedir: pedirFalso().pedir });
  let enviado = 0;
  const form = { cloneNode: () => ({ submit: () => { enviado++; } }) };
  await antesDeSalir(form, { entorno: n.entorno, pedir: () => new Promise(() => {}), espera: 20 });
  assert.equal(enviado, 1);
});

test('resumenPush: interruptor y ayuda para cada estado; las claves existen en es y en', () => {
  assert.deepEqual(resumenPush('activo'), { marcado: true, deshabilitado: false, ayuda: 'notif.pushAyuda' });
  assert.equal(resumenPush('inactivo').marcado, false);
  for (const estado of ['bloqueado', 'apagado', 'no-soportado']) assert.equal(resumenPush(estado).deshabilitado, true);
  for (const estado of ['activo', 'bloqueado', 'apagado', 'no-soportado']) {
    const clave = resumenPush(estado).ayuda.split('.')[1];
    assert.equal(typeof es.notif[clave], 'string', `es ${clave}`);
    assert.equal(typeof en.notif[clave], 'string', `en ${clave}`);
  }
});
