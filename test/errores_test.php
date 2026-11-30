<?php
declare(strict_types=1);

// ============================================================
//  Errores PHP: warnings que tiran, deprecations/notices que solo van al log, y el front
//  controller que responde JSON 500 limpio aunque el bootstrap esté roto o haya un fatal.
// ============================================================

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/errores.php';

// ---- display_errors apagado y warnings como excepciones ----
$antesDisplay = ini_get('display_errors');
ini_set('display_errors', '1');
instalar_manejo_errores();
igual('0', ini_get('display_errors'), 'errores: display_errors queda apagado');
igual('1', ini_get('log_errors'), 'errores: log_errors queda prendido');
$cap = null;
try { $x = []; echo $x['no_existe']; } catch (ErrorException $e) { $cap = $e; }
ok($cap !== null, 'errores: un warning se vuelve ErrorException (clean 500 en index.php)');
$cap = null;
try { @file_get_contents('/no/existe/nunca'); } catch (ErrorException $e) { $cap = $e; }
ok($cap === null, 'errores: el operador @ sigue silenciando');
restore_error_handler();
ini_set('display_errors', (string)$antesDisplay);

// El front controller de punta a punta: con display_errors=1 en el php de afuera, un warning en un
// handler sale como JSON 500 limpio y sin rutas del servidor.
$tmp = sys_get_temp_dir() . '/tareas_front_' . getmypid();
@mkdir($tmp);
file_put_contents("$tmp/rutas.php", "<?php ruta('GET', '/api/boom', function (array \$p) { \$a = []; echo \$a['x']; });");
// En Windows el php de desarrollo trae las extensiones apagadas (ver bin/test.sh); en el servidor ya vienen.
$ini = ['-d', 'display_errors=1', '-d', 'html_errors=0'];
if (PHP_OS_FAMILY === 'Windows') {
    $ini = array_merge($ini, ['-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=curl', '-d', 'extension=pdo_mysql']);
}
$script = '<?php $_SERVER["REQUEST_METHOD"] = "GET"; $GLOBALS["_config_app"] = [];' . "\n"
    . 'require ' . var_export(realpath(__DIR__ . '/../app/web/app/errores.php'), true) . '; instalar_manejo_errores();' . "\n"
    . 'require ' . var_export(realpath(__DIR__ . '/../app/web/app/bootstrap.php'), true) . '; require ' . var_export("$tmp/rutas.php", true) . ';' . "\n"
    . 'try { despachar("GET", "/api/boom"); } catch (RespuestaApi $r) { emitir_respuesta($r); } catch (Throwable $e) { emitir_respuesta(new RespuestaApi(500, ["code" => "E_INTERNAL", "message" => "Internal server error"])); }';
file_put_contents("$tmp/front.php", $script);
$cmd = escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $ini)) . ' ' . escapeshellarg("$tmp/front.php") . (PHP_OS_FAMILY === 'Windows' ? ' 2>NUL' : ' 2>/dev/null');
if (!function_exists('shell_exec') || in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
    echo "  [SALTEADA] front controller de punta a punta: este PHP tiene shell_exec deshabilitado
";   // el hosting lo bloquea
} else {
    $salida = (string)shell_exec($cmd);
    $j = json_decode($salida, true);
    igual('E_INTERNAL', $j['code'] ?? null, 'errores: front controller con display_errors=1 emite JSON 500 limpio');
    ok(!str_contains($salida, 'Warning') && !str_contains($salida, $tmp), 'errores: la salida no trae warnings ni rutas del servidor');
}
@unlink("$tmp/rutas.php"); @unlink("$tmp/front.php"); @rmdir($tmp);

// ---- deprecations y notices: al log, sin tirar ----
$antesLog = ini_get('error_log');
$logTmp = sys_get_temp_dir() . '/tareas_errlog_' . getmypid() . '.log';
@unlink($logTmp);
ini_set('error_log', $logTmp);
instalar_manejo_errores();
$cap = null;
try { trigger_error('viejo', E_USER_DEPRECATED); } catch (ErrorException $e) { $cap = $e; }
ok($cap === null, 'errores: deprecated no tira');
$cap = null;
try { trigger_error('avisito', E_USER_NOTICE); } catch (ErrorException $e) { $cap = $e; }
ok($cap === null, 'errores: notice no tira');
$log = (string)@file_get_contents($logTmp);
ok(str_contains($log, 'viejo'), 'errores: el deprecated queda en el log');
ok(str_contains($log, 'avisito'), 'errores: el notice queda en el log');
$cap = null;
try { $x = []; echo $x['no']; } catch (ErrorException $e) { $cap = $e; }
ok($cap !== null, 'errores: un warning sigue tirando ErrorException');
restore_error_handler();
ini_set('error_log', (string)$antesLog);
@unlink($logTmp);

// ---- front controller con bootstrap roto / fatal / deprecated ----
function correr_front(string $bootstrap): string {
    $tmp = sys_get_temp_dir() . '/tareas_front2_' . getmypid() . '_' . mt_rand();
    mkdir("$tmp/app", 0777, true);
    copy(__DIR__ . '/../app/web/index.php', "$tmp/index.php");
    copy(__DIR__ . '/../app/web/app/errores.php', "$tmp/app/errores.php");
    file_put_contents("$tmp/app/bootstrap.php", $bootstrap);
    $ini = ['-d', 'display_errors=1', '-d', 'html_errors=0'];
    if (PHP_OS_FAMILY === 'Windows') {
        $ini = array_merge($ini, ['-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=curl', '-d', 'extension=pdo_mysql']);
    }
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $ini)) . ' ' . escapeshellarg("$tmp/index.php") . (PHP_OS_FAMILY === 'Windows' ? ' 2>NUL' : ' 2>/dev/null');
    $salida = (string)shell_exec($cmd);
    @unlink("$tmp/index.php"); @unlink("$tmp/app/errores.php"); @unlink("$tmp/app/bootstrap.php"); @rmdir("$tmp/app"); @rmdir($tmp);
    return trim($salida);
}
$jsonInterno = '{"code":"E_INTERNAL","message":"Internal server error"}';
if (!function_exists('shell_exec') || in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
    echo "  [SALTEADA] front controller con bootstrap roto: este PHP tiene shell_exec deshabilitado\n";
} else {
    igual($jsonInterno, correr_front("<?php\nesto no es php valido {{{ ;;"), 'errores: front con require roto (parse error) emite el JSON 500 exacto');
    igual($jsonInterno, correr_front("<?php\nfunction repetida() {}\nfunction repetida() {}\n"), 'errores: front con fatal (función redeclarada) emite el JSON 500 exacto');
    $ok200 = <<<'PHP'
<?php
final class RespuestaApi extends Exception {
    public function __construct(public int $status, public array $cuerpo) { parent::__construct('api'); }
}
function emitir_respuesta(RespuestaApi $r): void { http_response_code($r->status); echo json_encode($r->cuerpo); }
function error_api(int $s, string $c, string $m): never { throw new RespuestaApi($s, ['code' => $c, 'message' => $m]); }
function despachar(string $m, string $u): void {
    trigger_error('viejo', E_USER_DEPRECATED);
    throw new RespuestaApi(200, ['ok' => true]);
}
PHP;
    igual('{"ok":true}', correr_front($ok200), 'errores: front con un deprecated en el handler responde 200 {"ok":true}');
}
