<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/notificaciones.php';

// El meta generado tiene que coincidir con el esquema (si no: php bin/generar_meta_presentar.php)
igual(presentar_meta_desde_esquema((string)file_get_contents(__DIR__ . '/../app/db/schema.sql')),
    presentar_meta(), 'presentar_meta.php está al día con schema.sql');

igual('listChangedAt', a_camel('list_changed_at'), 'a_camel');
igual('2026-01-02T03:04:05.100Z', fecha_iso('2026-01-02 03:04:05.1'), 'fecha_iso completa milisegundos');

$fila = [
    'id' => 1234567890123456789, 'board_id' => '10', 'list_id' => 11, 'creator_user_id' => 12,
    'prev_list_id' => null, 'cover_attachment_id' => null, 'type' => 'project', 'position' => 65536.0,
    'name' => 'Tarjeta', 'description' => null, 'due_date' => null, 'stopwatch' => null,
    'created_at' => '2026-01-02 03:04:05.123', 'updated_at' => null,
    'list_changed_at' => '2026-01-02 03:04:05.123', 'comments_total' => 0,
    'is_closed' => 0, 'is_due_completed' => null,
];
$c = presentar('card', $fila);
igual('10', $c['boardId'], 'presentar card: boardId texto');
igual('1234567890123456789', $c['id'], 'presentar card: id texto');
igual(false, $c['isClosed'], 'presentar card: isClosed false');
igual(null, $c['dueDate'], 'presentar card: dueDate null');
igual(65536, $c['position'], 'presentar card: position entero');
ok(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $c['listChangedAt']) === 1, 'presentar card: listChangedAt ISO Z');
igual('{"a":1}', json_encode(presentar('card', ['stopwatch' => '{"a":1}'])['stopwatch']), 'presentar: JSON decodificado');

$grabado = contrato('09');
if ($grabado !== null) {
    $esp = array_keys($grabado['response']['item']); sort($esp);
    $obt = array_keys($c); sort($obt);
    igual($esp, $obt, 'presentar card: mismas claves que el contrato grabado (cards/create)');
}

// Usuario
$u = [
    'id' => 7, 'email' => 'a@b.c', 'password' => 'x', 'role' => 'admin', 'name' => 'A', 'username' => null,
    'avatar' => '{"uploadedFileId":"abc","extension":"jpg"}', 'phone' => null, 'organization' => null,
    'language' => null, 'subscribe_to_own_cards' => 1, 'subscribe_to_card_when_commenting' => 0,
    'turn_off_recent_card_highlighting' => 0, 'enable_favorites_by_default' => 1,
    'default_editor_mode' => 'wysiwyg', 'default_home_view' => 'groupedProjects',
    'default_projects_order' => 'byDefault', 'is_sso_user' => 1, 'is_deactivated' => 0,
    'created_at' => '2026-01-02 03:04:05.000', 'updated_at' => null,
    'password_changed_at' => '2026-01-02 03:04:05.000', 'terms_signature' => 's', 'terms_accepted_at' => null,
    'api_key_prefix' => 'pref', 'api_key_hash' => 'h', 'api_key_created_at' => null,
];
$p = presentar('user_account', $u, $u);
foreach (['password', 'apiKeyHash', 'termsSignature', 'passwordChangedAt', 'apiKeyCreatedAt', 'termsAcceptedAt'] as $k) {
    ok(!array_key_exists($k, $p), "presentar user: oculta $k");
}
igual('7', $p['id'], 'presentar user: id texto');
igual(true, $p['isSsoUser'], 'presentar user: booleano real');
igual('es-ES', $p['language'], 'presentar user: language por defecto');
// test_idioma_defecto_vacio: la clave vacía del config de ejemplo no pisa el es-ES.
$cfgAntes = $GLOBALS['_config_app'] ?? null;
$GLOBALS['_config_app'] = ['idioma_defecto' => ''];
igual('es-ES', presentar('user_account', $u, $u)['language'], 'test_idioma_defecto_vacio: presentar da es-ES');
igual('es-ES', idioma_de(['language' => null]), 'test_idioma_defecto_vacio: idioma_de da es-ES');
$GLOBALS['_config_app'] = [];
igual('es-ES', idioma_de(['language' => null]), 'test_idioma_defecto_vacio: sin la clave en la config tampoco avisa');
igual('es-ES', presentar('user_account', $u, $u)['language'], 'test_idioma_defecto_vacio: presentar sin la clave');
$GLOBALS['_config_app'] = ['idioma_defecto' => 'en-US'];
igual('en-US', idioma_de(['language' => null]), 'test_idioma_defecto_vacio: con valor se respeta');
if ($cfgAntes === null) { unset($GLOBALS['_config_app']); } else { $GLOBALS['_config_app'] = $cfgAntes; }
ok(str_ends_with($p['avatar']['url'], '/user-avatars/abc/original.jpg'), 'presentar user: avatar.url');
ok(str_ends_with($p['avatar']['thumbnailUrls']['cover180'], '/user-avatars/abc/cover-180.jpg'), 'presentar user: avatar.cover180');
ok(array_key_exists('lockedFieldNames', $p) && array_key_exists('isDefaultAdmin', $p), 'presentar user: extras para el propio usuario');

$otro = presentar('user_account', $u, ['id' => 99, 'role' => 'boardUser']);
ok(!isset($otro['email']) && !isset($otro['language']) && !isset($otro['isSsoUser']), 'presentar user: otro usuario no ve privados ni personales');

$cu = contrato('04');
if ($cu !== null) {
    $esp = array_keys($cu['response']['included']['users'][0]); sort($esp);
    $obt = array_keys($p); sort($obt);
    igual($esp, $obt, 'presentar user: mismas claves que el usuario del contrato (boards/get)');
}
