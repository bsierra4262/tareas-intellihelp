<?php
declare(strict_types=1);

// ============================================================
//  Huella de los assets (la "versión" de la interfaz): va en las URL /assets/v/<huella>/..., en el arranque de la
//  SPA y en el header X-Tareas-Version de cada respuesta de la API (así una pestaña abierta antes de un deploy se
//  entera de que hay una versión nueva).
//  `bin/deploy.py app` escribe la huella (hash del contenido de assets/) en app/version_assets; sin ese archivo
//  (desarrollo, tests) se calcula de las fechas de modificación.
// ============================================================

const ASSETS_DIR = __DIR__ . '/../assets';
const VERSION_ASSETS_ARCHIVO = __DIR__ . '/version_assets';

/** Huella de 10 hex: la de $archivo si existe y es válida; si no, sha1(mtime más nueva + cantidad) de $dir. */
function assets_version_de(string $archivo, string $dir): string {
    $escrita = is_file($archivo) ? trim((string)@file_get_contents($archivo)) : '';
    if (preg_match('/^[0-9a-f]{10}$/', $escrita) === 1) { return $escrita; }
    $max = 0; $n = 0;
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) { continue; }
            $n++;
            $max = max($max, $f->getMTime());
        }
    }
    return substr(sha1($max . '|' . $n), 0, 10);
}

/** La huella de esta instalación (una vez por request). La URL /assets/v/<huella>/... la resuelve el .htaccess. */
function assets_version(): string {
    static $v = null;
    return $v ??= assets_version_de(VERSION_ASSETS_ARCHIVO, ASSETS_DIR);
}

/** Header con la versión de la interfaz, para que el cliente compare con la suya. */
function cabecera_version(): array {
    return ['X-Tareas-Version' => assets_version()];
}
