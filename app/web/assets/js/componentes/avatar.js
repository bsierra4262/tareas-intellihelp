// Avatar de usuario: la foto si tiene (URL tal cual la da la API), si no las iniciales sobre un color fijo por id.
import { h, urlSegura } from '../nucleo/dom.js';

const COLORES = 8; // .avatar--c0 … .avatar--c7 en componentes.css

/** Hasta dos iniciales del nombre (o del usuario). */
export function iniciales(usuario) {
  const nombre = String(usuario?.name || usuario?.username || '?').trim();
  const partes = nombre.split(/\s+/).filter(Boolean);
  const letras = partes.length > 1 ? partes[0][0] + partes[partes.length - 1][0] : [...nombre].slice(0, 2).join('');
  return letras.toUpperCase();
}

function colorDe(id) {
  let n = 0;
  for (const c of String(id ?? '')) n = (n * 31 + c.charCodeAt(0)) >>> 0;
  return n % COLORES;
}

/** tamano: 'chico' (24 px) | 'mediano' (32 px) | 'grande' (64 px). Decorativo salvo que se pase `etiqueta`. */
export function avatar(usuario, { tamano = 'mediano', etiqueta = null } = {}) {
  const url = usuario?.avatar?.url;
  const caja = h('span', {
    class: ['avatar', `avatar--${tamano}`, `avatar--c${colorDe(usuario?.id)}`],
    role: etiqueta ? 'img' : null,
    'aria-label': etiqueta,
    'aria-hidden': etiqueta ? null : 'true',
  });
  if (url && urlSegura(url, 'src')) {
    const img = h('img', { class: 'avatar__foto', src: url, alt: '', loading: 'lazy', decoding: 'async' });
    img.addEventListener('error', () => img.replaceWith(iniciales(usuario)), { once: true });
    caja.append(img);
  } else {
    caja.append(iniciales(usuario));
  }
  return caja;
}
