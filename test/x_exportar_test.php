<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Task 28: exportar (GET /api/x/boards/:id/export?format=json|csv) e importar de Trello
//  (POST /api/projects/:projectId/boards con importType=trello, ruling P22).
// ============================================================

$DATOS_EXP = sys_get_temp_dir() . '/tareas_exportar_' . getmypid();
@mkdir($DATOS_EXP, 0700, true);
$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba', 'datos_dir' => $DATOS_EXP];
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$fecha = '2026-01-01 10:00:00.000';

fx_usuario(1, 'admin');        // manager del proyecto 10, editor del board 100
fx_usuario(2, 'boardUser');    // editor del board 100
fx_usuario(3, 'boardUser');    // viewer del board 100
fx_usuario(4, 'boardUser');    // sin membresía
fx_usuario(5, 'boardUser');    // dueño del board secreto 900 (otro proyecto)
q("UPDATE user_account SET password = 'hash-secreto-de-clave' WHERE id IN (1, 2)");
fx_proyecto(10, 'Proyecto X');
fx_manager(20, 10, 1);
fx_board(100, 10, 'Mi tablero');
fx_membresia(1001, 100, 10, 1, 'editor');
fx_membresia(1002, 100, 10, 2, 'editor');
fx_membresia(1003, 100, 10, 3, 'viewer');
fx_lista(200, 100, 'active', 65536, 'Hacer');
fx_lista(202, 100, 'archive', null, null);
fx_lista(203, 100, 'trash', null, null);
fx_card(300, 100, 200, 'Tarjeta normal', 65536, 2);
fx_card(301, 100, 200, '=HYPERLINK("http://malo.test","clic")', 131072, 2);
fx_card(302, 100, 200, "-2+3;\"comillas\"\nsalto", 196608, 2);
fx_card(311, 100, 202, 'Tarjeta archivada', 65536, 2);
q('UPDATE card SET position = NULL, prev_list_id = 200 WHERE id = 311');
fx_card(312, 100, 203, 'En papelera', 65536, 2);
q("UPDATE card SET description = 'Desc', comments_total = 1, due_date = '2026-03-01 12:00:00.000', is_due_completed = 1 WHERE id = 300");
fx_insertar('comment', ['id' => 700, 'card_id' => 300, 'user_id' => 2, 'text' => 'Un comentario', 'created_at' => $fecha]);
fx_insertar('comment', ['id' => 701, 'card_id' => 311, 'user_id' => 2, 'text' => 'Comentario en archivada', 'created_at' => $fecha]);
fx_insertar('action', ['id' => 710, 'card_id' => 300, 'board_id' => 100, 'user_id' => 2, 'type' => 'createCard',
    'data' => json_encode(['card' => ['name' => 'Tarjeta normal']]), 'created_at' => $fecha]);
fx_insertar('label', ['id' => 400, 'board_id' => 100, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('card_label', ['id' => 401, 'card_id' => 300, 'label_id' => 400, 'created_at' => $fecha]);
fx_insertar('card_membership', ['id' => 450, 'card_id' => 300, 'user_id' => 2, 'created_at' => $fecha]);
fx_insertar('task_list', ['id' => 500, 'card_id' => 300, 'position' => 65536, 'name' => 'Pasos', 'show_on_front_of_card' => 1,
    'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 510, 'task_list_id' => 500, 'position' => 65536, 'name' => 'Uno', 'is_completed' => 1, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 511, 'task_list_id' => 500, 'position' => 131072, 'name' => 'Dos', 'is_completed' => 0, 'created_at' => $fecha]);
fx_insertar('task_list', ['id' => 520, 'card_id' => 311, 'position' => 65536, 'name' => 'Checklist archivada', 'show_on_front_of_card' => 1,
    'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('x_tarjeta', ['card_id' => 300, 'fecha_inicio' => '2026-02-01 09:00:00.000', 'es_plantilla' => 0]);
// Un espejo en el board 100 de una tarjeta de un board que el usuario 2 no ve.
fx_proyecto(90, 'Proyecto secreto');
fx_manager(91, 90, 5);
fx_board(900, 90, 'SECRETOboard');
fx_membresia(9001, 900, 90, 5, 'editor');
fx_membresia(9002, 900, 90, 1, 'editor');
fx_lista(910, 900, 'active', 65536, 'SECRETOlista');
fx_card(920, 900, 910, 'SECRETOtarjeta', 65536, 5);
q('INSERT INTO x_espejo (id, card_id, board_id, list_id, posicion, creador_user_id, created_at) VALUES (950, 920, 100, 200, 65536, 1, ?)', [$fecha]);

// ---- test_export_json_completo ----
$r = fx_llamar('GET', '/api/x/boards/100/export?format=json', 2);
ok($r instanceof RespuestaArchivo, 'test_export_json_completo: responde con un archivo');
if ($r instanceof RespuestaArchivo) {
    $crudo = (string)file_get_contents($r->ruta);
    $j = json_decode($crudo, true);
    igual('tareas-intellihelp/1', $j['formato'] ?? null, 'test_export_json_completo: formato');
    ok(is_string($j['exportadoAt'] ?? null) && es_fecha_iso($j['exportadoAt']), 'test_export_json_completo: exportadoAt ISO');
    igual('100', $j['board']['id'] ?? null, 'test_export_json_completo: board');
    $ids = fn(string $clave) => array_map(fn($x) => (string)$x['id'], $j['included'][$clave] ?? []);
    $cards = $ids('cards'); sort($cards);
    igual(['300', '301', '302', '311', '312'], $cards, 'test_export_json_completo: tarjetas activas, archivadas y de la papelera');
    $coms = $ids('comments'); sort($coms);
    igual(['700', '701'], $coms, 'test_export_json_completo: comentarios (también de la archivada)');
    igual(['710'], $ids('actions'), 'test_export_json_completo: actividad');
    ok(in_array('520', $ids('taskLists'), true) && in_array('500', $ids('taskLists'), true), 'test_export_json_completo: checklists de activas y archivadas');
    igual(['510', '511'], $ids('tasks'), 'test_export_json_completo: tareas');
    igual(['400'], $ids('labels'), 'test_export_json_completo: etiquetas');
    ok(in_array('300', $ids('xCards'), true), 'test_export_json_completo: extras x (xCards)');
    igual(['950'], $ids('mirrors'), 'test_export_json_completo: espejos');
    igual([true, null], [array_key_exists('source', $j['included']['mirrors'][0] ?? []), $j['included']['mirrors'][0]['source'] ?? null], 'test_export_json_completo: el espejo de un tablero ajeno sale sin source');
    ok(!str_contains($crudo, 'SECRETO'), 'test_export_json_completo: nada del tablero que no ve');
    ok(!str_contains($crudo, 'hash-secreto') && !str_contains($crudo, '"password"') && !str_contains($crudo, 'apiKeyHash')
        && !str_contains($crudo, 'api_key_hash'), 'test_export_json_completo: sin password ni api_key_hash de usuarios');
    $usuarios = $ids('users'); sort($usuarios);
    igual(['1', '2', '3'], $usuarios, 'test_export_json_completo: usuarios (miembros y autores), una vez cada uno');
    igual(false, $r->enLinea, 'test_export_json_completo: se descarga (attachment)');
    igual('no-store', $r->cache, 'test_export_json_completo: no-store');
    ok(str_starts_with($r->mime, 'application/json'), 'test_export_json_completo: application/json');
    ok((bool)preg_match('/^Mi tablero-\d{4}-\d{2}-\d{2}\.json$/', (string)$r->nombre), 'test_export_json_completo: nombre <tablero>-AAAA-MM-DD.json: ' . $r->nombre);
    ok(str_starts_with(str_replace('\\', '/', $r->ruta), str_replace('\\', '/', $DATOS_EXP) . '/tmp/'), 'test_export_json_completo: el archivo va en datos_dir/tmp');
    $h = cabeceras_archivo($r, strlen($crudo));
    ok(str_starts_with($h['Content-Disposition'] ?? '', 'attachment; filename="Mi tablero-'), 'test_export_json_completo: Content-Disposition attachment');
}
// El viewer también exporta (ve el tablero).
$r = fx_llamar('GET', '/api/x/boards/100/export', 3);
ok($r instanceof RespuestaArchivo, 'test_export_json_completo: el viewer exporta; sin format = json');

// ---- test_export_csv_formula ----
$r = fx_llamar('GET', '/api/x/boards/100/export?format=csv', 2);
ok($r instanceof RespuestaArchivo, 'test_export_csv_formula: responde con un archivo');
if ($r instanceof RespuestaArchivo) {
    $csv = (string)file_get_contents($r->ruta);
    ok(str_starts_with($csv, "\xEF\xBB\xBF"), 'test_export_csv_formula: UTF-8 con BOM');
    $lineas = explode("\r\n", substr($csv, 3));
    igual('ID;Tarjeta;Lista;Etiquetas;Miembros;Inicio;Vencimiento;Hecho;Checklist;Descripción;Creada;Actualizada;URL', $lineas[0],
        'test_export_csv_formula: encabezados');
    ok(str_contains($csv, '"\'=HYPERLINK(""http://malo.test"",""clic"")"'), 'test_export_csv_formula: =HYPERLINK sale como \'=HYPERLINK');
    ok(str_contains($csv, "\"'-2+3;\"\"comillas\"\"\nsalto\""), 'test_export_csv_formula: - prefijado, ; comillas y salto entre comillas');
    ok(str_contains($csv, '"300";"Tarjeta normal";"Hacer";"Urgente";"Usuario 2";"2026-02-01T09:00:00.000Z";"2026-03-01T12:00:00.000Z";"Sí";"1/2";"Desc"'),
        'test_export_csv_formula: fila completa (etiquetas, miembros, inicio, vencimiento, hecho, checklist)');
    ok(str_contains($csv, '"https://tareas.test/cards/300"'), 'test_export_csv_formula: URL de la tarjeta');
    ok(str_contains($csv, '"311";"Tarjeta archivada";"Archivo"'), 'test_export_csv_formula: archivadas con lista "Archivo"');
    ok(!str_contains($csv, 'SECRETO'), 'test_export_csv_formula: sin el espejo ajeno');
    ok(str_starts_with($r->mime, 'text/csv'), 'test_export_csv_formula: text/csv');
    ok(str_ends_with((string)$r->nombre, '.csv'), 'test_export_csv_formula: nombre .csv');
}
igual("'=1", x_csv_celda_segura('=1'), 'test_export_csv_formula: =');
igual("'+1", x_csv_celda_segura('+1'), 'test_export_csv_formula: +');
igual("'@a", x_csv_celda_segura('@a'), 'test_export_csv_formula: @');
igual("'\tx", x_csv_celda_segura("\tx"), 'test_export_csv_formula: tab');
igual("'\rx", x_csv_celda_segura("\rx"), 'test_export_csv_formula: CR');
igual('normal', x_csv_celda_segura('normal'), 'test_export_csv_formula: texto común sin tocar');
igual("'  =1+1", x_csv_celda_segura('  =1+1'), 'test_export_csv_formula: = después de espacios');
igual("'
@SUM(A1)", x_csv_celda_segura("
@SUM(A1)"), 'test_export_csv_formula: @ después de un salto');
igual("'＝HYPERLINK(1)", x_csv_celda_segura('＝HYPERLINK(1)'), 'test_export_csv_formula: ＝ de ancho completo');
igual("'＋1", x_csv_celda_segura('＋1'), 'test_export_csv_formula: ＋ de ancho completo');
igual("'－1", x_csv_celda_segura('－1'), 'test_export_csv_formula: － de ancho completo');
igual("'＠a", x_csv_celda_segura('＠a'), 'test_export_csv_formula: ＠ de ancho completo');
igual('  hola', x_csv_celda_segura('  hola'), 'test_export_csv_formula: espacios con texto común sin tocar');
igual('Ácido', x_csv_celda_segura('Ácido'), 'test_export_csv_formula: multibyte común sin tocar');

// ---- test_export_sin_acceso ----
$r = fx_llamar('GET', '/api/x/boards/100/export?format=json', 4);
igual([404, 'E_NOT_FOUND'], [$r->status ?? null, $r->cuerpo['code'] ?? null], 'test_export_sin_acceso: sin membresía 404');
$r = fx_llamar('GET', '/api/x/boards/999/export?format=json', 1);
igual(404, $r->status ?? null, 'test_export_sin_acceso: tablero inexistente 404');
$r = fx_llamar('GET', '/api/x/boards/100/export?format=xml', 2);
igual(400, $r->status ?? null, 'test_export_sin_acceso: formato desconocido 400');
$r = fx_llamar('GET', '/api/x/boards/100/export?format=json', null);
igual(401, $r->status ?? null, 'test_export_sin_acceso: sin credenciales 401');

// ---- test_export_disco_lleno ----
// Un stream que acepta los primeros N bytes y después no escribe nada (como un disco lleno o la cuota agotada):
// el export tiene que fallar, nunca servir un archivo truncado como si estuviera bien.
if (!class_exists('ExpDiscoLleno', false)) {
    final class ExpDiscoLleno {
        public static int $cupo = 0;
        public static string $escrito = '';
        public $context;
        public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool { self::$escrito = ''; return true; }
        public function stream_write(string $data): int {
            $n = max(0, min(strlen($data), self::$cupo - strlen(self::$escrito)));
            self::$escrito .= substr($data, 0, $n);
            return $n;
        }
        public function stream_flush(): bool { return true; }
        public function stream_close(): void {}
        public function stream_eof(): bool { return true; }
        public function stream_stat(): array { return []; }
    }
    stream_wrapper_register('explleno', 'ExpDiscoLleno');
}
$expLleno = function (int $cupo, callable $escribir): ?Throwable {
    ExpDiscoLleno::$cupo = $cupo;
    $fh = fopen('explleno://x', 'wb');
    try { $escribir($fh); return null; } catch (Throwable $e) { return $e; } finally { fclose($fh); }
};
$e = $expLleno(5, fn($fh) => x_escribir($fh, 'hola mundo'));
ok($e instanceof RuntimeException, 'test_export_disco_lleno: x_escribir tira si no se escribió todo');
igual(null, $expLleno(100, fn($fh) => x_escribir($fh, 'hola mundo')), 'test_export_disco_lleno: con lugar no tira');
$uExp = q('SELECT * FROM user_account WHERE id = 2')->fetch();
$baseExp = x_exportar_base('100', $uExp);
foreach ([10, 400] as $cupo) {
    ok($expLleno($cupo, fn($fh) => x_exportar_csv($fh, $baseExp)) instanceof RuntimeException,
        "test_export_disco_lleno: el CSV falla si el disco se llena a los $cupo bytes");
    ok($expLleno($cupo, fn($fh) => x_exportar_json($fh, $baseExp, '100', $uExp)) instanceof RuntimeException,
        "test_export_disco_lleno: el JSON falla si el disco se llena a los $cupo bytes");
}
igual(null, $expLleno(1 << 24, fn($fh) => x_exportar_csv($fh, $baseExp)), 'test_export_disco_lleno: con lugar el CSV no tira');

// ---- test_importar_trello ----
$archivoTrello = function (string $contenido): array {
    $tmp = tempnam(sys_get_temp_dir(), 'trello');
    file_put_contents($tmp, $contenido);
    return ['importFile' => ['tmp_name' => $tmp, 'name' => 'trello.json', 'size' => strlen($contenido), 'error' => UPLOAD_ERR_OK]];
};
$fixture = (string)file_get_contents(__DIR__ . '/casos/trello_chico.json');
$antesEventos = $cuenta('cambio', "evento = 'boardCreate'");
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Importado', 'position' => '65536', 'importType' => 'trello'], $archivoTrello($fixture));
igual(200, $r->status ?? null, 'test_importar_trello: 200 ' . json_encode($r->cuerpo['message'] ?? $r->cuerpo['problems'] ?? ''));
$nb = (string)($r->cuerpo['item']['id'] ?? '0');
igual('Importado', $r->cuerpo['item']['name'] ?? null, 'test_importar_trello: devuelve el board como Planka');
igual(1, count($r->cuerpo['included']['boardMemberships'] ?? []), 'test_importar_trello: con la membresía del creador');
$activas = q("SELECT name FROM list WHERE board_id = ? AND type = 'active' ORDER BY position", [$nb])->fetchAll(PDO::FETCH_COLUMN);
igual(['Por hacer', 'Hecho', 'Vieja'], $activas, 'test_importar_trello: listas en orden de pos, nombres sin caracteres de control');
igual(1, $cuenta('list', "board_id = ? AND type = 'archive'", [$nb]), 'test_importar_trello: una lista archive');
igual(1, $cuenta('list', "board_id = ? AND type = 'trash'", [$nb]), 'test_importar_trello: una lista trash');
igual(1, $cuenta('x_lista', 'list_id IN (SELECT id FROM list WHERE board_id = ? AND name = ?)', [$nb, 'Vieja']), 'test_importar_trello: la lista cerrada queda archivada');
$etq = q('SELECT name, color FROM label WHERE board_id = ? ORDER BY position', [$nb])->fetchAll();
igual([['Urgente', 'fresh-salad'], [null, 'berry-red'], ['Sin color', 'muddy-grey'], ['Rara', 'muddy-grey']],
    array_map(fn($e) => [$e['name'], $e['color']], $etq), 'test_importar_trello: etiquetas con colores válidos');
$porLista = q("SELECT c.name, l.name AS lista, l.type FROM card c JOIN list l ON l.id = c.list_id WHERE c.board_id = ?
               ORDER BY l.type, l.position, c.position", [$nb])->fetchAll();
igual([['Segunda', 'Por hacer'], ['Primera tarjeta', 'Por hacer'], ['Sin título', 'Hecho'], ['En lista vieja', 'Vieja'], ['Archivada', null]],
    array_map(fn($c) => [$c['name'], $c['lista']], $porLista), 'test_importar_trello: tarjetas en su lista, en orden; la cerrada en archive; la de lista desconocida no');
$c1 = q1("SELECT * FROM card WHERE board_id = ? AND name = 'Primera tarjeta'", [$nb]);
igual(['Descripción **markdown**', '2026-05-01 15:00:00.000', 1, 1, '1'],
    [$c1['description'] ?? null, $c1['due_date'] ?? null, (int)($c1['is_due_completed'] ?? -1), (int)($c1['comments_total'] ?? -1), (string)($c1['creator_user_id'] ?? '')],
    'test_importar_trello: descripción, vencimiento, hecho, contador de comentarios y creador');
igual('2026-04-20 12:00:00.000', qv('SELECT fecha_inicio FROM x_tarjeta WHERE card_id = ?', [$c1['id'] ?? 0]), 'test_importar_trello: fecha de inicio');
$arch = q1("SELECT * FROM card WHERE board_id = ? AND name = 'Archivada'", [$nb]);
igual([true, null, 'Hecho'], [is_array($arch), $arch['position'] ?? null, qv('SELECT name FROM list WHERE id = ?', [$arch['prev_list_id'] ?? 0])],
    'test_importar_trello: archivada sin posición y con prev_list_id');
igual(null, qv("SELECT due_date FROM card WHERE board_id = ? AND name = 'Sin título'", [$nb]), 'test_importar_trello: fecha inválida se ignora');
$etiquetasC1 = q('SELECT l.name FROM card_label cl JOIN label l ON l.id = cl.label_id WHERE cl.card_id = ? ORDER BY l.position', [$c1['id'] ?? 0])->fetchAll(PDO::FETCH_COLUMN);
igual(['Urgente', null], $etiquetasC1, 'test_importar_trello: etiquetas de la tarjeta (la desconocida se saltea)');
igual(['1'], array_map('strval', q('SELECT user_id FROM card_membership WHERE card_id = ?', [$c1['id'] ?? 0])->fetchAll(PDO::FETCH_COLUMN)),
    'test_importar_trello: miembros sólo si existen y son del tablero (no se crean usuarios ni membresías)');
igual(1, $cuenta('board_membership', 'board_id = ?', [$nb]), 'test_importar_trello: no se agregan miembros al tablero');
igual(5, $cuenta('user_account'), 'test_importar_trello: no se crean usuarios');
$tl = q('SELECT * FROM task_list WHERE card_id = ?', [$c1['id'] ?? 0])->fetchAll();
igual(['Pasos'], array_column($tl, 'name'), 'test_importar_trello: checklist (la huérfana no)');
$tareas = q('SELECT name, is_completed, assignee_user_id FROM task WHERE task_list_id = ? ORDER BY position', [$tl[0]['id'] ?? 0])->fetchAll();
igual([['Paso uno', 1, null], ['Paso dos', 0, '1']],
    array_map(fn($t) => [$t['name'], (int)$t['is_completed'], $t['assignee_user_id'] === null ? null : (string)$t['assignee_user_id']], $tareas),
    'test_importar_trello: ítems en orden, hechos y asignados sólo a miembros del tablero');
$com = q('SELECT * FROM comment WHERE card_id = ?', [$c1['id'] ?? 0])->fetchAll();
igual(1, count($com), 'test_importar_trello: un comentario (el de tarjeta inexistente y las otras acciones no)');
ok(str_starts_with((string)($com[0]['text'] ?? ''), 'Un comentario de Trello') && str_contains((string)($com[0]['text'] ?? ''), 'Usuario Dos'),
    'test_importar_trello: comentario con el autor original anotado');
igual('1', (string)($com[0]['user_id'] ?? ''), 'test_importar_trello: el comentario queda a nombre de quien importa');
$adj = q('SELECT type, name, data FROM attachment WHERE card_id = ? ORDER BY name', [$c1['id'] ?? 0])->fetchAll();
igual([['link', 'Enlace', 'https://ejemplo.com/doc'], ['link', 'Subido', 'https://trello.com/1/cards/c1/attachments/a2/download/x.png']],
    array_map(fn($a) => [$a['type'], $a['name'], json_decode($a['data'], true)['url'] ?? null], $adj),
    'test_importar_trello: adjuntos sólo como enlaces http(s), nunca se bajan; javascript: se descarta');
igual(0, $cuenta('uploaded_file'), 'test_importar_trello: no se guardó ningún archivo');
ok($cuenta('cambio', "evento = 'boardCreate'") > $antesEventos, 'test_importar_trello: emite boardCreate');
$r2 = fx_llamar('GET', "/api/boards/$nb", 1);
igual(200, $r2->status, 'test_importar_trello: el board importado se lee');
igual(4, count($r2->cuerpo['included']['cards'] ?? []), 'test_importar_trello: GET board trae las 4 tarjetas de listas activas');

// ---- test_importar_invalido ----
$tableros = $cuenta('board');
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello('{no es json'));
igual([422, 'E_UNPROCESSABLE_ENTITY', 'Invalid import file'], [$r->status ?? null, $r->cuerpo['code'] ?? null, $r->cuerpo['message'] ?? null],
    'test_importar_invalido: JSON roto 422 Invalid import file');
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello('{"name":"x"}'));
igual([422, 'Invalid import file'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: sin lists/cards 422');
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello('[1,2,3]'));
igual(422, $r->status ?? null, 'test_importar_invalido: un array no es un tablero');
$hondo = str_repeat('[', 200) . str_repeat(']', 200);
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'],
    $archivoTrello('{"lists":[],"cards":[],"x":' . $hondo . '}'));
igual(422, $r->status ?? null, 'test_importar_invalido: JSON demasiado profundo 422');
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], []);
igual([422, 'Invalid import file'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: sin archivo 422 Invalid import file (como antes)');
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'asana'], $archivoTrello($fixture));
igual(400, $r->status ?? null, 'test_importar_invalido: importType desconocido 400');
// Tope de entidades: más tarjetas que el máximo -> 422 sin crear nada.
$muchas = ['lists' => [['id' => 'L', 'name' => 'L', 'pos' => 1]], 'cards' => []];
for ($i = 0; $i <= TRELLO_MAX_TARJETAS; $i++) { $muchas['cards'][] = ['id' => "c$i", 'name' => 'x', 'idList' => 'L', 'pos' => $i]; }
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello(json_encode($muchas)));
igual([422, 'Import file exceeds limits'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: más tarjetas que el tope 422');
// Más miembros que el tope, demasiadas referencias en una tarjeta y referencias que suman más que el total.
$conMiembros = ['lists' => [['id' => 'L', 'name' => 'L', 'pos' => 1]], 'cards' => [], 'members' => []];
for ($i = 0; $i <= TRELLO_MAX_MIEMBROS; $i++) { $conMiembros['members'][] = ['id' => "m$i", 'username' => "m$i"]; }
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello(json_encode($conMiembros)));
igual([422, 'Import file exceeds limits'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: más miembros que el tope 422');
$unaTarjeta = ['lists' => [['id' => 'L', 'name' => 'L', 'pos' => 1]],
    'cards' => [['id' => 'c', 'name' => 'x', 'idList' => 'L', 'idLabels' => array_fill(0, TRELLO_MAX_REFERENCIAS_TARJETA + 1, 'l1')]]];
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello(json_encode($unaTarjeta)));
igual([422, 'Import file exceeds limits'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: demasiadas etiquetas en una tarjeta 422');
$refs = ['lists' => [['id' => 'L', 'name' => 'L', 'pos' => 1]], 'cards' => []];
$porTarjeta = TRELLO_MAX_REFERENCIAS_TARJETA;
for ($i = 0; $i <= intdiv(TRELLO_MAX_ENTIDADES, $porTarjeta); $i++) {
    $refs['cards'][] = ['id' => "c$i", 'name' => 'x', 'idList' => 'L', 'idMembers' => array_fill(0, $porTarjeta, 'm')];
}
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello(json_encode($refs)));
igual([422, 'Import file exceeds limits'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: las referencias cuentan para el total 422');
// Archivo más grande que el límite de importación.
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'],
    $archivoTrello('{"lists":[],"cards":[],"relleno":"' . str_repeat('a', TRELLO_MAX_BYTES) . '"}'));
igual([422, 'Import file exceeds limits'], [$r->status ?? null, $r->cuerpo['message'] ?? null], 'test_importar_invalido: archivo de más 422');
igual($tableros, $cuenta('board'), 'test_importar_invalido: ningún tablero creado');
// Sin ser manager: 404 como antes, aunque mande archivo.
$r = fx_llamar('POST', '/api/projects/10/boards', 2, ['name' => 'Malo', 'position' => 65536, 'importType' => 'trello'], $archivoTrello($fixture));
igual(404, $r->status ?? null, 'test_importar_invalido: no manager 404');
// Si algo falla a mitad de la importación, no queda nada (transacción).
q("CREATE TRIGGER t28_falla BEFORE INSERT ON comment FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'falla'");
try {
    $falla = null;
    try { fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'A medias', 'position' => 65536, 'importType' => 'trello'], $archivoTrello($fixture)); }
    catch (Throwable $e) { $falla = $e; }
    ok($falla !== null, 'test_importar_invalido: la falla a mitad sube');
    igual(0, $cuenta('board', "name = 'A medias'"), 'test_importar_invalido: rollback, sin board a medias');
} finally {
    q('DROP TRIGGER IF EXISTS t28_falla');
}
// Sin importType: el alta normal sigue igual.
$r = fx_llamar('POST', '/api/projects/10/boards', 1, ['name' => 'Normal', 'position' => 65536]);
igual([200, 2], [$r->status ?? null, $cuenta('list', 'board_id = ?', [(string)($r->cuerpo['item']['id'] ?? 0)])],
    'test_importar_invalido: sin importType crea el tablero vacío como siempre');

// Limpieza
foreach (glob("$DATOS_EXP/tmp/*") ?: [] as $f) { @unlink($f); }
@rmdir("$DATOS_EXP/tmp");
@rmdir($DATOS_EXP);
