<?php
declare(strict_types=1);

// ============================================================
//  Tabla de rutas de la API (mismos patrones que Planka). index.php la carga;
//  cada tarea suma sus rutas acá.
// ============================================================

require_once __DIR__ . '/api/proyectos.php';
require_once __DIR__ . '/api/tableros.php';

ruta('GET', '/api/projects', 'api_proyectos_index');
ruta('GET', '/api/boards/:id', 'api_tablero_ver');
