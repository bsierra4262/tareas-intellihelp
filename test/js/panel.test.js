// Vistas Panel y Cronograma (Task 22): lo puro de pantallas/vistas/{panel,cronograma}.js. Zona UTC-3 (bin/test-js.sh).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crearStore } from '../../app/web/assets/js/nucleo/store.js';
import { datosPanel } from '../../app/web/assets/js/pantallas/vistas/panel.js';
import { barrasCronograma, moverBarra } from '../../app/web/assets/js/pantallas/vistas/cronograma.js';

const fixture = () => JSON.parse(readFileSync(new URL('./fixtures/tablero.json', import.meta.url), 'utf8'));
const local = (a, m, d, hh = 0, mm = 0) => new Date(a, m, d, hh, mm).toISOString();
const AHORA = new Date(2026, 10, 30, 12, 0); // 30/11/2026 12:00 local

function tablero() {
  const s = crearStore();
  s.aplicar(fixture(), 'boards');
  return s;
}
const suma = (xs) => xs.reduce((n, x) => n + x.valor, 0);
const por = (xs, etiqueta) => xs.find((x) => x.etiqueta === etiqueta);

test('datosPanel: porVencimiento cuenta las 6 tarjetas del fixture', () => {
  const d = datosPanel(tablero().estado, '10', null, AHORA);
  assert.equal(suma(d.porVencimiento), 6);
  const v = Object.fromEntries(d.porVencimiento.map((x) => [x.clave, x.valor]));
  // 30 vence el 1/12 23:59 (más de 24 h: futuro); 35 está hecha; las otras 4 no tienen vencimiento.
  assert.deepEqual(v, { vencido: 0, pronto: 0, futuro: 1, hecho: 1, sin: 4 });
  for (const x of d.porVencimiento) assert.match(x.color, /^--/);
});

test('datosPanel: porMiembro incluye "Sin asignar" y cuenta cada tarjeta en cada miembro', () => {
  const d = datosPanel(tablero().estado, '10', null, AHORA);
  assert.equal(por(d.porMiembro, 'Ana Pérez').valor, 2);
  assert.equal(por(d.porMiembro, 'Bruno Díaz').valor, 1);
  assert.equal(por(d.porMiembro, 'Sin asignar').valor, 4);
  assert.equal(d.porMiembro.at(-1).etiqueta, 'Sin asignar'); // siempre al final
});

test('datosPanel: por lista en el orden del tablero, por etiqueta con su color y el filtro', () => {
  const d = datosPanel(tablero().estado, '10', null, AHORA);
  assert.deepEqual(d.porLista.map((x) => [x.etiqueta, x.valor]), [['Haciendo', 2], ['Por hacer', 3], ['Hecho', 1]]);
  assert.deepEqual(por(d.porEtiqueta, 'Urgente'), { etiqueta: 'Urgente', valor: 1, color: '--etq-berry-red' });
  assert.equal(por(d.porEtiqueta, 'Cliente').valor, 2);
  assert.equal(por(d.porEtiqueta, 'Sin etiquetas').valor, 4);
  const f = datosPanel(tablero().estado, '10', (c) => c.listId === '20', AHORA);
  assert.equal(suma(f.porVencimiento), 3);
  assert.deepEqual(f.porLista.map((x) => x.valor), [0, 3, 0]);
});

test('datosPanel: no cuenta tarjetas de listas archivadas, de archivo o de otro tablero', () => {
  const s = tablero();
  s.lote(() => {
    s.upsert('lists', { id: '29', boardId: '10', type: 'archive', position: null, name: null });
    s.upsert('cards', { id: '90', boardId: '10', listId: '29', name: 'Archivada', position: 1, dueDate: null });
    s.upsert('cards', { id: '91', boardId: '11', listId: '99', name: 'Ajena', position: 1, dueDate: null });
  });
  assert.equal(suma(datosPanel(s.estado, '10', null, AHORA).porVencimiento), 6);
});

test('barrasCronograma por lista: un grupo por lista visible, barras ordenadas por inicio', () => {
  const s = tablero();
  s.lote(() => {
    // En "Por hacer": 31 con inicio 20/11 y vencimiento 28/11; 32 con inicio después del vencimiento (se recorta).
    s.upsert('cards', { ...s.estado.cards.get('31'), dueDate: local(2026, 10, 28, 18) });
    s.upsert('xCards', { id: '31', cardId: '31', startDate: local(2026, 10, 20, 9) });
    s.upsert('cards', { ...s.estado.cards.get('32'), dueDate: local(2026, 10, 25, 10) });
    s.upsert('xCards', { id: '32', cardId: '32', startDate: local(2026, 10, 27, 9) });
  });
  const grupos = barrasCronograma(s.estado, '10', null, { agrupar: 'lista' });
  assert.deepEqual(grupos.map((g) => g.grupo), ['Haciendo', 'Por hacer', 'Hecho']);
  const porHacer = grupos[1].barras;
  assert.deepEqual(porHacer.map((b) => [b.cardId, b.inicio, b.fin]), [
    ['31', '2026-11-20', '2026-11-28'],
    ['32', '2026-11-25', '2026-11-25'], // inicio después del vencimiento: barra de un día
    ['30', '2026-12-01', '2026-12-01'], // sin inicio: un día en el vencimiento (1/12 23:59 local)
  ]);
  assert.equal(grupos[0].barras.length, 0); // Haciendo: ninguna con vencimiento ("sin fechas")
  assert.equal(porHacer[2].color, '--etq-lagoon-blue'); // la primera etiqueta por posición (Cliente)
  // Rango: sólo las que se cruzan con [desde, hasta].
  const enRango = barrasCronograma(s.estado, '10', null, { agrupar: 'lista', desde: new Date(2026, 10, 26), hasta: new Date(2026, 10, 30) });
  assert.deepEqual(enRango[1].barras.map((b) => b.cardId), ['31']);
});

test('barrasCronograma por miembro: un grupo por persona con tarjetas y "Sin asignar" al final', () => {
  const grupos = barrasCronograma(tablero().estado, '10', null, { agrupar: 'miembro' });
  assert.deepEqual(grupos.map((g) => [g.grupo, g.barras.map((b) => b.cardId)]), [
    ['Ana Pérez', ['30']], ['Bruno Díaz', ['30']], ['Sin asignar', ['35']],
  ]);
});

test('moverBarra: mover corre las dos fechas; estirar cambia una sin cruzarlas', () => {
  const due = local(2026, 11, 3, 18);
  const start = local(2026, 11, 1, 9);
  assert.deepEqual(moverBarra({ dueDate: due, startDate: start }, 'mover', 2),
    { dueDate: local(2026, 11, 5, 18), startDate: local(2026, 11, 3, 9) });
  assert.deepEqual(moverBarra({ dueDate: due, startDate: null }, 'mover', -1), { dueDate: local(2026, 11, 2, 18) });
  assert.deepEqual(moverBarra({ dueDate: due, startDate: start }, 'fin', 1), { dueDate: local(2026, 11, 4, 18) });
  // El fin no pasa antes del día del inicio.
  assert.deepEqual(moverBarra({ dueDate: due, startDate: start }, 'fin', -5), { dueDate: local(2026, 11, 1, 18) });
  assert.deepEqual(moverBarra({ dueDate: due, startDate: start }, 'inicio', -3), { startDate: local(2026, 10, 28, 9) });
  assert.deepEqual(moverBarra({ dueDate: due, startDate: start }, 'inicio', 9), { startDate: local(2026, 11, 3, 9) });
  // Sin inicio, estirar el borde izquierdo crea uno (a las 00:00 de ese día).
  assert.deepEqual(moverBarra({ dueDate: due, startDate: null }, 'inicio', -2), { startDate: local(2026, 11, 1, 0) });
  assert.deepEqual(moverBarra({ dueDate: due, startDate: null }, 'inicio', 1), {});
  assert.deepEqual(moverBarra({ dueDate: due, startDate: start }, 'mover', 0), {});
});

test('graficos.css: cada color de dato de los gráficos tiene contraste >= 3:1 con su superficie', async () => {
  const { contraste } = await import('../../app/web/assets/js/nucleo/colores.js');
  const css = readFileSync(new URL('../../app/web/assets/css/graficos.css', import.meta.url), 'utf8');
  const bloques = css.split(/\{/).slice(1).map((b) => b.split('}')[0]);
  const conColores = bloques.filter((b) => b.includes('--grafico-serie:'));
  assert.equal(conColores.length, 3); // claro, [data-tema=oscuro] y prefers-color-scheme: dark
  conColores.forEach((b, i) => {
    const superficie = i === 0 ? '#FFFFFF' : '#333333';
    for (const [, nombre, hex] of b.matchAll(/--grafico-([a-z]+):\s*(#[0-9A-Fa-f]{6})/g)) {
      if (nombre === 'grilla') continue;
      assert.ok(contraste(hex, superficie) >= 3, `--grafico-${nombre} ${hex} sobre ${superficie}: ${contraste(hex, superficie).toFixed(2)}`);
    }
  });
});
