import { test } from 'node:test';
import assert from 'node:assert/strict';
import { formato, continuarLista, consultaMencion, textoMencion } from '../../app/web/assets/js/componentes/editor_markdown.js';

/** Aplica el reemplazo de formato() y devuelve el texto y lo seleccionado. */
function aplicar(tipo, texto, ini, fin, relleno = 'texto') {
  const r = formato(tipo, texto, ini, fin, relleno);
  const nuevo = texto.slice(0, r.desde) + r.insertar + texto.slice(r.hasta);
  return { texto: nuevo, sel: nuevo.slice(r.selDesde, r.selHasta) };
}

test('formato: negrita, cursiva y código envuelven la selección (o un relleno)', () => {
  assert.deepEqual(aplicar('negrita', 'hola mundo', 5, 10), { texto: 'hola **mundo**', sel: 'mundo' });
  assert.deepEqual(aplicar('cursiva', 'x', 1, 1), { texto: 'x_texto_', sel: 'texto' });
  assert.deepEqual(aplicar('codigo', 'a b', 2, 3), { texto: 'a `b`', sel: 'b' });
  assert.equal(aplicar('codigo', 'uno\ndos', 0, 7).texto, '```\nuno\ndos\n```\n');
});

test('formato: título, lista y checklist van al principio de cada línea y se pueden sacar', () => {
  assert.equal(aplicar('lista', 'a\nb', 0, 3).texto, '- a\n- b');
  assert.equal(aplicar('lista', '- a\n- b', 0, 7).texto, 'a\nb');
  assert.equal(aplicar('titulo', 'uno\ndos', 5, 5).texto, 'uno\n## dos');
  assert.equal(aplicar('checklist', '- a', 0, 3).texto, '- [ ] a');
});

test('formato: enlace selecciona la URL para escribirla', () => {
  assert.deepEqual(aplicar('enlace', 'ver doc', 4, 7, 'enlace'), { texto: 'ver [doc](https://)', sel: 'https://' });
});

test('continuarLista sigue viñetas, casillas y números; un ítem vacío termina la lista', () => {
  const r = continuarLista('- uno', 5);
  assert.deepEqual(r, { desde: 5, hasta: 5, insertar: '\n- ', cursor: 8 });
  assert.equal(continuarLista('- [x] hecho', 11).insertar, '\n- [ ] ');
  assert.equal(continuarLista('  9. nueve', 10).insertar, '\n  10. ');
  assert.deepEqual(continuarLista('a\n- ', 4), { desde: 2, hasta: 4, insertar: '', cursor: 2 });
  assert.equal(continuarLista('texto', 5), null);
  assert.equal(continuarLista('- uno', 2), null); // no al final de la línea
});

test('consultaMencion detecta @ pegado al cursor', () => {
  assert.deepEqual(consultaMencion('hola @an', 8), { inicio: 5, consulta: 'an' });
  assert.deepEqual(consultaMencion('@', 1), { inicio: 0, consulta: '' });
  assert.equal(consultaMencion('mail@algo', 9), null);
  assert.equal(consultaMencion('hola @an y', 10), null);
});

test('textoMencion arma @[Nombre](id) sin corchetes en el nombre', () => {
  assert.equal(textoMencion({ id: '12', name: 'Ana [Pérez]' }), '@[Ana Pérez](12)');
  assert.equal(textoMencion({ id: '7', name: '', username: 'bo' }), '@[bo](7)');
});
