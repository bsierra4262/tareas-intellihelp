<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/cron.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Task 24: automatización (reglas, botones, programados y vencimientos) — /api/x/boards/:id/rules, /api/x/rules/*,
//  el motor (x_evento -> automatizacion_procesar) y la tarea 'automatizacion' del cron.
// ============================================================

$DATOS_AU = sys_get_temp_dir() . '/tareas_test_automatizacion_' . getmypid();
@mkdir($DATOS_AU, 0777, true);
$GLOBALS['_config_app'] = ['base_url' => 'https://tareas.test', 'secret_key' => 'clave-secreta-de-prueba', 'datos_dir' => $DATOS_AU];
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
$fecha = '2026-01-01 10:00:00.000';
$ART = new DateTimeZone('America/Argentina/Buenos_Aires');
$UTC = new DateTimeZone('UTC');

fx_usuario(1, 'admin');        // manager del proyecto 10 y editor del board 100
fx_usuario(2, 'boardUser');    // editor del board 100
fx_usuario(3, 'boardUser');    // viewer del board 100
fx_usuario(4, 'boardUser');    // sin membresía
fx_proyecto(10, 'Proyecto');
fx_manager(20, 10, 1);
fx_board(100, 10, 'Tablero');
fx_board(101, 10, 'Otro');
fx_membresia(1001, 100, 10, 1, 'editor');
fx_membresia(1002, 100, 10, 2, 'editor');
fx_membresia(1003, 100, 10, 3, 'viewer');
fx_membresia(1011, 101, 10, 1, 'editor');
fx_lista(200, 100, 'active', 65536, 'Hacer');
fx_lista(201, 100, 'active', 131072, 'Hecho');
fx_lista(202, 100, 'active', 196608, 'X');
fx_lista(203, 100, 'active', 262144, 'Y');
fx_lista(204, 100, 'archive', null, null);
fx_lista(205, 100, 'trash', null, null);
fx_lista(290, 101, 'active', 65536, 'Ajena');
fx_insertar('label', ['id' => 400, 'board_id' => 100, 'position' => 65536, 'name' => 'Urgente', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_insertar('label', ['id' => 490, 'board_id' => 101, 'position' => 65536, 'name' => 'Ajena', 'color' => 'berry-red', 'created_at' => $fecha]);
fx_card(300, 100, 200, 'Tarjeta 300', 65536, 1);
q('UPDATE card SET due_date = ?, is_due_completed = 0 WHERE id = 300', ['2026-12-10 12:00:00.000']);

/** Crea una regla por la API como $usuario y devuelve su id (o la respuesta si no es 200). */
$crear = function (array $cuerpo, int $usuario = 2, int $board = 100) {
    $r = fx_llamar('POST', "/api/x/boards/$board/rules", $usuario, $cuerpo);
    return $r->status === 200 ? (string)$r->cuerpo['item']['id'] : $r;
};
$desactivar_todo = fn() => q('UPDATE x_regla SET activa = 0');

// ---- test_regla_mover_a_hecho ----
$idHecho = $crear(['type' => 'regla', 'name' => 'Entra en Hecho', 'trigger' => ['evento' => 'tarjeta_movida', 'listId' => '201'],
    'actions' => [['tipo' => 'marcar_hecho', 'valor' => true], ['tipo' => 'comentar', 'texto' => 'Lista: {tarjeta} ({actor})']]]);
ok(is_string($idHecho), 'test_regla_mover_a_hecho: el editor crea la regla');
$r = fx_llamar('GET', '/api/x/boards/100/rules', 3);
igual([200, ['regla'], [true]], [$r->status, array_column($r->cuerpo['items'] ?? [], 'type'), array_column($r->cuerpo['items'] ?? [], 'isActive')],
    'test_regla_mover_a_hecho: el viewer ve las reglas del tablero');
igual('2', $r->cuerpo['items'][0]['creatorUserId'] ?? null, 'test_regla_mover_a_hecho: el creador queda anotado');
igual('Usuario 2', $r->cuerpo['items'][0]['creatorUserName'] ?? null, 'test_regla_mover_a_hecho: con su nombre (la interfaz muestra "corre como")');
igual('Usuario 2', fx_llamar('PATCH', "/api/x/rules/$idHecho", 2, ['name' => 'Entra en Hecho'])->cuerpo['item']['creatorUserName'] ?? null,
    'test_regla_mover_a_hecho: el nombre del creador también en {item}');
$r = fx_llamar('PATCH', '/api/cards/300', 1, ['listId' => '201', 'position' => 65536]);
igual(200, $r->status, 'test_regla_mover_a_hecho: mover la tarjeta responde 200');
igual(1, $cuenta('x_evento', "tipo = 'tarjeta_movida' AND procesado_at IS NULL"), 'test_regla_mover_a_hecho: el movimiento dejó un evento pendiente');
igual(3, automatizacion_procesar(), 'test_regla_mover_a_hecho: procesa el movimiento y los 2 eventos que generan sus acciones');
igual(1, (int)qv('SELECT is_due_completed FROM card WHERE id = 300'), 'test_regla_mover_a_hecho: la tarjeta quedó hecha');
igual(['Lista: Tarjeta 300 (Usuario 1)'], array_column(q('SELECT text FROM comment WHERE card_id = 300')->fetchAll(), 'text'),
    'test_regla_mover_a_hecho: comentario nuevo con las variables reemplazadas');
igual('2', (string)qv('SELECT user_id FROM comment WHERE card_id = 300'), 'test_regla_mover_a_hecho: el comentario es del creador de la regla');
igual(['ok'], array_column(q('SELECT estado FROM x_regla_ejecucion WHERE regla_id = ?', [$idHecho])->fetchAll(), 'estado'),
    'test_regla_mover_a_hecho: una ejecución ok');
igual(0, $cuenta('x_evento', 'procesado_at IS NULL'), 'test_regla_mover_a_hecho: no quedan eventos pendientes');
$r = fx_llamar('GET', "/api/x/rules/$idHecho/runs", 3);
igual([200, 'ok', '300'], [$r->status, $r->cuerpo['items'][0]['status'] ?? null, $r->cuerpo['items'][0]['cardId'] ?? null],
    'test_regla_mover_a_hecho: GET runs muestra la ejecución');
ok(qv('SELECT ultima_corrida_at FROM x_regla WHERE id = ?', [$idHecho]) !== null, 'test_regla_mover_a_hecho: anota la última corrida');
igual(2, $cuenta('cambio', "evento = 'xRuleUpdate'"), 'test_regla_mover_a_hecho: crear y editar la regla emiten xRuleUpdate (sólo /changes)');

// Sin reglas que escuchen, no se encola nada.
$desactivar_todo();
fx_llamar('PATCH', '/api/cards/300', 1, ['listId' => '200', 'position' => 65536]);
igual(0, $cuenta('x_evento', 'procesado_at IS NULL'), 'test_x_evento_sin_reglas: un tablero sin reglas activas no encola eventos');

// ---- test_regla_bucle_corta ----
fx_card(301, 100, 200, 'Bucle', 131072, 1);
$a = $crear(['type' => 'regla', 'name' => 'A', 'trigger' => ['evento' => 'tarjeta_movida', 'listId' => '202'],
    'actions' => [['tipo' => 'mover', 'listId' => '203', 'arriba' => true]]]);
$b = $crear(['type' => 'regla', 'name' => 'B', 'trigger' => ['evento' => 'tarjeta_movida', 'listId' => '203'],
    'actions' => [['tipo' => 'mover', 'listId' => '202', 'arriba' => false]]]);
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '202', 'position' => 65536]);
automatizacion_procesar();
igual(3, $cuenta('action', "card_id = 301 AND type = 'moveCard'"), 'test_regla_bucle_corta: exactamente 3 movimientos');
igual(1, $cuenta('x_regla_ejecucion', "estado = 'omitida' AND regla_id IN (?, ?)", [$a, $b]), 'test_regla_bucle_corta: una ejecución omitida');
igual(0, $cuenta('x_evento', 'profundidad >= 3'), 'test_regla_bucle_corta: ningún evento con profundidad >= 3');
igual(0, $cuenta('x_evento', 'procesado_at IS NULL'), 'test_regla_bucle_corta: el proceso terminó');
igual(0, (int)($GLOBALS['_profundidad_x'] ?? 0), 'test_regla_bucle_corta: la profundidad vuelve a 0');

// ---- límite de corridas por minuto ----
$desactivar_todo();
q('UPDATE x_regla SET activa = 1 WHERE id = ?', [$a]);
for ($i = 0; $i < X_REGLA_MAX_POR_MINUTO; $i++) {
    q("INSERT INTO x_regla_ejecucion (regla_id, card_id, estado, detalle, created_at) VALUES (?, NULL, 'ok', '', UTC_TIMESTAMP(3))", [$a]);
}
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '200', 'position' => 65536]);
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '202', 'position' => 65536]);
automatizacion_procesar();
igual('202', (string)qv('SELECT list_id FROM card WHERE id = 301'), 'test_regla_limite_minuto: pasado el límite la regla no actúa');
igual(1, $cuenta('x_regla_ejecucion', "regla_id = ? AND estado = 'omitida' AND detalle LIKE '%minuto%'", [$a]),
    'test_regla_limite_minuto: queda una ejecución omitida por el límite');
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '200', 'position' => 65536]);
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '202', 'position' => 65536]);
automatizacion_procesar();
igual(1, $cuenta('x_regla_ejecucion', "regla_id = ? AND estado = 'omitida' AND detalle LIKE '%minuto%'", [$a]),
    'test_regla_limite_minuto: otra omisión en el mismo minuto no anota otra fila');
// Límite del tablero: muchas corridas de otras reglas del mismo tablero también frenan a esta.
q("DELETE FROM x_regla_ejecucion WHERE regla_id = ?", [$a]);
for ($i = 0; $i < X_TABLERO_MAX_POR_MINUTO; $i++) {
    q("INSERT INTO x_regla_ejecucion (regla_id, card_id, estado, detalle, created_at) VALUES (?, NULL, 'ok', '', UTC_TIMESTAMP(3))", [$b]);
}
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '200', 'position' => 65536]);
fx_llamar('PATCH', '/api/cards/301', 1, ['listId' => '202', 'position' => 65536]);
automatizacion_procesar();
igual(['202', 1], [(string)qv('SELECT list_id FROM card WHERE id = 301'),
    $cuenta('x_regla_ejecucion', "regla_id = ? AND estado = 'omitida' AND detalle LIKE '%tablero%'", [$a])],
    'test_regla_limite_tablero: pasado el límite del tablero la regla no actúa y queda una omitida');
q("DELETE FROM x_regla_ejecucion WHERE regla_id IN (?, ?) AND detalle = ''", [$a, $b]);

// ---- test_regla_creador_sin_permiso ----
$desactivar_todo();
$c = $crear(['type' => 'regla', 'name' => 'Etiquetar nuevas', 'trigger' => ['evento' => 'tarjeta_creada', 'listId' => '200'],
    'actions' => [['tipo' => 'agregar_etiqueta', 'labelId' => '400']]]);
q('DELETE FROM board_membership WHERE id = 1002');   // al creador (2) le sacan la membresía
$r = fx_llamar('POST', '/api/lists/200/cards', 1, ['type' => 'project', 'position' => 65536, 'name' => 'Nueva']);
igual(200, $r->status, 'test_regla_creador_sin_permiso: crear la tarjeta responde 200');
$nueva = (string)$r->cuerpo['item']['id'];
automatizacion_procesar();
$ej = q1('SELECT estado, detalle FROM x_regla_ejecucion WHERE regla_id = ?', [$c]);
igual(['error', 'El creador de la regla ya no tiene permiso'], [$ej['estado'] ?? null, $ej['detalle'] ?? null],
    'test_regla_creador_sin_permiso: ejecución con error');
igual(0, (int)qv('SELECT activa FROM x_regla WHERE id = ?', [$c]), 'test_regla_creador_sin_permiso: la regla se desactivó');
igual(0, $cuenta('card_label', 'card_id = ?', [$nueva]), 'test_regla_creador_sin_permiso: no actuó');
$r = fx_llamar('PATCH', "/api/x/rules/$c", 1, ['isActive' => true]);
igual([200, true, '1'], [$r->status, $r->cuerpo['item']['isActive'] ?? null, $r->cuerpo['item']['creatorUserId'] ?? null],
    'test_regla_creador_sin_permiso: otro editor la reactiva y, como el creador ya no puede editar, pasa a ser el creador');
fx_membresia(1002, 100, 10, 2, 'editor');

// ---- test_regla_patch_creador (Task 25): pausar, reactivar o renombrar no cambia de creador; cambiar lo que hace, sí ----
$d = $crear(['type' => 'regla', 'name' => 'De Brian', 'trigger' => ['evento' => 'tarjeta_creada'],
    'actions' => [['tipo' => 'agregar_etiqueta', 'labelId' => '400']]], 1);
$creadorDe = fn() => (string)qv('SELECT creador_user_id FROM x_regla WHERE id = ?', [$d]);
$r = fx_llamar('PATCH', "/api/x/rules/$d", 2, ['isActive' => false]);
igual([200, false, '1', '1'], [$r->status, $r->cuerpo['item']['isActive'] ?? null, $r->cuerpo['item']['creatorUserId'] ?? null, $creadorDe()],
    'test_regla_patch_creador: el editor 2 pausa la regla de 1 y el creador sigue siendo 1');
$r = fx_llamar('PATCH', "/api/x/rules/$d", 2, ['isActive' => true, 'name' => 'Renombrada']);
igual([200, 'Renombrada', '1'], [$r->status, $r->cuerpo['item']['name'] ?? null, $creadorDe()],
    'test_regla_patch_creador: reactivar y renombrar tampoco cambian el creador (1 sigue pudiendo editar)');
$r = fx_llamar('PATCH', "/api/x/rules/$d", 2, ['actions' => [['tipo' => 'archivar']]]);
igual([200, '2'], [$r->status, $creadorDe()], 'test_regla_patch_creador: cambiar las acciones lo hace creador al que edita');
$r = fx_llamar('PATCH', "/api/x/rules/$d", 2, []);
igual(200, $r->status, 'test_regla_patch_creador: PATCH vacío responde la regla sin cambios');
q('DELETE FROM x_regla WHERE id = ?', [$d]);

// ---- más eventos: etiqueta, comentario con texto, vencimiento hecho, miembro, checklist completa ----
$desactivar_todo();
fx_card(302, 100, 200, 'Eventos', 196608, 1);
q('UPDATE card SET due_date = ?, is_due_completed = 0 WHERE id = 302', ['2026-12-10 12:00:00.000']);
fx_insertar('task_list', ['id' => 500, 'card_id' => 302, 'position' => 65536, 'name' => 'Pasos', 'show_on_front_of_card' => 1,
    'hide_completed_tasks' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 510, 'task_list_id' => 500, 'position' => 65536, 'name' => 'Uno', 'is_completed' => 0, 'created_at' => $fecha]);
fx_insertar('task', ['id' => 511, 'task_list_id' => 500, 'position' => 131072, 'name' => 'Dos', 'is_completed' => 0, 'created_at' => $fecha]);
$ev = [];
foreach ([
    'etiqueta' => [['evento' => 'etiqueta_agregada', 'labelId' => '400'], 'por etiqueta'],
    'comentario' => [['evento' => 'comentario', 'contiene' => 'urgente'], 'por comentario'],
    'hecho' => [['evento' => 'vencimiento_hecho', 'valor' => true], 'por hecho'],
    'miembro' => [['evento' => 'miembro_agregado', 'userId' => '@actor'], 'por miembro'],
    'checklist' => [['evento' => 'checklist_completa'], 'por checklist'],
    'porMi' => [['evento' => 'comentario', 'porMi' => true], 'por mi'],
] as $k => [$disp, $texto]) {
    $ev[$k] = $crear(['type' => 'regla', 'name' => $k, 'trigger' => $disp, 'actions' => [['tipo' => 'comentar', 'texto' => $texto]]]);
}
$comentarios302 = fn() => array_column(q("SELECT text FROM comment WHERE card_id = 302 AND text LIKE 'por %' ORDER BY id")->fetchAll(), 'text');
fx_llamar('POST', '/api/cards/302/card-labels', 1, ['labelId' => '400']);
fx_llamar('POST', '/api/cards/302/comments', 1, ['text' => 'Esto es URGENTE']);
fx_llamar('POST', '/api/cards/302/comments', 1, ['text' => 'nada que ver']);
fx_llamar('PATCH', '/api/cards/302', 1, ['isDueCompleted' => true]);
fx_llamar('POST', '/api/cards/302/card-memberships', 1, ['userId' => '1']);
fx_llamar('POST', '/api/cards/302/card-memberships', 1, ['userId' => '3']);   // no es el actor: no calza '@actor'
fx_llamar('PATCH', '/api/tasks/510', 1, ['isCompleted' => true]);              // falta una: no completa
fx_llamar('PATCH', '/api/tasks/511', 1, ['isCompleted' => true]);
automatizacion_procesar();
$vistos = $comentarios302();
sort($vistos);
// porMi calza sólo lo que hace el creador (2). Los comentarios de las reglas los hace él: cada uno de los 5 comentarios de
// profundidad 1 dispara un 'por mi' (profundidad 2), y los 'por mi' ya no disparan nada (la cadena corta en 3).
igual(['por checklist', 'por comentario', 'por etiqueta', 'por hecho', 'por mi', 'por mi', 'por mi', 'por mi', 'por mi', 'por miembro'],
    $vistos, 'test_eventos_varios: cada disparador corre una vez con su filtro (porMi calza los comentarios del creador)');

// ---- test_boton_tarjeta ----
$desactivar_todo();
fx_card(303, 100, 200, 'Botón', 262144, 1);
$bt = $crear(['type' => 'boton_tarjeta', 'name' => 'Urgente', 'trigger' => ['icono' => 'flag'],
    'actions' => [['tipo' => 'agregar_etiqueta', 'labelId' => '400'], ['tipo' => 'agregar_miembro', 'userId' => '@actor']]], 1);
$r = fx_llamar('POST', "/api/x/rules/$bt/run", 2, ['cardId' => '303']);
igual([200, 'ok'], [$r->status, $r->cuerpo['item']['status'] ?? null], 'test_boton_tarjeta: correr el botón responde la ejecución ok');
igual(1, $cuenta('card_label', 'card_id = 303 AND label_id = 400'), 'test_boton_tarjeta: agregó la etiqueta');
igual(['2'], array_map('strval', array_column(q('SELECT user_id FROM card_membership WHERE card_id = 303')->fetchAll(), 'user_id')),
    'test_boton_tarjeta: @actor es quien apretó el botón');
$r = fx_llamar('POST', "/api/x/rules/$bt/run", 2, ['cardId' => '303']);
igual([200, 'ok'], [$r->status, $r->cuerpo['item']['status'] ?? null], 'test_boton_tarjeta: apretarlo de nuevo no falla (ya tenía la etiqueta)');
igual(403, fx_llamar('POST', "/api/x/rules/$bt/run", 3, ['cardId' => '303'])->status, 'test_boton_tarjeta: el viewer no lo usa (403)');
igual(404, fx_llamar('POST', "/api/x/rules/$bt/run", 4, ['cardId' => '303'])->status, 'test_boton_tarjeta: quien no es miembro recibe 404');
igual(404, fx_llamar('POST', "/api/x/rules/$bt/run", 1, ['cardId' => '999'])->status, 'test_boton_tarjeta: tarjeta inexistente 404');
igual(422, fx_llamar('POST', "/api/x/rules/$idHecho/run", 1, ['cardId' => '303'])->status, 'test_boton_tarjeta: una regla no se corre a mano (422)');
$bb = $crear(['type' => 'boton_tablero', 'name' => 'Nueva tarea', 'trigger' => [],
    'actions' => [['tipo' => 'crear_tarjeta', 'listId' => '200', 'nombre' => 'Creada {fecha}'], ['tipo' => 'ordenar_lista', 'listId' => '200', 'fieldName' => 'name', 'order' => 'asc']]], 1);
$r = fx_llamar('POST', "/api/x/rules/$bb/run", 1);
igual([200, 'ok'], [$r->status, $r->cuerpo['item']['status'] ?? null], 'test_boton_tablero: corre sin tarjeta');
igual(1, $cuenta('card', "list_id = 200 AND name LIKE 'Creada %'"), 'test_boton_tablero: creó la tarjeta');

// ---- test_programado ----
$lunes = new DateTimeImmutable('2026-12-07 09:00:30', $ART);   // lunes
$semanal = ['frecuencia' => 'semanal', 'hora' => '09:00', 'dias' => [1]];
igual(true, toca_programado($semanal, new DateTimeImmutable('2026-11-30 09:00:00', $ART), $lunes->setTimezone($UTC)),
    'test_programado: semanal el lunes 09:00:30 con la última el lunes pasado');
igual(false, toca_programado($semanal, new DateTimeImmutable('2026-11-30 09:00:00', $ART), new DateTimeImmutable('2026-12-07 08:59:00', $ART)),
    'test_programado: a las 08:59 no');
igual(false, toca_programado($semanal, new DateTimeImmutable('2026-12-07 09:00:05', $ART), $lunes), 'test_programado: ya corrida hoy no');
igual(false, toca_programado($semanal, null, new DateTimeImmutable('2026-12-08 09:00:30', $ART)), 'test_programado: martes no');
$mensual = ['frecuencia' => 'mensual', 'hora' => '08:00', 'dia' => 31];
igual(true, toca_programado($mensual, new DateTimeImmutable('2027-01-31 08:00:00', $ART), new DateTimeImmutable('2027-02-28 08:00:10', $ART)),
    'test_programado: mensual día 31 en febrero corre el 28');
igual(false, toca_programado($mensual, new DateTimeImmutable('2027-01-31 08:00:00', $ART), new DateTimeImmutable('2027-02-27 08:00:10', $ART)),
    'test_programado: y no el 27');
igual(true, toca_programado(['frecuencia' => 'diaria', 'hora' => '00:00'], null, new DateTimeImmutable('2026-12-08 00:20:00', $ART)),
    'test_programado: diaria sin corrida previa, dentro de la hora');
igual(false, toca_programado(['frecuencia' => 'diaria', 'hora' => '00:00'], null, new DateTimeImmutable('2026-12-08 05:00:00', $ART)),
    'test_programado: pasada la ventana no se pone al día');

// Programado por el cron: corre una vez.
$desactivar_todo();
$prog = $crear(['type' => 'programado', 'name' => 'Diario', 'trigger' => ['frecuencia' => 'diaria', 'hora' => '09:00'],
    'actions' => [['tipo' => 'crear_tarjeta', 'listId' => '202', 'nombre' => 'Parte diario']]]);
$nueveYMedia = new DateTimeImmutable('2026-12-08 09:00:40', $ART);
automatizacion_cron($nueveYMedia->setTimezone($UTC));
automatizacion_cron($nueveYMedia->modify('+1 minute')->setTimezone($UTC));
igual(1, $cuenta('card', "list_id = 202 AND name = 'Parte diario'"), 'test_programado_cron: crea la tarjeta una sola vez');

// ---- test_vencimiento_una_vez ----
$desactivar_todo();
fx_card(304, 100, 200, 'Vence', 327680, 1);
$ahora = new DateTimeImmutable('now', $UTC);
q('UPDATE card SET due_date = ?, is_due_completed = 0 WHERE id = 304', [$ahora->modify('+12 hours')->format('Y-m-d H:i:s.v')]);
$ve = $crear(['type' => 'vencimiento', 'name' => 'Un día antes', 'trigger' => ['cuando' => 'antes', 'cantidad' => 1, 'unidad' => 'dias'],
    'actions' => [['tipo' => 'comentar', 'texto' => 'Vence pronto']]]);
$avisos = fn() => $cuenta('comment', "card_id = 304 AND text = 'Vence pronto'");
$r = cron_correr($ahora, 'automatizacion');
ok(($r['automatizacion'] ?? -1) >= 1, 'test_vencimiento_una_vez: la tarea automatizacion del cron corre');
igual(1, $avisos(), 'test_vencimiento_una_vez: corre una vez');
igual(0, $cuenta('comment', "card_id IN (300, 301, 302, 303) AND text = 'Vence pronto'"), 'test_vencimiento_una_vez: sólo la que vence en el plazo');
cron_correr($ahora->modify('+1 minute'), 'automatizacion');
igual(1, $avisos(), 'test_vencimiento_una_vez: correr el cron otra vez no repite');
q('UPDATE card SET due_date = ? WHERE id = 304', [$ahora->modify('+13 hours')->format('Y-m-d H:i:s.v')]);
cron_correr($ahora->modify('+2 minutes'), 'automatizacion');
igual(2, $avisos(), 'test_vencimiento_una_vez: si cambia dueDate, vuelve a correr');
q('UPDATE card SET due_date = ?, is_due_completed = 1 WHERE id = 304', [$ahora->modify('+14 hours')->format('Y-m-d H:i:s.v')]);
cron_correr($ahora->modify('+3 minutes'), 'automatizacion');
igual(2, $avisos(), 'test_vencimiento_una_vez: una tarjeta ya hecha no avisa');

// ---- test_vencimiento_cero: "0 horas antes" corre al vencer (como "0 después"), una sola vez ----
$desactivar_todo();
q('UPDATE card SET due_date = ?, is_due_completed = 0 WHERE id = 304', [$ahora->modify('+1 hour')->format('Y-m-d H:i:s.v')]);
$v0 = $crear(['type' => 'vencimiento', 'name' => 'Al vencer', 'trigger' => ['cuando' => 'antes', 'cantidad' => 0, 'unidad' => 'horas'],
    'actions' => [['tipo' => 'comentar', 'texto' => 'Venció ahora']]]);
$alVencer = fn() => $cuenta('comment', "card_id = 304 AND text = 'Venció ahora'");
automatizacion_cron($ahora);
igual(0, $alVencer(), 'test_vencimiento_cero: antes de la fecha no corre');
automatizacion_cron($ahora->modify('+61 minutes'));
igual(1, $alVencer(), 'test_vencimiento_cero: llegada la fecha corre');
automatizacion_cron($ahora->modify('+62 minutes'));
igual(1, $alVencer(), 'test_vencimiento_cero: y no repite');
q('UPDATE x_regla SET activa = 0 WHERE id = ?', [$v0]);

// ---- test_regla_json_invalido ----
$base = ['type' => 'regla', 'name' => 'Mala', 'trigger' => ['evento' => 'tarjeta_movida', 'listId' => '201'], 'actions' => [['tipo' => 'archivar']]];
$malos = [
    'listId de otro tablero' => ['trigger' => ['evento' => 'tarjeta_movida', 'listId' => '290']],
    'acción con lista de otro tablero' => ['actions' => [['tipo' => 'mover', 'listId' => '290', 'arriba' => true]]],
    'etiqueta de otro tablero' => ['actions' => [['tipo' => 'agregar_etiqueta', 'labelId' => '490']]],
    'usuario que no es miembro' => ['actions' => [['tipo' => 'agregar_miembro', 'userId' => '4']]],
    'evento desconocido' => ['trigger' => ['evento' => 'tarjeta_borrada']],
    'evento array' => ['trigger' => ['evento' => []]],
    'evento número' => ['trigger' => ['evento' => 1.5]],
    'evento objeto' => ['trigger' => ['evento' => ['a' => 1]]],
    'contiene array' => ['trigger' => ['evento' => 'comentario', 'contiene' => ['a']]],
    'listId array' => ['trigger' => ['evento' => 'tarjeta_movida', 'listId' => ['201']]],
    'frecuencia array' => ['type' => 'programado', 'trigger' => ['frecuencia' => ['diaria'], 'hora' => '09:00'], 'actions' => [['tipo' => 'ordenar_lista', 'listId' => '200', 'fieldName' => 'name']]],
    'días anidados' => ['type' => 'programado', 'trigger' => ['frecuencia' => 'semanal', 'hora' => '09:00', 'dias' => [[1]]], 'actions' => [['tipo' => 'ordenar_lista', 'listId' => '200', 'fieldName' => 'name']]],
    'tipo de acción array' => ['actions' => [['tipo' => ['archivar']]]],
    'items con array' => ['actions' => [['tipo' => 'agregar_checklist', 'nombre' => 'c', 'items' => [['x']]]]],
    'icono número' => ['type' => 'boton_tarjeta', 'trigger' => ['icono' => 5]],
    'clave de más en el disparador' => ['trigger' => ['evento' => 'tarjeta_movida', 'otra' => 1]],
    'filtro que no va con el evento' => ['trigger' => ['evento' => 'comentario', 'labelId' => '400']],
    'acción desconocida' => ['actions' => [['tipo' => 'borrar_todo']]],
    'clave de más en la acción' => ['actions' => [['tipo' => 'archivar', 'x' => 1]]],
    'sin acciones' => ['actions' => []],
    'más de 10 acciones' => ['actions' => array_fill(0, 11, ['tipo' => 'seguir'])],
    'mover a la papelera' => ['actions' => [['tipo' => 'mover', 'listId' => '205', 'arriba' => true]]],
    'tipo desconocido' => ['type' => 'otro'],
    'nombre vacío' => ['name' => ''],
    'acción de tarjeta en botón de tablero' => ['type' => 'boton_tablero', 'trigger' => [], 'actions' => [['tipo' => 'archivar']]],
    'semanal sin días' => ['type' => 'programado', 'trigger' => ['frecuencia' => 'semanal', 'hora' => '09:00'], 'actions' => [['tipo' => 'ordenar_lista', 'listId' => '200', 'fieldName' => 'name']]],
    'hora inválida' => ['type' => 'programado', 'trigger' => ['frecuencia' => 'diaria', 'hora' => '25:00'], 'actions' => [['tipo' => 'ordenar_lista', 'listId' => '200', 'fieldName' => 'name']]],
    'vencimiento sin unidad' => ['type' => 'vencimiento', 'trigger' => ['cuando' => 'antes', 'cantidad' => 1]],
    'acciones no es lista' => ['actions' => ['tipo' => 'archivar']],
];
$noDieron400 = [];
foreach ($malos as $que => $cambio) {
    $r = $crear(array_merge($base, $cambio));
    if (!($r instanceof RespuestaApi) || $r->status !== 400) { $noDieron400[] = $que . ' -> ' . ($r instanceof RespuestaApi ? $r->status : 200); }
}
igual([], $noDieron400, 'test_regla_json_invalido: cada JSON inválido da 400');
$r = $crear($base);
ok(is_string($r), 'test_regla_json_invalido: control, la base es válida');
$r = fx_llamar('PATCH', "/api/x/rules/$r", 2, ['trigger' => ['evento' => 'tarjeta_movida', 'listId' => '290']]);
igual(400, $r->status, 'test_regla_json_invalido: también al editar');

// ---- permisos de la API ----
$r = fx_llamar('POST', '/api/x/boards/100/rules', 3, $base);
igual(403, $r->status, 'test_reglas_permisos: el viewer no crea (403)');
igual(404, fx_llamar('GET', '/api/x/boards/100/rules', 4)->status, 'test_reglas_permisos: el no miembro no ve (404)');
igual(404, fx_llamar('DELETE', "/api/x/rules/$idHecho", 4)->status, 'test_reglas_permisos: el no miembro no borra (404)');
igual(403, fx_llamar('DELETE', "/api/x/rules/$idHecho", 3)->status, 'test_reglas_permisos: el viewer no borra (403)');
$r = fx_llamar('DELETE', "/api/x/rules/$idHecho", 1);
igual([200, 0], [$r->status, $cuenta('x_regla', 'id = ?', [$idHecho])], 'test_reglas_permisos: el editor borra');
igual(1, $cuenta('cambio', "evento = 'xRuleDelete'"), 'test_reglas_permisos: borrar emite xRuleDelete');
igual(0, $cuenta('webhook_envio', "cuerpo LIKE '%xRule%'"), 'test_reglas_permisos: los eventos x* no van a webhooks');

// ---- la automatización nunca rompe el request ----
$idx = (string)file_get_contents(__DIR__ . '/../app/web/index.php');
ok(preg_match('/try\s*\{\s*if \(function_exists\(\'x_procesar_al_terminar\'\)\) \{ x_procesar_al_terminar\(\); \}\s*\}\s*catch \(Throwable/', $idx) === 1,
    'test_procesar_al_terminar: index.php llama a x_procesar_al_terminar() dentro de try/catch');
$GLOBALS['_x_eventos_request'] = 0;
x_procesar_al_terminar();   // sin eventos en el request no hace nada (ni corta la salida)
ok(true, 'test_procesar_al_terminar: sin eventos no hace nada');
$desactivar_todo();
q('UPDATE x_regla SET activa = 1 WHERE id = ?', [$c]);   // tarjeta_creada en 200 -> etiqueta
$r = fx_llamar('POST', '/api/lists/200/cards', 1, ['type' => 'project', 'position' => 65536, 'name' => 'Para el cron']);
$paraCron = (string)$r->cuerpo['item']['id'];
x_procesar_al_terminar('');   // el servidor no puede cortar la conexión: no demora la respuesta
igual([1, 0], [$cuenta('x_evento', 'procesado_at IS NULL'), $cuenta('card_label', 'card_id = ?', [$paraCron])],
    'test_procesar_al_terminar: sin finish_request deja los eventos para el cron');
function au_cortar_conexion(): void { $GLOBALS['_au_cortada'] = true; }
$GLOBALS['_x_eventos_request'] = 1;
x_procesar_al_terminar('au_cortar_conexion');
igual([true, 0, 1], [$GLOBALS['_au_cortada'] ?? false, $cuenta('x_evento', 'procesado_at IS NULL'), $cuenta('card_label', 'card_id = ?', [$paraCron])],
    'test_procesar_al_terminar: con finish_request corta la conexión y procesa');

// ---- revalidación al correr: destinos que dejaron de ser del tablero ----
$desactivar_todo();
fx_lista(206, 100, 'active', 327680, 'Se va');
$bv = $crear(['type' => 'boton_tablero', 'name' => 'Crear', 'trigger' => [],
    'actions' => [['tipo' => 'crear_tarjeta', 'listId' => '206', 'nombre' => 'INTRUSA']]], 1);
$bo = $crear(['type' => 'boton_tablero', 'name' => 'Ordenar', 'trigger' => [],
    'actions' => [['tipo' => 'ordenar_lista', 'listId' => '206', 'fieldName' => 'name']]], 1);
$bm = $crear(['type' => 'boton_tarjeta', 'name' => 'Mover', 'trigger' => [],
    'actions' => [['tipo' => 'mover', 'listId' => '206', 'arriba' => true]]], 1);
fx_insertar('label', ['id' => 401, 'board_id' => 100, 'position' => 131072, 'name' => 'Se va', 'color' => 'berry-red', 'created_at' => $fecha]);
$be = $crear(['type' => 'boton_tarjeta', 'name' => 'Etiquetar', 'trigger' => [],
    'actions' => [['tipo' => 'agregar_etiqueta', 'labelId' => '401']]], 1);
$bu = $crear(['type' => 'boton_tarjeta', 'name' => 'Asignar', 'trigger' => [],
    'actions' => [['tipo' => 'agregar_miembro', 'userId' => '3']]], 1);
q('UPDATE list SET board_id = 101 WHERE id = 206');    // la lista pasó a otro tablero (el creador también es editor allá)
q('UPDATE label SET board_id = 101 WHERE id = 401');
q('DELETE FROM board_membership WHERE id = 1003');     // el usuario 3 dejó el tablero
$antes = $cuenta('card', 'board_id = 101');
$errores = [];
foreach ([[$bv, null], [$bo, null], [$bm, '303'], [$be, '303'], [$bu, '303']] as [$id, $card]) {
    $r = fx_llamar('POST', "/api/x/rules/$id/run", 2, $card === null ? null : ['cardId' => $card]);
    $errores[] = [$r->status, $r->cuerpo['item']['status'] ?? null];
}
igual(array_fill(0, 5, [200, 'error']), $errores, 'test_revalida_destinos: cada botón con un destino fuera del tablero corre con error');
igual([$antes, '200', 0, 0], [$cuenta('card', 'board_id = 101'), (string)qv('SELECT list_id FROM card WHERE id = 303'),
    $cuenta('card_label', 'card_id = 303 AND label_id = 401'), $cuenta('card_membership', 'card_id = 303 AND user_id = 3')],
    'test_revalida_destinos: no escribió nada');
fx_membresia(1003, 100, 10, 3, 'viewer');

// ---- la purga no borra la marca de un vencimiento futuro ----
$desactivar_todo();
q('UPDATE x_regla SET activa = 1 WHERE id = ?', [$ve]);
q('UPDATE card SET due_date = ?, is_due_completed = 0 WHERE id = 304', [$ahora->modify('+20 days')->format('Y-m-d H:i:s.v')]);
q("UPDATE x_regla SET disparador = ? WHERE id = ?", [json_encode(['cuando' => 'antes', 'cantidad' => 60, 'unidad' => 'dias']), $ve]);
automatizacion_cron($ahora);
$avisosAntes = $avisos();
q('UPDATE x_regla_ejecucion SET created_at = UTC_TIMESTAMP(3) - INTERVAL 40 DAY WHERE regla_id = ?', [$ve]);   // la marca es vieja
automatizacion_cron($ahora);
igual([$avisosAntes, 1], [$avisos(), $cuenta('x_regla_ejecucion', 'regla_id = ? AND card_id = 304 AND clave = ?',
    [$ve, fecha_iso($ahora->modify('+20 days')->format('Y-m-d H:i:s.v'))])],
    'test_purga_vencimiento: con la fecha todavía por venir la marca queda y no repite');
q("INSERT INTO x_regla_ejecucion (regla_id, card_id, clave, estado, detalle, created_at)
   VALUES (?, 304, '2020-01-01T00:00:00.000Z', 'ok', '', UTC_TIMESTAMP(3) - INTERVAL 40 DAY)", [$ve]);
automatizacion_cron($ahora);
igual(0, $cuenta('x_regla_ejecucion', "clave = '2020-01-01T00:00:00.000Z'"), 'test_purga_vencimiento: la de una fecha ya pasada se purga');

// ---- test_regla_limite_tablero_codigo (Task 25): la regla 101 del tablero da 422 E_RULE_LIMIT ----
$faltan = X_REGLAS_MAX_POR_TABLERO - $cuenta('x_regla', 'board_id = 101');
for ($i = 0; $i < $faltan; $i++) {
    q("INSERT INTO x_regla (id, board_id, tipo, nombre, disparador, acciones, activa, creador_user_id, created_at, updated_at)
       VALUES (?, 101, 'boton_tablero', 'B', '{}', '[]', 0, 1, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3))", [nuevo_id()]);
}
$r = fx_llamar('POST', '/api/x/boards/101/rules', 1, ['type' => 'boton_tablero', 'name' => 'Una más', 'trigger' => [],
    'actions' => [['tipo' => 'crear_tarjeta', 'listId' => '290', 'nombre' => 'X']]]);
igual([422, 'E_RULE_LIMIT'], [$r->status, $r->cuerpo['code'] ?? null], 'test_regla_limite_tablero_codigo: pasado el máximo, 422 con código propio');
q('DELETE FROM x_regla WHERE board_id = 101');

@array_map('unlink', glob("$DATOS_AU/*") ?: []);
@rmdir($DATOS_AU);
