// Colores de etiqueta, de lista y de fondo, y utilidades de contraste (WCAG 2.x).
// Los nombres son los que valida el servidor (api/etiquetas.php, listas.php, proyectos.php) y los valores
// coinciden con css/colores.css (lo verifica test/js/contraste.test.js).

const BLANCO = '#FFFFFF';
const CARBON = '#2A2A2A';

function canal(c) {
  const v = c / 255;
  return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
}

function luminancia(hex) {
  const n = parseInt(hex.replace('#', ''), 16);
  return 0.2126 * canal((n >> 16) & 255) + 0.7152 * canal((n >> 8) & 255) + 0.0722 * canal(n & 255);
}

/** Relación de contraste WCAG entre dos colores `#RRGGBB` (1 a 21). */
export function contraste(hex1, hex2) {
  const a = luminancia(hex1);
  const b = luminancia(hex2);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

/** El color de texto (blanco o carbón) con más contraste sobre `hexFondo`. */
export function textoSobre(hexFondo) {
  return contraste(BLANCO, hexFondo) > contraste(CARBON, hexFondo) ? BLANCO : CARBON;
}

// Siete valores se ajustaron unos puntos respecto del diseño para llegar a contraste 4,5:1 con texto blanco o carbón.
export const ETIQUETAS = {
  'muddy-grey': '#7A736B', 'autumn-leafs': '#B0621C', 'morning-sky': '#5B9BD5', 'antique-blue': '#4E6E8E',
  'egg-yellow': '#F2C94C', 'desert-sand': '#D8B98A', 'dark-granite': '#4A4A4A', 'fresh-salad': '#6DBE45',
  'lagoon-blue': '#1C8191', 'midnight-blue': '#1F2E5A', 'light-orange': '#F5A65B', 'pumpkin-orange': '#E0731F',
  'light-concrete': '#BDB8B0', 'sunny-grass': '#98CC32', 'navy-blue': '#23395D', 'lilac-eyes': '#9F88B1',
  'apricot-red': '#E2725B', 'orange-peel': '#F28C28', 'silver-glint': '#A7A9AC', 'bright-moss': '#56812D',
  'deep-ocean': '#0F4C5C', 'summer-sky': '#62B6E6', 'berry-red': '#B3263E', 'light-cocoa': '#8D6E63',
  'grey-stone': '#6E6E6E', 'tank-green': '#4B5D3A', 'coral-green': '#2FA38A', 'sugar-plum': '#663399',
  'pink-tulip': '#E57AA5', 'shady-rust': '#8C4A2F',
  // Los 12 que el servidor también acepta (paridad con Planka); valores propios.
  'wet-rock': '#5C6B73', 'wet-moss': '#697D39', 'turquoise-sea': '#1FA6A0', 'lavender-fields': '#A99BD1',
  'piggy-red': '#E8908F', 'light-mud': '#A08F74', 'gun-metal': '#3B4A57', 'modern-green': '#48A363',
  'french-coast': '#3C79B6', 'sweet-lilac': '#C9A7D8', 'red-burgundy': '#7D1F33', 'pirate-gold': '#C99A2E',
};

/** Franja de 4 px arriba de la lista. */
export const COLORES_LISTA = {
  'berry-red': '#B3263E', 'pumpkin-orange': '#E0731F', 'lagoon-blue': '#1C8191', 'pink-tulip': '#E57AA5',
  'light-mud': '#A08F74', 'orange-peel': '#F28C28', 'bright-moss': '#56812D', 'antique-blue': '#4E6E8E',
  'dark-granite': '#4A4A4A', 'turquoise-sea': '#1FA6A0',
};

/** Fondos de color liso para un tablero. */
export const FONDOS_COLOR = {
  violeta: '#663399', ciruela: '#3D1F5C', carbon: '#2A2A2A', grafito: '#444444', lima: '#98CC32',
  lavanda: '#F0EBF5', oceano: '#0F4C5C', cielo: '#5B9BD5', bosque: '#4B5D3A', ladrillo: '#8C4A2F',
};

/** Nombres de los 25 degradados de fondo (el CSS está en css/colores.css). */
export const DEGRADADOS = [
  'old-lime', 'ocean-dive', 'tzepesch-style', 'jungle-mesh', 'strawberry-dust', 'purple-rose', 'sun-scream',
  'warm-rust', 'sky-change', 'green-eyes', 'blue-xchange', 'blood-orange', 'sour-peel', 'green-ninja', 'algae-green',
  'coral-reef', 'steel-grey', 'heat-waves', 'velvet-lounge', 'purple-rain', 'blue-steel', 'blueish-curve',
  'prism-light', 'green-mist', 'red-curtain',
];
