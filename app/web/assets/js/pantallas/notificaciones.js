// Notificaciones: la campana de la barra (contador + panel con las no leídas), la página /notificaciones y los
// ajustes de aviso (correo, push de este navegador y las casillas de Planka; los monta también Perfil, Task 18).
// Sin sondeo propio (ruling P4): las notificaciones llegan por el feed único (notificationCreate/Update) y se
// recargan (GET /api/notifications) cuando arranca un sondeo y en cada resync. Viven en el store (`notifications`).
// Lo puro (textoNotificacion, noLeidas, contadorCampana, resumenAjustes) se prueba en node.
import { h, icono, vaciar } from '../nucleo/dom.js';
import { t as traducir, plural } from '../nucleo/i18n.js';
import { pedir } from '../nucleo/api.js';
import { textoMenciones } from '../nucleo/markdown.js';
import { formatearFecha } from '../nucleo/fechas.js';
import { avisar } from '../nucleo/avisos.js';
import { abrirPopover } from '../componentes/popover.js';
import { avatar } from '../componentes/avatar.js';
import { activarPush, desactivarPush, estadoPush, resumenPush } from '../pwa/push.js';

const MAX_EN_PANEL = 8;
const MAX_COMENTARIO = 140;
const enc = encodeURIComponent;

const texto = (v) => (typeof v === 'string' && v.trim() ? v.trim() : null);

// ---------------------------------------------------------------------------------------------------- puro

/** Nombre de una lista guardada en la acción ({id, type, name}): el guardado o el de la lista de sistema. */
function nombreLista(lista, estado, t) {
  if (!lista || typeof lista !== 'object') return t('actividad.sinNombre');
  if (texto(lista.name)) return lista.name;
  if (lista.type === 'archive') return t('actividad.listaArchivo');
  if (lista.type === 'trash') return t('actividad.listaPapelera');
  return texto(estado?.lists?.get?.(String(lista.id))?.name) ?? t('actividad.sinNombre');
}

/** El comentario en texto plano (menciones → @Nombre), en una línea y recortado. */
function comentarioCorto(data) {
  const plano = textoMenciones(data?.text).texto.replace(/\s+/g, ' ').trim();
  if (!plano) return '';
  return plano.length > MAX_COMENTARIO ? `${plano.slice(0, MAX_COMENTARIO - 1).trimEnd()}…` : plano;
}

/**
 * Qué decir de una notificación y adónde lleva: {texto, enlace}. `t` es el traductor (el de i18n.js). Tipos:
 * moveCard, commentCard, mentionInComment, addMemberToCard; cualquier otro da un texto genérico. El enlace es
 * /cards/:cardId (null si la tarjeta ya no existe). Nunca tira. Pura.
 */
export function textoNotificacion(n, estado, t = traducir) {
  const data = n?.data && typeof n.data === 'object' ? n.data : {};
  const creador = n?.creatorUserId != null ? estado?.users?.get?.(String(n.creatorUserId)) : null;
  const quien = texto(creador?.name) ?? texto(creador?.username) ?? t('actividad.alguien');
  const tarjeta = texto(data.card?.name) ?? texto(estado?.cards?.get?.(String(n?.cardId))?.name) ?? t('notif.unaTarjeta');
  const enlace = n?.cardId != null ? `/cards/${enc(String(n.cardId))}` : null;
  const conComentario = (clave) => {
    const base = t(clave, { quien, tarjeta });
    const c = comentarioCorto(data);
    return c ? `${base}: ${c}` : base;
  };
  switch (n?.type) {
    case 'moveCard':
      return { texto: t('notif.mover', { quien, tarjeta, desde: nombreLista(data.fromList, estado, t), hasta: nombreLista(data.toList, estado, t) }), enlace };
    case 'commentCard':
      return { texto: conComentario('notif.comentar'), enlace };
    case 'mentionInComment':
      return { texto: conComentario('notif.mencion'), enlace };
    case 'addMemberToCard':
      return { texto: t('notif.agregar', { quien, tarjeta }), enlace };
    default:
      return { texto: t('notif.generica', { quien, tarjeta }), enlace };
  }
}

/** Los ids son numéricos y crecen con el tiempo: más nueva = id mayor (largo, y después texto). */
const masNueva = (a, b) => {
  const x = String(a.id);
  const y = String(b.id);
  return x.length !== y.length ? y.length - x.length : y < x ? -1 : y > x ? 1 : 0;
};

/** Las notificaciones del store ordenadas de la más nueva a la más vieja. */
export function todasLasNotificaciones(estado) {
  return [...(estado?.notifications?.values() ?? [])].sort(masNueva);
}

/** Las sin leer, de la más nueva a la más vieja. */
export function noLeidas(estado) {
  return todasLasNotificaciones(estado).filter((n) => !n.isRead);
}

/** Resumen de lo que se ve (ids y estado de lectura): si no cambió, no hace falta repintar. */
function firma(estado) {
  return todasLasNotificaciones(estado).map((n) => `${n.id}:${n.isRead ? 1 : 0}`).join(',');
}

/**
 * Repinta `lista` con `pintar()` sin perder el foco: si estaba en el ítem i (un enlace o el botón de marcar),
 * vuelve al enlace del mismo lugar (o del último si la lista se acortó).
 */
function repintarConservandoFoco(lista, pintar) {
  const items = [...lista.querySelectorAll(':scope > li')];
  const i = items.findIndex((li) => li.contains(document.activeElement));
  pintar();
  if (i < 0) return;
  const nuevos = [...lista.querySelectorAll(':scope > li .notif__enlace')];
  nuevos[Math.min(i, nuevos.length - 1)]?.focus();
}

/** Lo que va dentro de la insignia de la campana: vacío si no hay, "9+" desde 10. */
export function contadorCampana(n) {
  return n > 0 ? (n > 9 ? '9+' : String(n)) : '';
}

/** Valores para pintar los ajustes: las tres casillas del usuario y el correo (por defecto, instantáneo). */
export function resumenAjustes(usuario, preferencias) {
  return {
    subscribeToOwnCards: !!usuario?.subscribeToOwnCards,
    subscribeToCardWhenCommenting: !!usuario?.subscribeToCardWhenCommenting,
    turnOffRecentCardHighlighting: !!usuario?.turnOffRecentCardHighlighting,
    emailNotifications: preferencias?.emailNotifications === 'never' ? 'never' : 'instant',
  };
}

// ---------------------------------------------------------------------------------------------------- datos

let cargaEnCurso = null;

/**
 * Trae las no leídas (GET /api/notifications) al store. Las que el store tenía sin leer y ya no vienen se leyeron
 * en otro lado: pasan a leídas (sólo las que ya estaban cuando se pidió: una que llegó por el feed mientras tanto
 * se queda). Dos pedidos juntos comparten la misma llamada.
 */
export function cargarNotificaciones({ store }) {
  if (cargaEnCurso) return cargaEnCurso;
  const antes = new Set(noLeidas(store.estado).map((n) => String(n.id)));
  cargaEnCurso = pedir('GET', '/api/notifications').then((r) => {
    const vigentes = new Set((r?.items ?? []).map((n) => String(n.id)));
    store.lote(() => {
      for (const id of antes) {
        const n = store.estado.notifications.get(id);
        if (n && !n.isRead && !vigentes.has(id) && !store.esPendiente('notifications', id)) store.upsert('notifications', { ...n, isRead: true });
      }
      store.aplicar(r, 'notifications');
    });
    return r;
  }).finally(() => { cargaEnCurso = null; });
  return cargaEnCurso;
}

/** Marca una como leída (optimista; si falla, vuelve y avisa: `alFallar` reemplaza el aviso, para probar). */
export async function marcarLeida({ store }, n, alFallar = () => avisar(traducir('notif.errorMarcar'), { tipo: 'error' })) {
  if (!n || n.isRead) return;
  try {
    await store.optimista('notifications', n.id, { isRead: true }, pedir('PATCH', `/api/notifications/${enc(String(n.id))}`, { isRead: true }));
  } catch (e) {
    console.error(e);
    alFallar();
  }
}

/** Marca todas las sin leer como leídas con una sola llamada (optimista). */
export async function marcarTodasLeidas({ store }) {
  const pendientes = noLeidas(store.estado);
  if (!pendientes.length) return;
  const llamada = pedir('POST', '/api/notifications/read-all');
  llamada.catch(() => {}); // el aviso lo da el await de abajo (evita un rechazo sin atender)
  const resultados = await Promise.allSettled(pendientes.map((n) => store.optimista('notifications', n.id, { isRead: true }, llamada)));
  if (resultados.some((r) => r.status === 'rejected')) {
    console.error(resultados.find((r) => r.status === 'rejected').reason);
    avisar(traducir('notif.errorMarcarTodas'), { tipo: 'error' });
  }
}

// ---------------------------------------------------------------------------------------------------- piezas

/** Una notificación: enlace a la tarjeta (al abrirlo se marca leída) y, si no está leída, botón para marcarla sin abrir. */
function itemNotificacion(n, contexto, { alAbrir = null } = {}) {
  const { store } = contexto;
  const { texto: dicho, enlace } = textoNotificacion(n, store.estado);
  const creador = store.estado.users.get(String(n.creatorUserId)) ?? null;
  const cuando = formatearFecha(n.createdAt, 'relativa');
  const cuerpo = [
    avatar(creador, { tamano: 'mediano' }),
    h('span', { class: 'notif__cuerpo' },
      h('span', { class: 'notif__texto' }, dicho),
      h('time', { class: 'notif__cuando', attrs: { datetime: n.createdAt }, title: formatearFecha(n.createdAt, 'larga') }, cuando)),
    n.isRead ? null : h('span', { class: 'notif__punto', role: 'img', 'aria-label': traducir('notif.sinLeer') }),
  ];
  const abrir = () => {
    marcarLeida(contexto, n);
    alAbrir?.();
  };
  const principal = enlace
    ? h('a', { class: 'notif__enlace', href: enlace, onClick: abrir }, ...cuerpo)
    : h('button', { type: 'button', class: 'notif__enlace', onClick: abrir }, ...cuerpo);
  return h('li', { class: ['notif', n.isRead ? 'notif--leida' : 'notif--nueva'] },
    principal,
    n.isRead ? null : h('button', {
      type: 'button', class: 'notif__marcar', title: traducir('notif.marcarLeida'), 'aria-label': traducir('notif.marcarLeida'),
      onClick: () => marcarLeida(contexto, n),
    }, icono('check')));
}

function vacio() {
  return h('div', { class: 'vacio notif__vacio' },
    h('span', { class: 'vacio__icono' }, icono('bell')),
    h('p', { class: 'vacio__titulo' }, traducir('notif.vacioTitulo')),
    h('p', { class: 'vacio__texto' }, traducir('notif.vacioTexto')));
}

// ---------------------------------------------------------------------------------------------------- campana

/** Panel de la campana: las últimas no leídas, "Marcar todas" y "Ver todas". Se repinta con el store mientras está abierto. */
function abrirPanel(ancla, contexto) {
  const { store } = contexto;
  const lista = h('ul', { class: 'notif__lista', role: 'list' });
  const marcarTodas = h('button', {
    type: 'button', class: 'boton boton--chico', onClick: () => marcarTodasLeidas(contexto),
  }, icono('check'), traducir('notif.marcarTodas'));
  const verTodas = h('a', { class: 'notif__ver-todas', href: '/notificaciones', onClick: () => panel.cerrar({ devolverFoco: false }) },
    traducir('notif.verTodas'));
  const sinLeer = h('p', { class: 'notif__aviso', hidden: true });
  const contenido = h('div', { class: 'notif-panel' },
    h('div', { class: 'notif-panel__cabecera' }, h('h2', { class: 'notif-panel__titulo' }, traducir('shell.notificaciones')), marcarTodas),
    lista, sinLeer,
    h('div', { class: 'notif-panel__pie' }, verTodas));

  function pintar() {
    const todas = noLeidas(store.estado);
    const visibles = todas.slice(0, MAX_EN_PANEL);
    vaciar(lista);
    if (!visibles.length) {
      lista.append(h('li', { class: 'notif__nada' }, traducir('notif.alDia')));
    } else {
      lista.append(...visibles.map((n) => itemNotificacion(n, contexto, { alAbrir: () => panel.cerrar({ devolverFoco: false }) })));
    }
    marcarTodas.disabled = !todas.length;
    sinLeer.hidden = todas.length <= MAX_EN_PANEL;
    if (!sinLeer.hidden) sinLeer.textContent = plural('notif.yMas', todas.length - MAX_EN_PANEL);
  }

  let quitar = () => {};
  const panel = abrirPopover(ancla, contenido, { etiqueta: traducir('shell.notificaciones'), clase: 'popover--notif', alCerrar: () => quitar() });
  if (panel.panel.isConnected) {
    pintar();
    // Se repinta sólo si cambió la lista (ids o lectura); el foco se queda en el lugar.
    let vista = firma(store.estado);
    quitar = store.suscribir((estado) => {
      const nueva = firma(estado);
      if (!panel.panel.isConnected || nueva === vista) return;
      vista = nueva;
      repintarConservandoFoco(lista, pintar);
    });
  }
  return panel;
}

/**
 * Conecta la campana del marco: contador con el store y panel al hacer clic. Las notificaciones se piden desde
 * main.js al arrancar cada sondeo; acá se recargan en cada resync. Devuelve la función que lo desarma.
 */
export function montarCampana(shell, contexto) {
  const { store } = contexto;
  let ultimo = -1;
  const pintar = () => {
    const n = noLeidas(store.estado).length;
    if (n === ultimo) return;
    ultimo = n;
    shell.fijarNoLeidas(n);
  };
  const quitar = [
    store.suscribir(pintar),
    contexto.alResync(() => { cargarNotificaciones(contexto).catch((e) => console.warn('notificaciones:', e)); }),
    shell.alAbrirCampana((ancla) => abrirPanel(ancla, contexto)),
  ];
  pintar();
  return () => { for (const q of quitar) q(); };
}

// ---------------------------------------------------------------------------------------------------- ajustes

const CASILLAS = [
  ['subscribeToOwnCards', 'notif.ajusteMisTarjetas', 'notif.ajusteMisTarjetasAyuda'],
  ['subscribeToCardWhenCommenting', 'notif.ajusteComentar', 'notif.ajusteComentarAyuda'],
  ['turnOffRecentCardHighlighting', 'notif.ajusteResaltado', 'notif.ajusteResaltadoAyuda'],
];

/**
 * Interruptor de push de ESTE navegador (Task 29). Arranca deshabilitado hasta saber el estado; el permiso del
 * navegador se pide recién al prenderlo (pwa/push.js). `senal` corta la consulta inicial si se desmonta.
 */
function ajustePush(sesion, senal) {
  const id = 'ajuste-push';
  const ayuda = h('span', { class: 'ajuste__ayuda', id: `${id}-ayuda`, 'aria-live': 'polite' }, traducir('notif.pushAyuda'));
  const pintar = (estado) => {
    const r = resumenPush(estado);
    input.checked = r.marcado;
    input.disabled = r.deshabilitado;
    ayuda.textContent = traducir(r.ayuda);
  };
  const input = h('input', {
    type: 'checkbox', id, class: 'campo__casilla', role: 'switch', disabled: true, 'aria-describedby': `${id}-ayuda`,
    onChange: async () => {
      const prender = input.checked;
      input.disabled = true;
      try {
        const estado = prender ? await activarPush() : (await desactivarPush(), 'inactivo');
        pintar(estado);
        if (prender && estado === 'bloqueado') avisar(traducir('notif.pushBloqueadoAhora'), { tipo: 'error' });
      } catch (e) {
        console.error(e);
        avisar(traducir('notif.pushError'), { tipo: 'error' });
        pintar(await estadoPush({ clavePublica: sesion.vapidPublica }).catch(() => 'inactivo'));
      }
    },
  });
  estadoPush({ clavePublica: sesion.vapidPublica }).then((estado) => { if (!senal.aborted) pintar(estado); })
    .catch((e) => { console.warn('push:', e); if (!senal.aborted) pintar('no-soportado'); });
  return h('fieldset', { class: 'ajustes__grupo' },
    h('legend', { class: 'ajustes__leyenda' }, traducir('notif.push')),
    h('div', { class: 'ajuste' }, input,
      h('label', { htmlFor: id, class: 'ajuste__texto' }, h('span', { class: 'ajuste__nombre' }, traducir('notif.pushActivar')), ayuda)));
}

/**
 * Ajustes de aviso en `contenedor`: correo (instantáneo / nunca, /api/x/me/preferences) y las tres casillas del
 * usuario de Planka (PATCH /api/users/:id). Cada cambio se guarda al instante; si falla, el control vuelve atrás.
 * Lo usa la página de notificaciones y, más adelante, Perfil. Devuelve la función que corta lo que quede en vuelo.
 */
export function montarAjustes(contenedor, { store, sesion }) {
  const control = new AbortController();
  const yo = () => store.estado.users.get(String(sesion.usuario.id)) ?? sesion.usuario;
  let prefs = null;
  const inicial = resumenAjustes(yo(), prefs);

  const casillas = new Map();
  const filas = CASILLAS.map(([clave, etiqueta, ayuda]) => {
    const id = `ajuste-${clave}`;
    const input = h('input', {
      type: 'checkbox', id, class: 'campo__casilla', checked: inicial[clave], 'aria-describedby': `${id}-ayuda`,
      onChange: async () => {
        const valor = input.checked;
        input.disabled = true;
        try {
          const r = await pedir('PATCH', `/api/users/${enc(String(sesion.usuario.id))}`, { [clave]: valor });
          if (r?.item) {
            store.upsert('users', r.item);
            Object.assign(sesion.usuario, { [clave]: r.item[clave] ?? valor });
          }
        } catch (e) {
          console.error(e);
          input.checked = !valor;
          avisar(traducir('notif.errorAjuste'), { tipo: 'error' });
        } finally {
          input.disabled = false;
        }
      },
    });
    casillas.set(clave, input);
    return h('div', { class: 'ajuste' }, input,
      h('label', { htmlFor: id, class: 'ajuste__texto' }, h('span', { class: 'ajuste__nombre' }, traducir(etiqueta)),
        h('span', { class: 'ajuste__ayuda', id: `${id}-ayuda` }, traducir(ayuda))));
  });

  const radios = new Map();
  const grupoCorreo = h('fieldset', { class: 'ajustes__grupo' },
    h('legend', { class: 'ajustes__leyenda' }, traducir('notif.correo')),
    h('p', { class: 'ajuste__ayuda' }, traducir('notif.correoAyuda')),
    ...['instant', 'never'].map((valor) => {
      const id = `ajuste-correo-${valor}`;
      const input = h('input', {
        type: 'radio', name: 'ajuste-correo', id, value: valor, class: 'ajuste__radio', checked: inicial.emailNotifications === valor,
        disabled: true, // hasta saber el valor guardado
        onChange: async () => {
          if (!input.checked) return;
          const anterior = prefs?.emailNotifications ?? 'instant';
          try {
            const r = await pedir('PATCH', '/api/x/me/preferences', { emailNotifications: valor });
            prefs = r?.item ?? { ...prefs, emailNotifications: valor };
          } catch (e) {
            console.error(e);
            radios.get(anterior).checked = true;
            avisar(traducir('notif.errorAjuste'), { tipo: 'error' });
          }
        },
      });
      radios.set(valor, input);
      return h('div', { class: 'ajuste' }, input, h('label', { htmlFor: id, class: 'ajuste__texto' }, traducir(`notif.correo_${valor}`)));
    }));

  const grupoPush = ajustePush(sesion, control.signal);

  vaciar(contenedor).append(h('section', { class: 'ajustes', 'aria-labelledby': 'ajustes-notif-titulo' },
    h('h2', { class: 'ajustes__titulo', id: 'ajustes-notif-titulo' }, traducir('notif.ajustes')),
    grupoCorreo,
    grupoPush,
    h('fieldset', { class: 'ajustes__grupo' }, h('legend', { class: 'ajustes__leyenda' }, traducir('notif.suscripciones')), ...filas)));

  pedir('GET', '/api/x/me/preferences', undefined, { senal: control.signal }).then((r) => {
    prefs = r?.item ?? null;
    const valor = resumenAjustes(yo(), prefs).emailNotifications;
    radios.get(valor).checked = true;
    for (const input of radios.values()) input.disabled = false;
  }).catch((e) => {
    if (e?.name === 'AbortError') return;
    console.warn('preferencias:', e);
    for (const input of radios.values()) input.disabled = false; // se puede elegir igual; el guardado avisa si falla
  });
  return () => control.abort();
}

// ---------------------------------------------------------------------------------------------------- página

/** /notificaciones: todas las que hay en el store (las sin leer del servidor y las leídas en esta sesión) y los ajustes. */
export function montar(contenedor, ruta, contexto) {
  const { store } = contexto;
  const cuerpo = h('div', { class: 'notif-pagina__cuerpo', 'aria-busy': 'true' });
  const marcarTodas = h('button', { type: 'button', class: 'boton', onClick: () => marcarTodasLeidas(contexto) },
    icono('check'), traducir('notif.marcarTodas'));
  const resumen = h('p', { class: 'pagina__texto' }, traducir('notif.bajada'));
  const ajustes = h('div', { class: 'notif-pagina__ajustes' });
  contenedor.append(h('div', { class: 'pagina notif-pagina' },
    h('header', { class: 'inicio__cabecera notif-pagina__cabecera' },
      h('div', {}, h('h1', { class: 'pagina__titulo' }, traducir('pantalla.notificaciones')), resumen), marcarTodas),
    cuerpo, ajustes));
  const desmontarAjustes = montarAjustes(ajustes, contexto);

  let estadoCarga = 'cargando';
  function pintar() {
    const todas = todasLasNotificaciones(store.estado);
    const sinLeer = todas.filter((n) => !n.isRead).length;
    marcarTodas.disabled = sinLeer === 0;
    if (estadoCarga === 'cargando' && !todas.length) {
      vaciar(cuerpo).append(h('p', { class: 'grupo__titulo--cargando' }, traducir('app.cargando')));
      return;
    }
    cuerpo.removeAttribute('aria-busy');
    resumen.textContent = sinLeer ? plural('notif.resumen', sinLeer) : traducir('notif.bajada');
    if (estadoCarga === 'error' && !todas.length) {
      vaciar(cuerpo).append(h('div', { class: 'vacio', role: 'alert' },
        h('p', { class: 'vacio__titulo' }, traducir('notif.error')),
        h('button', { type: 'button', class: 'boton', onClick: () => cargar() }, traducir('accion.reintentar'))));
      return;
    }
    if (!todas.length) { vaciar(cuerpo).append(vacio()); return; }
    vaciar(cuerpo).append(h('ul', { class: 'notif__lista notif__lista--pagina', role: 'list' },
      todas.map((n) => itemNotificacion(n, contexto))));
  }

  async function cargar() {
    estadoCarga = 'cargando';
    pintar();
    try {
      await cargarNotificaciones(contexto);
      estadoCarga = 'listo';
    } catch (e) {
      console.error(e);
      estadoCarga = 'error';
    }
    pintar();
  }

  let vista = null;
  const quitar = store.suscribir((estado) => {
    const nueva = firma(estado);
    if (nueva === vista) return;
    vista = nueva;
    const lista = cuerpo.querySelector('.notif__lista');
    if (lista) repintarConservandoFoco(lista, pintar); else pintar();
  });
  cargar();
  return () => { quitar(); desmontarAjustes(); };
}
