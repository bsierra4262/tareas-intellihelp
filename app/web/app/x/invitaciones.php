<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/interna.php';
require_once __DIR__ . '/../api/usuarios.php';   // regla_email, emitir_usuario, limite_activos_alcanzado

// ============================================================
//  Invitar por correo: si el correo no tiene cuenta, se crea un usuario SSO sin contraseña (role boardUser)
//  que queda vinculado en su primer ingreso por ITHub (resolver_usuario_oidc lo encuentra por email).
//  La membresía se crea con la ruta de Planka (api_interna) para heredar sus reglas, eventos y webhooks.
// ============================================================

/**
 * POST /api/x/invitations {email, name?, boardId, role: editor|viewer, canComment?}
 * Permiso: el de POST /api/boards/:boardId/board-memberships (manager del proyecto, admin o projectOwner);
 * quien no ve el board recibe 404 y quien lo ve sin ese permiso, 403.
 */
function api_x_invitar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada([], [
        'email' => regla_email(),
        'name' => ['max' => 128, 'noVacio' => true, 'nulo' => true],
        'boardId' => ['tipo' => 'id', 'requerido' => true],
        'role' => ['en' => ['editor', 'viewer'], 'requerido' => true],
        'canComment' => ['tipo' => 'boolean', 'nulo' => true],
    ]);
    x_exigir_ver($u, $in['boardId']);
    $proyectoId = (string)qv('SELECT project_id FROM board WHERE id = ?', [$in['boardId']]);
    if (!es_manager((string)$u['id'], $proyectoId) || !in_array($u['role'], ['admin', 'projectOwner'], true)) {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    $email = strtolower(trim($in['email']));
    $usuario = q1('SELECT * FROM user_account WHERE LOWER(email) = ?', [$email]);
    if ($usuario === null) {
        if (limite_activos_alcanzado()) { error_api(409, 'E_CONFLICT', 'Active limit reached'); }
        $nombre = trim((string)($in['name'] ?? '')) ?: explode('@', $email, 2)[0];
        $id = nuevo_id();
        o_409_usuario_duplicado(fn() => insertar_fila('user_account', [
            'id' => $id, 'email' => $email, 'role' => 'boardUser', 'name' => $nombre,
            'subscribe_to_own_cards' => false, 'subscribe_to_card_when_commenting' => true,
            'turn_off_recent_card_highlighting' => false, 'enable_favorites_by_default' => true,
            'default_editor_mode' => 'wysiwyg', 'default_home_view' => 'groupedProjects', 'default_projects_order' => 'byDefault',
            'is_sso_user' => true, 'is_deactivated' => false,
        ]));
        $usuario = q1('SELECT * FROM user_account WHERE id = ?', [$id]);
        emitir_usuario('userCreate', $usuario, null, $u);
    } elseif ((int)$usuario['is_deactivated'] === 1) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'User is deactivated');
    }

    $cuerpo = ['userId' => (string)$usuario['id'], 'role' => $in['role']];
    if (array_key_exists('canComment', $in)) { $cuerpo['canComment'] = $in['canComment']; }
    $r = api_interna('POST', "/api/boards/{$in['boardId']}/board-memberships", $cuerpo, $u);
    if ($r->status !== 200) { throw $r; }
    json(200, ['item' => $r->cuerpo['item'], 'included' => ['users' => [presentar('user_account', $usuario, $u)]]]);
}
