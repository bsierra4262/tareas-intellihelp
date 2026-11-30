<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';
require_once __DIR__ . '/../app/web/app/archivos.php';

db_usar(test_db());

// ============================================================
//  Usuarios: /api/users* (listado, ver, crear, actualizar, email, contraseña, usuario, avatar, API key, borrar).
// ============================================================

$DATOS = sys_get_temp_dir() . '/tareas_test_usuarios_' . getmypid();
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS, 'base_url' => 'http://t.test'];
$IMG = __DIR__ . '/casos/img';

function us_borrar_dir(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $e) {
        if ($e === '.' || $e === '..') { continue; }
        is_dir("$d/$e") ? us_borrar_dir("$d/$e") : unlink("$d/$e");
    }
    rmdir($d);
}
/** Subida simulada del campo `file` con una copia temporal del caso. */
function us_subida(string $origen, string $nombre): array {
    $t = tempnam(sys_get_temp_dir(), 'us');
    copy($origen, $t);
    return ['file' => ['tmp_name' => $t, 'name' => $nombre, 'size' => filesize($t), 'error' => UPLOAD_ERR_OK]];
}
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$hash = fn(string $pw) => password_hash($pw, PASSWORD_BCRYPT);
us_borrar_dir($DATOS);

fx_usuario(1, 'admin', ['password' => $hash('Clave-Admin-1!')]);
fx_usuario(2, 'boardUser', ['password' => $hash('Clave-Dos-22!')]);
fx_usuario(3, 'projectOwner');
fx_usuario(4, 'boardUser');
fx_usuario(5, 'boardUser', ['is_sso_user' => 1]);
fx_usuario(6, 'boardUser', ['is_deactivated' => 1]);
fx_usuario(7, 'admin');

// ---- GET /api/users ----
$r = fx_llamar('GET', '/api/users', 2);
igual(403, $r->status, 'users_index_boarduser_403: status');
igual(['code' => 'E_FORBIDDEN', 'message' => 'Not enough rights'], $r->cuerpo, 'users_index_boarduser_403: cuerpo');
$r = fx_llamar('GET', '/api/users', 1);
igual(200, $r->status, 'users_index_admin: 200');
igual(7, count($r->cuerpo['items']), 'users_index_admin: los 7 de los fixtures');
ok(array_key_exists('email', $r->cuerpo['items'][3]), 'users_index_admin: el admin ve el email de los demás');
$r = fx_llamar('GET', '/api/users', 3);
igual(200, $r->status, 'users_index_projectOwner: 200');
ok(!array_key_exists('email', $r->cuerpo['items'][3]) && array_key_exists('email', $r->cuerpo['items'][2]),
    'users_index_projectOwner: a los demás no se les ve el email, al propio sí');

// ---- GET /api/users/:id ----
$r = fx_llamar('GET', '/api/users/me', 2);
igual('2', $r->cuerpo['item']['id'] ?? null, 'users_me: item.id = yo');
ok(is_array($r->cuerpo['included']['notificationServices'] ?? null), 'users_me: included.notificationServices es un array');
fx_insertar('notification_service', ['id' => 50, 'user_id' => 2, 'url' => 'http://x', 'format' => 'text', 'created_at' => '2026-01-01 10:00:00.000']);
$r = fx_llamar('GET', '/api/users/me', 2);
igual(1, count($r->cuerpo['included']['notificationServices']), 'users_me: trae mis servicios de aviso');
$r = fx_llamar('GET', '/api/users/2', 2);
igual('2', $r->cuerpo['item']['id'] ?? null, 'users_ver_por_mi_id: igual que me');
$r = fx_llamar('GET', '/api/users/4', 2);
igual(404, $r->status, 'users_ver_otro_404: status');
igual(['code' => 'E_NOT_FOUND', 'message' => 'User not found'], $r->cuerpo, 'users_ver_otro_404: cuerpo');
$r = fx_llamar('GET', '/api/users/4', 3);
igual('4', $r->cuerpo['item']['id'] ?? null, 'users_ver_otro_projectOwner: lo ve');
$r = fx_llamar('GET', '/api/users/999', 1);
igual(404, $r->status, 'users_ver_inexistente_404');
$r = fx_llamar('GET', '/api/users/abc', 1);
igual(400, $r->status, 'users_ver_id_invalido_400');

$yo = q1('SELECT * FROM user_account WHERE id = 2');
$r = fx_llamar('GET', '/api/users/me', 2);
$esp = array_keys(presentar('user_account', $yo, $yo));
$real = array_keys($r->cuerpo['item']);
sort($esp); sort($real);
igual($esp, $real, 'users_contrato_forma: claves de item = presentar_usuario');

// ---- POST /api/users ----
$base = ['email' => 'Nuevo@X.com', 'password' => 'Clave-Nueva-9!', 'role' => 'boardUser', 'name' => 'Nuevo', 'username' => 'Nuevo.Uno'];
$r = fx_llamar('POST', '/api/users', 2, $base);
igual(404, $r->status, 'users_crear_no_admin: 404 pelado');
igual(['code' => 'E_NOT_FOUND'], $r->cuerpo, 'users_crear_no_admin: cuerpo pelado');
$r = fx_llamar('POST', '/api/users', 1, $base);
igual(200, $r->status, 'users_crear: 200');
$nid = $r->cuerpo['item']['id'] ?? '';
igual('nuevo@x.com', $r->cuerpo['item']['email'] ?? null, 'users_crear: email en minúscula');
igual('nuevo.uno', $r->cuerpo['item']['username'] ?? null, 'users_crear: username en minúscula');
$fila = q1('SELECT * FROM user_account WHERE id = ?', [$nid]);
ok(password_verify('Clave-Nueva-9!', $fila['password']) && str_starts_with($fila['password'], '$2y$'), 'users_crear: password con bcrypt');
ok(password_verify('Clave-Nueva-9!', str_replace('$2y$', '$2b$', $fila['password'])), 'users_crear: compatible con el $2b$ de Planka');
ok(!array_key_exists('password', $r->cuerpo['item']), 'users_crear: no devuelve la password');
$r = fx_llamar('POST', '/api/users', 1, ['username' => 'otro'] + $base);
igual(409, $r->status, 'users_crear_email_repetido: status');
igual('Email already in use', $r->cuerpo['message'] ?? null, 'users_crear_email_repetido: mensaje');
$r = fx_llamar('POST', '/api/users', 1, ['email' => 'otro@x.com'] + $base);
igual('Username already in use', $r->cuerpo['message'] ?? null, 'users_crear_username_repetido: mensaje');
$r = fx_llamar('POST', '/api/users', 1, ['password' => '1234'] + $base);
igual(400, $r->status, 'users_crear_password_debil: 400');
$r = fx_llamar('POST', '/api/users', 1, ['email' => 'no-es-mail'] + $base);
igual(400, $r->status, 'users_crear_email_invalido: 400');
$r = fx_llamar('POST', '/api/users', 1, ['role' => 'dios', 'email' => 'q@x.com', 'username' => 'qq'] + $base);
igual(400, $r->status, 'users_crear_rol_invalido: 400');
ok($cuenta('cambio', "evento = 'userCreate'") > 0, 'users_crear: emite userCreate');

// ---- PATCH /api/users/:id ----
$r = fx_llamar('PATCH', '/api/users/2', 2, ['name' => 'Dos Nuevo', 'phone' => '555', 'language' => 'en-US']);
igual('Dos Nuevo', $r->cuerpo['item']['name'] ?? null, 'users_patch_propio: cambia el nombre');
igual('en-US', $r->cuerpo['item']['language'] ?? null, 'users_patch_propio: cambia el idioma');
$r = fx_llamar('PATCH', '/api/users/2', 2, ['role' => 'admin']);
igual(403, $r->status, 'users_patch_propio_rol: 403');
igual('Not enough rights', $r->cuerpo['message'] ?? null, 'users_patch_propio_rol: mensaje');
$r = fx_llamar('PATCH', '/api/users/4', 2, ['name' => 'X']);
igual(404, $r->status, 'users_patch_otro_no_admin: 404 User not found');
$r = fx_llamar('PATCH', '/api/users/4', 1, ['role' => 'projectOwner']);
igual('projectOwner', $r->cuerpo['item']['role'] ?? null, 'users_patch_admin_rol: cambia el rol');
$r = fx_llamar('PATCH', '/api/users/4', 1, ['language' => 'en-US']);
igual(403, $r->status, 'users_patch_admin_idioma_ajeno: 403');
$r = fx_llamar('PATCH', '/api/users/5', 1, ['name' => 'Cambiado']);
igual(403, $r->status, 'sso_no_cambia_nombre: 403');
$r = fx_llamar('PATCH', '/api/users/5', 1, ['role' => 'admin']);
igual(403, $r->status, 'sso_no_cambia_rol: 403');
$r = fx_llamar('PATCH', '/api/users/5', 1, ['phone' => '999']);
igual(200, $r->status, 'sso_si_cambia_telefono: 200');
$r = fx_llamar('PATCH', '/api/users/4', 1, ['isSsoUser' => true]);
igual(400, $r->status, 'users_patch_isSsoUser_true: 400');
$r = fx_llamar('PATCH', '/api/users/4', 1, ['avatar' => 'x']);
igual(400, $r->status, 'users_patch_avatar_no_null: 400');
$r = fx_llamar('PATCH', '/api/users/999', 1, ['name' => 'X']);
igual(404, $r->status, 'users_patch_inexistente: 404');

// desactivar cierra sesiones
q("INSERT INTO session (id, user_id, access_token, remote_address, created_at) VALUES (900, 4, ?, '1.1.1.1', UTC_TIMESTAMP(3))", [hash('sha256', 'tok4')]);
$r = fx_llamar('PATCH', '/api/users/4', 1, ['isDeactivated' => true]);
igual(true, $r->cuerpo['item']['isDeactivated'] ?? null, 'users_desactivar: queda desactivado');
igual(0, $cuenta('session', 'user_id = 4 AND deleted_at IS NULL'), 'users_desactivar: cierra sus sesiones');
$r = fx_llamar('PATCH', '/api/users/4', 1, ['isDeactivated' => false]);
igual(false, $r->cuerpo['item']['isDeactivated'] ?? null, 'users_reactivar: vuelve a estar activo');
q("INSERT INTO internal_config (id, is_initialized, active_users_limit) VALUES (1, 1, 1)");
$r = fx_llamar('POST', '/api/users', 1, ['email' => 'lim@x.com', 'username' => 'lim1'] + $base);
igual('Active limit reached', $r->cuerpo['message'] ?? null, 'users_crear_limite_activos: 409');
q('DELETE FROM internal_config');

// ---- PATCH email ----
$r = fx_llamar('PATCH', '/api/users/2/email', 2, ['email' => 'dos2@x.com']);
igual(403, $r->status, 'users_email_sin_password: 403');
igual('Invalid current password', $r->cuerpo['message'] ?? null, 'users_email_sin_password: mensaje');
$r = fx_llamar('PATCH', '/api/users/2/email', 2, ['email' => 'dos2@x.com', 'currentPassword' => 'mala']);
igual('Invalid current password', $r->cuerpo['message'] ?? null, 'users_email_password_mala: 403');
$r = fx_llamar('PATCH', '/api/users/2/email', 2, ['email' => 'DOS2@x.com', 'currentPassword' => 'Clave-Dos-22!']);
igual('dos2@x.com', $r->cuerpo['item']['email'] ?? null, 'users_email_ok: cambia (en minúscula)');
$r = fx_llamar('PATCH', '/api/users/2/email', 2, ['email' => 'u3@x.com', 'currentPassword' => 'Clave-Dos-22!']);
igual(409, $r->status, 'users_email_repetido: 409');
igual('Email already in use', $r->cuerpo['message'] ?? null, 'users_email_repetido: mensaje');
$r = fx_llamar('PATCH', '/api/users/5/email', 1, ['email' => 'sso@x.com']);
igual(403, $r->status, 'sso_no_cambia_email: 403');
igual('Not enough rights', $r->cuerpo['message'] ?? null, 'sso_no_cambia_email: mensaje');
$r = fx_llamar('PATCH', '/api/users/3/email', 2, ['email' => 'z@x.com']);
igual(404, $r->status, 'users_email_otro_no_admin: 404');
$r = fx_llamar('PATCH', '/api/users/3/email', 1, ['email' => 'tres@x.com']);
igual('tres@x.com', $r->cuerpo['item']['email'] ?? null, 'users_email_admin_a_otro: sin currentPassword');

// ---- PATCH password ----
q("INSERT INTO session (id, user_id, access_token, remote_address, created_at) VALUES (901, 2, ?, '1.1.1.1', UTC_TIMESTAMP(3))", [hash('sha256', 'viejo2')]);
$r = fx_llamar('PATCH', '/api/users/2/password', 2, ['password' => 'Otra-Clave-33!']);
igual('Invalid current password', $r->cuerpo['message'] ?? null, 'users_password_sin_actual: 403');
$r = fx_llamar('PATCH', '/api/users/2/password', 2, ['password' => 'abc', 'currentPassword' => 'Clave-Dos-22!']);
igual(400, $r->status, 'users_password_debil: 400');
$r = fx_llamar('PATCH', '/api/users/2/password', 2, ['password' => 'Otra-Clave-33!', 'currentPassword' => 'Clave-Dos-22!']);
igual(200, $r->status, 'users_password_ok: 200');
ok(password_verify('Otra-Clave-33!', (string)q1('SELECT password FROM user_account WHERE id = 2')['password']), 'users_password_ok: guarda el hash nuevo');
ok(q1('SELECT password_changed_at FROM user_account WHERE id = 2')['password_changed_at'] !== null, 'users_password_ok: marca password_changed_at');
igual(0, $cuenta('session', 'user_id = 2 AND deleted_at IS NULL'), 'users_password_ok: cierra las sesiones (el request va por API key)');
$r = fx_llamar('PATCH', '/api/users/5/password', 1, ['password' => 'Otra-Clave-33!']);
igual(403, $r->status, 'sso_no_cambia_password: 403');
$r = fx_llamar('PATCH', '/api/users/3/password', 1, ['password' => 'Admin-Pone-44!']);
igual(200, $r->status, 'users_password_admin_a_otro: sin currentPassword');

// ---- PATCH username ----
q("UPDATE user_account SET username = 'usuario3' WHERE id = 3");
$r = fx_llamar('PATCH', '/api/users/2/username', 2, ['username' => 'dos.nuevo']);
igual('Invalid current password', $r->cuerpo['message'] ?? null, 'users_username_sin_password: 403');
$r = fx_llamar('PATCH', '/api/users/2/username', 2, ['username' => 'Dos.Nuevo', 'currentPassword' => 'Otra-Clave-33!']);
igual('dos.nuevo', $r->cuerpo['item']['username'] ?? null, 'users_username_ok: minúscula');
$r = fx_llamar('PATCH', '/api/users/2/username', 2, ['username' => 'usuario3', 'currentPassword' => 'Otra-Clave-33!']);
igual('Username already in use', $r->cuerpo['message'] ?? null, 'users_username_repetido: 409');
$r = fx_llamar('PATCH', '/api/users/2/username', 2, ['username' => 'a_', 'currentPassword' => 'Otra-Clave-33!']);
igual(400, $r->status, 'users_username_invalido: 400');
$r = fx_llamar('PATCH', '/api/users/5/username', 1, ['username' => 'sso.user']);
igual(403, $r->status, 'sso_no_cambia_username: 403');
$r = fx_llamar('PATCH', '/api/users/2/username', 2, ['username' => null, 'currentPassword' => 'Otra-Clave-33!']);
ok(array_key_exists('username', $r->cuerpo['item']) && $r->cuerpo['item']['username'] === null, 'users_username_null: lo borra');

// ---- API key ----
$r = fx_llamar('POST', '/api/users/2/api-key', 2);
igual(404, $r->status, 'users_apikey_no_admin: 404 pelado');
$r = fx_llamar('POST', '/api/users/2/api-key', 1);
$clave = (string)($r->cuerpo['included']['apiKey'] ?? '');
ok(preg_match('/^[A-Za-z0-9]{8}_[A-Za-z0-9]{32}$/D', $clave) === 1, 'api_key_nueva: formato <8>_<32>');
igual('2', (string)(auth_por_api_key($clave)['id'] ?? ''), 'api_key_nueva: auth_por_api_key devuelve al usuario');
igual(null, auth_por_api_key('clave2'), 'api_key_nueva: la key vieja deja de andar');
$fu = q1('SELECT * FROM user_account WHERE id = 2');
igual(substr($clave, 0, 8), $fu['api_key_prefix'], 'api_key_nueva: guarda el prefijo');
igual(hash('sha256', $clave), $fu['api_key_hash'], 'api_key_nueva: guarda sha256, no la clave');
ok($fu['api_key_created_at'] !== null, 'api_key_nueva: api_key_created_at');
igual(substr($clave, 0, 8), $r->cuerpo['item']['apiKeyPrefix'] ?? null, 'api_key_nueva: el item trae apiKeyPrefix');
ok(!str_contains(json_encode($r->cuerpo['item']), $clave), 'api_key_nueva: la clave solo va en included');
$r = fx_llamar('POST', '/api/users/999/api-key', 1);
igual(404, $r->status, 'users_apikey_inexistente: 404');
// La clave de 2 ya no es "clave2": se prueba quitarla con una clave puesta a mano.
q('UPDATE user_account SET api_key_hash = ? WHERE id = 2', [hash('sha256', 'clave2')]);
$r = fx_llamar('PATCH', '/api/users/2', 1, ['apiKey' => null]);
$fu = q1('SELECT * FROM user_account WHERE id = 2');
ok($fu['api_key_hash'] === null && $fu['api_key_prefix'] === null && $fu['api_key_created_at'] === null, 'users_patch_apiKey_null: quita la clave');
q('UPDATE user_account SET api_key_hash = ? WHERE id = 2', [hash('sha256', 'clave2')]);   // vuelve a poder llamar como 2

// ---- Avatar ----
$r = fx_llamar('POST', '/api/users/2/avatar', 1, null, us_subida("$IMG/falso.png", 'falso.png'));
igual(422, $r->status, 'avatar_no_imagen_422: status');
igual('File is not image', $r->cuerpo['message'] ?? null, 'avatar_no_imagen_422: mensaje');
igual(0, $cuenta('uploaded_file'), 'avatar_no_imagen_422: no deja fila de uploaded_file');
$r = fx_llamar('POST', '/api/users/2/avatar', 1, null, us_subida("$IMG/dibujo.svg", 'dibujo.svg'));
igual(422, $r->status, 'avatar_svg_422: un SVG no es imagen raster');
$r = fx_llamar('POST', '/api/users/2/avatar', 1);
igual(422, $r->status, 'avatar_sin_archivo_422');
igual('No file was uploaded', $r->cuerpo['message'] ?? null, 'avatar_sin_archivo_422: mensaje');
$r = fx_llamar('POST', '/api/users/4/avatar', 2, null, us_subida("$IMG/chico.png", 'a.png'));
igual(404, $r->status, 'avatar_de_otro_no_admin: 404');
$r = fx_llamar('POST', '/api/users/2/avatar', 2, null, us_subida("$IMG/chico.png", 'a.png'));
igual(200, $r->status, 'avatar_ok: 200');
$av1 = presentar_valor(q1('SELECT avatar FROM user_account WHERE id = 2')['avatar'], 'json');
ok(str_ends_with($r->cuerpo['item']['avatar']['url'] ?? '', '/original.png'), 'avatar_reemplaza: url termina en /original.png');
ok(str_ends_with($r->cuerpo['item']['avatar']['thumbnailUrls']['cover180'] ?? '', '/cover-180.png'), 'avatar_ok: miniatura cover-180');
$dir1 = dir_uploaded_file('userAvatar', $av1['uploadedFileId']);
ok(is_file("$dir1/original.png") && is_file("$dir1/cover-180.png"), 'avatar_ok: guarda original y cover-180 en datos_dir');
igual(1, $cuenta('uploaded_file', 'id = ?', [$av1['uploadedFileId']]), 'avatar_ok: fila de uploaded_file');
$r = fx_llamar('POST', '/api/users/2/avatar', 1, null, us_subida("$IMG/foto.jpg", 'f.jpg'));
igual(200, $r->status, 'avatar_reemplaza: el admin lo cambia');
igual(0, $cuenta('uploaded_file', 'id = ?', [$av1['uploadedFileId']]), 'avatar_reemplaza: el uploaded_file anterior desaparece');
ok(!is_dir($dir1), 'avatar_reemplaza: la carpeta anterior desaparece');
ok(str_ends_with($r->cuerpo['item']['avatar']['url'] ?? '', '/original.jpg'), 'avatar_reemplaza: ahora original.jpg');
$av2 = presentar_valor(q1('SELECT avatar FROM user_account WHERE id = 2')['avatar'], 'json');

// ---- Borrar ----
$r = fx_llamar('DELETE', '/api/users/4', 2);
igual(404, $r->status, 'users_borrar_no_admin: 404 pelado');
// dueño de un proyecto privado con un board: 422 y no se toca nada
fx_proyecto(9, 'PrivadoConBoard', null);
fx_manager(9, 9, 4);
q('UPDATE project SET owner_project_manager_id = 9 WHERE id = 9');
fx_board(9, 9);
$r = fx_llamar('DELETE', '/api/users/4', 1);
igual(422, $r->status, 'borrar_usuario_privado_con_boards: 422');
igual(['code' => 'E_UNPROCESSABLE_ENTITY', 'message' => 'User owns private projects with boards'], $r->cuerpo, 'borrar_usuario_privado_con_boards: cuerpo');
igual(1, $cuenta('user_account', 'id = 4'), 'borrar_usuario_privado_con_boards: el usuario sigue');
igual(2, $cuenta('project', 'id = 9 AND owner_project_manager_id = 9') + $cuenta('project_manager', 'id = 9'), 'borrar_usuario_privado_con_boards: proyecto y manager intactos');
q('DELETE FROM board WHERE project_id = 9');
q('DELETE FROM project WHERE id = 9');
q('DELETE FROM project_manager WHERE id = 9');
fx_proyecto(1, 'P', null);
fx_manager(1, 1, 2);
fx_proyecto(2, 'Privado', null);
fx_manager(2, 2, 2);
q('UPDATE project SET owner_project_manager_id = 2 WHERE id = 2');
fx_board(1, 1);
fx_lista(1, 1, 'active');
fx_card(1, 1, 1, 'T', 65536, 2);
fx_membresia(1, 1, 1, 2);
fx_insertar('card_membership', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('card_subscription', ['id' => 1, 'card_id' => 1, 'user_id' => 2, 'is_permanent' => 0, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('project_favorite', ['id' => 1, 'project_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
fx_insertar('board_subscription', ['id' => 1, 'board_id' => 1, 'user_id' => 2, 'created_at' => '2026-01-01 10:00:00.000']);
q("INSERT INTO session (id, user_id, access_token, remote_address, created_at) VALUES (903, 2, 'x', '1.1.1.1', UTC_TIMESTAMP(3))");
fx_llamar('GET', '/api/users/me', 2);   // deja una fila en api_uso
ok($cuenta('api_uso', 'user_id = 2') > 0, 'users_borrar: (previo) hay api_uso del usuario');
$r = fx_llamar('DELETE', '/api/users/2', 1);
igual(200, $r->status, 'users_borrar: 200');
igual('2', $r->cuerpo['item']['id'] ?? null, 'users_borrar: devuelve el item');
foreach (['board_membership', 'project_manager', 'card_membership', 'card_subscription', 'session', 'project_favorite',
    'board_subscription', 'notification_service', 'api_uso'] as $t) {
    igual(0, $cuenta($t, 'user_id = 2'), "borrar_usuario_cascada: sin filas de $t");
}
igual(0, $cuenta('user_account', 'id = 2'), 'borrar_usuario_cascada: el usuario ya no existe');
igual(1, $cuenta('card', 'id = 1 AND creator_user_id IS NULL'), 'borrar_usuario_cascada: la tarjeta queda con creador NULL');
igual(0, $cuenta('project', 'id = 2'), 'borrar_usuario_privado_sin_boards: el proyecto privado se borra');
igual(0, $cuenta('project_manager', 'project_id = 2'), 'borrar_usuario_privado_sin_boards: ningún admin pasa a ser su manager');
$r = fx_llamar('GET', '/api/projects/2', 7);
igual(404, $r->status, 'borrar_usuario_privado_sin_boards: otro admin no lo puede leer');
igual(1, $cuenta('cambio', "evento = 'projectDelete'"), 'borrar_usuario_privado_sin_boards: emite projectDelete');
igual(1, $cuenta('project_manager', 'project_id = 1 AND user_id = 1'), 'borrar_usuario: el proyecto compartido sin managers pasa al admin que borró');
igual(0, $cuenta('uploaded_file', 'id = ?', [$av2['uploadedFileId']]), 'borrar_usuario: suelta el avatar');
ok(!is_dir(dir_uploaded_file('userAvatar', $av2['uploadedFileId'])), 'borrar_usuario: borra la carpeta del avatar');
ok($cuenta('cambio', "evento = 'userDelete'") > 0, 'borrar_usuario: emite userDelete');
$r = fx_llamar('DELETE', '/api/users/2', 1);
igual(404, $r->status, 'users_borrar_inexistente: 404');
$GLOBALS['_config_app']['admin_defecto_email'] = 'u7@x.com';
$r = fx_llamar('DELETE', '/api/users/7', 1);
igual(403, $r->status, 'users_borrar_admin_por_defecto: 403');

// ---- Eventos ----
$ev = array_map('strval', q('SELECT user_id FROM cambio WHERE evento = ? ORDER BY id', ['userCreate'])->fetchAll(PDO::FETCH_COLUMN));
ok(in_array('1', $ev, true) && in_array('7', $ev, true) && in_array((string)$nid, $ev, true),
    'users_eventos: userCreate llega al usuario y a los admins');

us_borrar_dir($DATOS);
