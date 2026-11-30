<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/notificaciones.php';
require_once __DIR__ . '/correo/plantillas.php';

// ============================================================
//  Recordatorios de vencimiento por correo (solo correo: sin fila en `notification`, porque Planka no
//  tiene ese tipo y agregarlo rompería a sus clientes). Lo llama el cron.
//  tipo `antes`: due_date entre ahora y ahora + horas_antes; tipo `vencida`: venció hace menos de un día.
//  recordatorio_enviado (card, user, tipo, due_date) evita repetir; si cambia el due_date, avisa de nuevo.
// ============================================================

/** Encola los recordatorios que correspondan (nada si el correo está apagado). Devuelve cuántos correos encoló. */
function encolar_recordatorios(): int {
    // Correo apagado (sin clave_app): no se encola ni se marca nada, así al prenderlo se avisa lo que corresponda.
    if ((string)(config_app()['correo']['clave_app'] ?? '') === '') { return 0; }
    $horas = max(1, (int)((config_app()['recordatorios']['horas_antes'] ?? 0) ?: 24));
    $tramos = [
        'antes' => ['c.due_date > UTC_TIMESTAMP(3) AND c.due_date <= DATE_ADD(UTC_TIMESTAMP(3), INTERVAL ? HOUR)', $horas],
        'vencida' => ['c.due_date <= UTC_TIMESTAMP(3) AND c.due_date > DATE_SUB(UTC_TIMESTAMP(3), INTERVAL ? DAY)', 1],
    ];
    $encolados = 0;
    foreach ($tramos as $tipo => [$donde, $valor]) {
        $cards = q("SELECT c.* FROM card c JOIN `list` l ON l.id = c.list_id
                    WHERE c.due_date IS NOT NULL AND (c.is_due_completed = 0 OR c.is_due_completed IS NULL) AND c.is_closed = 0
                      AND l.type IN ('active', 'closed') AND $donde ORDER BY c.id", [$valor])->fetchAll();
        foreach ($cards as $card) {
            $board = q1('SELECT * FROM board WHERE id = ?', [$card['board_id']]);
            if ($board === null) { continue; }
            foreach (destinatarios_recordatorio((string)$card['id']) as $usuario) {
                if (!correo_permitido((string)$usuario['id'])) { continue; }   // eligió no recibir correos: ni se anota
                // Primero se anota y solo si la fila es nueva se encola: prefiere perder un aviso a mandarlo dos veces.
                $nuevo = q('INSERT IGNORE INTO recordatorio_enviado (card_id, user_id, tipo, due_date, enviado) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(3))',
                    [$card['id'], $usuario['id'], $tipo, $card['due_date']])->rowCount() === 1;
                if (!$nuevo) { continue; }
                $c = correo_recordatorio($tipo, $card, $board, idioma_de($usuario));
                encolar_correo((string)$usuario['email'], $c['asunto'], $c['html'], $c['texto']);
                $encolados++;
            }
        }
    }
    return $encolados;
}

/** Usuarios activos que reciben el aviso de la tarjeta: sus miembros o, si no tiene, sus suscriptores. */
function destinatarios_recordatorio(string $cardId): array {
    foreach (['card_membership', 'card_subscription'] as $tabla) {
        $filas = q("SELECT DISTINCT u.* FROM `$tabla` t JOIN user_account u ON u.id = t.user_id
                    WHERE t.card_id = ? AND u.is_deactivated = 0 ORDER BY u.id", [$cardId])->fetchAll();
        if ($filas !== []) { return $filas; }
    }
    return [];
}
