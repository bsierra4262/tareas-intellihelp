<?php
declare(strict_types=1);

// ============================================================
//  Registro de extras del tablero: cada módulo de fase 2 (votos, espejos...) suma una clave al
//  `included` de GET /api/x/boards/:id sin tocar x/tableros.php.
// ============================================================

/**
 * Registra $fn bajo $clave: $fn(string $boardId, array $u): array (lista de ítems que van en included[$clave]).
 * Registrar dos veces la misma clave reemplaza la anterior.
 */
function x_extras_registrar(string $clave, callable $fn): void {
    $GLOBALS['_x_extras'][$clave] = $fn;
}

/** clave => ítems de todos los extras registrados, para el board $boardId visto por $u (ya verificado). */
function x_extras_tablero(string $boardId, array $u): array {
    $sal = [];
    foreach ($GLOBALS['_x_extras'] ?? [] as $clave => $fn) {
        $sal[$clave] = $fn($boardId, $u);
    }
    return $sal;
}
