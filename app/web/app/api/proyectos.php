<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/../eventos.php';
require_once __DIR__ . '/../archivos.php';
require_once __DIR__ . '/../x/carpetas.php';   // x_carpeta_ubicar_nuevo, x_avisar_ubicacion

// ============================================================
//  GET /api/projects — proyectos accesibles del usuario (api/controllers/projects/index.js de Planka).
//  Manager: proyecto completo. Admin: además los compartidos. Miembro: sólo sus boards.
// ============================================================

function api_proyectos_index(array $params): never {
    $u = usuario_api();
    $uid = (string)$u['id'];

    // Proyectos que maneja (orden por id de project_manager, como Planka)
    $managerIds = array_column(q('SELECT project_id FROM project_manager WHERE user_id = ? ORDER BY id', [$uid])->fetchAll(), 'project_id');
    $totalmenteVisibles = $managerIds;

    $compartidos = [];
    if (es_admin($u)) {
        $sql = 'SELECT * FROM project WHERE owner_project_manager_id IS NULL';
        if ($managerIds !== []) { $sql .= ' AND id NOT IN (' . marcas(count($managerIds)) . ')'; }
        $compartidos = q($sql . ' ORDER BY id', $managerIds)->fetchAll();
        array_push($totalmenteVisibles, ...array_column($compartidos, 'id'));
    }

    // Boards donde es miembro, de proyectos que no ve completos
    $membresias = q('SELECT * FROM board_membership WHERE user_id = ? ORDER BY id', [$uid])->fetchAll();
    $boardsMiembro = filas_en('board', 'id', array_column($membresias, 'board_id'));
    $boardsMiembro = array_values(array_filter($boardsMiembro, fn($b) => !in_array($b['project_id'], $totalmenteVisibles)));

    $proyectoIds = [...$managerIds, ...unicos(array_column($boardsMiembro, 'project_id'))];
    $proyectos = filas_en('project', 'id', $proyectoIds);
    array_push($proyectos, ...$compartidos);
    array_push($proyectoIds, ...array_column($compartidos, 'id'));

    $boards = [...filas_en('board', 'project_id', $totalmenteVisibles, 'position, id'), ...$boardsMiembro];

    $favoritos = array_flip(array_column(
        $proyectoIds === [] ? [] : q('SELECT project_id FROM project_favorite WHERE user_id = ? AND project_id IN (' . marcas(count($proyectoIds)) . ')',
            [$uid, ...$proyectoIds])->fetchAll(), 'project_id'));

    $managers = filas_en('project_manager', 'project_id', $proyectoIds);
    $imagenes = filas_en('background_image', 'project_id', $proyectoIds);
    $grupos = filas_en('base_custom_field_group', 'project_id', $proyectoIds);
    $campos = filas_en('custom_field', 'base_custom_field_group_id', array_column($grupos, 'id'), 'position, id');

    $servicios = [];
    if ($managerIds !== []) {
        $boardsDeManager = array_column(array_filter($boards, fn($b) => in_array($b['project_id'], $managerIds)), 'id');
        $servicios = filas_en('notification_service', 'board_id', $boardsDeManager);
    }

    $items = array_map(function ($p) use ($favoritos) {
        $x = presentar('project', $p);
        $x['isFavorite'] = isset($favoritos[$p['id']]);
        return $x;
    }, $proyectos);

    json(200, [
        'items' => $items,
        'included' => [
            'projectManagers' => presentar_filas('project_manager', $managers),
            'baseCustomFieldGroups' => presentar_filas('base_custom_field_group', $grupos),
            'boards' => presentar_filas('board', $boards),
            'boardMemberships' => presentar_filas('board_membership', $membresias),
            'customFields' => presentar_filas('custom_field', $campos),
            'notificationServices' => presentar_filas('notification_service', $servicios),
            'users' => usuarios_presentados(array_column($managers, 'user_id'), $u),
            'backgroundImages' => array_map('presentar_background_image', $imagenes),
        ],
    ]);
}

// ============================================================
//  POST /api/projects — crea el proyecto; el que lo crea queda de project_manager y, si es privado,
//  también de dueño (owner_project_manager_id). Sólo admin o projectOwner (a los demás Planka les
//  contesta 404 pelado).
// ============================================================

function api_proyecto_crear(array $params): never {
    $u = usuario_api();
    if (!in_array($u['role'], ['admin', 'projectOwner'], true)) { no_encontrado_pelado(); }
    $in = leer_entrada($params, [
        'type' => ['en' => ['private', 'shared'], 'requerido' => true],
        'name' => ['max' => 128, 'requerido' => true],
        'description' => ['noVacio' => true, 'max' => 1024, 'nulo' => true],
    ]);

    $proyectoId = nuevo_id();
    $managerId = nuevo_id();
    $proyecto = en_transaccion(function () use ($in, $u, $proyectoId, $managerId) {
        insertar_fila('project', ['id' => $proyectoId, 'name' => $in['name'], 'description' => $in['description'] ?? null, 'is_hidden' => 0]);
        insertar_fila('project_manager', ['id' => $managerId, 'project_id' => $proyectoId, 'user_id' => $u['id']]);
        if ($in['type'] === 'private') {
            return actualizar_fila('project', $proyectoId, ['owner_project_manager_id' => $managerId]);
        }
        return q1('SELECT * FROM project WHERE id = ?', [$proyectoId]);
    });
    $item = presentar('project', $proyecto);
    emitir_evento('projectCreate', ['item' => $item], null, $u, ['boards' => [], 'project' => $proyectoId, 'users' => []]);
    // Extensión (carpetas del lateral), ya fuera de la transacción: va a la carpeta del proyecto anterior del mismo
    // creador. No cambia la respuesta y si falla (p. ej. sin la migración 009) el proyecto igual queda creado.
    $carpeta = x_carpeta_ubicar_nuevo($proyectoId, (string)$u['id']);
    if ($carpeta !== null) { x_avisar_ubicacion($proyectoId, $carpeta); }
    json(200, [
        'item' => $item,
        'included' => ['projectManagers' => [presentar('project_manager', q1('SELECT * FROM project_manager WHERE id = ?', [$managerId]))]],
    ]);
}

// ============================================================
//  DELETE /api/projects/:id — sólo un manager, y sólo si no tiene boards (422 si tiene).
// ============================================================

function api_proyecto_borrar(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['id']]);
    if ($proyecto === null || !es_manager((string)$u['id'], $in['id'])) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
    if ((int)qv('SELECT COUNT(*) FROM board WHERE project_id = ?', [$in['id']]) > 0) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Must not have boards');
    }

    $relacionados = usuarios_relacionados_proyecto($in['id']);   // antes de borrar: después ya no hay a quién avisar
    $archivosFondo = array_column(q('SELECT uploaded_file_id FROM background_image WHERE project_id = ?', [$in['id']])->fetchAll(), 'uploaded_file_id');
    en_transaccion(function () use ($in) {
        q('DELETE FROM project_favorite WHERE project_id = ?', [$in['id']]);
        q('DELETE FROM project_manager WHERE project_id = ?', [$in['id']]);
        q('DELETE FROM background_image WHERE project_id = ?', [$in['id']]);
        $grupos = ids_en('base_custom_field_group', 'project_id', [$in['id']]);
        borrar_en('custom_field', 'base_custom_field_group_id', $grupos);
        borrar_en('custom_field_group', 'base_custom_field_group_id', $grupos);
        borrar_en('base_custom_field_group', 'id', $grupos);
        q('DELETE FROM project WHERE id = ?', [$in['id']]);
    });
    foreach ($archivosFondo as $archivo) { soltar_uploaded_file((string)$archivo); }   // ruling F13: no quedan archivos huérfanos
    $item = presentar('project', $proyecto);
    emitir_evento('projectDelete', ['item' => $item], null, $u, ['boards' => [], 'project' => $in['id'], 'users' => $relacionados]);
    json(200, ['item' => $item]);
}

// ============================================================
//  GET /api/projects/:id — el proyecto con lo que ve quien lo pide (projects/show.js de Planka).
//  Manager (o admin en un proyecto compartido): todos los boards. Los demás: sólo los boards donde son miembros;
//  sin ninguno, 404.
// ============================================================

function api_proyecto_ver(array $params): never {
    $u = usuario_api();
    $uid = (string)$u['id'];
    $in = leer_entrada($params, ['id' => ['tipo' => 'id', 'requerido' => true]]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['id']]);
    if ($proyecto === null) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }

    $esManager = es_manager($uid, $in['id']);
    $membresias = q('SELECT * FROM board_membership WHERE project_id = ? AND user_id = ? ORDER BY id', [$in['id'], $uid])->fetchAll();

    $boards = null;
    if (!es_admin($u) || $proyecto['owner_project_manager_id'] !== null) {
        if (!$esManager) {
            if ($membresias === []) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
            $boards = filas_en('board', 'id', array_column($membresias, 'board_id'));
        }
    }
    $boards ??= filas_en('board', 'project_id', [$in['id']], 'position, id');

    $managers = filas_en('project_manager', 'project_id', [$in['id']]);
    $grupos = filas_en('base_custom_field_group', 'project_id', [$in['id']]);
    $campos = filas_en('custom_field', 'base_custom_field_group_id', array_column($grupos, 'id'), 'position, id');
    $servicios = $esManager ? filas_en('notification_service', 'board_id', array_column($boards, 'id')) : [];

    $item = presentar('project', $proyecto);
    $item['isFavorite'] = q1('SELECT id FROM project_favorite WHERE project_id = ? AND user_id = ?', [$in['id'], $uid]) !== null;
    json(200, [
        'item' => $item,
        'included' => [
            'projectManagers' => presentar_filas('project_manager', $managers),
            'baseCustomFieldGroups' => presentar_filas('base_custom_field_group', $grupos),
            'boards' => presentar_filas('board', $boards),
            'boardMemberships' => presentar_filas('board_membership', $membresias),
            'customFields' => presentar_filas('custom_field', $campos),
            'notificationServices' => presentar_filas('notification_service', $servicios),
            'users' => usuarios_presentados(array_column($managers, 'user_id'), $u),
            'backgroundImages' => array_map('presentar_background_image', filas_en('background_image', 'project_id', [$in['id']])),
        ],
    ]);
}

// ============================================================
//  PATCH /api/projects/:id (projects/update.js + helpers/projects/update-one.js de Planka)
// ============================================================

/** Degradados válidos (api/models/Project.js, BACKGROUND_GRADIENTS). */
const FONDOS_GRADIENTE = [
    'old-lime', 'ocean-dive', 'tzepesch-style', 'jungle-mesh', 'strawberry-dust', 'purple-rose', 'sun-scream', 'warm-rust',
    'sky-change', 'green-eyes', 'blue-xchange', 'blood-orange', 'sour-peel', 'green-ninja', 'algae-green', 'coral-reef',
    'steel-grey', 'heat-waves', 'velvet-lounge', 'purple-rain', 'blue-steel', 'blueish-curve', 'prism-light', 'green-mist',
    'red-curtain',
];

/** Admins activos de un proyecto compartido (los que lo ven sin ser managers ni miembros). */
function admins_del_proyecto(array $proyecto): array {
    if ($proyecto['owner_project_manager_id'] !== null) { return []; }
    return array_map('strval', q("SELECT id FROM user_account WHERE role = 'admin' AND is_deactivated = 0")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Actualiza un proyecto con las reglas de updateOne de Planka y avisa del cambio.
 * $valores usa claves de columna; puede traer `owner_project_manager` / `background_image` (filas ya validadas)
 * y `is_favorite` (bool, sólo del actor). Tira los 409/422 de Planka. Devuelve la fila nueva.
 */
function actualizar_proyecto(array $proyecto, array $valores, array $actor): array {
    $favorito = $valores['is_favorite'] ?? null;
    $nuevoDueno = $valores['owner_project_manager'] ?? null;
    $imagen = $valores['background_image'] ?? null;
    unset($valores['is_favorite'], $valores['owner_project_manager'], $valores['background_image']);
    $pid = (string)$proyecto['id'];

    if ($imagen !== null) { $valores['background_image_id'] = $imagen['id']; }
    if ($nuevoDueno !== null) {
        if ($proyecto['owner_project_manager_id'] !== null) {
            if ((string)$nuevoDueno['id'] !== (string)$proyecto['owner_project_manager_id']) {
                error_api(409, 'E_CONFLICT', 'Project already has owner project manager');
            }
            $nuevoDueno = null;   // ya es el dueño: no hay cambio de dueño
        } else {
            if ((int)qv('SELECT COUNT(*) FROM project_manager WHERE project_id = ? AND id <> ?', [$pid, $nuevoDueno['id']]) > 0) {
                error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Owner project manager must be last manager');
            }
            $valores['owner_project_manager_id'] = $nuevoDueno['id'];
        }
    }

    $tipo = array_key_exists('background_type', $valores) ? $valores['background_type'] : $proyecto['background_type'];
    if ($tipo === null) {
        $valores['background_image_id'] = null;
        $valores['background_gradient'] = null;
    } elseif ($tipo === 'gradient') {
        $degradado = array_key_exists('background_gradient', $valores) ? $valores['background_gradient'] : $proyecto['background_gradient'];
        if ($degradado === null || $degradado === '') { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Background gradient must be present'); }
        $valores['background_image_id'] = null;
    } elseif ($tipo === 'image') {
        $imagenId = array_key_exists('background_image_id', $valores) ? $valores['background_image_id'] : $proyecto['background_image_id'];
        if ($imagenId === null) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Background image must be present'); }
        $valores['background_gradient'] = null;
    }

    // Los usuarios que ven el proyecto antes del cambio: si deja de ser compartido, los admins ajenos lo pierden.
    $antes = $nuevoDueno !== null ? array_merge(usuarios_relacionados_proyecto($pid), admins_del_proyecto($proyecto)) : [];

    // Sólo lo que de verdad cambia: un PATCH sin cambios (o sólo isFavorite) no escribe ni avisa.
    $valores = array_filter($valores, fn($v, $col) => !proyecto_mismo_valor($proyecto[$col] ?? null, $v), ARRAY_FILTER_USE_BOTH);
    if ($valores === []) {
        $nuevo = $proyecto;
    } else {
        $nuevo = actualizar_fila('project', $pid, $valores);
        emitir_evento('projectUpdate', ['item' => presentar('project', $nuevo)], ['item' => presentar('project', $proyecto)], $actor,
            ['boards' => [], 'project' => $pid, 'users' => []]);
    }
    if ($nuevoDueno !== null) {
        $perdieron = array_values(array_diff(array_unique($antes), usuarios_relacionados_proyecto($pid)));
        if ($perdieron !== []) {
            emitir_cambio('projectUpdate', ['item' => ['id' => $pid, 'ownerProjectManagerId' => (string)$nuevo['owner_project_manager_id']]],
                ['boards' => [], 'project' => null, 'users' => $perdieron]);
        }
    }

    if ($favorito !== null) {
        $eraFavorito = q1('SELECT id FROM project_favorite WHERE project_id = ? AND user_id = ?', [$pid, $actor['id']]) !== null;
        if ($favorito !== $eraFavorito) {
            if ($favorito) {
                try { insertar_fila('project_favorite', ['id' => nuevo_id(), 'project_id' => $pid, 'user_id' => $actor['id']]); }
                catch (PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1062) { throw $e; } }
            } else {
                q('DELETE FROM project_favorite WHERE project_id = ? AND user_id = ?', [$pid, $actor['id']]);
            }
            // Sólo le llega a quien lo marcó, y sin webhook (Planka tampoco lo manda).
            emitir_cambio('projectUpdate', ['item' => ['isFavorite' => $favorito, 'id' => $pid]],
                ['boards' => [], 'project' => null, 'users' => [(string)$actor['id']]]);
        }
    }
    return $nuevo;
}

/** ¿El valor nuevo de una columna de project es el que ya tiene? (la base devuelve texto; bool e int se comparan como 0/1) */
function proyecto_mismo_valor(mixed $actual, mixed $nuevo): bool {
    if ($actual === null || $nuevo === null) { return $actual === $nuevo; }
    if (is_bool($nuevo)) { $nuevo = (int)$nuevo; }
    return (string)$actual === (string)$nuevo;
}

function api_proyecto_actualizar(array $params): never {
    $u = usuario_api();
    $uid = (string)$u['id'];
    $in = leer_entrada($params, [
        'id' => ['tipo' => 'id', 'requerido' => true],
        'ownerProjectManagerId' => ['tipo' => 'id', 'nulo' => true],
        'backgroundImageId' => ['tipo' => 'id', 'nulo' => true],
        'name' => ['max' => 128, 'noVacio' => true],
        'description' => ['max' => 1024, 'noVacio' => true, 'nulo' => true],
        'backgroundType' => ['en' => ['gradient', 'image'], 'nulo' => true],
        'backgroundGradient' => ['en' => FONDOS_GRADIENTE, 'nulo' => true],
        'isHidden' => ['tipo' => 'boolean'],
        'isFavorite' => ['tipo' => 'boolean'],
    ]);
    $proyecto = q1('SELECT * FROM project WHERE id = ?', [$in['id']]);
    if ($proyecto === null) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }

    $esManager = es_manager($uid, $in['id']);
    // Quien no ve el proyecto (ni manager, ni miembro de uno de sus boards, ni admin con el proyecto compartido)
    // recibe 404, pida lo que pida: Planka acá deja pasar un cuerpo vacío y devuelve el proyecto.
    if (!$esManager && !(es_admin($u) && $proyecto['owner_project_manager_id'] === null)
        && (int)qv('SELECT COUNT(*) FROM board_membership WHERE project_id = ? AND user_id = ?', [$in['id'], $uid]) === 0) {
        error_api(404, 'E_NOT_FOUND', 'Project not found');
    }
    $permitidas = ['id', 'isFavorite'];
    if ($proyecto['owner_project_manager_id'] !== null) {
        if ($esManager) {
            if (($in['ownerProjectManagerId'] ?? null) !== null) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
            array_push($permitidas, 'ownerProjectManagerId', 'isHidden');
        }
    } elseif (es_admin($u)) {
        array_push($permitidas, 'ownerProjectManagerId', 'isHidden');
    } elseif ($esManager) {
        $permitidas[] = 'isHidden';
    }
    if ($esManager) { array_push($permitidas, 'backgroundImageId', 'name', 'description', 'backgroundType', 'backgroundGradient'); }
    if (array_diff(array_keys($in), $permitidas) !== []) { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }

    $valores = [];
    if (($in['ownerProjectManagerId'] ?? null) !== null) {
        $dueno = q1('SELECT * FROM project_manager WHERE id = ? AND project_id = ?', [$in['ownerProjectManagerId'], $in['id']]);
        if ($dueno === null) { error_api(404, 'E_NOT_FOUND', 'Owner project manager not found'); }
        $valores['owner_project_manager'] = $dueno;
    } elseif (array_key_exists('ownerProjectManagerId', $in)) {
        $valores['owner_project_manager_id'] = null;   // Planka lo deja pasar tal cual cuando viene null
    }
    if (($in['backgroundImageId'] ?? null) !== null) {
        $imagen = q1('SELECT * FROM background_image WHERE id = ? AND project_id = ?', [$in['backgroundImageId'], $in['id']]);
        if ($imagen === null) { error_api(404, 'E_NOT_FOUND', 'Background image not found'); }
        $valores['background_image'] = $imagen;
    } elseif (array_key_exists('backgroundImageId', $in)) {
        $valores['background_image_id'] = null;
    }

    foreach (['name' => 'name', 'description' => 'description', 'backgroundType' => 'background_type',
        'backgroundGradient' => 'background_gradient', 'isHidden' => 'is_hidden'] as $campo => $columna) {
        if (array_key_exists($campo, $in)) { $valores[$columna] = $in[$campo]; }
    }
    if (array_key_exists('isFavorite', $in)) { $valores['is_favorite'] = $in['isFavorite']; }

    $nuevo = actualizar_proyecto($proyecto, $valores, $u);
    json(200, ['item' => presentar('project', $nuevo)]);
}
