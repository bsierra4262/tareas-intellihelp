<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/escritura.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../eventos.php';

// ============================================================
//  Extensiones propias (/api/x/*): lo que Planka no guarda vive en tablas x_* y sale por acá,
//  sin tocar ni un campo de la API de Planka. Utilidades compartidas por los handlers x/*.php.
//  Convención de cada handler: usuario_api() -> id de ruta -> permiso -> cuerpo (así quien no ve
//  el tablero recibe 404 aunque mande un cuerpo inválido).
// ============================================================

/**
 * Anota en /changes un cambio de una extensión: evento x<Tipo>Update (o x<Tipo>Delete si $item es null).
 * $tipo = 'card' | 'board' | 'list' | 'task' | 'customField' (también acepta 'xCard', etc.).
 * Sólo emitir_cambio: los eventos x* nunca van a webhooks (ruling P3). Llamar después del commit; no tira.
 */
function x_registrar_cambio(string $boardId, string $tipo, string $id, ?array $item): void {
    if (preg_match('/^x[A-Z]/', $tipo)) { $tipo = substr($tipo, 1); }
    $evento = 'x' . ucfirst($tipo) . ($item === null ? 'Delete' : 'Update');
    emitir_cambio($evento, ['item' => $item ?? ['id' => $id]], ['boards' => [$boardId], 'project' => null, 'users' => []]);
}

/** Corta con 404 E_NOT_FOUND (como Planka) si el usuario no ve el board. */
function x_exigir_ver(array $u, string $boardId): void {
    if (!puede_ver_board($u, $boardId)) { error_api(404, 'E_NOT_FOUND', 'Board not found'); }
}

/** No ve: 404; ve pero no tiene membresía editor: 403 E_FORBIDDEN. */
function x_exigir_editar(array $u, string $boardId): void {
    x_exigir_ver($u, $boardId);
    if (!puede_editar_board($u, $boardId)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
}

/**
 * Board al que pertenece una fila de Planka, o null si no existe.
 * $tabla: 'card' | 'task' | 'list' | 'custom_field' (un campo de un grupo base es del proyecto: null).
 */
function x_board_de(string $tabla, string $id): ?string {
    $b = match ($tabla) {
        'card', 'list' => qv("SELECT board_id FROM `$tabla` WHERE id = ?", [$id]),
        'task' => qv('SELECT c.board_id FROM task t JOIN task_list tl ON tl.id = t.task_list_id JOIN card c ON c.id = tl.card_id
                      WHERE t.id = ?', [$id]),
        'custom_field' => qv('SELECT COALESCE(g.board_id, c.board_id) FROM custom_field f
                              JOIN custom_field_group g ON g.id = f.custom_field_group_id
                              LEFT JOIN card c ON c.id = g.card_id WHERE f.id = ?', [$id]),
        default => throw new InvalidArgumentException("x_board_de: tabla no soportada: $tabla"),
    };
    return $b === null ? null : (string)$b;
}

/** ¿Ve el proyecto? Manager, miembro de algún tablero suyo, o admin si es compartido (como GET /api/projects). */
function x_ve_proyecto(array $u, string $proyectoId): bool {
    $p = q1('SELECT id, owner_project_manager_id FROM project WHERE id = ?', [$proyectoId]);
    if ($p === null) { return false; }
    if (es_admin($u) && $p['owner_project_manager_id'] === null) { return true; }
    return es_manager((string)$u['id'], $proyectoId)
        || q1('SELECT id FROM board_membership WHERE project_id = ? AND user_id = ? LIMIT 1', [$proyectoId, $u['id']]) !== null;
}

/** Id de ruta validado (400 de Sails si no es un id). */
function x_id(array $params, string $nombre = 'id'): string {
    return exigir_id($nombre, (string)($params[$nombre] ?? ''));
}

/** Hora actual de la base en el formato que guarda (UTC con milisegundos). */
function x_ahora_db(): string {
    return (string)qv('SELECT UTC_TIMESTAMP(3)');
}

/** Valor de x_cursor (null si no está): marcas de lectura de los procesos del cron (correo a tablero, push). */
function x_cursor_leer(string $nombre): ?string {
    $v = qv('SELECT valor FROM x_cursor WHERE nombre = ?', [$nombre]);
    return $v === null ? null : (string)$v;
}

function x_cursor_poner(string $nombre, string $valor): void {
    q('INSERT INTO x_cursor (nombre, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)', [$nombre, $valor]);
}
