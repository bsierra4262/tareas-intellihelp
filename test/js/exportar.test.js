import { test } from 'node:test';
import assert from 'node:assert/strict';
import { iniciarIdioma, t } from '../../app/web/assets/js/nucleo/i18n.js';
import { ErrorApi } from '../../app/web/assets/js/nucleo/api.js';
import { mensajeImportar, TRELLO_MAX_MB } from '../../app/web/assets/js/pantallas/espacio.js';

// Task 28: el diálogo de importar de Trello traduce el 422 de Planka.

test('mensajeImportar: 422 Invalid import file -> archivo inválido', () => {
  iniciarIdioma('es');
  assert.equal(mensajeImportar(new ErrorApi('Invalid import file', 422, 'E_UNPROCESSABLE_ENTITY')), t('crearTablero.archivoInvalido'));
});

test('mensajeImportar: topes y límite de subida -> demasiado grande', () => {
  iniciarIdioma('es');
  assert.equal(mensajeImportar(new ErrorApi('Import file exceeds limits', 422, 'E_UNPROCESSABLE_ENTITY')), t('crearTablero.archivoExcede'));
  assert.equal(mensajeImportar(new ErrorApi('Upload limit of 26214400 bytes exceeded', 422, 'E_UNPROCESSABLE_ENTITY')), t('crearTablero.archivoExcede'));
});

test('mensajeImportar: otros errores usan los mensajes comunes', () => {
  iniciarIdioma('es');
  assert.equal(mensajeImportar(new ErrorApi('Project not found', 404, 'E_NOT_FOUND')), t('error.noEncontrado'));
  assert.equal(mensajeImportar(new ErrorApi('x', 0)), t('error.red'));
});

test('TRELLO_MAX_MB coincide con TRELLO_MAX_BYTES del servidor', async () => {
  const { readFileSync } = await import('node:fs');
  const php = readFileSync(new URL('../../app/web/app/api/importar_trello.php', import.meta.url), 'utf8');
  const bytes = Number(/const TRELLO_MAX_BYTES = (\d+);/.exec(php)?.[1]);
  assert.equal(bytes, TRELLO_MAX_MB * 1048576);
});
