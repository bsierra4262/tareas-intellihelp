<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  Aviso de espejos que se van en cascada (FK ON DELETE CASCADE de x_espejo): borrar la tarjeta origen, la lista o el
//  tablero que los muestra no pasa por DELETE /api/x/mirrors/:id. Los handlers de Planka llaman a esto ANTES de borrar
//  (una línea): junta los espejos afectados y, después del commit, emite xMirrorDelete al tablero de cada uno.
// ============================================================

/** $columna: 'card_id' (tarjetas origen) o 'list_id' (listas que los muestran). */
function x_espejos_avisar_borrado(string $columna, array $ids): void {
    if ($ids === [] || !in_array($columna, ['card_id', 'list_id'], true)) { return; }
    $filas = q("SELECT e.id, l.board_id AS tablero FROM x_espejo e JOIN list l ON l.id = e.list_id
                WHERE e.`$columna` IN (" . marcas(count($ids)) . ')', array_values(array_map('strval', $ids)))->fetchAll();
    if ($filas === []) { return; }
    tras_commit(function () use ($filas) {
        foreach ($filas as $f) { x_registrar_cambio((string)$f['tablero'], 'mirror', (string)$f['id'], null); }
    });
}
