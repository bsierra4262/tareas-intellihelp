<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';
require_once __DIR__ . '/../app/web/app/recordatorios.php';   // encolar_recordatorios() (así corre sola)

db_usar(test_db());

// ============================================================
//  Extensiones propias /api/x/* (Plan 3, Task 3): fecha de inicio, listas archivadas, estrellas,
//  preferencias, mis tarjetas, invitaciones y api_interna().
// ============================================================

$GLOBALS['_config_app'] = [
    'base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba',
    'oidc' => ['issuer' => 'https://ithub.test', 'client_id' => 'tareas', 'client_secret' => 'sec',
               'admin_roles' => ['admin'], 'project_owner_roles' => ['responsable'], 'board_user_roles' => ['usuario']],
];
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$fecha = '2026-01-01 10:00:00.000';

fx_usuario(1, 'admin');        // manager del proyecto y editor del board
fx_usuario(2, 'boardUser');    // editor, no manager
fx_usuario(3, 'boardUser');    // viewer
fx_usuario(4, 'boardUser');    // sin membresía
fx_proyecto(10, 'Proyecto X');
fx_manager(20, 10, 1);
fx_board(100, 10, 'Tablero X');
fx_membresia(1001, 100, 10, 1, 'editor');
fx_membresia(1002, 100, 10, 2, 'editor');
fx_membresia(1003, 100, 10, 3, 'viewer');
fx_lista(200, 100, 'active', 65536, 'Hacer');
fx_lista(202, 100, 'archive', null, null);
fx_lista(203, 100, 'trash', null, null);
fx_lista(210, 100, 'active', 131072, 'Otra');
fx_card(300, 100, 200, 'Tarjeta A', 65536, 1);
fx_card(301, 100, 203, 'En papelera', 65536, 1);
fx_card(302, 100, 210, 'Tarjeta B', 65536, 1);
foreach ([300, 301, 302] as $i => $c) { fx_insertar('card_membership', ['id' => 400 + $i, 'card_id' => $c, 'user_id' => 2, 'created_at' => $fecha]); }
fx_insertar('task_list', ['id' => 500, 'card_id' => 300, 'position' => 65536, 'name' => 'Checklist', 'show_on_front_of_card' => 0,
    'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 510, 'task_list_id' => 500, 'position' => 65536, 'name' => 'Paso', 'is_completed' => 0, 'created_at' => $fecha]);
fx_insertar('custom_field_group', ['id' => 810, 'board_id' => 100, 'position' => 65536, 'name' => 'Grupo', 'created_at' => $fecha]);
fx_insertar('custom_field', ['id' => 820, 'custom_field_group_id' => 810, 'position' => 65536, 'name' => 'Campo',
    'show_on_front_of_card' => 0, 'created_at' => $fecha]);
// Un webhook sin filtro de eventos: los x* no tienen que llegarle (ruling P3).
fx_insertar('webhook', ['id' => 960, 'name' => 'ITHOS', 'url' => 'https://ithos.example/w', 'created_at' => $fecha]);

/** Valor de $a[$k] (null incluido) o 'falta' si la clave no está. */
function xb_clave(mixed $a, string $k): mixed {
    return is_array($a) && array_key_exists($k, $a) ? $a[$k] : 'falta';
}
/** La tarjeta 300 tal como la devuelve GET /api/boards/100 (Planka). */
function xb_card_planka(int $id): ?array {
    $r = fx_llamar('GET', '/api/boards/100', 2);
    foreach ($r->cuerpo['included']['cards'] ?? [] as $c) { if ($c['id'] === (string)$id) { return $c; } }
    return null;
}
/** included de GET /api/x/boards/100 visto por $u. */
function xb_extras(int $u = 2): array {
    return fx_llamar('GET', '/api/x/boards/100', $u)->cuerpo['included'] ?? [];
}

// ---- test_x_fecha_inicio ----
$antes = xb_card_planka(300);
$webhooksAntes = $cuenta('webhook_envio');
$r = fx_llamar('PATCH', '/api/x/cards/300', 2, ['startDate' => '2026-12-01T12:00:00.000Z']);
igual([200, '2026-12-01T12:00:00.000Z', '300', '300'], [$r->status, $r->cuerpo['item']['startDate'] ?? null, $r->cuerpo['item']['cardId'] ?? null,
    $r->cuerpo['item']['id'] ?? null], 'test_x_fecha_inicio: PATCH startDate 200 con xCard {id, cardId, startDate}');
$xc = array_values(array_filter(xb_extras()['xCards'] ?? [], fn($x) => $x['cardId'] === '300'));
igual(['2026-12-01T12:00:00.000Z', null, false], [$xc[0]['startDate'] ?? null, xb_clave($xc[0], 'coverColor'), $xc[0]['isTemplate'] ?? null],
    'test_x_fecha_inicio: GET /api/x/boards/:id la trae en xCards');
$despues = xb_card_planka(300);
igual(array_keys($antes ?? []), array_keys($despues ?? []), 'test_x_fecha_inicio: GET /api/boards/:id de Planka no cambió de forma');
ok(!array_key_exists('startDate', $despues ?? []), 'test_x_fecha_inicio: la tarjeta de Planka no tiene startDate');
igual(1, $cuenta('cambio', "evento = 'xCardUpdate' AND board_id = 100"), 'test_x_fecha_inicio: anota xCardUpdate en /changes del board');
igual($webhooksAntes, $cuenta('webhook_envio'), 'test_x_fecha_inicio: los eventos x* no van a webhooks');
$r = fx_llamar('PATCH', '/api/x/cards/300', 2, ['coverColor' => 'berry-red', 'isTemplate' => true]);
igual(['2026-12-01T12:00:00.000Z', 'berry-red', true], [$r->cuerpo['item']['startDate'] ?? null, $r->cuerpo['item']['coverColor'] ?? null,
    $r->cuerpo['item']['isTemplate'] ?? null], 'test_x_fecha_inicio: otro PATCH conserva startDate y suma color y plantilla');
$r = fx_llamar('PATCH', '/api/x/cards/300', 2, ['coverColor' => 'rojo-cualquiera']);
igual(400, $r->status, 'test_x_fecha_inicio: coverColor fuera de COLORES_ETIQUETA da 400');

// ---- test_x_fecha_invalida ----
$r = fx_llamar('PATCH', '/api/x/cards/300', 2, ['startDate' => 'mañana']);
igual([400, 'E_MISSING_OR_INVALID_PARAMS'], [$r->status, $r->cuerpo['code'] ?? null], 'test_x_fecha_invalida: startDate "mañana" da 400');

// ---- test_x_lector_no_escribe ----
igual(403, fx_llamar('PATCH', '/api/x/cards/300', 3, ['startDate' => null])->status, 'test_x_lector_no_escribe: viewer PATCH xCard 403');
$r = fx_llamar('PATCH', '/api/x/cards/300', 4, ['startDate' => 'mañana']);
igual([404, 'E_NOT_FOUND'], [$r->status, $r->cuerpo['code'] ?? null], 'test_x_lector_no_escribe: sin membresía 404 (aunque el cuerpo sea inválido)');
igual(404, fx_llamar('GET', '/api/x/boards/100', 4)->status, 'test_x_lector_no_escribe: sin membresía no ve GET /api/x/boards/:id');
igual(200, fx_llamar('GET', '/api/x/boards/100', 3)->status, 'test_x_lector_no_escribe: el viewer sí lo ve');
igual(403, fx_llamar('POST', '/api/x/lists/210/archive', 3)->status, 'test_x_lector_no_escribe: viewer no archiva listas');
igual('2026-12-01T12:00:00.000Z', fecha_iso(qv('SELECT fecha_inicio FROM x_tarjeta WHERE card_id = 300')), 'test_x_lector_no_escribe: nada cambió');

// ---- test_x_archivar_lista ----
$r = fx_llamar('POST', '/api/x/lists/210/archive', 2);
igual([200, '210', '2'], [$r->status, $r->cuerpo['item']['listId'] ?? null, $r->cuerpo['item']['archivedByUserId'] ?? null],
    'test_x_archivar_lista: archive 200 con quién la archivó');
ok(is_string($r->cuerpo['item']['archivedAt'] ?? null), 'test_x_archivar_lista: archivedAt con fecha');
igual(['210'], array_column(xb_extras()['xLists'] ?? [], 'listId'), 'test_x_archivar_lista: xLists trae la lista archivada');
$r = fx_llamar('POST', '/api/x/lists/210/restore', 2);
igual([200, null], [$r->status, xb_clave($r->cuerpo['item'], 'archivedAt')], 'test_x_archivar_lista: restore da archivedAt null');
igual([], xb_extras()['xLists'] ?? null, 'test_x_archivar_lista: después de restore no hay xLists');
ok(in_array('210', array_column(fx_llamar('GET', '/api/boards/100', 2)->cuerpo['included']['lists'] ?? [], 'id'), true),
    'test_x_archivar_lista: la lista sigue en GET /api/boards/:id');
igual(422, fx_llamar('POST', '/api/x/lists/203/archive', 2)->status, 'test_x_archivar_lista: la papelera no se archiva');
igual(2, $cuenta('cambio', "evento = 'xListUpdate' AND board_id = 100"), 'test_x_archivar_lista: archive y restore anotan xListUpdate');

// ---- test_x_mis_tarjetas ----
$r = fx_llamar('GET', '/api/x/me/cards', 2);
igual([200, ['300', '302']], [$r->status, array_column($r->cuerpo['items'] ?? [], 'id')], 'test_x_mis_tarjetas: sin las de la lista trash');
igual([['100'], ['10'], ['300']], [array_column($r->cuerpo['included']['boards'] ?? [], 'id'), array_column($r->cuerpo['included']['projects'] ?? [], 'id'),
    array_column($r->cuerpo['included']['xCards'] ?? [], 'cardId')], 'test_x_mis_tarjetas: included con boards, projects y xCards');
igual([], fx_llamar('GET', '/api/x/me/cards', 4)->cuerpo['items'] ?? null, 'test_x_mis_tarjetas: sin tarjetas, vacío');
// Una lista archivada por la interfaz (x_lista) no se ve en el tablero: sus tarjetas tampoco salen en Mis tarjetas.
fx_llamar('POST', '/api/x/lists/210/archive', 2);
igual(['300'], array_column(fx_llamar('GET', '/api/x/me/cards', 2)->cuerpo['items'] ?? [], 'id'), 'test_x_mis_tarjetas: sin las de una lista archivada (x_lista)');
fx_llamar('POST', '/api/x/lists/210/restore', 2);
igual(['300', '302'], array_column(fx_llamar('GET', '/api/x/me/cards', 2)->cuerpo['items'] ?? [], 'id'), 'test_x_mis_tarjetas: restaurada, vuelven');

// ---- test_x_cascada ----
fx_llamar('PATCH', '/api/x/cards/302', 2, ['startDate' => '2026-12-02T00:00:00.000Z']);
igual(1, $cuenta('x_tarjeta', 'card_id = 302'), 'test_x_cascada: hay x_tarjeta de la 302');
igual(200, fx_llamar('DELETE', '/api/cards/302', 2)->status, 'test_x_cascada: DELETE /api/cards/:id 200');
igual(0, $cuenta('x_tarjeta', 'card_id = 302'), 'test_x_cascada: borrar la card borra su x_tarjeta');

// ---- test_x_tarea_vence ----
$r = fx_llamar('PATCH', '/api/x/tasks/510', 2, ['dueDate' => '2026-12-05T15:00:00.000Z']);
igual([200, '510', '2026-12-05T15:00:00.000Z'], [$r->status, $r->cuerpo['item']['taskId'] ?? null, $r->cuerpo['item']['dueDate'] ?? null],
    'test_x_tarea_vence: PATCH dueDate');
igual(['510'], array_column(xb_extras()['xTasks'] ?? [], 'taskId'), 'test_x_tarea_vence: xTasks la trae');
igual(400, fx_llamar('PATCH', '/api/x/tasks/510', 2, [])->status, 'test_x_tarea_vence: dueDate es obligatorio');
$r = fx_llamar('PATCH', '/api/x/tasks/510', 2, ['dueDate' => null]);
igual([200, null, 0], [$r->status, xb_clave($r->cuerpo['item'], 'dueDate'), $cuenta('x_tarea')], 'test_x_tarea_vence: null la quita');

// ---- test_x_campo_tipo ----
$r = fx_llamar('PATCH', '/api/x/custom-fields/820', 2, ['type' => 'dropdown', 'options' => ['Alta', 'Baja']]);
igual([200, 'dropdown', ['Alta', 'Baja']], [$r->status, $r->cuerpo['item']['type'] ?? null, $r->cuerpo['item']['options'] ?? null],
    'test_x_campo_tipo: dropdown con opciones');
igual(['820'], array_column(xb_extras()['xCustomFields'] ?? [], 'customFieldId'), 'test_x_campo_tipo: xCustomFields lo trae');
igual(400, fx_llamar('PATCH', '/api/x/custom-fields/820', 2, ['type' => 'dropdown', 'options' => ['A', 'A']])->status,
    'test_x_campo_tipo: opciones repetidas 400');
$r = fx_llamar('PATCH', '/api/x/custom-fields/820', 2, ['type' => 'number', 'options' => ['x']]);
igual(['number', []], [$r->cuerpo['item']['type'] ?? null, $r->cuerpo['item']['options'] ?? null], 'test_x_campo_tipo: fuera de dropdown no guarda opciones');

// ---- test_x_fondo_y_votos ----
$r = fx_llamar('PATCH', '/api/x/boards/100', 2, ['background' => ['type' => 'gradient', 'value' => 'ocean-dive']]);
igual([200, ['type' => 'gradient', 'value' => 'ocean-dive', 'imageId' => null], 'disabled', null],
    [$r->status, $r->cuerpo['item']['background'] ?? null, $r->cuerpo['item']['voting'] ?? null, xb_clave($r->cuerpo['item'], 'emailAddress')],
    'test_x_fondo_y_votos: el editor pone un degradado');
igual(400, fx_llamar('PATCH', '/api/x/boards/100', 2, ['background' => ['type' => 'color', 'value' => '#ff0000']])->status,
    'test_x_fondo_y_votos: color fuera de la paleta 400');
igual(404, fx_llamar('PATCH', '/api/x/boards/100', 2, ['background' => ['type' => 'image', 'imageId' => '999']])->status,
    'test_x_fondo_y_votos: imagen de otro proyecto 404');
igual(403, fx_llamar('PATCH', '/api/x/boards/100', 2, ['voting' => 'members'])->status, 'test_x_fondo_y_votos: votos sólo el manager');
$r = fx_llamar('PATCH', '/api/x/boards/100', 1, ['voting' => 'members', 'background' => null]);
igual([200, 'members', null], [$r->status, $r->cuerpo['item']['voting'] ?? null, xb_clave($r->cuerpo['item'], 'background')],
    'test_x_fondo_y_votos: el manager editor activa votos y quita el fondo');
igual('members', xb_extras(3)['xBoards'][0]['voting'] ?? null, 'test_x_fondo_y_votos: GET /api/x/boards/:id trae el xBoard');
q("UPDATE x_tablero SET fondo_tipo = 'imagen', fondo_valor = NULL, fondo_imagen_id = NULL WHERE board_id = 100");
igual(null, xb_clave(xb_extras()['xBoards'][0] ?? [], 'background'), 'test_x_fondo_y_votos: imagen sin id (borrada) = sin fondo');

// ---- test_x_estrellas ----
$r1 = fx_llamar('PUT', '/api/x/boards/100/star', 3);
$r2 = fx_llamar('PUT', '/api/x/boards/100/star', 3);
igual([200, 200, 1], [$r1->status, $r2->status, $cuenta('x_estrella', 'user_id = 3')], 'test_x_estrellas: PUT dos veces es idempotente');
igual([['boardId' => '100', 'position' => 65536.0]], fx_llamar('GET', '/api/x/stars', 3)->cuerpo['items'] ?? null, 'test_x_estrellas: GET la trae');
igual(5.0, fx_llamar('PUT', '/api/x/boards/100/star', 3, ['position' => 5])->cuerpo['item']['position'] ?? null,
    'test_x_estrellas: PUT con position responde la nueva');
igual(5.0, (float)qv('SELECT posicion FROM x_estrella WHERE user_id = 3'), 'test_x_estrellas: PUT con position la mueve');
igual(404, fx_llamar('PUT', '/api/x/boards/100/star', 4)->status, 'test_x_estrellas: no se marca un tablero que no ve');
q('DELETE FROM board_membership WHERE id = 1003');
igual([], fx_llamar('GET', '/api/x/stars', 3)->cuerpo['items'] ?? null, 'test_x_estrellas: la de un tablero que ya no ve no aparece');
fx_membresia(1003, 100, 10, 3, 'viewer');
$r = fx_llamar('DELETE', '/api/x/boards/100/star', 3);
igual([200, ['boardId' => '100'], 0], [$r->status, $r->cuerpo['item'] ?? null, $cuenta('x_estrella')], 'test_x_estrellas: DELETE la quita');
igual(0, $cuenta('cambio', "evento LIKE 'xStar%'"), 'test_x_estrellas: las estrellas no van a /changes');

// ---- test_x_preferencias ----
igual(['theme' => 'system', 'emailNotifications' => 'instant'], fx_llamar('GET', '/api/x/me/preferences', 2)->cuerpo['item'] ?? null,
    'test_x_preferencias: sin fila, los valores por defecto');
$r = fx_llamar('PATCH', '/api/x/me/preferences', 2, ['theme' => 'dark', 'emailNotifications' => 'never']);
igual([200, ['theme' => 'dark', 'emailNotifications' => 'never']], [$r->status, $r->cuerpo['item'] ?? null], 'test_x_preferencias: PATCH guarda');
igual(['oscuro', 'nunca'], array_values(q1('SELECT tema, correo FROM x_preferencia WHERE user_id = 2')), 'test_x_preferencias: en la base, en español');
igual(400, fx_llamar('PATCH', '/api/x/me/preferences', 2, ['theme' => 'oscuro'])->status, 'test_x_preferencias: tema inválido 400');
igual(['oscuro', 'sistema'], [tema_de_usuario(['id' => 2]), tema_de_usuario(['id' => 3])], 'test_x_preferencias: la página toma el tema de x_preferencia');

// ---- test_x_invitar_nuevo ----
$usuariosAntes = $cuenta('user_account');
$r = fx_llamar('POST', '/api/x/invitations', 1, ['email' => 'Nueva.Persona@Ejemplo.com', 'name' => 'Nueva Persona', 'boardId' => '100', 'role' => 'viewer', 'canComment' => true]);
$nuevoId = $r->cuerpo['item']['userId'] ?? null;
igual([200, 'viewer', true, '100'], [$r->status, $r->cuerpo['item']['role'] ?? null, $r->cuerpo['item']['canComment'] ?? null, $r->cuerpo['item']['boardId'] ?? null],
    'test_x_invitar_nuevo: responde la membresía');
igual([$nuevoId], array_column($r->cuerpo['included']['users'] ?? [], 'id'), 'test_x_invitar_nuevo: included.users con el usuario');
$nu = q1('SELECT * FROM user_account WHERE id = ?', [$nuevoId]);
igual(['nueva.persona@ejemplo.com', 1, 'boardUser', null, 'Nueva Persona'], [$nu['email'] ?? null, (int)($nu['is_sso_user'] ?? -1), $nu['role'] ?? null,
    xb_clave($nu, 'password'), $nu['name'] ?? null], 'test_x_invitar_nuevo: crea user_account SSO, boardUser, sin password');
igual($usuariosAntes + 1, $cuenta('user_account'), 'test_x_invitar_nuevo: un usuario más');
igual(1, $cuenta('board_membership', 'board_id = 100 AND user_id = ?', [$nuevoId]), 'test_x_invitar_nuevo: con membresía');
igual(1, $cuenta('cambio', "evento = 'boardMembershipCreate' AND board_id = 100"), 'test_x_invitar_nuevo: la membresía emite su evento de Planka');
$vinculado = resolver_usuario_oidc('ithub', 'sub-n', ['email' => 'NUEVA.PERSONA@EJEMPLO.COM', 'email_verified' => true, 'name' => 'Nueva Persona',
    'roles' => ['usuario']]);
igual($nuevoId, (string)$vinculado['id'], 'test_x_invitar_nuevo: el primer ingreso por ITHub (email en mayúsculas) encuentra ese usuario');
$r = fx_llamar('POST', '/api/x/invitations', 1, ['email' => 'U4@X.COM', 'boardId' => '100', 'role' => 'editor']);
igual([200, '4', $usuariosAntes + 1], [$r->status, $r->cuerpo['item']['userId'] ?? null, $cuenta('user_account')],
    'test_x_invitar_nuevo: un correo que ya tiene cuenta usa esa cuenta');
igual(409, fx_llamar('POST', '/api/x/invitations', 1, ['email' => 'u4@x.com', 'boardId' => '100', 'role' => 'editor'])->status,
    'test_x_invitar_nuevo: ya es miembro -> 409');
igual(400, fx_llamar('POST', '/api/x/invitations', 1, ['email' => 'no-es-correo', 'boardId' => '100', 'role' => 'editor'])->status,
    'test_x_invitar_nuevo: correo inválido 400');

// ---- test_x_invitar_sin_permiso ----
$r = fx_llamar('POST', '/api/x/invitations', 2, ['email' => 'otra@ejemplo.com', 'boardId' => '100', 'role' => 'editor']);
igual([403, 'E_FORBIDDEN'], [$r->status, $r->cuerpo['code'] ?? null], 'test_x_invitar_sin_permiso: editor que no es manager 403');
q('DELETE FROM board_membership WHERE board_id = 100 AND user_id = 4');
igual(404, fx_llamar('POST', '/api/x/invitations', 4, ['email' => 'otra@ejemplo.com', 'boardId' => '100', 'role' => 'editor'])->status,
    'test_x_invitar_sin_permiso: quien no ve el board 404');
igual(0, $cuenta('user_account', "email = 'otra@ejemplo.com'"), 'test_x_invitar_sin_permiso: no creó el usuario');
$r = fx_llamar('POST', '/api/x/invitations', 4, ['email' => 'no-es-correo', 'boardId' => '100']);
igual(404, $r->status, 'test_x_invitar_sin_permiso: quien no ve el board recibe 404 aunque el resto del cuerpo sea inválido');
// Si la membresía falla, la cuenta recién creada no queda huérfana.
fx_llamar('GET', '/api/x/stars', 1);   // deja cargada la tabla de rutas y $_SERVER con la clave del usuario 1
foreach ($GLOBALS['_rutas'] as $i => $ruta) {
    if ($ruta[0] === 'POST' && $ruta[3] === '/api/boards/:boardId/board-memberships') {
        $GLOBALS['_rutas'][$i][2] = fn(array $p) => error_api(422, 'E_UNPROCESSABLE_ENTITY', 'Falla simulada');
    }
}
$GLOBALS['_cuerpo_request'] = ['email' => 'huerfana@ejemplo.com', 'boardId' => '100', 'role' => 'editor'];
$r = null;
try { api_x_invitar([]); } catch (RespuestaApi $x) { $r = $x; }
igual([422, 0, 0], [$r?->status, $cuenta('user_account', "email = 'huerfana@ejemplo.com'"), $cuenta('cambio', "evento = 'userCreate'
    AND datos LIKE '%huerfana%'")], 'test_x_invitar_sin_permiso: si la membresía falla, borra la cuenta nueva y no avisa userCreate');

// ---- test_api_interna ----
$u2 = q1('SELECT * FROM user_account WHERE id = 2');
$_SERVER = ['REQUEST_URI' => '/afuera', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '1.2.3.4'];
$_GET = ['x' => '1'];
$GLOBALS['_cuerpo_request'] = ['afuera' => true];
unset($GLOBALS['_usuario_forzado']);
$usoAntes = $cuenta('api_uso');
$r = api_interna('PATCH', '/api/cards/300', ['name' => 'X'], $u2);
igual([200, 'X', 'X'], [$r->status, $r->cuerpo['item']['name'] ?? null, qv('SELECT name FROM card WHERE id = 300')], 'test_api_interna: cambia el nombre');
igual(['/afuera', ['x' => '1'], ['afuera' => true]], [$_SERVER['REQUEST_URI'] ?? null, $_GET, $GLOBALS['_cuerpo_request'] ?? null],
    'test_api_interna: restaura $_SERVER, $_GET y el cuerpo');
ok(!array_key_exists('_usuario_forzado', $GLOBALS), 'test_api_interna: no deja el usuario forzado puesto');
igual($usoAntes, $cuenta('api_uso'), 'test_api_interna: no anota api_uso');
$acciones = $cuenta('action', "type = 'moveCard' AND card_id = 300");
$r = api_interna('PATCH', '/api/cards/300', ['listId' => '210', 'position' => 65536], $u2);
igual([200, $acciones + 1], [$r->status, $cuenta('action', "type = 'moveCard' AND card_id = 300")], 'test_api_interna: mover deja la action moveCard');
$u3 = q1('SELECT * FROM user_account WHERE id = 3');
$r = api_interna('PATCH', '/api/cards/300', ['name' => 'Y'], $u3);
igual([403, 'X'], [$r->status, qv('SELECT name FROM card WHERE id = 300')], 'test_api_interna: hereda los permisos (viewer 403)');
igual('/afuera', $_SERVER['REQUEST_URI'] ?? null, 'test_api_interna: restaura también tras un error');
$GLOBALS['_usuario_forzado'] = $u3;
api_interna('PATCH', '/api/cards/300', ['name' => 'Z'], $u2);
igual(['3', 'Z'], [(string)($GLOBALS['_usuario_forzado']['id'] ?? ''), qv('SELECT name FROM card WHERE id = 300')],
    'test_api_interna: anidada, vuelve a dejar el usuario forzado anterior');
unset($GLOBALS['_usuario_forzado']);
$e = null;
db()->beginTransaction();
try { api_interna('PATCH', '/api/cards/300', ['name' => 'W'], $u2); } catch (LogicException $x) { $e = $x; }
db()->rollBack();
ok($e instanceof LogicException, 'test_api_interna: dentro de una transacción tira LogicException');
$rutas = $GLOBALS['_rutas'];
rutas_limpiar();
$r = api_interna('GET', '/api/x/boards/100', null, $u2);
igual(200, $r->status, 'test_api_interna: sin tabla de rutas (cron) la carga');
$GLOBALS['_rutas'] = $rutas;
$e = null;
try { api_interna('GET', '/api/x/boards/no-es-id', null, ['id' => '2']); } catch (Throwable $x) { $e = $x; }
ok($e === null && !array_key_exists('_usuario_forzado', $GLOBALS), 'test_api_interna: un 400 vuelve como respuesta y no deja el forzado');

// ---- GET /api/x/boards ----
fx_proyecto(11, 'Proyecto compartido ajeno');   // sin dueño: el admin lo ve; nadie más
fx_board(110, 11, 'Tablero ajeno');
fx_llamar('PATCH', '/api/x/boards/100', 1, ['background' => ['type' => 'gradient', 'value' => 'ocean-dive']]);
$r = fx_llamar('GET', '/api/x/boards', 3);
igual([200, [['id' => '100', 'background' => ['type' => 'gradient', 'value' => 'ocean-dive', 'imageId' => null]]]],
    [$r->status, $r->cuerpo['items'] ?? null], 'test_x_tableros_index: el viewer ve su tablero, sólo id y background');
igual(['100'], array_column(fx_llamar('GET', '/api/x/boards', 2)->cuerpo['items'] ?? [], 'id'),
    'test_x_tableros_index: el editor no ve el tablero de otro proyecto');
igual([], fx_llamar('GET', '/api/x/boards', 4)->cuerpo['items'] ?? null, 'test_x_tableros_index: sin membresía no ve nada');
igual(['100', '110'], array_column(fx_llamar('GET', '/api/x/boards', 1)->cuerpo['items'] ?? [], 'id'),
    'test_x_tableros_index: el admin ve además el tablero del proyecto compartido (como puede_ver_board)');
igual(['id' => '110', 'background' => null], fx_llamar('GET', '/api/x/boards', 1)->cuerpo['items'][1] ?? 'x', 'test_x_tableros_index: sin fila x_tablero, background null');
fx_llamar('PATCH', '/api/x/boards/100', 1, ['background' => null]);

// ---- x_board_de ----
igual(['100', '100', '100', '100', null], [x_board_de('card', '300'), x_board_de('task', '510'), x_board_de('list', '210'),
    x_board_de('custom_field', '820'), x_board_de('card', '999')], 'x_board_de: card, task, list, custom_field e inexistente');

// ---- x_extras ----
x_extras_registrar('pruebaExtra', fn(string $b, array $u) => [['boardId' => $b, 'userId' => (string)$u['id']]]);
igual([['boardId' => '100', 'userId' => '2']], xb_extras()['pruebaExtra'] ?? null, 'x_extras: GET /api/x/boards/:id suma lo registrado');
unset($GLOBALS['_x_extras']['pruebaExtra']);

// ---- test_x_pref_correo_nunca: "nunca" apaga el correo de notificaciones y de recordatorios (ruling P6) ----
$correosA = fn(string $para) => (int)qv('SELECT COUNT(*) FROM correo_cola WHERE para = ?', [$para]);
$notificarA = function (int $usuario) {
    crear_notificacion(['userId' => (string)$usuario, 'creatorUser' => q1('SELECT * FROM user_account WHERE id = 1'),
        'type' => 'addMemberToCard', 'data' => ['user' => ['id' => (string)$usuario, 'name' => "Usuario $usuario"]]],
        q1('SELECT * FROM card WHERE id = 300'), q1('SELECT * FROM board WHERE id = 100'));
};
q('DELETE FROM correo_cola');
q('DELETE FROM x_preferencia WHERE user_id = 2');   // un test anterior lo dejó en nunca
$notificarA(2);
igual(1, $correosA('u2@x.com'), 'test_x_pref_correo_nunca: sin preferencia se encola el correo de la notificación');
fx_llamar('PATCH', '/api/x/me/preferences', 2, ['emailNotifications' => 'never']);
$notificarA(2);
igual(1, $correosA('u2@x.com'), 'test_x_pref_correo_nunca: con "nunca" la notificación no encola correo');
igual(2, $cuenta('notification', "user_id = 2 AND type = 'addMemberToCard'"), 'test_x_pref_correo_nunca: la notificación en la app sí se crea');
$notificarA(3);
igual(1, $correosA('u3@x.com'), 'test_x_pref_correo_nunca: no afecta a otra persona');
ok(correo_permitido('2') === false && correo_permitido('3') === true && correo_permitido('999') === true,
    'test_x_pref_correo_nunca: correo_permitido (sin fila: true)');
fx_llamar('PATCH', '/api/x/me/preferences', 2, ['emailNotifications' => 'instant']);
$notificarA(2);
igual(2, $correosA('u2@x.com'), 'test_x_pref_correo_nunca: con "instantaneo" vuelve a encolar');
// Recordatorio: la tarjeta 300 (miembro: usuario 2) vence en 5 horas.
$GLOBALS['_config_app']['correo'] = ['clave_app' => 'x', 'usuario' => 'a@x.com'];
$GLOBALS['_config_app']['recordatorios'] = ['horas_antes' => 24];
q('UPDATE card SET due_date = ? WHERE id = 300', [gmdate('Y-m-d H:i:s', time() + 5 * 3600) . '.000']);
q('DELETE FROM correo_cola'); q('DELETE FROM recordatorio_enviado');
fx_llamar('PATCH', '/api/x/me/preferences', 2, ['emailNotifications' => 'never']);
igual([0, 0], [encolar_recordatorios(), $correosA('u2@x.com')], 'test_x_pref_correo_nunca: con "nunca" no hay recordatorio');
fx_llamar('PATCH', '/api/x/me/preferences', 2, ['emailNotifications' => 'instant']);
igual([1, 1], [encolar_recordatorios(), $correosA('u2@x.com')], 'test_x_pref_correo_nunca: con "instantaneo" sí');
q('UPDATE card SET due_date = NULL WHERE id = 300');
unset($GLOBALS['_config_app']['correo'], $GLOBALS['_config_app']['recordatorios']);

$_SERVER = []; $_GET = []; $GLOBALS['_cuerpo_request'] = null;
unset($GLOBALS['_config_app']);
