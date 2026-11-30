import { test } from 'node:test';
import assert from 'node:assert/strict';
import { iniciarIdioma, t } from '../../app/web/assets/js/nucleo/i18n.js';
import {
  nombreParaSubir, tamanoLegible, dominioDe, esUrlHttp, motivoError, imagenesDeTarjeta, MAX_NOMBRE,
} from '../../app/web/assets/js/pantallas/tarjeta/adjuntos.js';

test('nombreParaSubir: hasta 128 caracteres sin perder la extensión', () => {
  assert.equal(nombreParaSubir('informe.pdf'), 'informe.pdf');
  assert.equal(nombreParaSubir('  '), 'archivo');
  const largo = `${'a'.repeat(200)}.xlsx`;
  const n = nombreParaSubir(largo);
  assert.equal(n.length, MAX_NOMBRE);
  assert.ok(n.endsWith('….xlsx'));
});

test('tamanoLegible', () => {
  assert.equal(tamanoLegible(820, 'es'), '820 B');
  assert.equal(tamanoLegible(1.25 * 1048576, 'es'), '1,3 MB');
  assert.equal(tamanoLegible(1.25 * 1048576, 'en'), '1.3 MB');
  assert.equal(tamanoLegible(null, 'es'), '');
});

test('URL de enlaces: http(s) con host y su dominio', () => {
  assert.equal(esUrlHttp('https://www.intellihelp.tech/x?y=1'), true);
  assert.equal(esUrlHttp('javascript:alert(1)'), false);
  assert.equal(esUrlHttp('ftp://x.com'), false);
  assert.equal(esUrlHttp('https://'), false);
  assert.equal(dominioDe('https://www.intellihelp.tech/x'), 'intellihelp.tech');
  assert.equal(dominioDe('no es url'), '');
});

test('motivoError: el límite de tamaño del servidor, legible', () => {
  iniciarIdioma('es');
  assert.equal(motivoError({ status: 422, message: 'Upload limit of 52428800 bytes exceeded' }, t), 'supera el máximo de 50 MB');
  assert.equal(motivoError({ status: 413, message: 'HTTP 413' }, t), 'supera el tamaño máximo permitido');
  assert.equal(motivoError({ status: 422, message: 'No file was uploaded' }, t), 'No file was uploaded');
  assert.equal(motivoError({ status: 0 }, t), t('error.red'));
});

test('imagenesDeTarjeta: sólo archivos con miniatura, más nuevos primero', () => {
  const estado = { attachments: new Map([
    ['1', { id: '1', cardId: '5', type: 'file', createdAt: '2026-11-01T00:00:00.000Z', data: { thumbnailUrls: { outside360: 'x' } } }],
    ['2', { id: '2', cardId: '5', type: 'file', createdAt: '2026-11-02T00:00:00.000Z', data: { thumbnailUrls: null } }],
    ['3', { id: '3', cardId: '5', type: 'link', createdAt: '2026-11-03T00:00:00.000Z', data: { url: 'https://x' } }],
    ['4', { id: '4', cardId: '5', type: 'file', createdAt: '2026-11-04T00:00:00.000Z', data: { thumbnailUrls: { outside360: 'y' } } }],
    ['5', { id: '5', cardId: '6', type: 'file', createdAt: '2026-11-05T00:00:00.000Z', data: { thumbnailUrls: { outside360: 'z' } } }],
  ]) };
  assert.deepEqual(imagenesDeTarjeta(estado, '5').map((a) => a.id), ['4', '1']);
});
