<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/notificaciones.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Acciones, notificaciones en la app y colas de correo y avisos (acciones.php, notificaciones.php).
// ============================================================

$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);

/** Base de prueba: board 1 con editores 1, 2 y 3; tarjeta 1 en la lista 1, lista 2 vacía. */
function nt_base(): void {
    foreach (['notification', 'action', 'card_subscription', 'board_subscription', 'card_membership', 'notification_service',
              'card', 'list', 'board_membership', 'board', 'project', 'user_account', 'correo_cola', 'servicio_envio', 'cambio', 'webhook_envio'] as $t) {
        q("DELETE FROM `$t`");
    }
    fx_usuario(1, 'admin'); fx_usuario(2); fx_usuario(3);
    fx_proyecto(1); fx_board(1, 1);
    foreach ([1, 2, 3] as $i) { fx_membresia($i, 1, 1, $i); }
    fx_lista(1, 1, 'active', 65536, 'Pendiente'); fx_lista(2, 1, 'active', 131072, 'Hecho');
    fx_card(1, 1, 1, 'Tarjeta uno', 65536, 1);
}

// --- test_mover_notifica_suscriptores ---
nt_base();
fx_insertar('card_subscription', ['id' => 901, 'card_id' => 1, 'user_id' => 2, 'is_permanent' => 0]);
fx_insertar('board_subscription', ['id' => 902, 'board_id' => 1, 'user_id' => 3]);
fx_insertar('card_subscription', ['id' => 903, 'card_id' => 1, 'user_id' => 1, 'is_permanent' => 0]);   // el actor no se avisa
$r = fx_llamar('PATCH', '/api/cards/1', 1, ['listId' => '2', 'position' => 65536]);
igual(200, $r->status, 'test_mover_notifica_suscriptores: PATCH 200');
igual(['2', '3'], array_map('strval', q("SELECT user_id FROM notification WHERE type = 'moveCard' ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN)),
    'test_mover_notifica_suscriptores: moveCard para 2 y 3, ninguna para 1');
igual(2, $cuenta('correo_cola'), 'test_mover_notifica_suscriptores: 2 filas en correo_cola');
$n = q1("SELECT * FROM notification WHERE user_id = 2");
igual([0, '1', '1', '1'], [(int)$n['is_read'], (string)$n['board_id'], (string)$n['card_id'], (string)$n['creator_user_id']],
    'test_mover_notifica_suscriptores: is_read=0 y board/card/creador');
ok($n['action_id'] !== null, 'test_mover_notifica_suscriptores: lleva actionId');
$ev = q1("SELECT * FROM cambio WHERE evento = 'notificationCreate' AND user_id = 2");
ok($ev !== null, 'test_mover_notifica_suscriptores: notificationCreate al usuario 2');
$d = json_decode((string)$ev['datos'], true);
igual(['1'], array_column($d['included']['users'], 'id'), 'test_mover_notifica_suscriptores: included.users = creador');
$ac = q1("SELECT * FROM cambio WHERE evento = 'actionCreate'");
$d = json_decode((string)$ac['datos'], true);
igual(['projects', 'boards', 'lists', 'cards'], array_keys($d['included']), 'test_mover_notifica_suscriptores: actionCreate incluye projects, boards, lists y cards');
igual(['1'], array_map('strval', q("SELECT board_id FROM cambio WHERE evento = 'actionCreate'")->fetchAll(PDO::FETCH_COLUMN)),
    'test_mover_notifica_suscriptores: actionCreate al board');
$fila = registrar_accion('1', '1', 'moveCard', ['card' => ['name' => 'x'], 'fromList' => ['id' => '1', 'type' => 'active', 'name' => 'a'], 'toList' => ['id' => '2', 'type' => 'active', 'name' => 'b']], '1');
ok(is_array($fila) && (string)$fila['type'] === 'moveCard' && isset($fila['id']), 'registrar_accion devuelve la fila de action');
igual(['2'], suscriptores_tarjeta('1', '1'), 'suscriptores_tarjeta excluye al actor');
igual(['3'], suscriptores_board('1', '1'), 'suscriptores_board devuelve ids como texto');

// --- test_agregar_miembro_personal ---
nt_base();
$r = fx_llamar('POST', '/api/cards/1/card-memberships', 1, ['userId' => '2']);
igual(200, $r->status, 'test_agregar_miembro_personal: POST 200');
igual(1, $cuenta('notification', "type = 'addMemberToCard' AND user_id = 2"), 'test_agregar_miembro_personal: 1 notificación para el 2');
igual(1, $cuenta('notification'), 'test_agregar_miembro_personal: solo esa');
nt_base();
$r = fx_llamar('POST', '/api/cards/1/card-memberships', 2, ['userId' => '2']);
igual(200, $r->status, 'test_agregar_miembro_personal: auto-asignación 200');
igual(0, $cuenta('notification'), 'test_agregar_miembro_personal: auto-asignación no notifica');

// --- test_desactivado_sin_correo ---
nt_base();
q('UPDATE user_account SET is_deactivated = 1 WHERE id = 2');
fx_insertar('card_subscription', ['id' => 901, 'card_id' => 1, 'user_id' => 2, 'is_permanent' => 0]);
fx_llamar('PATCH', '/api/cards/1', 1, ['listId' => '2', 'position' => 65536]);
igual(1, $cuenta('notification', 'user_id = 2'), 'test_desactivado_sin_correo: recibe la notificación');
igual(0, $cuenta('correo_cola'), 'test_desactivado_sin_correo: no se encola correo');

// --- test_correo_escapa ---
nt_base();
q("UPDATE card SET name = '<img src=x onerror=1>' WHERE id = 1");
fx_insertar('card_subscription', ['id' => 901, 'card_id' => 1, 'user_id' => 2, 'is_permanent' => 0]);
fx_llamar('PATCH', '/api/cards/1', 1, ['listId' => '2', 'position' => 65536]);
$c = q1('SELECT * FROM correo_cola');
ok($c !== null && str_contains($c['html'], '&lt;img') && !str_contains($c['html'], '<img'), 'test_correo_escapa: el HTML trae &lt;img y no <img');
igual('u2@x.com', $c['para'], 'test_correo_escapa: va al destinatario');
$lista = q1('SELECT * FROM list WHERE id = 1');
igual('Archivo', nombre_lista(['name' => null, 'type' => 'archive'], 'es-ES'), 'nombre_lista: archive en es');
igual('Trash', nombre_lista(['name' => null, 'type' => 'trash'], 'en-US'), 'nombre_lista: trash en en');
igual('Pendiente', nombre_lista($lista, 'es-AR'), 'nombre_lista: usa el nombre');

// --- test_cola_rota_no_rompe_escritura ---
nt_base();
fx_insertar('card_subscription', ['id' => 901, 'card_id' => 1, 'user_id' => 2, 'is_permanent' => 0]);
$log = tempnam(sys_get_temp_dir(), 'nt');
$logAntes = ini_get('error_log');
ini_set('error_log', $log);
$r = null;
db()->exec('RENAME TABLE correo_cola TO correo_cola_rota');
try {
    $r = fx_llamar('PATCH', '/api/cards/1', 1, ['listId' => '2', 'position' => 65536]);
} finally {
    db()->exec('RENAME TABLE correo_cola_rota TO correo_cola');
    ini_set('error_log', (string)$logAntes);
}
igual(200, $r?->status, 'test_cola_rota_no_rompe_escritura: PATCH 200');
igual('2', (string)qv('SELECT list_id FROM card WHERE id = 1'), 'test_cola_rota_no_rompe_escritura: la tarjeta se movió');
igual(1, $cuenta('notification', 'user_id = 2'), 'test_cola_rota_no_rompe_escritura: la notificación quedó');
ok(str_contains((string)file_get_contents($log), 'correo'), 'test_cola_rota_no_rompe_escritura: el error queda en el log');

// --- test_servicio_board_create_card ---
nt_base();
fx_insertar('notification_service', ['id' => 801, 'board_id' => 1, 'user_id' => null, 'url' => 'https://hook.test/a', 'format' => 'text']);
$r = fx_llamar('POST', '/api/lists/1/cards', 1, ['type' => 'project', 'name' => 'Nueva *tarjeta*', 'position' => 1]);
igual(200, $r->status, 'test_servicio_board_create_card: POST 200');
$s = q1('SELECT * FROM servicio_envio');
ok($s !== null, 'test_servicio_board_create_card: una fila en servicio_envio');
igual(['https://hook.test/a', 'text', 'Tarjeta creada', 'pendiente'], [$s['url'], $s['formato'], $s['titulo'], $s['estado']],
    'test_servicio_board_create_card: url, formato y título en es');
$cu = json_decode((string)$s['cuerpos'], true);
igual(['text', 'markdown', 'html'], array_keys($cu), 'test_servicio_board_create_card: los 3 formatos');
ok(str_contains($cu['html'], '<a href="') && str_contains($cu['markdown'], 'Nueva \\*tarjeta\\*'), 'test_servicio_board_create_card: html con link y markdown escapado');
// moveCard va también a los servicios del board
q('DELETE FROM servicio_envio');
fx_llamar('PATCH', '/api/cards/1', 1, ['listId' => '2', 'position' => 65536]);
igual('Tarjeta movida', (string)qv('SELECT titulo FROM servicio_envio'), 'moveCard se encola a los servicios del board');

// --- textos de los 4 tipos, es y en ---
$actor = q1('SELECT * FROM user_account WHERE id = 1');
$card = q1('SELECT * FROM card WHERE id = 1');
$board = q1('SELECT * FROM board WHERE id = 1');
foreach ([['commentCard', 'Nuevo comentario', 'New Comment'], ['addMemberToCard', 'Te agregaron a una tarjeta', 'You Were Added to Card'],
          ['mentionInComment', 'Te mencionaron en un comentario', 'You Were Mentioned in Comment'],
          ['moveCard', 'Tarjeta movida', 'Card Moved']] as [$tipo, $es, $en]) {
    $nf = ['type' => $tipo, 'data' => ['text' => 'hola @[Ana](5) y más', 'fromList' => ['name' => 'A', 'type' => 'active'], 'toList' => ['name' => 'B', 'type' => 'active']]];
    igual($es, correo_notificacion($nf, $actor, $card, $board, 'es-ES')['asunto'], "correo $tipo en es");
    igual($en, correo_notificacion($nf, $actor, $card, $board, 'en-US')['asunto'], "correo $tipo en en");
    igual($es, aviso_notificacion($nf, $actor, $card, $board, 'es-AR')['titulo'], "aviso $tipo en es");
}
$m = correo_notificacion(['type' => 'commentCard', 'data' => ['text' => 'hola @[Ana](5)']], $actor, $card, $board, 'en');
ok(str_contains($m['html'], '@Ana') && !str_contains($m['html'], '](5)'), 'las menciones salen como texto');
ok(str_contains($m['html'], '/cards/1') && str_contains($m['html'], '/boards/1'), 'links a la tarjeta y al board');
