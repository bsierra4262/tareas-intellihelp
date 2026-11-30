<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/interna.php';
require_once __DIR__ . '/tableros.php';   // x_presentar_tablero

// ============================================================
//  Plantillas y copia de tableros (Plan 3, Task 23).
//  - POST /api/x/boards/:id/copy: el tablero nuevo se crea con la ruta de Planka (api_interna, como quien copia: mismo
//    permiso, misma posición, su membresía de editor y boardCreate en /changes y webhooks, ruling P12); después, en una
//    sola transacción, se copia el contenido. Si la copia falla, el tablero nuevo se borra (también por la ruta de Planka).
//  - GET /api/x/templates/boards: los tableros marcados como plantilla (x_tablero.es_plantilla) que el usuario ve.
//  Las tarjetas plantilla no necesitan ruta propia: PATCH /api/x/cards/:id {isTemplate} y duplicate de Planka.
// ============================================================

/** Columnas de `board` que se copian tal cual (los ajustes del tablero). */
const X_COPIA_AJUSTES_TABLERO = ['default_view', 'default_card_type', 'limit_card_types_to_default_one', 'always_display_card_creator',
    'expand_task_lists_by_default', 'display_card_ages'];

/**
 * POST /api/x/boards/:id/copy {projectId, name, includeCards: bool, asTemplate?: bool} -> {item: board, included}
 * Ver el origen (si no, 404) y ser manager del proyecto destino (si no lo ve o no existe, 404; si lo ve sin ser manager, 403).
 * Copia listas activas y cerradas (no las archivadas), etiquetas, grupos y campos del tablero, fondo y votos; con
 * includeCards, las tarjetas de esas listas con descripción, etiquetas, checklists (tareas sin hacer), campos y sus
 * valores y sus extensiones. Nunca comentarios, adjuntos, actividad ni miembros.
 */
function api_x_tablero_copiar(array $params): never {
    $u = usuario_api();
    $origenId = x_id($params);
    x_exigir_ver($u, $origenId);
    $in = leer_entrada([], [
        'projectId' => ['tipo' => 'id', 'requerido' => true],
        'name' => ['max' => 128, 'noVacio' => true, 'requerido' => true],
        'includeCards' => ['tipo' => 'boolean', 'requerido' => true],
        'asTemplate' => ['tipo' => 'boolean'],
    ]);
    $proyectoId = $in['projectId'];
    // Destino: hay que ser manager (paridad con Planka). Un proyecto que no ve (o que no existe) da 404, así no se
    // puede sondear ids; uno que ve sin ser manager, 403.
    if (!es_manager((string)$u['id'], $proyectoId)) {
        if (!x_ve_proyecto($u, $proyectoId)) { error_api(404, 'E_NOT_FOUND', 'Project not found'); }
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }

    $ultima = qv('SELECT MAX(position) FROM board WHERE project_id = ?', [$proyectoId]);
    $creado = api_interna('POST', '/api/projects/' . $proyectoId . '/boards',
        ['position' => ($ultima === null ? 0 : (float)$ultima) + 65536, 'name' => trim($in['name'])], $u);
    if ($creado->status !== 200) { throw $creado; }
    $nuevoId = (string)$creado->cuerpo['item']['id'];

    try {
        en_transaccion(fn() => x_copiar_contenido($origenId, $nuevoId, $u, (bool)$in['includeCards'], (bool)($in['asTemplate'] ?? false)));
    } catch (Throwable $e) {
        // El tablero ya existe (y se avisó): se borra para no dejar uno a medias.
        try {
            $borrado = api_interna('DELETE', '/api/boards/' . $nuevoId, null, $u);
            if ($borrado->status !== 200) {
                error_log("copiar tablero $origenId: no se pudo borrar el tablero a medias $nuevoId: HTTP {$borrado->status} "
                    . (string)($borrado->cuerpo['message'] ?? ''));
            }
        } catch (Throwable $e2) {
            error_log("copiar tablero $origenId: no se pudo borrar el tablero a medias $nuevoId: " . $e2->getMessage());
        }
        throw $e;
    }

    json(200, [
        'item' => presentar('board', q1('SELECT * FROM board WHERE id = ?', [$nuevoId])),
        'included' => [
            'boardMemberships' => $creado->cuerpo['included']['boardMemberships'] ?? [],
            'xBoards' => [x_presentar_tablero($nuevoId, q1('SELECT * FROM x_tablero WHERE board_id = ?', [$nuevoId]))],
        ],
    ]);
}

/** ¿Ve el proyecto? Manager, miembro de algún tablero suyo, o admin si es compartido (como GET /api/projects). */
function x_ve_proyecto(array $u, string $proyectoId): bool {
    $p = q1('SELECT id, owner_project_manager_id FROM project WHERE id = ?', [$proyectoId]);
    if ($p === null) { return false; }
    if (es_admin($u) && $p['owner_project_manager_id'] === null) { return true; }
    return es_manager((string)$u['id'], $proyectoId)
        || q1('SELECT id FROM board_membership WHERE project_id = ? AND user_id = ? LIMIT 1', [$proyectoId, $u['id']]) !== null;
}

/** Copia el contenido de $origenId al tablero recién creado $nuevoId. Corre dentro de la transacción. */
function x_copiar_contenido(string $origenId, string $nuevoId, array $u, bool $conTarjetas, bool $comoPlantilla): void {
    $origen = q1('SELECT * FROM board WHERE id = ?', [$origenId]);
    $mismoProyecto = (string)$origen['project_id'] === (string)qv('SELECT project_id FROM board WHERE id = ?', [$nuevoId]);
    $sets = implode(', ', array_map(fn($c) => "`$c` = ?", X_COPIA_AJUSTES_TABLERO));
    q("UPDATE board SET $sets WHERE id = ?", [...array_map(fn($c) => $origen[$c], X_COPIA_AJUSTES_TABLERO), $nuevoId]);

    $x = q1('SELECT * FROM x_tablero WHERE board_id = ?', [$origenId]);
    // La imagen de fondo es del proyecto: en otro proyecto no existe, el tablero queda sin fondo propio.
    $conImagen = ($x['fondo_tipo'] ?? null) === 'imagen';
    insertar_x('x_tablero', ['board_id' => $nuevoId,
        'fondo_tipo' => $conImagen && !$mismoProyecto ? null : ($x['fondo_tipo'] ?? null),
        'fondo_valor' => $x['fondo_valor'] ?? null,
        'fondo_imagen_id' => $mismoProyecto ? ($x['fondo_imagen_id'] ?? null) : null,
        'votos' => $x['votos'] ?? 'desactivados', 'es_plantilla' => (int)$comoPlantilla]);

    $etiquetas = [];
    foreach (filas_en('label', 'board_id', [$origenId], 'position, id') as $l) {
        $etiquetas[(string)$l['id']] = nuevo_id();
        insertar_fila('label', ['id' => $etiquetas[(string)$l['id']], 'board_id' => $nuevoId, 'position' => $l['position'], 'name' => $l['name'], 'color' => $l['color']]);
    }

    $listas = [];
    foreach (q("SELECT l.* FROM list l LEFT JOIN x_lista x ON x.list_id = l.id
                WHERE l.board_id = ? AND l.type IN ('active', 'closed') AND x.list_id IS NULL ORDER BY l.position, l.id", [$origenId])->fetchAll() as $l) {
        $listas[(string)$l['id']] = nuevo_id();
        insertar_fila('list', ['id' => $listas[(string)$l['id']], 'board_id' => $nuevoId, 'type' => $l['type'], 'position' => $l['position'],
            'name' => $l['name'], 'color' => $l['color']]);
    }

    $campos = new XMapaCampos($mismoProyecto);
    $campos->copiarGrupos(filas_en('custom_field_group', 'board_id', [$origenId], 'position, id'), ['board_id' => $nuevoId]);
    if (!$conTarjetas || $listas === []) { return; }

    $tarjetas = [];
    $filas = filas_en('card', 'list_id', array_keys($listas), 'position, id');
    foreach ($filas as $c) {
        $tarjetas[(string)$c['id']] = nuevo_id();
    }
    foreach ($filas as $c) {
        $id = $tarjetas[(string)$c['id']];
        insertar_fila('card', ['id' => $id, 'board_id' => $nuevoId, 'list_id' => $listas[(string)$c['list_id']], 'creator_user_id' => $u['id'],
            'type' => $c['type'], 'position' => $c['position'], 'name' => $c['name'], 'description' => $c['description'],
            'due_date' => $c['due_date'], 'is_due_completed' => $c['is_due_completed'], 'comments_total' => 0, 'is_closed' => $c['is_closed']]);
        q('UPDATE card SET list_changed_at = UTC_TIMESTAMP(3) WHERE id = ?', [$id]);
    }
    $ids = array_keys($tarjetas);
    foreach (filas_en('card_label', 'card_id', $ids) as $cl) {
        if (!isset($etiquetas[(string)$cl['label_id']])) { continue; }
        insertar_fila('card_label', ['id' => nuevo_id(), 'card_id' => $tarjetas[(string)$cl['card_id']], 'label_id' => $etiquetas[(string)$cl['label_id']]]);
    }
    $listasTareas = [];
    foreach (filas_en('task_list', 'card_id', $ids, 'position, id') as $tl) {
        $listasTareas[(string)$tl['id']] = nuevo_id();
        insertar_fila('task_list', ['id' => $listasTareas[(string)$tl['id']], 'card_id' => $tarjetas[(string)$tl['card_id']], 'position' => $tl['position'],
            'name' => $tl['name'], 'show_on_front_of_card' => $tl['show_on_front_of_card'], 'hide_completed_tasks' => $tl['hide_completed_tasks']]);
    }
    $tareas = [];
    foreach (filas_en('task', 'task_list_id', array_keys($listasTareas), 'position, id') as $t) {
        $tareas[(string)$t['id']] = nuevo_id();
        // Sin hacer y sin asignar (los miembros no se copian); una tarjeta vinculada sólo si también se copió.
        $vinculada = $t['linked_card_id'] === null ? null : ($tarjetas[(string)$t['linked_card_id']] ?? null);
        insertar_fila('task', ['id' => $tareas[(string)$t['id']], 'task_list_id' => $listasTareas[(string)$t['task_list_id']], 'linked_card_id' => $vinculada,
            'assignee_user_id' => null, 'position' => $t['position'], 'name' => $t['name'], 'is_completed' => 0]);
    }
    foreach (filas_en('custom_field_group', 'card_id', $ids, 'position, id') as $g) {
        $campos->copiarGrupos([$g], ['card_id' => $tarjetas[(string)$g['card_id']]]);
    }
    foreach (filas_en('custom_field_value', 'card_id', $ids) as $v) {
        [$grupo, $campo] = $campos->destinoValor((string)$v['custom_field_group_id'], (string)$v['custom_field_id']);
        if ($grupo === null) { continue; }   // grupo de otra tarjeta o de otro board: no viaja
        insertar_fila('custom_field_value', ['id' => nuevo_id(), 'card_id' => $tarjetas[(string)$v['card_id']],
            'custom_field_group_id' => $grupo, 'custom_field_id' => $campo, 'content' => $v['content']]);
    }

    foreach (filas_en('x_tarjeta', 'card_id', $ids, 'card_id') as $f) {
        insertar_x('x_tarjeta', ['card_id' => $tarjetas[(string)$f['card_id']], 'fecha_inicio' => $f['fecha_inicio'],
            'color_portada' => $f['color_portada'], 'es_plantilla' => $f['es_plantilla']]);
    }
    foreach (filas_en('x_tarea', 'task_id', array_keys($tareas), 'task_id') as $f) {
        insertar_x('x_tarea', ['task_id' => $tareas[(string)$f['task_id']], 'vence' => $f['vence']]);
    }
    $campos->copiarTipos();
}

/** INSERT de una fila de una tabla x_* (sin created_at). */
function insertar_x(string $tabla, array $campos): void {
    q("INSERT INTO `$tabla` (" . implode(',', array_map(fn($c) => "`$c`", array_keys($campos))) . ') VALUES (' . marcas(count($campos)) . ')',
        array_map('valor_db', array_values($campos)));
}

/**
 * Grupos de campos personalizados copiados (del tablero y de cada tarjeta) y a qué grupo y campo nuevos va cada valor.
 * Un grupo que viene de un grupo base del proyecto sigue apuntando al base en el mismo proyecto; en otro proyecto se
 * "despega" (como copy-custom-fields de Planka): toma el nombre del base y se copian los campos del base al grupo.
 */
final class XMapaCampos {
    /** @var array<string,string> grupo viejo => nuevo */
    private array $grupos = [];
    /** @var array<string,string> campo viejo (o "grupo:campo" de un base despegado) => nuevo */
    private array $campos = [];

    public function __construct(private bool $mismoProyecto) {}

    /** Copia $grupos (filas) bajo $duenio (['board_id' => …] o ['card_id' => …]) con sus campos. */
    public function copiarGrupos(array $grupos, array $duenio): void {
        foreach ($grupos as $g) {
            $id = nuevo_id();
            $this->grupos[(string)$g['id']] = $id;
            $base = $g['base_custom_field_group_id'];
            $nombre = $g['name'];
            if ($base !== null && !$this->mismoProyecto) {
                if ($nombre === null || $nombre === '') { $nombre = qv('SELECT name FROM base_custom_field_group WHERE id = ?', [$base]); }
                $base = null;
            }
            insertar_fila('custom_field_group', $duenio + ['id' => $id, 'base_custom_field_group_id' => $base, 'position' => $g['position'], 'name' => $nombre]);
            foreach (filas_en('custom_field', 'custom_field_group_id', [(string)$g['id']], 'position, id') as $c) {
                $this->campos[(string)$c['id']] = $this->copiarCampo($c, $id);
            }
            if ($base === null && $g['base_custom_field_group_id'] !== null) {
                foreach (filas_en('custom_field', 'base_custom_field_group_id', [(string)$g['base_custom_field_group_id']], 'position, id') as $c) {
                    $this->campos[$g['id'] . ':' . $c['id']] = $this->copiarCampo($c, $id);
                }
            }
        }
    }

    private function copiarCampo(array $c, string $grupoId): string {
        $id = nuevo_id();
        insertar_fila('custom_field', ['id' => $id, 'custom_field_group_id' => $grupoId, 'position' => $c['position'], 'name' => $c['name'],
            'show_on_front_of_card' => $c['show_on_front_of_card']]);
        return $id;
    }

    /** [grupo nuevo, campo nuevo] de un valor, o [null, null] si su grupo no se copió. */
    public function destinoValor(string $grupo, string $campo): array {
        if (!isset($this->grupos[$grupo])) { return [null, null]; }
        // Un campo de un grupo base no despegado sigue siendo el mismo (es del proyecto).
        return [$this->grupos[$grupo], $this->campos["$grupo:$campo"] ?? $this->campos[$campo] ?? $campo];
    }

    /** Copia el tipo y las opciones (x_campo) de cada campo copiado. */
    public function copiarTipos(): void {
        $viejo = [];
        foreach ($this->campos as $clave => $nuevo) { $viejo[$nuevo] = (string)(str_contains((string)$clave, ':') ? explode(':', (string)$clave)[1] : $clave); }
        $tipos = [];
        foreach (filas_en('x_campo', 'custom_field_id', array_values(array_unique($viejo)), 'custom_field_id') as $f) { $tipos[(string)$f['custom_field_id']] = $f; }
        foreach ($viejo as $nuevo => $v) {
            if (isset($tipos[$v])) { insertar_x('x_campo', ['custom_field_id' => $nuevo, 'tipo' => $tipos[$v]['tipo'], 'opciones' => $tipos[$v]['opciones']]); }
        }
    }
}

/**
 * GET /api/x/templates/boards -> {items: board[], included: {projects, xBoards}}: los tableros plantilla que el usuario
 * ve (misma regla que puede_ver_board), por proyecto y posición.
 */
function api_x_plantillas_tableros(array $params): never {
    $u = usuario_api();
    $uid = (string)$u['id'];
    $filas = q('SELECT b.* FROM board b
                JOIN project p ON p.id = b.project_id
                JOIN x_tablero x ON x.board_id = b.id AND x.es_plantilla = 1
                WHERE (? = 1 AND p.owner_project_manager_id IS NULL)
                   OR EXISTS (SELECT 1 FROM project_manager pm WHERE pm.project_id = b.project_id AND pm.user_id = ?)
                   OR EXISTS (SELECT 1 FROM board_membership bm WHERE bm.board_id = b.id AND bm.user_id = ?)
                ORDER BY b.project_id, b.position, b.id', [es_admin($u) ? 1 : 0, $uid, $uid])->fetchAll();
    $ids = array_map(fn($f) => (string)$f['id'], $filas);
    $extras = [];
    foreach (filas_en('x_tablero', 'board_id', $ids, 'board_id') as $x) { $extras[(string)$x['board_id']] = $x; }
    json(200, [
        'items' => presentar_filas('board', $filas),
        'included' => [
            'projects' => presentar_filas('project', filas_en('project', 'id', unicos(array_map(fn($f) => (string)$f['project_id'], $filas)))),
            'xBoards' => array_map(fn($id) => x_presentar_tablero($id, $extras[$id] ?? null), $ids),
        ],
    ]);
}
