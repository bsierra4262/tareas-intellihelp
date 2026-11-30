<?php
declare(strict_types=1);

// Tests del migrador Planka -> MariaDB: parser de COPY, conversión de tipos,
// migración del fixture mini_planka.sql y (opcional) del dump real.

require_once __DIR__ . '/../app/web/app/db.php';
require_once __DIR__ . '/../app/web/app/migracion/copy_parser.php';
require_once __DIR__ . '/../bin/migrar_planka.php';

/** Escribe $txt en un archivo temporal y devuelve la ruta. */
function mig_tmp(string $txt): string {
    $r = tempnam(sys_get_temp_dir(), 'mig');
    file_put_contents($r, $txt);
    return $r;
}

/** Borra una carpeta recursivamente (para limpiar los temporales de los tests). */
function mig_rm(string $dir): void {
    if (!is_dir($dir)) { return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

// ---- test_copy_escapes ----
// Nowdoc: las barras invertidas quedan tal cual, como en un pg_dump.
$bloque = <<<'COPYSQL'
COPY public.t (a, b, "position") FROM stdin;
a\tb\nc\\d	\N	1.5
\.

COPYSQL;
$ruta = mig_tmp($bloque);
$filas = iterator_to_array(leer_copys($ruta), false);
igual(1, count($filas), 'copy: una fila');
igual('t', $filas[0]['tabla'], 'copy: nombre de tabla');
igual(['a', 'b', 'position'], $filas[0]['columnas'], 'copy: columnas sin comillas');
igual("a\tb\nc\\d", $filas[0]['fila']['a'], 'copy: escapes \\t \\n \\\\ se desescapan');
igual(null, $filas[0]['fila']['b'], 'copy: \\N es null');
igual('1.5', $filas[0]['fila']['position'], 'copy: valor normal');
unlink($ruta);

// Escapes menos comunes: \N literal (no es NULL), hex, octal, \v \b \f.
$bloque2 = <<<'COPYSQL'
COPY public.t (a, b, c, d, e, f) FROM stdin;
\\N	\x41	\101	\v	\b	\f
\.

COPYSQL;
$ruta = mig_tmp($bloque2);
$f2 = iterator_to_array(leer_copys($ruta), false)[0]['fila'];
igual('\N', $f2['a'], 'copy: \\N es el texto \N, no NULL');
igual('A', $f2['b'], 'copy: \x41 -> A');
igual('A', $f2['c'], 'copy: \101 (octal) -> A');
igual("\v", $f2['d'], 'copy: \v');
igual("\x08", $f2['e'], 'copy: \b');
igual("\f", $f2['f'], 'copy: \f');
unlink($ruta);

// ---- test_tipos ----
igual(1, convertir_valor('boolean', 't'), 'tipos: t -> 1');
igual(0, convertir_valor('boolean', 'f'), 'tipos: f -> 0');
igual(null, convertir_valor('boolean', null), 'tipos: null sigue null');
igual('2026-07-13 17:11:20.183', convertir_valor('timestamp without time zone', '2026-07-13 17:11:20.183'), 'tipos: timestamp igual');
igual('{"a": "😀 ñ"}', convertir_valor('jsonb', '{"a": "😀 ñ"}'), 'tipos: jsonb con emoji igual');
igual('["a","b"]', convertir_valor('text[]', '{a,b}'), 'tipos: array {a,b}');
igual('[]', convertir_valor('text[]', '{}'), 'tipos: array vacío');
igual('["x y","c,d","q\"r"]', convertir_valor('text[]', '{"x y","c,d","q\"r"}'), 'tipos: array con comillas y escapes');
igual('1830710910872716973', convertir_valor('bigint', '1830710910872716973'), 'tipos: bigint queda como texto');

// ---- psql: conteos ----
$tmp = mig_tmp("\xEF\xBB\xBF          tabla          | filas \n-------------------------+-------\n action                  |   517\n session                 |    29\n(2 rows)\n");
igual(['action' => 517, 'session' => 29], leer_conteos_psql($tmp), 'verificar: parsea la tabla de psql (con BOM)');
unlink($tmp);

// ---- test_mini_migracion ----
$pdo = test_db();
db_usar($pdo);
$sqlMini = __DIR__ . '/casos/mini_planka.sql';
$origenDatos = sys_get_temp_dir() . '/mig_origen_' . getmypid();
$destinoDatos = sys_get_temp_dir() . '/mig_destino_' . getmypid();
mig_rm($origenDatos); mig_rm($destinoDatos);
mkdir($origenDatos . '/protected/user-avatars', 0777, true);
mkdir($origenDatos . '/private/attachments/x', 0777, true);
file_put_contents($origenDatos . '/protected/user-avatars/a.png', "PNG\0datos");
file_put_contents($origenDatos . '/private/attachments/x/b.txt', 'hola');

$res = migrar_planka($pdo, $sqlMini, ['datos' => $origenDatos, 'destino_datos' => $destinoDatos]);
$cuenta = fn(string $t): int => (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
igual(2, $cuenta('user_account'), 'mini: 2 usuarios');
igual(1, $cuenta('project'), 'mini: 1 proyecto');
igual(1, $cuenta('board'), 'mini: 1 board');
igual(2, $cuenta('list'), 'mini: 2 listas');
igual(3, $cuenta('card'), 'mini: 3 cards');
igual(3, $res['tablas']['card'], 'mini: el resumen informa filas por tabla');
igual(0, $cuenta('session'), 'mini: session se saltea');
igual(0, (int)$pdo->query('SELECT v FROM id_secuencia')->fetchColumn(), 'mini: next_id_seq no se migra (id_secuencia sigue en 0)');
igual(['1823434694511822128', '1823434694511822129', '1823434694511822130'],
    $pdo->query('SELECT CAST(id AS CHAR) FROM card ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'mini: IDs de card idénticos como texto');
igual("Línea 1\nLínea 2\tcon tab y barra \\", $pdo->query('SELECT description FROM project')->fetchColumn(), 'mini: texto con escapes intacto');
igual('{"total": 0, "startedAt": "2026-07-20T15:00:00.000Z", "nota": "🚀 ok"}',
    $pdo->query('SELECT CAST(stopwatch AS CHAR) FROM card WHERE id = 1823434694511822129')->fetchColumn(), 'mini: jsonb con emoji byte a byte');
igual('["cardCreate","card Update"]', $pdo->query('SELECT CAST(events AS CHAR) FROM webhook')->fetchColumn(), 'mini: text[] -> JSON');
igual('2026-07-20 15:39:14.471', $pdo->query("SELECT SUBSTRING(CAST(created_at AS CHAR), 1, 23) FROM card WHERE id = 1823434694511822128")->fetchColumn(), 'mini: milisegundos conservados');
igual(1, (int)$pdo->query('SELECT is_closed FROM card WHERE id = 1823434694511822129')->fetchColumn(), 'mini: boolean t -> 1');
igual(1.5e-05, (float)$pdo->query('SELECT position FROM card WHERE id = 1823434694511822130')->fetchColumn(), 'mini: double conservado');
igual("PNG\0datos", (string)file_get_contents($destinoDatos . '/protected/user-avatars/a.png'), 'datos: copia binaria con ruta relativa');
igual('hola', (string)file_get_contents($destinoDatos . '/private/attachments/x/b.txt'), 'datos: copia recursiva');
igual(2, $res['archivos'], 'datos: cuenta de archivos copiados');
mig_rm($origenDatos); mig_rm($destinoDatos);

// Protección contra doble importación.
$fallo = null;
try { migrar_planka($pdo, $sqlMini, []); } catch (RuntimeException $e) { $fallo = $e->getMessage(); }
ok($fallo !== null && str_contains($fallo, '--forzar'), 'mini: rechaza si user_account ya tiene filas');
igual(2, $cuenta('user_account'), 'mini: el rechazo no tocó nada');
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['user_account', 'project', 'board', 'list', 'card', 'webhook'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
$pdo->exec("INSERT INTO user_account (id, email, role, name, subscribe_to_own_cards, subscribe_to_card_when_commenting, turn_off_recent_card_highlighting, enable_favorites_by_default, default_editor_mode, default_home_view, default_projects_order, is_sso_user, is_deactivated) VALUES (1,'x@example.com','admin','X',0,0,0,0,'wysiwyg','groupedProjects','byDefault',0,0)");
$res2 = migrar_planka($pdo, $sqlMini, ['forzar' => true]);
igual(3, $res2['tablas']['card'], 'mini: --forzar permite importar igual');

// Verificación contra un archivo estilo psql.
$v = mig_tmp(" tabla | filas \n-------+-------\n card  |     3\n list  |     9\n(2 rows)\n");
igual(['list: esperado 9, hay 2'], verificar_conteos($pdo, leer_conteos_psql($v)), 'verificar: informa las diferencias');
unlink($v);

// ---- test_planka_real (solo con PLANKA_SQL) ----
$real = getenv('PLANKA_SQL');
if ($real !== false && $real !== '') {
    $pdo = test_db();
    db_usar($pdo);
    migrar_planka($pdo, $real, []);
    $esperados = leer_conteos_psql(dirname($real) . '/tablas-y-filas.txt');
    foreach (['migration', 'migration_lock', 'session'] as $x) { unset($esperados[$x]); }
    ok(count($esperados) >= 30, 'real: leí ' . count($esperados) . ' tablas de tablas-y-filas.txt');
    foreach ($esperados as $t => $n) {
        igual($n, (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(), "real: $t = $n filas");
    }
    foreach (['card' => 165, 'list' => 150, 'board' => 25, 'user_account' => 7, 'identity_provider_user' => 8, 'action' => 517, 'notification' => 400] as $t => $n) {
        igual($n, (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(), "real (brief): $t = $n");
    }
    igual([], verificar_conteos($pdo, $esperados), 'real: verificar_conteos sin diferencias');
    // Contenido de las columnas de texto largo: largo y MD5 en MariaDB vs. lo que sale del dump (sin imprimir contenido).
    foreach (['card' => 'description', 'project' => 'description', 'comment' => 'text'] as $t => $col) {
        $st = $pdo->prepare("SELECT CHAR_LENGTH(`$col`), MD5(`$col`) FROM `$t` WHERE id = ?");
        $revisadas = 0; $malas = 0; $maxLen = 0;
        foreach (leer_copys($real) as $r) {
            if ($r['tabla'] !== $t || ($r['fila'][$col] ?? null) === null) { continue; }
            $v = $r['fila'][$col];
            $st->execute([$r['fila']['id']]);
            $db = $st->fetch(PDO::FETCH_NUM);
            $revisadas++;
            $maxLen = max($maxLen, mb_strlen($v, 'UTF-8'));
            if ($db === false || (int)$db[0] !== mb_strlen($v, 'UTF-8') || $db[1] !== md5($v)) { $malas++; }
        }
        igual(0, $malas, "real: $t.$col idéntico en largo y MD5 ($revisadas filas con valor, máx $maxLen caracteres)");
    }
}
db_usar(null);
