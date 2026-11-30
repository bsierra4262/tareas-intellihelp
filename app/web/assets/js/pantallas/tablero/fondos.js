// Fondos de tablero: qué fondo le toca a un tablero (propio → el del espacio → --fondo) y el selector
// (10 colores, 25 degradados, imágenes del espacio y subir una). El fondo va en la variable --tablero-fondo
// con style.setProperty (CSP: nada de atributos style).
//
// Forma de un fondo elegido (la de xBoard.background): {type:'color'|'gradient'|'image', value?, imageId?} | null.
// El fondo de un espacio (Planka) sólo admite degradado o imagen: el selector se abre con `colores: false`.
import { h, icono, urlSegura } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { DEGRADADOS, FONDOS_COLOR, textoSobre } from '../../nucleo/colores.js';
import { abrirPopover } from '../../componentes/popover.js';

const CARBON = '#2A2A2A';
const DEFECTO = Object.freeze({ clase: 'fondo-tablero--defecto', variables: { '--tablero-fondo': 'var(--fondo)' } });

const esNombre = (v) => typeof v === 'string' && /^[a-z0-9-]+$/.test(v);

function buscarImagen(imagenes, id) {
  if (id == null || !imagenes) return null;
  const clave = String(id);
  if (imagenes instanceof Map) return imagenes.get(clave) ?? null;
  for (const img of imagenes) if (String(img?.id) === clave) return img;
  return null;
}

/** `url("…")` para CSS, o null si la URL no es segura. Las comillas y barras se escapan. */
function urlCss(url) {
  if (typeof url !== 'string' || !url || !urlSegura(url, 'src')) return null;
  return `url("${url.replace(/[\\"]/g, '\\$&').replace(/[\n\r\f]/g, '')}")`;
}

function deImagen(imagen, miniatura) {
  const url = urlCss((miniatura && imagen?.thumbnailUrls?.outside360) || imagen?.url);
  return url ? { clase: 'fondo-tablero--imagen', variables: { '--tablero-fondo': url } } : null;
}

function deFondo(fondo, imagenes, miniatura) {
  if (!fondo || typeof fondo !== 'object') return null;
  if (fondo.type === 'color' && esNombre(fondo.value) && Object.hasOwn(FONDOS_COLOR, fondo.value)) {
    const claro = textoSobre(FONDOS_COLOR[fondo.value]) === CARBON;
    return {
      clase: claro ? 'fondo-tablero--color fondo-tablero--claro' : 'fondo-tablero--color',
      variables: { '--tablero-fondo': `var(--fondo-${fondo.value})` },
    };
  }
  if (fondo.type === 'gradient' && esNombre(fondo.value) && DEGRADADOS.includes(fondo.value)) {
    return { clase: 'fondo-tablero--degradado', variables: { '--tablero-fondo': `var(--degradado-${fondo.value})` } };
  }
  if (fondo.type === 'image') return deImagen(buscarImagen(imagenes, fondo.imageId), miniatura);
  return null;
}

/** Fondo del espacio (Planka: backgroundType gradient|image) en la forma de xBoard.background, o null. */
export function fondoDeProyecto(proyecto) {
  if (proyecto?.backgroundType === 'gradient' && proyecto.backgroundGradient) {
    return { type: 'gradient', value: proyecto.backgroundGradient };
  }
  if (proyecto?.backgroundType === 'image' && proyecto.backgroundImageId != null) {
    return { type: 'image', imageId: String(proyecto.backgroundImageId) };
  }
  return null;
}

/**
 * Clase y variables CSS del fondo de un tablero. Prioridad: fondo propio (`xBoard.background`) → fondo del espacio
 * → `--fondo`. `imagenes`: arreglo o Map de backgroundImages. `miniatura`: usa la imagen chica (mosaicos).
 */
export function estiloFondo(xBoard, proyecto, imagenes, { miniatura = false } = {}) {
  return deFondo(xBoard?.background, imagenes, miniatura)
    ?? deFondo(fondoDeProyecto(proyecto), imagenes, miniatura)
    ?? { clase: DEFECTO.clase, variables: { ...DEFECTO.variables } };
}

/** Pone en `el` la clase y las variables de `estiloFondo` (quita las de un fondo anterior). */
export function aplicarFondo(el, estilo) {
  for (const c of [...el.classList]) if (c.startsWith('fondo-tablero--')) el.classList.remove(c);
  el.classList.add(...estilo.clase.split(' '));
  el.style.setProperty('--tablero-fondo', estilo.variables['--tablero-fondo']);
}

/** ¿Dos fondos son el mismo? */
export function mismoFondo(a, b) {
  if (!a || !b) return !a && !b;
  return a.type === b.type && (a.type === 'image' ? String(a.imageId) === String(b.imageId) : a.value === b.value);
}

// ---------- traer los xBoards que faltan (Inicio, Espacio) ----------

const pedidos = new Set();

/**
 * Pide `GET /api/x/boards/:id` de los tableros que todavía no tienen su xBoard en el store (de a 4) y guarda
 * sólo los xBoards. Cada tablero se pide una vez por sesión; después lo mantiene al día /changes (xBoardUpdate).
 */
export async function cargarFondosTableros(store, boardIds) {
  const faltan = boardIds.map(String).filter((id) => !store.estado.xBoards?.has(id) && !pedidos.has(id));
  for (const id of faltan) pedidos.add(id);
  const cola = [...faltan];
  async function trabajador() {
    while (cola.length) {
      const id = cola.shift();
      try {
        const r = await pedir('GET', `/api/x/boards/${encodeURIComponent(id)}`);
        for (const x of r?.included?.xBoards ?? []) store.upsert('xBoards', x);
      } catch (e) {
        pedidos.delete(id); // se vuelve a intentar la próxima vez que se muestre
        if (e?.status !== 404) console.warn('fondo del tablero', id, e);
      }
    }
  }
  await Promise.all(Array.from({ length: Math.min(4, cola.length) }, trabajador));
}

// ---------- selector ----------

function muestra({ etiqueta, variable, clase, elegido, alElegir }) {
  const b = h('button', {
    type: 'button', class: ['fondos__muestra', clase], 'aria-label': etiqueta, title: etiqueta,
    'aria-pressed': String(elegido), onClick: alElegir,
  }, h('span', { class: 'fondos__marca', 'aria-hidden': 'true' }, icono('check')));
  if (variable) b.style.setProperty('--muestra-fondo', variable);
  return b;
}

const nombreDegradado = (n) => n.replace(/-/g, ' ');

/**
 * Paleta de fondos para poner en un formulario o en un popover.
 * opciones: {actual, imagenes: backgroundImage[], alElegir(fondo|null), colores = true,
 *            subir?: (File, alProgreso) => Promise<backgroundImage>, sinFondo = true}
 * Devuelve el elemento; `elemento.fijarImagenes(lista)` actualiza las imágenes.
 */
export function paletaFondos({ actual = null, imagenes = [], alElegir, colores = true, subir = null, sinFondo = true }) {
  let elegido = actual;
  let listaImagenes = [...imagenes];
  const raiz = h('div', { class: 'fondos' });

  function elegir(fondo) {
    elegido = fondo;
    pintar();
    alElegir?.(fondo);
  }

  const entrada = h('input', { type: 'file', accept: 'image/*', class: 'solo-lectores', tabIndex: -1, 'aria-hidden': 'true' });
  const estadoSubida = h('p', { class: 'fondos__estado', role: 'status' });
  entrada.addEventListener('change', async () => {
    const archivo = entrada.files?.[0];
    entrada.value = '';
    if (!archivo || !subir) return;
    estadoSubida.textContent = t('fondo.subiendo', { pct: 0 });
    try {
      const img = await subir(archivo, (f) => { estadoSubida.textContent = t('fondo.subiendo', { pct: Math.round(f * 100) }); });
      estadoSubida.textContent = '';
      if (img?.id != null) {
        listaImagenes = [...listaImagenes.filter((x) => String(x.id) !== String(img.id)), img];
        elegir({ type: 'image', imageId: String(img.id) });
      }
    } catch (e) {
      estadoSubida.textContent = e?.status === 422 ? t('fondo.noEsImagen') : t('fondo.errorSubir');
    }
  });

  function seccion(titulo, ...hijos) {
    return h('div', { class: 'fondos__seccion', role: 'group', 'aria-label': titulo },
      h('p', { class: 'fondos__titulo', 'aria-hidden': 'true' }, titulo),
      h('div', { class: 'fondos__grilla' }, hijos));
  }

  function pintar() {
    const enfocado = raiz.contains(document.activeElement) ? document.activeElement.getAttribute('aria-label') : null;
    const secciones = [];
    if (sinFondo) {
      secciones.push(h('div', { class: 'fondos__seccion' },
        muestra({ etiqueta: t('fondo.ninguno'), clase: 'fondos__muestra--ninguno', elegido: !elegido, alElegir: () => elegir(null) })));
    }
    if (colores) {
      secciones.push(seccion(t('fondo.colores'), Object.keys(FONDOS_COLOR).map((v) => muestra({
        etiqueta: t(`fondo.color.${v}`), variable: `var(--fondo-${v})`,
        elegido: mismoFondo(elegido, { type: 'color', value: v }), alElegir: () => elegir({ type: 'color', value: v }),
      }))));
    }
    secciones.push(seccion(t('fondo.degradados'), DEGRADADOS.map((v) => muestra({
      etiqueta: nombreDegradado(v), variable: `var(--degradado-${v})`,
      elegido: mismoFondo(elegido, { type: 'gradient', value: v }), alElegir: () => elegir({ type: 'gradient', value: v }),
    }))));
    const deImagenes = listaImagenes.map((img) => {
      const v = urlCss(img.thumbnailUrls?.outside360 || img.url);
      if (!v) return null;
      return muestra({
        etiqueta: t('fondo.imagenN', { n: listaImagenes.indexOf(img) + 1 }), variable: v, clase: 'fondos__muestra--imagen',
        elegido: mismoFondo(elegido, { type: 'image', imageId: String(img.id) }),
        alElegir: () => elegir({ type: 'image', imageId: String(img.id) }),
      });
    });
    if (subir || deImagenes.some(Boolean)) {
      secciones.push(seccion(t('fondo.imagenes'), deImagenes,
        subir ? h('button', {
          type: 'button', class: 'fondos__muestra fondos__muestra--subir', 'aria-label': t('fondo.subir'), title: t('fondo.subir'),
          onClick: () => entrada.click(),
        }, icono('upload')) : null));
    }
    raiz.replaceChildren(...secciones, estadoSubida, entrada);
    if (enfocado) [...raiz.querySelectorAll('[aria-label]')].find((el) => el.getAttribute('aria-label') === enfocado)?.focus();
  }

  pintar();
  raiz.fijarImagenes = (lista) => { listaImagenes = [...lista]; pintar(); };
  return raiz;
}

/** Abre la paleta en un popover junto a `ancla`. Mismas opciones que paletaFondos. Devuelve `{cerrar}`. */
export function selectorFondo(ancla, { actual, imagenes, alElegir, ...resto }) {
  let pop = null;
  const paleta = paletaFondos({
    actual, imagenes, ...resto,
    alElegir: (fondo) => { alElegir?.(fondo); },
  });
  pop = abrirPopover(ancla, h('div', { class: 'fondos__popover' }, h('p', { class: 'fondos__cabecera' }, t('fondo.titulo')), paleta),
    { etiqueta: t('fondo.titulo'), clase: 'popover--fondos' });
  // El foco arranca en el fondo elegido (o en el primero).
  (paleta.querySelector('[aria-pressed=true]') ?? paleta.querySelector('button'))?.focus();
  return pop;
}
