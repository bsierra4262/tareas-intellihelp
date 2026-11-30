<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../permisos.php';
require_once __DIR__ . '/../validar.php';

// ============================================================
//  Registro de cambios para el refresco cada 4 s (rutas propias, no son de Planka: reemplazan su socket).
//   GET /api/boards/:id/changes?since=<cursor>  lo del board más lo dirigido a mí (notificaciones).
//   GET /api/changes?since=<cursor>             lo que no es de un board: lo dirigido a mí y lo de mis proyectos.
//  El cursor es cambio.id como texto. Respuesta: {items: [{id, event, data}], cursor, resync}.
//  resync=true (con items vacío) le dice al cliente que vuelva a pedir todo: se purgó lo que le faltaba
//  o tiene más de CAMBIOS_MAXIMO pendientes. Las filas del último segundo no salen todavía, para no
//  saltear un id más bajo que aún no hizo commit.
// ============================================================

const CAMBIOS_MAXIMO = 500;
const CAMBIOS_DIAS = 7;

/** Filtro de solo lo que ya tiene al menos un segundo (ver arriba). */
const CAMBIOS_ASENTADOS = 'creado <= UTC_TIMESTAMP(3) - INTERVAL 1 SECOND';

function api_cambios_board(array $params): never {
    $u = usuario_api();
    $id = exigir_id('id', (string)($params['id'] ?? ''));
    $since = leer_since();
    if (!puede_ver_board($u, $id)) {
        error_api(404, 'E_NOT_FOUND', 'Board not found');
    }
    responder_cambios($since, '(board_id = ? OR user_id = ?)', [$id, $u['id']]);
}

function api_cambios(array $params): never {
    $u = usuario_api();
    $since = leer_since();
    // Proyectos que veo, como GET /api/projects: los que manejo, los de mis boards y, si soy admin, los compartidos.
    $proyectos = 'SELECT project_id FROM project_manager WHERE user_id = ? UNION SELECT project_id FROM board_membership WHERE user_id = ?';
    if (es_admin($u)) { $proyectos .= ' UNION SELECT id FROM project WHERE owner_project_manager_id IS NULL'; }
    responder_cambios($since, "(user_id = ? OR project_id IN ($proyectos))", [$u['id'], $u['id'], $u['id']]);
}

/** El parámetro since del query string: null si no vino, entero si es ^\d+$; si no, el 400 de Sails. */
function leer_since(): ?int {
    if (!array_key_exists('since', $_GET)) { return null; }
    $v = $_GET['since'];
    if (!is_string($v) || preg_match('/^\d+$/', $v) !== 1) {
        parametros_invalidos(['Invalid "since": Value did not match the configured regex.']);
    }
    return (int)$v;   // un número enorme queda en PHP_INT_MAX: simplemente no hay nada después
}

/** Cursor actual: el id más alto ya asentado ("0" si no hay filas). */
function cursor_actual(): string {
    return (string)(qv('SELECT COALESCE(MAX(id), 0) FROM cambio WHERE ' . CAMBIOS_ASENTADOS) ?? 0);
}

/** Arma la respuesta con las filas de `cambio` que cumplen $filtro (SQL con sus $valores) posteriores a $since. */
function responder_cambios(?int $since, string $filtro, array $valores): never {
    if ($since === null) {
        json(200, ['items' => [], 'cursor' => cursor_actual(), 'resync' => false]);
    }
    // Se purgó algo que el cliente no vio: el más viejo que queda no es el siguiente a su cursor.
    $masViejo = qv('SELECT MIN(id) FROM cambio');
    if ($masViejo !== null && $since < (int)$masViejo - 1) {
        json(200, ['items' => [], 'cursor' => cursor_actual(), 'resync' => true]);
    }
    $filas = q("SELECT id, evento, datos FROM cambio WHERE $filtro AND id > ? AND " . CAMBIOS_ASENTADOS
        . ' ORDER BY id LIMIT ' . (CAMBIOS_MAXIMO + 1), [...$valores, $since])->fetchAll();
    if (count($filas) > CAMBIOS_MAXIMO) {
        json(200, ['items' => [], 'cursor' => cursor_actual(), 'resync' => true]);
    }
    $items = array_map(fn($f) => [
        'id' => (string)$f['id'],
        'event' => $f['evento'],
        // Como objetos: así un {} guardado vuelve a salir {} y no [].
        'data' => json_decode((string)$f['datos'], false, 512, JSON_THROW_ON_ERROR),
    ], $filas);
    $cursor = $filas === [] ? (string)$since : (string)end($filas)['id'];
    json(200, ['items' => $items, 'cursor' => $cursor, 'resync' => false]);
}

/** Borra las filas de más de CAMBIOS_DIAS días (lo llama el cron). Devuelve cuántas borró. */
function purgar_cambios(): int {
    return q('DELETE FROM cambio WHERE creado < UTC_TIMESTAMP(3) - INTERVAL ' . CAMBIOS_DIAS . ' DAY')->rowCount();
}
