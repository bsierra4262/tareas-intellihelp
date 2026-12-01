<?php
declare(strict_types=1);

// ============================================================
//  Tabla de rutas de la API (mismos patrones que Planka). index.php la carga;
//  cada tarea suma sus rutas acá.
// ============================================================

require_once __DIR__ . '/api/proyectos.php';
require_once __DIR__ . '/api/tableros.php';
require_once __DIR__ . '/api/listas.php';
require_once __DIR__ . '/api/tarjetas.php';
require_once __DIR__ . '/api/membresias.php';
require_once __DIR__ . '/api/etiquetas.php';
require_once __DIR__ . '/api/checklists.php';
require_once __DIR__ . '/api/cambios.php';
require_once __DIR__ . '/api/usuarios.php';
require_once __DIR__ . '/api/fondos.php';
require_once __DIR__ . '/api/adjuntos.php';
require_once __DIR__ . '/api/comentarios.php';
require_once __DIR__ . '/api/campos.php';
require_once __DIR__ . '/api/notificaciones.php';
require_once __DIR__ . '/api/webhooks.php';
require_once __DIR__ . '/api/busqueda.php';
require_once __DIR__ . '/api/sistema.php';
require_once __DIR__ . '/api/docs.php';
require_once __DIR__ . '/archivos.php';
require_once __DIR__ . '/x/interna.php';
require_once __DIR__ . '/x/tableros.php';
require_once __DIR__ . '/x/estrellas.php';
require_once __DIR__ . '/x/preferencias.php';
require_once __DIR__ . '/x/mis_tarjetas.php';
require_once __DIR__ . '/x/invitaciones.php';
require_once __DIR__ . '/x/plantillas.php';
require_once __DIR__ . '/x/automatizacion/api.php';
require_once __DIR__ . '/x/votos.php';
require_once __DIR__ . '/x/espejos.php';
require_once __DIR__ . '/x/exportar.php';
require_once __DIR__ . '/x/push.php';
require_once __DIR__ . '/x/carpetas.php';

require_once __DIR__ . '/pages/inicio.php';
require_once __DIR__ . '/pages/app.php';

// Web: ingreso con ITHub
// Pantallas de la app (SPA): las URL de Planka. /api/* sigue siendo JSON.
foreach (['/', '/projects/:id', '/boards/:id', '/cards/:id', '/mis-tarjetas', '/buscar', '/notificaciones', '/perfil', '/admin'] as $pantalla) {
    ruta('GET', $pantalla, 'web_app');
}
ruta('GET', '/oidc-callback', 'web_oidc_callback');
ruta('POST', '/logout', 'web_logout');
ruta('POST', '/oidc-backchannel-logout', 'web_oidc_backchannel_logout');   // ITHub avisa que el usuario salió

ruta('GET', '/api/projects', 'api_proyectos_index');
ruta('GET', '/api/boards/:id', 'api_tablero_ver');
ruta('GET', '/api/projects/:id', 'api_proyecto_ver');

// Escritura (las que usa ITHOS)
ruta('POST', '/api/projects', 'api_proyecto_crear');
ruta('PATCH', '/api/projects/:id', 'api_proyecto_actualizar');
ruta('DELETE', '/api/projects/:id', 'api_proyecto_borrar');
ruta('DELETE', '/api/project-managers/:id', 'api_project_manager_borrar');
ruta('POST', '/api/projects/:projectId/background-images', 'api_fondo_crear');
ruta('DELETE', '/api/background-images/:id', 'api_fondo_borrar');
ruta('POST', '/api/projects/:projectId/boards', 'api_tablero_crear');
ruta('PATCH', '/api/boards/:id', 'api_tablero_actualizar');
ruta('DELETE', '/api/boards/:id', 'api_tablero_borrar');
ruta('POST', '/api/projects/:projectId/project-managers', 'api_project_manager_crear');
ruta('POST', '/api/boards/:boardId/lists', 'api_lista_crear');
ruta('GET', '/api/lists/:id', 'api_lista_ver');
ruta('PATCH', '/api/lists/:id', 'api_lista_actualizar');
ruta('DELETE', '/api/lists/:id', 'api_lista_borrar');
ruta('POST', '/api/lists/:id/sort', 'api_lista_ordenar');
ruta('POST', '/api/lists/:id/move-cards', 'api_lista_mover_tarjetas');
ruta('POST', '/api/lists/:id/clear', 'api_lista_vaciar');
ruta('POST', '/api/boards/:boardId/board-memberships', 'api_board_membership_crear');
ruta('PATCH', '/api/board-memberships/:id', 'api_board_membership_actualizar');
ruta('DELETE', '/api/board-memberships/:id', 'api_board_membership_borrar');
ruta('POST', '/api/lists/:listId/cards', 'api_tarjeta_crear');
ruta('GET', '/api/lists/:listId/cards', 'api_tarjetas_index');
ruta('GET', '/api/cards/:id', 'api_tarjeta_ver');
ruta('PATCH', '/api/cards/:id', 'api_tarjeta_actualizar');
ruta('DELETE', '/api/cards/:id', 'api_tarjeta_borrar');
ruta('POST', '/api/cards/:id/duplicate', 'api_tarjeta_duplicar');
ruta('POST', '/api/cards/:id/read-notifications', 'api_tarjeta_leer_notificaciones');
ruta('POST', '/api/cards/:cardId/card-memberships', 'api_card_membership_crear');
ruta('DELETE', '/api/cards/:cardId/card-memberships/userId::userId', 'api_card_membership_borrar');
ruta('POST', '/api/boards/:boardId/labels', 'api_etiqueta_crear');
ruta('PATCH', '/api/labels/:id', 'api_etiqueta_actualizar');
ruta('DELETE', '/api/labels/:id', 'api_etiqueta_borrar');
ruta('POST', '/api/cards/:cardId/card-labels', 'api_card_label_crear');
ruta('DELETE', '/api/cards/:cardId/card-labels/labelId::labelId', 'api_card_label_borrar');

// Campos personalizados: grupos
ruta('POST', '/api/projects/:projectId/base-custom-field-groups', 'api_grupo_base_crear');
ruta('PATCH', '/api/base-custom-field-groups/:id', 'api_grupo_base_actualizar');
ruta('DELETE', '/api/base-custom-field-groups/:id', 'api_grupo_base_borrar');
ruta('POST', '/api/boards/:boardId/custom-field-groups', 'api_grupo_campos_crear_en_board');
ruta('POST', '/api/cards/:cardId/custom-field-groups', 'api_grupo_campos_crear_en_tarjeta');
ruta('GET', '/api/custom-field-groups/:id', 'api_grupo_campos_ver');
ruta('PATCH', '/api/custom-field-groups/:id', 'api_grupo_campos_actualizar');
ruta('DELETE', '/api/custom-field-groups/:id', 'api_grupo_campos_borrar');
ruta('POST', '/api/base-custom-field-groups/:baseCustomFieldGroupId/custom-fields', 'api_campo_crear_en_base');
ruta('POST', '/api/custom-field-groups/:customFieldGroupId/custom-fields', 'api_campo_crear_en_grupo');
ruta('PATCH', '/api/custom-fields/:id', 'api_campo_actualizar');
ruta('DELETE', '/api/custom-fields/:id', 'api_campo_borrar');
ruta('PATCH', '/api/cards/:cardId/custom-field-values/customFieldGroupId::customFieldGroupId[:]customFieldId::customFieldId', 'api_valor_campo_guardar');
ruta('DELETE', '/api/cards/:cardId/custom-field-values/customFieldGroupId::customFieldGroupId[:]customFieldId::customFieldId', 'api_valor_campo_borrar');

// Checklists
ruta('POST', '/api/cards/:cardId/task-lists', 'api_lista_tareas_crear');
ruta('GET', '/api/task-lists/:id', 'api_lista_tareas_ver');
ruta('PATCH', '/api/task-lists/:id', 'api_lista_tareas_actualizar');
ruta('DELETE', '/api/task-lists/:id', 'api_lista_tareas_borrar');
ruta('POST', '/api/task-lists/:taskListId/tasks', 'api_tarea_crear');
ruta('PATCH', '/api/tasks/:id', 'api_tarea_actualizar');
ruta('DELETE', '/api/tasks/:id', 'api_tarea_borrar');

// Adjuntos
ruta('POST', '/api/cards/:cardId/attachments', 'api_adjunto_crear');
ruta('PATCH', '/api/attachments/:id', 'api_adjunto_actualizar');
ruta('DELETE', '/api/attachments/:id', 'api_adjunto_borrar');
ruta('GET', '/api/cards/:cardId/comments', 'api_comentarios_listar');
ruta('POST', '/api/cards/:cardId/comments', 'api_comentario_crear');
ruta('PATCH', '/api/comments/:id', 'api_comentario_actualizar');
ruta('DELETE', '/api/comments/:id', 'api_comentario_borrar');
ruta('GET', '/api/boards/:boardId/actions', 'api_acciones_board');
ruta('GET', '/api/cards/:cardId/actions', 'api_acciones_tarjeta');

// Usuarios
ruta('GET', '/api/users', 'api_usuarios_index');
ruta('POST', '/api/users', 'api_usuario_crear');
ruta('GET', '/api/users/:id', 'api_usuario_ver');
ruta('PATCH', '/api/users/:id', 'api_usuario_actualizar');
ruta('PATCH', '/api/users/:id/email', 'api_usuario_email');
ruta('PATCH', '/api/users/:id/password', 'api_usuario_password');
ruta('PATCH', '/api/users/:id/username', 'api_usuario_username');
ruta('POST', '/api/users/:id/avatar', 'api_usuario_avatar');
ruta('POST', '/api/users/:id/api-key', 'api_usuario_api_key');
ruta('DELETE', '/api/users/:id', 'api_usuario_borrar');

// Notificaciones en la app y servicios de notificación
ruta('GET', '/api/notifications', 'api_notificaciones_index');
ruta('POST', '/api/notifications/read-all', 'api_notificaciones_leer_todas');
ruta('GET', '/api/notifications/:id', 'api_notificacion_ver');
ruta('PATCH', '/api/notifications/:id', 'api_notificacion_actualizar');
ruta('POST', '/api/users/:userId/notification-services', 'api_servicio_crear_en_usuario');
ruta('POST', '/api/boards/:boardId/notification-services', 'api_servicio_crear_en_board');
ruta('PATCH', '/api/notification-services/:id', 'api_servicio_actualizar');
ruta('POST', '/api/notification-services/:id/test', 'api_servicio_probar');
ruta('DELETE', '/api/notification-services/:id', 'api_servicio_borrar');

// Refresco cada 4 s (propias: reemplazan el socket de Planka)
ruta('GET', '/api/boards/:id/changes', 'api_cambios_board');
ruta('GET', '/api/changes', 'api_cambios');

// Búsqueda global (propia)
ruta('GET', '/api/search', 'api_busqueda');

// Archivos públicos (con sesión, API key o Bearer; la carpeta está fuera del webroot)
ruta('GET', '/user-avatars/:archivoId/:nombre', 'api_avatar_servir');
ruta('GET', '/background-images/:archivoId/:nombre', 'api_fondo_servir');
ruta('GET', '/favicons/:nombre', 'api_favicon_servir');

// Descarga de adjuntos (con sesión, API key o Bearer; verifica el permiso sobre el board)
ruta('GET', '/attachments/:id/download/:filename', 'api_adjunto_descargar');
ruta('GET', '/attachments/:id/download/thumbnails/:archivo', 'api_adjunto_miniatura');

// Webhooks (solo admin)
ruta('GET', '/api/webhooks', 'api_webhooks_index');
ruta('POST', '/api/webhooks', 'api_webhook_crear');
ruta('PATCH', '/api/webhooks/:id', 'api_webhook_actualizar');
ruta('DELETE', '/api/webhooks/:id', 'api_webhook_borrar');

// Bootstrap, términos, config y access tokens (las públicas están en RUTAS_PUBLICAS)
ruta('GET', '/api/bootstrap', 'api_bootstrap');
ruta('GET', '/api/terms', 'api_terminos');
ruta('GET', '/api/config', 'api_config_ver');
ruta('PATCH', '/api/config', 'api_config_actualizar');
ruta('POST', '/api/config/test-smtp', 'api_config_probar_smtp');
ruta('POST', '/api/access-tokens', 'api_token_crear');
ruta('POST', '/api/access-tokens/exchange-with-oidc', 'api_token_canjear_oidc');
ruta('POST', '/api/access-tokens/debug-oidc', 'api_token_debug_oidc');
ruta('POST', '/api/access-tokens/accept-terms', 'api_token_aceptar_terminos');
ruta('POST', '/api/access-tokens/revoke-pending-token', 'api_token_revocar_pendiente');
ruta('DELETE', '/api/access-tokens/me', 'api_token_cerrar');
ruta('PATCH', '/api/_internal/config', 'api_interno_config');

// Documentación OpenAPI generada desde esta tabla (públicas)
ruta('GET', '/swagger.json', 'api_docs_ver');
ruta('GET', '/api/docs', 'api_docs_ver');

// Extensiones propias de la interfaz (Plan 3): lo que Planka no guarda, en tablas x_*. La API de Planka no cambia.
ruta('GET', '/api/x/boards', 'api_x_tableros_index');
ruta('GET', '/api/x/boards/:id', 'api_x_tablero_ver');
// Imagen de fondo para un tablero: a diferencia de la ruta de Planka, no cambia el fondo del proyecto.
ruta('POST', '/api/x/projects/:projectId/background-images', 'api_x_fondo_crear');
ruta('PATCH', '/api/x/boards/:id', 'api_x_tablero_actualizar');
ruta('POST', '/api/x/boards/:id/email/regenerate', 'api_x_tablero_correo_regenerar');
ruta('PUT', '/api/x/boards/:id/star', 'api_x_estrella_poner');
ruta('DELETE', '/api/x/boards/:id/star', 'api_x_estrella_quitar');
ruta('GET', '/api/x/stars', 'api_x_estrellas_index');
ruta('PATCH', '/api/x/cards/:id', 'api_x_tarjeta_actualizar');
ruta('PATCH', '/api/x/tasks/:id', 'api_x_tarea_actualizar');
ruta('POST', '/api/x/lists/:id/archive', 'api_x_lista_archivar');
ruta('POST', '/api/x/lists/:id/restore', 'api_x_lista_restaurar');
ruta('PATCH', '/api/x/custom-fields/:id', 'api_x_campo_actualizar');
ruta('GET', '/api/x/me/preferences', 'api_x_preferencias_ver');
ruta('PATCH', '/api/x/me/preferences', 'api_x_preferencias_actualizar');
ruta('GET', '/api/x/me/cards', 'api_x_mis_tarjetas');
ruta('POST', '/api/x/invitations', 'api_x_invitar');
// Plantillas y copia de tableros (Task 23).
ruta('POST', '/api/x/boards/:id/copy', 'api_x_tablero_copiar');
ruta('GET', '/api/x/templates/boards', 'api_x_plantillas_tableros');
// Automatización: reglas, botones, programados y por vencimiento (Task 24).
ruta('GET', '/api/x/boards/:id/rules', 'api_x_reglas_index');
ruta('POST', '/api/x/boards/:id/rules', 'api_x_regla_crear');
ruta('PATCH', '/api/x/rules/:id', 'api_x_regla_actualizar');
ruta('DELETE', '/api/x/rules/:id', 'api_x_regla_borrar');
ruta('POST', '/api/x/rules/:id/run', 'api_x_regla_correr');
ruta('GET', '/api/x/rules/:id/runs', 'api_x_regla_ejecuciones');
// Votos y tarjetas espejo (Task 27).
ruta('POST', '/api/x/cards/:id/vote', 'api_x_votar');
ruta('DELETE', '/api/x/cards/:id/vote', 'api_x_quitar_voto');
ruta('POST', '/api/x/cards/:id/mirrors', 'api_x_espejo_crear');
ruta('PATCH', '/api/x/mirrors/:id', 'api_x_espejo_actualizar');
ruta('DELETE', '/api/x/mirrors/:id', 'api_x_espejo_borrar');
// Task 28: exportar
ruta('GET', '/api/x/boards/:id/export', 'api_x_tablero_exportar');
// Task 29: notificaciones push del navegador (personales: sólo las suscripciones propias)
ruta('GET', '/api/x/push/key', 'api_x_push_clave');
ruta('POST', '/api/x/push/subscriptions', 'api_x_push_suscribir');
ruta('DELETE', '/api/x/push/subscriptions', 'api_x_push_desuscribir');
// Carpetas de proyectos del menú lateral (compartidas)
ruta('GET', '/api/x/folders', 'api_x_carpetas_index');
ruta('POST', '/api/x/folders', 'api_x_carpeta_crear');
ruta('PATCH', '/api/x/folders/:id', 'api_x_carpeta_actualizar');
ruta('DELETE', '/api/x/folders/:id', 'api_x_carpeta_borrar');
ruta('PUT', '/api/x/projects/:id/folder', 'api_x_proyecto_carpeta');
