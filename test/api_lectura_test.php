<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/contrato.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// --- El comparador de forma, probado solo ---
$dif = comparar_forma(['a' => 1, 'd' => 2, 'b' => ['x' => 's']], ['a' => 'texto', 'c' => 1, 'b' => ['x' => 's']]);
igual(3, count($dif), 'comparar_forma: tipo distinto, clave faltante y clave sobrante');
igual([], comparar_forma(['id' => '<id:board:1>', 'n' => null, 'l' => [['a' => 1]]],
    ['id' => '123', 'n' => 'algo', 'l' => [['a' => 2], ['a' => 3]]]),
    'comparar_forma: marcador y null aceptan cualquier valor; listas por su primer elemento');
igual(1, count(comparar_forma(['id' => '<id:board:1>'], ['id' => 5])), 'comparar_forma: el marcador exige string');
igual(0, count(comparar_forma(['n' => 1], ['n' => 1.5])), 'comparar_forma: int y float son ambos número');
igual(0, count(comparar_forma(['l' => []], ['l' => [['a' => 1]]])), 'comparar_forma: lista vacía grabada no se puede comparar');

$base = rtrim((string)(config_app()['base_url'] ?? ''), '/');   // en los tests suele ser ''

// --- Datos ---
// Usuario 1 = admin "Brian" (manager de 10 y de 12), 2 = admin ITHOS (manager de 10, dueño de 11),
// 3 = miembro viewer del board 301 (proyecto privado 12), 4 = sin nada.
$fx_fecha = '2026-01-01 10:00:00.000';
fx_usuario(1, 'admin', ['email' => 'bsierra@x.com', 'updated_at' => '2026-02-01 10:00:00.000']);
fx_usuario(2, 'admin', ['is_sso_user' => 1, 'email' => 'ithos@x.com']);
fx_usuario(3, 'boardUser');
fx_usuario(4, 'boardUser');
fx_proyecto(10, 'Julio');                    // compartido, lo manejan 1 y 2
fx_proyecto(11, 'Agosto', 5001);             // privado de ITHOS
fx_proyecto(12, 'Ajeno', 5003);              // privado de Brian
fx_proyecto(13, 'Compartido sin manager');   // compartido que ITHOS no maneja
fx_manager(5000, 10, 1); fx_manager(5001, 11, 2); fx_manager(5002, 10, 2); fx_manager(5003, 12, 1);
fx_board(200, 10, 'MENSUAL'); fx_board(201, 11, 'Semana 1');
fx_board(301, 12, 'Del ajeno'); fx_board(302, 12, 'Otro del ajeno'); fx_board(400, 13, 'Compartido');
fx_membresia(1, 200, 10, 2); fx_membresia(2, 201, 11, 2); fx_membresia(3, 301, 12, 3, 'viewer'); fx_membresia(4, 301, 12, 1);
fx_insertar('project_favorite', ['id' => 1, 'project_id' => 11, 'user_id' => 2, 'created_at' => $fx_fecha]);
fx_insertar('background_image', ['id' => 1, 'project_id' => 10, 'uploaded_file_id' => 'abc', 'extension' => 'jpg',
    'size' => 10, 'created_at' => $fx_fecha]);
fx_insertar('base_custom_field_group', ['id' => 1, 'project_id' => 10, 'name' => 'Base', 'created_at' => $fx_fecha]);
fx_insertar('custom_field', ['id' => 1, 'base_custom_field_group_id' => 1, 'position' => 65536, 'name' => 'Campo',
    'show_on_front_of_card' => 0, 'created_at' => $fx_fecha]);
fx_insertar('notification_service', ['id' => 1, 'board_id' => 200, 'url' => 'http://x', 'format' => 'text', 'created_at' => $fx_fecha]);

// Board 200 completo: listas de todos los tipos y tarjetas con todo colgado
fx_lista(601, 200, 'active', 65536, 'Hacer'); fx_lista(602, 200, 'closed', 131072, 'Hecho');
fx_lista(605, 201, 'archive', null, null); fx_lista(606, 201, 'trash', null, null);   // board 201: como el recién creado de la grabación 04
fx_lista(603, 200, 'archive', null, null);    fx_lista(604, 200, 'trash', null, null);
fx_card(701, 200, 601, 'Activa', 65536, 3);
q("UPDATE card SET description = 'Descripción' WHERE id = 701");
fx_card(702, 200, 602, 'Cerrada', 65536);
fx_card(703, 200, 603, 'Archivada');          // lista no finita: no debe venir
fx_insertar('label', ['id' => 1, 'board_id' => 200, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fx_fecha]);
fx_insertar('card_label', ['id' => 1, 'card_id' => 701, 'label_id' => 1, 'created_at' => $fx_fecha]);
fx_insertar('card_membership', ['id' => 1, 'card_id' => 701, 'user_id' => 2, 'created_at' => $fx_fecha]);
fx_insertar('task_list', ['id' => 1, 'card_id' => 701, 'position' => 65536, 'name' => 'Pasos', 'show_on_front_of_card' => 0,
    'hide_completed_tasks' => 0, 'created_at' => $fx_fecha]);
fx_insertar('task', ['id' => 1, 'task_list_id' => 1, 'position' => 65536, 'name' => 'Paso', 'is_completed' => 0, 'created_at' => $fx_fecha]);
fx_insertar('attachment', ['id' => 1, 'card_id' => 701, 'creator_user_id' => 2, 'type' => 'file', 'name' => 'a.png',
    'data' => json_encode(['uploadedFileId' => 'u1', 'filename' => 'a.png', 'mimeType' => 'image/png', 'sizeInBytes' => 5,
        'image' => ['width' => 1, 'height' => 1, 'thumbnailsExtension' => 'png']]), 'created_at' => $fx_fecha]);
fx_insertar('attachment', ['id' => 2, 'card_id' => 701, 'creator_user_id' => 2, 'type' => 'link', 'name' => 'enlace',
    'data' => json_encode(['url' => 'https://ejemplo.com/x', 'hostname' => 'ejemplo.com']), 'created_at' => $fx_fecha]);
fx_insertar('custom_field_group', ['id' => 1, 'board_id' => 200, 'position' => 65536, 'name' => 'Grupo', 'created_at' => $fx_fecha]);
fx_insertar('custom_field_group', ['id' => 2, 'card_id' => 701, 'position' => 65536, 'name' => 'De tarjeta', 'created_at' => $fx_fecha]);
fx_insertar('custom_field', ['id' => 2, 'custom_field_group_id' => 1, 'position' => 65536, 'name' => 'Campo B', 'show_on_front_of_card' => 0, 'created_at' => $fx_fecha]);
fx_insertar('custom_field_value', ['id' => 1, 'card_id' => 701, 'custom_field_group_id' => 1, 'custom_field_id' => 2, 'content' => 'x', 'created_at' => $fx_fecha]);
fx_insertar('card_subscription', ['id' => 1, 'card_id' => 701, 'user_id' => 2, 'is_permanent' => 0, 'created_at' => $fx_fecha]);
fx_insertar('board_subscription', ['id' => 1, 'board_id' => 200, 'user_id' => 2, 'created_at' => $fx_fecha]);

// === GET /api/projects ===
$r = fx_llamar('GET', '/api/projects', 2);
igual(200, $r->status, 'projects: 200');
igual(['10', '11', '13'], array_column($r->cuerpo['items'], 'id'),
    'projects: admin ve los que maneja (por id) y después los compartidos; el privado ajeno no');
$fav = array_column($r->cuerpo['items'], 'isFavorite', 'id');
igual(['10' => false, '11' => true, '13' => false], $fav, 'projects: isFavorite según project_favorite');
$inc = $r->cuerpo['included'];
igual(['200', '201', '400'], array_column($inc['boards'], 'id'), 'projects: boards completos de los proyectos visibles');
igual(['1', '2'], array_column($inc['boardMemberships'], 'id'), 'projects: boardMemberships sólo del usuario');
igual(['5000', '5001', '5002'], array_column($inc['projectManagers'], 'id'), 'projects: projectManagers de los proyectos');
igual(['1', '2'], array_column($inc['users'], 'id'), 'projects: users = los managers');
igual(['1'], array_column($inc['customFields'], 'id'), 'projects: customFields de los grupos base');
igual(['1'], array_column($inc['notificationServices'], 'id'), 'projects: notificationServices de boards de proyectos que maneja');
igual($base . '/background-images/abc/original.jpg', $inc['backgroundImages'][0]['url'] ?? null, 'projects: backgroundImages con url');
ok(!isset($inc['backgroundImages'][0]['uploadedFileId']), 'projects: backgroundImages sin uploadedFileId');

// test_admin_ve_compartidos: el 13 no lo maneja nadie y aun así aparece; un no-admin no ve compartidos
$r4 = fx_llamar('GET', '/api/projects', 4);
igual([], $r4->cuerpo['items'], 'projects: usuario sin nada ve lista vacía');
igual([], $r4->cuerpo['included']['boards'], 'projects: ... y sin boards');
// Miembro de un board de un proyecto ajeno: ve el proyecto pero sólo su board
$r3 = fx_llamar('GET', '/api/projects', 3);
igual(['12'], array_column($r3->cuerpo['items'], 'id'), 'projects: el miembro ve el proyecto de su board');
igual(['301'], array_column($r3->cuerpo['included']['boards'], 'id'), 'projects: ... pero sólo su board');
igual(['5003'], array_column($r3->cuerpo['included']['projectManagers'], 'id'), 'projects: ... con sus managers');
igual([], $r3->cuerpo['included']['notificationServices'], 'projects: no manager: sin notificationServices');
// Admin con project privado ajeno + manager: el 1 maneja 10 y 12, y ve 13 compartido
$r1 = fx_llamar('GET', '/api/projects', 1);
igual(['10', '12', '13'], array_column($r1->cuerpo['items'], 'id'), 'projects: el otro admin ve los suyos y el compartido');
igual(401, fx_llamar('GET', '/api/projects', null)->status, 'projects: sin credenciales 401');

// test_projects_contrato (forma de la grabación 01)
$grabado = contrato('01');
if ($grabado) {
    $nc = [];
    igual([], comparar_contrato('01', $r->cuerpo, $nc), 'projects: la forma calza con la grabación de Planka (01)');
    igual(200, $grabado['status'], 'projects: la grabación fue 200');
    foreach ($nc as $m) { echo "  [NO COMPARADO] 01 $m
"; }
}

// === GET /api/boards/:id ===
$b = fx_llamar('GET', '/api/boards/200', 2);
igual(200, $b->status, 'board: 200');
$it = $b->cuerpo['item']; $bi = $b->cuerpo['included'];
igual('200', $it['id'], 'board: item.id');
igual(true, $it['isSubscribed'], 'board: isSubscribed por board_subscription');
igual(['601', '602', '603', '604'], array_column($bi['lists'], 'id'), 'board: todas las listas (archive y trash también); las sin posición van al final como en PostgreSQL');
igual(['701', '702'], array_column($bi['cards'], 'id'), 'board: sólo tarjetas de listas active/closed');
igual(['701' => true, '702' => false], array_column($bi['cards'], 'isSubscribed', 'id'), 'board: cards.isSubscribed');
igual(['2', '3'], array_column($bi['users'], 'id'), 'board: users = miembros + creadores de tarjetas, por id');
igual(['1'], array_column($bi['boardMemberships'], 'id'), 'board: boardMemberships del board');
igual(['1'], array_column($bi['labels'], 'id'), 'board: labels');
igual(['1'], array_column($bi['cardLabels'], 'id'), 'board: cardLabels');
igual(['1'], array_column($bi['cardMemberships'], 'id'), 'board: cardMemberships');
igual(['1'], array_column($bi['taskLists'], 'id'), 'board: taskLists');
igual(['1'], array_column($bi['tasks'], 'id'), 'board: tasks');
igual(['1', '2'], array_column($bi['customFieldGroups'], 'id'), 'board: customFieldGroups del board y de las tarjetas');
igual(['2'], array_column($bi['customFields'], 'id'), 'board: customFields de esos grupos');
igual(['1'], array_column($bi['customFieldValues'], 'id'), 'board: customFieldValues');
igual(['10'], array_column($bi['projects'], 'id'), 'board: projects trae el proyecto padre');
igual(['1', '2'], array_column($bi['attachments'], 'id'), 'board: attachments');
igual($base . '/attachments/1/download/a.png', $bi['attachments'][0]['data']['url'] ?? null, 'board: adjunto file con url de descarga');
ok(!isset($bi['attachments'][0]['data']['uploadedFileId']) && !isset($bi['attachments'][0]['data']['filename']),
    'board: adjunto file sin uploadedFileId ni filename');
igual($base . '/attachments/1/download/thumbnails/outside-360.png',
    $bi['attachments'][0]['data']['thumbnailUrls']['outside360'] ?? null, 'board: adjunto con thumbnailUrls');
igual($base . '/favicons/ejemplo.com.png', $bi['attachments'][1]['data']['faviconUrl'] ?? null, 'board: adjunto link con faviconUrl');
ok(!isset($bi['attachments'][1]['data']['hostname']), 'board: adjunto link sin hostname');

// test_board_contrato (forma de la grabación 04)
if (contrato('04')) {
    // La grabación 04 sólo trae al usuario propio; los demás (sin language, etc.) se cubren en el test de no-admin.
    // (se usa el board 201 porque el proyecto de la grabación es privado, como el 11)
    $propio = fx_llamar('GET', '/api/boards/201', 2)->cuerpo;
    $propio['included']['users'] = array_values(array_filter($propio['included']['users'], fn($x) => $x['id'] === '2'));
    $nc = [];
    igual([], comparar_contrato('04', $propio, $nc), 'board: la forma calza con la grabación de Planka (04)');
    foreach ($nc as $m) { echo "  [NO COMPARADO] 04 $m
"; }
}
// Tarjeta: en el board es el item de Planka (grabaciones 09, 10 y 11b) más isSubscribed
foreach (['09', '10', '11b'] as $paso) {
    if (!($g = contrato($paso))) { continue; }
    $card = $bi['cards'][0];
    ok(array_key_exists('isSubscribed', $card), "board: la tarjeta trae isSubscribed (se suma sólo en boards/show)");
    unset($card['isSubscribed']);
    igual([], comparar_forma($g['response']['item'], $card), "board: la tarjeta calza con el item de la grabación $paso");
}
// Un usuario sin privilegios ve a los demás sin email, apiKeyPrefix ni isSsoUser
$v = fx_llamar('GET', '/api/boards/301', 3)->cuerpo['included']['users'];
ok(count($v) >= 1, 'board 301 como usuario 3: trae users');
foreach ($v as $usr) {
    $propio = $usr['id'] === '3';   // el propio sí ve sus datos
    ok(array_key_exists('email', $usr) === $propio && array_key_exists('apiKeyPrefix', $usr) === $propio && array_key_exists('isSsoUser', $usr) === $propio,
        "board: no-admin ve al usuario {$usr['id']} " . ($propio ? '(él mismo) con' : 'sin') . ' email, apiKeyPrefix e isSsoUser');
}
ok(count($v) === 2, 'board 301 como usuario 3: users = él y el otro miembro');
$vadm = fx_llamar('GET', '/api/boards/200', 2)->cuerpo['included']['users'];
ok(array_key_exists('email', $vadm[0]) && array_key_exists('apiKeyPrefix', $vadm[0]), 'board: el admin sí ve email y apiKeyPrefix');

// test_board_ajeno_404
$nf = contrato('14');
foreach ([[4, '200'], [3, '200'], [2, '301'], [3, '302']] as [$uid, $bid]) {
    $x = fx_llamar('GET', "/api/boards/$bid", $uid);
    igual([404, ['code' => 'E_NOT_FOUND', 'message' => 'Board not found']], [$x->status, $x->cuerpo], "board: usuario $uid sin acceso al $bid -> 404 E_NOT_FOUND");
}
$x = fx_llamar('GET', '/api/boards/999', 2);
igual([404, ['code' => 'E_NOT_FOUND', 'message' => 'Board not found']], [$x->status, $x->cuerpo], 'board: inexistente -> 404');
if ($nf) { igual($nf['response'], $x->cuerpo, 'board: el 404 calza con la grabación (14)'); }
// Reglas de acceso
igual(200, fx_llamar('GET', '/api/boards/400', 2)->status, 'board: admin ve el board de un proyecto compartido sin ser miembro');
igual(200, fx_llamar('GET', '/api/boards/302', 1)->status, 'board: manager ve cualquier board de su proyecto');
igual(200, fx_llamar('GET', '/api/boards/301', 3)->status, 'board: miembro ve su board');
igual(404, fx_llamar('GET', '/api/boards/301', 4)->status, 'board: sin membresía 404');
igual(404, fx_llamar('GET', '/api/boards/201', 1)->status, 'board: admin NO ve el board de un proyecto privado ajeno');

// Ids inválidos: Planka valida con ^[1-9][0-9]*$ y <= 9223372036854775807 -> 400 E_MISSING_OR_INVALID_PARAMS
foreach (['abc', '0', '01', '-5', '9223372036854775808', '1.5'] as $malo) {
    $x = fx_llamar('GET', '/api/boards/' . $malo, 2);
    igual([400, 'E_MISSING_OR_INVALID_PARAMS'], [$x->status, $x->cuerpo['code'] ?? null], "board: id inválido '$malo' -> 400");
}
$x = fx_llamar('GET', '/api/boards/abc', 2);
ok(isset($x->cuerpo['problems']) && isset($x->cuerpo['message']), 'board: el 400 trae problems y message como Sails');
igual(401, fx_llamar('GET', '/api/boards/200', null)->status, 'board: sin credenciales 401');
