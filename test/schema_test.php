<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/db.php';

$pdo = test_db();

$planka = ['action','attachment','background_image','base_custom_field_group','board','board_membership',
    'board_subscription','card','card_label','card_membership','card_subscription','comment','config',
    'custom_field','custom_field_group','custom_field_value','identity_provider_user','internal_config',
    'label','list','migration','migration_lock','notification','notification_service','project',
    'project_favorite','project_manager','session','storage_usage','task','task_list','uploaded_file',
    'user_account','webhook'];
$propias = ['id_secuencia', 'api_falla', 'api_uso',
    // Migración 001 (servicios)
    'esquema_version', 'cambio', 'webhook_envio', 'correo_cola', 'servicio_envio', 'recordatorio_enviado', 'cron_estado',
    // Migración 002 (extensiones de la interfaz, Plan 3)
    'x_tarjeta', 'x_tarea', 'x_lista', 'x_tablero', 'x_estrella', 'x_preferencia', 'x_campo',
    // Migración 003 (automatización, Plan 3)
    'x_regla', 'x_evento', 'x_regla_ejecucion',
    // Migración 004 (correo a tablero, Plan 3)
    'x_cursor', 'x_correo_procesado',
    // Migración 005 (votos y espejos, Plan 3)
    'x_voto', 'x_espejo',
    // Migración 007 (push del navegador, Plan 3)
    'x_push',
    // Migración 009 (carpetas de proyectos del lateral)
    'x_carpeta', 'x_carpeta_proyecto'];

$hay = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()")
    ->fetchAll(PDO::FETCH_COLUMN);
sort($hay);
$esperadas = array_merge($planka, $propias);
sort($esperadas);
igual(34, count($planka), 'test_schema_34_tablas: la lista de Planka tiene 34');
igual($esperadas, $hay, 'test_schema_34_tablas: están las 34 de Planka y las propias (schema.sql + migraciones)');

igual('0', (string)$pdo->query('SELECT v FROM id_secuencia')->fetchColumn(), 'schema: id_secuencia arranca en 0');
igual(1, (int)$pdo->query('SELECT COUNT(*) FROM id_secuencia')->fetchColumn(), 'schema: id_secuencia tiene una sola fila');

// Un ID de 64 bits sin signo de Planka entra sin perder precisión.
$pdo->exec("INSERT INTO project (id, name, is_hidden) VALUES (1830712394741974703, 'x', 0)");
igual('1830712394741974703', (string)$pdo->query('SELECT id FROM project')->fetchColumn(), 'schema: BIGINT guarda IDs de Planka');

// Mismas claves únicas: email y (board_id, user_id).
$pdo->exec("INSERT INTO user_account (id,email,role,name,subscribe_to_own_cards,subscribe_to_card_when_commenting,turn_off_recent_card_highlighting,enable_favorites_by_default,default_editor_mode,default_home_view,default_projects_order,is_sso_user,is_deactivated) VALUES (1,'a@b.c','admin','A',0,0,0,0,'wysiwyg','groupedProjects','byDefault',0,0)");
$dup = false;
try {
    $pdo->exec("INSERT INTO user_account (id,email,role,name,subscribe_to_own_cards,subscribe_to_card_when_commenting,turn_off_recent_card_highlighting,enable_favorites_by_default,default_editor_mode,default_home_view,default_projects_order,is_sso_user,is_deactivated) VALUES (2,'a@b.c','admin','B',0,0,0,0,'wysiwyg','groupedProjects','byDefault',0,0)");
} catch (PDOException $e) { $dup = true; }
ok($dup, 'schema: email único');

// db_cargar_script tiene que levantar la excepción aunque falle una sentencia que no es la primera.
$fallo = false;
try {
    db_cargar_script($pdo, "CREATE TABLE ok_1 (a INT);\nCREATE TABLE mal_1 (a NOPE);\nCREATE TABLE ok_2 (a INT);\n");
} catch (PDOException $e) { $fallo = true; }
ok($fallo, 'test_cargar_script_levanta_error: falla en una sentencia posterior a la primera');

// La base que vacían los tests: solo nombres de pruebas (nunca la de datos migrados).
ok(test_db_nombre_valido('tareas_test') && test_db_nombre_valido('mi_base_te') && test_db_nombre_valido('x_test'), 'test_db: acepta bases de pruebas');
ok(!test_db_nombre_valido('mi_base_datos') && !test_db_nombre_valido('tareas') && !test_db_nombre_valido('planka'), 'test_db: rechaza bases que no son de pruebas');
$nombreAntes = getenv('TAREAS_TEST_DB_NAME');   // se restaura al terminar
putenv('TAREAS_TEST_DB_NAME=mi_base_datos');
$rechazo = false;
try { test_db(); } catch (RuntimeException $e) { $rechazo = str_contains($e->getMessage(), 'Me niego'); }
putenv($nombreAntes === false ? 'TAREAS_TEST_DB_NAME' : "TAREAS_TEST_DB_NAME=$nombreAntes");
ok($rechazo, 'test_db: se niega a vaciar la base de pruebas migrada');

// test_config_ejemplo_completo: toda clave que el código lee de la config está en config.example.php, y el ejemplo no trae valores.
$ejemplo = require __DIR__ . '/../app/server-config/config.example.php';
$claves = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../app/web/app', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string)file_get_contents($f->getPathname());
    // `$cfg[...]` solo cuenta si ese archivo hace `$cfg = config_app()` (en otros, $cfg es una sección ya recortada).
    $patron = str_contains($src, '$cfg = config_app()') ? '/(?:config_app\(\)|\$cfg)((?:\[[\'"]\w+[\'"]\])+)/' : '/config_app\(\)((?:\[[\'"]\w+[\'"]\])+)/';
    if (preg_match_all($patron, $src, $m)) {
        foreach ($m[1] as $cadena) {
            preg_match_all('/[\'"](\w+)[\'"]/', $cadena, $k);
            $claves[implode('.', $k[1])] = true;
        }
    }
}
ok(count($claves) >= 10, 'test_config_ejemplo_completo: el regex encontró las claves que lee el código (' . count($claves) . ')');
foreach (array_keys($claves) as $ruta) {
    $nodo = $ejemplo;
    $esta = true;
    foreach (explode('.', $ruta) as $k) {
        if (!is_array($nodo) || !array_key_exists($k, $nodo)) { $esta = false; break; }
        $nodo = $nodo[$k];
    }
    ok($esta, "test_config_ejemplo_completo: config.example.php tiene $ruta");
}
$llenos = [];
$recorrer = function (array $a, string $ruta) use (&$recorrer, &$llenos): void {
    foreach ($a as $k => $v) {
        if (is_array($v)) { $recorrer($v, "$ruta$k."); continue; }
        if (!in_array((string)$k, ['port', 'host', 'puerto'], true) && $v !== '' && $v !== null) { $llenos[] = "$ruta$k"; }
    }
};
$recorrer($ejemplo, '');
igual([], $llenos, 'test_config_ejemplo_completo: el ejemplo no trae valores salvo port, host y puerto');
