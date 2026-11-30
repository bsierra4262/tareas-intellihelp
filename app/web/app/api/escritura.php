<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';

// ============================================================
//  Utilidades de las rutas de escritura: transacciones, INSERT/UPDATE genéricos,
//  posiciones (insertToPositionables de Planka) y caminos hasta el proyecto.
// ============================================================

/**
 * Corre $f dentro de una transacción (commit si termina, rollback si tira). Los ids se generan ANTES de llamar.
 * Lo que $f deje en cola con tras_commit() corre después del commit y se descarta si hay rollback.
 */
function en_transaccion(callable $f): mixed {
    $GLOBALS['_tras_commit'] = [];
    db()->beginTransaction();
    try {
        $r = $f();
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) { db()->rollBack(); }
        $GLOBALS['_tras_commit'] = [];
        throw $e;
    }
    $pendientes = $GLOBALS['_tras_commit'];
    $GLOBALS['_tras_commit'] = [];
    foreach ($pendientes as $pendiente) {
        try { $pendiente(); } catch (Throwable $e) { error_log('tras_commit: ' . $e->getMessage()); }   // la escritura ya se hizo
    }
    return $r;
}

/**
 * Efectos que no se pueden deshacer (borrar archivos del disco): dentro de una transacción esperan al commit;
 * si se revierte, no corren. Fuera de una transacción corren en el momento.
 */
function tras_commit(callable $f): void {
    if (db()->inTransaction()) { $GLOBALS['_tras_commit'][] = $f; }
    else { $f(); }
}

/**
 * Corre $f; si la base rechaza por clave duplicada (SQLSTATE 23000, código 1062) responde 409 con $mensaje.
 * Cubre la carrera de las membresías: dos pedidos pasan juntos la verificación previa y el segundo
 * choca contra el UNIQUE; tiene que dar el mismo 409 que la verificación, no un 500.
 */
function o_409_si_duplicado(callable $f, string $mensaje): mixed {
    try {
        return $f();
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? '') === '23000' && (int)($e->errorInfo[1] ?? 0) === 1062) {
            error_api(409, 'E_CONFLICT', $mensaje);
        }
        throw $e;
    }
}

/** Valor listo para un parámetro PDO. */
function valor_db(mixed $v): mixed {
    return is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (is_bool($v) ? (int)$v : $v);
}

/** INSERT de una fila; created_at se pone con la hora UTC de la base (updated_at queda NULL, como Planka). */
function insertar_fila(string $tabla, array $campos): void {
    $cols = []; $vals = []; $params = [];
    foreach ($campos as $c => $v) {
        $cols[] = "`$c`"; $vals[] = '?'; $params[] = valor_db($v);
    }
    $cols[] = '`created_at`'; $vals[] = 'UTC_TIMESTAMP(3)';
    q("INSERT INTO `$tabla` (" . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')', $params);
}

/** UPDATE por id; siempre toca updated_at (el autoUpdatedAt de Waterline). Devuelve la fila nueva. */
function actualizar_fila(string $tabla, string $id, array $campos): array {
    $sets = ['`updated_at` = UTC_TIMESTAMP(3)']; $params = [];
    foreach ($campos as $c => $v) {
        $sets[] = "`$c` = ?";
        $params[] = valor_db($v);
    }
    $params[] = $id;
    q("UPDATE `$tabla` SET " . implode(', ', $sets) . ' WHERE id = ?', $params);
    return q1("SELECT * FROM `$tabla` WHERE id = ?", [$id]);
}

/** DELETE de las filas de $tabla cuya $columna está en $ids. */
function borrar_en(string $tabla, string $columna, array $ids): void {
    if ($ids === []) { return; }
    q("DELETE FROM `$tabla` WHERE `$columna` IN (" . marcas(count($ids)) . ')', array_values($ids));
}

/** Ids (strings) de la columna `id` de $tabla donde $columna está en $ids. */
function ids_en(string $tabla, string $columna, array $ids): array {
    if ($ids === []) { return []; }
    return array_map('strval', array_column(
        q("SELECT id FROM `$tabla` WHERE `$columna` IN (" . marcas(count($ids)) . ')', array_values($ids))->fetchAll(), 'id'));
}

// Listas con posición (kanban): las únicas que llevan tarjetas ordenadas. archive y trash no.
const LISTAS_FINITAS = ['active', 'closed'];

const POSICION_SALTO = 16384;       // 2 ** 14
const POSICION_MIN_SALTO = 0.125;
const POSICION_MAXIMA = 2 ** 50;

/** Clave de array estable para una posición (un float como clave se truncaría a int). */
function clave_pos(float $p): string { return sprintf('%.17g', $p); }

/**
 * Dónde cae una posición pedida entre registros existentes ([{id, position}] ya ordenados) y qué registros
 * hay que correr para hacerle lugar. Mismo algoritmo que insertToPositionables de Planka.
 * Devuelve ['position' => float, 'repositions' => [['id' => string, 'position' => float], ...]].
 */
function insertar_en_posicion(float $pedida, array $registros): array {
    $bajos = []; $altos = [];
    foreach ($registros as $r) {
        $p = (float)$r['position'];
        if ($p <= $pedida) { $bajos[] = $p; } else { $altos[] = $p; }
    }

    // findBeginnings: hacia atrás desde la pedida mientras haya menos de MIN_SALTO de aire
    $pos = [...$bajos, $pedida];
    array_unshift($pos, 0.0);
    $prev = array_pop($pos);
    $comienzos = [$prev];
    for ($i = count($pos) - 1; $i >= 0; $i--) {
        if ($prev - POSICION_MIN_SALTO >= $pos[$i]) { break; }
        $prev = $pos[$i];
        array_unshift($comienzos, $prev);
    }

    $mapa = mapa_reposiciones([...$comienzos, ...$altos]) ?? mapa_reposiciones_total([...$bajos, $pedida, ...$altos]);

    $k = clave_pos($pedida);
    $posicion = isset($mapa[$k]) ? (array_pop($mapa[$k]) ?? $pedida) : $pedida;

    $reposiciones = [];
    for ($i = count($registros) - 1; $i >= 0; $i--) {
        $kr = clave_pos((float)$registros[$i]['position']);
        if (empty($mapa[$kr])) { continue; }
        array_unshift($reposiciones, ['id' => (string)$registros[$i]['id'], 'position' => array_pop($mapa[$kr])]);
    }
    return ['position' => $posicion, 'repositions' => $reposiciones];
}

/** getRepositionsMap: null si no alcanza el espacio (hay que renumerar todo). */
function mapa_reposiciones(array $posiciones): ?array {
    $mapa = [];
    if (count($posiciones) <= 1) {
        return (isset($posiciones[0]) && $posiciones[0] > POSICION_MAXIMA) ? null : $mapa;
    }
    $prev = array_shift($posiciones);
    for ($i = 0; $i < count($posiciones); $i++) {
        $p = $posiciones[$i];
        $sig = $posiciones[$i + 1] ?? null;
        if ($prev + POSICION_MIN_SALTO <= $p) { break; }
        if ($sig !== null && $prev + POSICION_MIN_SALTO * 2 <= $sig) {
            $mapa[clave_pos($p)][] = $prev + ($sig - $prev) / 2;
            break;
        }
        $prev += POSICION_SALTO;
        if ($prev > POSICION_MAXIMA) { return null; }
        $mapa[clave_pos($p)][] = $prev;
    }
    return $mapa;
}

/** getFullRepositionsMap: renumera todo con saltos parejos. */
function mapa_reposiciones_total(array $posiciones): array {
    $mapa = [];
    foreach ($posiciones as $i => $p) { $mapa[clave_pos($p)][] = (float)(POSICION_SALTO * ($i + 1)); }
    return $mapa;
}

/** Aplica las reposiciones de insertar_en_posicion sobre $tabla. */
function aplicar_reposiciones(string $tabla, array $reposiciones): void {
    foreach ($reposiciones as $r) { actualizar_fila($tabla, $r['id'], ['position' => $r['position']]); }
}

/** Fila del usuario si existe y está activo; si no, null. */
function usuario_activo(string $id): ?array {
    return q1('SELECT * FROM user_account WHERE id = ? AND is_deactivated = 0', [$id]);
}

/** 404 sin mensaje (el res.notFound() pelado de Planka). */
function no_encontrado_pelado(): never {
    json(404, ['code' => 'E_NOT_FOUND']);
}

/** ['board' => ..., 'project' => ...] de un board, o null (getPathToProjectById). */
function camino_board(string $boardId): ?array {
    $b = q1('SELECT * FROM board WHERE id = ?', [$boardId]);
    $p = $b === null ? null : q1('SELECT * FROM project WHERE id = ?', [$b['project_id']]);
    return $p === null ? null : ['board' => $b, 'project' => $p];
}

/** ['list', 'board', 'project'] de una lista, o null. */
function camino_lista(string $listId): ?array {
    $l = q1('SELECT * FROM list WHERE id = ?', [$listId]);
    $c = $l === null ? null : camino_board((string)$l['board_id']);
    return $c === null ? null : ['list' => $l, ...$c];
}

/** ['card', 'list', 'board', 'project'] de una tarjeta, o null. */
function camino_tarjeta(string $cardId): ?array {
    $t = q1('SELECT * FROM card WHERE id = ?', [$cardId]);
    $c = $t === null ? null : camino_lista((string)$t['list_id']);
    return $c === null ? null : ['card' => $t, ...$c];
}

/**
 * Membresía del usuario en el board con el rol de edición exigido por las rutas de escritura:
 * sin membresía -> 404 con $noEncontrado (el "forbidden" de Planka); viewer -> 403 "Not enough rights".
 */
function exigir_editor(array $u, string $boardId, string $noEncontrado): array {
    $m = membresia_board((string)$u['id'], $boardId);
    if ($m === null) { error_api(404, 'E_NOT_FOUND', $noEncontrado); }
    if ($m['role'] !== 'editor') { error_api(403, 'E_FORBIDDEN', 'Not enough rights'); }
    return $m;
}
