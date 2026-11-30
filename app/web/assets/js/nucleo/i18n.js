// Textos de la interfaz: español rioplatense por defecto, inglés como alternativa.
// Claves con puntos sobre diccionarios anidados (i18n/es.js, i18n/en.js); `{nombre}` se reemplaza por vars.nombre.
// Plurales: la clave apunta a un objeto con las categorías de Intl.PluralRules (`one`, `other`...), `{n}` = cantidad.
import es from '../i18n/es.js';
import en from '../i18n/en.js';

const DICCIONARIOS = { es, en };
let actual = 'es';

/** Elige el idioma desde `user.language` de Planka (`en-*` → en; `es-*`, nulo u otro → es). */
export function iniciarIdioma(codigo) {
  actual = String(codigo ?? '').toLowerCase().startsWith('en') ? 'en' : 'es';
}

/** 'es' | 'en' */
export function idioma() {
  return actual;
}

function buscar(clave) {
  let v = DICCIONARIOS[actual];
  for (const parte of clave.split('.')) {
    if (v == null || typeof v !== 'object') return undefined;
    v = v[parte];
  }
  return v;
}

function reemplazar(texto, vars) {
  return texto.replace(/\{(\w+)\}/g, (todo, nombre) => (nombre in vars ? String(vars[nombre]) : todo));
}

/** Texto de `clave` con `vars` reemplazadas. Clave faltante: devuelve la clave y avisa por consola. */
export function t(clave, vars = {}) {
  const v = buscar(clave);
  if (typeof v !== 'string') {
    console.warn(`i18n: falta la clave "${clave}" (${actual})`);
    return clave;
  }
  return reemplazar(v, vars);
}

/** Texto en plural según `n` (`{n}` y demás `vars` se reemplazan). */
export function plural(clave, n, vars = {}) {
  const formas = buscar(clave);
  if (formas == null || typeof formas !== 'object') {
    console.warn(`i18n: falta el plural "${clave}" (${actual})`);
    return clave;
  }
  const categoria = new Intl.PluralRules(actual === 'en' ? 'en-US' : 'es-AR').select(n);
  const texto = formas[categoria] ?? formas.other;
  return typeof texto === 'string' ? reemplazar(texto, { ...vars, n }) : clave;
}
