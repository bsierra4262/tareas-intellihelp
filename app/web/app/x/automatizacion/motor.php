<?php
declare(strict_types=1);

require_once __DIR__ . '/modelo.php';
require_once __DIR__ . '/acciones.php';

// ============================================================
//  Motor de automatización.
//  - x_evento(): los handlers (vía registrar_accion y tres enganches de una línea) anotan lo que pasó en x_evento,
//    sólo si el tablero tiene reglas activas que escuchan.
//  - automatizacion_procesar(): toma los eventos pendientes (al terminar el request o en el cron), corre las reglas
//    que calzan y anota cada corrida en x_regla_ejecucion.
//  - x_regla_correr(): una corrida (también la de botones, programados y vencimientos), con los frenos:
//      profundidad de cadena (lo que hace una regla dispara otras; a la tercera se corta),
//      límite de corridas por regla y minuto, y creador que perdió el permiso (la regla se desactiva).
// ============================================================

/** Largo máximo de una cadena: la acción del usuario + 2 reglas encadenadas; la tercera queda 'omitida'. */
const X_PROFUNDIDAD_MAX = 3;
/** Corridas (ok o error) por regla en el último minuto a partir de las cuales se omite. */
const X_REGLA_MAX_POR_MINUTO = 30;
/** Lo mismo sumando todas las reglas del tablero (muchas reglas que se disparan entre sí). */
const X_TABLERO_MAX_POR_MINUTO = 120;
const X_DETALLE_SIN_PERMISO = 'El creador de la regla ya no tiene permiso';

/**
 * Anota un evento del tablero para las reglas. Nunca tira (la automatización no rompe el request). No inserta si la
 * cadena ya llegó al máximo ($GLOBALS['_profundidad_x'] >= 3) ni si el tablero no tiene reglas activas por evento.
 * La profundidad del evento es la actual: 0 en un request, la de la corrida dentro de una regla.
 */
function x_evento(string $tipo, string $boardId, ?string $cardId, array $datos, string $actorId): void {
    try {
        $prof = (int)($GLOBALS['_profundidad_x'] ?? 0);
        if ($prof >= X_PROFUNDIDAD_MAX) { return; }
        if (qv("SELECT 1 FROM x_regla WHERE board_id = ? AND tipo = 'regla' AND activa = 1 LIMIT 1", [$boardId]) === null) { return; }
        q('INSERT INTO x_evento (tipo, board_id, card_id, datos, actor_user_id, profundidad, created_at) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(3))',
            [$tipo, $boardId, $cardId, json_encode($datos, JSON_UNESCAPED_UNICODE), $actorId, $prof]);
        $GLOBALS['_x_eventos_request'] = (int)($GLOBALS['_x_eventos_request'] ?? 0) + 1;
    } catch (Throwable $e) {
        error_log("x_evento($tipo): " . $e->getMessage());
    }
}

/**
 * Procesa hasta $limite eventos pendientes (también los que generan las reglas mientras tanto) y devuelve cuántos.
 * Cada evento se toma con un UPDATE condicional: el fin de un request y el cron nunca procesan el mismo.
 * $hasta (microtime) corta antes de tomar otro evento.
 */
function automatizacion_procesar(int $limite = 50, ?float $hasta = null): int {
    $n = 0;
    while ($n < $limite && ($hasta === null || microtime(true) < $hasta)) {
        $evento = q1('SELECT * FROM x_evento WHERE procesado_at IS NULL ORDER BY id LIMIT 1');
        if ($evento === null) { break; }
        if (q('UPDATE x_evento SET procesado_at = UTC_TIMESTAMP(3) WHERE id = ? AND procesado_at IS NULL', [$evento['id']])->rowCount() !== 1) { continue; }
        $n++;
        $reglas = q("SELECT * FROM x_regla WHERE board_id = ? AND tipo = 'regla' AND activa = 1 ORDER BY id", [$evento['board_id']])->fetchAll();
        foreach ($reglas as $regla) {
            if (!regla_calza($regla, $evento)) { continue; }
            $cardId = $evento['card_id'] === null ? null : (string)$evento['card_id'];
            x_regla_correr($regla, $cardId, ['actorId' => (string)$evento['actor_user_id']], (int)$evento['profundidad'] + 1, (string)$evento['id']);
        }
    }
    return $n;
}

/**
 * Una corrida de $regla sobre $cardId (null en botón de tablero y programados), con las acciones a la profundidad
 * $profundidad. $contexto: ['actorId' => quien disparó o apretó el botón]. $clave: una sola corrida por (regla,
 * tarjeta, clave) — los vencimientos usan la fecha; si ya corrió devuelve null sin hacer nada.
 * Devuelve la fila de x_regla_ejecucion. Nunca tira.
 */
function x_regla_correr(array $regla, ?string $cardId, array $contexto, int $profundidad, ?string $eventoId = null, ?string $clave = null): ?array {
    $reglaId = (string)$regla['id'];
    try {
        $limite = x_regla_limitada($regla);
        if ($limite !== null) {
            // Pasado el límite no se anota una fila por cada omisión: una por regla y minuto alcanza para el historial.
            // Sin clave: un vencimiento omitido acá se vuelve a intentar en la corrida siguiente.
            $ya = q1("SELECT * FROM x_regla_ejecucion WHERE regla_id = ? AND estado = 'omitida' AND detalle = ?
                      AND created_at > UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE ORDER BY id DESC LIMIT 1", [$reglaId, $limite]);
            if ($ya !== null) { return $ya; }
            q("INSERT INTO x_regla_ejecucion (regla_id, card_id, evento_id, clave, estado, detalle, created_at)
               VALUES (?, ?, ?, NULL, 'omitida', ?, UTC_TIMESTAMP(3))", [$reglaId, $cardId, $eventoId, $limite]);
            return q1('SELECT * FROM x_regla_ejecucion WHERE id = ?', [(string)db()->lastInsertId()]);
        }

        // La fila se anota primero: con clave, el UNIQUE hace de reserva (dos corridas nunca hacen lo mismo dos veces).
        try {
            q("INSERT INTO x_regla_ejecucion (regla_id, card_id, evento_id, clave, estado, detalle, created_at)
               VALUES (?, ?, ?, ?, 'omitida', 'En curso', UTC_TIMESTAMP(3))", [$reglaId, $cardId, $eventoId, $clave]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) { return null; }   // ya corrió para esta tarjeta y clave (UNIQUE)
            throw $e;
        }
        $ejId = (string)db()->lastInsertId();

        if ($profundidad >= X_PROFUNDIDAD_MAX) {
            $res = ['estado' => 'omitida', 'detalle' => 'Cadena de automatizaciones demasiado larga'];
        } else {
            $previa = $GLOBALS['_profundidad_x'] ?? null;
            $GLOBALS['_profundidad_x'] = $profundidad;
            try {
                $res = ejecutar_acciones($regla, $cardId, $contexto);
            } catch (Throwable $e) {
                error_log("regla $reglaId: " . $e->getMessage());
                $res = ['estado' => 'error', 'detalle' => 'Error interno'];
            } finally {
                if ($previa === null) { unset($GLOBALS['_profundidad_x']); } else { $GLOBALS['_profundidad_x'] = $previa; }
            }
            // Los programados ya la movieron al reservar la corrida (con la hora del cron, que es la que mira toca_programado).
            if ($res['estado'] !== 'omitida' && $regla['tipo'] !== 'programado') { q('UPDATE x_regla SET ultima_corrida_at = UTC_TIMESTAMP(3) WHERE id = ?', [$reglaId]); }
        }
        q('UPDATE x_regla_ejecucion SET estado = ?, detalle = ? WHERE id = ?', [$res['estado'], mb_substr($res['detalle'], 0, 500), $ejId]);
        return q1('SELECT * FROM x_regla_ejecucion WHERE id = ?', [$ejId]);
    } catch (Throwable $e) {
        error_log("x_regla_correr($reglaId): " . $e->getMessage());
        return null;
    }
}

/** Detalle de la omisión si la regla o su tablero pasaron el límite de corridas del último minuto; null si no. */
function x_regla_limitada(array $regla): ?string {
    if ((int)qv("SELECT COUNT(*) FROM x_regla_ejecucion WHERE regla_id = ? AND estado <> 'omitida'
                 AND created_at > UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE", [$regla['id']]) >= X_REGLA_MAX_POR_MINUTO) {
        return 'Límite de ' . X_REGLA_MAX_POR_MINUTO . ' ejecuciones por minuto';
    }
    if ((int)qv("SELECT COUNT(*) FROM x_regla_ejecucion e JOIN x_regla r ON r.id = e.regla_id
                 WHERE r.board_id = ? AND e.estado <> 'omitida' AND e.created_at > UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE",
            [$regla['board_id']]) >= X_TABLERO_MAX_POR_MINUTO) {
        return 'Límite de ' . X_TABLERO_MAX_POR_MINUTO . ' ejecuciones por minuto en el tablero';
    }
    return null;
}

/** Desactiva la regla (el creador perdió el permiso) y lo avisa por /changes. */
function x_regla_desactivar(array $regla): void {
    q('UPDATE x_regla SET activa = 0, updated_at = UTC_TIMESTAMP(3) WHERE id = ?', [$regla['id']]);
    $fila = q1('SELECT * FROM x_regla WHERE id = ?', [$regla['id']]);
    if ($fila !== null) { x_registrar_cambio((string)$fila['board_id'], 'rule', (string)$fila['id'], x_presentar_regla($fila)); }
}

/** Plazo (segundos) para procesar eventos después de la respuesta. */
const X_AL_TERMINAR_SEG = 10;

/**
 * Al final de index.php, ya emitida la respuesta: si el request anotó eventos, corta la conexión con el cliente
 * (fastcgi/litespeed) y procesa hasta 20, con plazo corto. Si el servidor no puede cortar la conexión no procesa
 * (no demora la respuesta): los eventos quedan para el cron del minuto. No imprime nada; index.php lo llama dentro
 * de try/catch. $cortar reemplaza la función que corta la conexión (tests); '' = no hay ninguna.
 */
function x_procesar_al_terminar(?string $cortar = null): void {
    if ((int)($GLOBALS['_x_eventos_request'] ?? 0) === 0) { return; }
    $GLOBALS['_x_eventos_request'] = 0;
    $cortar ??= function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request'
        : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : '');
    if ($cortar === '') { return; }
    $cortar();
    automatizacion_procesar(20, microtime(true) + X_AL_TERMINAR_SEG);
}
