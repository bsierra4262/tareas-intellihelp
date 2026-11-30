// Helpers de DOM. Sólo tocan `document` dentro de las funciones (el módulo se importa en node).
// Seguridad: el texto siempre va como nodo de texto; `h()` no acepta `innerHTML` ni `style`
// (la CSP `style-src 'self'` bloquea el atributo style: colores dinámicos con el.style.setProperty('--x', v)).

const SVG_NS = 'http://www.w3.org/2000/svg';
const PROHIBIDAS = new Set(['style', 'innerHTML', 'outerHTML', 'srcdoc']);
let versionAssets = null;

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
  if (PROHIBIDAS.has(nombre) || /^on/i.test(nombre)) throw new Error(`h(): atributo no permitido "${nombre}"`);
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
    if (PROHIBIDAS.has(clave)) throw new Error(`h(): propiedad no permitida "${clave}"`);
    if (clave === 'class') {
      const clases = Array.isArray(valor) ? valor.filter(Boolean).join(' ') : valor;
      if (clases) el.className = clases;
    } else if (/^on[A-Z]/.test(clave)) {
      if (typeof valor === 'function') el.addEventListener(clave.slice(2).toLowerCase(), valor);
    } else if (clave === 'attrs') {
      for (const [n, v] of Object.entries(valor ?? {})) ponerAtributo(el, n, v);
    } else if (clave.startsWith('aria-') || clave.startsWith('data-') || clave === 'role') {
      ponerAtributo(el, clave, valor);
    } else if (valor !== undefined) {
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
  const usados = new Set();
  let ref = padre.firstElementChild;
  for (const item of items) {
    const k = clave(item);
    let el = existentes.get(k);
    if (el && !usados.has(el)) {
      actualizar?.(el, item);
    } else {
      el = crear(item);
      claves.set(el, k);
    }
    usados.add(el);
    if (el !== ref) padre.insertBefore(el, ref);
    else ref = ref.nextElementSibling;
  }
  for (const el of [...padre.children]) {
    if (!usados.has(el)) el.remove();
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
