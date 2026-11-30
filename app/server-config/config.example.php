<?php
// Copiá este archivo a config.php (que está en .gitignore) y completá los valores.
return [
    'db' => ['host' => '', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => ''],
    'base_url'   => '',
    'secret_key' => '',
    'oidc' => [
        'issuer' => '', 'client_id' => '', 'client_secret' => '',
        'scopes' => '', 'roles_attribute' => '',
        'admin_roles' => [], 'project_owner_roles' => [], 'board_user_roles' => [],
    ],
    // SMTP de Google con clave de aplicación. clave_app vacía = correo apagado. solo_a: si tiene valor, todo el correo va a esa dirección (pruebas).
    'correo' => ['host' => 'smtp.gmail.com', 'puerto' => 587, 'usuario' => '', 'remitente' => '', 'nombre_remitente' => 'Tareas IntelliHelp', 'clave_app' => '', 'solo_a' => '', 'descartar_dias' => 7],   // descartar_dias: con el correo apagado, los pendientes de más de N días se descartan
    'recordatorios' => ['horas_antes' => 24],
    'datos_dir' => '',
    // Backup diario (PHP puro). dir vacío = ~/tareas_backups/<carpeta del sitio>, fuera del webroot. dias = cuántos días se guardan.
    'backup' => ['dir' => '', 'dias' => 14],
    'subidas' => ['max_bytes' => 26214400],   // 25 MB por archivo
];
