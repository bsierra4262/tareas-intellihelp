# TAREAS INTELLIHELP — Diseño

Fecha: 30/11/2026 · Autor: Brian Sierra (con Claude)
Estado: borrador para aprobar

## 1. Qué es y por qué

Un gestor de tableros propio de IntelliHelp, con **todas las funciones de Trello** y la **estética
de la casa**, que **reemplaza a Planka 2.1.1** sin que ningún usuario ni servicio note el cambio.

Por qué:
- Dejar de hostear Planka en el servidor local DC-ITH-001 (Docker + PostgreSQL) y liberar esos recursos.
- Tenerlo en el hosting web de Hostinger que ya se paga (plan `u566451014`), junto al CRM, RRHH,
  Inventario, Remitos y el portal ITHub. **Costo adicional: cero.**
- Un producto propio: sin la licencia "Fair Use" de Planka y sin pagar Trello por usuario.

Éxito =
1. El día del cambio se mueve el DNS de `tareas.intellihelp.tech` y todo sigue andando: mismos
   tableros, tarjetas, personas, adjuntos, historial y notificaciones.
2. **ITHOS sigue funcionando sin tocar una línea ni su configuración**: misma URL, misma API key,
   mismos IDs de proyecto, tablero, lista, tarjeta y usuario.
3. El equipo entra igual que hoy (botón "Tareas" de ITHub → Google Workspace) y encuentra todo donde lo dejó.
4. Hace todo lo que hace Trello (lista en §6), con la identidad visual de IntelliHelp.

## 2. Objetivos, no objetivos, anti-objetivos

**Objetivos**
- Paridad funcional con Trello (ver §6), por fases.
- API REST 100 % compatible con la de Planka 2.1.1 (mismas rutas, mismos campos, mismo sobre `item` / `included`).
- Migración completa desde `planka.dump` / `planka.sql` + `data/` conservando IDs y hashes.
- Todo gratis: solo PHP, MariaDB, cron y correo del hosting actual; librerías JS/PHP con licencia libre (MIT/BSD) servidas desde el propio sitio.

**No objetivos**
- Marketplace de Power-Ups de terceros ni integraciones con productos de Atlassian.
- Apps nativas de celular (sí: web adaptada a celular e instalable como PWA).
- Websockets: el hosting web no los permite (ver §5.4).

**Anti-objetivos (aunque funcione, sería un fracaso si…)**
- ITHOS deja de poder crear, mover o asignar tarjetas, o recibe IDs distintos.
- Algún usuario tiene que volver a loguearse de otra forma, pierde un tablero o un adjunto.
- Un secreto (OIDC, base, SECRET_KEY, SMTP) termina en el repo público.
- Se copia la marca, el logo, los textos o el aspecto visual literal de Trello. Se copian las
  **funciones y la forma de trabajar**; el aspecto es el de IntelliHelp.
- Se reutiliza código de Planka (su licencia). Planka se usa solo como **referencia de contrato**
  (rutas, campos, comportamiento) para ser compatible.

## 3. Situación actual (relevada)

| Tema | Hoy |
|---|---|
| Servidor | DC-ITH-001, Docker: `ghcr.io/plankanban/planka:2.1.1` + `postgres:15-alpine` |
| URL | `https://tareas.intellihelp.tech`. **DNS público** (nameservers de Hostinger) → `152.171.145.3` (IP pública de la oficina). **DNS de la VPN** lo pisa con `100.64.0.3` para quien está conectado. |
| ITHOS | Corre en el **VPS de Hostinger** (`jarvis-cloud`), con salida a internet. Su `docker-compose.yml` no tiene `extra_hosts` ni DNS propio, y `clientes.json` usa `https://tareas.intellihelp.tech` más los IDs de usuario de Planka. |
| Login | OIDC obligatorio contra ITHub (`https://ithub.intellihelp.tech`, ya en Hostinger). `client_id=tareas`, scopes `openid email profile`, claims desde `userinfo`, rol en `roles`: `admin` → admin, `responsable` → project owner, `usuario` → board user. Vuelta: `/oidc-callback` |
| Datos | 5 proyectos, 25 tableros, 150 listas, 165 tarjetas, 186 asignaciones, 194 suscripciones, 517 acciones, 400 notificaciones, 7 usuarios, 8 vínculos OIDC, 7 archivos (2,4 MB). Etiquetas, checklists, comentarios y campos personalizados en 0 hoy, pero **se usan** y tienen que estar. |
| Consumidores de la API | **ITHOS** (`ithos/ITHOS/comun/planka.py`, `central/planka_integrador.py`, `central/planka_rollover.py`): header `X-API-Key`, consulta periódica, sin webhooks. Endpoints: `GET /api/projects`, `POST /api/projects`, `DELETE /api/projects/:id`, `POST /api/projects/:id/boards`, `POST /api/projects/:id/project-managers`, `GET/DELETE /api/boards/:id`, `POST /api/boards/:id/lists`, `POST /api/boards/:id/board-memberships`, `PATCH /api/lists/:id`, `POST /api/lists/:id/cards`, `PATCH /api/cards/:id` (incluye mover de board con `boardId`+`listId`), `POST /api/cards/:id/card-memberships`. Guarda IDs de Planka en su configuración. |
| Otros | ITHub lista la app "tareas" con esa URL. |
| API key | Planka guarda `api_key_prefix` + `api_key_hash` = SHA-256 hex de la clave. Reproducible en PHP con `hash('sha256', $clave)`. |

## 4. Enfoques considerados

| | Enfoque | A favor | En contra | Decisión |
|---|---|---|---|---|
| **A** | **App propia PHP 8.2 + MariaDB** (stack del CRM/RRHH/Inventario), API compatible con Planka, migración con IDs | Corre en el hosting web actual sin costo; código 100 % propio; mismo stack, deploy y tests que el resto de la casa | Hay que escribir todo; sin websockets (se usa consulta cada pocos segundos) | **Elegido** |
| B | Planka tal cual en Node.js de Hostinger + PostgreSQL externo | Cero desarrollo | No hay PostgreSQL en el plan (servicio pago aparte), websockets dudosos, sigue la licencia de Planka, no se personaliza a fondo | Descartado |
| C | Interfaz React de Planka sobre backend propio | Menos UI para escribir | Atado a la licencia de Planka y a sus websockets | Descartado |

## 5. Cómo se construye (decisiones tomadas)

### 5.1 Stack y estructura
- **PHP 8.2 + MariaDB** en el hosting web de Hostinger, sin framework, igual que `crm-intellihelp`:
  `app/web/` (público), `app/web/app/` (lógica: `bootstrap.php`, `auth.php`, `ithub.php`…),
  `app/server-config/config.example.php`, `app/db/` (esquema y migraciones), `bin/deploy.py`, `test/`.
- **Front sin paso de compilación**: HTML server-side + JS moderno en módulos (ES modules) + CSS
  propio. Librerías locales y libres: **SortableJS** (arrastrar y soltar), un editor Markdown
  liviano y **Chart.js** para el panel (fase 2). Nada desde CDN en producción.
- Repos: `bsierra4262/tareas-intellihelp` (público, sin secretos) y `bsierra4262/tareas-intellihelp-claves`
  (privado), igual que el resto. En el servidor, `config.php` fuera de `public_html`.

### 5.2 Datos y migración
- Esquema MariaDB **espejo del de Planka** (34 tablas, mismos nombres de columnas), más las tablas
  nuevas de las funciones de Trello que Planka no tiene (§6, fase 2).
- **IDs**: `BIGINT UNSIGNED`, se conservan los de Planka y en la API se devuelven **como texto**,
  igual que Planka. Los IDs nuevos se generan con el mismo esquema de Planka (milisegundos desde
  una época fija + contador), así siempre son mayores que los migrados.
- Script `bin/migrar_planka.php`: lee `planka.sql` (o se conecta a un PostgreSQL temporal
  restaurado del `.dump`), convierte tipos (`jsonb` → `JSON`, `timestamp` → `DATETIME(3)` en UTC,
  arrays → JSON), inserta en MariaDB y copia `data/` (avatares, adjuntos, fondos) respetando las rutas.
  Al final compara la cantidad de filas por tabla contra `tablas-y-filas.txt` y falla si hay diferencias.
- Los archivos se guardan **fuera de `public_html`** y se sirven por PHP verificando permisos
  (igual que Planka: los adjuntos son privados y los avatares y fondos son públicos).

### 5.3 Login y permisos
- **OIDC contra ITHub** con los mismos datos actuales: `client_id=tareas`, **el mismo secreto**
  (decisión de Brian: no se regeneran), misma URL de vuelta `https://tareas.intellihelp.tech/oidc-callback`,
  mismo mapeo de roles. Así no se toca ITHub. Se reutiliza la forma de `app/web/app/ithub.php` del CRM.
- Emparejamiento de usuarios: primero por `identity_provider_user` (issuer + `sub`); si no hay
  coincidencia, **por email** (y se crea el vínculo nuevo), igual que hace Planka. Es obligatorio:
  en los datos, 7 de los 8 vínculos son del login anterior con Google (`accounts.google.com`, antes
  del cambio a ITHub del 25/11) y solo 1 es de ITHub. Sin la caída al email, 7 personas entrarían como
  usuarios nuevos y vacíos.
- Sesiones abiertas: **no se conservan** (decisión de Claude). Al primer ingreso cada uno pasa por
  ITHub, que ya tiene la sesión de Google abierta, así que es un clic o ninguno. ITHOS no usa sesión, usa API key.
- Roles y permisos igual que Planka: admin, project owner, board user; dentro del tablero,
  editor / comentarista / lector. Gerentes de proyecto.
- API: `X-API-Key` (hash SHA-256, la clave de ITHOS sigue valiendo) y `Authorization: Bearer <token>`.
- Sesiones web con cookie `HttpOnly` + `Secure` + `SameSite=Lax`, token CSRF en todo POST del front.
- `SECRET_KEY`, contraseña de la base y secreto OIDC: **se reutilizan los actuales**. Viven solo en
  el `config.php` del servidor y en el repo privado `-claves`. Nunca en el repo público.

### 5.4 Tiempo real
- No hay websockets. Endpoint propio `GET /api/boards/:id/changes?since=<cursor>` que devuelve lo
  que cambió (tomado de la tabla `action` y de un registro de cambios). El navegador consulta cada
  **4 segundos** con la pestaña visible y cada 30 con la pestaña oculta. Con 7 usuarios el hosting
  sobra. Las notificaciones usan el mismo mecanismo.

### 5.5 API compatible con Planka
- Las **109 rutas** de `config/routes.js` de Planka 2.1.1, con los mismos nombres, parámetros,
  códigos de error y formato `{ item, included }` / `{ items, included }`.
- Prioridad 1: las rutas que usa ITHOS (§3). Llevan **tests de contrato** grabados: se ejecutan
  contra Planka real (copia restaurada) y contra la app nueva, y las respuestas tienen que coincidir
  campo a campo (salvo fechas y tiempos).
- Webhooks salientes con el mismo formato de Planka (tabla `webhook`).
- `swagger.json` propio publicado en `/api/docs`.

### 5.6 Correo y tareas programadas
- Correo por **Google Workspace con la cuenta de ITHOS** (`ithos@intellihelp.tech`), igual que ITHOS:
  SMTP `smtp.gmail.com:587` con STARTTLS y la **misma contraseña de aplicación** (vive solo en `config.php` del servidor
  y en el repo `-claves`). No se crea ningún buzón nuevo. Modo prueba `solo_a` como en ITHOS: todo va a una sola dirección.
- **Cron del hosting** (cada minuto): cola de correos, recordatorios de vencimiento, automatizaciones
  programadas (fase 2), webhooks pendientes y limpieza.

### 5.7 Identidad visual
- Sale de `WEB-ITH` (intellihelp.tech) y del CRM/RRHH: violeta `#663399`, lima `#98CC32`,
  carbón `#2A2A2A` / `#333333`, lavanda `#F0EBF5`, gris `#E6E2EA`; fuentes **Saira** (títulos) y
  **Source Sans 3** (texto), servidas localmente. Colores planos, sin degradados, igual que el resto de la casa.
- Modo claro y oscuro. Logo y favicon de IntelliHelp (los de `02-Configuracion/branding`).
- La distribución es la de un kanban clásico (barra superior, tableros con columnas horizontales,
  tarjeta que abre en un panel), con diseño propio, no una copia de pantallas de Trello.
- Interfaz en español (rioplatense) y en inglés.

## 6. Funciones (paridad con Trello) y fases

**Fase 1 — Reemplazo de Planka (es lo que se necesita el día del cambio)**
- Espacios de trabajo (= proyectos de Planka) → tableros → listas → tarjetas.
- Arrastrar y soltar tarjetas, listas y tableros; favoritos (estrella); archivar y restaurar
  listas y tarjetas; papelera.
- Fondos de tablero: colores, degradados de la paleta e imágenes subidas.
- Miembros de espacio y de tablero con roles; invitar usuarios.
- Tarjeta: título, descripción Markdown, etiquetas de color, miembros, fecha de inicio y de
  vencimiento con casilla de "hecho", **checklists** (con ítems asignables y con vencimiento),
  **adjuntos** (archivos y enlaces, imagen de portada), **comentarios** con @menciones y edición,
  registro de actividad, **campos personalizados**, seguir la tarjeta, cronómetro, copiar,
  mover a otro tablero o espacio, enlace directo.
- Notificaciones dentro de la app y por correo; recordatorios de vencimiento.
- Búsqueda global y filtros del tablero (persona, etiqueta, vencimiento, texto); atajos de teclado.
- API completa de Planka, API keys por usuario, webhooks.
- Web adaptada a celular.

**Fase 2 — Lo que Trello tiene y Planka no**
- Vistas: **calendario**, **tabla**, **panel** (gráficos), **cronograma**.
- **Plantillas** de tablero y de tarjeta.
- **Automatización** al estilo Butler: reglas ("cuando una tarjeta entra en Hecho, marcar como
  terminada y avisar a…"), botones de tarjeta y de tablero, comandos programados (diario,
  semanal, mensual) y comandos por vencimiento.
- Correo a tablero (crear tarjetas mandando un mail a una dirección del tablero, leída por IMAP con cron, como el CRM).
- Votos en tarjetas, tarjetas espejo, convertir ítem de checklist en tarjeta, envejecimiento de tarjetas.
- Exportar (JSON/CSV) e importar desde JSON de Trello.
- PWA instalable con notificaciones push del navegador.

## 7. Migración y puesta en marcha (sin que nadie lo note)

1. **Desarrollo y pruebas** en local + una instalación de pruebas en Hostinger, en un subdominio
   de prueba (por ejemplo `tareas-nuevo.intellihelp.tech`), con datos ficticios.
2. **Ensayo general**: se migra la copia del 30/11 a la instalación de pruebas. Se corren los tests
   de contrato y una copia de ITHOS apuntada ahí. Revisión visual con el equipo.
3. **Día del cambio** (fuera de horario, aproximadamente 30 minutos):
   a. Avisar en el grupo de sistema; dejar Planka en solo lectura (o detener el contenedor de Planka, dejando la base).
   b. `pg_dump` fresco + copia de `data/` → `migrar_planka.php` en Hostinger → verificación de filas.
   c. Crear el sitio `tareas.intellihelp.tech` en Hostinger (SSL incluido) y cambiar **los dos** DNS:
      el registro A público (zona de Hostinger, hoy `152.171.145.3`) y **quitar** la entrada de la VPN
      que lo pisa con `100.64.0.3`. Antes del día del cambio se verifica en el VPS de ITHOS con
      `getent hosts tareas.intellihelp.tech`, desde el host y desde el contenedor, qué IP resuelve.
      Así se confirma que toma el DNS público y no el de la VPN.
   d. Prueba de humo: login por ITHub, abrir tableros, una tarjeta de prueba por API con la key de ITHOS.
4. **Vuelta atrás**: si algo falla **la noche del cambio**, los dos DNS vuelven a sus valores anteriores y se vuelve a
   levantar Planka, que quedó intacto. Pasada esa noche, los problemas se corrigen en la app nueva
   (no hay migración inversa a Planka). Decisión de Claude: la noche del cambio sirve como ensayo
   final con datos reales, y una migración inversa costaría casi lo mismo que la directa.
5. **Después de 2 semanas estables**: backup final, `docker compose down` de Planka y borrar el volumen del servidor local.

## 8. Calidad
- Tests como en el CRM (`test/run_tests.php`): API, contrato contra Planka, permisos, migración
  (conteos y muestras), UI por render, prueba de humo en producción.
- Backups diarios de la base y los archivos (el del hosting más un volcado propio por cron).
- Revisión de seguridad antes del cambio: permisos por tablero en cada ruta, subida de archivos
  (tipos y tamaño), XSS en Markdown, CSRF, límite de intentos en la API.

## 9. Supuestos y decisiones tomadas por Claude (corregibles)
- Nombre del proyecto y del repo: **tareas-intellihelp**.
- Sin framework PHP y sin compilación del front, para seguir el estilo de la casa y deployar con `bin/deploy.py`.
- Consulta cada 4 segundos en lugar de websockets.
- Orden de fases: primero el reemplazo de Planka (fase 1), después lo exclusivo de Trello (fase 2).
  La fase 1 está completa antes del cambio (todo lo que hoy ofrece Planka), porque el equipo usa
  etiquetas, checklists, comentarios, vencimientos y notificaciones. Sin fecha límite.
- Emparejamiento por email como respaldo del `sub` (ver §5.3).
- Sesiones abiertas no se conservan; vuelta atrás solo la noche del cambio (ver §7).

## 10. Decidido por Brian
- Se reutilizan los secretos actuales (OIDC, base, SECRET_KEY). Nunca van al repo público.
- El equipo usa etiquetas, checklists, comentarios, vencimientos y notificaciones: entran en la fase 1.
- Paridad total con Trello en funciones; el aspecto es el de IntelliHelp; todo gratis.
- **Acceso público en internet, sin VPN**, protegido por el login de ITHub, como el CRM y RRHH. La
  API lleva límite de intentos por IP y por clave, y se registra cada uso de API key.
- Correo: sale por Google con la cuenta de ITHOS (`ithos@intellihelp.tech`), sin buzón nuevo.
- ITHOS corre en el VPS de Hostinger con salida a internet: se cambia el DNS y ITHOS no se toca.
- Organización local: `Documentacion-DC/` (lo exportado del servidor) y `tareas-intellihelp/` (el desarrollo).
