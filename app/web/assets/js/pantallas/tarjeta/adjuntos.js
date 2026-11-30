// Adjuntos de la tarjeta: archivos (POST /api/cards/:id/attachments multipart, con barra de progreso) y enlaces
// (el mismo POST en JSON {type:'link', url, name}). Se sube con el botón, arrastrando archivos sobre la tarjeta o
// pegando una imagen (Ctrl+V). Las imágenes tienen miniatura, se ven en un visor con flechas y pueden ser la portada
// (PATCH /api/cards/:id {coverAttachmentId}). Las URL (archivo, miniaturas, favicon) se usan tal cual las da la API
// (ruling P25): las sirve PHP con la cookie y verifica el permiso; SVG, HTML y lo que no sea seguro se descarga.
// Lo puro (nombreParaSubir, tamanoLegible, megas, dominioDe, motivoError, imagenesDeTarjeta) se prueba en node.
// `ctx.maxSubida` (del arranque: el límite efectivo del servidor) corta antes de subir un archivo de más.
import { h, icono, reconciliar, urlSegura } from '../../nucleo/dom.js';
import { t, idioma } from '../../nucleo/i18n.js';
import { pedir, subir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { abrirMenu } from '../../componentes/menu.js';
import { abrirModal } from '../../componentes/modal.js';
import { abrirPopover } from '../../componentes/popover.js';
import { confirmar } from '../../componentes/confirmar.js';
import { editarEnLugar, mensajeError } from '../tablero/lista.js';

const enc = encodeURIComponent;
const valores = (estado, tipo) => (estado?.[tipo] ? [...estado[tipo].values()] : []);
export const MAX_NOMBRE = 128; // name de Planka
const MAX_URL = 2048;

// ---------------------------------------------------------------------------------------------------------------
// Puro

/** Nombre del adjunto para un archivo: hasta 128 caracteres sin perder la extensión; vacío → `respaldo`. */
export function nombreParaSubir(nombre, respaldo = 'archivo') {
  const limpio = String(nombre ?? '').replace(/[\u0000-\u001f]/g, '').trim() || respaldo;
  if (limpio.length <= MAX_NOMBRE) return limpio;
  const punto = limpio.lastIndexOf('.');
  const ext = punto > 0 && limpio.length - punto <= 16 ? limpio.slice(punto) : '';
  return limpio.slice(0, MAX_NOMBRE - ext.length - 1).trimEnd() + '…' + ext;
}

/** "820 B", "1,2 MB" (con el formato del idioma). */
export function tamanoLegible(bytes, lengua = idioma()) {
  const n = bytes == null || bytes === '' ? Number.NaN : Number(bytes);
  if (!Number.isFinite(n) || n < 0) return '';
  const unidades = ['B', 'KB', 'MB', 'GB'];
  let v = n;
  let i = 0;
  while (v >= 1024 && i < unidades.length - 1) { v /= 1024; i++; }
  const fmt = new Intl.NumberFormat(lengua === 'en' ? 'en-US' : 'es-AR', { maximumFractionDigits: i === 0 || v >= 100 ? 0 : 1 });
  return `${fmt.format(v)} ${unidades[i]}`;
}

/** Dominio de una URL sin "www." ('' si no es una URL). */
export function dominioDe(url) {
  try { return new URL(url).hostname.replace(/^www\./i, ''); } catch { return ''; }
}

/** ¿URL http(s) con host? (lo mismo que exige el servidor). */
export function esUrlHttp(valor) {
  const v = String(valor ?? '').trim();
  if (!/^https?:\/\/[^\s/?#]+([/?#]\S*)?$/i.test(v) || v.length > MAX_URL) return false;
  return dominioDe(v) !== '';
}

/** Megabytes con un decimal sólo si hace falta ("25", "2,5"), con el formato del idioma. */
export function megas(bytes, lengua = idioma()) {
  return new Intl.NumberFormat(lengua === 'en' ? 'en-US' : 'es-AR', { maximumFractionDigits: 1 }).format(Number(bytes) / 1048576);
}

/**
 * Por qué no se pudo subir, para el aviso, siempre traducido (nunca el texto del servidor): el límite de tamaño
 * (422 "Upload limit of N bytes exceeded" o 413 del servidor web), un tipo de archivo rechazado, o el error común.
 */
export function motivoError(e, tr = t, lengua = idioma()) {
  const m = /Upload limit of (\d+) bytes/i.exec(e?.message ?? '');
  if (m) return tr('adjuntos.muyGrandeMb', { mb: megas(m[1], lengua) });
  if (e?.status === 413) return tr('adjuntos.muyGrande');
  if (e?.status === 422 && /\b(type|image|mime)\b/i.test(e.message ?? '')) return tr('adjuntos.tipoNoPermitido');
  if (e?.status === 400 || e?.status === 422) return tr('adjuntos.noSePudo');
  return mensajeError(e);
}

/** ¿El adjunto es una imagen con miniaturas? */
export function esImagen(a) {
  return a?.type === 'file' && !!a.data?.thumbnailUrls;
}

/** Adjuntos de la tarjeta, más nuevos primero (como Planka). */
export function adjuntosDeTarjeta(estado, cardId) {
  return valores(estado, 'attachments').filter((a) => String(a.cardId) === String(cardId))
    .sort((a, b) => String(b.createdAt ?? '').localeCompare(String(a.createdAt ?? '')) || String(b.id).localeCompare(String(a.id)));
}

/** Las imágenes de la tarjeta, en el orden de la lista (el visor recorre éstas). */
export function imagenesDeTarjeta(estado, cardId) {
  return adjuntosDeTarjeta(estado, cardId).filter(esImagen);
}

const urlDe = (a, atributo = 'href') => {
  const u = a?.data?.url;
  return u && urlSegura(u, atributo) ? u : null;
};
const miniaturaDe = (a) => {
  const u = a?.data?.thumbnailUrls?.outside360 ?? a?.data?.thumbnailUrls?.outside720;
  return u && urlSegura(u, 'src') ? u : null;
};
const extensionDe = (a) => {
  const m = /\.([a-z0-9]{1,5})$/i.exec(a?.name ?? '') ?? /\.([a-z0-9]{1,5})(?:$|[?#])/i.exec(a?.data?.url ?? '');
  return m ? m[1].toUpperCase() : '';
};

// ---------------------------------------------------------------------------------------------------------------
// Escrituras

/** Sube un archivo como adjunto, con una fila de progreso en `subidas`. */
async function subirArchivo(ctx, archivo, subidas) {
  const { store, cardId } = ctx;
  const name = nombreParaSubir(archivo.name);
  const max = ctx.maxSubida;
  if (max > 0 && archivo.size > max) { // ni se manda: el servidor lo rechazaría después de subirlo entero
    avisar(t('adjuntos.noSubio', { nombre: name, motivo: t('adjuntos.muyGrandeMb', { mb: megas(max) }) }), { tipo: 'error', ms: 10000 });
    return;
  }
  const relleno = h('div', { class: 'adjunto-subida__relleno' });
  const barra = h('div', { class: 'adjunto-subida__barra', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100',
    'aria-valuenow': '0', 'aria-label': t('adjuntos.subiendo', { nombre: name }) }, relleno);
  const fila = h('li', { class: 'adjunto-subida' }, h('span', { class: 'adjunto-subida__nombre' }, name), barra);
  subidas.append(fila);
  const progreso = (f) => {
    const p = Math.round(f * 100);
    relleno.style.setProperty('--progreso', `${p}%`);
    barra.setAttribute('aria-valuenow', String(p));
  };
  const datos = new FormData();
  datos.append('type', 'file');
  datos.append('name', name);
  datos.append('file', archivo, archivo.name || name);
  try {
    const r = await subir(`/api/cards/${enc(cardId)}/attachments`, datos, progreso);
    store.lote(() => {
      store.aplicar(r, 'attachments');
      // El servidor hace portada a la primera imagen de una tarjeta sin portada (y lo avisa por /changes).
      const card = store.estado.cards.get(cardId);
      if (card && card.coverAttachmentId == null && esImagen(r?.item)) store.upsert('cards', { ...card, coverAttachmentId: String(r.item.id) });
    });
    avisar(t('adjuntos.subido', { nombre: name }), { tipo: 'ok' });
  } catch (e) {
    console.error(e);
    avisar(t('adjuntos.noSubio', { nombre: name, motivo: motivoError(e) }), { tipo: 'error', ms: 10000 });
  } finally {
    fila.remove();
  }
}

/** Sube los archivos de a uno (cada uno con su barra). Sólo quien edita. */
export async function subirArchivos(ctx, archivos, subidas) {
  if (!ctx.caps().editar) return;
  for (const archivo of archivos) await subirArchivo(ctx, archivo, subidas);
}

async function renombrar(ctx, a, name) {
  const { store } = ctx;
  try {
    const r = await store.optimista('attachments', a.id, { name }, pedir('PATCH', `/api/attachments/${enc(a.id)}`, { name }));
    if (r?.item) store.upsert('attachments', r.item);
  } catch (e) {
    console.error(e);
    ctx.error(e);
  }
}

async function borrar(ctx, a) {
  const { store, cardId } = ctx;
  const card = store.estado.cards.get(cardId);
  const eraPortada = card && String(card.coverAttachmentId) === String(a.id);
  store.lote(() => {
    store.quitar('attachments', a.id);
    if (eraPortada) store.upsert('cards', { ...card, coverAttachmentId: null });
  });
  try {
    await pedir('DELETE', `/api/attachments/${enc(a.id)}`);
  } catch (e) {
    if (e?.status === 404) return;
    store.lote(() => {
      store.upsert('attachments', a);
      const ahora = store.estado.cards.get(cardId);
      if (eraPortada && ahora) store.upsert('cards', { ...ahora, coverAttachmentId: a.id });
    });
    console.error(e);
    ctx.error(e);
  }
}

function descargar(a) {
  const url = urlDe(a);
  if (!url) return;
  const enlace = h('a', { href: url, download: a.data?.filename ?? a.name ?? '', rel: 'noopener' });
  document.body.append(enlace);
  enlace.click();
  enlace.remove();
}

// ---------------------------------------------------------------------------------------------------------------
// Agregar (popover)

/** Popover "Agregar un adjunto": elegir archivos o adjuntar un enlace. */
export function abrirAgregarAdjunto(ancla, ctx, subidas) {
  const { store, cardId } = ctx;
  const archivos = h('input', { type: 'file', multiple: true, class: 'solo-lectores', tabIndex: -1, 'aria-hidden': 'true',
    onChange: () => {
      const lista = [...archivos.files];
      pop.cerrar();
      subirArchivos(ctx, lista, subidas).catch((e) => console.error(e));
    } });
  const elegir = h('button', { type: 'button', class: 'boton boton--primario boton--chico adjuntos__elegir', onClick: () => archivos.click() },
    icono('upload'), t('adjuntos.elegir'));
  const url = h('input', { type: 'url', class: 'selector__campo', maxLength: MAX_URL, required: true, autocomplete: 'off',
    placeholder: 'https://', inputMode: 'url', spellcheck: false });
  const nombre = h('input', { type: 'text', class: 'selector__campo', maxLength: MAX_NOMBRE, autocomplete: 'off' });
  const error = h('p', { class: 'selector__error', role: 'alert', hidden: true });
  const adjuntar = h('button', { type: 'submit', class: 'boton boton--chico' }, t('adjuntos.adjuntarEnlace'));
  const form = h('form', { class: 'selector selector__form', noValidate: true, onSubmit: async (e) => {
    e.preventDefault();
    const direccion = url.value.trim();
    if (!esUrlHttp(direccion)) {
      error.textContent = t('adjuntos.urlInvalida');
      error.hidden = false;
      url.setAttribute('aria-invalid', 'true');
      url.focus();
      return;
    }
    const name = nombre.value.replace(/\s+/g, ' ').trim() || nombreParaSubir(direccion);
    adjuntar.disabled = true;
    try {
      const r = await pedir('POST', `/api/cards/${enc(cardId)}/attachments`, { type: 'link', url: direccion, name });
      store.aplicar(r, 'attachments');
      pop.cerrar();
    } catch (err) {
      console.error(err);
      error.textContent = motivoError(err);
      error.hidden = false;
      adjuntar.disabled = false;
    }
  } },
  h('label', { class: 'selector__etiqueta' }, t('adjuntos.url'), url),
  h('label', { class: 'selector__etiqueta' }, t('adjuntos.nombreEnlace'), nombre),
  error,
  h('div', { class: 'selector__botones' }, adjuntar));
  url.addEventListener('input', () => { error.hidden = true; url.removeAttribute('aria-invalid'); });
  const panel = h('div', { class: 'selector adjuntos__agregar' },
    h('p', { class: 'selector__titulo' }, t('adjuntos.agregar')),
    h('p', { class: 'selector__etiqueta' }, t('adjuntos.subirArchivo')), elegir, archivos,
    h('p', { class: 'adjuntos__ayuda' }, t('adjuntos.ayudaArrastrar')),
    h('hr', { class: 'adjuntos__separador' }),
    h('p', { class: 'selector__etiqueta' }, t('adjuntos.enlace')), form);
  const pop = abrirPopover(ancla, panel, { etiqueta: t('adjuntos.agregar'), clase: 'popover--selector' });
  elegir.focus();
}

// ---------------------------------------------------------------------------------------------------------------
// Visor de imágenes

/** Modal con la imagen en grande; ←/→ (o las flechas) recorren las imágenes de la tarjeta. */
export function abrirVisor(ctx, attachmentId) {
  const { store, cardId } = ctx;
  let id = String(attachmentId);
  const img = h('img', { class: 'visor__imagen', alt: '', decoding: 'async' });
  const pie = h('figcaption', { class: 'visor__pie' });
  const anterior = h('button', { type: 'button', class: 'boton-icono visor__flecha visor__flecha--anterior', 'aria-label': t('adjuntos.anterior'),
    title: t('adjuntos.anterior'), 'aria-keyshortcuts': 'ArrowLeft', onClick: () => mover(-1) }, icono('chevron-left'));
  const siguiente = h('button', { type: 'button', class: 'boton-icono visor__flecha visor__flecha--siguiente', 'aria-label': t('adjuntos.siguiente'),
    title: t('adjuntos.siguiente'), 'aria-keyshortcuts': 'ArrowRight', onClick: () => mover(1) }, icono('chevron-right'));
  const posicion = h('p', { class: 'visor__posicion', 'aria-live': 'polite' });
  const titulo = h('span', {});
  const contenido = h('figure', { class: 'visor' }, h('div', { class: 'visor__marco' }, anterior, img, siguiente), pie, posicion);

  function pintar() {
    const imagenes = imagenesDeTarjeta(store.estado, cardId);
    let i = imagenes.findIndex((x) => String(x.id) === id);
    if (i < 0) { modal?.cerrar(); return; }
    const a = imagenes[i];
    const src = urlDe(a, 'src') ?? miniaturaDe(a);
    if (src && img.getAttribute('src') !== src) img.src = src;
    img.alt = a.name ?? '';
    titulo.textContent = a.name ?? '';
    const original = urlDe(a);
    pie.replaceChildren(original
      ? h('a', { href: original, target: '_blank', rel: 'noopener noreferrer', class: 'visor__original' }, icono('external-link'), t('adjuntos.abrirOriginal'))
      : '');
    const varias = imagenes.length > 1;
    anterior.hidden = !varias;
    siguiente.hidden = !varias;
    posicion.hidden = !varias;
    posicion.textContent = t('adjuntos.posicion', { i: i + 1, n: imagenes.length });
  }

  function mover(delta) {
    const imagenes = imagenesDeTarjeta(store.estado, cardId);
    const i = imagenes.findIndex((x) => String(x.id) === id);
    if (i < 0 || imagenes.length < 2) return;
    id = String(imagenes[(i + delta + imagenes.length) % imagenes.length].id);
    pintar();
  }

  let modal = null;
  const quitar = store.suscribir(() => pintar());
  pintar();
  modal = abrirModal({ titulo, contenido, ancho: 'grande', alCerrar: () => quitar() });
  modal.dialogo.classList.add('modal--visor');
  modal.dialogo.addEventListener('keydown', (e) => {
    if (e.target.closest?.('input, textarea, select')) return;
    if (e.key === 'ArrowLeft') { e.preventDefault(); mover(-1); }
    else if (e.key === 'ArrowRight') { e.preventDefault(); mover(1); }
  });
  return modal;
}

// ---------------------------------------------------------------------------------------------------------------
// Sección

/**
 * Los adjuntos de la tarjeta. Devuelve {el, subidas, pintar(estado, card, caps), escuchar(zona) → quitar,
 * agregar(ancla)}. `escuchar` engancha arrastrar archivos y pegar imágenes sobre la modal de la tarjeta.
 */
export function crearAdjuntos(ctx) {
  const { store, cardId } = ctx;
  let caps = { editar: false };
  let firma = null;
  let editando = null; // id del adjunto que se está renombrando
  const botonAgregar = h('button', { type: 'button', class: 'boton boton--chico', 'aria-haspopup': 'dialog',
    onClick: () => abrirAgregarAdjunto(botonAgregar, ctx, subidas) }, icono('plus'), t('accion.agregar'));
  const cabecera = h('div', { class: 'detalle__seccion-cabecera' },
    h('span', { class: 'detalle__seccion-icono' }, icono('paperclip')),
    h('h3', { class: 'detalle__seccion-titulo' }, t('adjuntos.titulo')), botonAgregar);
  const lista = h('ul', { class: 'adjuntos', role: 'list' });
  const subidas = h('ul', { class: 'adjuntos__subidas', role: 'list', 'aria-live': 'polite' });
  const el = h('section', { class: 'detalle__seccion adjuntos-seccion', 'aria-label': t('adjuntos.titulo'), hidden: true },
    cabecera, subidas, lista);

  function fila(a, card) {
    const nombre = a.name ?? '';
    const url = urlDe(a);
    const imagen = esImagen(a);
    const portada = card && String(card.coverAttachmentId) === String(a.id);
    let miniatura;
    if (imagen && miniaturaDe(a)) {
      miniatura = h('button', { type: 'button', class: 'adjunto__miniatura adjunto__miniatura--imagen', 'aria-label': t('adjuntos.ver', { nombre }),
        onClick: () => abrirVisor(ctx, a.id) }, h('img', { src: miniaturaDe(a), alt: '', loading: 'lazy', decoding: 'async' }));
    } else if (a.type === 'link') {
      const fav = a.data?.faviconUrl && urlSegura(a.data.faviconUrl, 'src')
        ? h('img', { class: 'adjunto__favicon', src: a.data.faviconUrl, alt: '', loading: 'lazy', decoding: 'async',
          onError: (e) => e.currentTarget.replaceWith(icono('link')) })
        : icono('link');
      miniatura = h('span', { class: 'adjunto__miniatura adjunto__miniatura--enlace', 'aria-hidden': 'true' }, fav);
    } else {
      miniatura = h('span', { class: 'adjunto__miniatura adjunto__miniatura--archivo', 'aria-hidden': 'true' }, extensionDe(a) || icono('paperclip'));
    }
    const titulo = h('span', { class: 'adjunto__nombre' });
    if (url) {
      titulo.append(h('a', { href: url, target: '_blank', rel: 'noopener noreferrer', class: 'adjunto__enlace' }, nombre));
    } else {
      titulo.append(nombre);
    }
    const meta = [];
    if (a.type === 'link') meta.push(dominioDe(a.data?.url));
    if (a.createdAt) meta.push(t('adjuntos.agregadoEl', { cuando: formatearFecha(a.createdAt, 'relativa') }));
    if (a.type === 'file' && a.data?.size != null) meta.push(tamanoLegible(a.data.size));
    const menu = h('button', { type: 'button', class: 'boton-icono adjunto__menu', 'aria-haspopup': 'menu',
      'aria-label': t('adjuntos.acciones', { nombre }), title: t('adjuntos.acciones', { nombre }),
      onClick: () => abrirAcciones(menu, a) }, icono('ellipsis'));
    menu.hidden = !caps.editar && !(a.type === 'file' && url);
    const li = h('li', { class: ['adjunto', portada && 'adjunto--portada'], 'data-attachment-id': a.id },
      miniatura,
      h('div', { class: 'adjunto__cuerpo' }, titulo,
        h('p', { class: 'adjunto__meta' }, meta.filter(Boolean).join(' · '),
          portada ? h('span', { class: 'adjunto__portada' }, icono('image'), t('adjuntos.esPortada')) : null)),
      menu);
    return li;
  }

  function abrirAcciones(boton, a) {
    const card = ctx.card();
    const portada = card && String(card.coverAttachmentId) === String(a.id);
    const items = [];
    if (a.type === 'file' && urlDe(a)) items.push({ texto: t('adjuntos.descargar'), icono: 'download', accion: () => descargar(a) });
    if (caps.editar) {
      if (esImagen(a)) {
        items.push({ texto: portada ? t('adjuntos.quitarPortada') : t('adjuntos.usarPortada'), icono: 'image',
          accion: () => ctx.actualizar({ coverAttachmentId: portada ? null : a.id }).catch(() => {}) });
      }
      items.push({ texto: t('adjuntos.renombrar'), icono: 'pencil', accion: () => empezarRenombrar(a) });
      items.push({ tipo: 'separador' });
      items.push({ texto: t('adjuntos.borrar'), icono: 'trash-2', peligro: true, accion: async () => {
        const ok = await confirmar(t('adjuntos.confirmarBorrar', { nombre: a.name ?? '' }), { peligro: true, aceptar: t('accion.borrar') });
        if (!ok) return;
        const vecina = lista.querySelector(`[data-attachment-id="${CSS.escape(String(a.id))}"]`);
        const siguiente = vecina?.nextElementSibling ?? vecina?.previousElementSibling;
        borrar(ctx, a);
        requestAnimationFrame(() => (siguiente?.querySelector('.adjunto__menu, a, button') ?? botonAgregar).focus());
      } });
    }
    abrirMenu(boton, items, { etiqueta: t('adjuntos.acciones', { nombre: a.name ?? '' }) });
  }

  function empezarRenombrar(a) {
    editando = a.id; // mientras tanto no se repinta la lista
    const titulo = lista.querySelector(`[data-attachment-id="${CSS.escape(String(a.id))}"] .adjunto__nombre`);
    if (!titulo) { editando = null; return; }
    editarEnLugar(titulo, {
      valor: a.name ?? '', etiqueta: t('adjuntos.nombre'), maximo: MAX_NOMBRE, clase: 'adjunto__campo-nombre',
      guardar: (name) => { renombrar(ctx, a, name); },
      alTerminar: () => {
        editando = null;
        firma = null;
        pintarTodo();
        lista.querySelector(`[data-attachment-id="${CSS.escape(String(a.id))}"] .adjunto__menu`)?.focus();
      },
    });
  }

  function pintarTodo() {
    if (editando) return;
    const card = ctx.card();
    const adjuntos = adjuntosDeTarjeta(store.estado, cardId);
    const nueva = JSON.stringify([caps.editar, card?.coverAttachmentId ?? null, adjuntos.map((a) => [a.id, a.name, a.data?.url, a.createdAt])]);
    el.hidden = !adjuntos.length && !caps.editar;
    botonAgregar.hidden = !caps.editar;
    if (nueva === firma) return;
    firma = nueva;
    const conFoco = lista.contains(document.activeElement)
      ? document.activeElement.closest('[data-attachment-id]')?.dataset.attachmentId : null;
    const claseFoco = conFoco ? [...document.activeElement.classList] : [];
    lista.replaceChildren(...adjuntos.map((a) => fila(a, card)));
    if (!adjuntos.length) lista.append(h('li', { class: 'detalle__nada adjuntos__vacio' }, t('adjuntos.sinAdjuntos')));
    if (conFoco) {
      const li = lista.querySelector(`[data-attachment-id="${CSS.escape(conFoco)}"]`);
      (claseFoco.length && li?.querySelector(`.${claseFoco[0]}`) || li?.querySelector('.adjunto__menu'))?.focus();
    }
  }

  function pintar(estado, card, nuevasCaps) {
    const cambio = nuevasCaps.editar !== caps.editar;
    caps = nuevasCaps;
    if (cambio) firma = null;
    pintarTodo();
  }

  /** Arrastrar archivos y pegar imágenes sobre `zona` (la modal de la tarjeta). Devuelve la función que lo quita. */
  function escuchar(zona) {
    let profundidad = 0;
    const conArchivos = (e) => [...(e.dataTransfer?.types ?? [])].includes('Files');
    const marcar = (si) => zona.classList.toggle('detalle--soltar', si);
    const aviso = h('div', { class: 'detalle__soltar', 'aria-hidden': 'true' }, icono('upload'), h('span', {}, t('adjuntos.soltar')));
    zona.append(aviso);
    // Con archivos siempre se cancela el evento (también para quien sólo lee): si no, el navegador abre el archivo
    // soltado y se va de la app.
    const entrar = (e) => {
      if (!conArchivos(e)) return;
      e.preventDefault();
      if (!caps.editar) return;
      profundidad++;
      marcar(true);
    };
    const sobre = (e) => {
      if (!conArchivos(e)) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = caps.editar ? 'copy' : 'none';
    };
    const salir = (e) => {
      if (!conArchivos(e)) return;
      profundidad = Math.max(0, profundidad - 1);
      if (!profundidad) marcar(false);
    };
    const soltar = (e) => {
      if (!conArchivos(e)) return;
      e.preventDefault();
      profundidad = 0;
      marcar(false);
      if (!caps.editar) return;
      const archivos = [...(e.dataTransfer.files ?? [])];
      if (archivos.length) {
        el.hidden = false;
        subirArchivos(ctx, archivos, subidas).catch((err) => console.error(err));
      }
    };
    const pegar = (e) => {
      if (!caps.editar) return;
      const archivos = [...(e.clipboardData?.files ?? [])];
      if (!archivos.length) return;
      // Escribiendo (un comentario, la descripción, un nombre) se pega como siempre: sólo se adjunta fuera de los campos.
      if (e.target?.closest?.('input, textarea, select, [contenteditable="true"]')) return;
      e.preventDefault();
      const fecha = new Date().toISOString().slice(0, 19).replace(/[T:]/g, '-');
      const renombrados = archivos.map((f) => (!f.name || /^image\.\w+$/i.test(f.name)
        ? new File([f], `${t('adjuntos.imagenPegada', { fecha })}.${(f.type.split('/')[1] || 'png').replace(/\W/g, '')}`, { type: f.type })
        : f));
      el.hidden = false;
      subirArchivos(ctx, renombrados, subidas).catch((err) => console.error(err));
    };
    zona.addEventListener('dragenter', entrar);
    zona.addEventListener('dragover', sobre);
    zona.addEventListener('dragleave', salir);
    zona.addEventListener('drop', soltar);
    zona.addEventListener('paste', pegar);
    return () => {
      zona.removeEventListener('dragenter', entrar);
      zona.removeEventListener('dragover', sobre);
      zona.removeEventListener('dragleave', salir);
      zona.removeEventListener('drop', soltar);
      zona.removeEventListener('paste', pegar);
      aviso.remove();
    };
  }

  return { el, subidas, pintar, escuchar, agregar: (ancla) => abrirAgregarAdjunto(ancla, ctx, subidas) };
}
