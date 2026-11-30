// Editor de Markdown propio (sin WYSIWYG): pestañas Escribir / Vista previa, barra de formato (negrita, cursiva,
// título, lista, checklist, enlace, código), Ctrl+Enter guarda, Esc cancela (pregunta si hay cambios), Enter sigue
// una lista, y `@` abre la lista de miembros del tablero y escribe `@[Nombre](id)`.
// Con `claveBorrador`, lo escrito se guarda como borrador mientras se escribe (borradores.js): si se cierra la
// pestaña o vence la sesión, al volver el detalle lo ofrece. Guardar o cancelar a propósito lo borran.
// Lo puro (formato, continuarLista, consultaMencion) se prueba en node.
import { h, icono } from '../nucleo/dom.js';
import { t } from '../nucleo/i18n.js';
import { renderizarMarkdown } from '../nucleo/markdown.js';
import { guardarBorrador, borrarBorrador, registrarEdicion } from '../nucleo/borradores.js';
import { confirmar } from './confirmar.js';
import { avatar } from './avatar.js';
import { filtrarUsuarios } from './selector_usuarios.js';
import DOMPurify from '../../vendor/dompurify-3.2.4/purify.es.js';
import { marked } from '../../vendor/marked-15.0.7/marked.esm.js';

const MAX_SUGERENCIAS = 6;

const PREFIJOS = { titulo: '## ', lista: '- ', checklist: '- [ ] ' };
const ENVOLTURAS = { negrita: '**', cursiva: '_', codigo: '`' };

/**
 * Cambio de formato sobre `texto` con la selección [ini, fin). Devuelve el reemplazo `{desde, hasta, insertar}` y la
 * selección después `{selDesde, selHasta}`. `relleno`: el texto de ejemplo si no hay selección. Pura.
 */
export function formato(tipo, texto, ini, fin, relleno = '') {
  const sel = texto.slice(ini, fin);
  if (tipo in PREFIJOS) {
    const desde = texto.lastIndexOf('\n', ini - 1) + 1;
    const hasta = fin;
    const prefijo = PREFIJOS[tipo];
    const lineas = texto.slice(desde, hasta).split('\n');
    const todas = lineas.every((l) => l.startsWith(prefijo));
    const insertar = lineas.map((l) => (todas ? l.slice(prefijo.length) : prefijo + l.replace(/^(#{1,6} |- \[[ xX]\] |[-*+] )/, ''))).join('\n');
    return { desde, hasta, insertar, selDesde: desde, selHasta: desde + insertar.length };
  }
  if (tipo === 'enlace') {
    const nombre = sel || relleno;
    const insertar = `[${nombre}](https://)`;
    const url = ini + nombre.length + 3;
    return { desde: ini, hasta: fin, insertar, selDesde: url, selHasta: url + 'https://'.length };
  }
  if (tipo === 'codigo' && sel.includes('\n')) {
    const antes = ini > 0 && texto[ini - 1] !== '\n' ? '\n' : '';
    const insertar = `${antes}\`\`\`\n${sel}\n\`\`\`\n`;
    return { desde: ini, hasta: fin, insertar, selDesde: ini + antes.length + 4, selHasta: ini + antes.length + 4 + sel.length };
  }
  const marca = ENVOLTURAS[tipo] ?? '';
  const cuerpo = sel || relleno;
  const insertar = marca + cuerpo + marca;
  return { desde: ini, hasta: fin, insertar, selDesde: ini + marca.length, selHasta: ini + marca.length + cuerpo.length };
}

/**
 * Enter al final de un ítem de lista: sigue la lista (`- `, `- [ ] `, `1. `). En un ítem vacío, lo termina (saca la
 * vineta). null si no hay lista. Devuelve `{desde, hasta, insertar, cursor}`. Pura.
 */
export function continuarLista(texto, cursor) {
  const inicio = texto.lastIndexOf('\n', cursor - 1) + 1;
  const linea = texto.slice(inicio, cursor);
  if (texto.slice(cursor).split('\n')[0].trim()) return null; // sólo al final de la línea
  const m = /^(\s*)(- \[[ xX]\] |[-*+] |(\d{1,9})\. )(.*)$/.exec(linea);
  if (!m) return null;
  if (!m[4].trim()) return { desde: inicio, hasta: cursor, insertar: '', cursor: inicio };
  let vineta = m[2];
  if (m[3]) vineta = `${Number(m[3]) + 1}. `;
  else if (vineta.startsWith('- [')) vineta = '- [ ] ';
  const insertar = `\n${m[1]}${vineta}`;
  return { desde: cursor, hasta: cursor, insertar, cursor: cursor + insertar.length };
}

/** ¿Se está escribiendo una mención? `@algo` pegado al cursor. Devuelve `{inicio, consulta}` o null. Pura. */
export function consultaMencion(texto, cursor) {
  const m = /(^|[\s(])@([^\s@[\]()]{0,30})$/.exec(texto.slice(0, cursor));
  return m ? { inicio: cursor - m[2].length - 1, consulta: m[2] } : null;
}

/** Texto de la mención que se guarda: `@[Nombre](id)` (los corchetes del nombre se sacan). */
export function textoMencion(usuario) {
  const nombre = String(usuario.name || usuario.username || '').replace(/[[\]\n]/g, '').trim() || String(usuario.id);
  return `@[${nombre}](${usuario.id})`;
}

let contador = 0;

/**
 * Crea el editor. `valor`: texto inicial; `original`: lo guardado (para saber si hay cambios; por defecto `valor`);
 * `usuarios()`: los que se pueden mencionar; `alGuardar(texto)` (async: si falla, el editor sigue abierto);
 * `alCancelar()`; `claveBorrador` (o null). Devuelve `{el, enfocar(), valor(), destruir()}`.
 */
export function crearEditor({
  valor = '', original = valor, usuarios = () => [], alGuardar, alCancelar, claveBorrador = null,
  etiqueta = '', placeholder = '', textoGuardar = null,
}) {
  const n = ++contador;
  const idTexto = `editor-${n}`;
  const idPrevia = `editor-previa-${n}`;
  const idSugerencias = `editor-sug-${n}`;
  let destruido = false;
  let ocupado = false;

  const area = h('textarea', {
    id: idTexto, class: 'editor__texto', value: valor, placeholder, spellcheck: true, rows: 6,
    'aria-label': etiqueta, 'aria-autocomplete': 'list', 'aria-expanded': 'false',
  });
  const previa = h('div', { id: idPrevia, class: 'editor__previa md', role: 'tabpanel', tabIndex: 0, hidden: true });

  // ---------- pestañas ----------
  const tabEscribir = h('button', { type: 'button', role: 'tab', class: 'editor__tab', 'aria-selected': 'true', 'aria-controls': idTexto,
    onClick: () => modo('escribir') }, t('editor.escribir'));
  const tabPrevia = h('button', { type: 'button', role: 'tab', class: 'editor__tab', 'aria-selected': 'false', 'aria-controls': idPrevia,
    tabIndex: -1, onClick: () => modo('previa') }, t('editor.previa'));
  const tabs = h('div', { class: 'editor__tabs', role: 'tablist', 'aria-label': etiqueta }, tabEscribir, tabPrevia);
  tabs.addEventListener('keydown', (e) => {
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    e.preventDefault();
    modo(tabEscribir.getAttribute('aria-selected') === 'true' ? 'previa' : 'escribir');
    (tabEscribir.getAttribute('aria-selected') === 'true' ? tabEscribir : tabPrevia).focus();
  });

  function modo(cual) {
    const escribir = cual === 'escribir';
    tabEscribir.setAttribute('aria-selected', String(escribir));
    tabPrevia.setAttribute('aria-selected', String(!escribir));
    tabEscribir.tabIndex = escribir ? 0 : -1;
    tabPrevia.tabIndex = escribir ? -1 : 0;
    area.hidden = !escribir;
    barra.hidden = !escribir;
    previa.hidden = escribir;
    cerrarSugerencias();
    if (!escribir) {
      previa.replaceChildren();
      if (area.value.trim()) previa.append(renderizarMarkdown(area.value, { DOMPurify, marked }));
      else previa.append(h('p', { class: 'editor__nada' }, t('editor.nadaPrevia')));
    }
  }

  // ---------- barra de formato ----------
  const BOTONES = [
    ['negrita', null, 'B', 'Ctrl+B'], ['cursiva', null, 'I', 'Ctrl+I'], ['titulo', 'hash'], ['lista', null, '•'],
    ['checklist', 'list-checks'], ['enlace', 'link', null, 'Ctrl+K'], ['codigo', null, '</>'],
  ];
  const barra = h('div', { class: 'editor__barra', role: 'toolbar', 'aria-label': t('editor.formato'), 'aria-controls': idTexto },
    BOTONES.map(([tipo, ic, letra, atajo], i) => h('button', {
      type: 'button', class: ['editor__boton', `editor__boton--${tipo}`], tabIndex: i === 0 ? 0 : -1,
      'aria-label': t(`editor.${tipo}`), title: atajo ? `${t(`editor.${tipo}`)} (${atajo})` : t(`editor.${tipo}`),
      'aria-keyshortcuts': atajo ? atajo.replace('Ctrl', 'Control') : null,
      // mousedown sin foco: la selección del textarea queda donde estaba.
      onMousedown: (e) => e.preventDefault(),
      onClick: () => aplicar(tipo),
    }, ic ? icono(ic) : h('span', { 'aria-hidden': 'true' }, letra))));
  barra.addEventListener('keydown', (e) => {
    const botones = [...barra.querySelectorAll('button')];
    const i = botones.indexOf(document.activeElement);
    let j = null;
    if (e.key === 'ArrowRight') j = (i + 1) % botones.length;
    else if (e.key === 'ArrowLeft') j = (i - 1 + botones.length) % botones.length;
    else if (e.key === 'Home') j = 0;
    else if (e.key === 'End') j = botones.length - 1;
    if (j === null) return;
    e.preventDefault();
    botones.forEach((b, k) => { b.tabIndex = k === j ? 0 : -1; });
    botones[j].focus();
  });

  /** Reemplaza [desde, hasta) por `texto` dejando el deshacer del navegador (execCommand), o con setRangeText. */
  function reemplazar(desde, hasta, texto) {
    area.focus();
    area.setSelectionRange(desde, hasta);
    let hecho = false;
    try { hecho = document.execCommand('insertText', false, texto); } catch { hecho = false; }
    if (!hecho || area.value.slice(desde, desde + texto.length) !== texto) {
      area.setRangeText(texto, desde, hasta, 'end');
      area.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }

  function aplicar(tipo) {
    const r = formato(tipo, area.value, area.selectionStart, area.selectionEnd, t(`editor.relleno.${tipo === 'enlace' ? 'enlace' : 'texto'}`));
    reemplazar(r.desde, r.hasta, r.insertar);
    area.setSelectionRange(r.selDesde, r.selHasta);
  }

  // ---------- menciones ----------
  const sugerencias = h('ul', { id: idSugerencias, class: 'editor__sugerencias', role: 'listbox', 'aria-label': t('editor.mencionar'), hidden: true });
  area.setAttribute('aria-controls', idSugerencias);
  let mencion = null; // {inicio, consulta, opciones, activa}

  function cerrarSugerencias() {
    mencion = null;
    sugerencias.hidden = true;
    sugerencias.replaceChildren();
    area.setAttribute('aria-expanded', 'false');
    area.removeAttribute('aria-activedescendant');
  }

  function pintarSugerencias() {
    sugerencias.replaceChildren(...mencion.opciones.map((u, i) => h('li', {
      id: `${idSugerencias}-${i}`, role: 'option', class: 'editor__sugerencia', 'aria-selected': String(i === mencion.activa),
      onMousedown: (e) => e.preventDefault(),
      onClick: () => elegir(u),
    }, avatar(u, { tamano: 'chico' }), h('span', {}, u.name || u.username || ''),
    u.username && u.name ? h('span', { class: 'editor__sugerencia-usuario' }, `@${u.username}`) : null)));
    sugerencias.hidden = false;
    area.setAttribute('aria-expanded', 'true');
    area.setAttribute('aria-activedescendant', `${idSugerencias}-${mencion.activa}`);
  }

  function revisarMencion() {
    const q = area.selectionStart === area.selectionEnd ? consultaMencion(area.value, area.selectionStart) : null;
    const opciones = q ? filtrarUsuarios(usuarios(), q.consulta).slice(0, MAX_SUGERENCIAS) : [];
    if (!q || !opciones.length) { cerrarSugerencias(); return; }
    mencion = { ...q, opciones, activa: 0 };
    pintarSugerencias();
  }

  function elegir(usuario) {
    if (!mencion) return;
    const { inicio } = mencion;
    cerrarSugerencias();
    reemplazar(inicio, area.selectionStart, `${textoMencion(usuario)} `);
  }

  // ---------- guardar / cancelar ----------
  const botonGuardar = h('button', { type: 'button', class: 'boton boton--primario boton--chico', onClick: () => guardar() },
    textoGuardar ?? t('accion.guardar'));
  const botonCancelar = h('button', { type: 'button', class: 'boton boton--chico', onClick: () => cancelar() }, t('accion.cancelar'));
  const ayuda = h('span', { class: 'editor__ayuda' }, t('editor.ayuda'));

  const hayCambios = () => area.value !== original;
  let reloj = null;
  function anotarBorrador() {
    if (!claveBorrador) return;
    clearTimeout(reloj);
    reloj = null;
    if (hayCambios()) guardarBorrador(claveBorrador, area.value); else borrarBorrador(claveBorrador);
  }
  const alSalir = () => { if (!destruido) anotarBorrador(); };
  window.addEventListener('pagehide', alSalir);
  // Para "Recargar" con una versión nueva: sólo cuenta si sigue en pantalla (un editor que se sacó sin destruir no).
  const darDeBaja = registrarEdicion(() => !destruido && el.isConnected && hayCambios() && area.value.trim() !== '');

  async function guardar() {
    if (ocupado || destruido) return;
    ocupado = true;
    botonGuardar.disabled = true;
    botonCancelar.disabled = true;
    try {
      const texto = area.value;
      await alGuardar(texto);
      original = texto; // ya está guardado: destruir() no lo vuelve a anotar como borrador
      if (claveBorrador) { clearTimeout(reloj); borrarBorrador(claveBorrador); }
    } catch (e) {
      console.error(e);
      anotarBorrador();
    } finally {
      ocupado = false;
      botonGuardar.disabled = false;
      botonCancelar.disabled = false;
    }
  }

  async function cancelar() {
    if (ocupado || destruido) return;
    if (hayCambios() && area.value.trim()) {
      const si = await confirmar(t('editor.descartar'), { peligro: true, aceptar: t('editor.descartarSi') });
      if (!si) { area.focus(); return; }
    }
    original = area.value; // descartado a propósito: no queda como borrador
    if (claveBorrador) { clearTimeout(reloj); borrarBorrador(claveBorrador); }
    alCancelar?.();
  }

  area.addEventListener('input', () => {
    revisarMencion();
    if (claveBorrador) {
      clearTimeout(reloj);
      reloj = setTimeout(anotarBorrador, 400);
    }
  });
  area.addEventListener('click', revisarMencion);
  area.addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== area) cerrarSugerencias(); }, 0));
  area.addEventListener('keydown', (e) => {
    if (mencion) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        const n = mencion.opciones.length;
        mencion.activa = (mencion.activa + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
        pintarSugerencias();
        return;
      }
      if (e.key === 'Enter' || e.key === 'Tab') {
        e.preventDefault();
        elegir(mencion.opciones[mencion.activa]);
        return;
      }
      if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        cerrarSugerencias();
        return;
      }
    }
    const ctrl = e.ctrlKey || e.metaKey;
    if (ctrl && e.key === 'Enter') { e.preventDefault(); guardar(); return; }
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cancelar(); return; }
    if (ctrl && !e.altKey && !e.shiftKey) {
      const tipo = { b: 'negrita', i: 'cursiva', k: 'enlace' }[e.key.toLowerCase()];
      if (tipo) { e.preventDefault(); aplicar(tipo); return; }
    }
    if (e.key === 'Enter' && !e.shiftKey && !ctrl && !e.altKey && area.selectionStart === area.selectionEnd) {
      const r = continuarLista(area.value, area.selectionStart);
      if (r) {
        e.preventDefault();
        reemplazar(r.desde, r.hasta, r.insertar);
        area.setSelectionRange(r.cursor, r.cursor);
      }
    }
  });
  // Esc con la vista previa enfocada también cancela (y no cierra la modal).
  previa.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cancelar(); }
    else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); guardar(); }
  });

  const el = h('div', { class: 'editor' },
    h('div', { class: 'editor__cabecera' }, tabs, barra),
    h('div', { class: 'editor__cuerpo' }, area, previa, sugerencias),
    h('div', { class: 'editor__pie' }, botonGuardar, botonCancelar, ayuda));

  return {
    el,
    enfocar() {
      area.focus();
      area.setSelectionRange(area.value.length, area.value.length);
    },
    valor: () => area.value,
    destruir() {
      if (destruido) return;
      anotarBorrador(); // lo que no se guardó queda como borrador
      destruido = true;
      clearTimeout(reloj);
      window.removeEventListener('pagehide', alSalir);
      darDeBaja();
    },
  };
}
