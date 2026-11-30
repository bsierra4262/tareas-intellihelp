import { test } from 'node:test';
import assert from 'node:assert/strict';
import { marked } from '../../app/web/assets/vendor/marked-15.0.7/marked.esm.js';
import { textoMenciones, prepararMarkdown, markdownAHtml } from '../../app/web/assets/js/nucleo/markdown.js';

test('textoMenciones: @[Nombre](id) pasa a @Nombre y junta los ids', () => {
  assert.deepEqual(textoMenciones('hola @[Ana Pérez](12) y @[Bo](34)'), { texto: 'hola @Ana Pérez y @Bo', ids: ['12', '34'] });
  assert.deepEqual(textoMenciones('sin menciones'), { texto: 'sin menciones', ids: [] });
  assert.deepEqual(textoMenciones(null), { texto: '', ids: [] });
  // Un id que no es numérico no es una mención.
  assert.deepEqual(textoMenciones('@[x](abc)'), { texto: '@[x](abc)', ids: [] });
  // El mismo usuario dos veces cuenta una vez.
  assert.deepEqual(textoMenciones('@[A](1) @[A](1)').ids, ['1']);
});

test('prepararMarkdown escapa el HTML del usuario', () => {
  const s = prepararMarkdown('<img src=x onerror=alert(1)>');
  assert.ok(!s.includes('<img'), s);
  assert.ok(s.includes('&lt;img'), s);
  assert.ok(!prepararMarkdown('<script>window.__xss=1</script>').includes('<script'));
  assert.equal(prepararMarkdown('a & b'), 'a &amp; b');
});

test('prepararMarkdown: mención a span con data-user-id y el nombre escapado', () => {
  const s = prepararMarkdown('@[<b>x</b>](5)');
  assert.ok(s.includes('data-user-id="5"'), s);
  assert.ok(s.includes('class="mencion"'), s);
  assert.ok(!s.includes('<b>'), s);
  assert.ok(s.includes('&lt;b&gt;x&lt;/b&gt;'), s);
  // Comillas en el nombre no salen del atributo ni del texto.
  assert.ok(!prepararMarkdown('@[a"b](7)').includes('a"b'));
});

test('prepararMarkdown no toca el código (marked lo escapa solo)', () => {
  assert.equal(prepararMarkdown('usá `<div>` acá'), 'usá `<div>` acá');
  const bloque = '```\n<b>&</b> @[A](1)\n```';
  assert.equal(prepararMarkdown(bloque), bloque);
  // Citas y listas siguen funcionando (no se escapa >).
  assert.equal(prepararMarkdown('> cita'), '> cita');
});

test('markdownAHtml: Markdown de verdad, sin HTML del usuario y con casillas como texto', () => {
  const html = markdownAHtml('**hola** <img src=x onerror=alert(1)>\n- [ ] a\n- [x] b', marked);
  assert.ok(html.includes('<strong>hola</strong>'), html);
  assert.ok(!html.includes('<img'), html);
  assert.ok(!html.includes('<input'), html);
  assert.ok(html.includes('md-tarea'), html);
  const codigo = markdownAHtml('`<b>&</b>`', marked);
  assert.ok(codigo.includes('<code>&lt;b&gt;&amp;&lt;/b&gt;</code>'), codigo);
  const mencion = markdownAHtml('hola @[Ana](12)', marked);
  assert.ok(mencion.includes('<span class="mencion" data-user-id="12">@Ana</span>'), mencion);
  // Un salto de línea simple es un salto (como en los comentarios de Planka).
  assert.ok(markdownAHtml('a\nb', marked).includes('<br>'));
});
