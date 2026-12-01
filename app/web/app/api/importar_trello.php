<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/escritura.php';
require_once __DIR__ . '/adjuntos.php';    // es_url_http
require_once __DIR__ . '/etiquetas.php';   // COLORES_ETIQUETA
require_once __DIR__ . '/../validar.php';
require_once __DIR__ . '/../archivos.php';

// ============================================================
//  Importar un tablero de Trello (Plan 3, Task 28, ruling P22): POST /api/projects/:projectId/boards con
//  importType=trello e importFile = el .json que exporta Trello. Lo llama api_tablero_crear: trello_leer() antes
//  de la transacción (valida y corta con 422) y trello_importar() dentro de la misma transacción que crea el tablero.
//  Se importan listas (las cerradas quedan archivadas), etiquetas, tarjetas (las cerradas van al archivo) con
//  descripción, vencimiento, inicio, etiquetas y miembros, checklists con sus ítems, comentarios y enlaces.
//  Seguridad:
//  - Tope de bytes, de profundidad del JSON y de entidades (todo o nada: más del tope = 422 sin crear nada).
//  - Nada se baja de internet: los adjuntos de Trello sólo se guardan como enlaces http(s); el resto se descarta.
//  - Textos sin caracteres de control (ni de dirección bidi) y cortados a los largos de la API.
//  - Nunca se crean usuarios ni membresías: un miembro de Trello sólo se asocia a un usuario activo que ya existe
//    (por email o username) Y ya es miembro del tablero nuevo (hoy: sólo quien importa); si no, se omite. Los comentarios quedan a nombre de
//    quien importa, con el autor original anotado al pie.
// ============================================================

const TRELLO_MAX_BYTES = 10485760;          // 10 MB
const TRELLO_MAX_PROFUNDIDAD = 64;
const TRELLO_MAX_LISTAS = 1000;
const TRELLO_MAX_ETIQUETAS = 500;
const TRELLO_MAX_TARJETAS = 10000;
const TRELLO_MAX_CHECKLISTS = 10000;
const TRELLO_MAX_ITEMS = 50000;
const TRELLO_MAX_COMENTARIOS = 20000;
const TRELLO_MAX_ADJUNTOS = 20000;
const TRELLO_MAX_MIEMBROS = 1000;
const TRELLO_MAX_REFERENCIAS_TARJETA = 200;   // idLabels + idMembers de una tarjeta
const TRELLO_MAX_ENTIDADES = 60000;            // todo lo anterior + las referencias (etiquetas y miembros de tarjetas)
/** Bytes de memoria que pide json_decode por byte de JSON (estimación holgada, para no pasar memory_limit). */
const TRELLO_FACTOR_MEMORIA = 20;

/** Color de etiqueta de Trello (sin _dark/_light) => color de la paleta de Planka. Desconocido o sin color: muddy-grey. */
const TRELLO_COLORES = ['green' => 'fresh-salad', 'yellow' => 'egg-yellow', 'orange' => 'pumpkin-orange', 'red' => 'berry-red',
    'purple' => 'lilac-eyes', 'blue' => 'lagoon-blue', 'sky' => 'morning-sky', 'lime' => 'sunny-grass', 'pink' => 'pink-tulip',
    'black' => 'dark-granite'];

function trello_invalido(): never { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Invalid import file'); }
function trello_excede(): never { error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Import file exceeds limits'); }

/**
 * El archivo subido en importFile. Sin archivo: 422 "Invalid import file" (lo que esta API contestaba antes de tener la
 * importación; ITHOS y la interfaz ya lo conocen). El límite de subida sigue con su propio mensaje.
 */
function trello_subida(): array {
    try {
        return recibir_subida('importFile');
    } catch (RespuestaApi $r) {
        if (($r->cuerpo['message'] ?? null) === 'No file was uploaded') { trello_invalido(); }
        throw $r;
    }
}

/** Lista de objetos de $t[$clave] (falta = []); si no es una lista, el archivo es inválido. Descarta lo que no sea objeto con id. */
function trello_objetos(array $t, string $clave): array {
    $v = $t[$clave] ?? [];
    if (!is_array($v) || !array_is_list($v)) { trello_invalido(); }
    return array_values(array_filter($v, fn($x) => is_array($x) && !array_is_list($x) && (is_string($x['id'] ?? null) || is_int($x['id'] ?? null))));
}

/**
 * Lee y valida el archivo subido. Devuelve {lists, labels, cards, checklists, comments, members} ya filtrados
 * (sólo objetos con id); 422 "Invalid import file" si no es un tablero de Trello, "Import file exceeds limits" si
 * pasa algún tope. No toca la base.
 */
function trello_leer(array $subida): array {
    if ($subida['tamano'] > TRELLO_MAX_BYTES) { trello_excede(); }
    $texto = file_get_contents($subida['tmp'], false, null, 0, TRELLO_MAX_BYTES + 1);
    if ($texto === false) { trello_invalido(); }
    if (strlen($texto) > TRELLO_MAX_BYTES) { trello_excede(); }
    // Antes de decodificar: si el árbol de PHP no entra en memory_limit, mejor un 422 que un fatal.
    $limite = ini_a_bytes((string)ini_get('memory_limit'));
    if ($limite > 0 && memory_get_usage() + strlen($texto) * TRELLO_FACTOR_MEMORIA > $limite) { trello_excede(); }
    try {
        $t = json_decode($texto, true, TRELLO_MAX_PROFUNDIDAD, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } catch (JsonException) {
        trello_invalido();
    }
    unset($texto);
    if (!is_array($t) || array_is_list($t) || !is_array($t['lists'] ?? null) || !is_array($t['cards'] ?? null)) { trello_invalido(); }

    $d = [
        'lists' => trello_objetos($t, 'lists'),
        'labels' => trello_objetos($t, 'labels'),
        'cards' => trello_objetos($t, 'cards'),
        'checklists' => trello_objetos($t, 'checklists'),
        'members' => trello_objetos($t, 'members'),
        'comments' => array_values(array_filter(trello_objetos($t, 'actions'), fn($a) => ($a['type'] ?? null) === 'commentCard')),
    ];
    $items = 0;
    foreach ($d['checklists'] as $k) { $items += is_array($k['checkItems'] ?? null) ? count($k['checkItems']) : 0; }
    $adjuntos = 0;
    $referencias = 0;
    foreach ($d['cards'] as $c) {
        $adjuntos += is_array($c['attachments'] ?? null) ? count($c['attachments']) : 0;
        $deTarjeta = (is_array($c['idLabels'] ?? null) ? count($c['idLabels']) : 0) + (is_array($c['idMembers'] ?? null) ? count($c['idMembers']) : 0);
        if ($deTarjeta > TRELLO_MAX_REFERENCIAS_TARJETA) { trello_excede(); }
        $referencias += $deTarjeta;
    }
    $topes = [[count($d['lists']), TRELLO_MAX_LISTAS], [count($d['labels']), TRELLO_MAX_ETIQUETAS], [count($d['cards']), TRELLO_MAX_TARJETAS],
        [count($d['checklists']), TRELLO_MAX_CHECKLISTS], [$items, TRELLO_MAX_ITEMS], [count($d['comments']), TRELLO_MAX_COMENTARIOS],
        [$adjuntos, TRELLO_MAX_ADJUNTOS], [count($d['members']), TRELLO_MAX_MIEMBROS]];
    $total = $referencias;
    foreach ($topes as [$n, $max]) {
        if ($n > $max) { trello_excede(); }
        $total += $n;
    }
    if ($total > TRELLO_MAX_ENTIDADES) { trello_excede(); }
    return $d;
}

/** Texto saneado: string o '', sin controles (salvo \n y \t si $multilinea) ni marcas bidi, recortado y de hasta $max caracteres. */
function trello_texto(mixed $v, int $max, bool $multilinea = false): string {
    if (!is_string($v)) { return ''; }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace($multilinea ? '/[\x00-\x08\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $v) ?? '';
    $v = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

/** Fecha ISO de Trello -> formato de la base, o null si no es una fecha válida. */
function trello_fecha(mixed $v): ?string {
    return es_fecha_iso($v) ? fecha_a_db($v) : null;
}

/** Ordena por `pos` numérico de Trello (estable: a igual pos, el orden del archivo). */
function trello_ordenar(array $objetos): array {
    $i = 0;
    $conIndice = array_map(function ($o) use (&$i) { return [is_numeric($o['pos'] ?? null) ? (float)$o['pos'] : 0.0, $i++, $o]; }, $objetos);
    usort($conIndice, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_column($conIndice, 2);
}

/** INSERT con created_at dado (o la hora de la base si es null). */
function trello_insertar(string $tabla, array $campos, ?string $creado = null): void {
    $cols = array_map(fn($c) => "`$c`", array_keys($campos));
    $params = array_map('valor_db', array_values($campos));
    q("INSERT INTO `$tabla` (" . implode(',', $cols) . ',`created_at`) VALUES (' . marcas(count($campos)) . ', COALESCE(?, UTC_TIMESTAMP(3)))',
        [...$params, $creado]);
}

/**
 * Crea en el tablero recién hecho $boardId (con su lista archive $archivoId) el contenido de $t (de trello_leer).
 * Corre dentro de la transacción de api_tablero_crear: si algo falla, no queda nada.
 */
function trello_importar(array $t, string $boardId, string $archivoId, array $u): void {
    $uid = (string)$u['id'];
    $ahora = (string)qv('SELECT UTC_TIMESTAMP(3)');

    // Miembros de Trello -> sólo quien importa (el único miembro del tablero nuevo; no se crean membresías), si su
    // email o username coincide. Sin consultas por miembro.
    $propios = array_map('mb_strtolower', array_filter([(string)($u['email'] ?? ''), (string)($u['username'] ?? '')], fn($x) => $x !== ''));
    $miembros = [];
    $autores = [];
    foreach ($t['members'] as $m) {
        $mid = (string)$m['id'];
        $autores[$mid] = $m;
        foreach (['email', 'username'] as $campo) {
            if (is_string($m[$campo] ?? null) && in_array(mb_strtolower($m[$campo]), $propios, true)) { $miembros[$mid] = $uid; }
        }
    }

    $etiquetas = [];
    foreach ($t['labels'] as $i => $l) {
        $id = nuevo_id();
        $etiquetas[(string)$l['id']] = $id;
        $color = is_string($l['color'] ?? null) ? preg_replace('/_(dark|light)$/', '', $l['color']) : null;
        $nombre = trello_texto($l['name'] ?? null, 128);
        insertar_fila('label', ['id' => $id, 'board_id' => $boardId, 'position' => 65536 * ($i + 1), 'name' => $nombre === '' ? null : $nombre,
            'color' => TRELLO_COLORES[$color] ?? 'muddy-grey']);
    }

    $listas = [];
    foreach (trello_ordenar($t['lists']) as $i => $l) {
        $id = nuevo_id();
        $listas[(string)$l['id']] = $id;
        $nombre = trello_texto($l['name'] ?? null, 128);
        insertar_fila('list', ['id' => $id, 'board_id' => $boardId, 'type' => 'active', 'position' => 65536 * ($i + 1),
            'name' => $nombre === '' ? 'Lista' : $nombre]);
        if (($l['closed'] ?? false) === true) {
            q('INSERT INTO x_lista (list_id, archivada_at, archivada_por) VALUES (?, ?, ?)', [$id, $ahora, $uid]);
        }
    }

    // Comentarios por tarjeta de Trello (para el contador).
    $comentarios = [];
    foreach ($t['comments'] as $a) {
        $cid = $a['data']['card']['id'] ?? null;
        if (is_string($cid) || is_int($cid)) { $comentarios[(string)$cid][] = $a; }
    }

    $tarjetas = [];
    $posicion = [];
    foreach (trello_ordenar($t['cards']) as $c) {
        $lista = $listas[(string)($c['idList'] ?? '')] ?? null;
        if ($lista === null) { continue; }   // tarjeta de una lista que no vino: se omite
        $id = nuevo_id();
        $tarjetas[(string)$c['id']] = $id;
        $cerrada = ($c['closed'] ?? false) === true;
        $vence = trello_fecha($c['due'] ?? null);
        $nombre = trello_texto($c['name'] ?? null, 1024);
        $desc = trello_texto($c['desc'] ?? null, 1048576, true);
        if (!$cerrada) { $posicion[$lista] = ($posicion[$lista] ?? 0) + 65536; }
        $susComentarios = array_filter($comentarios[(string)$c['id']] ?? [], fn($a) => trello_texto($a['data']['text'] ?? null, 1, true) !== '');
        insertar_fila('card', ['id' => $id, 'board_id' => $boardId, 'list_id' => $cerrada ? $archivoId : $lista,
            'prev_list_id' => $cerrada ? $lista : null, 'creator_user_id' => $uid, 'type' => 'project',
            'position' => $cerrada ? null : $posicion[$lista], 'name' => $nombre === '' ? 'Sin título' : $nombre,
            'description' => $desc === '' ? null : $desc, 'due_date' => $vence,
            'is_due_completed' => $vence === null ? null : (int)(($c['dueComplete'] ?? false) === true),
            'comments_total' => count($susComentarios), 'is_closed' => 0, 'list_changed_at' => $ahora]);
        $inicio = trello_fecha($c['start'] ?? null);
        if ($inicio !== null) { q('INSERT INTO x_tarjeta (card_id, fecha_inicio) VALUES (?, ?)', [$id, $inicio]); }

        foreach (array_unique(array_map('strval', array_filter(is_array($c['idLabels'] ?? null) ? $c['idLabels'] : [], 'is_scalar'))) as $l) {
            if (isset($etiquetas[$l])) { insertar_fila('card_label', ['id' => nuevo_id(), 'card_id' => $id, 'label_id' => $etiquetas[$l]]); }
        }
        $usuarios = array_unique(array_filter(array_map(fn($m) => is_scalar($m) ? ($miembros[(string)$m] ?? null) : null,
            is_array($c['idMembers'] ?? null) ? $c['idMembers'] : [])));
        foreach ($usuarios as $m) { insertar_fila('card_membership', ['id' => nuevo_id(), 'card_id' => $id, 'user_id' => $m]); }

        foreach (is_array($c['attachments'] ?? null) && array_is_list($c['attachments']) ? $c['attachments'] : [] as $a) {
            $url = is_array($a) ? ($a['url'] ?? null) : null;
            if (!is_string($url) || strlen($url) > 2048 || !es_url_http($url)) { continue; }   // nunca se baja nada
            $host = strtolower((string)parse_url($url, PHP_URL_HOST));
            $nombreAdj = trello_texto($a['name'] ?? null, 128);
            insertar_fila('attachment', ['id' => nuevo_id(), 'card_id' => $id, 'creator_user_id' => $uid, 'type' => 'link',
                'data' => ['url' => $url, 'hostname' => $host], 'name' => $nombreAdj === '' ? $host : $nombreAdj]);
        }

        $ordenados = $susComentarios;
        usort($ordenados, fn($a, $b) => [trello_fecha($a['date'] ?? null) ?? '', (string)$a['id']] <=> [trello_fecha($b['date'] ?? null) ?? '', (string)$b['id']]);
        foreach ($ordenados as $a) {
            $autor = is_array($a['memberCreator'] ?? null) ? $a['memberCreator'] : ($autores[(string)($a['idMemberCreator'] ?? '')] ?? []);
            $quien = trello_texto($autor['fullName'] ?? null, 128);
            $usuario = trello_texto($autor['username'] ?? null, 128);
            $fecha = trello_fecha($a['date'] ?? null);
            $pie = 'Importado de Trello' . ($quien !== '' ? " · $quien" : '') . ($usuario !== '' ? " (@$usuario)" : '')
                . ($fecha !== null ? ' · ' . fecha_iso($fecha) : '');
            $texto = trello_texto($a['data']['text'] ?? null, 1048000, true) . "\n\n---\n_" . $pie . '_';
            trello_insertar('comment', ['id' => nuevo_id(), 'card_id' => $id, 'user_id' => $uid, 'text' => $texto], $fecha);
        }
    }

    $porTarjeta = [];
    foreach ($t['checklists'] as $k) {
        $card = $tarjetas[(string)($k['idCard'] ?? '')] ?? null;
        if ($card !== null) { $porTarjeta[$card][] = $k; }
    }
    foreach ($porTarjeta as $card => $checklists) {
        foreach (trello_ordenar($checklists) as $i => $k) {
            $tl = nuevo_id();
            $nombre = trello_texto($k['name'] ?? null, 128);
            insertar_fila('task_list', ['id' => $tl, 'card_id' => $card, 'position' => 65536 * ($i + 1), 'name' => $nombre === '' ? 'Checklist' : $nombre,
                'show_on_front_of_card' => 1, 'hide_completed_tasks' => 0]);
            $items = is_array($k['checkItems'] ?? null) && array_is_list($k['checkItems'])
                ? array_values(array_filter($k['checkItems'], fn($x) => is_array($x) && !array_is_list($x))) : [];
            foreach (trello_ordenar($items) as $j => $it) {
                $tarea = nuevo_id();
                $nombreItem = trello_texto($it['name'] ?? null, 1024);
                $asignado = is_scalar($it['idMember'] ?? null) ? ($miembros[(string)$it['idMember']] ?? null) : null;
                insertar_fila('task', ['id' => $tarea, 'task_list_id' => $tl, 'position' => 65536 * ($j + 1), 'name' => $nombreItem === '' ? 'Ítem' : $nombreItem,
                    'is_completed' => (int)(($it['state'] ?? null) === 'complete'), 'assignee_user_id' => $asignado]);
                $vence = trello_fecha($it['due'] ?? null);
                if ($vence !== null) { q('INSERT INTO x_tarea (task_id, vence) VALUES (?, ?)', [$tarea, $vence]); }
            }
        }
    }
}
