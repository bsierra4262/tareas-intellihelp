<?php
// Copiá este archivo a config.php (que está en .gitignore) y completá los valores.
// Todo va vacío a propósito: acá nunca van claves reales (viven en ~/tareas_config/<carpeta>.php y en el repo privado -claves).
// Lo que queda vacío usa el valor por defecto que se indica en cada comentario.
return [
    'db' => ['host' => '', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => ''],
    'base_url'   => '',
    'secret_key' => '',
    'oidc' => [
        'issuer' => '', 'client_id' => '', 'client_secret' => '',
        'scopes' => '', 'roles_attribute' => '',
        'admin_roles' => [], 'project_owner_roles' => [], 'board_user_roles' => [],
    ],
    // Email del usuario que entra siempre como administrador (el "admin por defecto"). Vacío = ninguno.
    'admin_defecto_email' => '',
    // Idioma de los correos y de la interfaz para quien no eligió uno. Vacío = es-ES.
    'idioma_defecto' => '',
    // SMTP de Google con clave de aplicación. clave_app vacía = correo apagado.
    // host vacío = smtp.gmail.com. puerto vacío = 587. nombre_remitente vacío = sin nombre.
    // solo_a: si tiene valor, TODO el correo va a esa dirección (modo de pruebas).
    // descartar_dias: con el correo apagado, los pendientes de más de N días se descartan (vacío = 7).
    'correo' => ['host' => '', 'puerto' => '', 'usuario' => '', 'remitente' => '', 'nombre_remitente' => '', 'clave_app' => '', 'solo_a' => '', 'descartar_dias' => ''],
    // Cuántas horas antes del vencimiento se avisa una tarjeta (vacío = 24).
    'recordatorios' => ['horas_antes' => ''],
    // Carpeta de los archivos subidos, fuera del webroot (por ejemplo ~/tareas_datos/<destino>).
    'datos_dir' => '',
    // Backup diario (PHP puro). dir vacío = ~/tareas_backups/<carpeta del sitio>, fuera del webroot. dias vacío = 14.
    'backup' => ['dir' => '', 'dias' => ''],
    // Máximo por archivo subido, en bytes (vacío = 26214400, 25 MB).
    'subidas' => ['max_bytes' => ''],
    // Clave pública VAPID (base64url) para las notificaciones push del navegador. Vacío = push apagado. La privada NO va acá.
    'vapid_publica' => '',
];
