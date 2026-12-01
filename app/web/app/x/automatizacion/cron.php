<?php
declare(strict_types=1);

require_once __DIR__ . '/motor.php';

// ============================================================
//  Tarea 'automatizacion' del cron (cada minuto, ruling P7): eventos pendientes, comandos programados que tocan,
//  reglas por vencimiento y la limpieza de lo viejo. Respeta el plazo de la corrida ($limite, microtime).
// ============================================================

/** Tarjetas por regla de vencimiento y corrida (las más próximas primero). */
const X_VENCIMIENTO_TARJETAS_MAX = 200;
/** Una regla "después del vencimiento" alcanza a las tarjetas cuyo momento pasó hace menos de esto (cron caído un rato). */
const X_VENCIMIENTO_VENTANA_HORAS = 24;

/** Devuelve cuántas cosas hizo (eventos procesados + corridas). */
function automatizacion_cron(DateTimeImmutable $ahoraUtc, ?float $limite = null): int {
    $hay = fn() => $limite === null || microtime(true) < $limite;
    $n = automatizacion_procesar(100, $limite);

    // Programados: se reserva la corrida moviendo ultima_corrida_at con un UPDATE condicional.
    $ahoraDb = $ahoraUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    foreach (q("SELECT * FROM x_regla WHERE tipo = 'programado' AND activa = 1 ORDER BY id")->fetchAll() as $regla) {
        if (!$hay()) { return $n; }
        $ultima = $regla['ultima_corrida_at'] === null ? null : new DateTimeImmutable((string)$regla['ultima_corrida_at'], new DateTimeZone('UTC'));
        if (!toca_programado(json_decode((string)$regla['disparador'], true) ?: [], $ultima, $ahoraUtc)) { continue; }
        $reservada = q('UPDATE x_regla SET ultima_corrida_at = ? WHERE id = ? AND ultima_corrida_at <=> ?',
            [$ahoraDb, $regla['id'], $regla['ultima_corrida_at']])->rowCount() === 1;
        if (!$reservada) { continue; }
        if (x_regla_correr($regla, null, ['actorId' => (string)$regla['creador_user_id']], 1) !== null) { $n++; }
    }

    // Vencimientos: una vez por tarjeta y fecha (clave = dueDate ISO).
    foreach (q("SELECT * FROM x_regla WHERE tipo = 'vencimiento' AND activa = 1 ORDER BY id")->fetchAll() as $regla) {
        foreach (x_tarjetas_por_vencer($regla, $ahoraUtc) as $t) {
            if (!$hay()) { return $n; }
            $ej = x_regla_correr($regla, (string)$t['id'], ['actorId' => (string)$regla['creador_user_id']], 1, null, fecha_iso((string)$t['due_date']));
            if ($ej !== null) { $n++; }
            if (!(int)qv('SELECT activa FROM x_regla WHERE id = ?', [$regla['id']])) { break; }   // se desactivó (creador sin permiso)
        }
    }

    // Limpieza: eventos procesados de más de 7 días y corridas de más de 30.
    q('DELETE FROM x_evento WHERE procesado_at < UTC_TIMESTAMP(3) - INTERVAL 7 DAY LIMIT 1000');
    // Las de vencimiento (clave = dueDate) se guardan mientras esa fecha no pasó: son la marca de "ya corrió" de una regla
    // "antes" con plazo largo (pasada la fecha, ninguna regla vuelve a elegir esa tarjeta con esa fecha).
    q('DELETE FROM x_regla_ejecucion WHERE created_at < UTC_TIMESTAMP(3) - INTERVAL 30 DAY AND (clave IS NULL OR clave < ?) LIMIT 1000',
        [fecha_iso($ahoraDb)]);
    return $n;
}

/**
 * Tarjetas del tablero de la regla, sin hecho, en listas active/closed (o la del disparador), a las que les llegó
 * el momento: "antes": vence - cantidad <= ahora < vence; "despues": vence + cantidad <= ahora, dentro de la ventana.
 * "0 antes" se trata como "0 después" (al vencer): la regla se guarda con cantidad 0..365 y tiene que correr.
 * Las que ya tienen corrida para su dueDate actual se descartan en x_regla_correr (UNIQUE).
 */
function x_tarjetas_por_vencer(array $regla, DateTimeImmutable $ahoraUtc): array {
    $d = json_decode((string)$regla['disparador'], true) ?: [];
    $seg = (int)($d['cantidad'] ?? 0) * (($d['unidad'] ?? 'dias') === 'horas' ? 3600 : 86400);
    $ahora = $ahoraUtc->getTimestamp();
    // "0 antes" = al vencer: va por la rama de "después" (con su ventana), si no la franja (ahora, ahora] queda vacía.
    if (($d['cuando'] ?? 'antes') === 'antes' && $seg > 0) {
        $desde = $ahora; $hasta = $ahora + $seg;                     // vence en (ahora, ahora + cantidad]
    } else {
        $hasta = $ahora - $seg; $desde = $hasta - X_VENCIMIENTO_VENTANA_HORAS * 3600;   // venció hace cantidad (y no más de la ventana)
    }
    $f = fn(int $ts) => gmdate('Y-m-d H:i:s', $ts) . '.000';
    $sql = "SELECT c.id, c.due_date FROM card c JOIN list l ON l.id = c.list_id
            WHERE c.board_id = ? AND c.due_date IS NOT NULL AND COALESCE(c.is_due_completed, 0) = 0
              AND c.due_date > ? AND c.due_date <= ? AND l.type IN ('active', 'closed')";
    $p = [$regla['board_id'], $f($desde), $f($hasta)];
    if (isset($d['listId'])) { $sql .= ' AND c.list_id = ?'; $p[] = $d['listId']; }
    return q($sql . ' ORDER BY c.due_date, c.id LIMIT ' . X_VENCIMIENTO_TARJETAS_MAX, $p)->fetchAll();
}
