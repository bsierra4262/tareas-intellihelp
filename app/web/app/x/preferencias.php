<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  Preferencias personales (tema y correo). No van a /changes.
//  En la API los valores van en inglés como el resto de /api/x/*; en la base, en español.
// ============================================================

/** Tema de la API => x_preferencia.tema. */
const X_TEMAS = ['system' => 'sistema', 'light' => 'claro', 'dark' => 'oscuro'];
/** Correo de la API => x_preferencia.correo. */
const X_CORREOS = ['instant' => 'instantaneo', 'never' => 'nunca'];

/** preferences {theme, emailNotifications} (sin fila: los valores por defecto). */
function x_presentar_preferencias(?array $fila): array {
    return [
        'theme' => array_search($fila['tema'] ?? 'sistema', X_TEMAS, true),
        'emailNotifications' => array_search($fila['correo'] ?? 'instantaneo', X_CORREOS, true),
    ];
}

/** GET /api/x/me/preferences */
function api_x_preferencias_ver(array $params): never {
    $u = usuario_api();
    json(200, ['item' => x_presentar_preferencias(q1('SELECT * FROM x_preferencia WHERE user_id = ?', [$u['id']]))]);
}

/** PATCH /api/x/me/preferences {theme?: system|light|dark, emailNotifications?: instant|never} */
function api_x_preferencias_actualizar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([], [
        'theme' => ['en' => array_keys(X_TEMAS)],
        'emailNotifications' => ['en' => array_keys(X_CORREOS)],
    ]);
    $sets = [];
    $valores = [];
    if (isset($in['theme'])) { $sets[] = 'tema = ?'; $valores[] = X_TEMAS[$in['theme']]; }
    if (isset($in['emailNotifications'])) { $sets[] = 'correo = ?'; $valores[] = X_CORREOS[$in['emailNotifications']]; }
    if ($sets !== []) {
        q('INSERT IGNORE INTO x_preferencia (user_id) VALUES (?)', [$u['id']]);
        q('UPDATE x_preferencia SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP(3) WHERE user_id = ?', [...$valores, $u['id']]);
    }
    json(200, ['item' => x_presentar_preferencias(q1('SELECT * FROM x_preferencia WHERE user_id = ?', [$u['id']]))]);
}

/** Tema guardado del usuario ('sistema' | 'claro' | 'oscuro'); sin fila o si la tabla no está, 'sistema'. */
function x_tema_de_usuario(string $userId): string {
    try {
        return (string)(qv('SELECT tema FROM x_preferencia WHERE user_id = ?', [$userId]) ?? 'sistema');
    } catch (PDOException $e) {
        error_log('x_tema_de_usuario: ' . $e->getMessage());
        return 'sistema';
    }
}
