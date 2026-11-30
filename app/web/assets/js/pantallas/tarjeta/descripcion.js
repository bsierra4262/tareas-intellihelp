// Descripción de la tarjeta: Markdown saneado (renderizarMarkdown) y, para quien edita, el editor propio con borrador.
// Un clic en el texto (que no sea un enlace ni una selección) abre el editor. Si quedó un borrador sin guardar (se
// cerró la pestaña, venció la sesión), se ofrece retomarlo. Las descripciones largas se pliegan con "Mostrar más".
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { formatearFecha } from '../../nucleo/fechas.js';
import { renderizarMarkdown } from '../../nucleo/markdown.js';
import { claveBorrador, leerBorradorCompleto, borrarBorrador } from '../../nucleo/borradores.js';
import { crearEditor } from '../../componentes/editor_markdown.js';
import { miembrosTablero } from './miembros.js';
import DOMPurify from '../../../vendor/dompurify-3.2.4/purify.es.js';
import { marked } from '../../../vendor/marked-15.0.7/marked.esm.js';

const ALTO_PLEGADA = 320; // px: más que esto se pliega

export function crearDescripcion(ctx) {
  const clave = claveBorrador(ctx.usuario.id, ctx.cardId, 'descripcion');
  const botonEditar = h('button', { type: 'button', class: 'boton boton--chico', onClick: () => editar() },
    icono('pencil'), t('accion.editar'));
  const cabecera = h('div', { class: 'detalle__seccion-cabecera' },
    h('span', { class: 'detalle__seccion-icono' }, icono('align-left')),
    h('h3', { class: 'detalle__seccion-titulo' }, t('detalle.descripcion')), botonEditar);
  const aviso = h('div', { class: 'detalle__borrador', role: 'status', hidden: true });
  const cuerpo = h('div', { class: 'detalle__descripcion' });
  const el = h('section', { class: 'detalle__seccion', 'aria-label': t('detalle.descripcion') }, cabecera, aviso, cuerpo);

  let editor = null;
  let firma = null;
  let plegada = true;

  function textoActual() {
    return ctx.card()?.description ?? '';
  }

  function cerrarEditor() {
    editor?.destruir();
    editor = null;
    firma = null;
    pintar();
    botonEditar.hidden || botonEditar.focus();
    if (botonEditar.hidden) cuerpo.querySelector('button')?.focus();
  }

  function editar(desdeBorrador = false) {
    if (editor || !ctx.caps().editar) return;
    const original = textoActual();
    const borrador = desdeBorrador ? leerBorradorCompleto(clave)?.texto : null;
    editor = crearEditor({
      valor: borrador ?? original,
      original,
      usuarios: () => miembrosTablero(ctx.store.estado, ctx.boardId()),
      claveBorrador: clave,
      etiqueta: t('detalle.descripcion'),
      placeholder: t('detalle.descripcionPlaceholder'),
      alGuardar: async (texto) => {
        // Planka no acepta una descripción vacía: sin texto, se borra (null).
        const description = texto.trim() ? texto : null;
        if ((description ?? '') !== (ctx.card()?.description ?? '')) await ctx.actualizar({ description });
        borrarBorrador(clave);
        cerrarEditor();
      },
      alCancelar: () => cerrarEditor(),
    });
    aviso.hidden = true;
    botonEditar.hidden = true;
    cuerpo.replaceChildren(editor.el);
    editor.enfocar();
  }

  function pintarAviso(card) {
    const b = ctx.caps().editar ? leerBorradorCompleto(clave) : null;
    if (!b || b.texto === (card.description ?? '')) {
      if (b) borrarBorrador(clave); // el borrador ya es lo guardado
      aviso.hidden = true;
      return;
    }
    aviso.replaceChildren(
      h('span', { class: 'detalle__borrador-icono' }, icono('info')),
      h('span', { class: 'detalle__borrador-texto' }, t('detalle.borrador', { cuando: formatearFecha(new Date(b.fecha).toISOString(), 'relativa') })),
      h('span', { class: 'detalle__borrador-acciones' },
        h('button', { type: 'button', class: 'boton boton--primario boton--chico', onClick: () => editar(true) }, t('detalle.retomar')),
        h('button', { type: 'button', class: 'boton boton--chico', onClick: () => { borrarBorrador(clave); pintarAviso(card); } },
          t('detalle.descartar'))));
    aviso.hidden = false;
  }

  function pintarTexto(card, caps) {
    const texto = card.description ?? '';
    botonEditar.hidden = !caps.editar || !texto.trim();
    if (!texto.trim()) {
      cuerpo.replaceChildren(caps.editar
        ? h('button', { type: 'button', class: 'detalle__descripcion-vacia', onClick: () => editar() }, t('detalle.agregarDescripcion'))
        : h('p', { class: 'detalle__nada' }, t('detalle.sinDescripcion')));
      return;
    }
    const md = h('div', { class: ['md', 'detalle__md', caps.editar && 'detalle__md--editable'] });
    md.append(renderizarMarkdown(texto, { DOMPurify, marked }));
    if (caps.editar) {
      md.addEventListener('click', (e) => {
        if (e.target.closest('a') || String(getSelection?.() ?? '').trim()) return;
        editar();
      });
    }
    const mas = h('button', { type: 'button', class: 'detalle__mas', hidden: true, onClick: () => {
      plegada = !plegada;
      md.classList.toggle('detalle__md--plegada', plegada);
      mas.textContent = plegada ? t('detalle.mostrarMas') : t('detalle.mostrarMenos');
      mas.setAttribute('aria-expanded', String(!plegada));
    } });
    cuerpo.replaceChildren(md, mas);
    // Se mide ya en el DOM: si es larga, se pliega (el estado plegado/abierto se conserva al repintar).
    requestAnimationFrame(() => {
      if (!md.isConnected || md.scrollHeight <= ALTO_PLEGADA + 80) return;
      md.classList.toggle('detalle__md--plegada', plegada);
      mas.hidden = false;
      mas.textContent = plegada ? t('detalle.mostrarMas') : t('detalle.mostrarMenos');
      mas.setAttribute('aria-expanded', String(!plegada));
    });
  }

  function pintar() {
    const card = ctx.card();
    if (!card || editor) return;
    const caps = ctx.caps();
    const nueva = JSON.stringify([card.description ?? '', caps.editar]);
    pintarAviso(card);
    if (nueva === firma) return;
    firma = nueva;
    pintarTexto(card, caps);
  }

  return {
    el,
    pintar,
    editar: () => editar(),
    editando: () => !!editor,
    destruir: () => { editor?.destruir(); editor = null; },
  };
}
