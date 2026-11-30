<?php
declare(strict_types=1);

// ============================================================
//  Presentador: pasa una fila de la base (snake_case, tipos de PDO) a la forma
//  JSON que devuelve Planka (camelCase, ids como texto, booleanos reales,
//  fechas ISO con Z, JSON decodificado).
//  Los tipos de cada columna salen de presentar_meta.php, generado desde el
//  esquema con bin/generar_meta_presentar.php.
// ============================================================

/**
 * Deduce {tabla => {columna => tipo}} del schema.sql. Tipos: id, int, float, bool, fecha, json.
 * Las columnas de texto no se listan (pasan tal cual).
 */
function presentar_meta_desde_esquema(string $sql): array {
    $meta = [];
    preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\)\s*ENGINE/s', $sql, $tablas, PREG_SET_ORDER);
    foreach ($tablas as [, $tabla, $cuerpo]) {
        foreach (explode("\n", $cuerpo) as $linea) {
            if (!preg_match('/^\s*`(\w+)` (\w+)(\((\d+)\))?/', $linea, $c)) { continue; }
            [, $col, $tipo] = $c;
            $tipo = strtoupper($tipo);
            $t = match (true) {
                $tipo === 'BIGINT' => ($col === 'id' || str_ends_with($col, '_id')) ? 'id' : 'int',
                $tipo === 'INT' => 'int',
                $tipo === 'DOUBLE' => 'float',
                $tipo === 'TINYINT' => 'bool',
                $tipo === 'DATETIME' => 'fecha',
                $tipo === 'JSON' => 'json',
                default => null,
            };
            if ($t !== null) { $meta[$tabla][$col] = $t; }
        }
    }
    return $meta;
}

/** Metadatos de tipos (se cargan una vez). */
function presentar_meta(): array {
    static $meta = null;
    return $meta ??= require __DIR__ . '/presentar_meta.php';
}

/** snake_case -> camelCase (list_changed_at -> listChangedAt). */
function a_camel(string $s): string {
    return lcfirst(str_replace('_', '', ucwords($s, '_')));
}

/** DATETIME de MariaDB (UTC) -> ISO 8601 con milisegundos y Z, como el JSON de Planka. */
function fecha_iso(?string $f): ?string {
    if ($f === null || $f === '') { return null; }
    [$dia, $hora] = explode(' ', $f) + [1 => '00:00:00'];
    [$hms, $frac] = explode('.', $hora) + [1 => ''];
    return $dia . 'T' . $hms . '.' . str_pad(substr($frac, 0, 3), 3, '0') . 'Z';
}

/** Un valor según el tipo de su columna. */
function presentar_valor(mixed $v, ?string $tipo): mixed {
    if ($v === null) { return null; }
    return match ($tipo) {
        'id' => (string)$v,
        'int' => (int)$v,
        // JS no distingue 65536.0 de 65536: se manda entero si no tiene decimales.
        'float' => (floor((float)$v) === (float)$v && abs((float)$v) < 1e15) ? (int)$v : (float)$v,
        'bool' => (bool)$v,
        'fecha' => fecha_iso((string)$v),
        'json' => is_string($v) ? json_decode($v, true) : $v,
        default => $v,
    };
}

/**
 * Presenta una fila de $tabla. $usuarioActual (fila del usuario que hace el request)
 * sólo importa para user_account: decide qué campos privados/personales se ven.
 */
function presentar(string $tabla, array $fila, ?array $usuarioActual = null): array {
    $tipos = presentar_meta()[$tabla] ?? [];
    if ($tabla === 'user_account') {
        return presentar_usuario($fila, $tipos, $usuarioActual);
    }
    $sal = [];
    foreach ($fila as $col => $v) {
        $sal[a_camel($col)] = presentar_valor($v, $tipos[$col] ?? null);
    }
    return $sal;
}

const PRESENTAR_PERSONALES = ['language', 'subscribeToOwnCards', 'subscribeToCardWhenCommenting',
    'turnOffRecentCardHighlighting', 'enableFavoritesByDefault', 'defaultEditorMode',
    'defaultHomeView', 'defaultProjectsOrder'];

/** Usuario: reglas de api/helpers/users/present-one.js de Planka. */
function presentar_usuario(array $fila, array $tipos, ?array $actual): array {
    $cfg = config_app();
    $base = rtrim((string)($cfg['base_url'] ?? ''), '/');
    $omitir = ['password', 'api_key_hash', 'terms_signature', 'password_changed_at',
               'api_key_created_at', 'terms_accepted_at', 'avatar'];
    $sal = [];
    foreach ($fila as $col => $v) {
        if (!in_array($col, $omitir, true)) {
            $sal[a_camel($col)] = presentar_valor($v, $tipos[$col] ?? null);
        }
    }
    $av = presentar_valor($fila['avatar'] ?? null, 'json');
    $sal['avatar'] = $av ? [
        'url' => "$base/user-avatars/{$av['uploadedFileId']}/original.{$av['extension']}",
        'thumbnailUrls' => ['cover180' => "$base/user-avatars/{$av['uploadedFileId']}/cover-180.{$av['extension']}"],
    ] : null;
    $sal['language'] = ($fila['language'] ?? null) ?: (($cfg['idioma_defecto'] ?? '') ?: 'es-ES');

    if ($actual === null) { return $sal; }
    $esElMismo = (string)$actual['id'] === (string)$fila['id'];
    $esAdmin = ($actual['role'] ?? '') === 'admin';
    if (!$esElMismo && !$esAdmin) {
        return array_diff_key($sal, array_flip(array_merge(['email', 'apiKeyPrefix', 'isSsoUser'], PRESENTAR_PERSONALES)));
    }
    $admDefecto = ($cfg['admin_defecto_email'] ?? '') !== '' && $fila['email'] === $cfg['admin_defecto_email'];
    $bloq = [];
    if ($admDefecto || !empty($fila['is_sso_user'])) {
        // Con SSO el rol y el usuario vienen del IdP (oidcIgnoreRoles/Username apagados).
        array_push($bloq, 'email', 'password', 'name', 'role', 'username');
    }
    if (!empty($fila['is_sso_user'])) { $bloq[] = 'isSsoUser'; }   // el SSO está forzado (contrato grabado)
    $sal['isDefaultAdmin'] = $admDefecto;
    $sal['lockedFieldNames'] = $bloq;
    return $esElMismo ? $sal : array_diff_key($sal, array_flip(PRESENTAR_PERSONALES));
}

