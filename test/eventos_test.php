<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/migraciones.php';
require_once __DIR__ . '/../app/web/app/eventos.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Migraciones de esquema (app/db/migraciones/NNN_*.sql) y bus de eventos (emitir_evento):
//  registro de cambios para la consulta de cada 4 s y cola de webhooks salientes.
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$tablasNuevas = ['esquema_version', 'cambio', 'webhook_envio', 'correo_cola', 'servicio_envio', 'recordatorio_enviado', 'cron_estado'];

// --- test_db() ya deja aplicadas las migraciones ---
igual([1, 2, 3, 4, 5, 6, 7, 8, 9], array_map('intval', q('SELECT version FROM esquema_version ORDER BY version')->fetchAll(PDO::FETCH_COLUMN)),
    'test_migraciones_idempotentes: test_db() deja aplicadas las migraciones 1 a 9');

// --- test_migraciones_idempotentes: desde una base con solo schema.sql ---
foreach ($tablasNuevas as $t) { db()->exec("DROP TABLE IF EXISTS `$t`"); }
igual([1, 2, 3, 4, 5, 6, 7, 8, 9], aplicar_migraciones(db()), 'test_migraciones_idempotentes: la primera vez aplica de la 1 a la 9 (de la 2 a la 9 son idempotentes: sus tablas y columnas ya estaban)');
igual([], aplicar_migraciones(db()), 'test_migraciones_idempotentes: la segunda vez no aplica nada');
$hay = q('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
igual([], array_values(array_diff($tablasNuevas, $hay)), 'test_migraciones_idempotentes: existen las 6 tablas nuevas y esquema_version');
igual(1, $cuenta('esquema_version', 'version = 1'), 'test_migraciones_idempotentes: esquema_version tiene la fila 1');

// --- test_evento_anota_cambio ---
fx_usuario(1, 'admin');
fx_usuario(2, 'boardUser');
fx_usuario(3, 'projectOwner');
$u = q1('SELECT * FROM user_account WHERE id = 1');

emitir_evento('cardUpdate', ['item' => ['id' => '5']], null, $u, ['boards' => ['10'], 'project' => null, 'users' => []]);
$filas = q('SELECT * FROM cambio')->fetchAll();
igual(1, count($filas), 'test_evento_anota_cambio: una fila en cambio');
igual(['10', null, null, 'cardUpdate'], [(string)$filas[0]['board_id'], $filas[0]['project_id'], $filas[0]['user_id'], $filas[0]['evento']],
    'test_evento_anota_cambio: board_id=10 y evento cardUpdate');
igual(['item' => ['id' => '5']], json_decode($filas[0]['datos'], true), 'test_evento_anota_cambio: datos = {item}');

q('DELETE FROM cambio');
emitir_evento('notificationCreate', ['item' => ['id' => '9']], null, $u, ['boards' => ['10', '11'], 'project' => '20', 'users' => ['2', '3']]);
igual([['10', null, null], ['11', null, null], [null, '20', null], [null, null, '2'], [null, null, '3']],
    array_map(fn($f) => [$f['board_id'] === null ? null : (string)$f['board_id'], $f['project_id'] === null ? null : (string)$f['project_id'],
        $f['user_id'] === null ? null : (string)$f['user_id']], q('SELECT * FROM cambio ORDER BY id')->fetchAll()),
    'test_evento_anota_cambio: una fila por board, una por proyecto y una por usuario (solo user_id)');
q('DELETE FROM cambio');

// --- test_webhook_filtra_eventos ---
igual(true, in_array('cardUpdate', EVENTOS_WEBHOOK, true) && in_array('webhookDelete', EVENTOS_WEBHOOK, true) && count(EVENTOS_WEBHOOK) === 63,
    'test_webhook_filtra_eventos: EVENTOS_WEBHOOK tiene los 63 eventos de Planka');
$wh = fn(int $id, string $nombre, ?array $ev, ?array $ex) => fx_insertar('webhook', ['id' => $id, 'name' => $nombre, 'url' => "https://x.test/$nombre",
    'events' => $ev === null ? null : json_encode($ev), 'excluded_events' => $ex === null ? null : json_encode($ex), 'created_at' => '2026-01-01 10:00:00.000']);
$wh(101, 'A', ['cardCreate'], null);
$wh(102, 'B', null, ['cardUpdate']);
$wh(103, 'C', null, null);
emitir_evento('cardUpdate', ['item' => ['id' => '5']], ['item' => ['id' => '5', 'name' => 'antes']], $u, ['boards' => ['10'], 'project' => null, 'users' => []]);
igual(['103'], array_map('strval', q('SELECT webhook_id FROM webhook_envio ORDER BY webhook_id')->fetchAll(PDO::FETCH_COLUMN)),
    'test_webhook_filtra_eventos: cardUpdate encola solo para C');
q('DELETE FROM webhook_envio');
emitir_evento('cardCreate', ['item' => ['id' => '5']], null, $u, ['boards' => ['10'], 'project' => null, 'users' => []]);
igual(['101', '102', '103'], array_map('strval', q('SELECT webhook_id FROM webhook_envio ORDER BY webhook_id')->fetchAll(PDO::FETCH_COLUMN)),
    'test_webhook_filtra_eventos: cardCreate encola para A, B y C');
$fila = q1('SELECT * FROM webhook_envio WHERE webhook_id = 103');
igual(['pendiente', 0], [$fila['estado'], (int)$fila['intentos']], 'test_webhook_filtra_eventos: la fila queda pendiente y sin intentos');

// --- test_webhook_cuerpo_planka ---
$cuerpo = json_decode($fila['cuerpo'], true);
igual(['event', 'data', 'user'], array_keys($cuerpo), 'test_webhook_cuerpo_planka: sin prevData la clave no va (como JSON.stringify de Planka)');
igual(['cardCreate', ['item' => ['id' => '5']]], [$cuerpo['event'], $cuerpo['data']], 'test_webhook_cuerpo_planka: event y data tal cual');
ok($cuerpo['user']['id'] === '1' && !array_key_exists('password', $cuerpo['user']) && !array_key_exists('apiKeyHash', $cuerpo['user']),
    'test_webhook_cuerpo_planka: user presentado, sin password ni apiKeyHash');
q('DELETE FROM webhook_envio');
emitir_evento('cardUpdate', ['item' => ['id' => '5']], ['item' => ['id' => '5', 'name' => 'antes']], $u, ['boards' => ['10'], 'project' => null, 'users' => []]);
$cuerpo = json_decode((string)qv('SELECT cuerpo FROM webhook_envio WHERE webhook_id = 103'), true);
igual(['event', 'data', 'prevData', 'user'], array_keys($cuerpo), 'test_webhook_cuerpo_planka: con prevData van event, data, prevData y user');
igual(['item' => ['id' => '5', 'name' => 'antes']], $cuerpo['prevData'], 'test_webhook_cuerpo_planka: prevData tal cual');
q('DELETE FROM webhook_envio');
q('DELETE FROM cambio');

// --- test_evento_no_tira: con la tabla cambio renombrada no tira y deja rastro en el log ---
$log = tempnam(sys_get_temp_dir(), 'ev');
$logAntes = ini_get('error_log');
ini_set('error_log', $log);
$tiro = null;
db()->exec('RENAME TABLE cambio TO cambio_roto');
try {
    emitir_evento('cardUpdate', ['item' => ['id' => '5']], null, $u, ['boards' => ['10'], 'project' => null, 'users' => []]);
} catch (Throwable $e) {
    $tiro = $e;
} finally {
    db()->exec('RENAME TABLE cambio_roto TO cambio');
    ini_set('error_log', (string)$logAntes);
}
ok($tiro === null, 'test_evento_no_tira: emitir_evento no tira con la tabla cambio rota');
ok(str_contains((string)file_get_contents($log), 'emitir_evento'), 'test_evento_no_tira: el error queda en el log');
igual(1, $cuenta('webhook_envio'), 'test_evento_no_tira: el webhook (C) se encola igual');
@unlink($log);
q('DELETE FROM webhook_envio');
q('DELETE FROM webhook');

// --- test_rutas_plan1_emiten ---
/** Eventos de cambio filtrados a $nombres, en orden y sin repetidos consecutivos (un evento deja una fila por alcance). */
$secuencia = function (array $nombres): array {
    $sal = [];
    foreach (q('SELECT evento FROM cambio ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $e) {
        if (in_array($e, $nombres, true) && end($sal) !== $e) { $sal[] = $e; }
    }
    return $sal;
};
$esperados = ['projectCreate', 'boardCreate', 'listCreate', 'listUpdate', 'cardCreate', 'cardUpdate',
    'cardMembershipCreate', 'boardMembershipCreate', 'projectManagerCreate'];

$r = fx_llamar('POST', '/api/projects', 1, ['name' => 'Eventos', 'type' => 'shared']);
$proy = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/projects/$proy/boards", 1, ['name' => 'B', 'position' => 65536]);
$board = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/boards/$board/lists", 1, ['type' => 'active', 'name' => 'L', 'position' => 65536]);
$lista = $r->cuerpo['item']['id'];
fx_llamar('PATCH', "/api/lists/$lista", 1, ['name' => 'L2']);
$r = fx_llamar('POST', "/api/lists/$lista/cards", 1, ['type' => 'project', 'name' => 'T', 'position' => 65536]);
$card = $r->cuerpo['item']['id'];
fx_llamar('PATCH', "/api/cards/$card", 1, ['name' => 'T2']);
fx_llamar('POST', "/api/cards/$card/card-memberships", 1, ['userId' => '1']);
fx_llamar('POST', "/api/boards/$board/board-memberships", 1, ['userId' => '2', 'role' => 'editor']);
$r = fx_llamar('POST', "/api/projects/$proy/project-managers", 1, ['userId' => '3']);
igual(200, $r->status, 'test_rutas_plan1_emiten: las 9 escrituras responden');
igual($esperados, $secuencia($esperados), 'test_rutas_plan1_emiten: cambio registra los 9 eventos en orden');

// Alcance y datos de algunos eventos
$ev = fn(string $e) => q('SELECT * FROM cambio WHERE evento = ? ORDER BY id', [$e])->fetchAll();
$f = $ev('boardCreate');
igual([[(string)$board, null, null], [null, null, '1']], array_map(fn($x) => [$x['board_id'] === null ? null : (string)$x['board_id'],
    $x['project_id'] === null ? null : (string)$x['project_id'], $x['user_id'] === null ? null : (string)$x['user_id']], $f),
    'test_rutas_plan1_emiten: boardCreate va al board y a sus relacionados (no a todo el proyecto)');
$d = json_decode($f[0]['datos'], true);
igual([(string)$board, ['projects', 'boardMemberships']], [$d['item']['id'], array_keys($d['included'])],
    'test_rutas_plan1_emiten: boardCreate con included de Planka');
$d = json_decode($ev('cardMembershipCreate')[0]['datos'], true);
igual(['users', 'projects', 'boards', 'lists', 'cards'], array_keys($d['included']), 'test_rutas_plan1_emiten: cardMembershipCreate con included de Planka');
ok(!array_key_exists('password', $d['included']['users'][0]) && !array_key_exists('apiKeyHash', $d['included']['users'][0]),
    'test_rutas_plan1_emiten: los usuarios incluidos no traen secretos');
igual(0, $cuenta('cambio', "evento = 'cardUpdate' AND board_id IS NULL"), 'test_rutas_plan1_emiten: cardUpdate va solo al board');

// Mover la tarjeta a otro board: cardUpdate en el viejo y en el nuevo, item.boardId = nuevo
$r = fx_llamar('POST', "/api/projects/$proy/boards", 1, ['name' => 'B2', 'position' => 131072]);
$board2 = $r->cuerpo['item']['id'];
$r = fx_llamar('POST', "/api/boards/$board2/lists", 1, ['type' => 'active', 'name' => 'L', 'position' => 65536]);
$lista2 = $r->cuerpo['item']['id'];
q('DELETE FROM cambio');
fx_llamar('PATCH', "/api/cards/$card", 1, ['boardId' => $board2, 'listId' => $lista2, 'position' => 65536]);
$f = $ev('cardUpdate');
igual([(string)$board, (string)$board2], array_map(fn($x) => (string)$x['board_id'], $f), 'test_rutas_plan1_emiten: mover de board avisa al viejo y al nuevo');
igual(['item' => ['id' => (string)$card, 'boardId' => null]], json_decode($f[0]['datos'], true),
    'test_rutas_plan1_emiten: al board viejo solo le llega {item: {id, boardId: null}} (sin la tarjeta ni el destino)');
$d = json_decode($f[1]['datos'], true);
igual([(string)$board2, 'T2', ['projects', 'boards', 'lists']], [$d['item']['boardId'], $d['item']['name'], array_keys($d['included'])],
    'test_rutas_plan1_emiten: al board nuevo le llega la tarjeta completa con item.boardId nuevo');

// Solo isSubscribed: Planka no manda cardUpdate
q('DELETE FROM cambio');
fx_llamar('PATCH', "/api/cards/$card", 1, ['isSubscribed' => false]);
igual(0, $cuenta('cambio', "evento = 'cardUpdate'"), 'test_rutas_plan1_emiten: cambiar solo isSubscribed no emite cardUpdate');

// Los DELETE del Plan 1
q('DELETE FROM cambio');
$usuariosDe = fn(string $e) => array_map('strval', q("SELECT user_id FROM cambio WHERE evento = ? AND user_id IS NOT NULL ORDER BY user_id", [$e])->fetchAll(PDO::FETCH_COLUMN));
fx_llamar('DELETE', "/api/boards/$board", 1);
igual(['1', '2', '3'], $usuariosDe('boardDelete'), 'test_rutas_plan1_emiten: boardDelete llega a los managers y miembros del board (1, 2, 3)');
fx_llamar('DELETE', "/api/boards/$board2", 1);
$r = fx_llamar('DELETE', "/api/projects/$proy", 1);
igual(200, $r->status, 'test_rutas_plan1_emiten: los DELETE responden');
igual(['boardDelete', 'projectDelete'], $secuencia(['boardDelete', 'projectDelete']), 'test_rutas_plan1_emiten: los DELETE dejan boardDelete y projectDelete');
igual(1, $cuenta('cambio', "evento = 'projectDelete' AND project_id = ?", [$proy]), 'test_rutas_plan1_emiten: projectDelete va al proyecto');
igual(['1', '3'], $usuariosDe('projectDelete'), 'test_rutas_plan1_emiten: projectDelete llega a los managers del proyecto (1, 3)');
