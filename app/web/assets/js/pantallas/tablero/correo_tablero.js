// Correo a este tablero (Task 26): vista del menú del tablero. Muestra la dirección (xBoard.emailAddress) para copiar,
// y a quien edita le deja activarlo o desactivarlo, elegir la lista donde caen las tarjetas y generar otra dirección.
// - PATCH /api/x/boards/:id {emailEnabled | emailListId}; POST /api/x/boards/:id/email/regenerate. La respuesta es el
//   xBoard entero y va al store (también llega por /changes como xBoardUpdate).
// - Con el correo a tablero apagado en el servidor (xBoard.emailAvailable false) sólo se explica que no está disponible.
import { h, icono } from '../../nucleo/dom.js';
import { t } from '../../nucleo/i18n.js';
import { pedir } from '../../nucleo/api.js';
import { avisar } from '../../nucleo/avisos.js';
import { porPosicion } from '../../nucleo/selectores.js';
import { confirmar } from '../../componentes/confirmar.js';
import { mensajeError } from './lista.js';

const enc = encodeURIComponent;

/** Contenido de la vista "Correo a este tablero". `ctx` = {store, boardId, caps()}. */
export function vistaCorreo({ store, boardId, caps }) {
  const xb = store.estado.xBoards?.get(boardId) ?? {};
  const editar = caps().editar;
  const id = (k) => `menu-tablero-${boardId}-correo-${k}`;

  async function guardar(metodo, ruta, cuerpo) {
    try {
      const r = await pedir(metodo, ruta, cuerpo);
      if (r?.item) store.upsert('xBoards', { ...store.estado.xBoards?.get(boardId), ...r.item });
      return true;
    } catch (e) {
      console.error(e);
      avisar(mensajeError(e), { tipo: 'error' });
      return false;
    }
  }
  const actualizar = (cambios) => guardar('PATCH', `/api/x/boards/${enc(boardId)}`, cambios);

  if (!xb.emailAvailable) {
    return [h('p', { class: 'menu-tablero__ayuda', role: 'status' }, t('correoTablero.noDisponible'))];
  }

  const partes = [h('p', { class: 'menu-tablero__ayuda' }, t('correoTablero.ayuda'))];
  if (editar) {
    partes.push(h('div', { class: 'menu-tablero__ajuste' },
      h('label', { class: 'selector__check', htmlFor: id('activo') },
        h('input', { type: 'checkbox', id: id('activo'), class: 'selector__casilla', checked: !!xb.emailEnabled,
          onChange: async (e) => {
            const caja = e.currentTarget;
            if (!await actualizar({ emailEnabled: caja.checked })) caja.checked = !caja.checked;
          } }),
        t('correoTablero.activar'))));
  }
  if (!xb.emailEnabled || !xb.emailAddress) {
    if (!editar) partes.push(h('p', { class: 'archivo__estado' }, t('correoTablero.desactivado')));
    return partes;
  }

  const direccion = h('input', { type: 'text', id: id('direccion'), value: xb.emailAddress, readOnly: true,
    autocomplete: 'off', spellcheck: false, onFocus: (e) => e.currentTarget.select() });
  partes.push(h('div', { class: 'campo' },
    h('label', { htmlFor: direccion.id }, t('correoTablero.direccion')), direccion,
    h('button', { type: 'button', class: 'boton', onClick: async () => {
      try {
        await navigator.clipboard.writeText(xb.emailAddress);
        avisar(t('correoTablero.copiada'), { tipo: 'ok' });
      } catch {
        direccion.focus();
        avisar(t('correoTablero.copiarFallo'), { tipo: 'error' });
      }
    } }, icono('copy'), t('correoTablero.copiar'))));

  if (editar) {
    const listas = [...(store.estado.lists?.values() ?? [])]
      .filter((l) => l.boardId === boardId && l.type === 'active').sort(porPosicion);
    const lista = h('select', { id: id('lista'), class: 'selector__campo',
      onChange: () => actualizar({ emailListId: lista.value || null }) },
    h('option', { value: '', selected: !xb.emailListId }, t('correoTablero.primeraLista')),
    listas.map((l) => h('option', { value: l.id, selected: xb.emailListId === l.id }, l.name || t('actividad.sinNombre'))));
    partes.push(h('div', { class: 'campo' }, h('label', { htmlFor: lista.id }, t('correoTablero.lista')), lista));
    partes.push(h('button', { type: 'button', class: 'boton archivo__mas', 'aria-haspopup': 'dialog', onClick: async () => {
      if (!await confirmar(t('correoTablero.regenerarTexto'), { aceptar: t('correoTablero.regenerar') })) return;
      if (await guardar('POST', `/api/x/boards/${enc(boardId)}/email/regenerate`)) avisar(t('correoTablero.regenerada'), { tipo: 'ok' });
    } }, icono('refresh-cw'), t('correoTablero.regenerar')));
  }
  return partes;
}
