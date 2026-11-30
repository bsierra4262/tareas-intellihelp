<?php
declare(strict_types=1);

require_once __DIR__ . '/../comun.php';

// ============================================================
//  Automatización: el modelo de una regla (JSON de disparador y acciones), su validación estricta contra el
//  tablero, y las funciones puras que deciden si una regla corre (regla_calza, toca_programado).
//  Tipos: regla (por evento), boton_tarjeta, boton_tablero, programado (cron) y vencimiento (cron).
// ============================================================

const X_REGLA_TIPOS = ['regla', 'boton_tarjeta', 'boton_tablero', 'programado', 'vencimiento'];
const X_REGLA_MAX_ACCIONES = 10;
const X_REGLAS_MAX_POR_TABLERO = 100;
const X_ZONA_AUTOMATIZACION = 'America/Argentina/Buenos_Aires';

/** Eventos de x_evento => filtros que acepta el disparador de una regla además de 'evento' y 'porMi'. */
const X_EVENTOS = [
    'tarjeta_creada' => ['listId'],
    'tarjeta_movida' => ['listId'],
    'etiqueta_agregada' => ['labelId'],
    'miembro_agregado' => ['userId'],
    'comentario' => ['contiene'],
    'vencimiento_hecho' => ['valor'],
    'checklist_completa' => [],
];

/** Acciones => campos (todos obligatorios salvo los marcados en X_ACCION_OPCIONALES). */
const X_ACCIONES = [
    'mover' => ['listId', 'arriba'],
    'archivar' => [],
    'marcar_hecho' => ['valor'],
    'fijar_vencimiento' => ['dias', 'hora'],
    'quitar_vencimiento' => [],
    'agregar_etiqueta' => ['labelId'],
    'quitar_etiqueta' => ['labelId'],
    'agregar_miembro' => ['userId'],
    'quitar_miembro' => ['userId'],
    'comentar' => ['texto'],
    'agregar_checklist' => ['nombre', 'items'],
    'crear_tarjeta' => ['listId', 'nombre'],
    'ordenar_lista' => ['listId', 'fieldName', 'order'],
    'seguir' => [],
];
const X_ACCION_OPCIONALES = ['order'];
/** Acciones que no necesitan tarjeta: las únicas que admiten el botón de tablero y los programados. */
const X_ACCIONES_SIN_TARJETA = ['crear_tarjeta', 'ordenar_lista'];

/** ¿El tipo de regla corre sobre una tarjeta? */
function x_regla_con_tarjeta(string $tipo): bool {
    return in_array($tipo, ['regla', 'boton_tarjeta', 'vencimiento'], true);
}

/**
 * Valida disparador y acciones de una regla de $tipo en $boardId. Devuelve [disparador, acciones] normalizados
 * (ids como texto) o corta con el 400 de Sails (E_MISSING_OR_INVALID_PARAMS) con la lista de problemas.
 */
function x_regla_validar(string $tipo, mixed $disparador, mixed $acciones, string $boardId): array {
    $p = [];
    $disp = x_validar_disparador($tipo, $disparador, $boardId, $p);
    $acc = [];
    if (!is_array($acciones) || !array_is_list($acciones)) {
        $p[] = 'Invalid "actions": Value was not an array.';
    } elseif ($acciones === []) {
        $p[] = 'Invalid "actions": At least one action is required.';
    } elseif (count($acciones) > X_REGLA_MAX_ACCIONES) {
        $p[] = 'Invalid "actions": At most ' . X_REGLA_MAX_ACCIONES . ' actions.';
    } else {
        foreach ($acciones as $i => $a) { $acc[] = x_validar_accion($tipo, $a, $boardId, "actions[$i]", $p); }
    }
    if ($p !== []) { parametros_invalidos($p); }
    return [$disp, $acc];
}

/** Disparador normalizado; anota en $p lo que esté mal. */
function x_validar_disparador(string $tipo, mixed $d, string $boardId, array &$p): array {
    if (!is_array($d) || ($d !== [] && array_is_list($d))) { $p[] = 'Invalid "trigger": Value was not an object.'; return []; }
    $out = [];
    $evento = is_string($d['evento'] ?? null) ? $d['evento'] : '';   // un array o un número no es un evento (400, no 500)
    $permitidas = match ($tipo) {
        'regla' => array_merge(['evento', 'porMi'], X_EVENTOS[$evento] ?? []),
        'boton_tarjeta', 'boton_tablero' => ['icono'],
        'programado' => ['frecuencia', 'hora', 'dias', 'dia'],
        'vencimiento' => ['cuando', 'cantidad', 'unidad', 'listId'],
    };
    foreach (array_diff(array_keys($d), $permitidas) as $k) { $p[] = "Invalid \"trigger.$k\": Unknown key for this trigger."; }

    if ($tipo === 'regla') {
        if (!isset(X_EVENTOS[$evento])) { $p[] = 'Invalid "trigger.evento": Unknown event.'; return []; }
        $out['evento'] = $d['evento'];
        if (array_key_exists('porMi', $d)) { $out['porMi'] = x_bool($d['porMi'], 'trigger.porMi', $p); }
        if (array_key_exists('listId', $d)) { $out['listId'] = x_lista_del_tablero($d['listId'], $boardId, 'trigger.listId', $p, false); }
        if (array_key_exists('labelId', $d)) { $out['labelId'] = x_etiqueta_del_tablero($d['labelId'], $boardId, 'trigger.labelId', $p); }
        if (array_key_exists('userId', $d)) { $out['userId'] = x_usuario_del_tablero($d['userId'], $boardId, 'trigger.userId', $p); }
        if (array_key_exists('contiene', $d)) { $out['contiene'] = x_texto($d['contiene'], 'trigger.contiene', 200, $p); }
        if (array_key_exists('valor', $d)) { $out['valor'] = x_bool($d['valor'], 'trigger.valor', $p); }
    } elseif ($tipo === 'boton_tarjeta' || $tipo === 'boton_tablero') {
        if (array_key_exists('icono', $d)) {
            if (!is_string($d['icono']) || preg_match('/^[a-z0-9-]{1,40}$/', $d['icono']) !== 1) { $p[] = 'Invalid "trigger.icono": Value is not an icon name.'; }
            else { $out['icono'] = $d['icono']; }
        }
    } elseif ($tipo === 'programado') {
        $f = $d['frecuencia'] ?? null;
        if (!in_array($f, ['diaria', 'semanal', 'mensual'], true)) { $p[] = 'Invalid "trigger.frecuencia": Value must be diaria, semanal or mensual.'; return []; }
        $out['frecuencia'] = $f;
        $out['hora'] = x_hora($d['hora'] ?? null, 'trigger.hora', $p);
        if ($f === 'semanal') {
            $dias = $d['dias'] ?? null;
            if (!is_array($dias) || !array_is_list($dias) || $dias === [] || count($dias) !== count(array_unique($dias, SORT_REGULAR))
                || array_filter($dias, fn($x) => !is_int($x) || $x < 1 || $x > 7) !== []) {
                $p[] = 'Invalid "trigger.dias": Value must be a non-empty list of distinct days 1..7.';
            } else { sort($dias); $out['dias'] = $dias; }
        } elseif (array_key_exists('dias', $d)) { $p[] = 'Invalid "trigger.dias": Only for semanal.'; }
        if ($f === 'mensual') {
            $dia = $d['dia'] ?? null;
            if (!is_int($dia) || $dia < 1 || $dia > 31) { $p[] = 'Invalid "trigger.dia": Value must be a day 1..31.'; }
            else { $out['dia'] = $dia; }
        } elseif (array_key_exists('dia', $d)) { $p[] = 'Invalid "trigger.dia": Only for mensual.'; }
    } else {   // vencimiento
        if (!in_array($d['cuando'] ?? null, ['antes', 'despues'], true)) { $p[] = 'Invalid "trigger.cuando": Value must be antes or despues.'; }
        else { $out['cuando'] = $d['cuando']; }
        $c = $d['cantidad'] ?? null;
        if (!is_int($c) || $c < 0 || $c > 365) { $p[] = 'Invalid "trigger.cantidad": Value must be an integer 0..365.'; }
        else { $out['cantidad'] = $c; }
        if (!in_array($d['unidad'] ?? null, ['horas', 'dias'], true)) { $p[] = 'Invalid "trigger.unidad": Value must be horas or dias.'; }
        else { $out['unidad'] = $d['unidad']; }
        if (array_key_exists('listId', $d)) { $out['listId'] = x_lista_del_tablero($d['listId'], $boardId, 'trigger.listId', $p, false); }
    }
    return $out;
}

/** Acción normalizada; anota en $p lo que esté mal. */
function x_validar_accion(string $tipo, mixed $a, string $boardId, string $donde, array &$p): array {
    if (!is_array($a) || array_is_list($a) || !is_string($a['tipo'] ?? null) || !isset(X_ACCIONES[$a['tipo']])) {
        $p[] = "Invalid \"$donde\": Unknown action."; return [];
    }
    $t = $a['tipo'];
    if (!x_regla_con_tarjeta($tipo) && !in_array($t, X_ACCIONES_SIN_TARJETA, true)) {
        $p[] = "Invalid \"$donde\": Action $t needs a card and this rule has none."; return [];
    }
    $campos = X_ACCIONES[$t];
    foreach (array_diff(array_keys($a), ['tipo', ...$campos]) as $k) { $p[] = "Invalid \"$donde.$k\": Unknown key for this action."; }
    foreach ($campos as $c) {
        if (!array_key_exists($c, $a) && !in_array($c, X_ACCION_OPCIONALES, true)) { $p[] = "Invalid \"$donde.$c\": Value is required."; }
    }
    $out = ['tipo' => $t];
    $v = fn(string $c) => $a[$c] ?? null;
    switch ($t) {
        case 'mover':
            $out['listId'] = x_lista_del_tablero($v('listId'), $boardId, "$donde.listId", $p, true);
            $out['arriba'] = x_bool($v('arriba'), "$donde.arriba", $p);
            break;
        case 'marcar_hecho':
            $out['valor'] = x_bool($v('valor'), "$donde.valor", $p);
            break;
        case 'fijar_vencimiento':
            $dias = $v('dias');
            if (!is_int($dias) || $dias < 0 || $dias > 365) { $p[] = "Invalid \"$donde.dias\": Value must be an integer 0..365."; }
            $out['dias'] = $dias;
            $out['hora'] = x_hora($v('hora'), "$donde.hora", $p);
            break;
        case 'agregar_etiqueta':
        case 'quitar_etiqueta':
            $out['labelId'] = x_etiqueta_del_tablero($v('labelId'), $boardId, "$donde.labelId", $p);
            break;
        case 'agregar_miembro':
        case 'quitar_miembro':
            $out['userId'] = x_usuario_del_tablero($v('userId'), $boardId, "$donde.userId", $p);
            break;
        case 'comentar':
            $out['texto'] = x_texto($v('texto'), "$donde.texto", 5000, $p);
            break;
        case 'agregar_checklist':
            $out['nombre'] = x_texto($v('nombre'), "$donde.nombre", 128, $p);
            $items = $v('items');
            if (!is_array($items) || !array_is_list($items) || count($items) > 50) { $p[] = "Invalid \"$donde.items\": Value must be a list of at most 50 texts."; }
            else {
                $out['items'] = [];
                foreach ($items as $k => $i) { $out['items'][] = x_texto($i, "$donde.items[$k]", 1024, $p); }   // foreach: $p por referencia
            }
            break;
        case 'crear_tarjeta':
            $out['listId'] = x_lista_del_tablero($v('listId'), $boardId, "$donde.listId", $p, true);
            $out['nombre'] = x_texto($v('nombre'), "$donde.nombre", 1024, $p);
            break;
        case 'ordenar_lista':
            $out['listId'] = x_lista_del_tablero($v('listId'), $boardId, "$donde.listId", $p, true);
            if (!in_array($v('fieldName'), ['name', 'dueDate', 'createdAt'], true)) { $p[] = "Invalid \"$donde.fieldName\": Value must be name, dueDate or createdAt."; }
            $out['fieldName'] = $v('fieldName');
            if (array_key_exists('order', $a)) {
                if (!in_array($a['order'], ['asc', 'desc'], true)) { $p[] = "Invalid \"$donde.order\": Value must be asc or desc."; }
                $out['order'] = $a['order'];
            }
            break;
    }
    return $out;
}

function x_bool(mixed $v, string $donde, array &$p): bool {
    if (!is_bool($v)) { $p[] = "Invalid \"$donde\": Value was not a boolean."; return false; }
    return $v;
}

function x_texto(mixed $v, string $donde, int $max, array &$p): string {
    if (!is_string($v) || trim($v) === '' || mb_strlen($v) > $max) { $p[] = "Invalid \"$donde\": Value must be a non-empty text of at most $max characters."; return ''; }
    return $v;
}

/** 'HH:MM' de 00:00 a 23:59. */
function x_hora(mixed $v, string $donde, array &$p): string {
    if (!is_string($v) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) !== 1) { $p[] = "Invalid \"$donde\": Value must be HH:MM."; return '00:00'; }
    return $v;
}

/** Id de lista del tablero; $finita = sólo active/closed (las que aceptan tarjetas con posición). */
function x_lista_del_tablero(mixed $v, string $boardId, string $donde, array &$p, bool $finita): string {
    $id = is_int($v) ? (string)$v : $v;
    $l = is_string($id) && id_valido($id) ? q1('SELECT type FROM list WHERE id = ? AND board_id = ?', [$id, $boardId]) : null;
    if ($l === null) { $p[] = "Invalid \"$donde\": List not found in this board."; return ''; }
    if ($finita && !in_array($l['type'], ['active', 'closed'], true)) { $p[] = "Invalid \"$donde\": List must be active or closed."; }
    return $id;
}

function x_etiqueta_del_tablero(mixed $v, string $boardId, string $donde, array &$p): string {
    $id = is_int($v) ? (string)$v : $v;
    if (!is_string($id) || !id_valido($id) || qv('SELECT 1 FROM label WHERE id = ? AND board_id = ?', [$id, $boardId]) === null) {
        $p[] = "Invalid \"$donde\": Label not found in this board."; return '';
    }
    return $id;
}

/** Id de un miembro del tablero o "@actor" (quien hizo lo que disparó la regla, o quien apretó el botón). */
function x_usuario_del_tablero(mixed $v, string $boardId, string $donde, array &$p): string {
    if ($v === '@actor') { return $v; }
    $id = is_int($v) ? (string)$v : $v;
    if (!is_string($id) || !id_valido($id) || qv('SELECT 1 FROM board_membership WHERE user_id = ? AND board_id = ?', [$id, $boardId]) === null) {
        $p[] = "Invalid \"$donde\": User is not a member of this board."; return '';
    }
    return $id;
}

/**
 * ¿La regla (fila de x_regla, tipo 'regla') calza con el evento (fila de x_evento)? Pura: sólo mira los JSON.
 * porMi = el actor del evento es el creador de la regla; userId "@actor" = el usuario agregado es el actor.
 */
function regla_calza(array $regla, array $evento): bool {
    if (($regla['tipo'] ?? '') !== 'regla') { return false; }
    $d = is_array($regla['disparador']) ? $regla['disparador'] : (json_decode((string)$regla['disparador'], true) ?: []);
    $datos = is_array($evento['datos']) ? $evento['datos'] : (json_decode((string)$evento['datos'], true) ?: []);
    if (($d['evento'] ?? null) !== $evento['tipo']) { return false; }
    $actor = (string)($evento['actor_user_id'] ?? '');
    if (!empty($d['porMi']) && $actor !== (string)($regla['creador_user_id'] ?? '')) { return false; }
    if (isset($d['listId'])) {
        $lista = $evento['tipo'] === 'tarjeta_movida' ? ($datos['toListId'] ?? null) : ($datos['listId'] ?? null);
        if ((string)$lista !== $d['listId']) { return false; }
    }
    if (isset($d['labelId']) && (string)($datos['labelId'] ?? '') !== $d['labelId']) { return false; }
    if (isset($d['userId']) && (string)($datos['userId'] ?? '') !== ($d['userId'] === '@actor' ? $actor : $d['userId'])) { return false; }
    if (isset($d['contiene']) && mb_stripos((string)($datos['texto'] ?? ''), $d['contiene']) === false) { return false; }
    if (array_key_exists('valor', $d) && ($datos['valor'] ?? null) !== $d['valor']) { return false; }
    return true;
}

/** Minutos después de la hora programada en los que el cron todavía la corre (si estuvo parado un rato). */
const X_PROGRAMADO_VENTANA_MIN = 60;

/**
 * ¿Le toca correr al comando programado en $ahora? Pura. Busca el último momento programado <= $ahora (hora de
 * Buenos Aires; en mensual, un día que el mes no tiene pasa a su último día) y corre si cae dentro de la ventana
 * y la última corrida es anterior a ese momento.
 */
function toca_programado(array $disparador, ?DateTimeImmutable $ultima, DateTimeImmutable $ahora): bool {
    $zona = new DateTimeZone(X_ZONA_AUTOMATIZACION);
    $local = $ahora->setTimezone($zona);
    [$h, $m] = array_map('intval', explode(':', (string)($disparador['hora'] ?? '00:00')));
    for ($atras = 0; $atras <= 31; $atras++) {
        $dia = $local->setTime(0, 0)->modify("-$atras days");
        $calza = match ($disparador['frecuencia'] ?? '') {
            'diaria' => true,
            'semanal' => in_array((int)$dia->format('N'), array_map('intval', (array)($disparador['dias'] ?? [])), true),
            'mensual' => (int)$dia->format('j') === min((int)($disparador['dia'] ?? 1), (int)$dia->format('t')),
            default => false,
        };
        if (!$calza) { continue; }
        $momento = $dia->setTime($h, $m);
        if ($momento > $local) { continue; }   // hoy, pero todavía no es la hora
        if ($ahora->getTimestamp() - $momento->getTimestamp() >= X_PROGRAMADO_VENTANA_MIN * 60) { return false; }
        return $ultima === null || $ultima < $momento;
    }
    return false;
}

/** Forma de la API: rule. */
function x_presentar_regla(array $f): array {
    return [
        'id' => (string)$f['id'],
        'boardId' => (string)$f['board_id'],
        'type' => $f['tipo'],
        'name' => $f['nombre'],
        'trigger' => (object)(json_decode((string)$f['disparador'], true) ?: []),
        'actions' => json_decode((string)$f['acciones'], true) ?: [],
        'isActive' => (bool)(int)$f['activa'],
        'creatorUserId' => $f['creador_user_id'] === null ? null : (string)$f['creador_user_id'],
        // Las acciones corren como el creador: la interfaz muestra "corre como <nombre>".
        'creatorUserName' => $f['creador_user_id'] === null ? null
            : (string)(array_key_exists('creador_nombre', $f) ? $f['creador_nombre'] : qv('SELECT name FROM user_account WHERE id = ?', [$f['creador_user_id']])),
        'lastRunAt' => fecha_iso($f['ultima_corrida_at']),
        'createdAt' => fecha_iso($f['created_at']),
        'updatedAt' => fecha_iso($f['updated_at']),
    ];
}

/** Forma de la API: ruleRun. */
function x_presentar_ejecucion(array $f): array {
    return [
        'id' => (string)$f['id'],
        'ruleId' => (string)$f['regla_id'],
        'cardId' => $f['card_id'] === null ? null : (string)$f['card_id'],
        'status' => $f['estado'],
        'detail' => $f['detalle'],
        'createdAt' => fecha_iso($f['created_at']),
    ];
}
