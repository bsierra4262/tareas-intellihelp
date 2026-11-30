// Administración (/admin): usuarios (rol, desactivar, clave de API) y webhooks. Sólo para role = admin: a cualquier
// otro el servidor le responde 403/404 y esta pantalla muestra "No encontrado" sin pedir nada.
import { pedir, ErrorApi } from '../nucleo/api.js';
import { h, vaciar, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { avisar } from '../nucleo/avisos.js';
import { formatearFecha } from '../nucleo/fechas.js';
import { avatar } from '../componentes/avatar.js';
import { abrirModal } from '../componentes/modal.js';
import { confirmar } from '../componentes/confirmar.js';
import { generarClave } from './perfil.js';
import { EVENTOS_WEBHOOK } from '../nucleo/eventos_webhook.js';

const enc = encodeURIComponent;
const ROLES = ['admin', 'projectOwner', 'boardUser'];
const MAX_WEBHOOKS = 10; // el servidor corta en 10 (api/webhooks.php)

// ---------------------------------------------------------------------------------------------------- puro

/** Uno mismo no se puede cambiar el rol ni desactivar (quedaría sin administrador). */
export function puedeCambiarEstado(usuario, yo) {
  return String(usuario?.id) !== String(yo?.id);
}

/** Activos primero, después por nombre (sin distinguir mayúsculas). */
export function ordenarUsuarios(usuarios) {
  const nombre = (u) => String(u.name || u.username || u.email || '').toLocaleLowerCase();
  return [...usuarios].sort((a, b) => (!!a.isDeactivated - !!b.isDeactivated) || nombre(a).localeCompare(nombre(b)));
}

/** Lo que muestra cada fila de la tabla de usuarios. */
export function usuarioParaTabla(u, yo) {
  return {
    esYo: !puedeCambiarEstado(u, yo),
    rolBloqueado: (u.lockedFieldNames ?? []).includes('role'),
    activo: !u.isDeactivated,
    sso: !!u.isSsoUser,
  };
}

/** Eventos de un webhook (lista o texto, o null) → texto separado por comas. */
export function textoEventos(eventos) {
  if (Array.isArray(eventos)) return eventos.join(',');
  return typeof eventos === 'string' ? eventos : '';
}

/** Cómo filtra un webhook: 'todos' (events y excludedEvents nulos), 'solo' (lista), 'menos' (excluidos) o 'ninguno' (lista vacía). */
export function modoEventos(w) {
  if (Array.isArray(w?.events)) return w.events.length ? 'solo' : 'ninguno';
  if (Array.isArray(w?.excludedEvents) && w.excludedEvents.length) return 'menos';
  return 'todos';
}

/**
 * Modo + eventos tildados → parámetros de la API (listas separadas por coma), o null si no se puede guardar
 * (un "sólo estos" sin ninguno nunca dispararía: el servidor guardaría una lista vacía).
 */
export function eventosAParametros(modo, elegidos) {
  const lista = EVENTOS_WEBHOOK.filter((e) => elegidos.includes(e)).join(',');
  if (modo === 'todos') return { events: null, excludedEvents: null };
  if (!lista) return modo === 'menos' ? { events: null, excludedEvents: null } : null;
  return modo === 'solo' ? { events: lista, excludedEvents: null } : { events: null, excludedEvents: lista };
}

function nombreDe(u) {
  return u.name || u.username || u.email || '';
}

function mensajeEstado(e) {
  return e instanceof ErrorApi && e.status === 409 && /limit/i.test(e.message) ? t('admin.limite') : t('admin.estadoError');
}

// ---------------------------------------------------------------------------------------------------- usuarios

function seccionUsuarios(contexto) {
  const { store, sesion } = contexto;
  const yo = sesion.usuario;
  let usuarios = [];
  let estado = 'cargando';
  const caja = h('div', { class: 'admin__seccion' });

  async function cargar() {
    estado = 'cargando';
    pintar();
    try {
      const r = await pedir('GET', '/api/users');
      usuarios = r.items ?? [];
      store.lote(() => { for (const u of usuarios) store.upsert('users', u); });
      estado = 'listo';
    } catch (e) {
      console.error(e);
      estado = 'error';
    }
    pintar();
  }

  function reemplazar(item) {
    if (!item) return;
    usuarios = usuarios.map((u) => (String(u.id) === String(item.id) ? { ...u, ...item } : u));
    store.upsert('users', item);
  }

  async function cambiarRol(u, select) {
    const anterior = u.role;
    select.disabled = true;
    try {
      reemplazar((await pedir('PATCH', `/api/users/${enc(String(u.id))}`, { role: select.value })).item);
    } catch (e) {
      console.error(e);
      select.value = anterior;
      avisar(t('admin.rolError'), { tipo: 'error' });
    } finally {
      select.disabled = false;
    }
  }

  async function cambiarActivo(u, desactivar) {
    if (desactivar) {
      const ok = await confirmar(t('admin.desactivarTexto', { nombre: nombreDe(u) }), {
        peligro: true, titulo: t('admin.desactivarTitulo'), aceptar: t('admin.desactivarBoton'),
      });
      if (!ok) return;
    }
    try {
      reemplazar((await pedir('PATCH', `/api/users/${enc(String(u.id))}`, { isDeactivated: desactivar })).item);
      avisar(t(desactivar ? 'admin.desactivado_ok' : 'admin.reactivado_ok', { nombre: nombreDe(u) }));
    } catch (e) {
      console.error(e);
      avisar(mensajeEstado(e), { tipo: 'error' });
    }
    pintar();
  }

  async function clave(u) {
    const nuevo = await generarClave(u, { store });
    if (nuevo) { reemplazar(nuevo); pintar(); }
  }

  function fila(u) {
    const v = usuarioParaTabla(u, yo);
    const nombre = nombreDe(u);
    const select = h('select', { class: 'admin__rol', 'aria-label': t('admin.rolDe', { nombre }), disabled: v.esYo || v.rolBloqueado },
      ROLES.map((r) => h('option', { value: r, selected: r === u.role }, t(`admin.rol_${r}`))));
    select.addEventListener('change', () => cambiarRol(u, select));
    const ayudaRol = v.esYo ? t('admin.noPropio') : v.rolBloqueado ? t('admin.rolBloqueado') : null;
    if (ayudaRol) select.title = ayudaRol;
    const botonEstado = h('button', {
      type: 'button', class: ['boton', 'boton--chico'], disabled: v.esYo, title: v.esYo ? t('admin.noPropio') : null,
      'aria-label': `${t(v.activo ? 'admin.desactivar' : 'admin.reactivar')}: ${nombre}`, onClick: () => cambiarActivo(u, v.activo),
    }, t(v.activo ? 'admin.desactivar' : 'admin.reactivar'));
    const botonClave = h('button', {
      type: 'button', class: 'boton boton--chico', 'aria-label': `${t(u.apiKeyPrefix ? 'clave.regenerar' : 'clave.generar')}: ${nombre}`, onClick: () => clave(u),
    }, icono('key'), t(u.apiKeyPrefix ? 'clave.regenerar' : 'clave.generar'));
    return h('tr', { class: ['admin__fila', !v.activo && 'admin__fila--apagada'] },
      h('th', { scope: 'row', class: 'admin__persona' },
        avatar(u, { tamano: 'mediano' }),
        h('span', { class: 'admin__persona-datos' },
          h('strong', {}, nombre, v.esYo ? h('span', { class: 'admin__marca' }, t('admin.vos')) : null, v.sso ? h('span', { class: 'admin__marca' }, t('admin.sso')) : null),
          u.email ? h('span', { class: 'admin__correo' }, u.email) : null)),
      h('td', { 'data-etiqueta': t('admin.rol') }, select),
      h('td', { 'data-etiqueta': t('admin.estado') },
        h('span', { class: ['admin__estado', v.activo ? 'admin__estado--ok' : 'admin__estado--off'] }, t(v.activo ? 'admin.activo' : 'admin.desactivado')),
        u.apiKeyPrefix ? h('span', { class: 'admin__correo' }, t('admin.tieneClave')) : null),
      h('td', { 'data-etiqueta': t('admin.ultimoIngreso') }, u.lastLoginAt ? formatearFecha(u.lastLoginAt, 'larga') : '—'),
      h('td', { class: 'admin__acciones', 'data-etiqueta': t('admin.acciones') }, botonEstado, botonClave));
  }

  function pintar() {
    if (estado === 'cargando') { vaciar(caja).append(h('p', { class: 'admin__estado-carga', role: 'status' }, t('admin.cargando'))); return; }
    if (estado === 'error') {
      vaciar(caja).append(h('div', { class: 'vacio', role: 'alert' }, h('p', { class: 'vacio__titulo' }, t('admin.error')),
        h('button', { type: 'button', class: 'boton', onClick: cargar }, t('accion.reintentar'))));
      return;
    }
    if (!usuarios.length) { vaciar(caja).append(h('p', { class: 'perfil__ayuda' }, t('admin.sinUsuarios'))); return; }
    vaciar(caja).append(h('div', { class: 'admin__tabla-caja' }, h('table', { class: 'admin__tabla' },
      h('thead', {}, h('tr', {}, ...['usuario', 'rol', 'estado', 'ultimoIngreso', 'acciones'].map((c) => h('th', { scope: 'col' }, t(`admin.${c}`))))),
      h('tbody', {}, ordenarUsuarios(usuarios).map(fila)))));
  }

  cargar();
  return { nodo: caja, desmontar() {} };
}

// ---------------------------------------------------------------------------------------------------- webhooks

export function textoAlcance(w) {
  const modo = modoEventos(w);
  if (modo === 'ninguno') return t('admin.webhookNinguno');
  if (modo === 'solo') return t('admin.webhookSolo', { lista: textoEventos(w.events) });
  if (modo === 'menos') return t('admin.webhookMenos', { lista: textoEventos(w.excludedEvents) });
  return t('admin.webhookTodos');
}

function seccionWebhooks() {
  let webhooks = [];
  let estado = 'cargando';
  const caja = h('div', { class: 'admin__seccion' });
  const nuevo = h('button', { type: 'button', class: 'boton boton--primario', onClick: () => editar(null) }, icono('plus'), t('admin.webhookNuevo'));

  async function cargar() {
    estado = 'cargando';
    pintar();
    try {
      webhooks = (await pedir('GET', '/api/webhooks')).items ?? [];
      estado = 'listo';
    } catch (e) {
      console.error(e);
      estado = 'error';
    }
    pintar();
  }

  function editar(w) {
    const campo = (id, etiqueta, valor, { ayuda = null, tipo = 'text', maximo = 2048 } = {}) => {
      const input = h('input', { id, type: tipo, value: valor ?? '', maxLength: maximo, autocomplete: 'off', 'aria-describedby': ayuda ? `${id}-ayuda` : null });
      return { input, caja: h('div', { class: 'perfil__campo' }, h('label', { htmlFor: id }, etiqueta), input,
        ayuda ? h('p', { class: 'perfil__ayuda', id: `${id}-ayuda` }, ayuda) : null) };
    };
    const nombre = campo('wh-nombre', t('admin.webhookNombre'), w?.name, { maximo: 128 });
    const url = campo('wh-url', t('admin.webhookUrl'), w?.url, { tipo: 'url' });
    const token = campo('wh-token', t('admin.webhookToken'), w?.accessToken, { ayuda: t('admin.webhookTokenAyuda'), tipo: 'password', maximo: 512 });
    const modoInicial = modoEventos(w) === 'ninguno' ? 'solo' : modoEventos(w);
    const inicial = new Set(modoEventos(w) === 'menos' ? w.excludedEvents : (w?.events ?? []));
    const radios = new Map();
    const casillas = new Map();
    const lista = h('div', { class: 'wh-eventos__lista', role: 'group', 'aria-label': t('admin.webhookEventos') },
      EVENTOS_WEBHOOK.map((nombreEvento) => {
        const id = `wh-ev-${nombreEvento}`;
        const c = h('input', { type: 'checkbox', id, class: 'campo__casilla', value: nombreEvento, checked: inicial.has(nombreEvento) });
        casillas.set(nombreEvento, c);
        return h('div', { class: 'wh-eventos__item' }, c, h('label', { htmlFor: id }, nombreEvento));
      }));
    const modos = h('fieldset', { class: 'wh-eventos' }, h('legend', {}, t('admin.webhookEventos')),
      ...['todos', 'solo', 'menos'].map((m) => {
        const id = `wh-modo-${m}`;
        const r = h('input', {
          type: 'radio', name: 'wh-modo', id, value: m, class: 'ajuste__radio', checked: m === modoInicial,
          onChange: () => { lista.hidden = r.value === 'todos'; },
        });
        radios.set(m, r);
        return h('div', { class: 'ajuste' }, r, h('label', { htmlFor: id, class: 'ajuste__texto' }, t(`admin.webhookModo_${m}`)));
      }),
      lista);
    lista.hidden = modoInicial === 'todos';
    const modoElegido = () => [...radios.values()].find((r) => r.checked)?.value ?? 'todos';
    const errorCaja = h('p', { class: 'campo__error', role: 'alert', hidden: true });
    const guardar = h('button', { type: 'submit', class: 'boton boton--primario' }, t('accion.guardar'));
    let modal = null;
    const formulario = h('form', { class: 'perfil__formulario', noValidate: true },
      nombre.caja, url.caja, token.caja, modos, errorCaja,
      h('div', { class: 'modal__acciones' }, h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('accion.cancelar')), guardar));
    formulario.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fallo = (texto) => { errorCaja.textContent = texto; errorCaja.hidden = false; };
      errorCaja.hidden = true;
      if (!nombre.input.value.trim() || !url.input.value.trim()) { fallo(t('admin.nombreRequerido')); return; }
      const filtro = eventosAParametros(modoElegido(), [...casillas.values()].filter((c) => c.checked).map((c) => c.value));
      if (!filtro) { fallo(t('admin.webhookSinElegir')); return; }
      const cuerpo = { name: nombre.input.value.trim(), url: url.input.value.trim(), ...filtro };
      const tk = token.input.value.trim();
      if (!w || tk !== (w.accessToken ?? '')) cuerpo.accessToken = tk || null;
      if (!w && cuerpo.accessToken === null) delete cuerpo.accessToken;
      guardar.disabled = true;
      try {
        await pedir(w ? 'PATCH' : 'POST', w ? `/api/webhooks/${enc(String(w.id))}` : '/api/webhooks', cuerpo);
        modal.cerrar();
        avisar(t('admin.webhookGuardado'));
        cargar();
      } catch (err) {
        console.error(err);
        fallo(err instanceof ErrorApi && err.status === 409 ? t('admin.webhookLimite') : t('admin.webhookError'));
      } finally {
        guardar.disabled = false;
      }
    });
    modal = abrirModal({ titulo: t(w ? 'admin.webhookEditar' : 'admin.webhookNuevo'), ancho: 'grande', contenido: formulario, enfocar: nombre.input });
  }

  async function borrar(w) {
    const ok = await confirmar(t('admin.webhookBorrar', { nombre: w.name }), {
      peligro: true, titulo: t('admin.webhookBorrarTitulo'), aceptar: t('accion.borrar'),
    });
    if (!ok) return;
    try {
      await pedir('DELETE', `/api/webhooks/${enc(String(w.id))}`);
      avisar(t('admin.webhookBorrado'));
      cargar();
    } catch (e) {
      console.error(e);
      avisar(t('admin.webhookErrorBorrar'), { tipo: 'error' });
    }
  }

  function pintar() {
    nuevo.disabled = estado !== 'listo' || webhooks.length >= MAX_WEBHOOKS;
    if (estado === 'cargando') { vaciar(caja).append(h('p', { class: 'admin__estado-carga', role: 'status' }, t('admin.cargando'))); return; }
    if (estado === 'error') {
      vaciar(caja).append(h('div', { class: 'vacio', role: 'alert' }, h('p', { class: 'vacio__titulo' }, t('admin.error')),
        h('button', { type: 'button', class: 'boton', onClick: cargar }, t('accion.reintentar'))));
      return;
    }
    vaciar(caja).append(webhooks.length
      ? h('ul', { class: 'admin__webhooks', role: 'list' }, webhooks.map((w) => h('li', { class: 'admin__webhook' },
        h('div', { class: 'admin__webhook-datos' },
          h('strong', {}, w.name),
          h('span', { class: 'admin__correo' }, w.url),
          h('span', { class: 'admin__correo' }, textoAlcance(w))),
        h('div', { class: 'admin__acciones' },
          h('button', { type: 'button', class: 'boton boton--chico', 'aria-label': `${t('accion.editar')}: ${w.name}`, onClick: () => editar(w) }, icono('pencil'), t('accion.editar')),
          h('button', { type: 'button', class: 'boton boton--chico', 'aria-label': `${t('accion.borrar')}: ${w.name}`, onClick: () => borrar(w) }, icono('trash-2'), t('accion.borrar'))))))
      : h('p', { class: 'perfil__ayuda' }, t('admin.sinWebhooks')));
  }

  cargar();
  return { nodo: caja, accion: nuevo, texto: t('admin.webhooksTexto', { n: MAX_WEBHOOKS }), desmontar() {} };
}

// ---------------------------------------------------------------------------------------------------- pantalla

/** /admin */
export function montar(contenedor, ruta, contexto) {
  if (contexto.sesion.usuario?.role !== 'admin') {
    contenedor.append(h('div', { class: 'pagina' }, h('h1', { class: 'pagina__titulo' }, t('pantalla.noEncontrada'))));
    return null;
  }
  const secciones = {
    usuarios: seccionUsuarios(contexto),
    webhooks: seccionWebhooks(),
  };
  const panel = h('div', { class: 'admin__panel', role: 'tabpanel', id: 'admin-panel' });
  const cabeceraPanel = h('div', { class: 'admin__cabecera-panel' });
  const pestanas = h('div', { class: 'admin__pestanas', role: 'tablist', 'aria-label': t('admin.pestanas') });
  const botones = new Map();
  let actual = null;

  function elegir(nombre, { foco = false } = {}) {
    actual = nombre;
    for (const [n, b] of botones) {
      b.setAttribute('aria-selected', String(n === nombre));
      b.tabIndex = n === nombre ? 0 : -1;
    }
    panel.setAttribute('aria-labelledby', `admin-tab-${nombre}`);
    const s = secciones[nombre];
    vaciar(cabeceraPanel);
    if (s.accion) cabeceraPanel.append(h('p', { class: 'perfil__ayuda' }, s.texto), s.accion);
    vaciar(panel).append(cabeceraPanel, s.nodo);
    if (foco) botones.get(nombre).focus();
  }
  const nombres = Object.keys(secciones);
  for (const nombre of nombres) {
    const b = h('button', { type: 'button', role: 'tab', class: 'admin__pestana', id: `admin-tab-${nombre}`, 'aria-controls': 'admin-panel', onClick: () => elegir(nombre) }, t(`admin.${nombre}`));
    b.addEventListener('keydown', (e) => {
      const i = nombres.indexOf(actual);
      const paso = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
      if (e.key === 'Home' || e.key === 'End') { e.preventDefault(); elegir(nombres[e.key === 'Home' ? 0 : nombres.length - 1], { foco: true }); }
      else if (paso) { e.preventDefault(); elegir(nombres[(i + paso + nombres.length) % nombres.length], { foco: true }); }
    });
    botones.set(nombre, b);
    pestanas.append(b);
  }
  contenedor.append(h('div', { class: 'pagina pagina--ancha admin' },
    h('header', {}, h('h1', { class: 'pagina__titulo' }, t('pantalla.admin')), h('p', { class: 'pagina__texto' }, t('admin.bajada'))),
    pestanas, panel));
  elegir('usuarios');
  return () => { for (const s of Object.values(secciones)) s.desmontar(); };
}
