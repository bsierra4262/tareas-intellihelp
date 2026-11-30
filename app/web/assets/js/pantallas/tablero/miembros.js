// Miembros, roles e invitaciones.
//
// - Diálogo "Compartir" del tablero (`abrirCompartir`): quién está, con qué rol, agregar a alguien que ya usa Tareas
//   o invitar por correo, quitar y salir. Mismas reglas que el servidor (api/membresias.php, x/invitaciones.php):
//   · agregar a otras personas / invitar: manager del espacio que además es admin o projectOwner (un manager
//     común sólo puede sumarse a sí mismo);
//   · cambiar el rol o quitar a otro: manager del espacio; salir: cualquier miembro.
// - Pestaña Miembros del espacio (`seccionesMiembrosEspacio`): administradores (agregar/quitar) y quién está en
//   cada tablero.
// - Ruling P20: GET /api/users es sólo para admin/projectOwner. El resto elige entre los usuarios que el store ya
//   conoce (miembros de los tableros del espacio, que se cargan al abrir) o invita por correo.
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { navegar } from '../../nucleo/rutas.js';
import { capacidades } from '../../nucleo/permisos.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { confirmar } from '../../componentes/confirmar.js';
import { abrirModal } from '../../componentes/modal.js';
import { avatar } from '../../componentes/avatar.js';
import { abrirSelectorUsuarios, filtrarUsuarios, normalizar } from '../../componentes/selector_usuarios.js';
import { mensajeError } from './lista.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const nombreDe = (u) => u?.name || u?.username || t('espacio.alguien');
const porNombre = (a, b) => String(a.name ?? a.username ?? '').localeCompare(String(b.name ?? b.username ?? ''));
const MAX_RESULTADOS = 8;

// ---------- lógica pura ----------

/** ¿Parece un correo? (la validación de verdad es del servidor) */
export function esEmail(texto) {
  const s = String(texto ?? '').trim();
  return s.length <= 254 && /^[^\s@]+@[^\s@.][^\s@]*\.[^\s@.]{2,}$/.test(s);
}

/** Agregar a otras personas o invitar: manager del espacio que además es admin o projectOwner. */
export function puedeAgregarOtros(usuario, caps) {
  return !!caps?.administrar && ['admin', 'projectOwner'].includes(usuario?.role);
}

/** Lo que se manda (y se aplica en el store) al cambiar rol o "puede comentar": el editor no comenta (null). */
export function cambiosDeRol(role, puedeComentar) {
  return role === 'editor' ? { role, canComment: null } : { role, canComment: !!puedeComentar };
}

/** Membresías del tablero con su usuario (las que no tienen usuario cargado se descartan), por nombre. */
export function miembrosDeTablero(estado, boardId) {
  return valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId)
    .map((m) => ({ m, u: estado.users?.get(m.userId) })).filter((x) => x.u)
    .sort((a, b) => porNombre(a.u, b.u));
}

/** Gente a quien se puede sumar al tablero: usuarios conocidos (store + `extra`), activos y que aún no son miembros. */
export function candidatosTablero(estado, boardId, extra = []) {
  const miembros = new Set(valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId).map((m) => m.userId));
  const vistos = new Map();
  for (const u of [...valores(estado, 'users'), ...extra]) {
    if (!u?.id || u.isDeactivated || miembros.has(u.id)) continue;
    vistos.set(u.id, { ...vistos.get(u.id), ...u });
  }
  return [...vistos.values()].sort(porNombre);
}

/** Candidatos a administrar el espacio: el servidor sólo acepta admin o projectOwner. */
export function candidatosGerente(estado, proyectoId, extra = []) {
  const gerentes = new Set(valores(estado, 'projectManagers').filter((pm) => pm.projectId === proyectoId).map((pm) => pm.userId));
  const vistos = new Map();
  for (const u of [...valores(estado, 'users'), ...extra]) {
    if (!u?.id || u.isDeactivated || gerentes.has(u.id) || !['admin', 'projectOwner'].includes(u.role)) continue;
    vistos.set(u.id, { ...vistos.get(u.id), ...u });
  }
  return [...vistos.values()].sort(porNombre);
}

/** Sumar o sacar administradores: admin o manager del espacio, y nunca en uno privado (el servidor da 403). */
export function puedeAdministrarGerentes(estado, proyectoId, usuario) {
  const p = estado.projects?.get(proyectoId);
  if (!p || !usuario || p.ownerProjectManagerId != null) return false;
  return usuario.role === 'admin'
    || valores(estado, 'projectManagers').some((pm) => pm.projectId === proyectoId && pm.userId === usuario.id);
}

/** Los tableros del espacio (los que el store conoce) por posición, cada uno con sus miembros. */
export function tablerosConMiembros(estado, proyectoId) {
  return valores(estado, 'boards').filter((b) => b.projectId === proyectoId).sort(porPosicion)
    .map((board) => ({ board, miembros: miembrosDeTablero(estado, board.id) }));
}

const ERRORES_CONOCIDOS = [
  [409, 'User already board member', 'miembros.error.yaMiembro'],
  [409, 'User already project manager', 'miembros.error.yaGerente'],
  [409, 'Active limit reached', 'miembros.error.limite'],
  [422, 'User is deactivated', 'miembros.error.desactivado'],
  [422, 'Must not be last', 'miembros.error.ultimoGerente'],
  [422, 'User must be admin or project owner', 'miembros.error.soloAdmins'],
];

/** Clave de i18n para un error conocido de la API (por status + mensaje), o null. */
export function claveErrorMiembros(e) {
  return ERRORES_CONOCIDOS.find(([status, mensaje]) => e?.status === status && e?.message === mensaje)?.[2] ?? null;
}

function textoError(e) {
  const clave = claveErrorMiembros(e);
  return clave ? t(clave) : mensajeError(e);
}

function falla(e) {
  console.error(e);
  avisar(textoError(e), { tipo: 'error' });
}

// ---------- carga ----------

const CONCURRENCIA = 4;
const cargados = new WeakMap(); // store → ids de tableros cuyos miembros ya se pidieron

/** Miembros de un tablero: GET /api/boards/:id y se guardan sólo membresías y usuarios. Tira si falla. */
export async function cargarMiembrosDeTablero(store, boardId) {
  const r = await pedir('GET', `/api/boards/${enc(boardId)}`);
  const { boardMemberships = [], users = [] } = r?.included ?? {};
  store.aplicar({ included: { boardMemberships, users } });
  if (!cargados.has(store)) cargados.set(store, new Set());
  cargados.get(store).add(boardId);
}

/**
 * GET /api/projects sólo trae las membresías propias y los usuarios de los gerentes: para saber quién está en cada
 * tablero del espacio hay que pedir los tableros (de a 4, y sin repetir los ya pedidos). Devuelve los ids que fallaron.
 */
export async function cargarMiembrosDelEspacio(store, proyectoId) {
  const hechos = cargados.get(store) ?? new Set();
  const pendientes = valores(store.estado, 'boards').filter((b) => b.projectId === proyectoId && !hechos.has(b.id)).map((b) => b.id);
  const fallidos = [];
  async function trabajador() {
    while (pendientes.length) {
      const id = pendientes.shift();
      try { await cargarMiembrosDeTablero(store, id); } catch (e) { console.error(e); fallidos.push(id); }
    }
  }
  await Promise.all(Array.from({ length: Math.min(CONCURRENCIA, pendientes.length) }, trabajador));
  return fallidos;
}

/** Todos los usuarios (GET /api/users), sólo si el servidor lo permite; si no, []. */
async function pedirUsuarios(usuario) {
  if (!['admin', 'projectOwner'].includes(usuario?.role)) return [];
  try {
    return (await pedir('GET', '/api/users'))?.items ?? [];
  } catch (e) {
    console.error(e);
    return [];
  }
}

// ---------- diálogo Compartir ----------

function textoRol(m) {
  if (m.role === 'editor') return t('tablero.rol.editor');
  return m.canComment ? `${t('tablero.rol.viewer')} · ${t('tablero.puedeComentar')}` : t('tablero.rol.viewer');
}

let contador = 0;

/**
 * Abre "Compartir" del tablero `boardId`. Devuelve `{cerrar}`. Se repinta con el store (otra persona cambia un
 * rol: se ve al instante) sin tocar lo que se está escribiendo.
 */
export function abrirCompartir({ store, boardId, usuario }) {
  const id = ++contador;
  const caps = () => capacidades(store.estado, boardId, usuario);
  const tablero = () => store.estado.boards.get(boardId);
  let extra = []; // usuarios de GET /api/users (admin/projectOwner)
  let cerrado = false;
  let ocupado = false;

  const miMembresia = () => miembrosDeTablero(store.estado, boardId).find((x) => x.u.id === usuario.id)?.m ?? null;

  // ----- alta -----
  const campo = h('input', { type: 'search', id: `compartir-buscar-${id}`, class: 'compartir__buscar', autocomplete: 'off',
    spellcheck: false, maxLength: 254, placeholder: t('miembros.buscar'), 'aria-describedby': `compartir-ayuda-${id}` });
  const rol = h('select', { id: `compartir-rol-${id}`, onChange: () => { pintarComenta(); } },
    h('option', { value: 'editor' }, t('tablero.rol.editor')), h('option', { value: 'viewer' }, t('tablero.rol.viewer')));
  const comenta = h('input', { type: 'checkbox', id: `compartir-comenta-${id}` });
  const comentaEtiqueta = h('label', { class: 'compartir__comenta', htmlFor: comenta.id }, comenta, t('tablero.puedeComentar'));
  const resultados = h('ul', { class: 'compartir__resultados', role: 'list', 'aria-label': t('miembros.resultados') });
  const ayuda = h('p', { class: 'compartir__ayuda', id: `compartir-ayuda-${id}` }, t('miembros.ayuda'));
  const formAlta = h('form', { class: 'compartir__alta', noValidate: true, onSubmit: (e) => {
    e.preventDefault();
    // Enter agrega sólo ante una coincidencia exacta (nombre, usuario o correo); si no, baja a los resultados.
    const q = normalizar(campo.value);
    const exacto = q ? candidatosTablero(store.estado, boardId, extra).filter((u) => [u.name, u.username, u.email].some((x) => x && normalizar(x) === q)) : [];
    if (exacto.length === 1) sumarA(exacto[0]);
    else resultados.querySelector('button')?.focus();
  } },
  h('label', { htmlFor: campo.id, class: 'compartir__etiqueta' }, t('miembros.agregarPersona')),
  campo,
  h('div', { class: 'compartir__opciones' },
    h('label', { htmlFor: rol.id }, t('miembros.rol')), rol, comentaEtiqueta),
  ayuda, resultados);
  const sumarme = h('button', { type: 'button', class: 'boton compartir__sumarme', onClick: () => sumarA(usuario) },
    icono('plus'), t('miembros.sumarme'));
  const notaSumarme = h('p', { class: 'compartir__ayuda' }, t('miembros.soloVos'));
  const bloqueSumarme = h('div', { class: 'compartir__alta' }, notaSumarme, sumarme);

  function pintarComenta() { comentaEtiqueta.hidden = rol.value !== 'viewer'; }

  async function sumarA(u) {
    if (ocupado) return;
    ocupado = true;
    try {
      const cuerpo = { userId: u.id, ...cambiosDeRol(rol.value, comenta.checked) };
      const r = await pedir('POST', `/api/boards/${enc(boardId)}/board-memberships`, cuerpo);
      store.lote(() => { store.upsert('users', { ...store.estado.users.get(u.id), ...u }); if (r?.item) store.upsert('boardMemberships', r.item); });
      avisar(t('miembros.agregado', { nombre: nombreDe(u) }), { tipo: 'ok' });
      campo.value = '';
      pintarResultados();
      campo.focus();
    } catch (e) {
      falla(e);
    } finally {
      ocupado = false;
    }
  }

  async function invitar(email) {
    if (ocupado) return;
    ocupado = true;
    try {
      const cuerpo = { email, boardId, ...cambiosDeRol(rol.value, comenta.checked) };
      const r = await pedir('POST', '/api/x/invitations', cuerpo);
      store.lote(() => {
        for (const u of r?.included?.users ?? []) store.upsert('users', u);
        if (r?.item) store.upsert('boardMemberships', r.item);
      });
      avisar(t('miembros.invitado', { email }), { tipo: 'ok' });
      campo.value = '';
      pintarResultados();
      campo.focus();
    } catch (e) {
      falla(e);
    } finally {
      ocupado = false;
    }
  }

  function pintarResultados() {
    const q = campo.value.trim();
    const todos = candidatosTablero(store.estado, boardId, extra);
    const lista = q ? filtrarUsuarios(todos, q).slice(0, MAX_RESULTADOS) : [];
    const porCorreo = q ? todos.some((u) => u.email && u.email.toLowerCase() === q.toLowerCase()) : false;
    const filas = lista.map((u) => h('li', {}, h('button', { type: 'button', class: 'compartir__resultado',
      'aria-label': t('miembros.agregarA', { nombre: nombreDe(u) }), onClick: () => sumarA(u) },
    avatar(u, { tamano: 'chico' }),
    h('span', { class: 'compartir__datos' }, h('strong', {}, nombreDe(u)), u.username ? h('span', {}, `@${u.username}`) : null),
    icono('plus'))));
    if (esEmail(q) && !porCorreo) {
      filas.push(h('li', {}, h('button', { type: 'button', class: 'compartir__resultado compartir__resultado--invitar', onClick: () => invitar(q.toLowerCase()) },
        icono('mail'), h('span', { class: 'compartir__datos' }, h('strong', {}, t('miembros.invitar', { email: q }))), icono('plus'))));
    }
    resultados.replaceChildren(...filas);
    if (q && !filas.length) resultados.append(h('li', { class: 'compartir__nada' }, t('miembros.sinCoincidencias')));
  }
  campo.addEventListener('input', pintarResultados);
  // ↓ desde el campo baja a los resultados; ↑/↓ los recorren.
  formAlta.addEventListener('keydown', (e) => {
    const botones = [...resultados.querySelectorAll('button')];
    const i = botones.indexOf(document.activeElement);
    let destino = null;
    if (e.key === 'ArrowDown') destino = i < 0 ? botones[0] : botones[Math.min(i + 1, botones.length - 1)];
    else if (e.key === 'ArrowUp' && i >= 0) destino = i === 0 ? campo : botones[i - 1];
    if (destino) { e.preventDefault(); destino.focus(); }
  });

  // ----- lista de miembros -----
  const titulo = h('h3', { class: 'compartir__subtitulo' });
  const lista = h('ul', { class: 'compartir__miembros', role: 'list' });
  const salir = h('button', { type: 'button', class: 'boton boton--peligro compartir__salir', onClick: () => salirDelTablero() },
    icono('log-out'), t('miembros.salir'));
  const error = h('p', { class: 'campo__error', role: 'alert', hidden: true });

  async function cambiarRol(m, u, nuevoRol, puedeComentar) {
    const cambios = cambiosDeRol(nuevoRol, puedeComentar);
    try {
      const r = await store.optimista('boardMemberships', m.id, cambios,
        pedir('PATCH', `/api/board-memberships/${enc(m.id)}`, cambios));
      if (r?.item) store.upsert('boardMemberships', { ...store.estado.boardMemberships.get(m.id), ...r.item });
    } catch (e) {
      falla(e);
    }
  }

  async function quitarA(m, u) {
    if (!await confirmar(t('miembros.confirmarQuitar', { nombre: nombreDe(u), tablero: tablero()?.name ?? '' }),
      { peligro: true, titulo: t('miembros.quitarTitulo'), aceptar: t('miembros.quitar') })) return;
    try {
      await pedir('DELETE', `/api/board-memberships/${enc(m.id)}`);
      store.quitar('boardMemberships', m.id);
      avisar(t('miembros.quitado', { nombre: nombreDe(u) }), { tipo: 'ok' });
    } catch (e) {
      falla(e);
    }
  }

  async function salirDelTablero() {
    const m = miMembresia();
    if (!m) return;
    if (!await confirmar(t('miembros.confirmarSalir', { tablero: tablero()?.name ?? '' }),
      { peligro: true, titulo: t('miembros.salirTitulo'), aceptar: t('miembros.salir') })) return;
    try {
      await pedir('DELETE', `/api/board-memberships/${enc(m.id)}`);
    } catch (e) {
      falla(e);
      return;
    }
    store.quitar('boardMemberships', m.id);
    avisar(t('miembros.saliste'), { tipo: 'ok' });
    modal.cerrar();
    if (!caps().ver) navegar('/');
  }

  function fila({ m, u }, administra) {
    const propia = u.id === usuario.id;
    const nombre = nombreDe(u);
    const datos = h('span', { class: 'compartir__datos' },
      h('strong', {}, nombre, propia ? h('span', { class: 'compartir__vos' }, ` (${t('miembros.vos')})`) : null),
      u.username ? h('span', {}, `@${u.username}`) : null);
    if (!administra) return h('li', { class: 'compartir__fila' }, avatar(u, { tamano: 'mediano' }), datos, h('span', { class: 'compartir__rol-texto' }, textoRol(m)));
    const sel = h('select', { class: 'compartir__rol', 'data-foco': `rol-${m.id}`, 'aria-label': t('miembros.rolDe', { nombre }),
      onChange: (e) => cambiarRol(m, u, e.target.value, m.canComment) },
    h('option', { value: 'editor', selected: m.role === 'editor' }, t('tablero.rol.editor')),
    h('option', { value: 'viewer', selected: m.role === 'viewer' }, t('tablero.rol.viewer')));
    sel.value = m.role;
    const comentar = m.role === 'viewer' ? h('label', { class: 'compartir__comenta' },
      h('input', { type: 'checkbox', checked: !!m.canComment, 'data-foco': `com-${m.id}`,
        onChange: (e) => cambiarRol(m, u, 'viewer', e.target.checked) }),
      t('tablero.puedeComentar')) : null;
    return h('li', { class: 'compartir__fila' }, avatar(u, { tamano: 'mediano' }), datos,
      h('span', { class: 'compartir__controles' }, sel, comentar,
        h('button', { type: 'button', class: 'boton-icono', 'data-foco': `quitar-${m.id}`, title: t('miembros.quitar'),
          'aria-label': t('miembros.quitarA', { nombre }), onClick: () => quitarA(m, u) }, icono('trash-2'))));
  }

  function pintarMiembros() {
    const c = caps();
    const miembros = miembrosDeTablero(store.estado, boardId);
    const foco = document.activeElement?.dataset?.foco ?? null;
    titulo.textContent = plural('miembros.n', miembros.length);
    lista.replaceChildren(...miembros.map((x) => fila(x, c.administrar)));
    if (!miembros.length) lista.append(h('li', { class: 'compartir__nada' }, t('miembros.sinMiembros')));
    if (foco) lista.querySelector(`[data-foco="${CSS.escape(foco)}"]`)?.focus();
    const agrega = puedeAgregarOtros(usuario, c);
    formAlta.hidden = !agrega;
    bloqueSumarme.hidden = agrega || !c.administrar || !!miMembresia();
    salir.hidden = !miMembresia();
    pintarComenta();
  }

  const cuerpo = h('div', { class: 'compartir' }, formAlta, bloqueSumarme, titulo, lista, error, h('div', { class: 'modal__acciones' }, salir));
  const modal = abrirModal({
    titulo: t('miembros.titulo', { nombre: tablero()?.name ?? '' }), contenido: cuerpo, ancho: 'grande',
    enfocar: puedeAgregarOtros(usuario, caps()) ? campo : null,
    alCerrar: () => { cerrado = true; desuscribir(); },
  });
  const desuscribir = store.suscribir(() => { if (!cerrado) { pintarMiembros(); pintarResultados(); } });
  pintarMiembros();
  pintarResultados();

  // Candidatos que el store todavía no conoce: todos los usuarios (admin/projectOwner) y los miembros de los demás
  // tableros del espacio. Llegan solos: se repinta al terminar.
  (async () => {
    const proyectoId = tablero()?.projectId;
    if (!caps().administrar || !proyectoId) return;
    const [usuarios] = await Promise.all([pedirUsuarios(usuario), cargarMiembrosDelEspacio(store, proyectoId).catch((e) => console.error(e))]);
    if (cerrado) return;
    extra = usuarios;
    pintarResultados();
  })();

  return { cerrar: () => modal.cerrar() };
}

// ---------- pestaña Miembros del espacio ----------

/** Firma de lo que pinta la pestaña, para que el espacio sólo la rearme cuando cambia algo. */
export function firmaMiembrosEspacio(estado, proyectoId, usuario) {
  return JSON.stringify([
    puedeAdministrarGerentes(estado, proyectoId, usuario),
    valores(estado, 'projectManagers').filter((pm) => pm.projectId === proyectoId).map((pm) => [pm.id, pm.userId, estado.users.get(pm.userId)?.name]),
    tablerosConMiembros(estado, proyectoId).map(({ board, miembros }) => [board.id, board.name,
      miembros.map(({ m, u }) => [m.id, u.name, m.role, m.canComment])]),
  ]);
}

async function quitarGerente(store, pm, usuario) {
  const u = store.estado.users.get(pm.userId);
  if (!await confirmar(t('miembros.confirmarQuitarGerente', { nombre: nombreDe(u) }),
    { peligro: true, titulo: t('miembros.quitarGerenteTitulo'), aceptar: t('miembros.quitar') })) return;
  try {
    await pedir('DELETE', `/api/project-managers/${enc(pm.id)}`);
  } catch (e) {
    falla(e);
    return;
  }
  store.quitar('projectManagers', pm.id);
  avisar(t('miembros.gerenteQuitado', { nombre: nombreDe(u) }), { tipo: 'ok' });
  if (pm.userId === usuario.id && usuario.role !== 'admin') navegar('/');
}

async function agregarGerente(store, proyectoId, u) {
  try {
    const r = await pedir('POST', `/api/projects/${enc(proyectoId)}/project-managers`, { userId: u.id });
    store.lote(() => { store.upsert('users', { ...store.estado.users.get(u.id), ...u }); if (r?.item) store.upsert('projectManagers', r.item); });
    avisar(t('miembros.gerenteAgregado', { nombre: nombreDe(u) }), { tipo: 'ok' });
  } catch (e) {
    falla(e);
  }
}

function abrirAgregarGerente(boton, { store, proyectoId, usuario }) {
  let extra = [];
  let selector = null;
  selector = abrirSelectorUsuarios(boton, {
    titulo: t('miembros.agregarGerente'),
    usuarios: () => candidatosGerente(store.estado, proyectoId, extra),
    marcados: () => new Set(),
    vacio: t('miembros.sinCandidatosGerente'),
    alAlternar: async (u) => { selector.cerrar(); await agregarGerente(store, proyectoId, u); },
  });
  pedirUsuarios(usuario).then((lista) => { extra = lista; selector.refrescar(); });
}

/**
 * Nodos de la pestaña Miembros: administradores del espacio y quién está en cada tablero.
 * `cargaTableros`: 'cargando' | 'listo' | 'error' (los miembros de cada tablero se piden aparte).
 */
export function seccionesMiembrosEspacio({ store, estado, proyectoId, usuario, cargaTableros = 'listo', tablerosConError = new Set(), reintentarTablero = null }) {
  const gerentes = valores(estado, 'projectManagers').filter((pm) => pm.projectId === proyectoId)
    .map((pm) => ({ pm, u: estado.users.get(pm.userId) ?? { id: pm.userId, name: '' } }));
  const administra = puedeAdministrarGerentes(estado, proyectoId, usuario);
  const proyecto = estado.projects.get(proyectoId);
  const privado = proyecto?.ownerProjectManagerId != null;
  const esManager = gerentes.some((g) => g.u.id === usuario.id);

  const filasGerentes = gerentes.map(({ pm, u }) => h('li', { class: 'personas__fila', 'data-clave': `g-${pm.id}` },
    avatar(u, { tamano: 'mediano' }),
    h('span', { class: 'personas__datos' }, h('strong', {}, nombreDe(u)), u.username ? h('span', {}, `@${u.username}`) : null),
    administra && gerentes.length > 1 ? h('button', { type: 'button', class: 'boton-icono personas__quitar', title: t('miembros.quitar'),
      'aria-label': t('miembros.quitarA', { nombre: nombreDe(u) }), onClick: () => quitarGerente(store, pm, usuario) }, icono('trash-2')) : null));

  const agregar = administra ? h('button', { type: 'button', class: 'boton espacio__agregar-gerente', 'aria-haspopup': 'dialog',
    onClick: (e) => abrirAgregarGerente(e.currentTarget, { store, proyectoId, usuario }) }, icono('plus'), t('miembros.agregarGerente')) : null;

  const tableros = tablerosConMiembros(estado, proyectoId);
  const bloques = tableros.map(({ board, miembros }) => {
    const caps = capacidades(estado, board.id, usuario);
    return h('li', { class: 'espacio__miembros-tablero', 'data-clave': `b-${board.id}` },
      h('div', { class: 'espacio__miembros-cabecera' },
        h('a', { class: 'espacio__miembros-nombre', href: `/boards/${enc(board.id)}` }, board.name),
        caps.ver ? h('button', { type: 'button', class: 'boton boton--chico', 'aria-label': t('miembros.compartirTablero', { nombre: board.name }),
          onClick: () => abrirCompartir({ store, boardId: board.id, usuario }) }, icono('users'), t('miembros.compartir')) : null),
      miembros.length
        ? h('ul', { class: 'espacio__miembros-lista', role: 'list' }, miembros.map(({ m, u }) => h('li', { class: 'espacio__miembro' },
          avatar(u, { tamano: 'chico' }), h('span', {}, h('strong', {}, nombreDe(u)), ` · ${textoRol(m)}`))))
        : tablerosConError.has(board.id)
          ? h('p', { class: 'seccion__nota', role: 'alert' }, icono('triangle-alert'), t('miembros.errorTablero'),
            reintentarTablero ? h('button', { type: 'button', class: 'boton boton--chico', onClick: () => reintentarTablero(board.id) }, t('accion.reintentar')) : null)
          : h('p', { class: 'seccion__nota' }, cargaTableros === 'cargando' ? t('miembros.cargando') : t('miembros.sinMiembros')));
  });

  return [
    h('h2', { class: 'seccion__titulo' }, t('espacio.administradores')),
    h('p', { class: 'seccion__texto' }, t('espacio.administradoresTexto')),
    h('ul', { class: 'personas', role: 'list' }, filasGerentes),
    agregar,
    privado && esManager ? h('p', { class: 'seccion__nota' }, icono('lock'), t('miembros.espacioPrivado')) : null,
    h('h2', { class: 'seccion__titulo espacio__subseccion' }, t('miembros.quienEnCada')),
    h('p', { class: 'seccion__texto' }, t('miembros.quienEnCadaTexto')),
    tableros.length ? h('ul', { class: 'espacio__miembros', role: 'list' }, bloques) : h('p', { class: 'seccion__nota' }, t('espacio.sinTableros')),
  ];
}
