// Fechas: la API habla ISO 8601 UTC con milisegundos; la interfaz muestra y pide en la zona del navegador.
import { idioma } from './i18n.js';

const dos = (n) => String(n).padStart(2, '0');
const aFecha = (v) => (v instanceof Date ? v : new Date(v));
const locale = () => (idioma() === 'en' ? 'en-US' : 'es-AR');

/** ISO UTC → valor de `<input type="datetime-local">` (`YYYY-MM-DDTHH:mm`, hora local). Vacío si no hay fecha. */
export function isoALocalInput(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  return `${d.getFullYear()}-${dos(d.getMonth() + 1)}-${dos(d.getDate())}T${dos(d.getHours())}:${dos(d.getMinutes())}`;
}

/** Valor local (`YYYY-MM-DDTHH:mm[:ss]` o `YYYY-MM-DD` = 00:00) → ISO UTC. null si está vacío o no es válido. */
export function localInputAIso(valor) {
  const m = /^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(String(valor ?? '').trim());
  if (!m) return null;
  const [, a, mes, dia, hh = '0', mm = '0', ss = '0'] = m;
  const d = new Date(+a, +mes - 1, +dia, +hh, +mm, +ss);
  if (Number.isNaN(d.getTime()) || d.getMonth() !== +mes - 1 || d.getDate() !== +dia) return null;
  return d.toISOString();
}

/** Medianoche local del día de `fecha` (Date, ISO o milisegundos). */
export function inicioDeDia(fecha) {
  const d = new Date(aFecha(fecha).getTime());
  d.setHours(0, 0, 0, 0);
  return d;
}

/** ¿Caen el mismo día en la zona local? */
export function mismoDia(a, b) {
  const x = aFecha(a);
  const y = aFecha(b);
  return x.getFullYear() === y.getFullYear() && x.getMonth() === y.getMonth() && x.getDate() === y.getDate();
}

const UNIDADES = [
  ['year', 365 * 24 * 3600], ['month', 30 * 24 * 3600], ['week', 7 * 24 * 3600],
  ['day', 24 * 3600], ['hour', 3600], ['minute', 60],
];

function relativa(d, ahora) {
  const seg = (d.getTime() - ahora.getTime()) / 1000;
  const rtf = new Intl.RelativeTimeFormat(locale(), { numeric: 'auto' });
  if (Math.abs(seg) < 45) return rtf.format(0, 'second');
  for (const [unidad, tam] of UNIDADES) {
    if (Math.abs(seg) >= tam || unidad === 'minute') return rtf.format(Math.round(seg / tam), unidad);
  }
  return '';
}

/**
 * Fecha para mostrar. `corta`: "1 dic" (con año si no es el de `ahora`); `larga`: fecha completa con hora;
 * `relativa`: "hace 3 horas", "en 2 días". Vacío si no hay fecha.
 */
export function formatearFecha(iso, estilo = 'corta', ahora = new Date()) {
  if (!iso) return '';
  const d = aFecha(iso);
  if (Number.isNaN(d.getTime())) return '';
  if (estilo === 'relativa') return relativa(d, ahora);
  if (estilo === 'larga') {
    // En Argentina se usa reloj de 24 h (ICU da 12 h para es-AR).
    const reloj = idioma() === 'es' ? { hourCycle: 'h23' } : {};
    return new Intl.DateTimeFormat(locale(), { dateStyle: 'long', timeStyle: 'short', ...reloj }).format(d);
  }
  const opciones = { day: 'numeric', month: 'short' };
  if (d.getFullYear() !== ahora.getFullYear()) opciones.year = 'numeric';
  return new Intl.DateTimeFormat(locale(), opciones).format(d);
}
