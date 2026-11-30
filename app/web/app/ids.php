<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

// ============================================================
//  Generador de IDs idéntico al next_id() de Planka:
//    ((ms - 1567191600000) << 23) | (shard 1 << 10) | (secuencia % 1024)
//  Los IDs migrados siguen valiendo y los nuevos son siempre mayores.
//  Se devuelve texto para no perder precisión en el JSON de la API.
// ============================================================

/** Devuelve un ID nuevo como string; crece estrictamente dentro del mismo proceso. */
function nuevo_id(): string {
    static $ultMs = 0;
    static $ultSeq = -1;
    $epoca = 1567191600000;

    // La secuencia vive en la base, así que es compartida entre procesos.
    q('UPDATE id_secuencia SET v = LAST_INSERT_ID(v + 1)');
    $seq = (int)qv('SELECT LAST_INSERT_ID()') % 1024;

    $ms = (int)floor(microtime(true) * 1000);
    if ($ms < $ultMs) { $ms = $ultMs; }          // reloj que retrocede
    if ($ms === $ultMs && $seq <= $ultSeq) {
        // La secuencia dio la vuelta dentro del mismo milisegundo: esperar al siguiente.
        do {
            usleep(1000);
            $ms = (int)floor(microtime(true) * 1000);
        } while ($ms <= $ultMs);
    }
    $ultMs = $ms;
    $ultSeq = $seq;
    return (string)((($ms - $epoca) << 23) | (1 << 10) | $seq);
}
