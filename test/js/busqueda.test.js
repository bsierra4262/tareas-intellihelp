import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { normalizarBusqueda, consultaValida, urlBusqueda, filtrarBusqueda, recortar }
  from '../../app/web/assets/js/nucleo/busqueda.js';

const fixture = JSON.parse(readFileSync(new URL('./fixtures/busqueda.json', import.meta.url), 'utf8'));
const proyectos = [
  { id: '5', name: 'Oficina' },
  { id: '6', name: 'Comercial' },
  { id: '7', name: 'Cotizaciones y compras' },
];

test('normalizarBusqueda une cada tarjeta con su tablero, lista y espacio', () => {
  const r = normalizarBusqueda(fixture);
  assert.deepEqual(r.tarjetas.map((x) => x.card.id), ['31', '32', '33', '35']); // la 34 no tiene tablero: se descarta
  const [a, b, c, d] = r.tarjetas;
  assert.equal(a.board.name, 'Compras');
  assert.equal(a.list.name, 'Por hacer');
  assert.equal(a.proyecto.name, 'Oficina');
  assert.equal(a.archivada, false);
  assert.equal(b.archivada, true); // lista de tipo archive
  assert.equal(c.board.id, '11');
  assert.equal(c.archivada, false); // closed no es archivo
  assert.equal(d.list, null); // lista que no vino en included: se muestra igual
  assert.deepEqual(r.comentarios, []);
});

test('un tablero o tarjeta sin datos en included no rompe: se descarta', () => {
  const r = normalizarBusqueda(fixture);
  assert.deepEqual(r.tableros.map((x) => x.board.id), ['10', '12']); // el 97 no tiene su espacio en included
  assert.equal(r.tableros[1].proyecto.name, 'Comercial');
  assert.doesNotThrow(() => normalizarBusqueda(null));
  assert.doesNotThrow(() => normalizarBusqueda({}));
  assert.deepEqual(normalizarBusqueda({ items: { cards: [{ id: '1', boardId: '1', listId: '1' }], boards: [{ id: '2' }] } }),
    { tarjetas: [], tableros: [], espacios: [], comentarios: [] });
});

test('espacios: se filtran en el cliente por nombre, sin acentos ni mayúsculas', () => {
  assert.deepEqual(normalizarBusqueda(fixture, { q: 'COTIZACIONES', proyectos }).espacios.map((p) => p.id), ['7']);
  assert.deepEqual(normalizarBusqueda(fixture, { q: 'comérc', proyectos }).espacios.map((p) => p.id), ['6']);
  assert.deepEqual(normalizarBusqueda(fixture, { q: 'oficina compras', proyectos }).espacios, []);
  assert.deepEqual(normalizarBusqueda(fixture).espacios, []);
});

test('consultaValida: 2 a 128 caracteres después de recortar', () => {
  assert.equal(consultaValida(' a '), false);
  assert.equal(consultaValida('ab'), true);
  assert.equal(consultaValida(' ab '), true);
  assert.equal(consultaValida('x'.repeat(128)), true);
  assert.equal(consultaValida('x'.repeat(129)), false);
  assert.equal(consultaValida(null), false);
});

test('urlBusqueda codifica y limita', () => {
  assert.equal(urlBusqueda(' café y té ', 5), '/api/search?q=caf%C3%A9%20y%20t%C3%A9&limit=5');
  assert.equal(urlBusqueda('ab', 500), '/api/search?q=ab&limit=50');
  assert.equal(urlBusqueda('ab'), '/api/search?q=ab&limit=20');
});

test('filtrarBusqueda por espacio y por tablero', () => {
  const r = normalizarBusqueda(fixture, { q: 'cotiz', proyectos });
  const oficina = filtrarBusqueda(r, { proyectoId: '5' });
  assert.deepEqual(oficina.tarjetas.map((x) => x.card.id), ['31', '32', '33', '35']);
  assert.deepEqual(oficina.tableros.map((x) => x.board.id), ['10']);
  assert.deepEqual(oficina.espacios, []);
  const comercial = filtrarBusqueda(r, { proyectoId: '6' });
  assert.deepEqual(comercial.tarjetas, []);
  assert.deepEqual(comercial.tableros.map((x) => x.board.id), ['12']);
  const compras = filtrarBusqueda(r, { boardId: '11' });
  assert.deepEqual(compras.tarjetas.map((x) => x.card.id), ['33']);
  assert.deepEqual(compras.tableros, []);
  assert.equal(filtrarBusqueda(r, {}).tarjetas.length, 4);
});

test('recortar deja un fragmento de una línea con el término a la vista', () => {
  assert.equal(recortar(null, 'a'), '');
  assert.equal(recortar('corto', 'x'), 'corto');
  const largo = `${'palabra '.repeat(40)}cotizar${' final'.repeat(40)}`;
  const r = recortar(largo, 'cotizar', 80);
  assert.ok(r.includes('cotizar'));
  assert.ok(r.length <= 82);
  assert.ok(r.startsWith('…') && r.endsWith('…'));
  assert.ok(!r.includes('\n'));
  assert.equal(recortar('una\n\nlínea   con   espacios', 'x'), 'una línea con espacios');
});

test('recortar centra sin distinguir acentos ni mayúsculas', () => {
  const largo = `${'palabra '.repeat(40)}COTIZACIÓN${' final'.repeat(40)}`;
  assert.ok(recortar(largo, 'cotizacion', 80).includes('COTIZACIÓN'));
  assert.ok(recortar(largo.replace('COTIZACIÓN', 'cotización'), 'COTIZACIÓN', 80).includes('cotización'));
});
