<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  Carpetas de proyectos del menú lateral (migración 009). Son compartidas: todos ven las mismas.
//   - Crear, renombrar, ordenar y borrar: admin o projectOwner (rol global).
//   - Mover un proyecto (PUT /api/x/projects/:id/folder): admin (en un proyecto que ve) o manager del proyecto.
//   - Ver: una carpeta se lista si tiene algún proyecto que el usuario ve, o si el usuario puede administrarlas.
//  Los cambios van a /changes (xFolderUpdate/Delete, xProjectFolderUpdate/Delete), nunca a webhooks.
// ============================================================

const X_CARPETA_SALTO = 65536;

/** folder {id, name, position}. */
function x_presentar_carpeta(array $fila): array {
    return ['id' => (string)$fila['id'], 'name' => (string)$fila['nombre'], 'position' => (float)$fila['posicion']];
}

/** ¿Puede crear, renombrar, ordenar y borrar carpetas? */
function x_administra_carpetas(array $u): bool {
    return in_array($u['role'] ?? '', ['admin', 'projectOwner'], true);
}

/** SQL (y sus valores) de los ids de proyecto que ve el usuario, como GET /api/projects. */
function x_sql_proyectos_visibles(array $u): array {
    $sql = 'SELECT project_id FROM project_manager WHERE user_id = ? UNION SELECT project_id FROM board_membership WHERE user_id = ?';
    if (es_admin($u)) { $sql .= ' UNION SELECT id FROM project WHERE owner_project_manager_id IS NULL'; }
    return [$sql, [$u['id'], $u['id']]];
}

/** Quienes ven el proyecto: sus managers, los miembros de sus tableros y, si es compartido, los admins activos. */
function x_usuarios_del_proyecto(string $proyectoId): array {
    $usuarios = usuarios_relacionados_proyecto($proyectoId);
    if (q1('SELECT id FROM project WHERE id = ? AND owner_project_manager_id IS NULL', [$proyectoId]) !== null) {
        $admins = q("SELECT id FROM user_account WHERE role = 'admin' AND is_deactivated = 0")->fetchAll(PDO::FETCH_COLUMN);
        $usuarios = [...$usuarios, ...array_map('strval', $admins)];
    }
    return array_values(array_unique($usuarios));
}

/** A quién le llega un cambio de la carpeta: quienes la administran y quienes ven alguno de sus proyectos. */
function x_usuarios_de_carpeta(string $carpetaId): array {
    $usuarios = array_map('strval', q("SELECT id FROM user_account WHERE role IN ('admin', 'projectOwner') AND is_deactivated = 0")
        ->fetchAll(PDO::FETCH_COLUMN));
    foreach (q('SELECT project_id FROM x_carpeta_proyecto WHERE carpeta_id = ?', [$carpetaId])->fetchAll(PDO::FETCH_COLUMN) as $p) {
        array_push($usuarios, ...x_usuarios_del_proyecto((string)$p));
    }
    return array_values(array_unique($usuarios));
}

/** Anota en /changes la ubicación de un proyecto (null = quedó suelto). Llamar después del commit; no tira. */
function x_avisar_ubicacion(string $proyectoId, ?string $carpetaId): void {
    try {
        $alcance = ['boards' => [], 'project' => $proyectoId, 'users' => x_usuarios_del_proyecto($proyectoId)];
        $fila = $carpetaId === null ? null : q1('SELECT * FROM x_carpeta WHERE id = ?', [$carpetaId]);
    } catch (Throwable $e) {
        error_log('x_avisar_ubicacion: ' . $e->getMessage());
        return;
    }
    if ($carpetaId === null) {
        emitir_cambio('xProjectFolderDelete', ['item' => ['id' => $proyectoId]], $alcance);
        return;
    }
    // Con la carpeta: quien ve el proyecto pero todavía no veía la carpeta (p. ej. su primer proyecto de "Tareas ITHOS")
    // la recibe acá y no tiene que esperar a recargar.
    emitir_cambio('xProjectFolderUpdate', [
        'item' => ['id' => $proyectoId, 'projectId' => $proyectoId, 'folderId' => $carpetaId],
        'included' => ['xFolders' => $fila === null ? [] : [x_presentar_carpeta($fila)]],
    ], $alcance);
}

/** 403 si no administra carpetas. */
function x_exigir_administrar_carpetas(array $u): void {
    if (!x_administra_carpetas($u)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
}

/** Fila de la carpeta o 404. */
function x_carpeta_o_404(string $id): array {
    $c = q1('SELECT * FROM x_carpeta WHERE id = ?', [$id]);
    if ($c === null) { error_api(404, 'E_NOT_FOUND', 'Folder not found'); }
    return $c;
}

/** Nombre válido: texto de 1 a 128 caracteres que no sea sólo espacios. */
function x_regla_nombre_carpeta(bool $requerido): array {
    return ['max' => 128, 'requerido' => $requerido, 'custom' => fn($v) => trim($v) !== ''];
}

/** GET /api/x/folders — {items: [folder], included: {projectFolders: [{projectId, folderId}]}} (sólo proyectos que ve). */
function api_x_carpetas_index(array $params): never {
    $u = usuario_api();
    [$visibles, $valores] = x_sql_proyectos_visibles($u);
    $ubicaciones = q("SELECT project_id, carpeta_id FROM x_carpeta_proyecto WHERE project_id IN ($visibles) ORDER BY project_id", $valores)->fetchAll();
    $carpetas = q('SELECT * FROM x_carpeta ORDER BY posicion, id')->fetchAll();
    if (!x_administra_carpetas($u)) {
        $conProyecto = array_flip(array_map(fn($f) => (string)$f['carpeta_id'], $ubicaciones));
        $carpetas = array_values(array_filter($carpetas, fn($c) => isset($conProyecto[(string)$c['id']])));
    }
    json(200, [
        'items' => array_map('x_presentar_carpeta', $carpetas),
        'included' => ['projectFolders' => array_map(fn($f) => ['projectId' => (string)$f['project_id'], 'folderId' => (string)$f['carpeta_id']], $ubicaciones)],
    ]);
}

/** POST /api/x/folders {name, position?} — sin position, al final. */
function api_x_carpeta_crear(array $params): never {
    $u = usuario_api();
    x_exigir_administrar_carpetas($u);
    $in = leer_entrada([], ['name' => x_regla_nombre_carpeta(true), 'position' => ['tipo' => 'number', 'min' => 0]]);
    $id = nuevo_id();
    $pos = $in['position'] ?? ((float)(qv('SELECT MAX(posicion) FROM x_carpeta') ?? 0) + X_CARPETA_SALTO);
    q('INSERT INTO x_carpeta (id, nombre, posicion, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP(3))', [$id, trim($in['name']), $pos]);
    $item = x_presentar_carpeta(x_carpeta_o_404($id));
    emitir_cambio('xFolderUpdate', ['item' => $item], ['boards' => [], 'project' => null, 'users' => x_usuarios_de_carpeta($id)]);
    json(200, ['item' => $item]);
}

/** PATCH /api/x/folders/:id {name?, position?} */
function api_x_carpeta_actualizar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_administrar_carpetas($u);
    x_carpeta_o_404($id);
    $in = leer_entrada([], ['name' => x_regla_nombre_carpeta(false), 'position' => ['tipo' => 'number', 'min' => 0]]);
    $sets = []; $valores = [];
    if (array_key_exists('name', $in)) { $sets[] = 'nombre = ?'; $valores[] = trim($in['name']); }
    if (array_key_exists('position', $in)) { $sets[] = 'posicion = ?'; $valores[] = $in['position']; }
    if ($sets !== []) {
        q('UPDATE x_carpeta SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [...$valores, $id]);
    }
    $item = x_presentar_carpeta(x_carpeta_o_404($id));
    if ($sets !== []) {
        emitir_cambio('xFolderUpdate', ['item' => $item], ['boards' => [], 'project' => null, 'users' => x_usuarios_de_carpeta($id)]);
    }
    json(200, ['item' => $item]);
}

/** DELETE /api/x/folders/:id — sus proyectos quedan sueltos (la FK borra sus filas). */
function api_x_carpeta_borrar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_administrar_carpetas($u);
    $item = x_presentar_carpeta(x_carpeta_o_404($id));
    $usuarios = x_usuarios_de_carpeta($id);   // antes de borrar: después ya no se sabe quién veía sus proyectos
    en_transaccion(function () use ($id) {
        q('DELETE FROM x_carpeta_proyecto WHERE carpeta_id = ?', [$id]);
        q('DELETE FROM x_carpeta WHERE id = ?', [$id]);
    });
    emitir_cambio('xFolderDelete', ['item' => ['id' => $id]], ['boards' => [], 'project' => null, 'users' => $usuarios]);
    json(200, ['item' => $item]);
}

/** PUT /api/x/projects/:id/folder {folderId: id|null} — idempotente. No lo ve: 404; lo ve sin poder moverlo: 403. */
function api_x_proyecto_carpeta(array $params): never {
    $u = usuario_api();
    $pid = x_id($params);
    if (!x_ve_proyecto($u, $pid)) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
    $compartido = q1('SELECT id FROM project WHERE id = ? AND owner_project_manager_id IS NULL', [$pid]) !== null;
    if (!es_manager((string)$u['id'], $pid) && !(es_admin($u) && $compartido)) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    $in = leer_entrada([], ['folderId' => ['tipo' => 'id', 'nulo' => true, 'requerido' => true]]);
    $carpeta = $in['folderId'];
    if ($carpeta !== null) { x_carpeta_o_404($carpeta); }

    $actual = qv('SELECT carpeta_id FROM x_carpeta_proyecto WHERE project_id = ?', [$pid]);
    $actual = $actual === null ? null : (string)$actual;
    if ($actual !== $carpeta) {
        if ($carpeta === null) {
            q('DELETE FROM x_carpeta_proyecto WHERE project_id = ?', [$pid]);
        } else {
            q('INSERT INTO x_carpeta_proyecto (project_id, carpeta_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(3))
               ON DUPLICATE KEY UPDATE carpeta_id = VALUES(carpeta_id)', [$pid, $carpeta]);
        }
        x_avisar_ubicacion($pid, $carpeta);
    }
    json(200, ['item' => ['projectId' => $pid, 'folderId' => $carpeta]]);
}

/**
 * Proyecto nuevo (POST /api/projects): si el proyecto anterior más reciente del mismo creador está en una carpeta,
 * el nuevo va a esa carpeta. "Creador" = el primer manager del proyecto (Planka no guarda quién lo creó, y el que lo
 * crea queda de manager antes que nadie). Llamar DESPUÉS del commit del alta: nunca tira (error_log y null), así una
 * falla acá (p. ej. la app subida antes que la migración 009) no rompe ni deshace la creación. Devuelve la carpeta o null.
 */
function x_carpeta_ubicar_nuevo(string $proyectoId, string $creadorId): ?string {
    try {
        return x_carpeta_ubicar_nuevo_o_tirar($proyectoId, $creadorId);
    } catch (Throwable $e) {
        error_log('x_carpeta_ubicar_nuevo: ' . $e->getMessage());
        return null;
    }
}

function x_carpeta_ubicar_nuevo_o_tirar(string $proyectoId, string $creadorId): ?string {
    $carpeta = qv('SELECT cp.carpeta_id FROM project p
        JOIN project_manager pm ON pm.project_id = p.id
            AND pm.id = (SELECT MIN(pm2.id) FROM project_manager pm2 WHERE pm2.project_id = p.id)
        LEFT JOIN x_carpeta_proyecto cp ON cp.project_id = p.id
        WHERE pm.user_id = ? AND p.id <> ?
        ORDER BY p.created_at DESC, p.id DESC LIMIT 1', [$creadorId, $proyectoId]);
    if ($carpeta === null) { return null; }
    q('INSERT INTO x_carpeta_proyecto (project_id, carpeta_id, created_at) VALUES (?, ?, UTC_TIMESTAMP(3))', [$proyectoId, $carpeta]);
    return (string)$carpeta;
}
