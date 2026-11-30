// Markdown de descripciones y comentarios: marked (GFM) → DOMPurify. Es el único camino a innerHTML de la app.
// - Menciones: el texto guarda `@[Nombre](id)` (como Planka); se muestran como <span class="mencion" data-user-id>.
// - El HTML que escribe el usuario no se interpreta: prepararMarkdown escapa `<` y `&` fuera del código (en el código
//   marked ya escapa todo). Igual DOMPurify limpia la salida: sólo enlaces http(s)/mailto, sin style/iframe/form/input.
// textoMenciones, prepararMarkdown y markdownAHtml son puras (se prueban en node); renderizarMarkdown necesita el DOM.

const MENCION = /@\[([^\]\n]{1,128})\]\((\d{1,20})\)/g;
const VALLA = /^ {0,3}(`{3,}|~{3,})/;

const escaparHtml = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;');
const escaparAtributo = (s) => escaparHtml(s).replace(/>/g, '&gt;').replace(/"/g, '&quot;');
// Dentro del nombre de una mención, los signos de Markdown van escapados (si no, `@[*x*](1)` sale en cursiva).
const escaparMarkdown = (s) => s.replace(/[\\`*_[\]~|]/g, '\\$&');

/** `@[Nombre](id)` → `@Nombre`, y los ids mencionados (sin repetir, en orden). Para avisos y textos planos. */
export function textoMenciones(texto) {
  const ids = [];
  const plano = String(texto ?? '').replace(MENCION, (todo, nombre, id) => {
    if (!ids.includes(id)) ids.push(id);
    return `@${nombre}`;
  });
  return { texto: plano, ids };
}

/** Texto común (fuera de código): escapa el HTML y pasa las menciones a <span>. */
function prepararTexto(texto) {
  let fuera = '';
  let desde = 0;
  for (const m of texto.matchAll(MENCION)) {
    fuera += escaparHtml(texto.slice(desde, m.index));
    fuera += `<span class="mencion" data-user-id="${m[2]}">@${escaparMarkdown(escaparAtributo(m[1]))}</span>`;
    desde = m.index + m[0].length;
  }
  return fuera + escaparHtml(texto.slice(desde));
}

/** Una línea fuera de bloques de código: los `código` en línea quedan como están. */
function prepararLinea(linea) {
  let fuera = '';
  let desde = 0;
  for (const m of linea.matchAll(/(`+)[^`]*?(?:`(?!\1)[^`]*?)*\1(?!`)/g)) {
    fuera += prepararTexto(linea.slice(desde, m.index)) + m[0];
    desde = m.index + m[0].length;
  }
  return fuera + prepararTexto(linea.slice(desde));
}

/**
 * El Markdown listo para marked: el HTML del usuario escapado (no se interpreta: `<img …>` se ve como texto) y las
 * menciones como `<span class="mencion" data-user-id="id">@Nombre</span>`. Los bloques ``` / ~~~ y el código en
 * línea no se tocan (marked los escapa). `>` no se escapa: son las citas.
 */
export function prepararMarkdown(texto) {
  const lineas = String(texto ?? '').split('\n');
  let valla = null; // la valla del bloque de código abierto (``` o ~~~ y su largo)
  return lineas.map((linea) => {
    const m = VALLA.exec(linea);
    if (valla) {
      if (m && m[1][0] === valla[0] && m[1].length >= valla.length && !linea.slice(m[0].length).trim()) valla = null;
      return linea;
    }
    if (m) {
      valla = m[1];
      return linea;
    }
    return prepararLinea(linea);
  }).join('\n');
}

/**
 * HTML (todavía sin sanear) de `texto`. `marked` = el export `marked` de vendor/marked. GFM y un salto de línea
 * simple es un <br>. Las casillas de las listas de tareas salen como texto (DOMPurify saca los <input>).
 */
export function markdownAHtml(texto, marked) {
  const html = marked.parse(prepararMarkdown(texto), { gfm: true, breaks: true, async: false });
  // Como el HTML del usuario está escapado, todo <input> de la salida es una casilla de marked.
  return html.replace(/<input (checked="" )?disabled="" type="checkbox">/g,
    (todo, marcada) => (marcada ? '<span class="md-tarea md-tarea--hecha">☑</span>' : '<span class="md-tarea">☐</span>'));
}

const configurados = new WeakSet();

/** El enlace que abre otra pestaña: todos menos los de la propia app (esos los navega la SPA) y mailto. */
function ajustarEnlace(a) {
  const href = a.getAttribute('href');
  if (!href) return;
  a.setAttribute('rel', 'noopener noreferrer');
  let propio = false;
  try { propio = new URL(href, location.href).origin === location.origin; } catch { /* href raro: otra pestaña */ }
  if (propio || /^mailto:/i.test(href)) a.removeAttribute('target');
  else a.setAttribute('target', '_blank');
}

function configurar(DOMPurify) {
  if (configurados.has(DOMPurify)) return;
  configurados.add(DOMPurify);
  DOMPurify.addHook('afterSanitizeAttributes', (nodo) => {
    if (nodo.tagName === 'A') ajustarEnlace(nodo);
    if (nodo.tagName === 'IMG') {
      nodo.setAttribute('loading', 'lazy');
      nodo.setAttribute('referrerpolicy', 'no-referrer');
    }
  });
}

/**
 * Markdown → DocumentFragment saneado, para poner con `append` (nunca un string a innerHTML).
 * `DOMPurify` y `marked` son los de vendor/ (se pasan para que este módulo se pueda importar en node).
 */
export function renderizarMarkdown(texto, { DOMPurify, marked }) {
  configurar(DOMPurify);
  return DOMPurify.sanitize(markdownAHtml(texto, marked), {
    ALLOWED_URI_REGEXP: /^(?:https?|mailto):/i,
    FORBID_TAGS: ['style', 'iframe', 'form', 'input', 'textarea', 'select', 'button', 'object', 'embed', 'svg', 'math'],
    FORBID_ATTR: ['style', 'id', 'name'],
    RETURN_DOM_FRAGMENT: true,
  });
}
