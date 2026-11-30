<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/colas.php';
require_once __DIR__ . '/archivos.php';
require_once __DIR__ . '/correo/smtp.php';
require_once __DIR__ . '/correo/enviar.php';
require_once __DIR__ . '/recordatorios.php';
require_once __DIR__ . '/webhooks_envio.php';
require_once __DIR__ . '/servicios_aviso.php';
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/api/cambios.php';

// ============================================================
//  Lo que corre bin/cron.php cada minuto (la lógica vive acá para poder probarla).
//  Con un flock sobre datos_dir/cron.lock: dos cron nunca se pisan.
//    cada minuto  correo, webhooks, avisos, recordatorios   (antes, se rescatan las filas colgadas en `enviando`)
//    cada hora    purgas (cambios, api_uso, api_falla, colas, session, uploaded_file huérfanos)
//    cada día     backup, después de las 03:00 de Buenos Aires
//  Cada tarea va en su propio try/catch: una que tira no corta las demás ni se anota en cron_estado.
//  Las tareas horarias y la diaria, si tiran, esperan una hora antes de reintentar.
// ============================================================

/** Nombres de las tareas (también los de --solo). */
const CRON_TAREAS = ['correo', 'webhooks', 'avisos', 'recordatorios', 'purgas', 'backup'];

/** Pasados estos segundos de la corrida no se arranca ningún envío más: un destino lento no puede estirar la corrida más allá del minuto. */
const CRON_LIMITE_ENVIOS_SEG = 40;

/** Cada cola tiene su parte del plazo (segundos desde el inicio de la corrida): un SMTP lento no deja sin turno a webhooks y avisos. */
const CRON_LIMITE_CORREO_SEG = 20;
const CRON_LIMITE_WEBHOOKS_SEG = 30;

/** Minutos de espera antes de reintentar una tarea horaria o diaria que tiró. */
const CRON_ESPERA_FALLA_MIN = 60;

const CRON_ARCHIVO_GRACIA_HORAS = 1;   // un uploaded_file en 0 referencias se borra recién pasada esta hora (da tiempo a que lo enganchen)

/**
 * Corre las tareas que tocan en $ahora (o solo $solo, aunque no toque). Devuelve nombre => resultado
 * (cuántas filas o correos movió; -1 si la tarea tiró). Con el lock tomado devuelve ['bloqueado' => 1].
 */
function cron_correr(DateTimeImmutable $ahora, ?string $solo = null): array {
    if ($solo !== null && !in_array($solo, CRON_TAREAS, true)) {
        throw new InvalidArgumentException('tarea desconocida: ' . $solo . ' (' . implode(', ', CRON_TAREAS) . ')');
    }
    $dir = datos_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) { throw new RuntimeException("no puedo crear $dir"); }
    $lock = fopen($dir . '/cron.lock', 'c');
    if ($lock === false) { throw new RuntimeException('no puedo abrir cron.lock'); }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return ['bloqueado' => 1];
    }
    try {
        return cron_tareas($ahora, $solo);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Las tareas en sí, ya con el lock tomado. */
function cron_tareas(DateTimeImmutable $ahora, ?string $solo): array {
    $inicio = microtime(true);
    $cfgCorreo = (array)(config_app()['correo'] ?? []);
    $correoPrendido = (string)($cfgCorreo['clave_app'] ?? '') !== '';

    $tareas = [   // nombre => [frecuencia, función]
        'correo' => ['minuto', fn() => $correoPrendido
            ? enviar_correos_pendientes(20, $inicio + CRON_LIMITE_CORREO_SEG)
            : colas_descartar_correo((int)($cfgCorreo['descartar_dias'] ?? 0) ?: 7)],
        'webhooks' => ['minuto', fn() => enviar_webhooks_pendientes(50, $inicio + CRON_LIMITE_WEBHOOKS_SEG)],
        'avisos' => ['minuto', fn() => enviar_avisos_pendientes(50, $inicio + CRON_LIMITE_ENVIOS_SEG)],
        'recordatorios' => ['minuto', fn() => encolar_recordatorios()],
        'purgas' => ['hora', 'cron_purgas'],
        'backup' => ['dia', function () { hacer_backup(); return 1; }],
    ];

    $res = [];
    // Las filas que un cron muerto dejó en `enviando` vuelven a la cola antes de mandar nada.
    if ($solo === null || in_array($solo, ['correo', 'webhooks', 'avisos'], true)) {
        try { $res['rescatadas'] = colas_rescatar(); }
        catch (Throwable $e) { error_log('cron rescatar: ' . $e->getMessage()); $res['rescatadas'] = -1; }
    }
    foreach ($tareas as $nombre => [$frecuencia, $funcion]) {
        if ($solo !== null ? $solo !== $nombre : !cron_toca($nombre, $frecuencia, $ahora)) { continue; }
        try {
            $res[$nombre] = (int)$funcion();
            cron_anotar($nombre, $ahora);
        } catch (Throwable $e) {
            error_log("cron $nombre: " . $e->getMessage());
            $res[$nombre] = -1;
            if ($frecuencia !== 'minuto') {
                try { cron_anotar($nombre . '_falla', $ahora); } catch (Throwable) {}
            }
        }
    }
    return $res;
}

/** ¿Le toca correr a la tarea en $ahora? */
function cron_toca(string $tarea, string $frecuencia, DateTimeImmutable $ahora): bool {
    if ($frecuencia === 'minuto') { return true; }
    $utc = $ahora->setTimezone(new DateTimeZone('UTC'));
    $falla = qv('SELECT ultima FROM cron_estado WHERE tarea = ?', [$tarea . '_falla']);
    if ($falla !== null && (string)$falla > $utc->modify('-' . CRON_ESPERA_FALLA_MIN . ' minutes')->format('Y-m-d H:i:s.v')) { return false; }
    $ultima = qv('SELECT ultima FROM cron_estado WHERE tarea = ?', [$tarea]);
    if ($frecuencia === 'hora') {   // una vez por hora de reloj: la de las 10:00 corre a las 10:00 y no otra vez hasta las 11:00
        return $ultima === null || (string)$ultima < $utc->format('Y-m-d H:00:00.000');
    }
    // 'dia': después de las 03:00 de Buenos Aires y solo si hoy todavía no corrió
    $ba = $ahora->setTimezone(new DateTimeZone('America/Argentina/Buenos_Aires'));
    if ((int)$ba->format('G') < 3) { return false; }
    return $ultima === null
        || (new DateTimeImmutable((string)$ultima, new DateTimeZone('UTC')))->setTimezone($ba->getTimezone())->format('Y-m-d') < $ba->format('Y-m-d');
}

function cron_anotar(string $tarea, DateTimeImmutable $ahora): void {
    q('INSERT INTO cron_estado (tarea, ultima) VALUES (?, ?) ON DUPLICATE KEY UPDATE ultima = VALUES(ultima)',
        [$tarea, $ahora->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v')]);
}

/** Todas las purgas. Cada una corre aunque otra falle; si alguna tiró, tira la primera al final. Devuelve cuántas filas borró en total. */
function cron_purgas(): int {
    $purgas = [
        'purgar_cambios',
        'purgar_api_uso',
        'colas_purgar',
        fn() => q('DELETE FROM api_falla WHERE ts < UTC_TIMESTAMP(3) - INTERVAL ' . AUTH_VENTANA_MIN . ' MINUTE')->rowCount(),
        fn() => q('DELETE FROM session WHERE created_at < UTC_TIMESTAMP(3) - INTERVAL ' . SESION_VENCE_DIAS . ' DAY
                      OR deleted_at < UTC_TIMESTAMP(3) - INTERVAL 30 DAY')->rowCount(),
        'cron_purgar_archivos',
    ];
    $total = 0;
    $primera = null;
    foreach ($purgas as $p) {
        try { $total += (int)$p(); }
        catch (Throwable $e) { error_log('cron purgas: ' . $e->getMessage()); $primera ??= $e; }
    }
    if ($primera !== null) { throw $primera; }
    return $total;
}

/** Borra los uploaded_file sin referencias (fila y carpeta). Devuelve cuántos. */
function cron_purgar_archivos(): int {
    $filas = q('SELECT id, type FROM uploaded_file WHERE references_total = 0
                AND (COALESCE(updated_at, created_at) IS NULL OR COALESCE(updated_at, created_at) < UTC_TIMESTAMP(3) - INTERVAL ' . CRON_ARCHIVO_GRACIA_HORAS . ' HOUR)
                ORDER BY id LIMIT 500')->fetchAll();
    $n = 0;
    foreach ($filas as $f) {
        if (cron_purgar_archivo($f)) { $n++; }
    }
    return $n;
}

/** Borra un uploaded_file huérfano ($f = id y type leídos antes). Primero la fila, con la condición: si alguien lo volvió a enganchar mientras tanto, no se toca la carpeta. */
function cron_purgar_archivo(array $f): bool {
    try { $dir = dir_uploaded_file((string)$f['type'], (string)$f['id']); }
    catch (InvalidArgumentException) { return false; }   // tipo que no guarda carpeta propia: se deja
    if (q('DELETE FROM uploaded_file WHERE id = ? AND references_total = 0', [$f['id']])->rowCount() !== 1) { return false; }
    borrar_directorio($dir);
    if (is_dir($dir)) { error_log('cron: no pude borrar ' . $dir); }
    return true;
}

/**
 * Punto de entrada de bin/cron.php. $argv: --app <ruta> (lo usa bin/cron.php), --solo <tarea>, --probar-correo <email>.
 * Devuelve el código de salida: 0 bien, 1 falló (o no es CLI), 2 argumentos mal.
 */
function cron_main(array $argv, string $sapi = PHP_SAPI): int {
    if ($sapi !== 'cli') { return 1; }
    $valor = function (string $opcion) use ($argv): ?string {
        $i = array_search($opcion, $argv, true);
        return $i === false ? null : (string)($argv[$i + 1] ?? '');
    };
    $solo = $valor('--solo');
    $probar = $valor('--probar-correo');
    try {
        if ($probar !== null) { return cron_probar_correo($probar); }
        if ($solo !== null && !in_array($solo, CRON_TAREAS, true)) {
            echo 'Tarea desconocida: ' . $solo . '. Opciones: ' . implode(', ', CRON_TAREAS) . "\n";
            return 2;
        }
        $res = cron_correr(new DateTimeImmutable('now', new DateTimeZone('UTC')), $solo);
    } catch (Throwable $e) {
        error_log('cron: ' . $e->getMessage());
        echo 'cron falló: ' . $e->getMessage() . "\n";
        return 1;
    }
    if ($solo !== null) {   // las corridas normales (cada minuto) no imprimen nada
        echo implode(' ', array_map(fn($k, $v) => "$k=$v", array_keys($res), $res)) . "\n";
    }
    return in_array(-1, $res, true) ? 1 : 0;
}

/** --probar-correo <email>: manda un correo de prueba con la config real. Sin clave_app dice "correo apagado". */
function cron_probar_correo(string $para): int {
    if (filter_var($para, FILTER_VALIDATE_EMAIL) === false) {
        echo "Falta una dirección válida: --probar-correo <email>\n";
        return 1;
    }
    $cfg = (array)(config_app()['correo'] ?? []);
    if ((string)($cfg['clave_app'] ?? '') === '') {
        echo "correo apagado\n";
        return 0;
    }
    try {
        smtp_enviar($cfg, $para, 'Prueba de correo - Tareas IntelliHelp', '<p>Si lees esto, el correo de Tareas IntelliHelp funciona.</p>', 'Si lees esto, el correo de Tareas IntelliHelp funciona.');
    } catch (Throwable $e) {
        echo 'No se pudo mandar la prueba: ' . $e->getMessage() . "\n";
        return 1;
    }
    echo "Correo de prueba enviado a $para\n";
    return 0;
}
