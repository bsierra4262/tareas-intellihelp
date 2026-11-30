<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  xTask: vencimiento de un ítem de checklist (tabla x_tarea).
// ============================================================

/** xTask {id, taskId, dueDate}. */
function x_presentar_tarea(string $taskId, ?array $fila): array {
    return ['id' => $taskId, 'taskId' => $taskId, 'dueDate' => fecha_iso($fila['vence'] ?? null)];
}

/** xTasks de los ítems $taskIds que tienen fila. */
function x_tareas_de(array $taskIds): array {
    return array_map(fn($f) => x_presentar_tarea((string)$f['task_id'], $f), filas_en('x_tarea', 'task_id', $taskIds, 'task_id'));
}

/** PATCH /api/x/tasks/:id {dueDate: iso|null} — null borra la fila. */
function api_x_tarea_actualizar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    $boardId = x_board_de('task', $id);
    if ($boardId === null) { error_api(404, 'E_NOT_FOUND', 'Task not found'); }
    x_exigir_editar($u, $boardId);
    $in = leer_entrada([], ['dueDate' => ['tipo' => 'fecha', 'nulo' => true, 'requerido' => true]]);

    if ($in['dueDate'] === null) {
        q('DELETE FROM x_tarea WHERE task_id = ?', [$id]);
    } else {
        q('INSERT INTO x_tarea (task_id, vence) VALUES (?, ?) ON DUPLICATE KEY UPDATE vence = VALUES(vence)', [$id, fecha_a_db($in['dueDate'])]);
    }
    $item = x_presentar_tarea($id, q1('SELECT * FROM x_tarea WHERE task_id = ?', [$id]));
    x_registrar_cambio($boardId, 'task', $id, $item);
    json(200, ['item' => $item]);
}
