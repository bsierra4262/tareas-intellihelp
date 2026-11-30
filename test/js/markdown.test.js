import { test } from 'node:test';
import assert from 'node:assert/strict';
import { marked } from '../../app/web/assets/vendor/marked-15.0.7/marked.esm.js';
import { textoMenciones, prepararMarkdown, markdownAHtml, URI_PERMITIDA, CONFIG_PURIFY } from '../../app/web/assets/js/nucleo/markdown.js';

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

test('prepararMarkdown escapa también dentro del código (no se esquiva con backticks) y deja las citas', () => {
  assert.ok(!prepararMarkdown('\\`<img src=x onerror=1>`').includes('<img'));
  assert.ok(!prepararMarkdown('```\n<b>x</b>\n```').includes('<b>'));
  assert.ok(!prepararMarkdown('    <b>x</b>').includes('<b>'));
  // Las menciones no se convierten dentro del código.
  assert.ok(!prepararMarkdown('`@[A](1)`').includes('mencion'));
  assert.equal(prepararMarkdown('> cita'), '> cita');
  // Los autoenlaces quedan como Markdown.
  assert.equal(prepararMarkdown('<https://a.com/x?b=1>'), '<https://a.com/x?b=1>');
  assert.equal(prepararMarkdown('<ana@intellihelp.tech>'), '<ana@intellihelp.tech>');
});

test('markdownAHtml: ningún truco de código deja pasar HTML y el código se ve tal cual (sin doble escape)', () => {
  const html = (t) => markdownAHtml(t, marked);
  for (const malo of ['\\`<img src=x onerror=1>`', '``a`<img src=x onerror=1>`', '`a\n<img src=x onerror=1>`',
    '    <img src=x onerror=1>', '- item\n\n      <img src=x onerror=1>', '~~~\n<img src=x onerror=1>\n~~~', '<img src=x onerror=1>']) {
    assert.ok(!html(malo).includes('<img'), `${malo} → ${html(malo)}`);
  }
  assert.ok(html('`<b>&amp;</b>`').includes('<code>&lt;b&gt;&amp;amp;&lt;/b&gt;</code>'));
  assert.ok(html('    <b>&</b>').includes('<pre><code>&lt;b&gt;&amp;&lt;/b&gt;'));
  assert.ok(html('`a\n<b>`').includes('<code>a &lt;b&gt;</code>'));
  assert.ok(html('```\nx & <y>\n```').includes('<code>x &amp; &lt;y&gt;'));
  const auto = html('<https://a.com>');
  assert.ok(auto.includes('<a href="https://a.com">https://a.com</a>'), auto);
  assert.ok(!auto.includes('%3E'));
  assert.ok(html('[x](/boards/1)').includes('<a href="/boards/1">x</a>'));
  assert.ok(html('[x](http://a.com?b=1&c=2)').includes('href="http://a.com?b=1&amp;c=2"'));
});

test('URI_PERMITIDA: http(s), mailto, rutas propias y anclas; nada más', () => {
  for (const ok of ['/boards/1', 'https://a.com', 'http://a.com', 'mailto:a@b.c', '#x', 'HTTPS://A.COM']) assert.ok(URI_PERMITIDA.test(ok), ok);
  for (const no of ['//evil.com', '/\\evil.com', 'javascript:alert(1)', 'JavaScript:x', 'data:text/html,x', 'vbscript:x', 'boards/1', 'ftp://x']) {
    assert.ok(!URI_PERMITIDA.test(no), no);
  }
  assert.equal(CONFIG_PURIFY.ALLOWED_URI_REGEXP, URI_PERMITIDA);
  for (const tag of ['style', 'iframe', 'form', 'input']) assert.ok(CONFIG_PURIFY.FORBID_TAGS.includes(tag), tag);
  assert.ok(CONFIG_PURIFY.FORBID_ATTR.includes('style'));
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

test('markdownAHtml: las comillas del alt de una imagen no salen del atributo y una mención ahí es texto', () => {
  const html = markdownAHtml('![a"b onerror=x](https://x.test/y.png)', marked);
  assert.ok(html.includes('alt="a&quot;b onerror=x"'), html);
  const conMencion = markdownAHtml('![hola @[Ana "x"](2)](https://x.test/y.png)', marked);
  assert.ok(conMencion.includes('alt="hola @Ana &quot;x&quot;"'), conMencion);
  assert.ok(!conMencion.includes('<span'), conMencion);
  // Y una mención fuera de la imagen sigue siendo mención.
  assert.ok(markdownAHtml('![i](https://x.test/y.png) @[Bo](3)', marked).includes('data-user-id="3"'));
});

test('markdownAHtml: una mención en el título de un enlace no rompe el enlace', () => {
  const html = markdownAHtml('[link](https://x.test "titulo @[Ana](2)") y @[Bo](3)', marked);
  assert.ok(html.includes('<a href="https://x.test" title="titulo @Ana">link</a>'), html);
  assert.ok(html.includes('<span class="mencion" data-user-id="3">@Bo</span>'), html);
  const simple = markdownAHtml("[l](https://x.test 'de @[Ana](2)')", marked);
  assert.ok(simple.includes('title="de @Ana"'), simple);
  // En el código no cambia nada.
  assert.ok(markdownAHtml('`[l](u "t @[Ana](2)")`', marked).includes('@[Ana](2)'));
});
