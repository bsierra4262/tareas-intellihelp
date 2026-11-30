<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/sistema.php';   // RUTAS_PUBLICAS, VERSION_PLANKA

// ============================================================
//  Documento OpenAPI 3.0.3 generado recorriendo la tabla de rutas ($GLOBALS['_rutas']).
//  GET /swagger.json (ruta de Planka) y GET /api/docs (propia) devuelven el mismo documento.
//  Sin interfaz Swagger UI: en producción no hay CDN. Las descripciones son propias.
// ============================================================

/** Resumen en español de cada handler. Una ruta nueva sin entrada acá hace fallar test/api_docs_test.php. */
function docs_resumenes(): array {
    return [
        // Proyectos, tableros y listas
        'api_proyectos_index' => 'Lista los proyectos visibles para quien consulta',
        'api_proyecto_ver' => 'Devuelve un proyecto con sus tableros, miembros y fondos',
        'api_proyecto_crear' => 'Crea un proyecto',
        'api_proyecto_actualizar' => 'Modifica un proyecto',
        'api_proyecto_borrar' => 'Elimina un proyecto con todo su contenido',
        'api_project_manager_crear' => 'Agrega un responsable al proyecto',
        'api_project_manager_borrar' => 'Quita un responsable del proyecto',
        'api_fondo_crear' => 'Sube una imagen de fondo para el proyecto',
        'api_fondo_borrar' => 'Elimina una imagen de fondo',
        'api_tablero_ver' => 'Devuelve un tablero con listas, tarjetas y datos incluidos',
        'api_tablero_crear' => 'Crea un tablero dentro de un proyecto',
        'api_tablero_actualizar' => 'Modifica un tablero',
        'api_tablero_borrar' => 'Elimina un tablero',
        'api_lista_crear' => 'Crea una lista en un tablero',
        'api_lista_ver' => 'Devuelve una lista con sus tarjetas',
        'api_lista_actualizar' => 'Modifica o mueve una lista',
        'api_lista_borrar' => 'Elimina una lista',
        'api_lista_ordenar' => 'Ordena las tarjetas de una lista según un criterio',
        'api_lista_mover_tarjetas' => 'Mueve todas las tarjetas de una lista a otra',
        'api_lista_vaciar' => 'Borra todas las tarjetas de una lista',
        'api_board_membership_crear' => 'Agrega un miembro al tablero',
        'api_board_membership_actualizar' => 'Cambia el rol o los permisos de un miembro del tablero',
        'api_board_membership_borrar' => 'Quita un miembro del tablero',
        // Tarjetas y etiquetas
        'api_tarjeta_crear' => 'Crea una tarjeta en una lista',
        'api_tarjetas_index' => 'Lista las tarjetas de una lista',
        'api_tarjeta_ver' => 'Devuelve una tarjeta con sus datos incluidos',
        'api_tarjeta_actualizar' => 'Modifica, mueve o archiva una tarjeta',
        'api_tarjeta_borrar' => 'Elimina una tarjeta',
        'api_tarjeta_duplicar' => 'Crea una copia de una tarjeta',
        'api_tarjeta_leer_notificaciones' => 'Marca como leídas las notificaciones de una tarjeta',
        'api_card_membership_crear' => 'Asigna un usuario a una tarjeta',
        'api_card_membership_borrar' => 'Quita a un usuario de una tarjeta',
        'api_etiqueta_crear' => 'Crea una etiqueta en un tablero',
        'api_etiqueta_actualizar' => 'Modifica una etiqueta',
        'api_etiqueta_borrar' => 'Elimina una etiqueta',
        'api_card_label_crear' => 'Pone una etiqueta a una tarjeta',
        'api_card_label_borrar' => 'Saca una etiqueta de una tarjeta',
        // Campos personalizados
        'api_grupo_base_crear' => 'Crea un grupo base de campos personalizados en un proyecto',
        'api_grupo_base_actualizar' => 'Modifica un grupo base de campos personalizados',
        'api_grupo_base_borrar' => 'Elimina un grupo base de campos personalizados',
        'api_grupo_campos_crear_en_board' => 'Crea un grupo de campos personalizados en un tablero',
        'api_grupo_campos_crear_en_tarjeta' => 'Crea un grupo de campos personalizados en una tarjeta',
        'api_grupo_campos_ver' => 'Devuelve un grupo de campos personalizados',
        'api_grupo_campos_actualizar' => 'Modifica un grupo de campos personalizados',
        'api_grupo_campos_borrar' => 'Elimina un grupo de campos personalizados',
        'api_campo_crear_en_base' => 'Crea un campo en un grupo base',
        'api_campo_crear_en_grupo' => 'Crea un campo en un grupo de campos',
        'api_campo_actualizar' => 'Modifica un campo personalizado',
        'api_campo_borrar' => 'Elimina un campo personalizado',
        'api_valor_campo_guardar' => 'Guarda el valor de un campo personalizado en una tarjeta',
        'api_valor_campo_borrar' => 'Borra el valor de un campo personalizado en una tarjeta',
        // Checklists
        'api_lista_tareas_crear' => 'Crea una checklist en una tarjeta',
        'api_lista_tareas_ver' => 'Devuelve una checklist con sus tareas',
        'api_lista_tareas_actualizar' => 'Modifica o mueve una checklist',
        'api_lista_tareas_borrar' => 'Elimina una checklist',
        'api_tarea_crear' => 'Crea una tarea en una checklist',
        'api_tarea_actualizar' => 'Modifica, completa o reasigna una tarea',
        'api_tarea_borrar' => 'Elimina una tarea',
        // Adjuntos, comentarios y actividad
        'api_adjunto_crear' => 'Adjunta un archivo o un enlace a una tarjeta',
        'api_adjunto_actualizar' => 'Renombra un adjunto',
        'api_adjunto_borrar' => 'Elimina un adjunto',
        'api_adjunto_descargar' => 'Descarga el archivo de un adjunto',
        'api_adjunto_miniatura' => 'Descarga la miniatura de un adjunto',
        'api_comentarios_listar' => 'Lista los comentarios de una tarjeta',
        'api_comentario_crear' => 'Comenta una tarjeta',
        'api_comentario_actualizar' => 'Edita un comentario',
        'api_comentario_borrar' => 'Elimina un comentario',
        'api_acciones_board' => 'Lista la actividad de un tablero',
        'api_acciones_tarjeta' => 'Lista la actividad de una tarjeta',
        // Usuarios
        'api_usuarios_index' => 'Lista los usuarios',
        'api_usuario_crear' => 'Crea un usuario',
        'api_usuario_ver' => 'Devuelve un usuario',
        'api_usuario_actualizar' => 'Modifica el perfil de un usuario',
        'api_usuario_email' => 'Cambia el correo de un usuario',
        'api_usuario_password' => 'Cambia la contraseña de un usuario',
        'api_usuario_username' => 'Cambia el nombre de usuario',
        'api_usuario_avatar' => 'Sube el avatar de un usuario',
        'api_usuario_api_key' => 'Genera una clave de API nueva para un usuario',
        'api_usuario_borrar' => 'Elimina un usuario',
        'api_avatar_servir' => 'Descarga el avatar de un usuario',
        'api_fondo_servir' => 'Descarga una imagen de fondo',
        'api_favicon_servir' => 'Descarga un favicon',
        // Notificaciones
        'api_notificaciones_index' => 'Lista las notificaciones de quien consulta',
        'api_notificaciones_leer_todas' => 'Marca todas las notificaciones como leídas',
        'api_notificacion_ver' => 'Devuelve una notificación',
        'api_notificacion_actualizar' => 'Marca una notificación como leída o no leída',
        'api_servicio_crear_en_usuario' => 'Crea un servicio de aviso para un usuario',
        'api_servicio_crear_en_board' => 'Crea un servicio de aviso para un tablero',
        'api_servicio_actualizar' => 'Modifica un servicio de aviso',
        'api_servicio_probar' => 'Envía un aviso de prueba por un servicio',
        'api_servicio_borrar' => 'Elimina un servicio de aviso',
        // Refresco y búsqueda (propias)
        'api_cambios_board' => 'Devuelve los cambios recientes de un tablero para refrescar la vista',
        'api_cambios' => 'Devuelve los cambios recientes de los tableros visibles para refrescar la vista',
        'api_busqueda' => 'Busca proyectos, tableros y tarjetas por texto',
        // Webhooks
        'api_webhooks_index' => 'Lista los webhooks',
        'api_webhook_crear' => 'Crea un webhook',
        'api_webhook_actualizar' => 'Modifica un webhook',
        'api_webhook_borrar' => 'Elimina un webhook',
        // Sistema y acceso
        'api_bootstrap' => 'Devuelve la configuración pública para arrancar la aplicación',
        'api_terminos' => 'Devuelve el texto de los términos de uso',
        'api_config_ver' => 'Devuelve la configuración general',
        'api_config_actualizar' => 'Modifica la configuración general',
        'api_config_probar_smtp' => 'Envía un correo de prueba con la configuración de correo',
        'api_token_crear' => 'Inicia sesión con usuario y contraseña (deshabilitado: el ingreso es por ITHub)',
        'api_token_canjear_oidc' => 'Canjea el código de ITHub por un token de acceso',
        'api_token_debug_oidc' => 'Muestra el diagnóstico del ingreso por ITHub',
        'api_token_aceptar_terminos' => 'Acepta los términos de uso y completa el ingreso',
        'api_token_revocar_pendiente' => 'Cancela un ingreso que quedó pendiente de aceptar términos',
        'api_token_cerrar' => 'Cierra la sesión actual',
        'api_interno_config' => 'Actualiza la configuración desde el servidor (uso interno)',
        'api_docs_ver' => 'Devuelve este documento OpenAPI',
        // Extensiones propias de la interfaz (/api/x/*)
        'api_x_tablero_ver' => 'Devuelve las extensiones propias de un tablero (fondo, listas archivadas, fechas, campos)',
        'api_x_tablero_actualizar' => 'Modifica el fondo, los votos o la marca de plantilla de un tablero',
        'api_x_estrella_poner' => 'Marca un tablero con estrella para quien consulta',
        'api_x_estrella_quitar' => 'Quita la estrella de un tablero',
        'api_x_estrellas_index' => 'Lista los tableros con estrella de quien consulta',
        'api_x_tarjeta_actualizar' => 'Modifica la fecha de inicio, el color de portada o la marca de plantilla de una tarjeta',
        'api_x_tarea_actualizar' => 'Pone o quita el vencimiento de un ítem de checklist',
        'api_x_lista_archivar' => 'Archiva una lista',
        'api_x_lista_restaurar' => 'Restaura una lista archivada',
        'api_x_campo_actualizar' => 'Cambia el tipo y las opciones de un campo personalizado',
        'api_x_preferencias_ver' => 'Devuelve las preferencias de quien consulta (tema y correo)',
        'api_x_preferencias_actualizar' => 'Modifica las preferencias de quien consulta',
        'api_x_mis_tarjetas' => 'Lista las tarjetas donde quien consulta es miembro',
        'api_x_invitar' => 'Invita a alguien por correo a un tablero (crea la cuenta si no existe)',
    ];
}

/** Respuestas comunes: los errores llevan siempre el cuerpo {code, message}. */
function docs_respuestas(): array {
    $error = ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
    return [
        '200' => ['description' => 'Operación realizada'],
        '400' => ['description' => 'Datos de entrada inválidos'] + $error,
        '401' => ['description' => 'Faltan credenciales o no son válidas'] + $error,
        '403' => ['description' => 'El usuario no tiene el rol necesario'] + $error,
        '404' => ['description' => 'El recurso no existe o el usuario no tiene acceso'] + $error,
        '409' => ['description' => 'Conflicto con el estado actual del recurso'] + $error,
        '422' => ['description' => 'Los datos no se pueden procesar'] + $error,
    ];
}

/** Patrón de Planka -> path OpenAPI: "userId::userId" pasa a "userId:{userId}", "[:]" a ":" y ":id" a "{id}". */
function docs_path(string $patron): string {
    $p = str_replace('[:]', "@@", $patron);   // el ':' literal se repone al final, para que no lo tome como parámetro
    $p = preg_replace('/::([A-Za-z_]\w*)/', ':{$1}', $p);
    $p = preg_replace('/:([A-Za-z_]\w*)/', '{$1}', $p);
    return str_replace("@@", ':', $p);
}

/** Nombres de los parámetros de ruta de un patrón de Planka, en orden. */
function docs_parametros(string $patron): array {
    preg_match_all('/::?([A-Za-z_]\w*)/', str_replace('[:]', '|', $patron), $m);
    return $m[1];
}

/** Rutas que no se publican en el documento (siguen registradas): configuración interna y diagnóstico de OIDC. */
function docs_oculta(string $patron): bool {
    return str_starts_with($patron, '/api/_internal/') || $patron === '/api/access-tokens/debug-oidc';
}

/** operationId único a partir del método y el path (get_cards_cardId, delete_cards_cardId_card-memberships_userId_userId). */
function docs_operation_id(string $metodo, string $path): string {
    $p = preg_replace('#^/api(/|$)#', '/', $path);
    $p = preg_replace('/[^A-Za-z0-9-]+/', '_', $p);
    return strtolower($metodo) . '_' . trim($p, '_');
}

/** Recurso al que pertenece la ruta (primer segmento después de /api/). */
function docs_tag(string $path): string {
    if ($path === '/swagger.json' || $path === '/api/docs') { return 'docs'; }
    $segs = explode('/', trim($path, '/'));
    return $segs[0] === 'api' ? ($segs[1] ?? 'api') : $segs[0];
}

/** Arma el documento OpenAPI a partir de las rutas registradas (las del front web no entran). */
function docs_generar(): array {
    $resumenes = docs_resumenes();
    $paths = [];
    foreach ($GLOBALS['_rutas'] ?? [] as [$metodo, , $handler, $patron]) {
        $nombre = is_string($handler) ? $handler : '';
        if (str_starts_with($nombre, 'web_') || docs_oculta($patron)) { continue; }
        $path = docs_path($patron);
        $op = [
            'tags' => [docs_tag($path)],
            'summary' => $resumenes[$nombre] ?? '',
            'operationId' => docs_operation_id($metodo, $path),
            'parameters' => array_map(fn($n) => ['name' => $n, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                                      docs_parametros($patron)),
            'responses' => docs_respuestas(),
        ];
        if (!in_array("$metodo $patron", RUTAS_PUBLICAS, true)) {
            $op['security'] = [['apiKey' => []], ['bearer' => []]];
        }
        $paths[$path][strtolower($metodo)] = $op;
    }
    ksort($paths);
    return [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Tareas IntelliHelp', 'version' => VERSION_PLANKA,
                   'description' => 'API compatible con Planka ' . VERSION_PLANKA . ', más /api/changes, /api/boards/{id}/changes, /api/search y /api/docs.'],
        'servers' => [['url' => url_base()]],
        'paths' => $paths,
        'components' => [
            'securitySchemes' => [
                'apiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key'],
                'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
            ],
            'schemas' => ['Error' => [
                'type' => 'object',
                'properties' => ['code' => ['type' => 'string', 'example' => 'E_NOT_FOUND'], 'message' => ['type' => 'string']],
                'required' => ['code'],
            ]],
        ],
    ];
}

/** GET /swagger.json y GET /api/docs: públicos, mismo documento. */
function api_docs_ver(array $p): void {
    json(200, docs_generar());
}
