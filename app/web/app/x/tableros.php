<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/extras.php';
require_once __DIR__ . '/tarjetas.php';
require_once __DIR__ . '/tareas.php';
require_once __DIR__ . '/listas.php';
require_once __DIR__ . '/campos.php';
require_once __DIR__ . '/../api/proyectos.php';   // FONDOS_GRADIENTE
require_once __DIR__ . '/../api/fondos.php';       // guardar_imagen_fondo
require_once __DIR__ . '/correo_tablero.php';       // correo_direccion, correo_activo, correo_token_nuevo

// ============================================================
//  xBoard: fondo propio del tablero (en Planka el fondo es del proyecto), votos, plantilla y dirección
//  del correo a tablero. GET /api/x/boards/:id junta todas las extensiones de un tablero.
// ============================================================

/** Fondos de color con nombre (los mismos que FONDOS_COLOR de assets/js/nucleo/colores.js). */
const X_FONDOS_COLOR = ['violeta', 'ciruela', 'carbon', 'grafito', 'lima', 'lavanda', 'oceano', 'cielo', 'bosque', 'ladrillo'];
/** Tipo de fondo de la API => valor de x_tablero.fondo_tipo. */
const X_TIPOS_FONDO = ['color' => 'color', 'gradient' => 'degradado', 'image' => 'imagen'];
/** Votos de la API => valor de x_tablero.votos. */
const X_VOTOS = ['disabled' => 'desactivados', 'members' => 'miembros'];

/**
 * Dirección del correo a tablero (Task 26): <casilla imap>+t<token>@<dominio>. null sin token o con el correo a tablero
 * apagado en el servidor (config imap.activo != true).
 */
function x_direccion_correo(?string $token): ?string {
    return correo_direccion($token);
}

/**
 * xBoard {id, boardId, background, voting, isTemplate, emailAddress, emailEnabled, emailAvailable, emailListId}
 * (sin fila: los valores por defecto). emailAvailable = el correo a tablero está prendido en el servidor.
 */
function x_presentar_tablero(string $boardId, ?array $fila): array {
    $fondo = null;
    // Una imagen borrada deja fondo_imagen_id en null (FK SET NULL): sin imagen no hay fondo.
    if (($fila['fondo_tipo'] ?? null) !== null && !($fila['fondo_tipo'] === 'imagen' && $fila['fondo_imagen_id'] === null)) {
        $fondo = [
            'type' => array_search($fila['fondo_tipo'], X_TIPOS_FONDO, true),
            'value' => $fila['fondo_valor'],
            'imageId' => $fila['fondo_imagen_id'] === null ? null : (string)$fila['fondo_imagen_id'],
        ];
    }
    return [
        'id' => $boardId, 'boardId' => $boardId,
        'background' => $fondo,
        'voting' => array_search($fila['votos'] ?? 'desactivados', X_VOTOS, true),
        'isTemplate' => (bool)($fila['es_plantilla'] ?? false),
        'emailAddress' => x_direccion_correo($fila['correo_token'] ?? null),
        'emailEnabled' => ($fila['correo_token'] ?? null) !== null,
        'emailAvailable' => correo_activo(),
        'emailListId' => ($fila['correo_lista_id'] ?? null) === null ? null : (string)$fila['correo_lista_id'],
    ];
}

/** GET /api/x/boards/:id — {item: {boardId}, included: {xBoards, xLists, xCards, xTasks, xCustomFields, ...extras}} */
function api_x_tablero_ver(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_ver($u, $id);

    $listIds = array_map('strval', q('SELECT id FROM list WHERE board_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN));
    // Todas las tarjetas del board (también archive/trash: la interfaz las carga aparte y les hace falta su xCard).
    $cardIds = array_map('strval', q('SELECT id FROM card WHERE board_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN));
    $taskIds = $cardIds === [] ? [] : array_map('strval', q('SELECT t.id FROM task t JOIN task_list tl ON tl.id = t.task_list_id
        WHERE tl.card_id IN (' . marcas(count($cardIds)) . ')', $cardIds)->fetchAll(PDO::FETCH_COLUMN));
    $grupos = array_map('strval', q('SELECT g.id FROM custom_field_group g LEFT JOIN card c ON c.id = g.card_id
        WHERE g.board_id = ? OR c.board_id = ?', [$id, $id])->fetchAll(PDO::FETCH_COLUMN));
    $campoIds = ids_en('custom_field', 'custom_field_group_id', $grupos);

    json(200, [
        'item' => ['boardId' => $id],
        'included' => [
            'xBoards' => [x_presentar_tablero($id, q1('SELECT * FROM x_tablero WHERE board_id = ?', [$id]))],
            'xLists' => x_listas_de($listIds),
            'xCards' => x_tarjetas_de($cardIds),
            'xTasks' => x_tareas_de($taskIds),
            'xCustomFields' => x_campos_de($campoIds),
            ...x_extras_tablero($id, $u),
        ],
    ]);
}

/** ¿Fondo válido? null o {type, value?, imageId?} según el tipo (la imagen se valida contra el proyecto aparte). */
function x_fondo_valido(mixed $v): bool {
    if (!is_array($v) || array_is_list($v) || !isset($v['type']) || !is_string($v['type']) || !isset(X_TIPOS_FONDO[$v['type']])) { return false; }
    return match ($v['type']) {
        'color' => in_array($v['value'] ?? null, X_FONDOS_COLOR, true),
        'gradient' => in_array($v['value'] ?? null, FONDOS_GRADIENTE, true),
        'image' => is_string($v['imageId'] ?? null) || is_int($v['imageId'] ?? null) ? id_valido((string)$v['imageId']) : false,
    };
}

/**
 * PATCH /api/x/boards/:id {background?: {type, value?, imageId?}|null, voting?, isTemplate?, emailEnabled?, emailListId?}
 * Editor del board; voting e isTemplate además manager del proyecto (403 si no).
 * emailEnabled true genera la dirección (si ya la tenía, la deja; 422 si el correo a tablero está apagado en el
 * servidor), false la borra. emailListId: una lista activa de este tablero (404 si no) o null = la primera activa.
 */
function api_x_tablero_actualizar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_editar($u, $id);
    $in = leer_entrada([], [
        'background' => ['tipo' => 'json', 'nulo' => true, 'custom' => 'x_fondo_valido'],
        'voting' => ['en' => array_keys(X_VOTOS)],
        'isTemplate' => ['tipo' => 'boolean'],
        'emailEnabled' => ['tipo' => 'boolean'],
        'emailListId' => ['tipo' => 'id', 'nulo' => true],
    ]);
    $proyectoId = (string)qv('SELECT project_id FROM board WHERE id = ?', [$id]);
    if ((array_key_exists('voting', $in) || array_key_exists('isTemplate', $in)) && !es_manager((string)$u['id'], $proyectoId)) {
        error_api(403, 'E_FORBIDDEN', 'Not enough rights');
    }
    if (($in['emailEnabled'] ?? false) === true && !correo_activo()) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Email to board is not available');
    }
    if (($in['emailListId'] ?? null) !== null
        && q1("SELECT id FROM list WHERE id = ? AND board_id = ? AND type = 'active'", [$in['emailListId'], $id]) === null) {
        error_api(404, 'E_NOT_FOUND', 'List not found');
    }

    $sets = [];
    $valores = [];
    if (array_key_exists('background', $in)) {
        $f = $in['background'];
        $imagen = null;
        if ($f !== null && $f['type'] === 'image') {
            $imagen = (string)$f['imageId'];
            if (q1('SELECT id FROM background_image WHERE id = ? AND project_id = ?', [$imagen, $proyectoId]) === null) {
                error_api(404, 'E_NOT_FOUND', 'Background image not found');
            }
        }
        array_push($sets, 'fondo_tipo = ?', 'fondo_valor = ?', 'fondo_imagen_id = ?');
        array_push($valores, $f === null ? null : X_TIPOS_FONDO[$f['type']], $f === null || $f['type'] === 'image' ? null : $f['value'], $imagen);
    }
    if (array_key_exists('voting', $in)) { $sets[] = 'votos = ?'; $valores[] = X_VOTOS[$in['voting']]; }
    if (array_key_exists('isTemplate', $in)) { $sets[] = 'es_plantilla = ?'; $valores[] = (int)$in['isTemplate']; }
    if (array_key_exists('emailEnabled', $in)) {
        // Activar no cambia una dirección que ya existe (para eso está regenerar).
        $sets[] = $in['emailEnabled'] ? 'correo_token = COALESCE(correo_token, ?)' : 'correo_token = ?';
        $valores[] = $in['emailEnabled'] ? correo_token_nuevo() : null;
    }
    if (array_key_exists('emailListId', $in)) { $sets[] = 'correo_lista_id = ?'; $valores[] = $in['emailListId']; }
    if ($sets !== []) {
        q('INSERT IGNORE INTO x_tablero (board_id) VALUES (?)', [$id]);
        q('UPDATE x_tablero SET ' . implode(', ', $sets) . ' WHERE board_id = ?', [...$valores, $id]);
    }
    $item = x_presentar_tablero($id, q1('SELECT * FROM x_tablero WHERE board_id = ?', [$id]));
    if ($sets !== []) { x_registrar_cambio($id, 'board', $id, $item); }
    json(200, ['item' => $item]);
}

/**
 * POST /api/x/boards/:id/email/regenerate — dirección nueva del correo a tablero (la vieja deja de andar). Editor del
 * board; 422 si el correo a tablero está apagado en el servidor o en el tablero.
 */
function api_x_tablero_correo_regenerar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    x_exigir_editar($u, $id);
    if (!correo_activo()) { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Email to board is not available'); }
    if (q('UPDATE x_tablero SET correo_token = ? WHERE board_id = ? AND correo_token IS NOT NULL', [correo_token_nuevo(), $id])->rowCount() !== 1) {
        error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Email to board is disabled');
    }
    $item = x_presentar_tablero($id, q1('SELECT * FROM x_tablero WHERE board_id = ?', [$id]));
    x_registrar_cambio($id, 'board', $id, $item);
    json(200, ['item' => $item]);
}

/**
 * GET /api/x/boards — {items: [{id, background}]}: el fondo propio de cada tablero que el usuario ve (misma regla que
 * puede_ver_board: admin en proyecto compartido, manager del proyecto o miembro del board), en una sola consulta.
 * Para las muestras del lateral y los mosaicos de Inicio, sin el peso de GET /api/x/boards/:id.
 */
function api_x_tableros_index(array $params): never {
    $u = usuario_api();
    $uid = (string)$u['id'];
    $filas = q('SELECT b.id AS board_id, x.fondo_tipo, x.fondo_valor, x.fondo_imagen_id
                FROM board b
                JOIN project p ON p.id = b.project_id
                LEFT JOIN x_tablero x ON x.board_id = b.id
                WHERE (? = 1 AND p.owner_project_manager_id IS NULL)
                   OR EXISTS (SELECT 1 FROM project_manager pm WHERE pm.project_id = b.project_id AND pm.user_id = ?)
                   OR EXISTS (SELECT 1 FROM board_membership bm WHERE bm.board_id = b.id AND bm.user_id = ?)
                ORDER BY b.id', [es_admin($u) ? 1 : 0, $uid, $uid])->fetchAll();
    json(200, ['items' => array_map(function ($f) {
        $id = (string)$f['board_id'];
        return ['id' => $id, 'background' => x_presentar_tablero($id, $f['fondo_tipo'] === null ? null : $f)['background']];
    }, $filas)]);
}

/**
 * POST /api/x/projects/:projectId/background-images (multipart `file`; sólo un manager del proyecto, si no 404 como
 * Planka). Guarda la imagen igual que la ruta de Planka pero NO la pone de fondo del proyecto: es para el fondo de
 * un tablero. Sólo emite backgroundImageCreate.
 */
function api_x_fondo_crear(array $params): never {
    $u = usuario_api();
    [, $item] = guardar_imagen_fondo($u, $params);
    json(200, ['item' => $item]);
}
