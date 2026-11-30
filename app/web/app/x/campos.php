<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/../api/campos.php';   // camino_campo, exigir_manager_campos

// ============================================================
//  xCustomField: tipo de un campo personalizado (Planka sólo guarda texto) y opciones de la lista.
// ============================================================

/** Tipo de la API => valor de x_campo.tipo. */
const X_TIPOS_CAMPO = ['text' => 'texto', 'number' => 'numero', 'date' => 'fecha', 'checkbox' => 'casilla', 'dropdown' => 'lista'];
const X_CAMPO_MAX_OPCIONES = 50;
const X_CAMPO_MAX_LARGO_OPCION = 128;

/** xCustomField {id, customFieldId, type, options}. */
function x_presentar_campo(string $campoId, ?array $fila): array {
    $opciones = isset($fila['opciones']) ? json_decode((string)$fila['opciones'], true) : null;
    return [
        'id' => $campoId, 'customFieldId' => $campoId,
        'type' => array_search($fila['tipo'] ?? 'texto', X_TIPOS_CAMPO, true) ?: 'text',
        'options' => is_array($opciones) ? array_values($opciones) : [],
    ];
}

/** xCustomFields de los campos $campoIds que tienen fila. */
function x_campos_de(array $campoIds): array {
    return array_map(fn($f) => x_presentar_campo((string)$f['custom_field_id'], $f),
        filas_en('x_campo', 'custom_field_id', $campoIds, 'custom_field_id'));
}

/** ¿Lista válida de opciones? Textos no vacíos, sin repetir, con tope de cantidad y largo. */
function x_opciones_validas(mixed $v): bool {
    if (!is_array($v) || !array_is_list($v) || count($v) > X_CAMPO_MAX_OPCIONES) { return false; }
    foreach ($v as $o) {
        if (!is_string($o) || trim($o) === '' || mb_strlen($o) > X_CAMPO_MAX_LARGO_OPCION) { return false; }
    }
    return count(array_unique($v)) === count($v);
}

/**
 * PATCH /api/x/custom-fields/:id {type, options?}. options sólo vale para 'dropdown' (en el resto se guarda null).
 * Permiso como Planka: campo de tablero o tarjeta -> editor del board; campo de grupo base -> manager del proyecto.
 */
function api_x_campo_actualizar(array $params): never {
    $u = usuario_api();
    $id = x_id($params);
    $camino = camino_campo($id);
    if ($camino === null) { error_api(404, 'E_NOT_FOUND', 'Custom field not found'); }
    if (isset($camino['base'])) {
        exigir_manager_campos($u, $camino['project'], 'Custom field not found');
        $boards = array_map('strval', q('SELECT id FROM board WHERE project_id = ?', [$camino['project']['id']])->fetchAll(PDO::FETCH_COLUMN));
    } else {
        x_exigir_editar($u, (string)$camino['board']['id']);
        $boards = [(string)$camino['board']['id']];
    }
    $in = leer_entrada([], [
        'type' => ['en' => array_keys(X_TIPOS_CAMPO), 'requerido' => true],
        'options' => ['tipo' => 'json', 'custom' => 'x_opciones_validas'],
    ]);

    $opciones = $in['type'] === 'dropdown' ? json_encode($in['options'] ?? [], JSON_UNESCAPED_UNICODE) : null;
    q('INSERT INTO x_campo (custom_field_id, tipo, opciones) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE tipo = VALUES(tipo), opciones = VALUES(opciones)',
        [$id, X_TIPOS_CAMPO[$in['type']], $opciones]);
    $item = x_presentar_campo($id, q1('SELECT * FROM x_campo WHERE custom_field_id = ?', [$id]));
    foreach ($boards as $b) { x_registrar_cambio($b, 'customField', $id, $item); }
    json(200, ['item' => $item]);
}
