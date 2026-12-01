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
    // max_dia: tope de correos por día de Buenos Aires (vacío = 300); al llegar, los pendientes salen al día siguiente.
    'correo' => ['host' => '', 'puerto' => '', 'usuario' => '', 'remitente' => '', 'nombre_remitente' => '', 'clave_app' => '', 'solo_a' => '', 'descartar_dias' => '', 'max_dia' => ''],
    // Cuántas horas antes del vencimiento se avisa una tarjeta (vacío = 24).
    'recordatorios' => ['horas_antes' => ''],
    // Carpeta de los archivos subidos, fuera del webroot (por ejemplo ~/tareas_datos/<destino>).
    'datos_dir' => '',
    // Backup (PHP puro): la base todos los días, los archivos los domingos. dir vacío = ~/tareas_backups/<carpeta del sitio>,
    // fuera del webroot. dias = cuántas bases diarias se guardan (vacío = 14). copias_archivos = cuántos zips semanales (vacío = 4).
    'backup' => ['dir' => '', 'dias' => '', 'copias_archivos' => ''],
    // Máximo por archivo subido, en bytes (vacío = 26214400, 25 MB).
    'subidas' => ['max_bytes' => ''],
    // Correo a tablero (IMAP, sólo lectura). APAGADO salvo activo = true (vacío o false = apagado: el cron no se conecta).
    // usuario = la casilla (p. ej. la de ITHOS); las direcciones de los tableros son <usuario>+t<token>@<dominio>.
    // clave = contraseña de aplicación de Google (la misma de correo.clave_app si es la misma cuenta).
    // host vacío = imap.gmail.com. port vacío = 993 (IMAPS).
    // Sólo se leen los mensajes a <usuario>+t<token>@: nada de la casilla se marca, mueve ni borra.
    'imap' => ['activo' => '', 'host' => '', 'port' => '', 'usuario' => '', 'clave' => ''],
    // Notificaciones push del navegador (VAPID). El par lo genera `php bin/generar_vapid.php` y se carga SÓLO en la config del
    // servidor y en el repo privado -claves (nunca en este repo). Con alguna de las dos vacía, push queda apagado.
    // vapid_sujeto vacío = mailto:sistemas@intellihelp.tech (el contacto que ven los servicios de push).
    'vapid_publica' => '',
    'vapid_privada' => '',
    'vapid_sujeto' => '',
];
