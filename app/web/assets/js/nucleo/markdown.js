// Markdown de descripciones y comentarios: marked (GFM) → DOMPurify. Es el único camino a innerHTML de la app.
// - Menciones: el texto guarda `@[Nombre](id)` (como Planka); se muestran como <span class="mencion" data-user-id>.
// - El HTML que escribe el usuario no se interpreta: prepararMarkdown escapa `<` y `&` en TODO el texto (código
//   incluido: no hay forma de esquivarlo con backticks escapados, código indentado ni código de varias líneas). Como
//   marked vuelve a escapar el contenido del código, markdownAHtml le saca ese nivel de más sólo dentro de <code>.
//   Los autoenlaces `<https://…>` / `<mail@…>` no se escapan (son Markdown, no HTML).
// - Igual DOMPurify limpia la salida (CONFIG_PURIFY): enlaces http(s), mailto, rutas propias y anclas; sin
//   style/iframe/form/input. Las imágenes https externas quedan (paridad con Planka), sin referrer.
// textoMenciones, prepararMarkdown y markdownAHtml son puras (se prueban en node); renderizarMarkdown necesita el DOM.

const MENCION = /@\[([^\]\n]{1,128})\]\((\d{1,20})\)/g;
const VALLA = /^ {0,3}(`{3,}|~{3,})/;
// Autoenlace de CommonMark: <esquema:…> o <correo@dominio>, sin espacios ni < > adentro.
const AUTOENLACE = /^<(?:(?:https?|mailto):[^\s<>]*|[^\s<>@]+@[^\s<>@]+)>/i;

const escaparAtributo = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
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

/** Escapa `&` y `<` (salvo los autoenlaces). */
function escaparTexto(s) {
  let fuera = '';
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === '&') fuera += '&amp;';
    else if (c === '<') {
      const m = AUTOENLACE.exec(s.slice(i));
      if (m) { fuera += m[0]; i += m[0].length - 1; } else fuera += '&lt;';
    } else fuera += c;
  }
  return fuera;
}

/** Texto común: escapa y pasa las menciones a <span> (fuera de código; ver prepararMarkdown). */
function prepararTexto(texto, conMenciones) {
  if (!conMenciones) return escaparTexto(texto);
  let fuera = '';
  let desde = 0;
  for (const m of texto.matchAll(MENCION)) {
    fuera += escaparTexto(texto.slice(desde, m.index));
    fuera += `<span class="mencion" data-user-id="${m[2]}">@${escaparMarkdown(escaparAtributo(m[1]))}</span>`;
    desde = m.index + m[0].length;
  }
  return fuera + escaparTexto(texto.slice(desde));
}

// Lo que no lleva menciones como <span>: `código` (grupo 1) y el título "…" o '…' de un enlace o imagen
// `](destino "título")` (grupo 2: las comillas del <span> cortarían el título y el enlace no se armaría).
const SIN_MENCIONES = /(`+)[^`]*?(?:`(?!\1)[^`]*?)*\1(?!`)|(?<=\]\(\s*(?:<[^<>\n]*>|[^\s()<>]+)\s+)("[^"\n]*"|'[^'\n]*')(?=\s*\))/g;

/**
 * Una línea fuera de bloques ```: las menciones no se convierten dentro de `código` (sólo se escapa); en el título
 * de un enlace quedan como texto `@Nombre`.
 */
function prepararLinea(linea) {
  let fuera = '';
  let desde = 0;
  for (const m of linea.matchAll(SIN_MENCIONES)) {
    const tramo = m[2] === undefined ? m[0] : textoMenciones(m[0]).texto;
    fuera += prepararTexto(linea.slice(desde, m.index), true) + prepararTexto(tramo, false);
    desde = m.index + m[0].length;
  }
  return fuera + prepararTexto(linea.slice(desde), true);
}

/** Renderer de marked con el alt de las imágenes seguro: menciones como texto y comillas escapadas. */
function rendererSeguro(marked) {
  const renderer = new marked.Renderer();
  const imagen = renderer.image.bind(renderer);
  renderer.image = (token) => {
    // El alt ya viene con `&` y `<` escapados (prepararMarkdown): falta que `"` y `>` no salgan del atributo.
    const alt = String(token.text ?? '')
      .replace(/<span class="mencion" data-user-id="\d+">([^<]*)<\/span>/g, '$1')
      .replace(/\\([\\`*_[\]~|])/g, '$1')
      .replace(/"/g, '&quot;').replace(/>/g, '&gt;');
    return imagen({ ...token, text: alt });
  };
  return renderer;
}

/**
 * El Markdown listo para marked: `&` y `<` escapados en todo el texto (el HTML del usuario se ve como texto) y las
 * menciones como `<span class="mencion" data-user-id="id">@Nombre</span>` (no dentro de bloques ``` ni de `código`).
 * `>` no se escapa: son las citas. Pura.
 */
export function prepararMarkdown(texto) {
  const lineas = String(texto ?? '').split('\n');
  let valla = null; // la valla del bloque de código abierto (``` o ~~~ y su largo)
  return lineas.map((linea) => {
    const m = VALLA.exec(linea);
    if (valla) {
      if (m && m[1][0] === valla[0] && m[1].length >= valla.length && !linea.slice(m[0].length).trim()) valla = null;
      return escaparTexto(linea);
    }
    if (m) {
      valla = m[1];
      return escaparTexto(linea);
    }
    return prepararLinea(linea);
  }).join('\n');
}

/**
 * HTML (todavía sin sanear) de `texto`. `marked` = el export `marked` de vendor/marked. GFM y un salto de línea
 * simple es un <br>. Las casillas de las listas de tareas salen como texto (DOMPurify saca los <input>). Pura.
 */
export function markdownAHtml(texto, marked) {
  const html = marked.parse(prepararMarkdown(texto), { gfm: true, breaks: true, async: false, renderer: rendererSeguro(marked) });
  return html
    // En el código marked escapó otra vez lo que ya venía escapado: se saca ese nivel (&amp;lt; → &lt;, &amp;amp; → &amp;).
    .replace(/(<code[^>]*>)([\s\S]*?)(<\/code>)/g, (todo, abre, cuerpo, cierra) => abre + cuerpo.replace(/&amp;(lt|amp);/g, '&$1;') + cierra)
    // Como el HTML del usuario está escapado, todo <input> de la salida es una casilla de marked.
    .replace(/<input (checked="" )?disabled="" type="checkbox">/g,
      (todo, marcada) => (marcada ? '<span class="md-tarea md-tarea--hecha">☑</span>' : '<span class="md-tarea">☐</span>'));
}

/**
 * URLs permitidas en href/src: http(s), mailto, rutas propias (`/…`, no `//` ni `/\`, que son de otro origen) y
 * anclas. Nunca javascript:, data:, etc.
 */
export const URI_PERMITIDA = /^(?:(?:https?|mailto):|\/(?![/\\])|#)/i;

/** Configuración de DOMPurify para el Markdown. */
export const CONFIG_PURIFY = Object.freeze({
  ALLOWED_URI_REGEXP: URI_PERMITIDA,
  FORBID_TAGS: ['style', 'iframe', 'form', 'input', 'textarea', 'select', 'button', 'object', 'embed', 'svg', 'math'],
  FORBID_ATTR: ['style', 'id', 'name'],
  RETURN_DOM_FRAGMENT: true,
});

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

function ajustarNodo(nodo) {
  if (nodo.tagName === 'A') ajustarEnlace(nodo);
  if (nodo.tagName === 'IMG') {
    nodo.setAttribute('loading', 'lazy');
    nodo.setAttribute('referrerpolicy', 'no-referrer');
  }
}

/**
 * Markdown → DocumentFragment saneado, para poner con `append` (nunca un string a innerHTML).
 * `DOMPurify` y `marked` son los de vendor/ (se pasan para que este módulo se pueda importar en node). El hook de
 * enlaces se pone sólo durante esta llamada (otro uso de DOMPurify no lo hereda).
 */
export function renderizarMarkdown(texto, { DOMPurify, marked }) {
  DOMPurify.addHook('afterSanitizeAttributes', ajustarNodo);
  try {
    return DOMPurify.sanitize(markdownAHtml(texto, marked), { ...CONFIG_PURIFY, FORBID_TAGS: [...CONFIG_PURIFY.FORBID_TAGS], FORBID_ATTR: [...CONFIG_PURIFY.FORBID_ATTR] });
  } finally {
    DOMPurify.removeHook('afterSanitizeAttributes', ajustarNodo);
  }
}
