<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../colas.php';
require_once __DIR__ . '/smtp.php';

// ============================================================
//  Entrega de los correos encolados en correo_cola (los llenan notificaciones.php y recordatorios.php).
//  Lo vacía el cron. Sin correo.clave_app el correo está apagado: no se manda ni se toca la cola.
//  Con correo.solo_a (instalaciones de prueba) todo va a esa dirección, con el destinatario real en el asunto.
//  Las pruebas reemplazan el SMTP con $GLOBALS['_smtp_conexion'] (callable(host, puerto)).
// ============================================================

/** Manda hasta $max correos pendientes cuyo `proximo` ya llegó. Devuelve cuántos salieron.
 * $limite = microtime(true) desde el cual no se arranca otro envío (lo pone el cron para no pasarse del minuto). */
function enviar_correos_pendientes(int $max = 20, ?float $limite = null): int {
    $cfg = (array)(config_app()['correo'] ?? []);
    if ((string)($cfg['clave_app'] ?? '') === '') { return 0; }
    $ids = q("SELECT id FROM correo_cola WHERE estado = 'pendiente' AND proximo <= UTC_TIMESTAMP(3) ORDER BY id LIMIT " . max(1, $max))
        ->fetchAll(PDO::FETCH_COLUMN);
    $enviados = 0;
    foreach ($ids as $id) {
        if ($limite !== null && microtime(true) >= $limite) { break; }   // plazo del cron: no se arranca otro envío
        if (!cola_reclamar('correo_cola', $id)) { continue; }
        $fila = ['id' => $id, 'intentos' => 0];
        try {
            $fila = q1('SELECT * FROM correo_cola WHERE id = ?', [$id]) ?? $fila;
            $para = (string)$fila['para'];
            $asunto = (string)$fila['asunto'];
            $soloA = trim((string)($cfg['solo_a'] ?? ''));
            if ($soloA !== '') {
                $asunto = '[para: ' . smtp_limpiar_cabecera($para) . '] ' . $asunto;
                $para = $soloA;
            }
            smtp_enviar($cfg, $para, $asunto, (string)$fila['html'], (string)$fila['texto'], $GLOBALS['_smtp_conexion'] ?? null);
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
