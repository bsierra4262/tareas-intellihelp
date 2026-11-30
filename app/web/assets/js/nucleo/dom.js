// Helpers de DOM. Sólo tocan `document` dentro de las funciones (el módulo se importa en node).
// Seguridad: el texto siempre va como nodo de texto; `h()` no acepta `innerHTML` ni `style`
// (la CSP `style-src 'self'` bloquea el atributo style: colores dinámicos con el.style.setProperty('--x', v)),
// ni `on*` como texto, y las URL (href, src, formaction, action) pasan por urlSegura().

const SVG_NS = 'http://www.w3.org/2000/svg';
const PROHIBIDAS = new Set(['style', 'innerhtml', 'outerhtml', 'srcdoc']); // en minúsculas
const CON_URL = new Set(['href', 'src', 'formaction', 'action', 'xlink:href']);
let versionAssets = null;

/**
 * ¿Se puede poner `valor` en un atributo de URL? http(s):, mailto:, blob:, rutas propias ('/...', no '//')
 * y anclas ('#...'); en `src` además imágenes data:image/. Nunca javascript: ni otros esquemas.
 */
export function urlSegura(valor, atributo = 'href') {
  const v = String(valor).replace(/[\u0000-\u0020]/g, '').toLowerCase();
  if (v.startsWith('#')) return true;
  if (v.startsWith('/')) return !v.startsWith('//') && !v.startsWith('/\\');
  if (/^(https?|mailto|blob):/.test(v)) return true;
  return atributo === 'src' && v.startsWith('data:image/') && !v.startsWith('data:image/svg');
}

function validar(nombre, valor) {
  const n = nombre.toLowerCase();
  if (PROHIBIDAS.has(n) || n.startsWith('on')) throw new Error(`h(): atributo no permitido "${nombre}"`);
  if (CON_URL.has(n) && valor != null && valor !== false && !urlSegura(valor, n)) {
    throw new Error(`h(): URL no permitida en "${nombre}"`);
  }
}

/** Versión de los assets (la del arranque) para las URL de íconos. */
export function configurarDom({ version = null } = {}) {
  versionAssets = version;
}

function agregarHijos(el, hijos) {
  for (const hijo of hijos) {
    if (hijo == null || hijo === false || hijo === true) continue;
    if (Array.isArray(hijo)) agregarHijos(el, hijo);
    else if (typeof hijo === 'string' || typeof hijo === 'number') el.append(document.createTextNode(String(hijo)));
    else el.append(hijo);
  }
}

function ponerAtributo(el, nombre, valor) {
  validar(nombre, valor);
  if (valor == null || valor === false) return;
  el.setAttribute(nombre, valor === true ? '' : String(valor));
}

const esProps = (v) => v != null && typeof v === 'object' && !Array.isArray(v) && !(v instanceof Node);

/**
 * Crea un elemento. props: `class` (texto o arreglo, se ignoran vacíos), `on<Evento>` (listener),
 * `aria-*`/`data-*`/`role` (atributos), `attrs` (atributos sueltos), y cualquier otra propiedad del elemento
 * (`id`, `type`, `value`, `disabled`, `hidden`, `href`, `tabIndex`...). Hijos: texto, números, nodos o arreglos.
 */
export function h(tag, props, ...hijos) {
  if (!esProps(props)) {
    hijos.unshift(props);
    props = {};
  }
  const el = document.createElement(tag);
  for (const [clave, valor] of Object.entries(props)) {
    if (clave === 'class') {
      const clases = Array.isArray(valor) ? valor.filter(Boolean).join(' ') : valor;
      if (clases) el.className = clases;
    } else if (/^on[A-Z]/.test(clave) && (typeof valor === 'function' || valor == null)) {
      if (valor) el.addEventListener(clave.slice(2).toLowerCase(), valor);
    } else if (clave === 'attrs') {
      for (const [n, v] of Object.entries(valor ?? {})) ponerAtributo(el, n, v);
    } else if (clave.startsWith('aria-') || clave.startsWith('data-') || clave === 'role') {
      ponerAtributo(el, clave, valor);
    } else if (valor !== undefined) {
      validar(clave, valor);
      el[clave] = valor;
    }
  }
  agregarHijos(el, hijos);
  return el;
}

/** Saca todos los hijos de `el`. */
export function vaciar(el) {
  el.replaceChildren();
  return el;
}

const claves = new WeakMap(); // elemento → clave con la que lo creó reconciliar()

/**
 * Deja en `padre` un hijo por ítem, en el orden de `items`, reusando los elementos por `clave(item)`.
 * Nuevos: `crear(item)` (devuelve el elemento ya armado). Existentes: `actualizar(el, item)` (si se pasa).
 * `padre` es todo de reconciliar: los hijos que no corresponden a ningún ítem se quitan.
 */
export function reconciliar(padre, items, clave, crear, actualizar = null) {
  const existentes = new Map();
  for (const el of padre.children) {
    if (claves.has(el)) existentes.set(claves.get(el), el);
  }
  // Primero se decide qué elemento va para cada ítem y se quitan los que sobran: así el pase de orden no toma como
  // referencia un nodo que se va y no mueve (ni le saca el foco a) los que ya están en su lugar.
  const usados = new Set();
  const elegidos = items.map((item) => {
    const k = clave(item);
    const el = existentes.get(k);
    if (el && !usados.has(el)) {
      usados.add(el);
      return { item, el, nuevo: false };
    }
    return { item, el: null, k, nuevo: true };
  });
  for (const el of [...padre.children]) {
    if (!usados.has(el)) el.remove();
  }
  let ref = padre.firstElementChild;
  for (const e of elegidos) {
    let el = e.el;
    if (e.nuevo) {
      el = crear(e.item);
      claves.set(el, e.k);
    } else {
      actualizar?.(el, e.item);
    }
    if (el !== ref) padre.insertBefore(el, ref);
    else ref = ref.nextElementSibling;
  }
}

/**
 * Ícono del sprite (Lucide). Decorativo (`aria-hidden`); el nombre accesible va en el botón que lo contiene.
 * Los atributos de trazo van en el <svg> porque los <symbol> del sprite no los heredan.
 */
export function icono(nombre) {
  const svg = document.createElementNS(SVG_NS, 'svg');
  for (const [n, v] of Object.entries({
    class: 'icono', 'aria-hidden': 'true', focusable: 'false', fill: 'none', stroke: 'currentColor',
    'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round',
  })) svg.setAttribute(n, v);
  const use = document.createElementNS(SVG_NS, 'use');
  const base = versionAssets ? `/assets/v/${encodeURIComponent(versionAssets)}` : '/assets';
  use.setAttribute('href', `${base}/img/iconos.svg#i-${encodeURIComponent(nombre)}`);
  svg.append(use);
  return svg;
}
