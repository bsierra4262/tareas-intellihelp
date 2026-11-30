// Comentarios y actividad de la tarjeta. Arriba, el editor de la Task 9 (Markdown, @menciones, borrador por
// tarjeta con claveBorrador(…, 'comentario')); abajo, los comentarios más nuevos primero, de a 50 con "Cargar más"
// (GET /api/cards/:id/comments?beforeId=). Cada uno se puede editar (sólo su autor, como el servidor) y borrar (su
// autor, o un manager del proyecto); "(editado)" si cambió después de creado.
// "Mostrar detalles" mezcla por fecha las acciones de la tarjeta (actividad.js). Todo queda en el store (`comments`,
// `actions`): lo que llega por /changes de otros aparece solo.
import { h, icono, reconciliar } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { renderizarMarkdown } from '../../nucleo/markdown.js';
import { claveBorrador, leerBorradorCompleto } from '../../nucleo/borradores.js';
import { crearEditor } from '../../componentes/editor_markdown.js';
import { avatar } from '../../componentes/avatar.js';
import { confirmar } from '../../componentes/confirmar.js';
import { miembrosTablero } from './miembros.js';
import { mezclarActividad, accionesDeTarjeta, fechaActividad, filaAccion } from './actividad.js';
import DOMPurify from '../../../vendor/dompurify-3.2.4/purify.es.js';
import { marked } from '../../../vendor/marked-15.0.7/marked.esm.js';

const enc = encodeURIComponent;
const PAGINA = 50; // la del servidor
const valores = (estado, tipo) => (estado?.[tipo] ? [...estado[tipo].values()] : []);
const nombreDe = (u) => u?.name || u?.username || '';

let conDetalles = false; // "Mostrar detalles" se recuerda mientras dure la pestaña

/** ¿Se editó? updatedAt posterior a createdAt (más de un segundo, por el redondeo). */
export function fueEditado(comentario) {
  if (!comentario?.updatedAt || !comentario.createdAt) return false;
  return Date.parse(comentario.updatedAt) - Date.parse(comentario.createdAt) > 1000;
}

export function comentariosDeTarjeta(estado, cardId) {
  return valores(estado, 'comments').filter((c) => String(c.cardId) === String(cardId));
}

/** Suma `delta` a commentsTotal de la tarjeta (el servidor no manda cardUpdate por eso). */
function contar(store, cardId, delta) {
  const card = store.estado.cards.get(cardId);
  if (card) store.upsert('cards', { ...card, commentsTotal: Math.max(0, (card.commentsTotal ?? 0) + delta) });
}

/**
 * La sección Actividad. Devuelve {el, pintar(estado, card, caps), destruir()}.
 */
export function crearComentarios(ctx) {
  const { store, cardId, usuario } = ctx;
  const clave = claveBorrador(usuario.id, cardId, 'comentario');
  let caps = { comentar: false, administrar: false };
  let destruido = false;
  let editorNuevo = null;
  const editores = new Map(); // commentId → editor abierto
  const filas = new WeakMap(); // li → {clave, firma}
  // Páginas: null = sin pedir todavía; `mas` = la última página vino llena.
  const paginas = { comentarios: { pedida: false, mas: false, cargando: false, error: false }, acciones: { pedida: false, mas: false, cargando: false, error: false } };

  const detalles = h('button', { type: 'button', class: 'boton boton--chico', 'aria-pressed': 'false', onClick: () => alternarDetalles() });
  const cabecera = h('div', { class: 'detalle__seccion-cabecera' },
    h('span', { class: 'detalle__seccion-icono' }, icono('message-square')),
    h('h3', { class: 'detalle__seccion-titulo' }, t('actividad.titulo')), detalles);
  const nuevo = h('div', { class: 'comentario-nuevo' });
  const lista = h('ul', { class: 'actividad', role: 'list' });
  const estadoCarga = h('p', { class: 'actividad__estado', role: 'status' });
  const mas = h('button', { type: 'button', class: 'boton boton--chico actividad__mas', hidden: true, onClick: () => cargarMas() }, t('actividad.cargarMas'));
  const el = h('section', { class: 'detalle__seccion actividad-seccion', 'aria-label': t('actividad.titulo') }, cabecera, nuevo, lista, estadoCarga, mas);

  // ---------- carga ----------
  async function pedirPagina(tipo) {
    const p = paginas[tipo];
    if (p.cargando) return;
    p.cargando = true;
    p.error = false;
    pintarLista();
    const ruta = tipo === 'comentarios' ? 'comments' : 'actions';
    const deTarjeta = tipo === 'comentarios' ? comentariosDeTarjeta(store.estado, cardId) : accionesDeTarjeta(store.estado, cardId);
    // beforeId: el más viejo que ya hay (sólo si ya se pidió una página; antes, lo del store puede estar salteado).
    const ids = deTarjeta.filter((x) => /^\d+$/.test(String(x.id))).map((x) => BigInt(x.id));
    const masViejo = p.pedida && ids.length ? ids.reduce((a, b) => (b < a ? b : a)) : null;
    try {
      const r = await pedir('GET', `/api/cards/${enc(cardId)}/${ruta}${masViejo != null ? `?beforeId=${masViejo}` : ''}`);
      if (destruido) return;
      store.aplicar(r, tipo === 'comentarios' ? 'comments' : 'actions');
      p.pedida = true;
      p.mas = (r?.items?.length ?? 0) >= PAGINA;
    } catch (e) {
      if (destruido) return;
      console.error(e);
      p.error = true;
    } finally {
      p.cargando = false;
      if (!destruido) pintarLista();
    }
  }

  function cargarMas() {
    const foco = document.activeElement === mas;
    const pedidos = [];
    if (paginas.comentarios.mas || paginas.comentarios.error) pedidos.push(pedirPagina('comentarios'));
    if (conDetalles && (paginas.acciones.mas || paginas.acciones.error)) pedidos.push(pedirPagina('acciones'));
    Promise.all(pedidos).then(() => { if (foco && !mas.hidden) mas.focus(); });
  }

  function alternarDetalles() {
    conDetalles = !conDetalles;
    if (conDetalles && !paginas.acciones.pedida) pedirPagina('acciones');
    pintarLista();
  }

  // ---------- nuevo comentario ----------
  function pintarNuevo() {
    if (!caps.comentar) {
      if (editorNuevo) cerrarNuevo(false);
      nuevo.replaceChildren();
      nuevo.hidden = true;
      return;
    }
    nuevo.hidden = false;
    if (editorNuevo) return;
    const borrador = leerBorradorCompleto(clave);
    const yo = store.estado.users.get(String(usuario.id)) ?? usuario;
    const abrir = h('button', { type: 'button', class: ['comentario-nuevo__abrir', borrador && 'comentario-nuevo__abrir--borrador'],
      onClick: () => abrirNuevo() }, borrador ? t('comentarios.hayBorrador') : t('comentarios.escribir'));
    const conFoco = nuevo.contains(document.activeElement);
    nuevo.replaceChildren(h('span', { class: 'actividad__avatar' }, avatar(yo, { tamano: 'chico' })), abrir);
    if (conFoco) abrir.focus();
  }

  function abrirNuevo() {
    if (editorNuevo || !caps.comentar) return;
    const borrador = leerBorradorCompleto(clave)?.texto ?? '';
    editorNuevo = crearEditor({
      valor: borrador,
      original: '',
      usuarios: () => miembrosTablero(store.estado, ctx.boardId()),
      claveBorrador: clave,
      etiqueta: t('comentarios.etiqueta'),
      placeholder: t('comentarios.placeholder'),
      textoGuardar: t('comentarios.enviar'),
      alGuardar: async (texto) => {
        if (!texto.trim()) { editorNuevo?.enfocar(); return; }
        try {
          const r = await pedir('POST', `/api/cards/${enc(cardId)}/comments`, { text: texto });
          // Si el eco del feed llegó antes que esta respuesta, ya se contó (cambios.js): no se suma dos veces.
          const yaEstaba = r?.item?.id != null && store.estado.comments.has(String(r.item.id));
          store.lote(() => {
            store.aplicar(r, 'comments');
            if (!yaEstaba) contar(store, cardId, 1);
          });
        } catch (e) {
          ctx.error(e);
          throw e;
        }
        // Se cierra después de que el editor da por guardado el texto (si no, al destruirse lo anota como borrador).
        setTimeout(() => { if (!destruido) cerrarNuevo(true); }, 0);
      },
      alCancelar: () => cerrarNuevo(true),
    });
    const yo = store.estado.users.get(String(usuario.id)) ?? usuario;
    nuevo.replaceChildren(h('span', { class: 'actividad__avatar' }, avatar(yo, { tamano: 'chico' })), editorNuevo.el);
    editorNuevo.enfocar();
  }

  function cerrarNuevo(enfocar) {
    editorNuevo?.destruir();
    editorNuevo = null;
    pintarNuevo();
    if (enfocar) nuevo.querySelector('button')?.focus();
  }

  // ---------- un comentario ----------
  function puedeEditar(c) {
    return caps.comentar && String(c.userId) === String(usuario.id);
  }
  function puedeBorrar(c) {
    return caps.administrar || puedeEditar(c);
  }

  function filaComentario(c) {
    const autor = c.userId != null ? store.estado.users.get(String(c.userId)) : null;
    const nombre = nombreDe(autor) || t('actividad.alguien');
    const cuerpo = h('div', { class: 'comentario__cuerpo' });
    const md = h('div', { class: 'md comentario__texto' });
    md.append(renderizarMarkdown(c.text ?? '', { DOMPurify, marked }));
    cuerpo.append(md);
    const acciones = h('div', { class: 'comentario__acciones' });
    if (puedeEditar(c)) {
      acciones.append(h('button', { type: 'button', class: 'boton-texto comentario__editar', 'aria-label': t('comentarios.editarDe'),
        onClick: () => editar(c.id) }, t('comentarios.editar')));
    }
    if (puedeBorrar(c)) {
      acciones.append(h('button', { type: 'button', class: 'boton-texto comentario__borrar', onClick: () => borrar(c.id) }, t('comentarios.borrar')));
    }
    acciones.hidden = !acciones.childElementCount;
    return h('li', { class: 'actividad__item comentario', 'data-comment-id': c.id },
      h('span', { class: 'actividad__avatar' }, avatar(autor ?? { id: c.userId, name: nombre }, { tamano: 'chico' })),
      h('div', { class: 'comentario__caja' },
        h('p', { class: 'comentario__cabecera' }, h('strong', { class: 'actividad__autor' }, nombre), ' ', fechaActividad(c.createdAt),
          fueEditado(c) ? h('span', { class: 'comentario__editado', title: t('comentarios.editado') }, ` ${t('comentarios.editado')}`) : null),
        cuerpo, acciones));
  }

  function editar(id) {
    const c = store.estado.comments.get(String(id));
    if (!c || editores.has(c.id) || !puedeEditar(c)) return;
    const li = lista.querySelector(`[data-comment-id="${CSS.escape(String(c.id))}"]`);
    const cuerpo = li?.querySelector('.comentario__cuerpo');
    if (!cuerpo) return;
    const claveEd = claveBorrador(usuario.id, cardId, `comentario-${c.id}`);
    const borrador = leerBorradorCompleto(claveEd)?.texto;
    const cerrar = () => {
      editores.get(c.id)?.destruir();
      editores.delete(c.id);
      const elLi = lista.querySelector(`[data-comment-id="${CSS.escape(String(c.id))}"]`);
      if (elLi) filas.delete(elLi);
      pintarLista();
      lista.querySelector(`[data-comment-id="${CSS.escape(String(c.id))}"] .comentario__editar`)?.focus();
    };
    const editor = crearEditor({
      valor: borrador ?? c.text ?? '',
      original: c.text ?? '',
      usuarios: () => miembrosTablero(store.estado, ctx.boardId()),
      claveBorrador: claveEd,
      etiqueta: t('comentarios.editarDe'),
      placeholder: t('comentarios.placeholder'),
      alGuardar: async (texto) => {
        if (!texto.trim()) { editor.enfocar(); return; }
        if (texto !== (store.estado.comments.get(String(c.id))?.text ?? '')) {
          try {
            // Sin updatedAt local: "(editado)" sale sólo de las fechas del servidor.
            const r = await store.optimista('comments', c.id, { text: texto },
              pedir('PATCH', `/api/comments/${enc(c.id)}`, { text: texto }));
            if (r?.item) store.upsert('comments', r.item);
          } catch (e) {
            ctx.error(e);
            throw e;
          }
        }
        setTimeout(() => { if (!destruido) cerrar(); }, 0); // ídem: después de que el editor lo da por guardado
      },
      alCancelar: () => cerrar(),
    });
    editores.set(c.id, editor);
    li.querySelector('.comentario__acciones').hidden = true;
    cuerpo.replaceChildren(editor.el);
    editor.enfocar();
  }

  async function borrar(id) {
    const c = store.estado.comments.get(String(id));
    if (!c) return;
    const ok = await confirmar(t('comentarios.confirmarBorrar'), { peligro: true, aceptar: t('accion.borrar') });
    if (!ok || destruido) return;
    const li = lista.querySelector(`[data-comment-id="${CSS.escape(String(c.id))}"]`);
    const vecina = li?.nextElementSibling ?? li?.previousElementSibling;
    store.lote(() => {
      store.quitar('comments', c.id);
      contar(store, cardId, -1);
    });
    requestAnimationFrame(() => (vecina?.querySelector('button') ?? nuevo.querySelector('button') ?? detalles).focus());
    try {
      await pedir('DELETE', `/api/comments/${enc(c.id)}`);
      avisar(t('comentarios.borrado'), { tipo: 'ok' });
    } catch (e) {
      if (e?.status === 404) return;
      store.lote(() => {
        store.upsert('comments', c);
        contar(store, cardId, 1);
      });
      console.error(e);
      ctx.error(e);
    }
  }

  // ---------- lista ----------
  function pintarLista() {
    if (destruido) return;
    const estado = store.estado;
    detalles.setAttribute('aria-pressed', String(conDetalles));
    detalles.textContent = conDetalles ? t('actividad.ocultarDetalles') : t('actividad.mostrarDetalles');
    const items = mezclarActividad(comentariosDeTarjeta(estado, cardId), conDetalles ? accionesDeTarjeta(estado, cardId) : null,
      { masComentarios: paginas.comentarios.mas, masAcciones: paginas.acciones.mas });
    reconciliar(lista, items, (x) => `${x.clase}:${x.item.id}`, (x) => {
      const li = x.clase === 'comentario' ? filaComentario(x.item) : filaAccion(x.item, estado);
      filas.set(li, firmaDe(x));
      return li;
    }, (li, x) => {
      if (x.clase === 'comentario' && editores.has(x.item.id)) return;
      const f = firmaDe(x);
      if (filas.get(li) === f) return;
      const nueva = x.clase === 'comentario' ? filaComentario(x.item) : filaAccion(x.item, estado);
      const foco = li.contains(document.activeElement) ? [...document.activeElement.classList].at(-1) : null;
      li.replaceChildren(...nueva.childNodes);
      li.className = nueva.className;
      filas.set(li, f);
      if (foco) li.querySelector(`.${CSS.escape(foco)}`)?.focus();
    });
    const cargando = paginas.comentarios.cargando || (conDetalles && paginas.acciones.cargando);
    const error = paginas.comentarios.error || (conDetalles && paginas.acciones.error);
    const primera = !paginas.comentarios.pedida && !paginas.comentarios.error;
    estadoCarga.hidden = !(cargando || error || (!items.length && !primera));
    estadoCarga.classList.toggle('actividad__estado--error', error && !cargando);
    estadoCarga.textContent = cargando ? t('actividad.cargando') : error ? t('actividad.errorCarga') : items.length ? '' : t('actividad.sinActividad');
    mas.hidden = cargando || !(paginas.comentarios.mas || (conDetalles && paginas.acciones.mas) || error);
    mas.textContent = error ? t('accion.reintentar') : t('actividad.cargarMas');
  }

  function firmaDe(x) {
    const it = x.item;
    const autor = store.estado.users.get(String(it.userId));
    const base = [it.id, it.createdAt, autor?.name, autor?.avatar?.url];
    if (x.clase === 'comentario') return JSON.stringify([...base, it.text, it.updatedAt, puedeEditar(it), puedeBorrar(it)]);
    return JSON.stringify([...base, it.type, it.data]);
  }

  function pintar(estado, card, nuevasCaps) {
    caps = nuevasCaps;
    pintarNuevo();
    pintarLista();
  }

  pedirPagina('comentarios');
  if (conDetalles) pedirPagina('acciones');

  return {
    el,
    pintar,
    destruir() {
      destruido = true;
      editorNuevo?.destruir();
      editorNuevo = null;
      for (const ed of editores.values()) ed.destruir();
      editores.clear();
    },
  };
}
