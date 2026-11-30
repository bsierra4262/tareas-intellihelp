<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/colas.php';
require_once __DIR__ . '/eventos.php';
require_once __DIR__ . '/servicios_aviso.php';

// ============================================================
//  Entrega de los webhooks encolados en webhook_envio (send-webhooks.js de Planka): POST del cuerpo tal cual,
//  con User-Agent `planka (+base_url)` y Bearer si el webhook tiene token. Lo vacía el cron.
//  Las pruebas reemplazan el HTTP con $GLOBALS['_webhook_http'] (callable($url, $cuerpo, $headers)).
// ============================================================

/** Segundos que se espera la respuesta de un webhook. */
const WEBHOOK_TIMEOUT = 10;

/**
 * POST de $cuerpo (JSON) a $url. Devuelve ['status' => int, 'cuerpo' => string]; status 0 = error de red.
 * Usa el mismo envío que los avisos (aviso_http): sin redirecciones y sin destinos privados o reservados.
 */
function webhook_http(string $url, string $cuerpo, array $headers): array {
    if (isset($GLOBALS['_webhook_http'])) { return ($GLOBALS['_webhook_http'])($url, $cuerpo, $headers); }
    return aviso_http($url, $cuerpo, $headers, WEBHOOK_TIMEOUT);
}

/** Manda una fila reclamada (ya unida a su webhook) y registra el resultado. Devuelve true si salió. */
function enviar_webhook(array $fila): bool {
    if ($fila['url'] === null) {   // el webhook se borró mientras la fila esperaba
        cola_falla('webhook_envio', $fila, 'el webhook ya no existe', false);
        return false;
    }
    $headers = [
        'Content-Type: application/json',
        'User-Agent: planka (+' . rtrim((string)(config_app()['base_url'] ?? ''), '/') . ')',
    ];
    if ((string)$fila['access_token'] !== '') { $headers[] = 'Authorization: Bearer ' . $fila['access_token']; }

    $r = webhook_http((string)$fila['url'], (string)$fila['cuerpo'], $headers);
    $status = (int)$r['status'];
    if ($status >= 200 && $status < 300) {
        cola_ok('webhook_envio', $fila['id']);
        return true;
    }
    // Red caída y 5xx se reintentan; un 4xx (URL o token malos) no.
    cola_falla('webhook_envio', $fila, "HTTP $status: " . (string)$r['cuerpo'], $status === 0 || $status >= 500);
    return false;
}

/** Manda hasta $max webhooks pendientes cuyo `proximo` ya llegó. Devuelve cuántos salieron. Lo llama el cron.
 * $limite = microtime(true) desde el cual no se arranca otro envío (lo pone el cron para no pasarse del minuto). */
function enviar_webhooks_pendientes(int $max = 50, ?float $limite = null): int {
    $ids = q("SELECT id FROM webhook_envio WHERE estado = 'pendiente' AND proximo <= UTC_TIMESTAMP(3) ORDER BY id LIMIT " . max(1, $max))
        ->fetchAll(PDO::FETCH_COLUMN);
    $enviados = 0;
    foreach ($ids as $id) {
        if ($limite !== null && microtime(true) >= $limite) { break; }   // plazo del cron: no se arranca otro envío
        if (!cola_reclamar('webhook_envio', $id)) { continue; }
        $fila = null;
        try {
            $fila = q1('SELECT e.*, w.url, w.access_token FROM webhook_envio e LEFT JOIN webhook w ON w.id = e.webhook_id WHERE e.id = ?', [$id]);
            if ($fila !== null && enviar_webhook($fila)) { $enviados++; }
        } catch (Throwable $e) {
            error_log("enviar_webhooks_pendientes($id): " . $e->getMessage());
            cola_falla('webhook_envio', $fila ?? ['id' => $id, 'intentos' => 0], $e->getMessage(), true);
        }
    }
    return $enviados;
}
