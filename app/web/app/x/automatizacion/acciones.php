<?php
declare(strict_types=1);

require_once __DIR__ . '/modelo.php';
require_once __DIR__ . '/../interna.php';
require_once __DIR__ . '/../../permisos.php';
require_once __DIR__ . '/../../api/escritura.php';
require_once __DIR__ . '/motor.php';   // x_regla_desactivar, X_DETALLE_SIN_PERMISO

// ============================================================
//  Acciones de una regla: cada una es una llamada a la API de Planka con api_interna() como el creador de la regla,
//  así hereda permisos, actividad, notificaciones, webhooks y /changes (y sus propios eventos pueden disparar reglas,
//  con la profundidad que puso el motor). Lo que ya está hecho (etiqueta puesta, miembro ya asignado) no es error.
// ============================================================

/** Una acción que la API rechazó: corta la corrida con estado 'error'. */
final class XAccionFallida extends RuntimeException {}

/**
 * Corre las acciones de $regla sobre $cardId como su creador. Devuelve ['estado' => ok|error|omitida, 'detalle'].
 * Si el creador ya no es editor activo del tablero: error y la regla se desactiva.
 * $contexto['actorId'] = quien disparó la regla o apretó el botón (para "@actor" y {actor}).
 */
function ejecutar_acciones(array $regla, ?string $cardId, array $contexto): array {
    $boardId = (string)$regla['board_id'];
    $creador = $regla['creador_user_id'] === null ? null : usuario_activo((string)$regla['creador_user_id']);
    if ($creador === null || !puede_editar_board($creador, $boardId)) {
        x_regla_desactivar($regla);
        return ['estado' => 'error', 'detalle' => X_DETALLE_SIN_PERMISO];
    }
    if ($cardId !== null && (string)qv('SELECT board_id FROM card WHERE id = ?', [$cardId]) !== $boardId) {
        return ['estado' => 'omitida', 'detalle' => 'La tarjeta ya no está en el tablero'];
    }
    $acciones = json_decode((string)$regla['acciones'], true) ?: [];
    $actorId = (string)($contexto['actorId'] ?? $creador['id']);
    foreach ($acciones as $i => $a) {
        try {
            x_accion_ejecutar($a, $creador, $boardId, $cardId, $actorId);
        } catch (XAccionFallida $e) {
            return ['estado' => 'error', 'detalle' => 'Acción ' . ($i + 1) . " ({$a['tipo']}): " . $e->getMessage()];
        }
    }
    return ['estado' => 'ok', 'detalle' => count($acciones) . (count($acciones) === 1 ? ' acción' : ' acciones')];
}

/** Llama a la API como $usuario; un status >= 400 (salvo los de $tolerados) tira XAccionFallida. Devuelve el cuerpo. */
function x_api(string $metodo, string $path, ?array $cuerpo, array $usuario, array $tolerados = []): array {
    $r = api_interna($metodo, $path, $cuerpo, $usuario);
    if ($r->status >= 400 && !in_array($r->status, $tolerados, true)) {
        throw new XAccionFallida($r->status . ' ' . (string)($r->cuerpo['message'] ?? $r->cuerpo['code'] ?? ''));
    }
    return $r->cuerpo;
}

/** Posición para agregar una tarjeta a una lista: arriba de todo o al final (sin contar $excepto). */
function x_posicion_en_lista(string $listId, bool $arriba, ?string $excepto = null): float {
    $f = q1('SELECT MIN(position) AS minimo, MAX(position) AS maximo FROM card WHERE list_id = ? AND id <> ? AND position IS NOT NULL',
        [$listId, $excepto ?? '0']);
    if ($f === null || $f['minimo'] === null) { return 65536.0; }
    return $arriba ? (float)$f['minimo'] / 2 : (float)$f['maximo'] + 65536;
}

/**
 * Lista destino revalidada al correr: tiene que seguir en el tablero de la regla y ser active/closed (una lista se
 * puede mover a otro tablero después de crear la regla, y el creador podría ser editor también allá).
 */
function x_lista_destino(string $listId, string $boardId): void {
    $l = q1('SELECT board_id, type FROM list WHERE id = ?', [$listId]);
    if ($l === null || (string)$l['board_id'] !== $boardId) { throw new XAccionFallida('La lista ya no está en el tablero'); }
    if (!in_array($l['type'], ['active', 'closed'], true)) { throw new XAccionFallida('La lista no acepta tarjetas'); }
}

/** Etiqueta revalidada al correr: sigue siendo del tablero de la regla. */
function x_etiqueta_destino(string $labelId, string $boardId): void {
    if ((string)qv('SELECT board_id FROM label WHERE id = ?', [$labelId]) !== $boardId) { throw new XAccionFallida('La etiqueta ya no está en el tablero'); }
}

/** Usuario revalidado al correr: sigue siendo miembro del tablero de la regla. */
function x_miembro_destino(string $userId, string $boardId): void {
    if (qv('SELECT 1 FROM board_membership WHERE user_id = ? AND board_id = ?', [$userId, $boardId]) === null) {
        throw new XAccionFallida('El usuario no es miembro del tablero');
    }
}

/** Reemplaza {tarjeta}, {actor} y {fecha} (hoy en Buenos Aires, dd/mm/aaaa). */
function x_plantilla(string $texto, ?string $cardId, string $actorId): string {
    return strtr($texto, [
        '{tarjeta}' => $cardId === null ? '' : (string)qv('SELECT name FROM card WHERE id = ?', [$cardId]),
        '{actor}' => (string)qv('SELECT name FROM user_account WHERE id = ?', [$actorId]),
        '{fecha}' => (new DateTimeImmutable('now', new DateTimeZone(X_ZONA_AUTOMATIZACION)))->format('d/m/Y'),
    ]);
}

/** Traduce una acción a la API. Tira XAccionFallida si la API la rechaza. */
function x_accion_ejecutar(array $a, array $creador, string $boardId, ?string $cardId, string $actorId): void {
    $tarjeta = $cardId === null ? null : q1('SELECT * FROM card WHERE id = ?', [$cardId]);
    if ($tarjeta === null && x_regla_con_tarjeta_accion($a['tipo'])) { throw new XAccionFallida('La tarjeta ya no existe'); }
    $usuarioDe = fn(string $u) => $u === '@actor' ? $actorId : $u;
    switch ($a['tipo']) {
        case 'mover':
            x_lista_destino($a['listId'], $boardId);
            x_api('PATCH', "/api/cards/$cardId", ['listId' => $a['listId'], 'position' => x_posicion_en_lista($a['listId'], (bool)$a['arriba'], $cardId)], $creador);
            return;
        case 'archivar':
            $archivo = qv("SELECT id FROM list WHERE board_id = ? AND type = 'archive'", [$boardId]);
            if ($archivo === null) { throw new XAccionFallida('El tablero no tiene archivo'); }
            if ((string)$tarjeta['list_id'] !== (string)$archivo) { x_api('PATCH', "/api/cards/$cardId", ['listId' => (string)$archivo], $creador); }
            return;
        case 'marcar_hecho':
            if ($tarjeta['due_date'] !== null) { x_api('PATCH', "/api/cards/$cardId", ['isDueCompleted' => (bool)$a['valor']], $creador); }
            return;
        case 'fijar_vencimiento':
            [$h, $m] = array_map('intval', explode(':', $a['hora']));
            $vence = (new DateTimeImmutable('now', new DateTimeZone(X_ZONA_AUTOMATIZACION)))->modify('+' . (int)$a['dias'] . ' days')->setTime($h, $m)
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
            x_api('PATCH', "/api/cards/$cardId", ['dueDate' => $vence], $creador);
            return;
        case 'quitar_vencimiento':
            if ($tarjeta['due_date'] !== null) { x_api('PATCH', "/api/cards/$cardId", ['dueDate' => null], $creador); }
            return;
        case 'agregar_etiqueta':
            x_etiqueta_destino($a['labelId'], $boardId);
            x_api('POST', "/api/cards/$cardId/card-labels", ['labelId' => $a['labelId']], $creador, [409]);
            return;
        case 'quitar_etiqueta':
            if (qv('SELECT 1 FROM card_label WHERE card_id = ? AND label_id = ?', [$cardId, $a['labelId']]) !== null) {
                x_api('DELETE', "/api/cards/$cardId/card-labels/labelId:{$a['labelId']}", null, $creador);
            }
            return;
        case 'agregar_miembro':
            x_miembro_destino($usuarioDe($a['userId']), $boardId);
            x_api('POST', "/api/cards/$cardId/card-memberships", ['userId' => $usuarioDe($a['userId'])], $creador, [409]);
            return;
        case 'quitar_miembro':
            $u = $usuarioDe($a['userId']);
            if (qv('SELECT 1 FROM card_membership WHERE card_id = ? AND user_id = ?', [$cardId, $u]) !== null) {
                x_api('DELETE', "/api/cards/$cardId/card-memberships/userId:$u", null, $creador);
            }
            return;
        case 'comentar':
            x_api('POST', "/api/cards/$cardId/comments", ['text' => x_plantilla($a['texto'], $cardId, $actorId)], $creador);
            return;
        case 'agregar_checklist':
            $pos = (float)(qv('SELECT MAX(position) FROM task_list WHERE card_id = ?', [$cardId]) ?? 0) + 65536;
            $lista = x_api('POST', "/api/cards/$cardId/task-lists", ['position' => $pos, 'name' => x_plantilla($a['nombre'], $cardId, $actorId)], $creador);
            $listaId = (string)($lista['item']['id'] ?? '');
            foreach (array_values($a['items']) as $k => $nombre) {
                x_api('POST', "/api/task-lists/$listaId/tasks", ['position' => 65536 * ($k + 1), 'name' => $nombre], $creador);
            }
            return;
        case 'crear_tarjeta':
            x_lista_destino($a['listId'], $boardId);
            $tipo = (string)(qv('SELECT default_card_type FROM board WHERE id = ?', [$boardId]) ?? 'project');
            x_api('POST', "/api/lists/{$a['listId']}/cards", ['type' => $tipo, 'position' => x_posicion_en_lista($a['listId'], false),
                'name' => x_plantilla($a['nombre'], $cardId, $actorId)], $creador);
            return;
        case 'ordenar_lista':
            x_lista_destino($a['listId'], $boardId);
            x_api('POST', "/api/lists/{$a['listId']}/sort", array_filter(['fieldName' => $a['fieldName'], 'order' => $a['order'] ?? null]), $creador);
            return;
        case 'seguir':
            x_api('PATCH', "/api/cards/$cardId", ['isSubscribed' => true], $creador);
            return;
        default:
            throw new XAccionFallida('Acción desconocida');
    }
}

/** ¿La acción trabaja sobre una tarjeta? */
function x_regla_con_tarjeta_accion(string $tipo): bool {
    return !in_array($tipo, X_ACCIONES_SIN_TARJETA, true);
}
