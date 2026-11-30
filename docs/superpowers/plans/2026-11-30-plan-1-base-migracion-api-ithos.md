# Plan 1 — Base, migración y API de ITHOS — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tener `tareas-intellihelp` corriendo en una instalación de pruebas de Hostinger con todos los
datos de Planka migrados (mismos IDs), login por ITHub y las rutas de la API que usa ITHOS
respondiendo igual que Planka 2.1.1.

**Architecture:** PHP 8.2 sin framework, con un front controller (`app/web/index.php`) que enruta
`/api/*` a controladores chicos por recurso y `/oidc-callback` al login. Usa MariaDB con un esquema
espejo del de Planka. El contrato de la API se fija con respuestas grabadas de la instancia real de
Planka, y cada ruta nueva se prueba contra ellas.

**Tech Stack:** PHP 8.2 (pdo_mysql, mbstring, openssl, curl), MariaDB 10.11 (local portable y en
Hostinger), Python 3.12 (`bin/deploy.py`, `bin/grabar_contrato.py`), Hostinger CLI/MCP.

**Spec:** `tareas-intellihelp/docs/superpowers/specs/2026-11-30-tareas-intellihelp-design.md`

**Hoja de ruta (cada plan se escribe cuando termina el anterior):**
1. **Este plan**: base, migración, login y API de ITHOS en pruebas.
2. Interfaz del tablero: kanban, detalle de tarjeta, actualización cada 4 segundos, marca IntelliHelp, celular.
3. Resto de la paridad con Planka: las 109 rutas, etiquetas, checklists, adjuntos, comentarios, campos personalizados, notificaciones, correo, webhooks, cron.
4. Búsqueda, filtros, atajos, revisión de seguridad, backups.
5. Día del cambio (DNS público + DNS de la VPN) y baja de Planka.
6. Fase 2 (lo que Trello tiene y Planka no): vistas, plantillas, automatizaciones, correo a tablero, etc.

## Global Constraints

- PHP **8.2**, sin framework, sin Composer en producción, sin paso de compilación. Misma estructura que `crm-intellihelp`: `app/web/`, `app/web/app/`, `app/server-config/`, `app/db/`, `bin/`, `test/`.
- Base **MariaDB 10.11**, `utf8mb4`, InnoDB. Desde la app: host `127.0.0.1`, puerto `3306`.
- IDs `BIGINT UNSIGNED`, **siempre como texto** en el JSON. Generador igual a `next_id()` de Planka: `((ms - 1567191600000) << 23) | (1 << 10) | (seq % 1024)`.
- API key: `hash('sha256', $clave)` comparado con `user_account.api_key_hash`; header `X-API-Key`. También `Authorization: Bearer <token>`.
- Errores con el formato de Planka: `{"code":"E_NOT_FOUND","message":"..."}` (404), `E_UNAUTHORIZED` (401), `E_FORBIDDEN` (403), `E_MISSING_OR_INVALID_PARAMS` (400). Los textos exactos salen de las respuestas grabadas.
- Fechas en el JSON: ISO 8601 UTC con milisegundos (`2026-11-30T03:12:45.123Z`). En la base: `DATETIME(3)` en UTC.
- Secretos (contraseña de la base, `SECRET_KEY`, secreto OIDC, contraseña de aplicación de Google) **solo** en `app/server-config/config.php` (ignorado por git) y en el repo privado `tareas-intellihelp-claves`. `planka.sql`, `planka.dump` y las respuestas grabadas de producción **nunca** entran al repo.
- No se copia código de Planka. `Documentacion-DC/` se usa como referencia de comportamiento.
- Comentarios y textos en español rioplatense, igual que el resto de la casa.

## Review Focus

1. **Persona que entró a Planka con Google y ahora entra por ITHub** (otro `sub`): tiene que caer en su usuario de siempre por email. Lo prueba la Task 8 (`test_login_cae_por_email`).
2. **Texto con tabulaciones, saltos de línea, barras invertidas, `\N` o emojis en `planka.sql`** (descripciones de tarjetas): tiene que migrar byte a byte. Lo prueba la Task 3 (`test_copy_escapes`).
3. **ITHOS mueve una tarjeta a otro tablero** (`PATCH` con `boardId`+`listId`): se conservan el id, los miembros y los comentarios, y se actualizan `board_id`, `prev_list_id` y `list_changed_at`. Lo prueba la Task 7 (`test_mover_a_otro_board`).
4. **API key equivocada repetida** (alguien probando claves en internet): a la 20.ª falla en 10 minutos desde la misma IP responde 429, y la key buena de otra IP sigue andando. Lo prueba la Task 5 (`test_limite_intentos`).
5. **Usuario que no es miembro pide un tablero ajeno**: 404 `E_NOT_FOUND` (Planka no revela que existe), nunca 403 ni los datos. Lo prueba la Task 6 (`test_board_ajeno_404`).

---

### Task 0: Repositorio, MariaDB local y batería de tests

**Files:**
- Create: `tareas-intellihelp/.gitignore`, `README.md`, `test/run_tests.php`, `test/lib/t.php`, `bin/mariadb-dev.ps1`, `app/server-config/config.example.php`

**Interfaces:**
- Produces: `ok(bool $cond, string $nombre): void`, `igual(mixed $esperado, mixed $real, string $nombre): void`, `test_db(): PDO` (base `tareas_test` vacía con el esquema cargado, recreada en cada corrida); `run_tests.php` incluye todos los `test/*_test.php` y sale con código 1 si algo falló.

- [ ] **Step 1:** `git init` en `tareas-intellihelp/`. El `.gitignore` incluye `app/server-config/config.php`, `app/server-config/*-pruebas.php`, `bin/deploy.local.json`, `test/contrato/grabado/`, `*.sql.local`, `datos/`.
- [ ] **Step 2:** `bin/mariadb-dev.ps1` descarga MariaDB 10.11 LTS en zip desde mariadb.org a `C:\Users\bsierra\mariadb-dev` (fuera del repo), la inicializa con `mariadb-install-db` y la levanta en el puerto 3307 (root sin clave, solo localhost). Correrlo y verificar con `mariadb -P 3307 -u root -e "select version()"`: tiene que devolver `10.11.x`.
- [ ] **Step 3:** Escribir `test/lib/t.php` y `test/run_tests.php` al estilo del CRM, con la salida `[OK]/[XX]` y el resumen `N pruebas · N correctas · N fallidas`. Agregar un `test/humo_test.php` con `ok(true,'arranca')`.
- [ ] **Step 4:** Correr `php test/run_tests.php`. Tiene que salir `1 pruebas · 1 correctas · 0 fallidas`.
- [ ] **Step 5:** `config.example.php` con las claves vacías: `db` (host, port, name, user, pass), `base_url`, `secret_key`, `oidc` (issuer, client_id, client_secret, scopes, roles_attribute, admin_roles, project_owner_roles, board_user_roles), `correo` (remitente, clave_app, solo_a), `datos_dir`.
- [ ] **Step 6:** Commit `chore: estructura inicial, MariaDB local y batería de tests`.
- [ ] **Step 7 (pedir confirmación a Brian antes):** crear en GitHub `bsierra4262/tareas-intellihelp` (público) y `bsierra4262/tareas-intellihelp-claves` (privado) con `gh repo create` y hacer push.

### Task 1: Grabar el contrato de la API desde Planka real

**Files:**
- Create: `bin/grabar_contrato.py`, `test/contrato/README.md`
- Output (gitignored): `test/contrato/grabado/*.json`

**Interfaces:**
- Produces: un archivo por llamada, `NN-<metodo>-<ruta-normalizada>.json` = `{"request":{method,path,body},"status":int,"response":<json>}`. Antes de guardar, los IDs, fechas y tokens se reemplazan por marcadores estables (`<id:project:1>`, `<fecha>`, …) para comparar la forma de la respuesta y no los valores.

- [ ] **Step 1:** El script recibe `--url https://tareas.intellihelp.tech` y la API key desde la variable `PLANKA_API_KEY` (la de Brian, generada en Planka → Perfil → API key; no se usa la de ITHOS). Hace exactamente la secuencia que usa ITHOS:
  1. `GET /api/projects`
  2. `POST /api/projects {name:"ZZ-CONTRATO-<fecha>",type:"private"}`
  3. `POST /api/projects/:id/boards {name:"Contrato",position:65536}`
  4. `GET /api/boards/:id`
  5. `POST /api/boards/:id/lists` ×2 (`type:"active"`, una con `color:"berry-red"`)
  6. `PATCH /api/lists/:id {name}`
  7. `POST /api/boards/:id/board-memberships {userId:<ithos>,role:"editor"}`
  8. `POST /api/projects/:id/project-managers {userId:<ithos>}`
  9. `POST /api/lists/:id/cards {type:"project",name,description,position}`
  10. `PATCH /api/cards/:id {listId,position}`
  11. Segundo board + `PATCH /api/cards/:id {boardId,listId,position}`
  12. `POST /api/cards/:id/card-memberships {userId}`
  13. Repetir la 12 (error de duplicado)
  14. `GET /api/boards/<id inexistente>`
  15. Llamada sin key (401) y con key mala (401)
  16. `DELETE /api/boards/:id` ×2 y `DELETE /api/projects/:id`
- [ ] **Step 2 (pedir confirmación a Brian antes: escribe en Planka de producción, en un proyecto descartable que se borra al final):** correr `python bin/grabar_contrato.py --url https://tareas.intellihelp.tech` desde la PC con VPN. Tiene que generar 20 archivos o más y no debe quedar ningún proyecto `ZZ-CONTRATO-*` en Planka (lo verifica un `GET /api/projects` al final).
- [ ] **Step 3:** En `test/contrato/README.md` documentar cómo se vuelve a grabar. Commit `test: grabador del contrato de la API de Planka`.

### Task 2: Esquema MariaDB y generador de IDs

**Files:**
- Create: `app/db/schema.sql`, `app/web/app/db.php`, `app/web/app/ids.php`, `test/ids_test.php`, `test/schema_test.php`

**Interfaces:**
- Produces: `db(): PDO`, `q(string $sql, array $p = []): PDOStatement`, `q1(string $sql, array $p = []): ?array`, `qv(string $sql, array $p = []): mixed`, `nuevo_id(): string` (texto, para no perder precisión).
- `schema.sql`: las 34 tablas de `Documentacion-DC/03-Base-de-datos/planka-esquema.sql` con **los mismos nombres de tabla y columna**, con estas conversiones: `bigint` → `BIGINT UNSIGNED`, `text` → `TEXT` (o `VARCHAR(255)` donde hay índice único), `jsonb` → `JSON`, `timestamp` → `DATETIME(3)`, `boolean` → `TINYINT(1)`, `double precision` → `DOUBLE`, `text[]` → `JSON`. Se copian las mismas claves únicas e índices. Se agregan `id_secuencia(v BIGINT UNSIGNED NOT NULL)` con una fila, `api_falla(ip VARCHAR(45), ts DATETIME(3), INDEX(ip,ts))` y `api_uso(user_id, ip, ruta, ts)`.

- [ ] **Step 1: Tests que fallan.** `test_id_estructura`: `(nuevo_id() >> 23) + 1567191600000` queda a ±2000 ms de `microtime`, y `(id >> 10) & 0x1FFF === 1`. `test_id_creciente`: 2000 llamadas seguidas devuelven valores estrictamente crecientes. `test_id_mayor_que_migrados`: el resultado es mayor que `1830712394741974703` (un ID real de Planka). `test_schema_34_tablas`: `information_schema.tables` de la base de test tiene las 34 tablas de Planka más las 3 propias.
- [ ] **Step 2:** `php test/run_tests.php`. Tiene que fallar (`nuevo_id` no existe).
- [ ] **Step 3:** Implementar `db.php` (PDO con `ERRMODE_EXCEPTION`, `utf8mb4`, `time_zone='+00:00'`) e `ids.php`. La secuencia sale de `UPDATE id_secuencia SET v = LAST_INSERT_ID(v + 1)` + `SELECT LAST_INSERT_ID()`. Si el milisegundo es igual al anterior y la secuencia dio la vuelta, se espera 1 ms. Los cálculos se hacen con enteros de 64 bits de PHP.
- [ ] **Step 4:** Correr los tests: tienen que pasar. Commit `feat: esquema espejo de Planka y generador de IDs`.

### Task 3: Migrador `planka.sql` → MariaDB

**Files:**
- Create: `bin/migrar_planka.php`, `app/web/app/migracion/copy_parser.php`, `test/migracion_test.php`, `test/casos/mini_planka.sql`

**Interfaces:**
- Produces: `leer_copys(string $ruta): Generator` (devuelve `['tabla'=>string,'columnas'=>string[],'fila'=>array]`), `convertir_valor(string $tipoPg, ?string $crudo): mixed`, CLI `php bin/migrar_planka.php --sql <ruta> --datos <dir data de Planka> --destino-datos <dir> [--verificar <tablas-y-filas.txt>]`.

- [ ] **Step 1: Tests que fallan.**
  - `test_copy_escapes`: una fila con `a\tb\nc\\d` y `\N` → `"a\tb\nc\\d"` y `null`.
  - `test_tipos`: `t`/`f` → `1`/`0`; `2026-07-13 17:11:20.183` → `2026-07-13 17:11:20.183`; un `jsonb` con emoji queda igual; un array `{a,b}` → `["a","b"]`.
  - `test_mini_migracion`: migrar `mini_planka.sql` (2 usuarios, 1 proyecto, 1 board, 2 listas, 3 cards, con IDs reales de 19 dígitos) → los conteos coinciden, `SELECT id FROM card` devuelve los mismos IDs como texto y `next_id_seq` no se migra.
  - `test_planka_real` (solo si existe la variable `PLANKA_SQL`): conteos iguales a `tablas-y-filas.txt` (165 `card`, 150 `list`, 25 `board`, 7 `user_account`, 8 `identity_provider_user`, 517 `action`, 400 `notification`).
- [ ] **Step 2:** Correr los tests: tienen que fallar.
- [ ] **Step 3:** Implementar. Los tipos de cada columna se leen de los `CREATE TABLE` del mismo archivo. Se omiten `migration`, `migration_lock` y `session`. Se inserta en el orden del archivo con `SET FOREIGN_KEY_CHECKS=0`, en una transacción por tabla. La copia de `data/` conserva las rutas relativas (`public/user-avatars/…`, `public/background-images/…`, `private/attachments/…`).
- [ ] **Step 4:** Correr con `PLANKA_SQL=…/Documentacion-DC/03-Base-de-datos/planka.sql`: todo tiene que pasar. Commit `feat: migrador de Planka a MariaDB conservando IDs`.

### Task 4: Front controller, router, respuestas y presentador

**Files:**
- Create: `app/web/index.php`, `app/web/.htaccess`, `app/web/app/bootstrap.php`, `app/web/app/router.php`, `app/web/app/respuesta.php`, `app/web/app/presentar.php`, `test/router_test.php`, `test/presentar_test.php`

**Interfaces:**
- Produces: `ruta(string $metodo, string $patron, callable $h): void`; `despachar(string $metodo, string $path): void` (patrones de Planka, incluidos `:id` y `userId::userId`); `json(int $status, array $cuerpo): never`; `error_api(int $status, string $code, string $msg): never`; `presentar(string $tabla, array $fila, ?array $usuarioActual = null): array`: pasa de snake_case a camelCase, IDs y FKs `*_id` como texto, booleanos reales, fechas ISO `Z`, JSON decodificado. Para `user_account` saca `password`, `api_key_hash`, `terms_signature`, `password_changed_at`, `api_key_created_at`, `terms_accepted_at` y arma `avatar` con `url`/`thumbnailUrls.cover180`.
- `.htaccess`: todo lo que no es un archivo existente va a `index.php`. Se bloquea `/app/` y los `.php` internos.

- [ ] **Step 1: Tests que fallan.** `test_router_param`: `DELETE /api/cards/5/card-memberships/userId:7` → `['cardId'=>'5','userId'=>'7']`. `test_router_404`: una ruta desconocida da `E_NOT_FOUND`. `test_presentar_card`: una fila de `card` sale con `boardId` texto, `isClosed` false, `dueDate` null y `listChangedAt` en formato `...Z`. `test_presentar_user_oculta`: no aparecen `password` ni `apiKeyHash`. Las claves de la salida son iguales a las de `cards/create` del contrato grabado (comparar solo los nombres de las claves).
- [ ] **Step 2:** Tiene que fallar. **Step 3:** Implementar. **Step 4:** Tiene que pasar. Commit `feat: router, respuestas y presentador compatibles con Planka`.

### Task 5: Autenticación de la API y límite de intentos

**Files:**
- Create: `app/web/app/auth_api.php`, `test/auth_api_test.php`

**Interfaces:**
- Produces: `usuario_api(): array` (la fila de `user_account` del que llama o `error_api(401,'E_UNAUTHORIZED',…)`). Orden: `X-API-Key` → `Authorization: Bearer` (token de la tabla `session` con `deleted_at IS NULL`) → cookie de sesión web (Task 8). `registrar_falla(string $ip)`, `bloqueada(string $ip): bool` (≥ 20 fallas en 10 min → `429 E_TOO_MANY_REQUESTS`).

- [ ] **Step 1: Tests que fallan.** `test_key_valida`: un usuario con `api_key_hash = sha256('ithos_prueba')` se autentica con esa clave. `test_key_desactivado`: `is_deactivated=1` → 401. `test_limite_intentos`: 20 claves malas desde `1.2.3.4` → la 21.ª da 429, y la clave buena desde `5.6.7.8` da 200. `test_registra_uso`: cada llamada válida agrega una fila en `api_uso`.
- [ ] **Step 2–4:** fallar → implementar → pasar. La IP sale de `REMOTE_ADDR` (Hostinger no tiene proxy delante que haya que creer). Commit `feat: autenticación por API key con límite de intentos`.

### Task 6: Permisos y rutas de lectura (`GET /api/projects`, `GET /api/boards/:id`)

**Files:**
- Create: `app/web/app/permisos.php`, `app/web/app/api/proyectos.php`, `app/web/app/api/tableros.php`, `test/permisos_test.php`, `test/api_lectura_test.php`, `test/lib/contrato.php`

**Interfaces:**
- Produces: `es_admin(array $u): bool`, `es_manager(string $userId, string $projectId): bool`, `membresia_board(string $userId, string $boardId): ?array`, `puede_ver_board(array $u, string $boardId): bool`, `puede_editar_board(array $u, string $boardId): bool`. `comparar_contrato(string $archivoGrabado, array $respuestaNueva): array` (lista de diferencias de forma: claves faltantes o sobrantes y tipos; ignora valores marcados).
- Reglas (iguales a Planka): un admin ve todos los proyectos compartidos (sin `owner_project_manager_id`). Un manager ve su proyecto completo. Un miembro ve solo sus boards. `GET /api/boards/:id` incluye `boardMemberships, labels, lists, cards, users, cardMemberships, cardLabels, taskLists, tasks, attachments, customFieldGroups, customFields, customFieldValues, projects`, y solo trae cards de listas "finitas" (`type` `active` o `closed`).

- [ ] **Step 1: Tests que fallan.** `test_projects_contrato` y `test_board_contrato`: `comparar_contrato` contra los archivos 01 y 04 → sin diferencias. `test_board_ajeno_404`: un usuario sin membresía → 404 `E_NOT_FOUND`. `test_admin_ve_compartidos`.
- [ ] **Step 2–4:** fallar → implementar → pasar. Commit `feat: lectura de proyectos y tableros compatible con Planka`.

### Task 7: Rutas de escritura que usa ITHOS (+ registro de actividad)

**Files:**
- Create: `app/web/app/api/listas.php`, `app/web/app/api/tarjetas.php`, `app/web/app/api/membresias.php`, `app/web/app/acciones.php`, `test/api_escritura_test.php`
- Modify: `app/web/app/api/proyectos.php`, `app/web/app/api/tableros.php`

**Interfaces:**
- Consumes: `nuevo_id()`, `presentar()`, `usuario_api()`, permisos (Tasks 2, 4, 5, 6).
- Produces: las rutas `POST /api/projects`, `DELETE /api/projects/:id` (409/422 como Planka si tiene boards; ver contrato), `POST /api/projects/:projectId/boards`, `DELETE /api/boards/:id`, `POST /api/projects/:projectId/project-managers`, `POST /api/boards/:boardId/lists`, `PATCH /api/lists/:id`, `POST /api/boards/:boardId/board-memberships`, `POST /api/lists/:listId/cards`, `PATCH /api/cards/:id`, `POST /api/cards/:cardId/card-memberships`. `registrar_accion(string $cardId, ?string $userId, string $tipo, array $data, string $boardId): void` (tipos de Planka: `createCard`, `moveCard`, `addMemberToCard`).
- Al crear un proyecto, el que lo crea queda como `project_manager` y como `owner_project_manager_id`, igual que Planka; lo confirma el contrato 02. Al crear un board con `POST`, Planka agrega al creador como miembro: verificarlo contra el contrato 03.

- [ ] **Step 1: Tests que fallan.**
  - Un test de contrato por cada archivo 02–16: misma forma y mismo status.
  - `test_mover_a_otro_board`: después del PATCH, la card tiene el mismo `id`, `board_id` nuevo y `prev_list_id` = lista vieja, `list_changed_at` se actualizó, sus `card_membership` siguen ahí y hay una `action` `moveCard`.
  - `test_membresia_duplicada`: devuelve el mismo status y código que el contrato 13.
  - `test_asignar_no_miembro`: 404 `User not found`, como dice ITHOS en `agregar_miembro_board`.
  - `test_borrar_board_borra_hijos`: no quedan `list`, `card`, `card_membership` ni `action` del board.
- [ ] **Step 2–4:** fallar → implementar → pasar. Commit `feat: rutas de escritura que usa ITHOS`.

### Task 8: Login web con ITHub (OIDC)

**Files:**
- Create: `app/web/app/oidc.php`, `app/web/app/sesion.php`, `app/web/app/pages/inicio.php`, `test/oidc_test.php`

**Interfaces:**
- Produces: `GET /` (sin sesión, redirige a ITHub con `state`, `nonce` y PKCE S256), `GET /oidc-callback` (cambia el code por tokens en `{issuer}/token`, lee `userinfo`, resuelve el usuario y crea la sesión), `POST /logout`. `resolver_usuario_oidc(string $issuer, string $sub, array $claims): array`: primero `identity_provider_user(issuer, sub)`; si no hay, busca `user_account.email` = `claims.email` sin importar mayúsculas y crea el vínculo; si tampoco hay, crea el usuario (`is_sso_user=1`). El rol sale de `claims.roles`: `admin` → `admin`, `responsable` → `projectOwner`, `usuario` → `boardUser`; sin ninguno, 403. `iniciar_sesion(array $u): void`: fila en `session` con `access_token` aleatorio de 32 bytes guardado como hash SHA-256, cookie `tareas_sesion` `HttpOnly; Secure; SameSite=Lax`.
- La página `inicio.php` muestra por ahora "Hola, {name}. El tablero llega en el Plan 2" con la marca IntelliHelp. Es provisoria.

- [ ] **Step 1: Tests que fallan.** `test_login_por_sub`. `test_login_cae_por_email`: existe un vínculo `accounts.google.com`/`sub-google`; entra `ithub`/`sub-ithub` con el mismo email en mayúsculas → mismo `user_account.id` y queda un segundo vínculo. `test_login_sin_rol_403`. `test_rol_responsable`. `test_state_invalido`: un `state` distinto da 400 y no crea sesión.
- [ ] **Step 2–4:** fallar → implementar → pasar. El intercambio HTTP con ITHub va detrás de `oidc_http(string $url, array $form): array`, que el test reemplaza por un falso. Commit `feat: ingreso con ITHub y emparejamiento por email`.

### Task 9: Instalación de pruebas en Hostinger y prueba con el cliente real de ITHOS

**Files:**
- Create: `bin/deploy.py` (basado en `crm-intellihelp/bin/deploy.py`: destinos `--pruebas`/`--produccion`, subida atómica con `mv`, `--volver`, `check`, `test`, `schema`), `bin/prueba_ithos.py`, `app/server-config/tareas-pruebas.php` (ignorado por git)

**Interfaces:**
- Consumes: todo lo anterior. `bin/prueba_ithos.py` importa `comun/planka.py` desde `C:\Users\bsierra\Pictures\jarvis-cloud\ITHOS` **sin modificarlo** y lo usa contra la URL que se le pase.

- [ ] **Step 1 (pedir confirmación a Brian antes: crea recursos en la cuenta de Hostinger):** con el MCP de Hostinger, crear el subdominio `tareas-nuevo.intellihelp.tech` en el plan `u566451014`, la base MariaDB `u566451014_tareas_pr` con su usuario y SSL. Esperar a que `hosting_websites_list-setups` diga `completed`.
- [ ] **Step 2:** Completar `tareas-pruebas.php` (con la base de pruebas, el mismo `client_id`/secreto OIDC de ITHub y `base_url` `https://tareas-nuevo.intellihelp.tech`). Correr `python bin/deploy.py config --pruebas`, `schema --pruebas`, `app --pruebas` y `check --pruebas`. `check` tiene que terminar sin errores de sintaxis.
- [ ] **Step 3:** Subir `planka.sql` y `data/` por SFTP a `~/tareas_migracion/` (fuera del webroot) y correr `migrar_planka.php --verificar` por `deploy.py run`. Los conteos tienen que coincidir. Después borrar `~/tareas_migracion/planka.sql`.
- [ ] **Step 4:** `python bin/deploy.py test --pruebas` tiene que pasar todas las baterías en el servidor.
- [ ] **Step 5:** `python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech` con la **API key de ITHOS** (variable `ITHOS_PLANKA_KEY`). Hace con `comun/planka.py` todo esto: `proyectos()`, `crear_proyecto`, `crear_board`, `crear_lista`, `actualizar_lista`, `crear_tarjeta`, `mover_tarjeta`, `mover_a_board`, `agregar_miembro_board`, `asignar`, `asegurar_acceso`, `borrar_proyecto`. Todas tienen que responder sin `PlankaError`, y `board()` del board real que usa ITHOS (`board_id` de su `clientes.json`) tiene que traer las mismas listas y cantidad de tarjetas que Planka.
- [ ] **Step 6:** Ingreso real: Brian entra a `https://tareas-nuevo.intellihelp.tech` desde ITHub y ve "Hola, Brian". **Antes hay que pedirle a Brian** que agregue en ITHub la URL de vuelta `https://tareas-nuevo.intellihelp.tech/oidc-callback` al cliente `tareas`, o que cree un cliente de pruebas.
- [ ] **Step 7:** Commit `feat: despliegue a pruebas en Hostinger` y push.
