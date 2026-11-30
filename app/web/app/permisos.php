<?php
declare(strict_types=1);

// ============================================================
//  Permisos, iguales a los de Planka 2.1.1.
//   - admin: ve los proyectos compartidos (sin owner_project_manager_id) aunque no sea manager ni miembro.
//   - manager de un proyecto: ve todos sus boards.
//   - miembro de un board: ve sólo ese board.
//   - editar: sólo con membresía de rol 'editor' (así lo exigen las rutas de escritura de Planka;
//     ni el admin ni el manager editan sin ser miembros).
//  Los ids viajan como string; en la base son BIGINT.
// ============================================================

/** ¿El usuario (fila de user_account) es admin? */
function es_admin(array $u): bool {
    return ($u['role'] ?? '') === 'admin';
}

/** ¿El usuario es manager del proyecto? */
function es_manager(string $userId, string $projectId): bool {
    return q1('SELECT id FROM project_manager WHERE project_id = ? AND user_id = ?', [$projectId, $userId]) !== null;
}

/** Fila de board_membership del usuario en el board, o null. */
function membresia_board(string $userId, string $boardId): ?array {
    return q1('SELECT * FROM board_membership WHERE board_id = ? AND user_id = ?', [$boardId, $userId]);
}

/**
 * ¿Puede ver el board? Un admin ve los de proyectos compartidos; en proyectos con dueño
 * (o si no es admin) hace falta ser manager del proyecto o miembro del board.
 * Un board inexistente no se ve.
 */
function puede_ver_board(array $u, string $boardId): bool {
    $b = q1('SELECT b.id, b.project_id, p.owner_project_manager_id AS dueno
             FROM board b JOIN project p ON p.id = b.project_id WHERE b.id = ?', [$boardId]);
    if ($b === null) { return false; }
    if (es_admin($u) && $b['dueno'] === null) { return true; }
    return es_manager((string)$u['id'], (string)$b['project_id']) || membresia_board((string)$u['id'], $boardId) !== null;
}

/** ¿Puede escribir en el board? Sólo con membresía editor. */
function puede_editar_board(array $u, string $boardId): bool {
    $m = membresia_board((string)$u['id'], $boardId);
    return $m !== null && $m['role'] === 'editor';
}
