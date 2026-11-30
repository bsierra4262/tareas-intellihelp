# Plan 2 — API completa de Planka y servicios — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que `tareas-intellihelp` responda las 102 rutas `/api/*` de Planka 2.1.1 (más las de archivos y
`swagger.json`) con los mismos nombres, parámetros, códigos, errores, sobres y cascadas, y que tenga los
servicios de fondo: registro de cambios para refrescar cada 4 s, notificaciones en la app y por correo,
recordatorios de vencimiento, webhooks salientes, búsqueda global, backups y un cron por minuto. Todo
probado y desplegado en la instalación de pruebas.

**Architecture:** Sigue el patrón del Plan 1: un archivo por recurso en `app/web/app/api/`, handlers
`api_<recurso>_<accion>(array $params): never` registrados en `rutas.php`, que terminan con `json()` o
`error_api()`. Toda escritura pasa, después del commit, por un único `emitir_evento()` que anota el
cambio para la consulta de cada 4 s y encola los webhooks. Las notificaciones, los correos, los avisos a
servicios y los webhooks se encolan en tablas y los manda `bin/cron.php`, que corre cada minuto en el
cron de Hostinger. Los cambios de esquema nuevos van como migraciones numeradas encima del `schema.sql` del Plan 1.

**Tech Stack:** PHP 8.2 (pdo_mysql, mbstring, openssl, curl, gd, fileinfo, zip), MariaDB 10.11, Python 3.12
(`bin/deploy.py`, `bin/prueba_ithos.py`), cron de Hostinger, SMTP de Google (`smtp.gmail.com:587`, STARTTLS).

**Spec:** `tareas-intellihelp/docs/superpowers/specs/2026-11-30-tareas-intellihelp-design.md`
(§3, §5.2, §5.4, §5.5, §5.6, §6 fase 1, §8, §10). Plan anterior, con helpers y convenciones:
`docs/superpowers/plans/2026-11-30-plan-1-base-migracion-api-ithos.md`.

**Hoja de ruta actualizada:** el Plan 1 está hecho. Este Plan 2 es la API completa y los servicios (lo que
el Plan 1 había anotado como "3" y parte del "4"). La interfaz (kanban, detalle de tarjeta, marca, celular)
pasa a ser el Plan 3; el día del cambio, el Plan 4; la fase 2, el Plan 5.

**Referencia de Planka (solo comportamiento, nunca copiar código):**
`Documentacion-DC/05-Codigo-fuente-GitHub-2.1.1/server/` → abreviado `PK/`. Lo más usado:
`PK/config/routes.js`, `PK/config/policies.js`, `PK/api/controllers/<recurso>/<accion>.js` (entradas, errores,
permisos), `PK/api/helpers/<recurso>/*.js` (cascadas, eventos, notificaciones),
`PK/api/hooks/query-methods/models/*.js` (límites de paginado y orden), `PK/api/models/*.js` (tipos y enums).

## Global Constraints

- PHP **8.2**, sin framework, sin Composer. Una librería de terceros solo si es PHP puro, se guarda dentro del repo y tiene licencia MIT o BSD (spec §2). **SMTP: cliente propio** (`app/web/app/correo/smtp.php`). No se usa PHPMailer porque es LGPL.
- MariaDB **10.11**, `utf8mb4`, InnoDB. Desde la app: `127.0.0.1:3306`. Tests: MariaDB local `127.0.0.1:3307`, base `tareas_test`, con `bash bin/test.sh` (salida `N pruebas · N correctas · 0 fallidas`).
- Los IDs salen de `nuevo_id()` y **siempre van como texto** en el JSON. Las tablas propias nuevas que nunca salen por la API (colas, registro de cambios) pueden usar `AUTO_INCREMENT`.
- Fechas en el JSON: ISO 8601 UTC con milisegundos (`2026-11-30T03:12:45.123Z`, `fecha_iso()`). En la base: `DATETIME(3)` en UTC (`UTC_TIMESTAMP(3)`).
- Errores en el formato de Planka: `{"code":"E_...","message":"..."}` con `error_api()`. Los 400 de validación salen de `leer_entrada()` / `exigir_id()`. Un 404 pelado (`{"code":"E_NOT_FOUND"}`) sale de `no_encontrado_pelado()`. Para los textos se usan las mismas frases en inglés de cada controlador de Planka (`Errors = {...}` al principio del archivo).
- Sobres: `{item}` / `{item, included}` / `{items}` / `{items, included}`, con las mismas claves de `included` que el controlador de Planka.
- Permisos iguales a Planka: `puede_ver_board()` para leer; para escribir, `exigir_editor()`, o membresía `viewer` con `can_comment` para comentar. Cuando el que pide no tiene acceso, se contesta 404 con el mensaje "X not found", nunca 403. Las rutas `is-admin` de `PK/config/policies.js` contestan 404 pelado a quien no es admin.
- Ningún secreto en el repo: la clave de aplicación de Google, el `secret_key`, la base y el OIDC viven solo en `~/tareas_config/<carpeta>.php` del servidor y en el repo privado `-claves`. `app/server-config/config.example.php` lleva solo las claves vacías.
- Los archivos subidos van **fuera del webroot**, en `datos_dir` (`~/tareas_datos/<destino>`), con la misma estructura de carpetas que Planka (`public/user-avatars/`, `public/background-images/`, `public/favicons/`, `private/attachments/`), y se sirven por PHP verificando permisos.
- Nombres de funciones, variables y comentarios en español, como en el código existente. Los nombres de la API (rutas, campos, eventos, códigos) quedan en inglés, como en Planka.
- No se copia código de Planka. Tampoco se leen ni se imprimen archivos de `Documentacion-DC/02-Configuracion`, salvo `branding`.
- Commits chicos al final de cada tarea, en la rama `main`, sin push (el push lo hace la Task 26).

## Review Focus

1. **Una escritura de ITHOS cuando falla la cola** (de correo, de webhooks o de cambios, por ejemplo una tabla bloqueada o un dato raro): la tarjeta se crea o se mueve igual y responde 200. El error queda en el log y nunca sale como 500. Lo prueba la Task 3 (`test_cola_rota_no_rompe_escritura`).
2. **Alguien mira el board viejo mientras ITHOS mueve una tarjeta a otro board**: en la próxima consulta de 4 s la tarjeta desaparece del board viejo y aparece en el nuevo. Lo prueba la Task 4 (`test_cambios_mover_entre_boards`).
3. **Archivo disfrazado** (un `.php` renombrado `.png`, un SVG con `<script>`, un archivo de 200 MB): la imagen falsa no se procesa como imagen, el SVG se descarga y nunca se muestra en línea, y lo que pasa el límite se rechaza con 422 sin dejar nada en disco. Lo prueban la Task 5 (`test_imagen_falsa`, `test_subida_demasiado_grande`) y la Task 13 (`test_svg_se_descarga`).
4. **Correos durante las pruebas**: con `correo.solo_a` configurado, ningún correo le llega a otra dirección. El destinatario original va en el asunto. Lo prueba la Task 21 (`test_solo_a_redirige`).
5. **Cron que se pisa o que corre dos veces** (Hostinger lo lanza otra vez mientras sigue el anterior, o se pone al día después de una caída): ningún correo, webhook ni recordatorio sale dos veces. Lo prueba la Task 22 (`test_cron_no_duplica`).

---

### Task 1: Errores PHP que no son bugs y front controller a prueba de fatales

**Files:**
- Modify: `app/web/app/errores.php`, `app/web/index.php`, `test/run_tests.php`
- Test: `test/errores_test.php` (nuevo); las pruebas de errores de `test/endurecimiento_test.php` pasan a este archivo

**Interfaces:**
- Produces: `const ERRORES_SOLO_LOG = E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE;`. El manejador instalado por `instalar_manejo_errores()` hace `error_log()` de esos niveles y devuelve `true`, sin tirar. Los demás niveles (warnings) siguen como `ErrorException`. `instalar_apagado_json(): void` registra una función de apagado: si `error_get_last()` es fatal (`E_ERROR|E_PARSE|E_CORE_ERROR|E_COMPILE_ERROR`) y todavía no salieron headers, emite `500 {"code":"E_INTERNAL","message":"Internal server error"}` sin depender de otros archivos.
- `index.php`: los `require` de `bootstrap.php` y `rutas.php` van **dentro** del `try`. El `catch (Throwable)` emite el JSON 500 aunque `RespuestaApi` no esté cargada (`class_exists('RespuestaApi', false)`).
- `run_tests.php` acepta un filtro opcional: `bash bin/test.sh usuarios` corre solo los `*usuarios*_test.php`. Todas las tareas lo usan para el ciclo TDD.

- [ ] **Step 1: Tests que fallan** (`test/errores_test.php`):
  - `test_deprecated_no_tira`: con el manejador instalado y `ini_set('error_log', <tmp>)`, `trigger_error('viejo', E_USER_DEPRECATED)` no tira y el archivo de log contiene `viejo`.
  - `test_notice_no_tira`: lo mismo con `E_USER_NOTICE`.
  - `test_warning_sigue_tirando`: leer `$x['no']` tira `ErrorException`.
  - `test_front_require_roto` (se saltea si `shell_exec` está deshabilitado, igual que el de endurecimiento): en una carpeta temporal se copian `index.php` y `app/errores.php`, y se pone un `app/bootstrap.php` con un error de sintaxis. `php index.php` con `display_errors=1` imprime exactamente `{"code":"E_INTERNAL","message":"Internal server error"}`, sin rutas del servidor.
  - `test_front_fatal_redeclarar`: un `bootstrap.php` que declara dos veces la misma función da el mismo JSON (lo resuelve la función de apagado).
  - `test_front_deprecated_200`: un handler que dispara `E_USER_DEPRECATED` y después `json(200, ['ok'=>true])` responde `{"ok":true}`.
- [ ] **Step 2:** `bash bin/test.sh errores`. Tiene que FALLAR (`test_deprecated_no_tira` tira `ErrorException`).
- [ ] **Step 3:** Implementar en `errores.php` e `index.php` lo de Interfaces y el filtro de `run_tests.php` (`$argv[1]` se compara con `str_contains` contra el nombre del archivo).
- [ ] **Step 4:** `bash bin/test.sh` completo: todo verde.
- [ ] **Step 5:** Commit `fix: deprecations al log y front controller que responde JSON ante fatales`.

### Task 2: Migraciones de esquema y bus de eventos (`emitir_evento`)

**Files:**
- Create: `app/db/migraciones/001_servicios.sql`, `app/web/app/migraciones.php`, `bin/migrar_esquema.php`, `app/web/app/eventos.php`, `test/eventos_test.php`
- Modify: `test/lib/t.php` (`test_db()` aplica las migraciones después de `schema.sql`), `test/schema_test.php` (cuenta 34 de Planka más las propias), `bin/deploy.py` (comando `migrar`; `schema` también aplica las migraciones), `app/web/app/bootstrap.php`, los handlers del Plan 1 en `api/proyectos.php`, `api/tableros.php`, `api/listas.php`, `api/tarjetas.php` y `api/membresias.php`

**Interfaces:**
- Produces, en `001_servicios.sql`:
  - `esquema_version(version INT PRIMARY KEY, aplicada DATETIME(3) NOT NULL)`.
  - `cambio(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, board_id BIGINT UNSIGNED NULL, project_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NULL, evento VARCHAR(64) NOT NULL, datos LONGTEXT NOT NULL /*JSON {item, included?}*/, creado DATETIME(3) NOT NULL, KEY(board_id,id), KEY(user_id,id), KEY(project_id,id), KEY(creado))`.
  - `webhook_envio(id BIGINT UNSIGNED AUTO_INCREMENT PK, webhook_id BIGINT UNSIGNED NOT NULL, cuerpo LONGTEXT NOT NULL, intentos INT NOT NULL DEFAULT 0, proximo DATETIME(3) NOT NULL, estado VARCHAR(16) NOT NULL DEFAULT 'pendiente' /*pendiente|enviando|enviado|fallido*/, ultimo_error TEXT NULL, creado DATETIME(3) NOT NULL, KEY(estado, proximo))`.
  - `correo_cola(id ... AUTO_INCREMENT PK, para VARCHAR(255) NOT NULL, asunto TEXT NOT NULL, html LONGTEXT NOT NULL, texto LONGTEXT NOT NULL, intentos INT NOT NULL DEFAULT 0, proximo DATETIME(3) NOT NULL, estado VARCHAR(16) NOT NULL DEFAULT 'pendiente', ultimo_error TEXT NULL, creado DATETIME(3) NOT NULL, KEY(estado, proximo))`.
  - `servicio_envio(...)`, igual que `correo_cola` pero con `url TEXT, formato VARCHAR(16), titulo TEXT, cuerpos LONGTEXT /*JSON {text, markdown, html}*/` en lugar de `para/asunto/html/texto`.
  - `recordatorio_enviado(card_id BIGINT UNSIGNED, user_id BIGINT UNSIGNED, tipo VARCHAR(16) /*antes|vencida*/, due_date DATETIME(3), enviado DATETIME(3), PRIMARY KEY(card_id, user_id, tipo, due_date))`.
  - `cron_estado(tarea VARCHAR(64) PRIMARY KEY, ultima DATETIME(3) NOT NULL)`.
- `aplicar_migraciones(PDO $pdo): array`: aplica en orden los `app/db/migraciones/NNN_*.sql` que no están en `esquema_version`, con `db_cargar_script()`, y devuelve las versiones aplicadas. CLI: `php bin/migrar_esquema.php` (usa `TAREAS_CONFIG` o la config del sitio). `python bin/deploy.py migrar --pruebas` la sube y la corre por SSH.
- `const EVENTOS_WEBHOOK = [...]`: todos los eventos de `PK/api/models/Webhook.js` (`Events`), como lista de nombres.
- `emitir_evento(string $evento, array $data, ?array $prevData, array $actor, array $alcance): void`. `$data` = `['item'=>..., 'included'=>[...]]` ya presentado. `$alcance` = `['boards' => string[], 'project' => ?string, 'users' => string[]]`. Hace dos cosas:
  1. Una fila de `cambio` por cada board de `boards`, una por `project` si viene y una por cada usuario de `users`. Las que van por usuario guardan solo `user_id`.
  2. Una fila de `webhook_envio` por cada `webhook` que corresponde, con el mismo filtro de `events` y `excludedEvents` que `PK/api/helpers/utils/send-webhooks.js`. El cuerpo es `{"event":…, "data":…, "prevData":…, "user": presentar('user_account', $actor)}` en JSON, tal cual se va a mandar.
  Se llama **después** del commit. Ninguna excepción sale de `emitir_evento()`: todo `Throwable` va a `error_log` (Review Focus 1).
- Cada ruta de escritura de este plan llama a `emitir_evento()` con el evento y los `included` que arma el helper de Planka correspondiente (`sendWebhooks.with({... buildData ...})` en `PK/api/helpers/<recurso>/*-one.js`). Los `boards` del alcance son el o los boards afectados, `project` es el proyecto cuando el evento es de proyecto o de board, y `users` son los usuarios cuando el evento es personal (notificaciones, usuarios, servicios de usuario).

- [ ] **Step 1: Tests que fallan** (`test/eventos_test.php`):
  - `test_migraciones_idempotentes`: `aplicar_migraciones()` dos veces seguidas: la primera devuelve `[1]` y la segunda `[]`. Existen las 6 tablas nuevas y `esquema_version` tiene la fila 1.
  - `test_evento_anota_cambio`: `emitir_evento('cardUpdate', ['item'=>['id'=>'5']], null, $u, ['boards'=>['10'],'project'=>null,'users'=>[]])` deja 1 fila en `cambio` con `board_id=10`, `evento='cardUpdate'` y `datos` que decodifica a `{"item":{"id":"5"}}`.
  - `test_webhook_filtra_eventos`: hay 3 webhooks, `A` con `events=["cardCreate"]`, `B` con `excludedEvents=["cardUpdate"]` y `C` sin filtros. Un `cardUpdate` encola solo para `C`. Un `cardCreate` encola para `A`, `B` y `C`.
  - `test_webhook_cuerpo_planka`: el cuerpo encolado decodifica a las claves `event`, `data`, `prevData` y `user`, y `user` no trae `password` ni `apiKeyHash`.
  - `test_evento_no_tira`: con la tabla `cambio` renombrada, `emitir_evento()` no tira. Después se vuelve a poner el nombre original.
  - `test_rutas_plan1_emiten`: con `fx_llamar` se hacen `POST /api/projects`, `POST …/boards`, `POST …/lists`, `PATCH /api/lists/:id`, `POST …/cards`, `PATCH /api/cards/:id`, `POST …/card-memberships`, `POST …/board-memberships` y `POST …/project-managers`. En `cambio` quedan, en ese orden, `projectCreate`, `boardCreate`, `listCreate`, `listUpdate`, `cardCreate`, `cardUpdate`, `cardMembershipCreate`, `boardMembershipCreate` y `projectManagerCreate`. Los `DELETE` del Plan 1 dejan `boardDelete` y `projectDelete`.
- [ ] **Step 2:** `bash bin/test.sh eventos` tiene que FALLAR.
- [ ] **Step 3:** Implementar lo de Interfaces y agregar las llamadas a `emitir_evento()` en los 13 handlers del Plan 1. Los `included` salen de `PK/api/helpers/{projects,boards,lists,cards,card-memberships,board-memberships,project-managers}/create-one.js` y `update-one.js`.
- [ ] **Step 4:** `bash bin/test.sh` completo: todo verde, incluidos los contratos del Plan 1 (las respuestas no cambian).
- [ ] **Step 5:** Commit `feat: migraciones de esquema y bus de eventos (cambios + cola de webhooks)`.

### Task 3: Acciones, notificaciones en la app y colas de avisos

**Files:**
- Create: `app/web/app/notificaciones.php`, `app/web/app/correo/plantillas.php`, `test/notificaciones_test.php`
- Modify: `app/web/app/acciones.php`, `app/web/app/respuesta.php` (recibe `h()`), `app/web/app/pages/inicio.php` (deja de declarar `h()`)

**Interfaces:**
- Consumes: `emitir_evento()` (Task 2).
- Produces:
  - `registrar_accion(...)` mantiene su firma pero ahora **devuelve** la fila de `action`. Emite `actionCreate` (incluye `projects`, `boards`, `lists` y `cards`) y notifica como `PK/api/helpers/actions/create-one.js`. Los tipos `moveCard` y `addMemberToCard` son internos. `addMemberToCard` es personal: solo al agregado, y solo si no es el mismo actor. `moveCard` va a la unión de los suscriptores de la tarjeta y del board, sin el actor. `createCard` y `moveCard` además se encolan a los `notification_service` del board.
  - `suscriptores_tarjeta(string $cardId, ?string $excepto): array` y `suscriptores_board(string $boardId, ?string $excepto): array` (ids como texto).
  - `crear_notificacion(array $v, array $card, array $board): array`, con `$v = ['userId','creatorUser'(fila),'type','data','actionId'?,'commentId'?]`. Inserta en `notification` (`is_read=0`, `board_id` y `card_id` de la tarjeta). Emite `notificationCreate` con alcance `users=[userId]` y `included.users=[creador]`. Si el destinatario está activo, encola un correo (`encolar_correo`) y los avisos a sus `notification_service` (`encolar_aviso_servicios`), como `PK/api/helpers/notifications/create-one.js`.
  - `encolar_correo(string $para, string $asunto, string $html, string $texto): void` y `encolar_aviso_servicios(array $servicios /*[{url,format}]*/, string $titulo, array $cuerpos /*{text,markdown,html}*/): void`. Si fallan, no tiran: van a `error_log`.
  - `correo_notificacion(array $notif, array $actor, array $card, array $board, string $idioma): array{asunto,html,texto}` y `aviso_notificacion(...)`: `{titulo, cuerpos}`. Textos propios en `es` y `en` (`es-ES` y `es-AR` usan `es`, el resto `en`) para los 4 tipos de `PK/api/models/Notification.js` (`moveCard`, `commentCard`, `addMemberToCard`, `mentionInComment`) y para `createCard` (servicios del board). Todo dato del usuario pasa por `h()` en el HTML. Los links son `{base_url}/cards/{id}` y `{base_url}/boards/{id}`. `nombre_lista(array $lista, string $idioma)` resuelve `archive`, `trash` y nombres nulos como `PK/api/helpers/lists/resolve-name.js`.

- [ ] **Step 1: Tests que fallan:**
  - `test_mover_notifica_suscriptores`: el usuario 2 está suscripto a la tarjeta y el 3 al board. El usuario 1 mueve la tarjeta de lista. Quedan 2 `notification` `moveCard` (para 2 y 3), ninguna para 1, y 2 filas en `correo_cola`.
  - `test_agregar_miembro_personal`: el usuario 1 asigna al 2 y queda 1 notificación `addMemberToCard` para 2. Si el usuario 2 se asigna a sí mismo, no queda ninguna.
  - `test_desactivado_sin_correo`: un destinatario con `is_deactivated=1` recibe la notificación pero no se encola su correo.
  - `test_correo_escapa`: con una tarjeta llamada `<img src=x onerror=1>`, el HTML encolado trae `&lt;img` y no `<img`.
  - `test_cola_rota_no_rompe_escritura` (Review Focus 1): con `correo_cola` renombrada, `PATCH /api/cards/:id` que cambia de lista responde 200 y la tarjeta se movió.
  - `test_servicio_board_create_card`: un `notification_service` del board con `format='text'` hace que `POST /api/lists/:id/cards` deje una fila en `servicio_envio` con el título `Tarjeta creada` (es) y los 3 formatos en `cuerpos`.
- [ ] **Step 2:** `bash bin/test.sh notificaciones` tiene que FALLAR.
- [ ] **Step 3:** Implementar lo de Interfaces y borrar el `TODO (Plan 3)` de `acciones.php`.
- [ ] **Step 4:** `bash bin/test.sh` completo: todo verde.
- [ ] **Step 5:** Commit `feat: notificaciones en la app y colas de correo y avisos`.

### Task 4: `GET /api/boards/:id/changes` y `GET /api/changes` (refresco cada 4 s)

**Files:**
- Create: `app/web/app/api/cambios.php`, `test/api_cambios_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Consumes: la tabla `cambio` (Task 2) y `puede_ver_board()`.
- Produces: el **cursor** es el `cambio.id` como texto, un número que solo crece.
  - `GET /api/boards/:id/changes?since=<cursor>`: si no puede ver el board, 404 `Board not found`. Sin `since` devuelve `{"items":[],"cursor":"<MAX(id)>","resync":false}`. Con `since` devuelve las filas `board_id = :id OR user_id = yo`, con `id > since` y `creado <= UTC_TIMESTAMP(3) - INTERVAL 1 SECOND` (ese segundo de espera es para no saltear un id que todavía no hizo commit), ordenadas por `id` y hasta 500. Cada item es `{"id":"<id>","event":"<evento>","data":{item, included?}}` y `cursor` es el último id entregado (o el mismo `since` si no hay nada). `resync:true` con `items:[]` cuando `since` es menor que el id más viejo que queda (purgado) o cuando hay más de 500 pendientes: el cliente vuelve a pedir `GET /api/boards/:id`. Un `since` que no es `^\d+$` da 400 `E_MISSING_OR_INVALID_PARAMS`, como `leer_entrada`.
  - `GET /api/changes?since=<cursor>`: lo mismo para lo que no es de un board: filas con `user_id = yo` o con `project_id` de un proyecto que veo (como en `api_proyectos_index`). Es lo que consulta la pantalla de proyectos y las notificaciones.
  - Las filas con más de **7 días** se purgan desde el cron (Task 22, `purgar_cambios(): int`, definida acá).

- [ ] **Step 1: Tests que fallan:**
  - `test_cambios_sin_since`: devuelve `items=[]` y `cursor` igual a `MAX(id)` como texto.
  - `test_cambios_desde_cursor`: se insertan 3 cambios del board con `creado` 2 s atrás y `since` = el primero: vuelven 2, en orden, y `cursor` = el id del último.
  - `test_cambios_espera_un_segundo`: un cambio con `creado = ahora` no sale todavía.
  - `test_cambios_ajeno_404`: un usuario sin acceso recibe 404 `Board not found`.
  - `test_cambios_mover_entre_boards` (Review Focus 2): después de un `PATCH /api/cards/:id {boardId, listId, position}` aparece un `cardUpdate` en el feed del board viejo y otro en el del nuevo, los dos con `item.boardId` = el board nuevo. Para eso, en la Task 2 el alcance de esta ruta tiene que ser `boards = [viejo, nuevo]`.
  - `test_cambios_resync`: con `since=1` y el cambio más viejo con id 50, la respuesta trae `resync=true`.
  - `test_cambios_notificacion_en_feed`: una notificación para mí aparece en `/api/boards/X/changes` y en `/api/changes`.
- [ ] **Step 2:** `bash bin/test.sh cambios` tiene que FALLAR. **Step 3:** Implementar y registrar las 2 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: registro de cambios para el refresco cada 4 segundos`.

### Task 5: Almacenamiento de archivos, imágenes con GD y rutas de archivos públicos

**Files:**
- Create: `app/web/app/archivos.php`, `test/archivos_test.php`, `test/casos/img/` (un `chico.png` de 10×10, un `foto.jpg` de 1000×500 con orientación EXIF 6, un `falso.png` que en realidad es `<?php echo 1;`, un `dibujo.svg` con `<script>`)
- Modify: `app/web/app/respuesta.php` (agregar `RespuestaArchivo`), `app/web/index.php` (atraparla), `app/web/app/rutas.php`, `app/server-config/config.example.php` (`subidas`)

**Interfaces:**
- Produces:
  - `datos_dir(): string`: `config_app()['datos_dir']`, sin barra final. Si falta, `RuntimeException`.
  - `SUBIDA_MAX_BYTES_DEFECTO = 26214400` (25 MB), que se puede pisar con `config['subidas']['max_bytes']`. `IMAGEN_MAX_PROCESAR = 26214400`.
  - `recibir_subida(string $campo = 'file'): array{tmp:string,nombre:string,tamano:int,mime:?string}`: lee `$_FILES[$campo]`, o `$GLOBALS['_archivos_request'][$campo]` en los tests. Sin archivo o con error de subida: 422 `E_UNPROCESSABLE_ENTITY` `No file was uploaded`. Si pasa del máximo, 422 con el mismo mensaje que da Planka cuando corta por tamaño (leer `PK/api/helpers/utils/receive-file.js` y el `uploadError` del controlador) y no se guarda nada. El `mime` se detecta con `finfo` sobre el contenido, nunca por la extensión.
  - `nombre_seguro(string $nombre): string`: sin `/ \ : * ? " < > |` ni controles, sin `..`, como máximo 128 bytes, conservando la extensión (el `filenamify` de Planka, `PK/utils/filenamify.js`).
  - `crear_uploaded_file(string $tipo /*userAvatar|backgroundImage|attachment*/, ?string $mime, int $tamano): string`: crea la fila de `uploaded_file` con `references_total=1` y un id UUID v4, como los migrados.
  - `soltar_uploaded_file(string $id): void`: resta 1 a `references_total` y, al llegar a 0, borra la fila y su carpeta en disco (`removeUnreferencedUploadedFiles` de Planka).
  - `procesar_imagen(string $origen, string $dir, array $variantes /*['cover-180'=>[180,180,'cover'], 'outside-360'=>[360,360,'outside'], 'outside-720'=>[720,720,'outside']]*/, ?string $extForzada = null): ?array{width:int,height:int,ext:string}`: usa GD (`imagecreatefromstring`), rota según EXIF en los JPEG, no agranda, guarda `original.<ext>` (salvo en adjuntos) y cada variante como `<nombre>.<ext>`. Devuelve null si no es una imagen raster (jpeg, png, gif o webp). Un SVG nunca es imagen.
  - `class RespuestaArchivo extends Exception { __construct(public readonly string $ruta, public readonly string $mime, public readonly bool $enLinea, public readonly string $cache, public readonly ?string $nombre = null) }` y `servir_archivo(...)`: never. `emitir_archivo()` manda `Content-Type`, `Content-Length`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox; default-src 'none'`, `Cache-Control` y `Content-Disposition: attachment` cuando `!$enLinea`, y después `readfile`.
  - Rutas (con sesión, API key o Bearer; sin credenciales, 401 como `protectedStaticDirServer`): `GET /user-avatars/:archivoId/:nombre`, `GET /background-images/:archivoId/:nombre` y `GET /favicons/:nombre`. `:nombre` es `original.<ext>` o `<variante>.<ext>` con la regex `^[a-z0-9-]+\.[a-z0-9]+$`, y `:archivoId` es un UUID. Si no existe, 404 sin cuerpo JSON. `Cache-Control: private, max-age=31536000, immutable`. Los favicons de enlaces **no se descargan de internet**: se sirve el de `public/favicons/` si existe y si no, 404 (decisión propia).

- [ ] **Step 1: Tests que fallan:**
  - `test_imagen_ok`: `procesar_imagen(chico.png, …)` devuelve `width=10, height=10, ext='png'` y crea `original.png` y `cover-180.png`.
  - `test_jpeg_rotado`: `foto.jpg` con EXIF 6 devuelve `width=500, height=1000`, y `outside-360.jpg` tiene 360 de ancho.
  - `test_imagen_falsa`: `falso.png` da null, y `recibir_subida` informa `mime='text/x-php'` (o `text/plain`), no `image/png`.
  - `test_svg_no_es_imagen`: `procesar_imagen(dibujo.svg)` da null.
  - `test_subida_demasiado_grande`: con `max_bytes=1000` y un archivo de 2000 bytes, sale 422 y no queda nada en `datos_dir` ni en `uploaded_file`.
  - `test_nombre_seguro`: `../../etc/passwd` da `etc_passwd` (o sea, sin `/` ni `..`), y uno de 300 caracteres `.pdf` termina en `.pdf` con 128 bytes o menos.
  - `test_soltar_borra_en_cero`: con referencias 2 → 1, el archivo sigue; con 1 → 0, se borran la fila y la carpeta.
  - `test_avatar_sin_sesion_401` y `test_avatar_inexistente_404`, con `fx_llamar`.
- [ ] **Step 2:** `bash bin/test.sh archivos` tiene que FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: almacenamiento de archivos con miniaturas GD y rutas protegidas`.

### Task 6: Usuarios (`/api/users*`)

**Files:**
- Create: `app/web/app/api/usuarios.php`, `test/api_usuarios_test.php`
- Modify: `app/web/app/rutas.php`, `app/web/app/validar.php` (`exigir_id_o_me`)

**Interfaces:**
- Consumes: `presentar_usuario()`, `recibir_subida()`, `procesar_imagen()`, `crear_uploaded_file()`, `soltar_uploaded_file()` y `emitir_evento()`.
- Produces (cada una con las entradas, permisos y errores de `PK/api/controllers/users/<accion>.js`):
  - `GET /api/users` → `{items}`. Solo admin o projectOwner; a los demás, 403 `E_FORBIDDEN` `Not enough rights`.
  - `POST /api/users` (admin): `password` con `password_hash(PASSWORD_BCRYPT)`, compatible con el bcrypt `$2b$` de Planka gracias a `password_verify`. 409 `Email already in use` / `Username already in use`.
  - `GET /api/users/:id`: `:id` puede ser `me` (`exigir_id_o_me`). Para mí: `{item, included:{notificationServices}}`. A otro usuario solo lo ve un admin o projectOwner; si no, 404 `User not found`.
  - `PATCH /api/users/:id`, `PATCH /api/users/:id/email`, `PATCH /api/users/:id/password`, `PATCH /api/users/:id/username`: los campos de `lockedFieldNames` (usuarios SSO) dan 403 `Not enough rights`. `currentPassword` se exige cuando lo exige Planka. Desactivar a alguien (`isDeactivated`) cierra sus sesiones.
  - `POST /api/users/:id/avatar` (multipart `file`): solo imágenes. Si no lo es, 422 `File is not image`. Guarda `public/user-avatars/<uuid>/original.<ext>` y `cover-180.<ext>`, suelta el avatar anterior y devuelve `{item}`.
  - `POST /api/users/:id/api-key` (admin): la clave es `<prefijo 8>_<secreto 32>` con el alfabeto de `PK/api/helpers/utils/generate-random-string.js`. Guarda `api_key_prefix`, `api_key_hash = hash('sha256', clave)` y `api_key_created_at`. Devuelve `{item, included:{apiKey}}`. La clave nunca se guarda en claro.
  - `DELETE /api/users/:id` (admin): cascada de `PK/api/helpers/users/delete-related.js` (managers, membresías, suscripciones, favoritos, servicios de notificación, sesiones, vínculos OIDC). Las tarjetas y acciones creadas quedan con el creador en NULL, como en Postgres. Suelta el avatar.
  - Eventos: `userCreate`, `userUpdate` y `userDelete` (alcance `users`: el propio usuario y los admins).

- [ ] **Step 1: Tests que fallan** (uno por regla, por ejemplo):
  - `test_users_index_boarduser_403` / `test_users_index_admin`: devuelve los 7 de los fixtures. Si el que pide no es admin, a los demás no se les ve `email`.
  - `test_users_me`: `GET /api/users/me` trae `item.id` = yo e `included.notificationServices` es un array.
  - `test_users_ver_otro_404`: un boardUser que pide a otro usuario recibe 404 `User not found`.
  - `test_sso_no_cambia_email`: con `is_sso_user=1`, `PATCH …/email` da 403.
  - `test_api_key_nueva`: `included.apiKey` cumple `^[A-Za-z0-9]{8}_[A-Za-z0-9]{32}$` y `auth_por_api_key(apiKey)` devuelve al usuario. La key vieja deja de andar.
  - `test_avatar_no_imagen_422` y `test_avatar_reemplaza`: el `uploaded_file` anterior desaparece y `item.avatar.url` termina en `/original.png`.
  - `test_borrar_usuario_cascada`: no quedan filas suyas en `board_membership`, `project_manager`, `card_membership`, `card_subscription` ni `session`.
  - `test_usuarios_contrato_forma`: las claves de `item` en `GET /api/users/me` son las mismas que en `presentar_usuario` para el mismo usuario. Si hay una grabación nueva de `GET /api/users/me` (Task 26), se compara contra esa.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 10 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: rutas de usuarios, avatar y API keys`.

### Task 7: Proyectos, managers e imágenes de fondo

**Files:**
- Modify: `app/web/app/api/proyectos.php`, `app/web/app/api/membresias.php`, `app/web/app/rutas.php`
- Create: `app/web/app/api/fondos.php`, `test/api_proyectos_test.php`

**Interfaces:**
- Produces:
  - `GET /api/projects/:id` → `{item, included:{users, projectManagers, backgroundImages, baseCustomFieldGroups, boards, boardMemberships, customFields, notificationServices}}`, con la visibilidad de `PK/api/controllers/projects/show.js`. Sin acceso, 404 `Project not found`.
  - `PATCH /api/projects/:id`: `name`, `description`, `backgroundType` (`gradient`|`image`|null), `backgroundGradient`, `backgroundImageId`, `isHidden`, `isFavorite` (escribe `project_favorite`, cualquiera que vea el proyecto) y `ownerProjectManagerId`. Los 403, 409 y 422 con los mensajes de `projects/update.js` (`Background image must be present`, `Owner project manager must be last manager`, etc.). Los gradientes válidos están en `PK/api/models/Project.js`.
  - `DELETE /api/project-managers/:id`: 422 `Must not be last` (leer el texto exacto en `project-managers/delete.js`). Si era el dueño, `owner_project_manager_id` pasa a null según el helper.
  - `POST /api/projects/:projectId/background-images` (multipart `file`, manager): `public/background-images/<uuid>/original.<ext>` + `outside-360`. 422 `File is not image`. Devuelve `{item}` con `presentar_background_image()`.
  - `DELETE /api/background-images/:id`: si era el fondo del proyecto, `background_type` y `background_image_id` pasan a null. Suelta el archivo.
  - Eventos: `projectUpdate`, `projectManagerDelete`, `backgroundImageCreate` y `backgroundImageDelete`.

- [ ] **Step 1: Tests que fallan:** `test_project_show_manager`, `test_project_show_ajeno_404`, `test_favorito_por_usuario` (`isFavorite` true para mí y false para otro manager), `test_fondo_gradiente_sin_valor_422`, `test_ultimo_manager_422`, `test_borrar_fondo_en_uso` (el proyecto queda con `backgroundType=null`) y `test_fondo_subida` (`item.url` termina en `/original.png` y existe `outside-360.png`).
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 5 rutas nuevas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: proyectos, managers e imágenes de fondo`.

### Task 8: Boards y membresías de board

**Files:**
- Modify: `app/web/app/api/tableros.php`, `app/web/app/api/membresias.php`, `app/web/app/rutas.php`
- Test: `test/api_tableros_test.php`

**Interfaces:**
- Produces:
  - `PATCH /api/boards/:id`: `position`, `name`, `defaultView` (`kanban`|`grid`|`list`), `defaultCardType`, `limitCardTypesToDefaultOne`, `alwaysDisplayCardCreator`, `expandTaskListsByDefault`, `displayCardAges` (solo manager) e `isSubscribed` (cualquier miembro, escribe `board_subscription`). Lo que no es `isSubscribed` y lo pide alguien que no es manager da 403 `Not enough rights`. La posición se reordena con `insertar_en_posicion()` entre los boards del proyecto.
  - `POST /api/projects/:projectId/boards` con `importType`: hasta la fase 2 contesta 422 `Invalid import file` (decisión propia; hoy no se usa).
  - `PATCH /api/board-memberships/:id` (`role`, `canComment`; manager): pasar a `editor` pone `can_comment` en null, como al crear.
  - `DELETE /api/board-memberships/:id`: lo puede hacer un manager o el propio miembro (salir del board). Cascada de `PK/api/helpers/board-memberships/delete-one.js`: sus `card_membership` y `card_subscription` del board, `board_subscription` y la asignación de tareas del board.
  - Eventos: `boardUpdate`, `boardMembershipUpdate` y `boardMembershipDelete` (alcance: el board y el usuario afectado).

- [ ] **Step 1: Tests que fallan:** `test_board_renombrar_manager`, `test_board_renombrar_miembro_403`, `test_board_suscribirse_miembro` (y `GET /api/boards/:id` devuelve `isSubscribed=true`), `test_membresia_a_viewer` (`canComment=false`), `test_salir_del_board` (el propio usuario borra su membresía y se van sus `card_membership` del board) y `test_board_import_422`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: edición de boards y membresías`.

### Task 9: Listas (ver, ordenar, mover tarjetas, vaciar, borrar, mover de board)

**Files:**
- Modify: `app/web/app/api/listas.php`, `app/web/app/rutas.php`
- Test: `test/api_listas_test.php`

**Interfaces:**
- Produces:
  - `GET /api/lists/:id` → `{item, included:{cards, cardMemberships, cardLabels, taskLists, tasks, attachments, customFieldGroups, customFields, customFieldValues, users}}`, con las claves de `PK/api/controllers/lists/show.js`. Sin acceso, 404 `List not found`.
  - `PATCH /api/lists/:id` ahora también acepta `boardId` (mover la lista a otro board del mismo proyecto, con editor en los dos). La cascada de tarjetas va como en `PK/api/helpers/lists/update-one.js`. Para mover cada tarjeta se reutiliza `mover_datos_a_otro_board()`.
  - `POST /api/lists/:id/sort {fieldName: name|dueDate|createdAt, order?: asc|desc}`: en listas `archive` o `trash`, 422 `Cannot be sorted as endless list`. Reasigna posiciones `POSICION_SALTO * (i+1)` y devuelve `{item, included:{cards}}`.
  - `POST /api/lists/:id/move-cards {listId}`: mueve todas las tarjetas a otra lista del board, con `prev_list_id`, `list_changed_at` y una acción `moveCard` por tarjeta, como `PK/api/helpers/lists/move-cards.js`. Devuelve `{item, included:{cards, actions}}`.
  - `POST /api/lists/:id/clear`: solo para la lista `trash` (leer `clear.js` por el 403/422 exacto). Borra sus tarjetas con `borrar_tarjetas()`. Emite `listClear`.
  - `DELETE /api/lists/:id`: solo listas finitas. Sus tarjetas pasan a `trash` con `position=null` y `list_changed_at=ahora` (`PK/api/helpers/lists/delete-one.js`). Devuelve `{item, included:{cards}}`.
  - Eventos: `listUpdate`, `listClear`, `listDelete` y `cardUpdate` por cada tarjeta movida.

- [ ] **Step 1: Tests que fallan:** `test_list_show`, `test_sort_por_nombre` (las posiciones quedan 16384, 32768, 49152 en orden alfabético), `test_sort_archive_422`, `test_move_cards` (3 tarjetas y 3 acciones `moveCard`), `test_clear_trash`, `test_clear_activa_rechaza`, `test_borrar_lista_manda_a_papelera` y `test_lista_a_otro_board` (la tarjeta conserva su id, las etiquetas se recrean por nombre en el destino y los no miembros salen).
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: rutas de listas completas`.

### Task 10: Tarjetas (índice paginado, ver, duplicar, leer notificaciones, borrar, sacar miembro)

**Files:**
- Modify: `app/web/app/api/tarjetas.php`, `app/web/app/api/membresias.php`, `app/web/app/rutas.php`
- Test: `test/api_tarjetas_test.php`

**Interfaces:**
- Produces:
  - `GET /api/lists/:listId/cards?before=&search=&userIds=&labelIds=` (para listas sin fin: `archive` y `trash`): orden y `LIMIT 50` de `PK/api/hooks/query-methods/models/Card.js`. `before` es `{listChangedAt, id}` (JSON en la query). `search` busca en `name` y `description` (LIKE con `%` y `_` escapados). `userIds` y `labelIds` son ids separados por coma. Devuelve `{items, included:{users, cardMemberships, cardLabels, taskLists, tasks, attachments, customFieldGroups, customFields, customFieldValues}}`.
  - `GET /api/cards/:id` → `{item, included:{…mismos…}}`, con `item.isSubscribed`.
  - `POST /api/cards/:id/duplicate {position, name?, boardId?, listId?}`: copia etiquetas, miembros, listas de tareas con sus tareas, campos personalizados (`PK/api/helpers/cards/duplicate-one.js` y `copy-custom-fields.js`) y adjuntos de tipo link. Los adjuntos de archivo comparten `uploaded_file` y suman `references_total`. Registra `createCard`. Devuelve `{item, included:{…}}`.
  - `POST /api/cards/:id/read-notifications`: marca `is_read=1` en mis notificaciones de esa tarjeta y devuelve `{item, included:{notifications}}`. Permiso como `read-notifications.js`: admin en proyecto compartido, manager o miembro.
  - `DELETE /api/cards/:id` (editor): `borrar_tarjetas()` más soltar los `uploaded_file` de sus adjuntos. Emite `cardDelete`.
  - `DELETE /api/cards/:cardId/card-memberships/userId::userId`: 404 `User not card member` si no es miembro (leer el texto exacto). Registra la acción `removeMemberFromCard` (no notifica: no está en `INTERNAL_NOTIFIABLE_TYPES`). Emite `cardMembershipDelete`.

- [ ] **Step 1: Tests que fallan:** `test_cards_index_paginado` (60 tarjetas en archive: 50 y después 10 con `before`), `test_cards_index_search`, `test_cards_index_trash_vacio`, `test_card_show_ajeno_404`, `test_duplicar_copia_todo` (las etiquetas, tareas y valores de campos tienen el mismo contenido y ids nuevos), `test_duplicar_archivo_comparte_upload` (`references_total` = 2), `test_read_notifications` (`is_read` = 1 solo en las mías), `test_borrar_tarjeta_suelta_archivos` y `test_sacar_miembro_registra_accion`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: rutas de tarjetas completas`.

### Task 11: Etiquetas y etiquetas de tarjeta

**Files:**
- Create: `app/web/app/api/etiquetas.php`, `test/api_etiquetas_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces: `POST /api/boards/:boardId/labels {position, name?, color}`, `PATCH /api/labels/:id`, `DELETE /api/labels/:id` (cascada a `card_label`), `POST /api/cards/:cardId/card-labels {labelId}` (409 `Label already in card`; la etiqueta tiene que ser del mismo board, si no 404 `Label not found`) y `DELETE /api/cards/:cardId/card-labels/labelId::labelId` (404 `Label not in card`). `const COLORES_ETIQUETA` sale de `PK/api/models/Label.js` (`COLORS`). Todo con `exigir_editor()`. Eventos: `labelCreate`, `labelUpdate`, `labelDelete`, `cardLabelCreate` y `cardLabelDelete`.

- [ ] **Step 1: Tests que fallan:** `test_crear_etiqueta` (posición reordenada como las listas), `test_color_invalido_400`, `test_etiqueta_duplicada_409`, `test_etiqueta_de_otro_board_404`, `test_borrar_etiqueta_saca_de_tarjetas` y `test_viewer_403`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 5 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: etiquetas`.

### Task 12: Checklists (listas de tareas y tareas)

**Files:**
- Create: `app/web/app/api/checklists.php`, `test/api_checklists_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces: `POST /api/cards/:cardId/task-lists {position, name, showOnFrontOfCard?, hideCompletedTasks?}`, `GET /api/task-lists/:id` → `{item, included:{tasks}}`, `PATCH /api/task-lists/:id`, `DELETE /api/task-lists/:id` (borra sus tareas), `POST /api/task-lists/:taskListId/tasks {position, name? | linkedCardId?, isCompleted?}` (422 `Linked card or name must be present`, 404 `Linked card not found`; una tarea vinculada toma el nombre de la tarjeta y queda completa si la tarjeta está cerrada), `PATCH /api/tasks/:id {taskListId?, assigneeUserId?, position?, name?, isCompleted?}` (el asignado tiene que ser miembro del board, si no 404 `User not found`; cambiar `isCompleted` registra `completeTask` o `uncompleteTask` con la `data` de `PK/api/helpers/tasks/update-one.js`) y `DELETE /api/tasks/:id`. Eventos: `taskListCreate/Update/Delete` y `taskCreate/Update/Delete`.

- [ ] **Step 1: Tests que fallan:** `test_checklist_crud`, `test_tarea_vinculada_toma_nombre`, `test_tarea_sin_nombre_ni_vinculo_422`, `test_completar_registra_accion`, `test_asignar_no_miembro_404`, `test_mover_tarea_a_otra_checklist` y `test_borrar_checklist_borra_tareas`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 7 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: checklists y tareas`.

### Task 13: Adjuntos (archivo y enlace), descarga y miniaturas

**Files:**
- Create: `app/web/app/api/adjuntos.php`, `test/api_adjuntos_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Consumes: `recibir_subida()`, `procesar_imagen()`, `crear_uploaded_file()`, `soltar_uploaded_file()`, `servir_archivo()` y `presentar_attachment()`.
- Produces:
  - `POST /api/cards/:cardId/attachments` (multipart o JSON) `{type: file|link, name, url?, requestId?}`. Con `file`: va a `private/attachments/<uuid>/<nombre_seguro>` y `data = {uploadedFileId, filename, mimeType, size, encoding:null, image: {width, height, thumbnailsExtension} | null}`. Las miniaturas `thumbnails/outside-360.<ext>` y `outside-720.<ext>` se generan solo si `procesar_imagen` reconoce la imagen. Con `link`: 422 `Url must be present` si falta. Se guarda `data = {url, hostname}` (`hostname` en minúsculas, sin `www.`). Si la tarjeta no tiene portada y el adjunto es una imagen, pasa a ser su `cover_attachment_id` (`PK/api/helpers/attachments/create-one.js`). Devuelve `{item}` (y `requestId` en `included` si Planka lo devuelve: leer `attachments/create.js`).
  - `PATCH /api/attachments/:id {name}` y `DELETE /api/attachments/:id`: si era la portada, `cover_attachment_id` queda en null. Suelta el archivo.
  - `GET /attachments/:id/download/:filename` y `GET /attachments/:id/download/thumbnails/:archivo` (`:archivo` cumple `^outside-(360|720)\.[a-z0-9]+$`): permiso como `PK/api/controllers/file-attachments/download.js`. Sin acceso o si no existe: 404 `File attachment not found`. En línea van solo `INLINE_MIME_TYPES` (los 10 de Planka) y las imágenes raster. Todo lo demás, SVG y HTML incluidos, va con `Content-Disposition: attachment`. `Cache-Control: private, max-age=86400, no-transform`.
  - Eventos: `attachmentCreate`, `attachmentUpdate` y `attachmentDelete`.

- [ ] **Step 1: Tests que fallan:** `test_subir_imagen_genera_miniaturas`, `test_primera_imagen_es_portada`, `test_link_sin_url_422`, `test_descarga_miembro_200` (`RespuestaArchivo` con el `mime` guardado), `test_descarga_ajeno_404`, `test_svg_se_descarga` (Review Focus 3: `enLinea=false` aunque el mime sea `image/svg+xml`), `test_pdf_en_linea`, `test_borrar_portada` y `test_presentar_igual_a_lectura` (el `item` del POST y el de `GET /api/boards/:id` son iguales).
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: adjuntos con descarga protegida y miniaturas`.

### Task 14: Comentarios con menciones y registro de actividad

**Files:**
- Create: `app/web/app/api/comentarios.php`, `test/api_comentarios_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Consumes: `crear_notificacion()`, `suscriptores_tarjeta()` y `suscriptores_board()` (Task 3).
- Produces:
  - `GET /api/cards/:cardId/comments?beforeId=` → `{items, included:{users}}`, del más nuevo al más viejo, con `LIMIT 50` (`PK/api/hooks/query-methods/models/Comment.js`).
  - `POST /api/cards/:cardId/comments {text}`: puede comentar un editor o un viewer con `can_comment=1`; si no, 403 `Not enough rights`. El texto se guarda **crudo**: el Markdown se dibuja en el cliente. Suma 1 a `card.comments_total`. Si el autor tiene `subscribe_to_card_when_commenting`, lo suscribe a la tarjeta. Notificaciones como `PK/api/helpers/comments/create-one.js`: `mentionInComment` a los mencionados con `@[nombre](userId)` que son miembros del board (regex `/@\[.*?\]\((.*?)\)/`) y `commentCard` a los suscriptores que no fueron mencionados, siempre sin el autor.
  - `PATCH /api/comments/:id {text}` y `DELETE /api/comments/:id`: el autor, o un manager en el caso del borrado (leer `comments/update.js` y `delete.js`). El `DELETE` resta 1 a `comments_total`.
  - `GET /api/boards/:boardId/actions?beforeId=` y `GET /api/cards/:cardId/actions?beforeId=` → `{items, included:{users}}`, con `LIMIT 50` (`PK/api/hooks/query-methods/models/Action.js`). Sin acceso, 404 `Board not found` o `Card not found`.
  - Eventos: `commentCreate`, `commentUpdate` y `commentDelete`.

- [ ] **Step 1: Tests que fallan:** `test_comentar_editor`, `test_comentar_viewer_sin_permiso_403`, `test_comentar_viewer_can_comment`, `test_mencion_notifica` (el mencionado recibe `mentionInComment` y no `commentCard`), `test_mencion_no_miembro_ignorada`, `test_comments_total`, `test_texto_crudo` (`<b>x</b>` vuelve igual en el JSON), `test_comments_paginado` (55 → 50 + 5) y `test_actions_board_paginado`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 6 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: comentarios con menciones y actividad`.

### Task 15: Campos personalizados — grupos base y grupos

**Files:**
- Create: `app/web/app/api/campos.php`, `test/api_campos_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces: `POST /api/projects/:projectId/base-custom-field-groups {name}`, `PATCH` y `DELETE /api/base-custom-field-groups/:id` (solo managers; el `DELETE` borra sus `custom_field` y desvincula o borra los `custom_field_group` que la usan, como `PK/api/helpers/base-custom-field-groups/delete-one.js`). `POST /api/boards/:boardId/custom-field-groups` y `POST /api/cards/:cardId/custom-field-groups` `{position, baseCustomFieldGroupId? | name?}` (422 `Base custom field group or name must be present`, 404 `Base custom field group not found` si el grupo base es de otro proyecto). `GET /api/custom-field-groups/:id` → `{item, included:{customFields, customFieldValues}}`. `PATCH /api/custom-field-groups/:id` (422 `Name must not be null` cuando el grupo no tiene base). `DELETE /api/custom-field-groups/:id`. Eventos: `baseCustomFieldGroupCreate/Update/Delete` y `customFieldGroupCreate/Update/Delete`.

- [ ] **Step 1: Tests que fallan:** `test_grupo_base_crud`, `test_grupo_en_board_con_base`, `test_grupo_sin_base_ni_nombre_422`, `test_grupo_en_tarjeta`, `test_grupo_show_incluye_campos`, `test_nombre_null_con_base_ok` y `test_borrar_base_cascada`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 8 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: grupos de campos personalizados`.

### Task 16: Campos personalizados — campos y valores

**Files:**
- Modify: `app/web/app/api/campos.php`, `app/web/app/rutas.php`
- Test: `test/api_campos_test.php`

**Interfaces:**
- Produces: `POST /api/base-custom-field-groups/:baseCustomFieldGroupId/custom-fields` y `POST /api/custom-field-groups/:customFieldGroupId/custom-fields` `{position, name, showOnFrontOfCard?}`, `PATCH` y `DELETE /api/custom-fields/:id` (el `DELETE` borra sus valores). `PATCH /api/cards/:cardId/custom-field-values/customFieldGroupId::customFieldGroupId[:]customFieldId::customFieldId {content}` hace un upsert por `(card_id, custom_field_group_id, custom_field_id)`. El grupo tiene que ser del board de la tarjeta o de la propia tarjeta, y el campo, del grupo o de su base (404 `Custom field group not found` / `Custom field not found`). `DELETE` a la misma ruta da 404 `Custom field value not found` si no existe. Eventos: `customFieldCreate/Update/Delete` y `customFieldValueUpdate/Delete`.

- [ ] **Step 1: Tests que fallan:** `test_campo_en_grupo`, `test_campo_en_base_aparece_en_grupos`, `test_valor_upsert` (dos `PATCH` dejan una sola fila con el último `content`), `test_valor_campo_de_otro_grupo_404`, `test_borrar_valor_inexistente_404`, `test_router_ruta_valores` (`/api/cards/1/custom-field-values/customFieldGroupId:2:customFieldId:3` llega con `customFieldGroupId=2` y `customFieldId=3`) y `test_mover_tarjeta_conserva_valores` (sigue andando la regla del Plan 1).
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 6 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: campos personalizados y sus valores`.

### Task 17: Notificaciones y servicios de notificación

**Files:**
- Create: `app/web/app/api/notificaciones.php`, `app/web/app/servicios_aviso.php`, `test/api_notificaciones_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces:
  - `GET /api/notifications` → `{items, included:{users}}`: mis no leídas, de la más nueva a la más vieja, con `LIMIT 100` (`PK/api/hooks/query-methods/models/Notification.js`). `GET /api/notifications/:id` → `{item, included:{users}}` (si no es mía, 404 `Notification not found`). `PATCH /api/notifications/:id {isRead}`. `POST /api/notifications/read-all` → `{items}` con las que se marcaron. Eventos: `notificationUpdate` (alcance `users=[yo]`).
  - `POST /api/users/:userId/notification-services` (solo yo) y `POST /api/boards/:boardId/notification-services` (manager del proyecto) `{url, format: text|markdown|html}`: 409 `Limit reached` con el tope de `PK/api/helpers/notification-services/create-one-in-*.js`. `PATCH` y `DELETE /api/notification-services/:id`. `POST /api/notification-services/:id/test` encola un aviso de prueba y devuelve `{item}`.
  - `enviar_avisos_pendientes(int $max = 50): int`, que llama el cron. Planka usa Apprise, que en Hostinger no existe. Decisión propia: se mandan los esquemas `json://` y `jsons://` (POST JSON `{"title","body","type":"info"}`, el formato del notificador JSON de Apprise) y `tgram://<token>/<chat>` (`sendMessage` de Telegram con `parse_mode` según el formato). Cualquier otro esquema queda `fallido` con `ultimo_error='esquema no soportado'`. Se reintenta 3 veces (1, 5 y 30 min) ante errores de red o 5xx.
  - Eventos: `notificationServiceCreate/Update/Delete`.

- [ ] **Step 1: Tests que fallan:** `test_notifications_solo_mias_no_leidas`, `test_notification_ajena_404`, `test_read_all` (todas mis notificaciones quedan con `is_read=1` y las de otro no se tocan), `test_servicio_usuario_solo_propio` (crear un servicio para otro usuario da 404 `User not found`), `test_servicio_limite_409`, `test_servicio_json_envio` (con `aviso_http` reemplazado por un falso, `enviar_avisos_pendientes()` hace un POST a `https://…` con `title` y `body` y la fila queda `enviado`) y `test_servicio_esquema_desconocido`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 9 rutas y el envío (el HTTP va detrás de `aviso_http(string $url, string $cuerpo, array $headers): array{status:int,cuerpo:string}`, que el test reemplaza). **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: notificaciones y servicios de notificación`.

### Task 18: Webhooks (CRUD y entrega desde la cola)

**Files:**
- Create: `app/web/app/api/webhooks.php`, `app/web/app/webhooks_envio.php`, `test/api_webhooks_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces:
  - `GET /api/webhooks` → `{items}`, `POST /api/webhooks {name, url, accessToken?, events?, excludedEvents?}`, `PATCH /api/webhooks/:id` y `DELETE /api/webhooks/:id`. Solo admin; a los demás, 404 pelado (`is-admin`). Como máximo **10** (409 `Limit reached`). `events` y `excludedEvents` se cruzan con `EVENTOS_WEBHOOK`, y si vienen los dos, gana `events` (`PK/api/helpers/webhooks/create-one.js`). `url` tiene que ser `http(s)://`. Eventos: `webhookCreate/Update/Delete`.
  - `enviar_webhooks_pendientes(int $max = 50): int`: toma filas `pendiente` con `proximo <= ahora` y las marca `enviando` con un `UPDATE ... WHERE estado='pendiente'` atómico antes de mandar, para que no se dupliquen. Hace el POST del cuerpo tal cual con los headers `Content-Type: application/json`, `User-Agent: planka (+<base_url>)` y `Authorization: Bearer <accessToken>` si hay token, con timeout de 10 s y sin seguir redirecciones. Con 2xx queda `enviado`. Con red caída o 5xx, reintenta a los 1, 5 y 30 min y después `fallido`. Con 4xx, `fallido` sin reintento. El HTTP va detrás de `webhook_http(string $url, string $cuerpo, array $headers): array{status:int,cuerpo:string}`.

- [ ] **Step 1: Tests que fallan:** `test_webhooks_no_admin_404`, `test_webhook_crear_filtra_eventos` (`events=["cardCreate","inventado"]` queda `["cardCreate"]`), `test_webhook_limite_10`, `test_entrega_ok` (el falso recibe los headers exactos y el cuerpo con `event`, `data`, `prevData` y `user`), `test_entrega_reintento_5xx` (`intentos=1` y `proximo` a 1 min) y `test_entrega_no_duplica` (dos llamadas seguidas mandan cada fila una sola vez).
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: webhooks salientes con el formato de Planka`.

### Task 19: Bootstrap, config, términos, access tokens y rutas públicas

**Files:**
- Create: `app/web/app/api/sistema.php`, `test/api_sistema_test.php`
- Modify: `app/web/app/rutas.php`, `app/web/app/oidc.php` (extraer el canje y la validación para reutilizarlos), `test/endurecimiento_test.php` (lista de rutas públicas)

**Interfaces:**
- Produces:
  - `const RUTAS_PUBLICAS = ['GET /api/bootstrap', 'GET /api/terms', 'POST /api/access-tokens', 'POST /api/access-tokens/exchange-with-oidc', 'POST /api/access-tokens/debug-oidc', 'POST /api/access-tokens/accept-terms', 'POST /api/access-tokens/revoke-pending-token', 'GET /swagger.json', 'GET /api/docs'];`. Estas no llaman a `usuario_api()` (o usan una variante opcional `usuario_api_opcional(): ?array`). El test de endurecimiento "toda ruta /api/ sin credenciales responde 401" las saltea.
  - `GET /api/bootstrap` → `{item:{oidc:{authorizationUrl, endSessionUrl, isEnforced:true}, termsLanguages:[...], version:"2.1.1"}}`, y para un admin además `activeUsersLimit: null`, como `PK/api/helpers/bootstrap/present-one.js`. Para `oidc` hay que mirar `PK/api/hooks/oidc/` (`getBootstrap`).
  - `GET /api/terms?language=` → `{item:{type, language, content}}` con un texto propio corto en `es-ES` y `en-US` (`app/web/app/terminos/<idioma>.md`).
  - `GET /api/config` y `PATCH /api/config` (admin; si no, 404 pelado). Como el SMTP está en la config del servidor, `item` **omite** los campos `smtp*` (igual que Planka con `SMTP_HOST` por entorno). `PATCH` acepta los campos y devuelve el mismo `item`. `POST /api/config/test-smtp` → 403 `E_FORBIDDEN` `Not available`. Para probar el correo está `php bin/cron.php --probar-correo <email>` (Task 22).
  - `POST /api/access-tokens` → 403 `Use single sign-on` (OIDC forzado). `POST /api/access-tokens/exchange-with-oidc {code, nonce, withHttpOnlyToken?}` reutiliza el canje de `oidc.php` y `resolver_usuario_oidc()`, crea la sesión y devuelve `{item: <token>}` con los errores de `exchange-with-oidc.js` (401 `Invalid code or nonce`, etc.). `POST /api/access-tokens/debug-oidc` (admin) devuelve los claims. `accept-terms` y `revoke-pending-token` → 401 `Invalid pending token` / 404 `Pending token not found` (no hay tokens pendientes porque los términos no son obligatorios). `DELETE /api/access-tokens/me` solo con sesión, Bearer o cookie (con API key, 404 pelado): cierra la sesión y devuelve `{item: <token>}`.
  - `PATCH /api/_internal/config`: siempre 404 pelado (no hay usuario interno).

- [ ] **Step 1: Tests que fallan:** `test_bootstrap_publico` (sin credenciales da 200 y `item.oidc.isEnforced=true`), `test_bootstrap_admin_extra`, `test_config_no_admin_404`, `test_config_sin_smtp` (ninguna clave empieza con `smtp`), `test_test_smtp_403`, `test_access_token_sso_403`, `test_exchange_oidc_ok` (con `oidc_http` falso, devuelve un token que sirve como Bearer), `test_logout_api_key_404`, `test_logout_bearer` (después el Bearer da 401), `test_internal_404` y la versión actualizada de `rutas: toda ruta /api/ sin credenciales responde 401`, que excluye `RUTAS_PUBLICAS`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar las 12 rutas. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: bootstrap, config, términos y access tokens`.

### Task 20: Búsqueda global

**Files:**
- Create: `app/web/app/api/busqueda.php`, `test/api_busqueda_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces: `GET /api/search?q=<texto>&limit=<1..50, defecto 20>`, una ruta propia (Planka no la tiene). Respuesta `{"items":{"cards":[...],"boards":[...]},"included":{"lists":[...],"boards":[...],"projects":[...]}}`. `items.cards` son las tarjetas de listas finitas, archive incluido, cuyo `name` o `description` contiene `q`, sin distinguir mayúsculas ni acentos (colación `utf8mb4_unicode_ci`, LIKE con `%`, `_` y `\` escapados), ordenadas por `updated_at` o `created_at` de más nueva a más vieja. `items.boards` son los boards cuyo nombre contiene `q`. Todo se limita a los boards que veo, con la misma regla que `api_proyectos_index`. Con `q` de menos de 2 o más de 128 caracteres, 400 `E_MISSING_OR_INVALID_PARAMS`. Los **filtros del tablero** (persona, etiqueta, vencimiento, texto) se resuelven en el cliente con los datos de `GET /api/boards/:id`. En el servidor solo están los de `GET /api/lists/:listId/cards` (Task 10). Decisión propia.

- [ ] **Step 1: Tests que fallan:** `test_busca_por_nombre`, `test_busca_en_descripcion`, `test_busca_sin_acento` (`camion` encuentra `Camión`), `test_no_ve_ajenas` (una tarjeta de un board sin acceso no aparece), `test_busca_boards`, `test_comodines_escapados` (`100%` no matchea `1000`) y `test_q_corta_400`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: búsqueda global`.

### Task 21: Correo por SMTP de Google y recordatorios de vencimiento

**Files:**
- Create: `app/web/app/correo/smtp.php`, `app/web/app/correo/enviar.php`, `app/web/app/recordatorios.php`, `test/correo_test.php`
- Modify: `app/server-config/config.example.php` (`correo` => `host`, `puerto`, `usuario`, `remitente`, `nombre_remitente`, `clave_app`, `solo_a`; `recordatorios` => `horas_antes`), `app/web/app/correo/plantillas.php`

**Interfaces:**
- Produces:
  - `smtp_enviar(array $cfg, string $para, string $asunto, string $html, string $texto, ?callable $conexion = null): void`. Es un cliente propio: `stream_socket_client("tcp://smtp.gmail.com:587")` → `EHLO` → `STARTTLS` → `stream_socket_enable_crypto(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | TLSv1_3)` con verificación de certificado → `EHLO` → `AUTH LOGIN` → `MAIL FROM` / `RCPT TO` / `DATA` → `QUIT`. Cada respuesta se verifica por su código. Si algo falla, tira `RuntimeException` con la línea del servidor, sin la clave. El mensaje es MIME `multipart/alternative` (texto y HTML, UTF-8, base64), con `Subject` y nombre del remitente codificados en `=?UTF-8?B?…?=`, `Message-ID` y `Date`, y los puntos al inicio de línea duplicados. `$conexion` permite que el test inyecte un servidor falso.
  - `enviar_correos_pendientes(int $max = 20): int`: toma filas de `correo_cola` como el envío de webhooks (estado atómico y 3 reintentos). Si `correo.solo_a` no está vacío, **todo** va a esa dirección con el asunto `[para: <original>] <asunto>`. Si `correo.clave_app` está vacía, no manda nada y devuelve 0 (correo apagado).
  - `encolar_recordatorios(): int`: busca tarjetas con `due_date` y `is_due_completed = 0` (o null), que no estén cerradas y estén en listas finitas. Tipo `antes`: `due_date` entre ahora y ahora + `horas_antes` (24 por defecto). Tipo `vencida`: `due_date` entre ahora − 1 día y ahora. Los destinatarios son los miembros de la tarjeta (o sus suscriptores si no tiene miembros), activos. Cada `(card, user, tipo, due_date)` sale **una sola vez** gracias a `recordatorio_enviado`; si cambia el `due_date`, vuelve a avisar. Solo correo, sin fila en `notification`, porque Planka no tiene ese tipo y agregarlo rompería a los clientes (decisión propia). Los textos `es` y `en` van en `plantillas.php`.

- [ ] **Step 1: Tests que fallan:** `test_smtp_conversacion` (el falso guarda los comandos: `EHLO`, `STARTTLS`, `AUTH LOGIN`, `MAIL FROM:<ithos@…>`, `RCPT TO:<x@y>`, `DATA`, `QUIT`; la clave no aparece en ningún mensaje de error), `test_smtp_error_535` (tira con `535`), `test_mime_utf8` (un asunto con `ñ` sale como `=?UTF-8?B?`), `test_punto_al_inicio` (lo que recibe el falso después de `DATA` no tiene ninguna línea que sea solo `.` antes del terminador `
.
`), `test_solo_a_redirige` (Review Focus 4), `test_correo_apagado`, `test_recordatorio_una_vez` (dos corridas dejan una fila en `correo_cola`), `test_recordatorio_vuelve_si_cambia_fecha` y `test_recordatorio_no_cerrada`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: correo por SMTP de Google y recordatorios de vencimiento`.

### Task 22: `bin/cron.php`: colas, purgas y backup diario

**Files:**
- Create: `bin/cron.php`, `app/web/app/cron.php` (la lógica, para poder probarla), `app/web/app/backup.php`, `test/cron_test.php`
- Modify: `bin/deploy.py` (comando `cron`: sube `bin/cron.php` a `~/tareas_bin/<destino>/cron.php`; `test` también sube `cron.php`), `app/server-config/config.example.php` (`backup` => `dir`, `dias`)

**Interfaces:**
- Produces:
  - CLI: `php ~/tareas_bin/<destino>/cron.php --app <webroot>/app [--probar-correo <email>] [--solo <tarea>]`. Carga `<app>/bootstrap.php`. La config sale sola de la ruta de `--app`, por `ruta_config_de()`. Si no se corre por CLI, se niega (`PHP_SAPI !== 'cli'`).
  - `cron_correr(DateTimeImmutable $ahora): array<string,int>`: toma un `flock` exclusivo y no bloqueante sobre `datos_dir/cron.lock`. Si ya está tomado, devuelve `['bloqueado'=>1]` sin hacer nada. Tareas y frecuencia (registradas en `cron_estado`):
    - cada minuto: `enviar_correos_pendientes`, `enviar_webhooks_pendientes`, `enviar_avisos_pendientes` y `encolar_recordatorios`;
    - cada hora: `purgar_cambios` (más de 7 días), `purgar_api_uso`, las filas `enviado` o `fallido` de las colas con más de 30 días, `api_falla` vencidas, `session` vencidas o borradas con más de 30 días, y `uploaded_file` con `references_total = 0` (más sus carpetas);
    - por día, después de las 03:00 de `America/Argentina/Buenos_Aires`, si hoy todavía no corrió: `hacer_backup()`.
  - Las filas que quedaron en `enviando` más de 10 minutos (por un cron que murió) vuelven a `pendiente`.
  - `hacer_backup(): string`: PHP puro (en Hostinger `shell_exec` y `mysqldump` no están disponibles desde PHP). Genera `<backup.dir>/<AAAA-MM-DD>/base.sql.gz` (por cada tabla, `SHOW CREATE TABLE` e `INSERT` de a 500 filas, con `gzopen`) y `archivos.zip` (`ZipArchive` de `datos_dir`, sin `cron.lock`). Borra las carpetas con más de `backup.dias` días (14 por defecto). `backup.dir` por defecto es `~/tareas_backups/<carpeta del sitio>`, siempre fuera del webroot. Si un archivo de origen falla, el backup del día queda marcado como incompleto en el log y no se borra el backup anterior.

- [ ] **Step 1: Tests que fallan:** `test_cron_lock` (con el lock tomado por otro handle, devuelve `bloqueado`), `test_cron_no_duplica` (Review Focus 5: dos `cron_correr` seguidos con una fila de correo y una de webhook mandan 1 y 1, y un recordatorio sale una vez), `test_cron_rescata_enviando`, `test_purga_horaria_una_vez` (a las 10:00 corre y a las 10:30 no), `test_backup_restaurable` (el `base.sql.gz` cargado en una base `tareas_bk_test` reproduce el conteo de filas de 3 tablas), `test_backup_rota_viejos` (con `dias=2`, la carpeta de hace 3 días desaparece) y `test_cron_solo_cli`.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: cron por minuto con colas, purgas y backup diario`.

### Task 23: `swagger.json` en `/swagger.json` y `/api/docs`

**Files:**
- Create: `app/web/app/api/docs.php` (descripciones propias por ruta), `test/api_docs_test.php`
- Modify: `app/web/app/rutas.php`

**Interfaces:**
- Produces: `GET /swagger.json` (ruta de Planka) y `GET /api/docs` (spec §5.5) devuelven el mismo documento OpenAPI 3.0.3, **generado** recorriendo `$GLOBALS['_rutas']`. El patrón de Planka se pasa a `{param}`, y `userId::userId` a `userId:{userId}`. Cada operación lleva `tags` (el recurso), `summary` en español tomado de `docs.php`, los `parameters` de ruta, `security: [{apiKey:[]},{bearer:[]}]` (salvo `RUTAS_PUBLICAS`) y respuestas `200`, `400`, `401`, `403`, `404`, `409` y `422`, con el esquema `Error {code, message}`. Las descripciones se escriben de cero, no se copian las anotaciones `@swagger` de Planka. `servers: [{url: base_url}]`. Sin interfaz Swagger UI (no hay CDN en producción).

- [ ] **Step 1: Tests que fallan:** `test_docs_cubre_todas` (cada ruta registrada `/api/*` tiene un `paths[…][metodo]`), `test_docs_summary_no_vacio`, `test_docs_publico` (sin credenciales da 200), `test_docs_iguales` (`/swagger.json` y `/api/docs` son idénticos) y `test_docs_param_planka` (existe `/api/cards/{cardId}/card-memberships/userId:{userId}`).
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: swagger.json generado desde la tabla de rutas`.

### Task 24: Endurecimiento antes de salir

**Files:**
- Create: `test/permisos_rutas_test.php`, `test/casos/rutas_planka.txt` (las 109 líneas `MÉTODO /ruta` de `PK/config/routes.js`: es una lista de rutas, no código)
- Modify: `app/web/app/respuesta.php`, `app/web/.htaccess`, `app/web/app/oidc.php` (back-channel, si corresponde), `app/web/app/rutas.php`

**Interfaces:**
- Produces:
  - Headers en **toda** respuesta (`emitir_respuesta`, `emitir_web` y `emitir_archivo`): `X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none'` (más `default-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'none'` en `emitir_web`), `Referrer-Policy: same-origin` y `X-Content-Type-Options: nosniff`. `Strict-Transport-Security: max-age=31536000` solo si el request llegó por HTTPS. Los mismos headers en `.htaccess`, para los archivos estáticos que no pasan por PHP.
  - Back-channel logout: primero se lee `https://ithub.intellihelp.tech/.well-known/openid-configuration`. **Solo si** dice `backchannel_logout_supported: true`, se implementa `POST /oidc-backchannel-logout`: un `logout_token` JWT RS256 verificado con el JWKS de ITHub (`openssl_verify`), con `iss`, `aud=client_id`, `events` con la clave `http://schemas.openid.net/event/backchannel-logout` y sin `nonce`. Cierra todas las sesiones del usuario del `sub` (por `identity_provider_user`). Si ITHub no lo soporta, no se hace y queda anotado en el informe de la tarea (no hace falta: las sesiones vencen a los 30 días y el logout local ya anda).

- [ ] **Step 1: Tests que fallan:**
  - `test_rutas_planka_completas`: cada línea de `rutas_planka.txt` está registrada (método y patrón), salvo `GET /*`, que es la interfaz del Plan 3. Tiene que haber 102 `/api/*` y las de archivos.
  - `test_no_miembro_nunca_ve` (Review Focus de permisos): se arma un mundo con un objeto de cada recurso (proyecto con dueño, board, listas finitas y archive, tarjeta, etiqueta, checklist, tarea, adjunto de archivo, comentario, grupo base, grupo, campo, valor, notificación del usuario 1, servicio y webhook). El usuario 9 (`boardUser`, sin membresías) llama **cada ruta registrada** con los ids reales (`id_para_ruta(string $patron): array`, que elige el id según el segmento anterior al parámetro) y un cuerpo válido mínimo. Cada respuesta tiene que ser 403 o 404, salvo una lista blanca explícita: `GET /api/projects` (200 con `items=[]`), `GET /api/users/me`, `GET /api/notifications` (`[]`), `POST /api/notifications/read-all`, `POST /api/users/9/notification-services`, `GET /api/search` (vacío), `GET /api/changes`, `DELETE /api/access-tokens/me` y las `RUTAS_PUBLICAS`. Ninguna respuesta 200 trae datos de los objetos del mundo (se busca su `name` en el JSON).
  - `test_viewer_no_escribe`: el usuario 8, `viewer` sin `can_comment`, recibe 403 en cada ruta de escritura de board, lista, tarjeta, etiqueta, checklist, adjunto, comentario y campo, salvo `PATCH /api/cards/:id {isSubscribed}`, `PATCH /api/boards/:id {isSubscribed}` y `POST /api/cards/:id/read-notifications`.
  - `test_headers_seguridad`: `emitir_respuesta`, `emitir_web` y `emitir_archivo` mandan `X-Frame-Options: DENY` y `frame-ancestors 'none'` (verificado sobre el código fuente, como el test de headers del Plan 1).
  - `test_html_servidor_escapa`: `pages/inicio.php` y `plantillas.php` con un nombre `<script>` producen `&lt;script&gt;`.
  - `test_backchannel` (solo si se implementa): un token firmado con una clave de prueba cierra las sesiones, y con la firma mal da 400 sin cerrar nada.
- [ ] **Step 2:** FALLAR. **Step 3:** Implementar y corregir cada ruta que el test de permisos agarre. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `feat: endurecimiento de seguridad y test de permisos en todas las rutas`.

### Task 25: README y config de ejemplo al día

**Files:**
- Modify: `README.md`, `app/server-config/config.example.php`

**Interfaces:**
- Produces: un `config.example.php` con todas las claves nuevas vacías (`correo.*`, `recordatorios.horas_antes`, `subidas.max_bytes`, `backup.dir`, `backup.dias`, `datos_dir`). El README explica en 1 o 2 líneas cada una: cómo correr el cron a mano, cómo probar el correo y cómo restaurar un backup (`gunzip < base.sql.gz | mariadb …` y descomprimir `archivos.zip` en `datos_dir`).

- [ ] **Step 1:** Test `test_config_ejemplo_completo` (en `test/schema_test.php`): cada clave que el código lee con `config_app()[...]`, buscada con regex en `app/web/app/**/*.php`, existe en `config.example.php`, y ningún valor del ejemplo está lleno salvo `port`, `host` y `puerto`.
- [ ] **Step 2:** FALLAR. **Step 3:** Completar. **Step 4:** Todo verde.
- [ ] **Step 5:** Commit `docs: config de ejemplo y README de servicios`.

### Task 26: Despliegue a pruebas, cron en Hostinger y prueba con ITHOS

**Files:**
- Modify: `app/server-config/tareas-pruebas.php` (ignorado por git), `bin/prueba_ithos.py` (solo si hace falta agregar comprobaciones; `comun/planka.py` de ITHOS no se toca)

**Interfaces:**
- Consumes: todo lo anterior. Los comandos `deploy.py migrar` (Task 2) y `cron` (Task 22).

- [ ] **Step 1:** Completar `tareas-pruebas.php` con `datos_dir` = `/home/u566451014/tareas_datos/pruebas`, `backup.dir` = `/home/u566451014/tareas_backups/pruebas` y `correo` = `smtp.gmail.com`, `587`, usuario y remitente `ithos@intellihelp.tech`, `solo_a` = `ithos@intellihelp.tech` (en pruebas nadie más recibe correo). La `clave_app` es la misma de ITHOS: se toma del repo privado `tareas-intellihelp-claves` o de la config de ITHOS y se escribe directo en el archivo, **sin imprimirla**. Si no está a mano, se deja vacía (el correo queda apagado) y se anota en el informe.
- [ ] **Step 2:** `python bin/deploy.py config --pruebas`, `migrar --pruebas` (tiene que decir `aplicadas: [1]`), `app --pruebas`, `cron --pruebas` y `check --pruebas` (`Sintaxis PHP: OK`).
- [ ] **Step 3:** Cron de Hostinger cada minuto: `/usr/bin/php /home/u566451014/tareas_bin/pruebas/cron.php --app /home/u566451014/domains/intellihelp.tech/public_html/tareas-nuevo/app`. Se busca la operación de cron jobs con el MCP `hostinger-hosting` (`search` "cron"). Si existe, se crea el cron con ella. Si no, se deja el comando exacto en el informe para cargarlo en hPanel. Después: `python bin/deploy.py run "php ~/tareas_bin/pruebas/cron.php --app <webroot>/app --solo correo --probar-correo ithos@intellihelp.tech" --pruebas` tiene que terminar sin error (si el correo está apagado, dice `correo apagado`).
- [ ] **Step 4:** `python bin/deploy.py test --pruebas`: todas las baterías en verde en el servidor.
- [ ] **Step 5:** `python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech` con `ITHOS_PLANKA_KEY`: todo sin `PlankaError`, igual que en el Plan 1. Después, `GET https://tareas-nuevo.intellihelp.tech/api/docs` da 200 y `GET /api/boards/<board de ITHOS>/changes` con la key de ITHOS devuelve `{"items":[],"cursor":…}`.
- [ ] **Step 6:** Commit `chore: despliegue del Plan 2 a pruebas` (si cambió algo versionado) y `git push` a `origin main`.
