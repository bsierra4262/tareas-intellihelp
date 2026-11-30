<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

// ============================================================
//  Lógica común de las colas que vacía el cron (webhook_envio, correo_cola, servicio_envio):
//  reclamar una fila, marcarla enviada o registrar el fallo con sus reintentos.
//  estado: pendiente -> enviando -> enviado | fallido (o de vuelta a pendiente con `proximo` más adelante).
//  Al reclamar se guarda `proximo` = ahora: una fila `enviando` con `proximo` de hace más de 10 minutos
//  es de un cron que murió y se puede rescatar (lo hace la tarea de purga).
// ============================================================

const COLAS = ['webhook_envio', 'correo_cola', 'servicio_envio'];

/** Minutos de espera antes del reintento 1, 2 y 3; al cuarto fallo la fila queda `fallido`. */
const COLA_REINTENTOS_MIN = [1, 5, 30];

/** Tabla de cola válida (se interpola en el SQL, así que solo las de la lista). */
function cola_tabla(string $tabla): string {
    if (!in_array($tabla, COLAS, true)) { throw new InvalidArgumentException("cola desconocida: $tabla"); }
    return $tabla;
}

/** Reclama la fila: true solo si este proceso la pasó de `pendiente` a `enviando` (otro cron no se la lleva). */
function cola_reclamar(string $tabla, int|string $id): bool {
    $t = cola_tabla($tabla);
    return q("UPDATE `$t` SET estado = 'enviando', proximo = UTC_TIMESTAMP(3) WHERE id = ? AND estado = 'pendiente'", [$id])->rowCount() === 1;
}

/** La fila se mandó. Solo si sigue `enviando`: un worker lento no pisa una fila ya rescatada. */
function cola_ok(string $tabla, int|string $id): void {
    $t = cola_tabla($tabla);
    q("UPDATE `$t` SET estado = 'enviado', intentos = intentos + 1, ultimo_error = NULL WHERE id = ? AND estado = 'enviando'", [$id]);
}

/**
 * La fila falló. Si el error es reintentable y quedan reintentos, vuelve a `pendiente` para dentro de
 * 1, 5 o 30 minutos; si no, queda `fallido`. $fila = la fila reclamada (con `id` e `intentos`).
 */
function cola_falla(string $tabla, array $fila, string $error, bool $reintentable): void {
    $t = cola_tabla($tabla);
    $intentos = (int)$fila['intentos'] + 1;
    $error = mb_substr($error, 0, 1000);
    if ($reintentable && $intentos <= count(COLA_REINTENTOS_MIN)) {
        $minutos = COLA_REINTENTOS_MIN[$intentos - 1];
        q("UPDATE `$t` SET estado = 'pendiente', intentos = ?, ultimo_error = ?, proximo = DATE_ADD(UTC_TIMESTAMP(3), INTERVAL $minutos MINUTE) WHERE id = ? AND estado = 'enviando'",
            [$intentos, $error, $fila['id']]);
        return;
    }
    q("UPDATE `$t` SET estado = 'fallido', intentos = ?, ultimo_error = ? WHERE id = ? AND estado = 'enviando'", [$intentos, $error, $fila['id']]);
}

/** Minutos que una fila puede estar `enviando` antes de darla por colgada (un cron que murió a medio envío). */
const COLA_RESCATE_MIN = 10;

/** Días que se guardan las filas ya `enviado`, `fallido` o `descartado`. */
const COLA_RETENCION_DIAS = 30;

/** Devuelve a `pendiente` las filas `enviando` de más de COLA_RESCATE_MIN minutos, en todas las colas. Devuelve cuántas. */
function colas_rescatar(): int {
    $n = 0;
    foreach (COLAS as $t) {
        $n += q("UPDATE `$t` SET estado = 'pendiente' WHERE estado = 'enviando' AND proximo < UTC_TIMESTAMP(3) - INTERVAL " . COLA_RESCATE_MIN . ' MINUTE')->rowCount();
    }
    return $n;
}

/** Con el correo apagado marca `descartado` los pendientes de más de $dias días, para que la cola no crezca sin fin. */
function colas_descartar_correo(int $dias): int {
    return q("UPDATE correo_cola SET estado = 'descartado', ultimo_error = 'correo apagado: descartado por antiguo'
              WHERE estado = 'pendiente' AND creado < UTC_TIMESTAMP(3) - INTERVAL " . max(1, $dias) . ' DAY')->rowCount();
}

/** Borra las filas `enviado`, `fallido` o `descartado` de más de COLA_RETENCION_DIAS días. Devuelve cuántas. */
function colas_purgar(): int {
    $n = 0;
    foreach (COLAS as $t) {
        $n += q("DELETE FROM `$t` WHERE estado IN ('enviado', 'fallido', 'descartado') AND creado < UTC_TIMESTAMP(3) - INTERVAL " . COLA_RETENCION_DIAS . ' DAY')->rowCount();
    }
    return $n;
}
