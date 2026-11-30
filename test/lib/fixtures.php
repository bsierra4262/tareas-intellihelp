<?php
declare(strict_types=1);

// ============================================================
//  Datos de prueba mínimos para los tests de permisos y lectura.
//  Todo con ids explícitos (más fácil de leer en las aserciones). Cada
//  función inserta una fila con los NOT NULL ya resueltos.
// ============================================================

/** Usuario. $extra pisa columnas (p. ej. ['is_sso_user' => 1]). Su API key es "clave<id>". */
function fx_usuario(int $id, string $rol = 'boardUser', array $extra = []): void {
    $f = array_merge([
        'id' => $id, 'email' => "u$id@x.com", 'role' => $rol, 'name' => "Usuario $id", 'username' => "u$id",
        'subscribe_to_own_cards' => 0, 'subscribe_to_card_when_commenting' => 0,
        'turn_off_recent_card_highlighting' => 0, 'enable_favorites_by_default' => 0,
        'default_editor_mode' => 'wysiwyg', 'default_home_view' => 'groupedProjects',
        'default_projects_order' => 'byDefault', 'is_sso_user' => 0, 'is_deactivated' => 0,
        'created_at' => '2026-01-01 10:00:00.000', 'api_key_hash' => hash('sha256', "clave$id"),
        'api_key_prefix' => 'pref', 'phone' => '123', 'organization' => 'Org', 'language' => 'es-ES',
        'avatar' => json_encode(['uploadedFileId' => 'av1', 'extension' => 'png']),
    ], $extra);
    fx_insertar('user_account', $f);
}

function fx_proyecto(int $id, string $nombre = 'Proyecto', ?int $dueno = null): void {
    fx_insertar('project', ['id' => $id, 'name' => $nombre, 'owner_project_manager_id' => $dueno,
        'is_hidden' => 0, 'created_at' => '2026-01-01 10:00:00.000']);
}

function fx_manager(int $id, int $proyecto, int $usuario): void {
    fx_insertar('project_manager', ['id' => $id, 'project_id' => $proyecto, 'user_id' => $usuario,
        'created_at' => '2026-01-01 10:00:00.000']);
}

function fx_board(int $id, int $proyecto, string $nombre = 'Board', float $pos = 65536): void {
    fx_insertar('board', ['id' => $id, 'project_id' => $proyecto, 'position' => $pos, 'name' => $nombre,
        'default_view' => 'kanban', 'default_card_type' => 'project', 'limit_card_types_to_default_one' => 0,
        'always_display_card_creator' => 0, 'expand_task_lists_by_default' => 0, 'display_card_ages' => 0,
        'created_at' => '2026-01-01 10:00:00.000']);
}

function fx_membresia(int $id, int $board, int $proyecto, int $usuario, string $rol = 'editor'): void {
    fx_insertar('board_membership', ['id' => $id, 'project_id' => $proyecto, 'board_id' => $board,
        'user_id' => $usuario, 'role' => $rol, 'created_at' => '2026-01-01 10:00:00.000']);
}

function fx_lista(int $id, int $board, string $tipo, ?float $pos = 65536, ?string $nombre = 'Lista'): void {
    fx_insertar('list', ['id' => $id, 'board_id' => $board, 'type' => $tipo, 'position' => $pos,
        'name' => $nombre, 'created_at' => '2026-01-01 10:00:00.000']);
}

function fx_card(int $id, int $board, int $lista, string $nombre = 'Tarjeta', float $pos = 65536, ?int $creador = null): void {
    fx_insertar('card', ['id' => $id, 'board_id' => $board, 'list_id' => $lista, 'creator_user_id' => $creador,
        'type' => 'project', 'position' => $pos, 'name' => $nombre, 'comments_total' => 0, 'is_closed' => 0,
        'created_at' => '2026-01-01 10:00:00.000', 'list_changed_at' => '2026-01-01 10:00:00.000']);
}

/** INSERT genérico desde un array columna => valor. */
function fx_insertar(string $tabla, array $f): void {
    // updated_at con valor salvo que se pida otro: el comparador de contrato no acepta null donde Planka devolvió fecha.
    if (isset($f['created_at']) && !array_key_exists('updated_at', $f)) { $f['updated_at'] = $f['created_at']; }
    $cols = implode(',', array_map(fn($c) => "`$c`", array_keys($f)));
    $marcas = implode(',', array_fill(0, count($f), '?'));
    q("INSERT INTO `$tabla` ($cols) VALUES ($marcas)", array_values($f));
}

/**
 * Llama a la API simulada: devuelve la RespuestaApi (status + cuerpo) o la RespuestaArchivo si se sirve un archivo. $usuario = id (su clave es "clave<id>").
 * $cuerpo = el JSON del request (lo que leería cuerpo_request()); null = sin cuerpo.
 */
function fx_llamar(string $metodo, string $path, ?int $usuario, ?array $cuerpo = null, ?array $archivos = null): RespuestaApi|RespuestaArchivo {
    $_SERVER = ['REMOTE_ADDR' => '8.8.8.8', 'REQUEST_URI' => $path, 'REQUEST_METHOD' => $metodo];
    // El query string (?since=...) llega en $_GET, como en el servidor.
    $_GET = [];
    $consulta = explode('?', $path, 2)[1] ?? '';
    if ($consulta !== '') { parse_str(explode('#', $consulta, 2)[0], $_GET); }
    $GLOBALS['_cuerpo_request'] = $cuerpo;
    // $archivos = ['file' => ['tmp_name' =>, 'name' =>, 'size' =>, 'error' =>]] (la forma de $_FILES).
    $GLOBALS['_archivos_request'] = $archivos;
    if ($usuario !== null) { $_SERVER['HTTP_X_API_KEY'] = "clave$usuario"; }
    rutas_limpiar();
    require __DIR__ . '/../../app/web/app/rutas.php';
    try {
        despachar($metodo, $path);
    } catch (RespuestaApi | RespuestaArchivo $r) {
        return $r;
    }
    throw new RuntimeException("El handler de $metodo $path no respondió");
}
