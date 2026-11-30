<?php
declare(strict_types=1);

require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../archivos.php';

// ============================================================
//  Usuarios (/api/users*). Reglas, entradas y mensajes de api/controllers/users/* de Planka.
//  Los eventos userCreate/userUpdate/userDelete llegan al propio usuario y a los admins.
// ============================================================

const USUARIO_IDIOMAS = ['ar-YE', 'bg-BG', 'ca-ES', 'cs-CZ', 'da-DK', 'de-DE', 'el-GR', 'en-GB', 'en-US', 'es-ES', 'et-EE',
    'fa-IR', 'fi-FI', 'fr-FR', 'hu-HU', 'id-ID', 'it-IT', 'ja-JP', 'ko-KR', 'nl-NL', 'pl-PL', 'pt-BR', 'pt-PT', 'ro-RO',
    'ru-RU', 'sk-SK', 'sr-Cyrl-RS', 'sr-Latn-RS', 'sv-SE', 'tr-TR', 'uk-UA', 'uz-UZ', 'vi-VN', 'zh-CN', 'zh-TW'];
const USUARIO_ROLES = ['admin', 'projectOwner', 'boardUser'];
const USUARIO_PERSONALES = ['language', 'subscribeToOwnCards', 'subscribeToCardWhenCommenting', 'turnOffRecentCardHighlighting',
    'enableFavoritesByDefault', 'defaultEditorMode', 'defaultHomeView', 'defaultProjectsOrder'];
const USUARIO_ALFABETO_CLAVE = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

/** Regla de cada campo de usuario que se puede escribir (los `inputs` de Sails). */
function reglas_usuario(): array {
    $texto = ['noVacio' => true, 'max' => 128, 'nulo' => true];
    return [
        'role' => ['en' => USUARIO_ROLES],
        'name' => ['noVacio' => true, 'max' => 128],
        'avatar' => ['tipo' => 'json', 'nulo' => true, 'custom' => fn($v) => false],   // solo null (quitar el avatar)
        'phone' => $texto,
        'organization' => $texto,
        'language' => ['en' => USUARIO_IDIOMAS],
        'apiKey' => ['tipo' => 'json', 'nulo' => true, 'custom' => fn($v) => false],   // solo null (quitar la clave)
        'subscribeToOwnCards' => ['tipo' => 'boolean'],
        'subscribeToCardWhenCommenting' => ['tipo' => 'boolean'],
        'turnOffRecentCardHighlighting' => ['tipo' => 'boolean'],
        'enableFavoritesByDefault' => ['tipo' => 'boolean'],
        'defaultEditorMode' => ['en' => ['wysiwyg', 'markup']],
        'defaultHomeView' => ['en' => ['gridProjects', 'groupedProjects']],
        'defaultProjectsOrder' => ['en' => ['byDefault', 'alphabetically', 'byCreationTime']],
        'isSsoUser' => ['tipo' => 'boolean', 'custom' => fn($v) => $v === false],
        'isDeactivated' => ['tipo' => 'boolean'],
    ];
}

/** Regla de email (isEmail, hasta 255 por el largo de la columna). */
function regla_email(): array {
    return ['max' => 255, 'requerido' => true, 'custom' => fn($v) => filter_var($v, FILTER_VALIDATE_EMAIL) !== false];
}

/** Regla de username: 3 a 32, letras y números con '_' o '.' sueltos entre medio, o null. */
function regla_username(): array {
    return ['noVacio' => true, 'max' => 32, 'nulo' => true,
        'custom' => fn($v) => mb_strlen($v) >= 3 && preg_match('/^[a-zA-Z0-9]+((_|\.)?[a-zA-Z0-9])*$/D', $v) === 1];
}

/**
 * ¿Contraseña aceptable? Planka usa zxcvbn >= 2 y no hay port PHP con licencia MIT/BSD: se aproxima con
 * largo >= 8, al menos 4 caracteres distintos, no una lista de claves tontas y no solo dígitos consecutivos.
 */
function password_aceptable(string $p): bool {
    if (mb_strlen($p) < 8 || count(array_unique(mb_str_split($p))) < 4) { return false; }
    $simple = strtolower($p);
    if (in_array($simple, ['password', 'password1', '12345678', '123456789', '1234567890', 'qwertyui', 'qwerty123',
        'abcdefgh', 'abcd1234', 'contrasena', 'iloveyou', '11111111', '87654321'], true)) { return false; }
    return !preg_match('/^(?:0123456789|1234567890|abcdefghij)/', $simple) || mb_strlen($p) > 10;
}

/** Regla de contraseña nueva. */
function regla_password(): array {
    return ['max' => 256, 'requerido' => true, 'custom' => 'password_aceptable'];
}

/** Ids de los admins activos o no (todos los admins), para avisarles. */
function ids_admins(): array {
    return array_map('strval', q("SELECT id FROM user_account WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN));
}

/** Alcance de un evento de usuario: el propio usuario y los admins. */
function alcance_usuario(string $userId): array {
    return ['boards' => [], 'project' => null, 'users' => array_values(array_unique([$userId, ...ids_admins()]))];
}

/** Avisa un cambio de usuario (el item sale sin lo privado, como el presentOne sin usuario de Planka). */
function emitir_usuario(string $evento, array $nueva, ?array $previa, array $actor, array $extraUsuarios = []): void {
    $alcance = alcance_usuario((string)$nueva['id']);
    $alcance['users'] = array_values(array_unique([...$alcance['users'], ...$extraUsuarios]));
    emitir_evento($evento, ['item' => presentar('user_account', $nueva)],
        $previa === null ? null : ['item' => presentar('user_account', $previa)], $actor, $alcance);
}

/** ¿El usuario tiene bloqueados los datos de identidad (admin por defecto o usuario SSO)? */
function usuario_identidad_bloqueada(array $usuario): bool {
    $defecto = (string)(config_app()['admin_defecto_email'] ?? '');
    return !empty($usuario['is_sso_user']) || ($defecto !== '' && $usuario['email'] === $defecto);
}

/** ¿Ya se llegó al tope de usuarios activos de internal_config? */
function limite_activos_alcanzado(): bool {
    $limite = qv('SELECT active_users_limit FROM internal_config ORDER BY id LIMIT 1');
    if ($limite === null || $limite === false) { return false; }
    return (int)qv('SELECT COUNT(*) FROM user_account WHERE is_deactivated = 0') >= (int)$limite;
}

/** Cierra (deleted_at) todas las sesiones del usuario, salvo la del token $excepto si viene. */
function cerrar_sesiones_usuario(string $userId, ?string $excepto = null): void {
    $sql = 'UPDATE session SET deleted_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND deleted_at IS NULL';
    $p = [$userId];
    if ($excepto !== null) { $sql .= ' AND (access_token IS NULL OR access_token <> ?)'; $p[] = hash('sha256', $excepto); }
    q($sql, $p);
}

/** Token con el que llegó este request (Bearer o cookie), o null (API key). */
function token_sesion_actual(): ?string {
    $t = auth_bearer_del_request();
    if ($t !== null) { return $t; }
    $c = (string)($_COOKIE[SESION_COOKIE] ?? '');
    return $c === '' ? null : $c;
}

/** Corta con 409 si la base rechazó por email o username repetido. */
function o_409_usuario_duplicado(callable $f): mixed {
    try {
        return $f();
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? '') === '23000' && (int)($e->errorInfo[1] ?? 0) === 1062) {
            $msg = (string)($e->errorInfo[2] ?? '');
            if (str_contains($msg, 'username')) { error_api(409, 'E_CONFLICT', 'Username already in use'); }
            if (str_contains($msg, 'email')) { error_api(409, 'E_CONFLICT', 'Email already in use'); }
        }
        throw $e;
    }
}

/** Clave de API nueva: <prefijo 8>_<secreto 32> con el alfabeto de generateRandomString de Planka. */
function generar_api_key(): array {
    $cadena = function (int $n): string {
        $bytes = random_bytes($n);
        $s = '';
        for ($i = 0; $i < $n; $i++) { $s .= USUARIO_ALFABETO_CLAVE[ord($bytes[$i]) % 62]; }
        return $s;
    };
    $prefijo = $cadena(8);
    return ['clave' => $prefijo . '_' . $cadena(32), 'prefijo' => $prefijo];
}

/** Fila con el id, o 404 'User not found'. */
function usuario_o_404(string $id): array {
    $f = q1('SELECT * FROM user_account WHERE id = ?', [$id]);
    if ($f === null) { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    return $f;
}

/** GET /api/users */
function api_usuarios_index(array $params): never {
    $u = usuario_api();
    if (!in_array($u['role'], ['admin', 'projectOwner'], true)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    json(200, ['items' => usuarios_presentados(array_column(q('SELECT id FROM user_account ORDER BY id')->fetchAll(), 'id'), $u)]);
}

/** POST /api/users (admin) */
function api_usuario_crear(array $params): never {
    $u = usuario_api();
    if (!es_admin($u)) { no_encontrado_pelado(); }
    $in = leer_entrada($params, [
        'email' => regla_email(),
        'password' => regla_password(),
        'role' => ['en' => USUARIO_ROLES, 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
        'username' => regla_username(),
        'phone' => ['noVacio' => true, 'max' => 128, 'nulo' => true],
        'organization' => ['noVacio' => true, 'max' => 128, 'nulo' => true],
        'language' => ['en' => USUARIO_IDIOMAS, 'nulo' => true],
        'subscribeToOwnCards' => ['tipo' => 'boolean'],
        'subscribeToCardWhenCommenting' => ['tipo' => 'boolean'],
        'turnOffRecentCardHighlighting' => ['tipo' => 'boolean'],
    ]);
    $email = strtolower($in['email']);
    $username = isset($in['username']) ? strtolower($in['username']) : null;
    if (q1('SELECT id FROM user_account WHERE email = ?', [$email]) !== null) { error_api(409, 'E_CONFLICT', 'Email already in use'); }
    if ($username !== null && q1('SELECT id FROM user_account WHERE username = ?', [$username]) !== null) {
        error_api(409, 'E_CONFLICT', 'Username already in use');
    }
    if (limite_activos_alcanzado()) { error_api(409, 'E_CONFLICT', 'Active limit reached'); }

    $id = nuevo_id();
    o_409_usuario_duplicado(fn() => insertar_fila('user_account', [
        'id' => $id, 'email' => $email, 'password' => password_hash($in['password'], PASSWORD_BCRYPT, ['cost' => 10]),
        'role' => $in['role'], 'name' => $in['name'], 'username' => $username,
        'phone' => $in['phone'] ?? null, 'organization' => $in['organization'] ?? null, 'language' => $in['language'] ?? null,
        'subscribe_to_own_cards' => $in['subscribeToOwnCards'] ?? false,
        'subscribe_to_card_when_commenting' => $in['subscribeToCardWhenCommenting'] ?? true,
        'turn_off_recent_card_highlighting' => $in['turnOffRecentCardHighlighting'] ?? false,
        'enable_favorites_by_default' => true,
        'default_editor_mode' => 'wysiwyg', 'default_home_view' => 'groupedProjects', 'default_projects_order' => 'byDefault',
        'is_sso_user' => false, 'is_deactivated' => false,
    ]));
    $nuevo = q1('SELECT * FROM user_account WHERE id = ?', [$id]);
    emitir_usuario('userCreate', $nuevo, null, $u);
    json(200, ['item' => presentar('user_account', $nuevo, $u)]);
}

/** GET /api/users/:id (:id puede ser 'me') */
function api_usuario_ver(array $params): never {
    $u = usuario_api();
    $id = exigir_id_o_me('id', (string)($params['id'] ?? ''));
    if ($id === 'me' || $id === (string)$u['id']) {
        $servicios = q('SELECT * FROM notification_service WHERE user_id = ? ORDER BY id', [$u['id']])->fetchAll();
        json(200, ['item' => presentar('user_account', $u, $u),
            'included' => ['notificationServices' => presentar_filas('notification_service', $servicios)]]);
    }
    if (!in_array($u['role'], ['admin', 'projectOwner'], true)) { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    $otro = usuario_o_404($id);
    json(200, ['item' => presentar('user_account', $otro, $u), 'included' => ['notificationServices' => []]]);
}

/** PATCH /api/users/:id */
function api_usuario_actualizar(array $params): never {
    $u = usuario_api();
    $reglas = ['id' => ['tipo' => 'id', 'requerido' => true]] + reglas_usuario();
    $in = leer_entrada($params, $reglas);
    $id = $in['id'];
    $esElMismo = $id === (string)$u['id'];

    $permitidas = ['id', 'name', 'avatar', 'phone', 'organization'];
    if ($esElMismo) { array_push($permitidas, ...USUARIO_PERSONALES); }
    elseif (es_admin($u)) { array_push($permitidas, 'role', 'isSsoUser', 'isDeactivated'); }
    else { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    if (es_admin($u)) { $permitidas[] = 'apiKey'; }
    if (array_diff(array_keys($in), $permitidas) !== []) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    $previa = usuario_o_404($id);
    // Usuarios SSO y el admin por defecto: el rol y el nombre vienen del IdP (lockedFieldNames).
    if (usuario_identidad_bloqueada($previa) && (!empty($in['role']) || !empty($in['name']))) {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    $cambios = [];
    foreach (['role' => 'role', 'name' => 'name', 'phone' => 'phone', 'organization' => 'organization', 'language' => 'language',
        'subscribeToOwnCards' => 'subscribe_to_own_cards', 'subscribeToCardWhenCommenting' => 'subscribe_to_card_when_commenting',
        'turnOffRecentCardHighlighting' => 'turn_off_recent_card_highlighting', 'enableFavoritesByDefault' => 'enable_favorites_by_default',
        'defaultEditorMode' => 'default_editor_mode', 'defaultHomeView' => 'default_home_view',
        'defaultProjectsOrder' => 'default_projects_order', 'isSsoUser' => 'is_sso_user', 'isDeactivated' => 'is_deactivated'] as $campo => $col) {
        if (array_key_exists($campo, $in)) { $cambios[$col] = $in[$campo]; }
    }
    if (array_key_exists('apiKey', $in)) {   // solo null: quita la clave
        $cambios['api_key_prefix'] = null; $cambios['api_key_hash'] = null; $cambios['api_key_created_at'] = null;
    }
    $desactiva = ($in['isDeactivated'] ?? null) === true && empty($previa['is_deactivated']);
    if (($in['isDeactivated'] ?? null) === false && !empty($previa['is_deactivated']) && limite_activos_alcanzado()) {
        error_api(409, 'E_CONFLICT', 'Active limit reached');
    }

    $nueva = $cambios === [] ? $previa : actualizar_fila('user_account', $id, $cambios);
    if ($desactiva) { cerrar_sesiones_usuario($id); }
    emitir_usuario('userUpdate', $nueva, $previa, $u);
    json(200, ['item' => presentar('user_account', $nueva, $u)]);
}

/** Verifica la contraseña actual de $usuario o corta con 403 'Invalid current password'. */
function exigir_password_actual(array $usuario, ?string $actual): void {
    if ($actual === null || $actual === '' || !is_string($usuario['password'] ?? null) || !password_verify($actual, $usuario['password'])) {
        error_api(403, 'E_FORBIDDEN', 'Invalid current password');
    }
}

/** PATCH /api/users/:id/email */
function api_usuario_email(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true], 'email' => regla_email(),
        'currentPassword' => ['noVacio' => true, 'max' => 256],
    ]);
    $esElMismo = $in['id'] === (string)$u['id'];
    if ($esElMismo) {
        if (empty($in['currentPassword'])) { error_api(403, 'E_FORBIDDEN', 'Invalid current password'); }
    } elseif (!es_admin($u)) {
        error_api(404, 'E_NOT_FOUND', 'User not found');
    }
    $previa = usuario_o_404($in['id']);
    if (usuario_identidad_bloqueada($previa)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    if ($esElMismo) { exigir_password_actual($previa, $in['currentPassword']); }

    $email = strtolower($in['email']);
    $otro = q1('SELECT id FROM user_account WHERE email = ? AND id <> ?', [$email, $in['id']]);
    if ($otro !== null) { error_api(409, 'E_CONFLICT', 'Email already in use'); }
    $nueva = o_409_usuario_duplicado(fn() => actualizar_fila('user_account', $in['id'], ['email' => $email]));
    emitir_usuario('userUpdate', $nueva, $previa, $u);
    json(200, ['item' => presentar('user_account', $nueva, $u)]);
}

/** PATCH /api/users/:id/password */
function api_usuario_password(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true], 'password' => regla_password(),
        'currentPassword' => ['noVacio' => true, 'max' => 256],
    ]);
    $esElMismo = $in['id'] === (string)$u['id'];
    if ($esElMismo) {
        if (empty($in['currentPassword'])) { error_api(403, 'E_FORBIDDEN', 'Invalid current password'); }
    } elseif (!es_admin($u)) {
        error_api(404, 'E_NOT_FOUND', 'User not found');
    }
    $previa = usuario_o_404($in['id']);
    if (usuario_identidad_bloqueada($previa)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    if ($esElMismo) { exigir_password_actual($previa, $in['currentPassword']); }

    $nueva = en_transaccion(function () use ($in) {
        $n = actualizar_fila('user_account', $in['id'], ['password' => password_hash($in['password'], PASSWORD_BCRYPT, ['cost' => 10])]);
        q('UPDATE user_account SET password_changed_at = UTC_TIMESTAMP(3) WHERE id = ?', [$in['id']]);
        return q1('SELECT * FROM user_account WHERE id = ?', [$in['id']]) ?? $n;
    });
    // Un cambio de contraseña cierra las demás sesiones; la de quien lo hace sigue viva.
    cerrar_sesiones_usuario($in['id'], $esElMismo ? token_sesion_actual() : null);
    // Como en Planka, un cambio solo de contraseña no genera userUpdate.
    json(200, ['item' => presentar('user_account', $nueva, $u)]);
}

/** PATCH /api/users/:id/username */
function api_usuario_username(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true], 'username' => regla_username(),
        'currentPassword' => ['noVacio' => true, 'max' => 256],
    ]);
    $esElMismo = $in['id'] === (string)$u['id'];
    if (!$esElMismo && !es_admin($u)) { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    $previa = usuario_o_404($in['id']);
    if (usuario_identidad_bloqueada($previa)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    if ($esElMismo) { exigir_password_actual($previa, $in['currentPassword'] ?? null); }

    $username = array_key_exists('username', $in) && $in['username'] !== null ? strtolower($in['username']) : null;
    if ($username !== null && q1('SELECT id FROM user_account WHERE username = ? AND id <> ?', [$username, $in['id']]) !== null) {
        error_api(409, 'E_CONFLICT', 'Username already in use');
    }
    $nueva = o_409_usuario_duplicado(fn() => actualizar_fila('user_account', $in['id'], ['username' => $username]));
    emitir_usuario('userUpdate', $nueva, $previa, $u);
    json(200, ['item' => presentar('user_account', $nueva, $u)]);
}

/** POST /api/users/:id/avatar (multipart `file`) */
function api_usuario_avatar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    if (es_admin($u)) { $previa = usuario_o_404($in['id']); }
    elseif ($in['id'] !== (string)$u['id']) { error_api(404, 'E_NOT_FOUND', 'User not found'); }
    else { $previa = $u; }

    $subida = recibir_subida('file');
    $archivoId = crear_uploaded_file('userAvatar', $subida['mime'], $subida['tamano']);
    $imagen = procesar_imagen($subida['tmp'], dir_uploaded_file('userAvatar', $archivoId), ['cover-180' => [180, 180, 'cover']]);
    @unlink($subida['tmp']);
    if ($imagen === null) {
        soltar_uploaded_file($archivoId);   // referencia 1 -> 0: borra la fila y la carpeta
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'File is not image');
    }

    $anterior = presentar_valor($previa['avatar'] ?? null, 'json');
    $nueva = actualizar_fila('user_account', $in['id'], ['avatar' => [
        'uploadedFileId' => $archivoId, 'extension' => $imagen['ext'], 'size' => $subida['tamano'],
    ]]);
    if (is_array($anterior) && isset($anterior['uploadedFileId'])) { soltar_uploaded_file((string)$anterior['uploadedFileId']); }
    emitir_usuario('userUpdate', $nueva, $previa, $u);
    json(200, ['item' => presentar('user_account', $nueva, $u)]);
}

/** POST /api/users/:id/api-key (admin) */
function api_usuario_api_key(array $params): never {
    $u = usuario_api();
    if (!es_admin($u)) { no_encontrado_pelado(); }
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $previa = usuario_o_404($in['id']);

    $k = generar_api_key();
    $nueva = en_transaccion(function () use ($in, $k) {
        actualizar_fila('user_account', $in['id'], ['api_key_prefix' => $k['prefijo'], 'api_key_hash' => hash('sha256', $k['clave'])]);
        q('UPDATE user_account SET api_key_created_at = UTC_TIMESTAMP(3) WHERE id = ?', [$in['id']]);
        return q1('SELECT * FROM user_account WHERE id = ?', [$in['id']]);
    });
    emitir_usuario('userUpdate', $nueva, $previa, $u);
    json(200, ['item' => presentar('user_account', $nueva, $u), 'included' => ['apiKey' => $k['clave']]]);
}

/** Borra un proyecto sin boards con lo que cuelga de él (mismas tablas que DELETE /api/projects/:id). */
function borrar_proyecto_vacio(string $proyectoId): void {
    q('DELETE FROM project_favorite WHERE project_id = ?', [$proyectoId]);
    q('DELETE FROM project_manager WHERE project_id = ?', [$proyectoId]);
    q('DELETE FROM background_image WHERE project_id = ?', [$proyectoId]);
    $grupos = ids_en('base_custom_field_group', 'project_id', [$proyectoId]);
    borrar_en('custom_field', 'base_custom_field_group_id', $grupos);
    borrar_en('custom_field_group', 'base_custom_field_group_id', $grupos);
    borrar_en('base_custom_field_group', 'id', $grupos);
    q('DELETE FROM project WHERE id = ?', [$proyectoId]);
}

/**
 * Borra lo que cuelga del usuario (delete-related de Planka + ruling F20: sin FKs en el esquema).
 * Los proyectos privados que le pertenecen (sin boards: lo verifica quien llama) se borran enteros.
 * Devuelve los proyectos compartidos que se quedaron sin ningún manager.
 */
function borrar_relacionados_usuario(string $id, array $privados): array {
    $managers = q('SELECT id, project_id FROM project_manager WHERE user_id = ?', [$id])->fetchAll();
    $proyectos = array_values(array_diff(array_unique(array_map('strval', array_column($managers, 'project_id'))), $privados));
    foreach ($privados as $p) { borrar_proyecto_vacio($p); }
    foreach (['identity_provider_user', 'session', 'project_favorite', 'project_manager', 'board_membership', 'board_subscription',
        'card_subscription', 'card_membership', 'notification', 'notification_service', 'api_uso', 'recordatorio_enviado'] as $t) {
        q("DELETE FROM `$t` WHERE user_id = ?", [$id]);
    }
    foreach ([['card', 'creator_user_id'], ['attachment', 'creator_user_id'], ['action', 'user_id'], ['comment', 'user_id'],
        ['notification', 'creator_user_id'], ['task', 'assignee_user_id']] as [$t, $c]) {
        q("UPDATE `$t` SET `$c` = NULL WHERE `$c` = ?", [$id]);
    }
    return array_values(array_filter($proyectos,
        fn($p) => (int)qv('SELECT COUNT(*) FROM project_manager WHERE project_id = ?', [$p]) === 0));
}

/** DELETE /api/users/:id (admin) */
function api_usuario_borrar(array $params): never {
    $u = usuario_api();
    if (!es_admin($u)) { no_encontrado_pelado(); }
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $usuario = usuario_o_404($in['id']);
    $defecto = (string)(config_app()['admin_defecto_email'] ?? '');
    if ($defecto !== '' && $usuario['email'] === $defecto) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    // Proyectos privados del usuario (dueño = uno de sus managers): Planka los borra. Con boards no se toca nada.
    $privados = array_map('strval', q('SELECT p.id FROM project p JOIN project_manager m ON m.id = p.owner_project_manager_id
        WHERE m.user_id = ? ORDER BY p.id', [$in['id']])->fetchAll(PDO::FETCH_COLUMN));
    foreach ($privados as $p) {
        if ((int)qv('SELECT COUNT(*) FROM board WHERE project_id = ?', [$p]) > 0) {
            error_api(422, 'E_UNPROCESSABLE_ENTITY', 'User owns private projects with boards');
        }
    }
    // Antes de borrar: después ya no hay a quién avisar.
    $relacionados = array_map('strval', q('SELECT user_id FROM project_manager WHERE project_id IN
        (SELECT project_id FROM project_manager WHERE user_id = ?)', [$in['id']])->fetchAll(PDO::FETCH_COLUMN));
    $datosPrivados = [];
    foreach ($privados as $p) {
        $datosPrivados[$p] = [
            'fila' => q1('SELECT * FROM project WHERE id = ?', [$p]),
            'usuarios' => usuarios_relacionados_proyecto($p),
            'fondos' => array_column(q('SELECT uploaded_file_id FROM background_image WHERE project_id = ?', [$p])->fetchAll(), 'uploaded_file_id'),
        ];
    }
    $huerfanos = en_transaccion(function () use ($in, $privados) {
        $h = borrar_relacionados_usuario($in['id'], $privados);
        q('DELETE FROM user_account WHERE id = ?', [$in['id']]);
        return $h;
    });
    foreach ($datosPrivados as $p => $d) {
        foreach ($d['fondos'] as $archivo) { soltar_uploaded_file((string)$archivo); }
        emitir_evento('projectDelete', ['item' => presentar('project', $d['fila'])], null, $u,
            ['boards' => [], 'project' => (string)$p, 'users' => array_values(array_diff($d['usuarios'], [$in['id']]))]);
    }
    $avatar = presentar_valor($usuario['avatar'] ?? null, 'json');
    if (is_array($avatar) && isset($avatar['uploadedFileId'])) { soltar_uploaded_file((string)$avatar['uploadedFileId']); }

    foreach ($huerfanos as $proyectoId) {
        if (es_manager((string)$u['id'], $proyectoId)) { continue; }
        $mid = nuevo_id();
        insertar_fila('project_manager', ['id' => $mid, 'project_id' => $proyectoId, 'user_id' => $u['id']]);
        $proyecto = q1('SELECT * FROM project WHERE id = ?', [$proyectoId]);
        emitir_evento('projectManagerCreate', ['item' => presentar('project_manager', q1('SELECT * FROM project_manager WHERE id = ?', [$mid])),
            'included' => ['users' => [presentar('user_account', $u)], 'projects' => [presentar('project', $proyecto)]]],
            null, $u, ['boards' => [], 'project' => $proyectoId, 'users' => []]);
    }
    emitir_usuario('userDelete', $usuario, null, $u, $relacionados);
    json(200, ['item' => presentar('user_account', $usuario, $u)]);
}
