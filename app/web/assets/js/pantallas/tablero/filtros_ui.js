// Popover "Filtros" del tablero: texto, personas, etiquetas y vencimiento, "Coincidir con cualquiera / con todas",
// el contador "n tarjetas coinciden" y "Limpiar". No guarda nada: cada cambio llama a `cambiar(filtro)` y el
// tablero lo pasa a la URL (navegar(…, {reemplazar: true})); `refrescar()` lo vuelve a leer (store, URL o atajos).
import { h, icono } from '../../nucleo/dom.js';
import { t, plural } from '../../nucleo/i18n.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { alternarValor, filtroVacio, hayFiltro, VENCIMIENTOS } from '../../nucleo/filtros.js';
import { abrirPopover } from '../../componentes/popover.js';
import { avatar } from '../../componentes/avatar.js';
import { muestraEtiqueta } from '../../componentes/selector_etiquetas.js';

const valores = (estado, tipo) => (estado[tipo] ? [...estado[tipo].values()] : []);
const ESPERA_TEXTO = 200;

/** Personas del tablero (sin quien mira: esa es "Mis tarjetas"), por nombre. */
function personas(estado, boardId, yoId) {
  return valores(estado, 'boardMemberships').filter((m) => m.boardId === boardId && m.userId !== yoId)
    .map((m) => estado.users?.get(m.userId)).filter(Boolean)
    .sort((a, b) => String(a.name ?? '').localeCompare(String(b.name ?? '')));
}

/**
 * Abre el popover junto a `ancla`. `filtro()` devuelve el vigente, `cambiar(f)` lo reemplaza, `coinciden()` da
 * `{n, total}`. Devuelve `{cerrar, refrescar}` (o el popover cerrado, si ya estaba abierto desde `ancla`).
 */
export function abrirFiltros(ancla, { store, boardId, yoId, filtro, cambiar, coinciden, alCerrar = null }) {
  const sufijo = Math.random().toString(36).slice(2, 8);
  let firmaListas = '';
  let espera = null;

  const contador = h('p', { class: 'filtros__contador', role: 'status' });
  const texto = h('input', { type: 'search', class: 'selector__campo', id: `filtros-texto-${sufijo}`, maxLength: 128,
    autocomplete: 'off', spellcheck: false, placeholder: t('filtros.textoAyuda') });
  texto.addEventListener('input', () => {
    clearTimeout(espera);
    espera = setTimeout(() => cambiar({ ...filtro(), texto: texto.value }), ESPERA_TEXTO);
  });
  texto.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); clearTimeout(espera); cambiar({ ...filtro(), texto: texto.value }); }
  });

  const casilla = (grupo, valor, ...contenido) => {
    const input = h('input', { type: 'checkbox', class: 'selector__casilla', 'data-grupo': grupo, 'data-valor': valor,
      onChange: () => cambiar({ ...filtro(), [grupo]: alternarValor(filtro()[grupo], valor) }) });
    return h('li', {}, h('label', { class: 'filtros__opcion' }, input, ...contenido));
  };
  const listaMiembros = h('ul', { class: 'filtros__lista', role: 'list' });
  const listaEtiquetas = h('ul', { class: 'filtros__lista', role: 'list' });

  const vence = h('select', { class: 'selector__campo', id: `filtros-vence-${sufijo}`,
    onChange: () => cambiar({ ...filtro(), vence: vence.value }) },
  h('option', { value: '' }, t('filtros.vence.todas')),
  VENCIMIENTOS.map((v) => h('option', { value: v }, t(`filtros.vence.${v}`))));

  const modo = h('select', { class: 'selector__campo', id: `filtros-modo-${sufijo}`,
    onChange: () => cambiar({ ...filtro(), modo: modo.value }) },
  h('option', { value: 'o' }, t('filtros.modoO')), h('option', { value: 'y' }, t('filtros.modoY')));

  const limpiar = h('button', { type: 'button', class: 'boton boton--chico', onClick: () => {
    texto.value = '';
    cambiar({ ...filtroVacio(), modo: filtro().modo });
    texto.focus();
  } }, icono('x'), t('filtros.limpiar'));

  const grupo = (titulo, ...hijos) => h('fieldset', { class: 'selector__fieldset filtros__grupo' },
    h('legend', { class: 'selector__etiqueta' }, titulo), ...hijos);

  const panel = h('div', { class: 'selector filtros' },
    h('p', { class: 'selector__titulo' }, t('filtros.titulo')),
    h('div', { class: 'filtros__grupo' },
      h('label', { class: 'selector__etiqueta', htmlFor: texto.id }, t('filtros.texto')), texto),
    grupo(t('filtros.personas'), listaMiembros),
    grupo(t('filtros.etiquetas'), listaEtiquetas),
    h('div', { class: 'filtros__grupo' },
      h('label', { class: 'selector__etiqueta', htmlFor: vence.id }, t('filtros.vencimiento')), vence),
    h('div', { class: 'filtros__grupo' },
      h('label', { class: 'selector__etiqueta', htmlFor: modo.id }, t('filtros.modo')), modo),
    h('div', { class: 'filtros__pie' }, contador, limpiar));

  function pintarListas() {
    const estado = store.estado;
    const gente = personas(estado, boardId, yoId);
    const etiquetas = valores(estado, 'labels').filter((l) => l.boardId === boardId).sort(porPosicion);
    const firma = JSON.stringify([gente.map((u) => [u.id, u.name, u.avatar?.url]), etiquetas.map((l) => [l.id, l.name, l.color])]);
    if (firma === firmaListas) return;
    firmaListas = firma;
    const foco = panel.contains(document.activeElement) ? document.activeElement.dataset?.valor : null;
    const yo = estado.users?.get(yoId);
    listaMiembros.replaceChildren(
      casilla('miembros', 'yo', yo ? avatar(yo, { tamano: 'chico' }) : null, h('span', {}, t('filtros.mias'))),
      casilla('miembros', 'ninguno', h('span', { class: 'filtros__icono' }, icono('user')), h('span', {}, t('filtros.sinMiembros'))),
      ...gente.map((u) => casilla('miembros', u.id, avatar(u, { tamano: 'chico' }), h('span', {}, u.name || u.username || ''))));
    listaEtiquetas.replaceChildren(
      casilla('etiquetas', 'ninguna', h('span', { class: 'filtros__icono' }, icono('tag')), h('span', {}, t('filtros.sinEtiquetas'))),
      ...etiquetas.map((l) => casilla('etiquetas', l.id, muestraEtiqueta(l))));
    if (foco) panel.querySelector(`input[data-valor="${CSS.escape(foco)}"]`)?.focus();
  }

  function refrescar() {
    if (pop.cerrado) return;
    pintarListas();
    const f = filtro();
    for (const input of panel.querySelectorAll('input[type=checkbox]')) {
      input.checked = f[input.dataset.grupo].includes(input.dataset.valor);
    }
    if (document.activeElement !== texto) texto.value = f.texto;
    vence.value = f.vence;
    modo.value = f.modo;
    const { n, total } = coinciden();
    contador.textContent = hayFiltro(f) ? plural('filtros.coinciden', n, { total }) : plural('filtros.total', total);
    limpiar.disabled = !hayFiltro(f);
  }

  const pop = abrirPopover(ancla, panel, {
    etiqueta: t('filtros.titulo'), clase: 'popover--selector popover--filtros',
    alCerrar: () => { pop.cerrado = true; clearTimeout(espera); quitar(); alCerrar?.(); },
  });
  if (!pop.panel.contains(panel)) return { cerrar: () => {}, refrescar: () => {} }; // ya estaba abierto: se cerró
  const quitar = store.suscribir(refrescar);
  refrescar();
  texto.focus();
  return { cerrar: () => pop.cerrar(), refrescar };
}
