<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../colas.php';
require_once __DIR__ . '/smtp.php';

// ============================================================
//  Entrega de los correos encolados en correo_cola (los llenan notificaciones.php y recordatorios.php).
//  Lo vacía el cron. Sin correo.clave_app el correo está apagado: no se manda ni se toca la cola.
//  Con correo.solo_a (instalaciones de prueba) todo va a esa dirección (lo hace smtp_enviar, por donde pasa todo envío).
//  Las pruebas reemplazan el SMTP con $GLOBALS['_smtp_conexion'] (callable(host, puerto)).
// ============================================================

/** Manda hasta $max correos pendientes cuyo `proximo` ya llegó. Devuelve cuántos salieron.
 * $limite = microtime(true) desde el cual no se arranca otro envío (lo pone el cron para no pasarse del minuto). */
function enviar_correos_pendientes(int $max = 20, ?float $limite = null): int {
    $cfg = (array)(config_app()['correo'] ?? []);
    if ((string)($cfg['clave_app'] ?? '') === '') { return 0; }
    $quedan = correo_tope_dia($cfg) - correo_enviados_hoy();
    if ($quedan <= 0) {
        correo_avisar_tope($cfg);   // los pendientes esperan al día siguiente
        return 0;
    }
    $max = min($max, $quedan);
    $ids = q("SELECT id FROM correo_cola WHERE estado = 'pendiente' AND proximo <= UTC_TIMESTAMP(3) ORDER BY id LIMIT " . max(1, $max))
        ->fetchAll(PDO::FETCH_COLUMN);
    $enviados = 0;
    foreach ($ids as $id) {
        if ($limite !== null && microtime(true) >= $limite) { break; }   // plazo del cron: no se arranca otro envío
        if (!cola_reclamar('correo_cola', $id)) { continue; }
        $fila = ['id' => $id, 'intentos' => 0];
        try {
            $fila = q1('SELECT * FROM correo_cola WHERE id = ?', [$id]) ?? $fila;
            // correo.solo_a (instalaciones de prueba) lo aplica smtp_enviar.
            smtp_enviar($cfg, (string)$fila['para'], (string)$fila['asunto'], (string)$fila['html'], (string)$fila['texto'], $GLOBALS['_smtp_conexion'] ?? null);
            cola_ok('correo_cola', $id);
            $enviados++;
        } catch (Throwable $e) {
            error_log("enviar_correos_pendientes($id): " . $e->getMessage());
            // Red caída (code 0) y 4xx del servidor se reintentan; un 5xx (clave mala, buzón inexistente) o una dirección inválida no.
            $codigo = (int)$e->getCode();
            $reintentable = $e instanceof RuntimeException && ($codigo === 0 || ($codigo >= 400 && $codigo < 500));
            cola_falla('correo_cola', $fila, $e->getMessage(), $reintentable);
        }
    }
    return $enviados;
}

// ============================================================
//  Tope diario: la cuenta de Google se comparte con ITHOS y Google la corta 24 h si se pasa de su límite
//  (~2.000 destinatarios por día en Workspace). correo.max_dia (300 por defecto) cuenta los `enviado` desde
//  las 00:00 de Buenos Aires; al llegar, los pendientes quedan para el día siguiente y se avisa una sola vez en el log.
// ============================================================

const CORREO_MAX_DIA_DEFECTO = 300;

/** Tope de correos por día (correo.max_dia, 300 si está vacío o no es positivo). */
function correo_tope_dia(array $cfg): int {
    $n = (int)($cfg['max_dia'] ?? 0);
    return $n > 0 ? $n : CORREO_MAX_DIA_DEFECTO;
}

/** Comienzo del día de hoy en Buenos Aires, en UTC con el formato de la base. */
function correo_inicio_dia_utc(): string {
    $zona = new DateTimeZone('America/Argentina/Buenos_Aires');
    return (new DateTimeImmutable('today', $zona))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
}

/**
 * Correos mandados hoy (día de Buenos Aires). `proximo` de una fila `enviado` es el momento en que se reclamó para
 * mandarla (cola_reclamar lo pone en UTC_TIMESTAMP y cola_ok no lo toca): es la hora del envío.
 */
function correo_enviados_hoy(): int {
    return (int)qv("SELECT COUNT(*) FROM correo_cola WHERE estado IN ('enviado', 'enviando') AND proximo >= ?", [correo_inicio_dia_utc()]);
}

/** Deja en el log, una sola vez por día, que se llegó al tope. */
function correo_avisar_tope(array $cfg): void {
    try {
        $ultimo = qv('SELECT ultima FROM cron_estado WHERE tarea = ?', ['correo_tope']);
        if ($ultimo !== null && (string)$ultimo >= correo_inicio_dia_utc()) { return; }
        q('INSERT INTO cron_estado (tarea, ultima) VALUES (?, UTC_TIMESTAMP(3)) ON DUPLICATE KEY UPDATE ultima = VALUES(ultima)', ['correo_tope']);
        $pendientes = (int)qv("SELECT COUNT(*) FROM correo_cola WHERE estado = 'pendiente'");
        error_log('enviar_correos_pendientes: se llegó al tope diario de ' . correo_tope_dia($cfg)
            . " correos (correo.max_dia); $pendientes pendientes salen mañana");
    } catch (Throwable $e) {
        error_log('enviar_correos_pendientes: tope diario alcanzado (' . $e->getMessage() . ')');
    }
}
