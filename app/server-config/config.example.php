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
    'correo' => ['remitente' => '', 'clave_app' => '', 'solo_a' => ''],
    'datos_dir' => '',
    'subidas' => ['max_bytes' => 26214400],   // 25 MB por archivo
];
