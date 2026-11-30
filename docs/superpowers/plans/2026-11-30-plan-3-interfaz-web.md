# Plan 3 — Interfaz web y funciones de Trello — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que el equipo use Tareas IntelliHelp desde el navegador (y el celular) con todo lo que hace
Trello —fase 1 completa y lo exclusivo de Trello de la fase 2—, con la identidad de IntelliHelp,
sobre la API compatible con Planka que completa el Plan 2.

**Architecture:** Una SPA en JavaScript sin compilación (ES modules servidos tal cual) que PHP entrega
con la sesión de cookie: `GET /`, `/projects/:id`, `/boards/:id` y `/cards/:id` (las mismas URL que
Planka, así siguen andando los enlaces viejos) devuelven un HTML chico con el arranque en JSON y el
token CSRF; el resto lo hace el navegador contra `/api/*` (rutas de Planka) y `/api/x/*` (lo nuevo).
Un store propio normaliza las entidades con las mismas claves que el `included` de Planka; la vista
se arma con un helper de DOM propio (`textContent` siempre, `innerHTML` nunca salvo Markdown
saneado). El tiempo real es una consulta a `/changes` cada 4 s (pestaña visible) o 30 s (oculta).
Las funciones de fase 2 que necesitan servidor (automatización, correo a tablero, espejos, votos,
plantillas, exportar, push) viven en `app/web/app/x/`, con tablas `x_*` y rutas `/api/x/*`,
separadas de la API de Planka; las programadas corren desde `bin/cron.php` del Plan 2.

**Tech Stack:** PHP 8.2 + MariaDB 10.11 (lo existente), JavaScript ES2022 en módulos nativos, CSS
propio con variables, SortableJS (MIT), marked (MIT), DOMPurify (Apache-2.0/MPL-2.0), Chart.js (MIT),
íconos Lucide (ISC), fuentes Saira y Source Sans 3 (OFL-1.1) en woff2 — todo copiado en
`app/web/assets/vendor/`. Tests: `bin/test.sh` (PHP), `node --test` (Node ≥ 22.12, local v26) y
humo con la skill **agent-browser** contra `https://tareas-nuevo.intellihelp.tech`.

**Spec:** `tareas-intellihelp/docs/superpowers/specs/2026-11-30-tareas-intellihelp-design.md`
(§5.3 sesión y CSRF, §5.4 tiempo real, §5.7 identidad, §6 funciones de fase 1 y fase 2).

**Hoja de ruta:** Plan 1 (hecho): base, migración, login, API de ITHOS. Plan 2 (en paralelo):
las 109 rutas de Planka, `/changes`, `/api/search`, notificaciones, correo, webhooks, `bin/cron.php`.
**Este plan**: toda la interfaz + las piezas de servidor de la fase 2. Después: día del cambio.

## Decisiones tomadas en este plan (corregibles)

1. **SPA sin compilación**, ES modules nativos. Nada de React ni bundler: un helper `h()` + `reconciliar()` propio alcanza para 7 usuarios y deja el deploy igual que hoy.
2. **URL iguales a Planka** (`/projects/:id`, `/boards/:id`, `/cards/:id`): los mails y mensajes viejos con enlaces a Planka siguen abriendo lo mismo. Las vistas van como `?vista=calendario|tabla|panel|cronograma`; los filtros también en la query (`?miembros=…&etiquetas=…`).
3. **Versionado de assets por carpeta**: `/assets/v/<version>/js/main.js` se reescribe en `.htaccess` a `/assets/js/main.js`. Así los `import` relativos heredan la versión sin import map (que necesitaría `unsafe-inline` en la CSP) y todo se cachea un año.
4. **CSP estricta** sin `unsafe-inline`: nunca `style="…"` en HTML armado; los colores dinámicos (fondos, etiquetas) se ponen con `el.style.setProperty('--x', …)` o con clases.
5. **SortableJS** para arrastrar (anda con touch; el arrastre propio con pointer events no se justifica). **marked + DOMPurify** para Markdown; el editor es un `<textarea>` propio con barra de formato, vista previa y autocompletado de `@menciones` (sin WYSIWYG). **Chart.js** sólo se carga en la vista Panel.
6. **Lo que Planka no tiene se guarda aparte** en tablas `x_*` con FK `ON DELETE CASCADE` a las tablas de Planka y se sirve por `/api/x/*` en JSON camelCase en inglés (mismo estilo que la API de Planka): fecha de inicio de tarjeta, vencimiento de ítem de checklist, fondo por tablero (en Planka el fondo es del proyecto), estrellas de tablero (Planka sólo tiene proyectos favoritos), listas archivadas (Planka no archiva listas), tipo de campo personalizado (Planka sólo guarda texto), preferencias (tema y correo), votos, espejos, plantillas, reglas, push. La API de Planka (y por lo tanto ITHOS) no cambia ni un campo.
7. **Archivar lista** = fila en `x_lista` (la lista sigue existiendo para la API de Planka; la interfaz la oculta). Archivar/papelera de **tarjetas** = las listas de sistema `archive` y `trash` de Planka, como hace Planka 2.
8. **Ítem de checklist → tarjeta** sin endpoint propio: crear la tarjeta, crear un ítem con `linkedCardId` en la misma posición y borrar el original (rutas de Planka).
9. **Envejecimiento** usa el campo de Planka `board.displayCardAges`; la edad sale de `max(createdAt, updatedAt, listChangedAt)`: 7, 14 y 28 días.
10. **Importar de Trello** usa la ruta de Planka `POST /api/projects/:projectId/boards` con `importType: "trello"` + `importFile` (la completa el Plan 2). Si al llegar a la Task 28 el Plan 2 no la implementó, esa task la implementa dentro de la misma ruta.
11. **Automatización**: los eventos se anotan en `x_evento` desde los handlers de Planka (enganche de una línea) y se procesan apenas termina el request (después de `fastcgi_finish_request()`/`litespeed_finish_request()` si existen) y, como respaldo, en el cron de cada minuto. Las acciones se ejecutan con `api_interna()`, que llama a las mismas rutas de la API como el creador de la regla: así heredan permisos, actividad, notificaciones, webhooks y `/changes` sin duplicar lógica. Cadena máxima: profundidad 3.
12. **Correo a tablero** sin buzón nuevo: dirección `ithos+t<token>@intellihelp.tech` (subdirección de la cuenta de ITHOS), leída por IMAP en el cron con el cliente IMAP por sockets del CRM (`CMR/app/web/app/imap.php`, código de la casa) portado a `x/imap.php`. Sólo se aceptan mails de remitentes que son miembros del tablero.
13. **Notificaciones por correo**: preferencia `instantaneo|nunca` (más las dos de Planka: suscribirse a las tarjetas propias y al comentar). Sin resumen diario (YAGNI).
14. **Push** propio (RFC 8291 + VAPID RFC 8292) con `openssl`, sin librerías; claves VAPID en `config.php` del servidor.
15. **Invitar** = `POST /api/x/invitations`: si el email no existe se crea el usuario SSO sin clave y entra por ITHub; el emparejamiento por email del Plan 1 lo vincula en su primer ingreso.
16. **Una sola API key por usuario** (así es Planka). Regenerarla invalida la anterior: la pantalla lo dice con todas las letras.
17. **Degradados**: la interfaz es plana (sin degradados, §5.7); los 25 degradados con nombre de Planka existen sólo como fondo de tablero elegido por el usuario (§6), con valores propios armados de la paleta.
18. **Humo autenticado** sin puerta trasera: la primera vez Brian entra por ITHub en la ventana de agent-browser y se guarda el estado en `C:\Users\bsierra\.tareas-humo\estado.json` (fuera del repo, es un secreto). Todo el humo trabaja en un proyecto `ZZ-HUMO` que se borra al final.

## Contratos que se asumen del Plan 2

Si al ejecutar una task la forma real difiere, **se adapta el módulo adaptador indicado** (y su
fixture de test), nunca las pantallas.

| Qué | Forma asumida | Adaptador |
|---|---|---|
| `GET /api/boards/:id/changes?since=<cursor>` | `{ "cursor": "<texto>", "changes": [{ "type": "<clave de included>", "id": "<id>", "deleted": bool, "item": {…}\|null }], "reset": bool }`. Sin `since` devuelve sólo el cursor actual. `reset: true` = recargar el tablero entero. | `nucleo/cambios.js` → `normalizarCambios()` |
| Registro de cambios en PHP | Una función del Plan 2 que anota un cambio para `/changes`. | `x/comun.php` → `x_registrar_cambio()` la envuelve |
| `GET /api/search?q=` | `{ "items": [{ "type": "card"\|"board"\|"project"\|"comment", "id", "name"?, "text"?, "cardId"?, "boardId"? }], "included": { "projects", "boards", "lists", "cards" } }` | `nucleo/busqueda.js` → `normalizarBusqueda()` |
| Notificaciones | Las de Planka: `GET /api/notifications` (no leídas, `included.users`), `PATCH /api/notifications/:id {isRead}`, `POST /api/notifications/read-all`. | `pantallas/notificaciones.js` |
| Mailer | Una función del Plan 2 que encola el correo de una notificación. | se engancha la preferencia `nunca` (Task 17) |
| Migraciones | Si el Plan 2 dejó un mecanismo de migraciones, se usa ése y la Task 1 sólo agrega archivos. | — |

Datos de cada pantalla (de la API de Planka 2.1.1): el tablero viene de `GET /api/boards/:id`
(`included`: `boardMemberships, labels, lists, cards, cardMemberships, cardLabels, taskLists, tasks,
customFieldGroups, customFields, customFieldValues, users, projects, attachments`; sólo trae
tarjetas de listas `active`/`closed`); las de `archive`/`trash` salen de `GET /api/lists/:listId/cards`
(`before`, `search`, `userIds`, `labelIds`). Inicio: `GET /api/projects` (`included`: `projectManagers,
baseCustomFieldGroups, boards, boardMemberships, customFields, notificationServices, users,
backgroundImages`). Comentarios: `GET /api/cards/:cardId/comments?beforeId=`. Actividad:
`GET /api/cards/:cardId/actions` y `GET /api/boards/:boardId/actions`. Menciones en comentarios:
`@[Nombre](userId)`. Colores de lista (10), de etiqueta (30) y nombres de degradado (25): los de
`server/api/models/List.js`, `Label.js` y `Project.js`.

## Global Constraints

- **Sin paso de compilación.** Lo que está en `app/web/assets/` es lo que se sirve. Nada de `npm install` en el repo ni en el servidor.
- **Terceros copiados** en `app/web/assets/vendor/<paquete>-<versión>/` con su archivo de licencia, versiones anotadas en `app/web/assets/vendor/VERSIONES.txt`. **Ningún CDN en tiempo de ejecución** (la CSP lo impide igual).
- **CSP** de la página: `default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob: https:; font-src 'self'; connect-src 'self'; worker-src 'self'; manifest-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self' <issuer OIDC>`.
- **Escritura**: toda llamada que no sea GET manda `X-CSRF-Token` (el de `csrf_token()` del Plan 1) y `credentials: 'same-origin'`. Nunca se guarda la cookie ni el token en `localStorage`.
- **XSS**: el texto del usuario se pone con `textContent`. El único `innerHTML` permitido es la salida de `renderizarMarkdown()` (marked → DOMPurify, sin `style`, enlaces con `rel="noopener noreferrer" target="_blank"`, sólo `http:`, `https:`, `mailto:`).
- **Identidad (§5.7)**: violeta `#663399`, lima `#98CC32`, carbón `#2A2A2A` / `#333333`, lavanda `#F0EBF5`, gris `#E6E2EA`; Saira para títulos, Source Sans 3 para texto, servidas localmente; colores planos; modo claro y oscuro. No se copia el logo, los textos ni el aspecto de Trello; no se copia código de Planka.
- **Accesible**: todo se puede hacer con teclado (incluido mover tarjetas y listas sin arrastrar); foco visible (`outline: 2px solid` acento); contraste ≥ 4,5:1 en texto y ≥ 3:1 en íconos y bordes de controles; `prefers-reduced-motion` apaga las animaciones; `<dialog>` nativo para modales.
- **Idioma**: español rioplatense por defecto, inglés como alternativa (`user.language` de Planka: `es-*` → `es`, `en-*` → `en`, nulo → `es`). Todo texto visible sale de `t()`; los diccionarios tienen las mismas claves.
- **Fechas**: la API habla ISO 8601 UTC con milisegundos; la interfaz muestra y pide en la zona del navegador.
- **Secretos**: nunca en el repo (claves VAPID, contraseña de aplicación, estado de agent-browser). Viven en `app/server-config/config.php` del servidor, en el repo `-claves` o fuera del repo.
- **Nombres en español** en código, archivos, tablas `x_*` y columnas nuevas, como el código existente. Las claves JSON de `/api/x/*` en camelCase inglés, como Planka.
- **Celular**: sin scroll horizontal de página en 360 px (el tablero sí se desplaza de costado dentro de su área); objetivos táctiles ≥ 40 px.
- **Migraciones**: un archivo `app/db/migraciones/NNN_*.sql` por task que cambia tablas; un archivo ya commiteado no se edita nunca (puede estar aplicado en pruebas), se agrega otro.
- Comandos: PHP `bin/test.sh`; JS `bin/test-js.sh` (= `TZ=America/Argentina/Buenos_Aires node --test test/js/`). Deploy `python bin/deploy.py app --pruebas` (+ `migrar --pruebas` desde la Task 1).

## Review Focus

1. **Llega una consulta de `/changes` con la posición vieja mientras alguien arrastra una tarjeta**: la tarjeta no salta para atrás; el cambio remoto de una entidad con escritura pendiente se ignora hasta que la escritura termina. Lo prueba la Task 8 (`cambio no pisa una entidad pendiente`).
2. **Vencimiento a las 23:59 en Argentina** (`2026-12-01T23:59` local = `2026-12-02T02:59:00.000Z`): se guarda y se vuelve a mostrar el mismo día y hora, y el filtro "vence hoy" la cuenta en el día local. Lo prueba la Task 2 (`fechas.test.js`).
3. **Nombre de tarjeta, descripción, comentario o nombre de usuario con `<img src=x onerror=…>`, `<script>`, `javascript:` o `</script>`**: no se ejecuta nada ni rompe el HTML del arranque. Lo prueban la Task 1 (`test_arranque_escapa_script`) y el humo de la Task 9 (carga útil XSS).
4. **Usuario lector (`viewer`, sin `canComment`) abre un tablero**: no ve botones de edición, no puede arrastrar ni abrir editores, y los atajos de escritura no hacen nada. Lo prueba la Task 2 (`permisos.test.js`) y el humo de la Task 14.
5. **La sesión vence con un comentario o una descripción a medio escribir**: el texto queda como borrador por tarjeta, la página vuelve a ITHub y después del ingreso vuelve a la misma tarjeta con el borrador. Lo prueban la Task 1 (`test_volver_a_tarjeta`) y la Task 9 (`borradores.test.js`).

---

## Estructura de archivos

```
app/web/
  .htaccess                      (mod) assets versionados, MIME, cache
  sw.js                          service worker (scope /)
  manifest.webmanifest
  assets/
    css/ fuentes.css tokens.css colores.css base.css componentes.css shell.css
         tablero.css tarjeta.css vistas.css celular.css
    img/ logo.png logo-192.png logo-512.png logo-maskable-512.png favicon.ico iconos.svg
    js/  main.js
         nucleo/   api.js store.js selectores.js posiciones.js rutas.js i18n.js fechas.js
                   dom.js tema.js avisos.js atajos.js cambios.js filtros.js markdown.js
                   permisos.js borradores.js busqueda.js recientes.js colores.js
         i18n/     es.js en.js
         componentes/ modal.js popover.js confirmar.js avatar.js selector_usuarios.js
                   selector_etiquetas.js selector_fecha.js editor_markdown.js menu.js
         pantallas/ shell.js inicio.js espacio.js mis_tarjetas.js buscar.js
                   notificaciones.js perfil.js admin.js
           tablero/ tablero.js lista.js tarjeta_mini.js arrastre.js menu_tablero.js
                   filtros_ui.js miembros.js archivo.js fondos.js
           tarjeta/ detalle.js descripcion.js etiquetas.js miembros.js fechas.js checklists.js
                   campos.js adjuntos.js comentarios.js actividad.js acciones.js
           vistas/  calendario.js tabla.js panel.js cronograma.js
           automatizacion/ reglas.js editor_regla.js botones.js
         pwa/ registro.js push.js
    vendor/ sortablejs-*/ marked-*/ dompurify-*/ chart.js-*/ lucide-*/ fuentes/ VERSIONES.txt
  app/
    pages/app.php  inicio.php(mod)  rutas.php(mod)  oidc.php(mod)  auth_api.php(mod)
    x/ comun.php interna.php extras.php tarjetas.php tareas.php listas.php tableros.php
       estrellas.php preferencias.php invitaciones.php mis_tarjetas.php campos.php
       votos.php espejos.php plantillas.php exportar.php
       automatizacion/ modelo.php motor.php acciones.php api.php cron.php
       correo_tablero.php imap.php webpush.php push.php cron_x.php
app/db/migraciones/ 001_x_base.sql 002_x_automatizacion.sql 003_x_correo.sql 004_x_votos_espejos.sql 005_x_push.sql
bin/ vendorizar.py migrar.php test-js.sh generar_vapid.php  deploy.py(mod)
test/ web_app_test.php x_base_test.php x_fase2_test.php x_automatizacion_test.php
      x_correo_tablero_test.php x_webpush_test.php x_exportar_test.php
      js/ *.test.js  js/fixtures/*.json  js/package.json
```

---

### Task 0: Terceros, fuentes, tokens visuales y batería de JS

**Files:**
- Create: `bin/vendorizar.py`, `app/web/assets/vendor/**` (salida del script + licencias), `app/web/assets/vendor/VERSIONES.txt`, `app/web/assets/css/fuentes.css`, `tokens.css`, `colores.css`, `base.css`, `app/web/assets/img/*` (desde `Documentacion-DC/02-Configuracion/branding`: `favicon.ico`, `logo192.png`→`logo-192.png`, `logo512.png`→`logo-512.png`, `login-logo.png`→`logo.png`), `app/web/assets/js/nucleo/colores.js`, `bin/test-js.sh`, `test/js/package.json` (`{"type":"module","private":true}`), `test/js/contraste.test.js`
- Modify: `app/web/.htaccess`

**Interfaces:**
- Produces: variables CSS (abajo), `colores.js`: `export function contraste(hex1: string, hex2: string): number` (WCAG 2.x), `export function textoSobre(hexFondo: string): '#FFFFFF'|'#2A2A2A'` (el de mayor contraste), `export const ETIQUETAS: Record<string,string>`, `export const COLORES_LISTA: Record<string,string>`, `export const FONDOS_COLOR: Record<string,string>`, `export const DEGRADADOS: string[]` (los 25 nombres de Planka).
- `.htaccess`: `RewriteRule ^assets/v/[^/]+/(.+)$ assets/$1 [L,E=ASSET_V:1]` antes del front controller; `Header set Cache-Control "public, max-age=31536000, immutable" env=REDIRECT_ASSET_V`; `AddType font/woff2 .woff2`, `AddType application/manifest+json .webmanifest`, `AddType text/javascript .js`.

**Tokens (exactos, `tokens.css`)** — paleta: `--c-violeta:#663399; --c-violeta-700:#522980; --c-violeta-900:#3D1F5C; --c-lima:#98CC32; --c-carbon:#2A2A2A; --c-carbon-2:#333333; --c-linea:#444444; --c-lavanda:#F0EBF5; --c-gris:#E6E2EA; --c-blanco:#FFFFFF`.

| Token | Claro (`:root`, `[data-tema=claro]`) | Oscuro (`[data-tema=oscuro]`) |
|---|---|---|
| `--fondo` (página) | `#F0EBF5` | `#2A2A2A` |
| `--superficie` (tarjeta, modal, panel) | `#FFFFFF` | `#333333` |
| `--columna` (lista) | `#E6E2EA` | `#222222` |
| `--borde` / `--borde-fuerte` | `#E6E2EA` / `#CFC6D9` | `#444444` / `#4A4A4A` |
| `--texto` / `--texto-2` / `--texto-3` | `#2A2A2A` / `#444444` / `#5E5869` | `#FFFFFF` / `#F0EBF5` / `#C9C2D3` |
| `--acento` (rellenos) / `--acento-hover` | `#663399` / `#522980` | `#663399` / `#7A47AD` |
| `--acento-texto` (enlaces, íconos activos) | `#663399` | `#98CC32` |
| `--sobre-acento` | `#FFFFFF` | `#FFFFFF` |
| `--senal` / `--sobre-senal` (hecho, CTA sobre oscuro) | `#98CC32` / `#2A2A2A` | igual |
| `--barra` / `--sobre-barra` / `--barra-borde` | `#333333` / `#FFFFFF` / `#4A4A4A` | `#1F1F1F` / `#FFFFFF` / `#444444` |
| `--peligro` / `--peligro-fondo` | `#C0392B` / `#FCEDEB` | `#FF8A7A` / `#4A2622` |
| `--aviso` / `--aviso-fondo` (por vencer) | `#6E5A00` / `#FFFADE` | `#F2D46B` / `#4A4220` |
| `--foco` | `0 0 0 3px rgb(102 51 153 / .35)` | `0 0 0 3px rgb(152 204 50 / .45)` |
| `--sombra-sm` / `--sombra` | `0 1px 2px rgb(42 42 42 / .12)` / `0 18px 40px rgb(42 42 42 / .10)` | `0 1px 2px rgb(0 0 0 / .5)` / `0 18px 40px rgb(0 0 0 / .45)` |

Sin depender del tema: `--fuente-titulos:'Saira Variable',system-ui,sans-serif; --fuente-texto:'Source Sans 3 Variable',system-ui,-apple-system,'Segoe UI',sans-serif; --fs-base:.9375rem; --fs-chico:.8125rem; --fs-h1:1.5rem; --fs-h2:1.125rem; --radio-sm:6px; --radio:8px; --radio-lg:16px; --radio-pildora:999px; --alto-barra:48px; --ancho-lateral:264px; --ancho-lista:272px; --dur:.15s; --curva:cubic-bezier(.2,.7,.2,1)`. Con `prefers-reduced-motion: reduce`, `--dur:0s`. Sin `data-tema`, `@media (prefers-color-scheme: dark)` aplica el oscuro. Regla: el lima nunca va como texto sobre fondo claro.

**Colores de etiqueta (`colores.css` como `--etq-<nombre>`, y en `ETIQUETAS`)**: muddy-grey `#7A736B`, autumn-leafs `#B5651D`, morning-sky `#5B9BD5`, antique-blue `#4E6E8E`, egg-yellow `#F2C94C`, desert-sand `#D8B98A`, dark-granite `#4A4A4A`, fresh-salad `#6DBE45`, lagoon-blue `#1E8C9E`, midnight-blue `#1F2E5A`, light-orange `#F5A65B`, pumpkin-orange `#E0731F`, light-concrete `#BDB8B0`, sunny-grass `#98CC32`, navy-blue `#23395D`, lilac-eyes `#9F88B1`, apricot-red `#E2725B`, orange-peel `#F28C28`, silver-glint `#A7A9AC`, bright-moss `#5E8C31`, deep-ocean `#0F4C5C`, summer-sky `#62B6E6`, berry-red `#B3263E`, light-cocoa `#8D6E63`, grey-stone `#6E6E6E`, tank-green `#4B5D3A`, coral-green `#2FA38A`, sugar-plum `#663399`, pink-tulip `#E57AA5`, shady-rust `#8C4A2F`. **De lista** (`--lista-<nombre>`, franja de 4 px arriba de la columna): berry-red, pumpkin-orange, lagoon-blue, pink-tulip, orange-peel, bright-moss, antique-blue, dark-granite con el mismo valor que la etiqueta; light-mud `#9C8A6E`; turquoise-sea `#1FA6A0`. **Fondos de color** (`--fondo-<nombre>`): violeta `#663399`, ciruela `#3D1F5C`, carbon `#2A2A2A`, grafito `#444444`, lima `#98CC32`, lavanda `#F0EBF5`, oceano `#0F4C5C`, cielo `#5B9BD5`, bosque `#4B5D3A`, ladrillo `#8C4A2F`. **Degradados** (`--degradado-<nombre>`, los 25 nombres de Planka): `linear-gradient(135deg, A, B)` con A y B tomados de la paleta y de los colores de arriba, elegidos por el implementador; nada copiado del CSS de Planka.

- [ ] **Step 1: Test que falla** — `test/js/contraste.test.js`:
  - `tokens claro y oscuro definen lo mismo`: el conjunto de nombres `--x` de `[data-tema=oscuro]` es igual al de `:root` menos los que no dependen del tema.
  - `texto sobre fondo ≥ 4.5`: en los dos temas, `contraste(--texto, --fondo|--superficie|--columna) ≥ 4.5`, `contraste(--texto-3, --superficie) ≥ 4.5`, `contraste(--acento-texto, --superficie) ≥ 4.5`, `contraste(--sobre-acento, --acento) ≥ 4.5`, `contraste(--sobre-senal, --senal) ≥ 4.5`, `contraste(--sobre-barra, --barra) ≥ 4.5`.
  - `etiquetas legibles`: para los 30 colores de `ETIQUETAS`, `contraste(textoSobre(c), c) ≥ 4.5`. Igual para `COLORES_LISTA` (10) y `FONDOS_COLOR` (10).
  - `colores.css y colores.js coinciden`: cada `--etq-*`, `--lista-*`, `--fondo-*` de `colores.css` tiene el mismo valor en `colores.js`, y hay exactamente 25 `--degradado-*` con los nombres de `DEGRADADOS`.
  El test lee los `.css` con `fs` y una regex `/--([\w-]+)\s*:\s*([^;]+);/g` por bloque.
- [ ] **Step 2:** `bin/test-js.sh` → FALLA (no existen los archivos).
- [ ] **Step 3:** `bin/vendorizar.py`: baja los tarballs del registro de npm (`https://registry.npmjs.org/<pkg>/-/<pkg>-<v>.tgz`), verifica el `integrity` sha512 que publica el registro, y copia sólo: `sortablejs@1.15.6` → `modular/sortable.esm.js`; `marked@15.0.7` → `lib/marked.esm.js`; `dompurify@3.2.4` → `dist/purify.es.mjs` **renombrado** `purify.es.js` (los `.mjs` pueden salir con MIME equivocado); `chart.js@4.4.8` → `dist/chart.umd.js`; `lucide-static@0.475.0` → los SVG listados en `ICONOS` del script, unidos en `assets/img/iconos.svg` como `<symbol id="i-<nombre>">`; `@fontsource-variable/saira@5.1.0` y `@fontsource-variable/source-sans-3@5.1.0` → woff2 `latin` y `latin-ext` (`wght-normal`; Source Sans 3 también `wght-italic`). Copia `LICENSE`/`OFL.txt` de cada uno y escribe `VERSIONES.txt`. Si una versión no existe, usar la última del mismo menor con más de 2 semanas y anotarlo. Lo corre el implementador una vez (necesita internet); el resultado se commitea.
- [ ] **Step 4:** Escribir `fuentes.css` (`@font-face` con `font-display: swap`, `unicode-range` latin / latin-ext, `font-weight: 100 900`), `tokens.css`, `colores.css`, `base.css` (reset, `[hidden]{display:none!important}`, foco visible, barras de desplazamiento finas, tipografía: `h1–h3` en `--fuente-titulos` 600), `colores.js`, y el `.htaccess`.
- [ ] **Step 5:** `bin/test-js.sh` → PASA. `bin/test.sh` sigue verde.
- [ ] **Step 6:** Commit `feat: tokens IntelliHelp, fuentes y librerías locales`.

### Task 1: Página de la app, rutas web, CSP y vuelta después del login

**Files:**
- Create: `app/web/app/pages/app.php`, `bin/migrar.php`, `app/web/app/migraciones.php`, `app/db/migraciones/` (carpeta), `test/web_app_test.php`
- Modify: `app/web/app/rutas.php`, `app/web/app/pages/inicio.php` (se va `web_inicio`; quedan `h()`, `pagina_html()`, `web_logout()`), `app/web/app/oidc.php`, `app/web/app/auth_api.php`, `test/lib/t.php` (`test_db()` carga también `app/db/migraciones/*.sql` en orden), `bin/deploy.py` (comando `migrar`)

**Interfaces:**
- Produces:
  - `web_app(array $p = []): void` — con sesión, `RespuestaWeb(200, html_app(...), cabeceras_app())`; sin sesión, `oidc_iniciar($_SERVER['REQUEST_URI'])`.
  - Rutas GET que la usan: `/`, `/projects/:id`, `/boards/:id`, `/cards/:id`, `/mis-tarjetas`, `/buscar`, `/notificaciones`, `/perfil`, `/admin`.
  - `assets_version(): string` — 10 hex de `sha1` de la fecha de modificación más nueva y la cantidad de archivos bajo `app/web/assets/` (cacheado en `static`).
  - `html_app(array $arranque, string $version, string $idioma): string` — `<html lang="es|en" data-tema="…">`, `<meta name="csrf-token">`, `<link>` a cada CSS de `/assets/v/<version>/css/…`, `<link rel="manifest" href="/manifest.webmanifest">`, `<meta name="theme-color" content="#663399">`, `<script type="application/json" id="arranque">` y `<script type="module" src="/assets/v/<version>/js/main.js">`. Sin JS: un `<noscript>` con texto.
  - `arranque_json(array $usuario): string` — `json_encode(['usuario' => presentar('user_account', $u, $u), 'csrf' => …, 'idioma' => 'es'|'en', 'tema' => 'sistema'|'claro'|'oscuro', 'version' => …, 'vapidPublica' => ?string], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE)`. El tema sale de `x_preferencia` cuando exista (Task 3); hasta entonces `'sistema'`.
  - `cabeceras_app(): array` — la CSP de Global Constraints (con el issuer de `oidc_cfg()`), `X-Frame-Options: DENY`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`.
  - `oidc_iniciar(?string $volver = null): never` — guarda `volver` en la cookie firmada si `volver_seguro($volver)`; `web_oidc_callback` redirige ahí en vez de `/`.
  - `volver_seguro(?string $v): bool` — empieza con `/`, no con `//` ni `/\`, sin `\r`/`\n`, ≤ 500 caracteres, no empieza con `/api/`.
  - `migrar_aplicar(PDO $pdo, string $dir): string[]` (en `app/web/app/migraciones.php`; devuelve los nombres aplicados; crea `x_migracion` si no existe). `bin/migrar.php` la llama con `app/db/migraciones` — aplica en orden los `app/db/migraciones/NNN_*.sql` que no estén en `x_migracion(nombre VARCHAR(100) PK, aplicada_at DATETIME(3))`; `python bin/deploy.py migrar --pruebas` lo corre en el servidor.
  - `usuario_api()`: si existe `$GLOBALS['_usuario_forzado']` lo devuelve tal cual, sin CSRF ni `api_uso` (lo usa `api_interna()` de la Task 3; ningún request HTTP puede setearlo).

- [ ] **Step 1: Tests que fallan** (`test/web_app_test.php`, con el patrón `oidc_t_web()` de `test/oidc_test.php`):
  - `test_app_sin_sesion_va_a_ithub`: `GET /boards/1` sin cookie → 302 a `{issuer}/oauth/authorize?…`, y la cookie `tareas_oidc` verificada trae `volver = '/boards/1'`.
  - `test_volver_a_tarjeta`: callback válido con `volver = '/cards/7?x=1'` → 302 `Location: /cards/7?x=1`.
  - `test_volver_externo_ignorado`: con `//evil.com`, `/\evil.com`, `https://evil.com`, `/api/projects` → 302 a `/`.
  - `test_app_con_sesion`: 200; el HTML tiene `<meta name="csrf-token" content="<csrf_token(token)>">`, `src="/assets/v/<assets_version()>/js/main.js"`, `type="module"`, `lang="es"`; cabecera `Content-Security-Policy` contiene `script-src 'self'` y no contiene `unsafe-inline`.
  - `test_arranque_escapa_script`: usuario con nombre `</script><script>alert(1)</script>` → el HTML tiene una sola ocurrencia de `</script>` por cada `<script` y el JSON decodificado devuelve el nombre intacto.
  - `test_idioma_ingles`: usuario con `language = 'en-US'` → `lang="en"`.
  - `test_api_sigue_en_json`: `GET /api/nada` → `RespuestaApi` 404 (la SPA no se come `/api/*`).
  - `test_usuario_forzado`: con `$GLOBALS['_usuario_forzado']` seteado, `usuario_api()` lo devuelve sin cookie ni key y no inserta en `api_uso`.
  - `test_migrar_idempotente`: con una carpeta temporal de 2 archivos, `migrar_aplicar` devuelve los 2 la primera vez y `[]` la segunda; `x_migracion` tiene 2 filas.
- [ ] **Step 2:** `bin/test.sh` → FALLAN.
- [ ] **Step 3:** Implementar según Interfaces. `/` deja de mostrar "Hola…". `pagina_html()` pasa a usar las fuentes y tokens locales (`/assets/v/<v>/css/fuentes.css` y `tokens.css`) para las páginas de error del login.
- [ ] **Step 4:** `bin/test.sh` → PASA.
- [ ] **Step 5:** Commit `feat: página de la app, rutas web con las URL de Planka y CSP`.

### Task 2: Núcleo JS — API, store, selectores, rutas, idioma, fechas y permisos

**Files:**
- Create: `app/web/assets/js/nucleo/{api,store,selectores,posiciones,rutas,i18n,fechas,dom,permisos}.js`, `app/web/assets/js/i18n/{es,en}.js`, `test/js/{store,selectores,posiciones,rutas,i18n,fechas,permisos}.test.js`, `test/js/fixtures/tablero.json` (respuesta de `GET /api/boards/:id` armada a mano con 3 listas —una `closed`—, 6 tarjetas, 2 etiquetas, 2 miembros, 1 checklist de 3 ítems)

**Interfaces (producidas, usadas por todas las tasks siguientes):**
- `api.js`: `export class ErrorApi extends Error {status, code}`; `export function configurarApi({csrf, alNoAutorizado})`; `export async function pedir(metodo, ruta, cuerpo = undefined, {senal} = {}): Promise<object>` (JSON; agrega `X-CSRF-Token` si no es GET; 401 → `alNoAutorizado()`; error → `ErrorApi`); `export function subir(ruta, formData, alProgreso): Promise<object>` (XHR, para adjuntos y avatares).
- `store.js`: `export function crearStore(): Store` con `estado` (objeto `{[tipo]: Map<id, item>}`, tipos = claves de `included` de Planka + `xBoards, xLists, xCards, xTasks, xCustomFields, stars, votes, mirrors, notifications, comments, actions, preferences`), `aplicar(respuesta)` (toma `item`/`items` según `tipoPrincipal` y todo `included`), `upsert(tipo, item)`, `quitar(tipo, id)`, `suscribir(fn): () => void` (avisa una vez por lote, con microtask), `lote(fn)`, `marcarPendiente(tipo, id)`, `liberarPendiente(tipo, id)`, `esPendiente(tipo, id): boolean`, `optimista(tipo, id, cambios, promesa): Promise` (aplica, marca pendiente, revierte si la promesa falla, libera al terminar).
- `selectores.js`: `listasVisibles(estado, boardId)` (tipo `active`/`closed`, sin archivadas en `xLists`, por `position`), `listaDeSistema(estado, boardId, 'archive'|'trash')`, `tarjetasDeLista(estado, listId)`, `etiquetasDeTarjeta(estado, cardId)`, `miembrosDeTarjeta(estado, cardId)`, `progresoChecklists(estado, cardId): {hechas, total}`, `estadoVencimiento(card, ahora: Date): 'hecho'|'vencido'|'pronto'|'futuro'|null` (`pronto` = vence en ≤ 24 h), `edadTarjeta(card, ahora): 0|1|2|3` (7/14/28 días sobre `max(createdAt, updatedAt, listChangedAt)`), `miMembresia(estado, boardId, userId)`.
- `posiciones.js`: `export const POS_GAP = 65536`; `posicionEntre(antes: number|null, despues: number|null): number`; `posicionParaIndice(posiciones: number[], indice: number): number`.
- `rutas.js`: `resolverRuta(path: string): {nombre, params, query}` con las rutas de la Task 1 (`inicio`, `espacio`, `tablero`, `tarjeta`, `misTarjetas`, `buscar`, `notificaciones`, `perfil`, `admin`, `noEncontrada`); `navegar(path, {reemplazar} = {})`; `alCambiarRuta(fn)`.
- `i18n.js`: `iniciarIdioma(codigo)`, `t(clave, vars = {})` (`{nombre}` se reemplaza; clave faltante → la clave misma y `console.warn`), `idioma(): 'es'|'en'`, `plural(clave, n)`.
- `fechas.js`: `isoALocalInput(iso): string` (`YYYY-MM-DDTHH:mm`), `localInputAIso(valor): string`, `formatearFecha(iso, estilo: 'corta'|'larga'|'relativa', ahora?)` con `Intl` (`es-AR` / `en-US`), `mismoDia(a, b)`, `inicioDeDia(fecha)`.
- `dom.js`: `h(tag, props?, ...hijos): Element` (props: `class`, `on<Evento>`, `aria-*`, `data-*`, `attrs`; los hijos string van como texto), `reconciliar(padre, items, clave, crear, actualizar)`, `icono(nombre): SVGElement` (`<use href="/assets/v/<v>/img/iconos.svg#i-<nombre>">`), `vaciar(el)`.
- `permisos.js`: `capacidades(estado, boardId, usuario): {ver, editar, comentar, administrar}` — admin o manager del proyecto → todo; `editor` → editar y comentar; `viewer` → ver, y comentar sólo si `canComment`.

- [ ] **Step 1: Tests que fallan:**
  - `store.test.js`: `aplicar(fixture)` deja 3 listas, 6 tarjetas; `suscribir` se llama **una vez** por `lote` con 3 `upsert`; `optimista` con promesa rechazada deja el item como estaba y `esPendiente` en `false`; con promesa cumplida deja el cambio.
  - `selectores.test.js`: `listasVisibles` ordena por `position` y excluye la que está en `xLists` con `archivedAt`; `progresoChecklists` = `{hechas:1,total:3}`; `estadoVencimiento` con `isDueCompleted:true` → `'hecho'`, vencida hace 1 min → `'vencido'`, vence en 23 h → `'pronto'`, en 25 h → `'futuro'`, sin fecha → `null`; `edadTarjeta` a los 6, 8, 15 y 30 días → `0,1,2,3`.
  - `posiciones.test.js`: `posicionEntre(null,null)===65536`; `posicionEntre(null,65536)===32768`; `posicionEntre(65536,null)===131072`; `posicionEntre(1,2)===1.5`; `posicionParaIndice([65536,131072],1)===98304`.
  - `rutas.test.js`: `/boards/123?vista=calendario` → `{nombre:'tablero', params:{id:'123'}, query:{vista:'calendario'}}`; `/cards/9` → `tarjeta`; `/x/y` → `noEncontrada`.
  - `i18n.test.js`: `es.js` y `en.js` tienen exactamente las mismas claves (recursivo) y los mismos `{marcadores}` en cada texto; `t('tarjeta.vence',{fecha:'1/12'})` en `es` → `'Vence el 1/12'`.
  - `fechas.test.js` (TZ Argentina): `localInputAIso('2026-12-01T23:59') === '2026-12-02T02:59:00.000Z'` e `isoALocalInput` lo devuelve igual; `mismoDia('2026-12-02T02:59:00.000Z', new Date(2026,11,1,10))` es `true`.
  - `permisos.test.js`: viewer sin `canComment` → `{ver:true, editar:false, comentar:false, administrar:false}`; viewer con `canComment` → `comentar:true`; editor → `editar:true, administrar:false`; manager del proyecto → todo `true`.
- [ ] **Step 2:** `bin/test-js.sh` → FALLAN.
- [ ] **Step 3:** Implementar. Ningún módulo de esta task toca `document` al importarse (así corren en node); `dom.js` sólo lo usa dentro de sus funciones.
- [ ] **Step 4:** `bin/test-js.sh` → PASA.
- [ ] **Step 5:** Commit `feat: núcleo de la interfaz (store, API, rutas, idioma, fechas, permisos)`.

### Task 3: Extensiones de servidor base (`/api/x/*`) para la fase 1

**Files:**
- Create: `app/db/migraciones/001_x_base.sql`, `app/web/app/x/{comun,interna,extras,tarjetas,tareas,listas,tableros,estrellas,preferencias,invitaciones,mis_tarjetas,campos}.php`, `test/x_base_test.php`
- Modify: `app/web/app/rutas.php` (rutas `/api/x/*`), `app/web/app/pages/app.php` (tema desde `x_preferencia`)

**Tablas (`001_x_base.sql`, InnoDB utf8mb4, FK `ON DELETE CASCADE`):**
`x_tarjeta(card_id PK→card, fecha_inicio DATETIME(3) NULL, color_portada VARCHAR(32) NULL, es_plantilla TINYINT(1) NOT NULL DEFAULT 0, updated_at DATETIME(3))` ·
`x_tarea(task_id PK→task, vence DATETIME(3) NULL)` ·
`x_lista(list_id PK→list, archivada_at DATETIME(3) NOT NULL, archivada_por BIGINT UNSIGNED NULL)` ·
`x_tablero(board_id PK→board, fondo_tipo ENUM('color','degradado','imagen') NULL, fondo_valor VARCHAR(40) NULL, fondo_imagen_id BIGINT UNSIGNED NULL, votos ENUM('desactivados','miembros') NOT NULL DEFAULT 'desactivados', es_plantilla TINYINT(1) NOT NULL DEFAULT 0, correo_token CHAR(16) NULL UNIQUE)` ·
`x_estrella(user_id→user_account, board_id→board, posicion DOUBLE NOT NULL, created_at, PK(user_id,board_id))` ·
`x_preferencia(user_id PK→user_account, tema ENUM('sistema','claro','oscuro') NOT NULL DEFAULT 'sistema', correo ENUM('instantaneo','nunca') NOT NULL DEFAULT 'instantaneo', updated_at)` ·
`x_campo(custom_field_id PK→custom_field, tipo ENUM('texto','numero','fecha','casilla','lista') NOT NULL DEFAULT 'texto', opciones JSON NULL)`.

**Interfaces:**
- `x/comun.php`: `x_registrar_cambio(string $boardId, string $tipo, string $id, ?array $item): void` (envuelve la función de cambios del Plan 2; `$item === null` = borrado), `x_exigir_ver(array $u, string $boardId): void` (404 `E_NOT_FOUND` como Planka), `x_exigir_editar(array $u, string $boardId): void` (403 `E_FORBIDDEN` si ve pero no edita), `x_board_de(string $tabla, string $id): ?string` (`card`, `task`, `list`, `custom_field`).
- `x/interna.php`: `api_interna(string $metodo, string $path, ?array $cuerpo, array $usuario): RespuestaApi` — guarda y restaura `$_SERVER`, `$GLOBALS['_cuerpo_request']` y `$GLOBALS['_usuario_forzado']`; llama a `despachar()` y devuelve la `RespuestaApi`.
- `x/extras.php`: `x_extras_registrar(string $clave, callable $fn): void` (`$fn(string $boardId, array $u): array`), `x_extras_tablero(string $boardId, array $u): array`. Las tasks de fase 2 suman `votes` y `mirrors` por acá.
- Formas JSON: `xCard {cardId, startDate, coverColor, isTemplate}` · `xTask {taskId, dueDate}` · `xList {listId, archivedAt, archivedByUserId}` · `xBoard {boardId, background: {type:'color'|'gradient'|'image', value, imageId}|null, voting:'disabled'|'members', isTemplate, emailAddress: string|null}` · `star {boardId, position}` · `preferences {theme, emailNotifications}` · `xCustomField {customFieldId, type:'text'|'number'|'date'|'checkbox'|'dropdown', options: string[]}`.

| Ruta | Cuerpo | Respuesta | Permiso |
|---|---|---|---|
| `GET /api/x/boards/:id` | — | `{item:{boardId}, included:{xBoards, xLists, xCards, xTasks, xCustomFields, …registrados}}` | ver |
| `PATCH /api/x/boards/:id` | `{background?, voting?, isTemplate?}` | `{item: xBoard}` | editar (`voting`, `isTemplate`: manager) |
| `PATCH /api/x/cards/:id` | `{startDate?: iso\|null, coverColor?: nombre de ETIQUETAS\|null, isTemplate?}` | `{item: xCard}` | editar |
| `PATCH /api/x/tasks/:id` | `{dueDate: iso\|null}` | `{item: xTask}` | editar |
| `POST /api/x/lists/:id/archive` · `/restore` | — | `{item: xList}` (restore: `archivedAt:null`) | editar |
| `PATCH /api/x/custom-fields/:id` | `{type, options?}` | `{item: xCustomField}` | editar |
| `GET /api/x/stars` | — | `{items: star[]}` (sólo de tableros que ve) | sesión |
| `PUT /api/x/boards/:id/star` · `DELETE …/star` | `{position?}` | `{item: star}` / `{item:{boardId}}` | ver |
| `GET /api/x/me/preferences` · `PATCH` | `{theme?, emailNotifications?}` | `{item: preferences}` | sesión |
| `GET /api/x/me/cards` | — | `{items: card[] (Planka), included:{boards, lists, projects, xCards}}` — tarjetas donde soy miembro, fuera de `archive`/`trash` | sesión |
| `POST /api/x/invitations` | `{email, name?, boardId, role:'editor'\|'viewer', canComment?}` | `{item: boardMembership, included:{users:[user]}}` | admin o manager del proyecto |

Cada escritura llama a `x_registrar_cambio()` con tipo `xBoard`/`xCard`/`xTask`/`xList`/`xCustomField` (las estrellas y preferencias son personales: no van a `/changes`). Validación con `leer_entrada()` del Plan 1; errores `E_MISSING_OR_INVALID_PARAMS`.

- [ ] **Step 1: Tests que fallan** (`test/x_base_test.php`, con `fx_*` y `fx_llamar`):
  - `test_x_fecha_inicio`: PATCH `startDate` → 200 y `GET /api/x/boards/:id` la trae en `xCards`; `GET /api/boards/:id` de Planka **no** cambió de forma (sin campo nuevo).
  - `test_x_fecha_invalida`: `startDate:"mañana"` → 400 `E_MISSING_OR_INVALID_PARAMS`.
  - `test_x_lector_no_escribe`: membresía `viewer` → PATCH xCard 403; usuario sin membresía → 404.
  - `test_x_archivar_lista`: archive → `xLists` con `archivedAt`; restore → `archivedAt:null`; la lista sigue en `GET /api/boards/:id`.
  - `test_x_cascada`: borrar la card por la API de Planka borra su `x_tarjeta`.
  - `test_x_estrellas`: PUT dos veces es idempotente; estrella de un tablero que ya no ve no aparece en `GET /api/x/stars`.
  - `test_x_invitar_nuevo`: email inexistente → crea `user_account` (`is_sso_user=1`, `role='boardUser'`, sin password) + membresía; luego `resolver_usuario_oidc('ithub','sub-n',['email'=>MAYÚSCULAS…,'roles'=>['usuario']])` devuelve **ese** id.
  - `test_x_invitar_sin_permiso`: un editor que no es manager → 403.
  - `test_x_mis_tarjetas`: no incluye las de la lista `trash`.
  - `test_api_interna`: `api_interna('PATCH','/api/cards/ID',{name:'X'},$u)` cambia el nombre, deja una `action` si corresponde y restaura `$_SERVER['REQUEST_URI']`.
- [ ] **Step 2:** `bin/test.sh` → FALLAN. **Step 3:** implementar. **Step 4:** PASA.
- [ ] **Step 5:** Commit `feat: extensiones /api/x para lo que Planka no guarda`.

### Task 4: Marco de la app — barra superior, espacios al costado, tema, idioma y componentes

**Files:**
- Create: `assets/js/main.js`, `nucleo/{tema,avisos,atajos,recientes}.js`, `componentes/{modal,popover,menu,confirmar,avatar}.js`, `pantallas/shell.js`, `assets/css/{componentes,shell}.css`, `test/js/atajos.test.js`

**Interfaces:**
- `main.js`: lee `#arranque`, `configurarApi`, `iniciarIdioma`, `aplicarTema`, crea el store global (`export const store`), monta el shell y enruta con `alCambiarRuta`.
- `tema.js`: `aplicarTema(tema: 'sistema'|'claro'|'oscuro')` (pone/quita `data-tema` en `<html>`), `alternarTema()` (guarda con `PATCH /api/x/me/preferences`).
- `avisos.js`: `avisar(texto, {tipo:'info'|'error'|'ok', deshacer?: () => void, ms = 5000})` en una región `aria-live="polite"`.
- `atajos.js`: `registrarAtajo(tecla, accion, {ambito:'global'|'tablero'|'tarjeta', descripcion, escribe = false})`, `activarAmbito(ambito)`, `debeIgnorar(evento): boolean` (foco en `input`, `textarea`, `select`, `[contenteditable]` o con Ctrl/Meta/Alt), `listaDeAtajos(): {tecla, descripcion}[]`; si `escribe` y el usuario no puede editar, no hace nada.
- `modal.js`: `abrirModal({titulo, contenido, ancho:'chico'|'grande', alCerrar}) → {cerrar}` sobre `<dialog>` + `showModal()`; devuelve el foco al disparador. `popover.js`: `abrirPopover(ancla, contenido, {alCerrar}) → {cerrar}` (Esc y clic afuera cierran; flechas recorren `[role=menuitem]`). `confirmar(texto, {peligro}) → Promise<boolean>`.
- `shell.js`: barra superior (`--barra`, 48 px): logo (`/assets/img/logo-192.png`, 28 px) + "Tareas", botón Espacios, buscador (`/` lo enfoca), crear (+), campana (Task 17), avatar con menú (perfil, tema claro/oscuro/sistema, idioma Español/English, atajos `?`, salir → `POST /logout` con `csrf`). Lateral (`--ancho-lateral`): espacios con sus tableros, estrellas arriba; se pliega con `[` y queda como cajón en celular. El activo lleva una barra lima de 3 px a la izquierda.
- `recientes.js`: `anotarReciente(boardId)`, `recientes(): string[]` (máx. 8, en `localStorage` con clave `tareas.recientes.<userId>`, con try/catch).

- [ ] **Step 1: Test que falla** — `atajos.test.js`: `debeIgnorar` es `true` con `target.tagName = 'TEXTAREA'`, con `isContentEditable`, con `ctrlKey`; `false` con `BODY`; un atajo `escribe:true` no se ejecuta cuando `capacidades.editar === false`.
- [ ] **Step 2–4:** fallar → implementar → pasar (`bin/test-js.sh`).
- [ ] **Step 5: Humo** (skill agent-browser; deploy `python bin/deploy.py app --pruebas` y `migrar --pruebas`): la primera vez abrir con ventana visible `https://tareas-nuevo.intellihelp.tech`, que Brian ingrese por ITHub, y guardar el estado en `C:\Users\bsierra\.tareas-humo\estado.json`. Verificar: carga sin errores de consola ni violaciones de CSP; la fuente de los títulos es Saira (`getComputedStyle(h1).fontFamily`); el menú del avatar cambia a oscuro y al recargar sigue oscuro; cambiar a English cambia los textos; Tab recorre la barra con foco visible; captura en claro y en oscuro a 1280 y 390 px.
- [ ] **Step 6:** Commit `feat: marco de la app con tema claro/oscuro e idioma`.

### Task 5: Inicio, espacios de trabajo y tableros

**Files:**
- Create: `pantallas/{inicio,espacio,mis_tarjetas}.js`, `pantallas/tablero/fondos.js`, `test/js/inicio.test.js`

**Interfaces:**
- Consumes: `GET /api/projects`, `GET /api/x/stars`, `GET /api/x/me/cards`, `POST /api/projects {name, type, description?}`, `PATCH /api/projects/:id {name, description, isHidden, isFavorite, backgroundType, backgroundGradient, backgroundImageId}`, `DELETE /api/projects/:id`, `POST /api/projects/:projectId/boards {name, position}`, `PATCH /api/boards/:id {name, position}`, `POST /api/projects/:projectId/background-images` (multipart `file`), `PATCH /api/x/boards/:id {background}`, `PUT/DELETE /api/x/boards/:id/star`.
- Produces: `inicio.js` → `export function datosInicio(estado, userId, recientes): {estrellas: Board[], recientes: Board[], espacios: {proyecto, tableros: Board[]}[]}` (pura; tableros que el usuario ve, por `position`; espacios favoritos de Planka primero, después por nombre); `fondos.js` → `export function estiloFondo(xBoard, proyecto, imagenes): {clase: string, variables: Record<string,string>}` (prioridad: fondo propio del tablero → fondo del proyecto → `--fondo`), `export function selectorFondo(ancla, {actual, imagenes, alElegir})`.
- Pantallas: **Inicio** — Favoritos (estrellas), Recientes, y cada espacio con su grilla de tableros (tarjeta de 180×96 px con el fondo y el nombre en Saira) + "Crear tablero". **Espacio** (`/projects/:id`) — encabezado con nombre y descripción, tableros, pestaña Miembros (Task 14) y Ajustes (nombre, descripción, fondo del espacio, oculto si admin, borrar con confirmación que pide escribir el nombre). **Mis tarjetas** (`/mis-tarjetas`) — agrupadas por tablero, con vencimiento. Crear tablero: diálogo con nombre, espacio y fondo (10 colores, 25 degradados, imágenes del espacio + subir).

- [ ] **Step 1: Test que falla** — `inicio.test.js`: con un fixture de `GET /api/projects` de 2 proyectos (uno favorito) y 3 tableros (uno sin membresía y el usuario no es manager): `datosInicio` no devuelve el tablero ajeno, el favorito va primero, `recientes` respeta el orden y descarta ids que ya no existen. `estiloFondo` con xBoard `{type:'gradient', value:'ocean-dive'}` → `variables['--tablero-fondo'] === 'var(--degradado-ocean-dive)'`; sin xBoard y proyecto con imagen → `url(<url de la imagen>)`.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** crear el espacio `ZZ-HUMO`, un tablero con degradado y otro con imagen subida; ponerle estrella a uno → aparece arriba en Inicio y en el lateral; renombrar; cambiar el idioma y revisar que no quedan textos sin traducir (buscar claves crudas tipo `inicio.` en el DOM).
- [ ] **Step 6:** Commit `feat: inicio, espacios y tableros con fondos y estrellas`.

### Task 6: Vista de tablero — listas, tarjetas y acciones de lista

**Files:**
- Create: `pantallas/tablero/{tablero,lista,tarjeta_mini}.js`, `assets/css/tablero.css`, `test/js/tarjeta_mini.test.js`

**Interfaces:**
- Consumes: `GET /api/boards/:id`, `GET /api/x/boards/:id`, `POST /api/boards/:boardId/lists {type:'active', position, name}`, `PATCH /api/lists/:id {name, color, type, position}`, `POST /api/lists/:id/sort {fieldName:'name'|'dueDate'|'createdAt', order}`, `POST /api/lists/:id/move-cards {listId}` (mover todas), `POST /api/x/lists/:id/archive`, `POST /api/lists/:listId/cards {type: board.defaultCardType, position, name}`.
- Produces: `cargarTablero(boardId): Promise<void>` (los dos GET en paralelo, `store.aplicar` en un `lote`, `anotarReciente`); `insigniasTarjeta(estado, card, ahora): Insignia[]` (pura; en este orden: vencimiento `{tipo:'vence', estado}`, descripción, comentarios `commentsTotal`, adjuntos, checklist `hechas/total`, cronómetro en marcha, votos (fase 2), y campos con `showOnFrontOfCard`).
- Tablero: encabezado (nombre editable en el lugar, estrella, selector de vista, filtros, miembros, menú); listas en fila con `overflow-x:auto` y `scroll-snap` en celular; cada lista con franja de color, título editable (clic o Enter), contador, menú (agregar tarjeta, ordenar por, mover todas a…, color, tipo abierta/cerrada, archivar lista, copiar lista vía crear + duplicar tarjetas); "Agregar lista" al final; "Agregar tarjeta" abajo de cada lista (Enter crea y deja el campo abierto para la siguiente; Esc cierra). Tarjeta mini: portada (imagen o `coverColor`), etiquetas (barras de 8 px; clic las expande con nombre, se recuerda en `localStorage`), nombre, insignias, avatares de miembros (máx. 3 + "+n"). Con `displayCardAges`, clase `.edad-1..3` (opacidad .85/.7/.55; sin efectos de "papel viejo"). Lector: sin "Agregar", sin menús de edición.

- [ ] **Step 1: Test que falla** — `tarjeta_mini.test.js` con el fixture de tablero: `insigniasTarjeta` de una tarjeta con 1/3 tareas, 2 comentarios y vencida devuelve `['vence','comentarios','checklist']` en ese orden con `estado:'vencido'` y `texto:'1/3'`; una sin nada devuelve `[]`.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** en `ZZ-HUMO`, crear 3 listas y 5 tarjetas con teclado solo; renombrar una lista; ponerle color; ordenar por nombre; archivar una lista y ver que desaparece; con un tablero de la migración que tenga muchas tarjetas, medir que el primer pintado de la vista no pasa de 1 s (`performance.now()` desde `cargarTablero` hasta el `requestAnimationFrame` siguiente).
- [ ] **Step 6:** Commit `feat: vista de tablero con listas y tarjetas`.

### Task 7: Arrastrar y soltar (y moverse sin arrastrar)

**Files:**
- Create: `pantallas/tablero/arrastre.js`, `test/js/arrastre.test.js`

**Interfaces:**
- Consumes: `vendor/sortablejs-*/sortable.esm.js`, `posicionParaIndice`, `store.optimista`.
- Produces: `calcularMovimiento({estado, tipo:'tarjeta'|'lista'|'tablero', id, destinoId, indice}): {ruta, cuerpo}` (pura: `PATCH /api/cards/:id {listId, position}` / `PATCH /api/lists/:id {position}` / `PATCH /api/boards/:id {position}`; con filtros activos, el índice se traduce contra las tarjetas **todas** de la lista destino, no sólo las visibles); `activarArrastre(contenedorTablero)`; `moverConTeclado(cardId, direccion:'izquierda'|'derecha'|'arriba'|'abajo')`.
- Sortable: grupo `tarjetas` entre listas, `listas` en el tablero, `tableros` en el lateral y en Inicio; `delay: 200, delayOnTouchOnly: true`; `fallbackTolerance: 4`; `handle` = toda la tarjeta; sin `animation` si `prefers-reduced-motion`. Lector: no se crea. Al soltar: `store.optimista` + `pedir`; si falla, vuelve y `avisar(t('error.mover'), {tipo:'error'})`. Teclado: con una tarjeta enfocada, `,` y `.` la pasan a la lista anterior/siguiente (al final), `Alt+↑/↓` la suben/bajan; anuncio en `aria-live`. Menú "Mover…" en la tarjeta como alternativa para lectores de pantalla.

- [ ] **Step 1: Test que falla** — `arrastre.test.js`: soltar en índice 0 de una lista con posiciones `[65536,131072]` → `position: 32768`; en el medio → `98304`; en lista vacía → `65536`; con filtro que oculta la tarjeta de `131072`, soltar "después de la de 65536" (índice visible 1) → `98304`, no `131072+65536`.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** arrastrar una tarjeta entre listas y recargar (queda); reordenar listas; en 390 px con toque largo; mover con `.` y `,`; cortar la red (`agent-browser` offline) y soltar → vuelve a su lugar con aviso.
- [ ] **Step 6:** Commit `feat: arrastrar y soltar tarjetas, listas y tableros`.

### Task 8: Refresco en vivo con `/changes`

**Files:**
- Create: `nucleo/cambios.js`, `test/js/cambios.test.js`, `test/js/fixtures/cambios.json`

**Interfaces:**
- Consumes: `GET /api/boards/:id/changes?since=` (forma en "Contratos"), `GET /api/x/boards/:id` (espejos, cada 60 s).
- Produces: `normalizarCambios(respuesta): {cursor, cambios: {tipo, id, borrado, item}[], reset}`; `aplicarCambios(store, cambios): {aplicados, omitidos}` (pura salvo el store; omite los `esPendiente`); `iniciarSondeo({boardId, store, pedir, visible = 4000, oculto = 30000, alReset}): () => void`.
- Sondeo: un solo pedido en vuelo; `visibilitychange` reprograma al instante (al volver a visible consulta ya); error de red → espera doble hasta 60 s y vuelve a 4 s con el primer éxito; `reset` → `alReset()` (recarga el tablero conservando scroll y modal abierto). Si la tarjeta abierta se borró o se movió a otro tablero, el detalle lo avisa y se cierra.

- [ ] **Step 0:** Leer la implementación real del Plan 2 y ajustar `fixtures/cambios.json` a su respuesta exacta.
- [ ] **Step 1: Tests que fallan** — `cambios.test.js`: `normalizarCambios(fixture)` da el cursor y N cambios; `aplicarCambios` agrega una tarjeta creada por otro y borra una borrada; **`cambio no pisa una entidad pendiente`**: con `marcarPendiente('cards', 'c1')`, un cambio de `c1` con `position` vieja se cuenta en `omitidos` y la posición local queda; con reloj falso (`mock.timers`), visible consulta a los 4000 ms, oculto a los 30000, dos errores seguidos llevan la espera a 16000 y un éxito la vuelve a 4000.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** dos sesiones de agent-browser en el mismo tablero (la segunda con el mismo estado guardado): crear y mover tarjetas en una → aparecen en la otra en ≤ 5 s. Con `python bin/prueba_ithos.py` creando una tarjeta por API key → aparece sola.
- [ ] **Step 6:** Commit `feat: refresco en vivo del tablero`.

### Task 9: Detalle de tarjeta I — marco, título, descripción, etiquetas, miembros, fechas, seguir, enlace

**Files:**
- Create: `pantallas/tarjeta/{detalle,descripcion,etiquetas,miembros,fechas}.js`, `componentes/{editor_markdown,selector_usuarios,selector_etiquetas,selector_fecha}.js`, `nucleo/{markdown,borradores}.js`, `assets/css/tarjeta.css`, `test/js/{markdown,borradores}.test.js`

**Interfaces:**
- Consumes: `GET /api/cards/:id`, `PATCH /api/cards/:id {name, description, dueDate, isDueCompleted, isSubscribed, coverAttachmentId}`, `POST /api/cards/:id/read-notifications`, `POST/DELETE /api/cards/:cardId/card-labels[/labelId::labelId]`, `POST/PATCH/DELETE` de `labels` del tablero, `POST/DELETE /api/cards/:cardId/card-memberships[/userId::userId]`, `PATCH /api/x/cards/:id {startDate, coverColor}`.
- Produces:
  - `abrirTarjeta(cardId)` / `cerrarTarjeta()`: modal grande (`<dialog>`, 768 px; pantalla completa < 768 px) sobre el tablero; cambia la URL a `/cards/:id` y al cerrar vuelve a `/boards/:boardId` (con `history`). Entrar directo a `/cards/:id` carga el tablero de fondo. Diseño: columna principal (título, etiquetas/miembros/fechas como fichas, descripción, checklists, adjuntos, actividad) y columna de acciones de 180 px.
  - `markdown.js`: `textoMenciones(texto): {texto, ids}` (pura: `@[Nombre](id)` → `@Nombre`), `prepararMarkdown(texto): string` (pura: menciones a `<span class="mencion" data-user-id>`; escapa lo demás), `renderizarMarkdown(texto, {DOMPurify, marked}): DocumentFragment` (en el navegador; `ALLOWED_URI_REGEXP` sólo http/https/mailto; hook que agrega `rel`/`target` a los `<a>`; prohíbe `style`, `iframe`, `form`, `input`).
  - `editor_markdown.js`: `crearEditor({valor, usuarios, alGuardar, alCancelar, claveBorrador})` — textarea con barra (negrita, cursiva, título, lista, checklist, enlace, código), pestaña Vista previa, Ctrl+Enter guarda, Esc cancela (pregunta si hay cambios), `@` abre la lista de miembros del tablero y escribe `@[Nombre](id)`.
  - `borradores.js`: `guardarBorrador(clave, texto)`, `leerBorrador(clave)`, `borrarBorrador(clave)` (`localStorage`, clave `tareas.borrador.<userId>.<cardId>.<campo>`, vencen a los 7 días, try/catch).
  - Fechas: `selector_fecha.js` con inicio (x) y vencimiento (Planka) en `datetime-local`, casilla "Hecho" (`isDueCompleted`), y la ficha con el color de `estadoVencimiento` (hecho: `--senal`/`--sobre-senal`; vencido: `--peligro`; pronto: `--aviso`). Etiquetas: buscar, tildar, crear (nombre + 30 colores en grilla de 6), editar, borrar. Miembros: miembros del tablero con búsqueda, "Unirme" con un clic. Seguir: interruptor con ojo. Copiar enlace: `navigator.clipboard.writeText(location.origin + '/cards/' + id)`.
  - Lector: todo en solo lectura; comentarista: además comentar (Task 11).

- [ ] **Step 1: Tests que fallan** — `markdown.test.js`: `textoMenciones('hola @[Ana Pérez](12) y @[Bo](34)')` → `{texto:'hola @Ana Pérez y @Bo', ids:['12','34']}`; `prepararMarkdown('<img src=x onerror=alert(1)>')` no contiene `<img`; `prepararMarkdown('@[<b>x</b>](5)')` produce `data-user-id="5"` y el nombre escapado. `borradores.test.js` (con un `localStorage` falso en `globalThis`): guardar/leer/borrar; uno de hace 8 días devuelve `null`; si `localStorage` tira, no rompe.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo XSS y borrador:** crear tarjetas con nombre, descripción y etiqueta = cada una de `<img src=x onerror="window.__xss=1">`, `<script>window.__xss=1</script>`, `[a](javascript:window.__xss=1)` y clic en el enlace; verificar `window.__xss === undefined` y cero violaciones de CSP. Escribir una descripción, cerrar la pestaña sin guardar, volver a la tarjeta → ofrece el borrador. Abrir `/cards/<id>` directo desde una pestaña nueva → abre tablero + tarjeta.
- [ ] **Step 6:** Commit `feat: detalle de tarjeta con descripción Markdown, etiquetas, miembros y fechas`.

### Task 10: Detalle de tarjeta II — checklists y campos personalizados

**Files:**
- Create: `pantallas/tarjeta/{checklists,campos}.js`, `test/js/campos.test.js`

**Interfaces:**
- Consumes: `POST /api/cards/:cardId/task-lists {position, name, showOnFrontOfCard}`, `PATCH/DELETE /api/task-lists/:id {name, position, showOnFrontOfCard, hideCompletedTasks}`, `POST /api/task-lists/:taskListId/tasks {position, name, isCompleted}`, `PATCH /api/tasks/:id {name, position, isCompleted, assigneeUserId, taskListId}`, `DELETE /api/tasks/:id`, `PATCH /api/x/tasks/:id {dueDate}`; campos: `POST /api/boards/:boardId/custom-field-groups`, `POST /api/cards/:cardId/custom-field-groups {name | baseCustomFieldGroupId, position}`, `POST /api/custom-field-groups/:id/custom-fields {position, name, showOnFrontOfCard}`, `PATCH/DELETE` de grupos y campos, `PATCH/DELETE /api/cards/:cardId/custom-field-values/customFieldGroupId::g[:]customFieldId::f {content}`, `PATCH /api/x/custom-fields/:id {type, options}`.
- Produces: checklists con barra de progreso (lima al 100 %), ítems con casilla, nombre editable, responsable (avatar; `assigneeUserId`), vencimiento (x), arrastre entre checklists de la misma tarjeta (Sortable), "ocultar hechos", "mostrar en el frente". `campos.js`: `export function valorAContenido(tipo, valor): string` y `contenidoAValor(tipo, contenido)` (puras: número con punto decimal, fecha ISO, casilla `'true'`/`'false'`, lista = texto de la opción), editor por tipo (`input type=number|datetime-local|checkbox`, `select`).

- [ ] **Step 1: Test que falla** — `campos.test.js`: `valorAContenido('numero', 1234.5) === '1234.5'`; `contenidoAValor('numero','abc') === null`; `valorAContenido('casilla', true) === 'true'`; `contenidoAValor('lista','Z', ['A','B'])` → `null` (opción que ya no existe se muestra como texto plano, no se pierde: el editor la muestra tachada).
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: checklists con responsable y vencimiento, y campos personalizados con tipo`.

### Task 11: Detalle de tarjeta III — adjuntos, comentarios con menciones y actividad

**Files:**
- Create: `pantallas/tarjeta/{adjuntos,comentarios,actividad}.js`, `test/js/actividad.test.js`

**Interfaces:**
- Consumes: `POST /api/cards/:cardId/attachments` (multipart: `type=file`, `file`, `name`; o JSON `{type:'link', url, name}`), `PATCH /api/attachments/:id {name}`, `DELETE /api/attachments/:id`, `PATCH /api/cards/:id {coverAttachmentId}`, descarga `/attachments/:id/download/:filename` y miniaturas; `GET /api/cards/:cardId/comments?beforeId=`, `POST /api/cards/:cardId/comments {text}`, `PATCH /api/comments/:id {text}`, `DELETE /api/comments/:id`; `GET /api/cards/:cardId/actions?beforeId=`.
- Produces: adjuntos — subir con botón, con arrastrar archivos sobre la tarjeta y con pegar imagen (Ctrl+V); barra de progreso (`subir`); error del servidor (tamaño/tipo) como aviso; imagen → "Usar como portada"/"Quitar portada"; vista previa de imágenes en un visor con flechas; enlaces con su dominio. Comentarios — editor de la Task 9 con `claveBorrador` (`comentario`), lista más nuevos arriba con "Cargar más", editar/borrar los propios (admin: todos), "(editado)". Actividad — `textoAccion(accion, estado, t): string` (pura, para `createCard`, `moveCard` con `fromList`/`toList`, `addMemberToCard`, `removeMemberFromCard`, `completeTask`, `uncompleteTask`; desconocida → texto genérico), interruptor "Mostrar detalles" que mezcla comentarios y acciones por fecha.

- [ ] **Step 1: Test que falla** — `actividad.test.js`: `textoAccion({type:'moveCard', data:{fromList:{name:'A'}, toList:{name:'B'}}}, …)` en `es` → `'movió esta tarjeta de A a B'`; en `en` → `'moved this card from A to B'`; tipo `'otraCosa'` no tira.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** subir una imagen pegándola y ponerla de portada (se ve en la mini); adjuntar un enlace; comentar con `@` a un miembro, editar y borrar; ver la actividad de un movimiento.
- [ ] **Step 6:** Commit `feat: adjuntos, comentarios con menciones y actividad`.

### Task 12: Acciones de tarjeta — copiar, mover, cronómetro, archivar

**Files:**
- Create: `pantallas/tarjeta/acciones.js`, `test/js/cronometro.test.js`

**Interfaces:**
- Consumes: `POST /api/cards/:id/duplicate {position, name}`, `PATCH /api/cards/:id {boardId, listId, position}` (otro tablero u otro espacio), `PATCH /api/cards/:id {stopwatch}`, `PATCH /api/cards/:id {listId: <archive>}`.
- Produces: `cronometro.js` dentro de `acciones.js`: `export function tiempoCronometro(stopwatch, ahora): number` (segundos: `total + (startedAt ? ahora - startedAt : 0)`), `iniciar(stopwatch, ahora)`, `pausar(stopwatch, ahora)`, `formatearDuracion(segundos): string` (`1:05:09`). Diálogo Copiar (nombre, destino espacio→tablero→lista→posición; duplica y si el destino es otro tablero, hace PATCH de `boardId`/`listId`/`position`; las etiquetas y miembros que no existen en el destino se avisan). Mover (mismo selector). Archivar (a la lista `archive`) con aviso "Deshacer" que vuelve a `prevListId`. Atajos en el detalle y sobre la mini enfocada: `c` archivar, `m` miembros, `l` etiquetas, `d` fechas, `espacio` unirme/salir, `s` seguir.

- [ ] **Step 1: Test que falla** — `cronometro.test.js`: `tiempoCronometro({startedAt:'2026-11-30T10:00:00.000Z', total:60}, new Date('2026-11-30T10:01:00Z')) === 120`; `pausar` deja `startedAt:null, total:120`; `formatearDuracion(3909) === '1:05:09'`.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: copiar, mover, cronómetro y archivar tarjetas`.

### Task 13: Archivo y papelera

**Files:**
- Create: `pantallas/tablero/archivo.js`

**Interfaces:**
- Consumes: `GET /api/lists/:listId/cards?before=&search=` de las listas `archive` y `trash`, `PATCH /api/cards/:id {listId, position}` (restaurar a `prevListId` si sigue activa; si no, pide lista), `PATCH /api/cards/:id {listId:<trash>}`, `DELETE /api/cards/:id`, `POST /api/lists/:id/clear` (vaciar papelera), `POST /api/x/lists/:id/restore`.
- Produces: panel lateral del tablero "Archivo" con pestañas Tarjetas / Listas / Papelera; buscador; "Cargar más" con `before`; restaurar, mandar a la papelera, borrar para siempre (confirmación con peligro). Vaciar papelera sólo para quien puede editar.

- [ ] **Step 1: Humo como test** (no hay lógica pura nueva): archivar 2 tarjetas y una lista, restaurar una tarjeta y la lista, mandar la otra a la papelera, vaciarla; recargar y comprobar cada estado. Lo mismo con el tablero en inglés.
- [ ] **Step 2:** Commit `feat: archivo y papelera de tarjetas y listas`.

### Task 14: Miembros, roles e invitaciones

**Files:**
- Create: `pantallas/tablero/miembros.js`

**Interfaces:**
- Consumes: `POST /api/boards/:boardId/board-memberships {userId, role, canComment}`, `PATCH /api/board-memberships/:id {role, canComment}`, `DELETE /api/board-memberships/:id`, `POST /api/projects/:projectId/project-managers {userId}`, `DELETE /api/project-managers/:id`, `GET /api/users` (admin/manager), `POST /api/x/invitations`, `PATCH /api/boards/:id {isSubscribed}`.
- Produces: diálogo "Compartir" del tablero: buscar persona existente o escribir un email (invita), rol Editor / Lector, "puede comentar" para lectores, quitar, salir del tablero. Pestaña Miembros del espacio: gerentes (agregar/quitar) y la lista de quién está en qué tablero. Botón "Seguir tablero".

- [ ] **Step 1: Humo:** invitar por email a `prueba+humo@intellihelp.tech` como Lector sin comentar; con un segundo usuario de prueba **existente** (pedir a Brian uno si no hay) entrar y verificar el Review Focus 4: no hay "Agregar tarjeta", no se puede arrastrar, `n`/`c`/`e` no hacen nada, el detalle no tiene editores ni caja de comentario. Pasarlo a "puede comentar" → aparece la caja de comentario en ≤ 5 s (refresco).
- [ ] **Step 2:** Commit `feat: miembros, roles e invitaciones`.

### Task 15: Menú del tablero, filtros y atajos de teclado

**Files:**
- Create: `pantallas/tablero/{menu_tablero,filtros_ui}.js`, `nucleo/filtros.js`, `test/js/filtros.test.js`

**Interfaces:**
- Produces:
  - `filtros.js`: `filtroDesdeQuery(query): Filtro`, `filtroAQuery(f): string`, `cumpleFiltro(estado, card, f, ahora, yoId): boolean`, `hayFiltro(f): boolean`. `Filtro = {texto: string, miembros: string[] ('yo' y 'ninguno' valen), etiquetas: string[] ('ninguna' vale), vence: ''|'sin'|'vencidas'|'hoy'|'semana'|'mes'|'hechas'|'no_hechas', modo: 'y'|'o'}`. Texto: sin acentos ni mayúsculas, busca en nombre y descripción. Entre grupos siempre Y; dentro de un grupo, `modo`.
  - `filtros_ui.js`: popover con los cuatro grupos, contador "n tarjetas coinciden", "Limpiar" (`x`); la URL se actualiza con `navegar(…, {reemplazar:true})`.
  - `menu_tablero.js`: panel lateral con: Actividad del tablero (`GET /api/boards/:boardId/actions`), Archivo (Task 13), Fondo (`selectorFondo`), Etiquetas, Campos personalizados del tablero, Ajustes (`alwaysDisplayCardCreator`, `expandTaskListsByDefault`, `displayCardAges` [Task 27 la explica], tipo de tarjeta por defecto), Seguir, Copiar tablero / Plantilla (Task 23), Automatización (Task 25), Exportar (Task 28), Borrar tablero (manager; confirma escribiendo el nombre).
  - Atajos (diálogo con `?`): `/` buscar, `f` filtros, `q` sólo mis tarjetas, `x` limpiar filtros, `n` nueva tarjeta en la lista enfocada (o la primera), `e` editar título de la tarjeta enfocada, `Enter` abrir, `Esc` cerrar, `j`/`k` o flechas recorrer tarjetas, `h`/`l` recorrer listas, `[` plegar lateral, `,`/`.` mover tarjeta, `c` `m` `l` `d` `s` `espacio` (Task 12), `t` cambiar tema, `g i` ir a Inicio.

- [ ] **Step 1: Test que falla** — `filtros.test.js`: `filtroAQuery(filtroDesdeQuery('miembros=yo,12&etiquetas=ninguna&vence=hoy&texto=café'))` ida y vuelta; `cumpleFiltro` con `texto:'cafe'` encuentra "Café con ITHOS"; `miembros:['ninguno']` sólo pasa tarjetas sin miembros; `vence:'hoy'` con TZ Argentina cuenta una que vence `2026-12-02T02:30:00.000Z` cuando `ahora` es 1/12 15:00 local; `modo:'o'` con dos etiquetas pasa tarjetas con cualquiera; `modo:'y'` sólo con ambas.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** filtrar por persona, etiqueta, "vencidas" y texto; copiar la URL a otra pestaña → mismo filtro; recorrer y abrir tarjetas sólo con teclado.
- [ ] **Step 6:** Commit `feat: filtros del tablero, menú y atajos de teclado`.

### Task 16: Búsqueda global

**Files:**
- Create: `nucleo/busqueda.js`, `pantallas/buscar.js`, `test/js/busqueda.test.js`, `test/js/fixtures/busqueda.json`

**Interfaces:**
- Consumes: `GET /api/search?q=` (ver "Contratos"; ajustar el fixture a la respuesta real del Plan 2 en el Step 0).
- Produces: `normalizarBusqueda(respuesta): {tarjetas: {card, board, list, proyecto}[], tableros, espacios, comentarios}`; buscador de la barra: con 2+ letras y 250 ms de pausa muestra un desplegable con los 5 primeros de cada grupo y "Ver todo" → `/buscar?q=`; flechas + Enter; `AbortController` cancela la consulta anterior. Página `/buscar` con los resultados completos y filtros por espacio/tablero.

- [ ] **Step 0:** leer la respuesta real de `/api/search` del Plan 2 y ajustar el fixture.
- [ ] **Step 1: Test que falla** — `busqueda.test.js`: `normalizarBusqueda(fixture)` agrupa y une cada tarjeta con su tablero y lista; un resultado de tablero sin datos en `included` no rompe (se descarta).
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: búsqueda global`.

### Task 17: Notificaciones y sus ajustes

**Files:**
- Create: `pantallas/notificaciones.js`, `test/js/notificaciones.test.js`
- Modify: la función del mailer del Plan 2 que encola el correo de una notificación (ver "Contratos"): si `x_preferencia.correo = 'nunca'` para el destinatario, no encola. Test PHP en `test/x_base_test.php`: `test_x_pref_correo_nunca`.

**Interfaces:**
- Consumes: `GET /api/notifications`, `PATCH /api/notifications/:id {isRead:true}`, `POST /api/notifications/read-all`, `PATCH /api/users/:id {subscribeToOwnCards, subscribeToCardWhenCommenting, turnOffRecentCardHighlighting}`, `PATCH /api/x/me/preferences {emailNotifications}`.
- Produces: `textoNotificacion(n, estado, t): {texto, enlace}` (pura: `moveCard`, `commentCard`, `addMemberToCard`, `mentionInComment`; enlace `/cards/:cardId`). Campana con contador (máx. "9+"), panel con no leídas, clic → abre la tarjeta y marca leída, "Marcar todas"; página `/notificaciones`. Consulta cada 30 s visible / 120 s oculta, y al instante cuando `/changes` trae algo de `notifications`. Ajustes (en Perfil): correo instantáneo / nunca, las dos casillas de Planka, y push (Task 29).

- [ ] **Step 1: Tests que fallan** — `notificaciones.test.js`: `mentionInComment` con `data.text = 'hola @[Ana](1)'` → texto con "te mencionó" y el comentario sin la marca `@[..](..)`; tipo desconocido → genérico con enlace a la tarjeta. PHP `test_x_pref_correo_nunca`: con preferencia `nunca`, comentar una tarjeta seguida no deja correo en la cola; con `instantaneo`, sí.
- [ ] **Step 2–4:** fallar → implementar → pasar (`bin/test-js.sh` y `bin/test.sh`).
- [ ] **Step 5:** Commit `feat: campana de notificaciones y preferencias de correo`.

### Task 18: Perfil, API key y administración

**Files:**
- Create: `pantallas/perfil.js`, `pantallas/admin.js`

**Interfaces:**
- Consumes: `PATCH /api/users/:id {name, phone, organization, language}`, `PATCH /api/users/:id/username {username}`, `POST /api/users/:id/avatar` (multipart `file`), `POST /api/users/:id/api-key` (respuesta `included.apiKey`), `GET /api/users`, `PATCH /api/users/:id {role, isDeactivated}`, `GET/POST/PATCH/DELETE /api/webhooks`.
- Produces: **Perfil** — avatar (subir, recortar cuadrado con `canvas` antes de subir), nombre, usuario, teléfono, organización, idioma, tema, notificaciones (Task 17), API key: "Generar" muestra la clave **una sola vez** con botón Copiar y el aviso "Al generar una nueva, la anterior deja de andar en todo lo que la use"; si ya hay una (`apiKeyPrefix`), el botón dice "Regenerar" y pide confirmar con peligro. El email no se edita (viene de ITHub). **Admin** (sólo `role = admin`) — usuarios (rol admin / dueño de proyectos / usuario, desactivar con confirmación, ver último ingreso si la API lo trae) y webhooks (URL, eventos, descripción, probar).

- [ ] **Step 1: Humo:** cambiar nombre y avatar → se ven en la barra y en las tarjetas; generar API key en el **usuario de prueba** (nunca en el de ITHOS) y usarla con `curl -H "X-API-Key: …" https://tareas-nuevo.intellihelp.tech/api/projects` → 200; regenerar → la vieja da 401. Un usuario no admin que entra a `/admin` ve "No encontrado".
- [ ] **Step 2:** Commit `feat: perfil, API key y administración`.

### Task 19: Celular y PWA instalable

**Files:**
- Create: `app/web/manifest.webmanifest`, `app/web/sw.js`, `assets/js/pwa/registro.js`, `assets/css/celular.css`, `assets/img/logo-maskable-512.png` (el logo de 512 sobre `#663399` con 20 % de margen), `test/js/sw.test.js`

**Interfaces:**
- `manifest.webmanifest`: `name:"Tareas IntelliHelp"`, `short_name:"Tareas"`, `lang:"es"`, `start_url:"/"`, `scope:"/"`, `display:"standalone"`, `theme_color:"#663399"`, `background_color:"#F0EBF5"`, íconos 192, 512 y maskable 512.
- `sw.js`: versión = `new URL(location).searchParams.get('v')`; `install` precachea el shell versionado (lista `PRECACHE` exportada para el test: CSS, `main.js`, núcleo, íconos, fuentes latin); `fetch`: `/assets/v/*` cache primero; navegación → red y, sin red, una página "Sin conexión" generada en el SW; `/api/*` y `/attachments/*` **nunca** se cachean; `activate` borra cachés de otras versiones. `registro.js`: `navigator.serviceWorker.register('/sw.js?v=<version>')`; aviso "Hay una versión nueva — Recargar" cuando cambia.
- Celular (< 768 px): lateral como cajón con velo; tablero de a una lista por pantalla (`scroll-snap-type: x mandatory`, lista de `85vw`); detalle de tarjeta a pantalla completa con encabezado fijo; menús como hoja inferior; `env(safe-area-inset-*)`; inputs de 16 px (sin zoom de iOS); `touch-action: manipulation`; `:hover` sólo bajo `@media (hover:hover)`.

- [ ] **Step 1: Test que falla** — `sw.test.js`: importando `sw.js` con un `self` falso, `debeCachear(new Request('/api/projects'))` es `false`, `/attachments/1/download/a.png` → `false`, `/assets/v/abc/js/main.js` → `true`; todos los paths de `PRECACHE` existen en `app/web/assets/` (quitando `/assets/v/<v>`).
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo** a 390×844 con agent-browser: abrir cajón, cambiar de tablero, deslizar listas, toque largo para arrastrar, abrir y cerrar una tarjeta, sin scroll horizontal de página (`document.documentElement.scrollWidth <= innerWidth`); Lighthouse PWA/accesibilidad con el MCP chrome-devtools: accesibilidad ≥ 95 e instalable.
- [ ] **Step 6:** Commit `feat: versión para celular y PWA instalable`.

### Task 20: Cierre de la fase 1 en pruebas

**Files:** ninguno nuevo (arreglos que aparezcan, cada uno con su test).

- [ ] **Step 1:** `bin/test.sh` y `bin/test-js.sh` en verde.
- [ ] **Step 2:** `python bin/deploy.py app --pruebas`, `migrar --pruebas`, `check --pruebas`, `test --pruebas`: todo sin errores.
- [ ] **Step 3: Humo completo** con agent-browser en `ZZ-HUMO`, en claro y oscuro, español e inglés, 1280 y 390 px: el recorrido de las Tasks 4–19 seguido, más `python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech` (ITHOS sigue igual). Revisar consola (cero errores, cero CSP) y red (ningún pedido fuera del dominio).
- [ ] **Step 4:** Recorrido sólo con teclado de: crear tablero → lista → tarjeta → etiqueta → vencimiento → mover a otra lista → archivar. Lighthouse accesibilidad ≥ 95 en Inicio, tablero y detalle.
- [ ] **Step 5:** Borrar `ZZ-HUMO`. Cada arreglo va en su propio commit `fix: …`; si no hubo arreglos, esta task no commitea.

---

## Fase 2

### Task 21: Vistas Calendario y Tabla

**Files:**
- Create: `pantallas/vistas/{calendario,tabla}.js`, `assets/css/vistas.css`, `test/js/vistas.test.js`

**Interfaces:**
- Produces: `diasDelMes(anio, mes, primerDia: 0|1): Date[]` (42 días, semana desde el lunes en `es`, domingo en `en`), `tarjetasPorDia(estado, boardId, desde, hasta, filtro): Map<'YYYY-MM-DD', Card[]>` (por vencimiento; una tarjeta con inicio y vencimiento ocupa todos los días del medio con `{inicio, fin}` para dibujarla como barra), `filasTabla(estado, boardIds, filtro, orden: {campo, dir}): Fila[]` (columnas: tarjeta, lista, tablero, etiquetas, miembros, inicio, vencimiento, hecho, checklist).
- Calendario: mes y semana; arrastrar una tarjeta a otro día cambia `dueDate` conservando la hora (o 12:00 si no tenía); crear tarjeta desde un día (pide lista). Tabla: ordenar por columna, edición en la celda de etiquetas/miembros/fechas, enlaza al detalle; en el espacio (`/projects/:id?vista=tabla`) junta todos los tableros del espacio (carga cada `GET /api/boards/:id` con límite de 4 en paralelo).
- Selector de vista del tablero: Tablero / Calendario / Tabla / Panel / Cronograma, guardado en `?vista=` y recordado por tablero en `localStorage`.

- [ ] **Step 1: Test que falla** — `vistas.test.js`: `diasDelMes(2026, 11, 1)[0]` es lunes 30/11/2026 y tiene 42 días; una tarjeta con inicio 1/12 y vencimiento 3/12 aparece en 3 días; `filasTabla` ordenada por vencimiento asc deja las sin fecha al final.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: vistas calendario y tabla`.

### Task 22: Vistas Panel y Cronograma

**Files:**
- Create: `pantallas/vistas/{panel,cronograma}.js`, `test/js/panel.test.js`

**Interfaces:**
- Produces: `datosPanel(estado, boardId, filtro, ahora): {porLista, porMiembro, porEtiqueta, porVencimiento: {hecho, vencido, pronto, futuro, sin}}` (cada uno `{etiqueta, valor, color}[]`); `barrasCronograma(estado, boardId, filtro, {agrupar:'lista'|'miembro', desde, hasta}): {grupo, barras: {cardId, inicio, fin, color}[]}[]` (sin inicio: barra de un día en el vencimiento; sin vencimiento: no aparece y se cuenta en "sin fechas").
- Panel: Chart.js cargado con `<script src>` dinámico sólo en esta vista; 4 gráficos (barras por lista, por miembro, por etiqueta; anillo por vencimiento) con colores de los tokens y etiquetas en texto, leyendas legibles en oscuro; cada gráfico tiene al lado la tabla con los números (accesible). Cronograma: SVG propio, escala día/semana/mes, hoy marcado con línea lima, arrastrar la barra mueve las dos fechas, estirar el borde cambia una.

- [ ] **Step 1: Test que falla** — `panel.test.js`: con el fixture, `porVencimiento` suma 6 (todas); `porMiembro` incluye "Sin asignar"; `barrasCronograma` agrupado por lista devuelve un grupo por lista visible con barras ordenadas por inicio.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** las 5 vistas del tablero `ZZ-HUMO` en claro/oscuro sin errores; mover una barra del cronograma cambia la fecha en el calendario.
- [ ] **Step 6:** Commit `feat: vistas panel y cronograma`.

### Task 23: Plantillas y copia de tableros

**Files:**
- Create: `app/web/app/x/plantillas.php`, `test/x_fase2_test.php` (primeros tests)
- Modify: `app/web/app/rutas.php`, `pantallas/inicio.js`, `pantallas/tablero/{lista,menu_tablero}.js`

**Interfaces:**
- `POST /api/x/boards/:id/copy {projectId, name, includeCards: bool, asTemplate?: bool}` → `{item: board}` (forma de Planka). Copia en una transacción: tablero, listas (las archivadas no), etiquetas, grupos y campos del tablero, `x_tablero` (fondo) y, con `includeCards`, tarjetas activas con descripción, etiquetas, checklists y tareas (sin hechos), campos y sus valores, `x_tarjeta`/`x_tarea`; **no** copia comentarios, adjuntos, actividad ni miembros (salvo el que copia, como editor). Permiso: ver el origen y ser manager del proyecto destino (o admin). Registra `reset` en `/changes` del tablero nuevo.
- `GET /api/x/templates/boards` → `{items: board[], included:{projects, xBoards}}` (tableros con `isTemplate` que el usuario ve).
- UI: en Crear tablero, pestaña "Desde plantilla"; en el menú del tablero "Copiar tablero" y "Convertir en plantilla" (`PATCH /api/x/boards/:id {isTemplate}`); un tablero plantilla muestra una franja "Plantilla — Crear tablero desde aquí". Tarjetas plantilla: "Convertir en plantilla" en el detalle (`PATCH /api/x/cards/:id {isTemplate:true}`), se ven con insignia, y en "Agregar tarjeta" de cada lista un botón "Desde plantilla" que hace `duplicate` + `PATCH {listId, position, name}` + `PATCH /api/x/cards/:id {isTemplate:false}`.

- [ ] **Step 1: Tests que fallan** — `test_x_copiar_tablero`: con 2 listas (una archivada), 3 tarjetas con checklist y un comentario → el nuevo tiene 1 lista, 3 tarjetas, las tareas en `isCompleted=0`, 0 comentarios, ids nuevos y mayores que los del origen; `test_x_copiar_sin_tarjetas`; `test_x_copiar_sin_permiso_destino` → 403.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: plantillas de tablero y tarjeta, y copia de tableros`.

### Task 24: Automatización — servidor

**Files:**
- Create: `app/db/migraciones/002_x_automatizacion.sql`, `app/web/app/x/automatizacion/{modelo,motor,acciones,api,cron}.php`, `app/web/app/x/cron_x.php`, `test/x_automatizacion_test.php`
- Modify: `app/web/app/acciones.php` (`registrar_accion()` también llama a `x_evento()`), los handlers que `rutas.php` registra para `POST /api/lists/:listId/cards`, `PATCH /api/cards/:id`, `POST /api/cards/:cardId/card-labels`, `POST /api/cards/:cardId/card-memberships`, `POST /api/cards/:cardId/comments`, `PATCH /api/tasks/:id` (una línea `x_evento(...)` cada uno), `bin/cron.php` del Plan 2 (`require` de `app/web/app/x/cron_x.php` y `cron_x(new DateTimeImmutable('now', new DateTimeZone('UTC')))`), `app/web/index.php` (al final, `x_procesar_al_terminar()`)

**Tablas:** `x_regla(id BIGINT UNSIGNED PK [nuevo_id], board_id→board, tipo ENUM('regla','boton_tarjeta','boton_tablero','programado','vencimiento'), nombre VARCHAR(200), disparador JSON, acciones JSON, activa TINYINT(1) DEFAULT 1, creador_user_id→user_account, ultima_corrida_at DATETIME(3) NULL, created_at, updated_at)` · `x_evento(id BIGINT AUTO_INCREMENT PK, tipo VARCHAR(40), board_id, card_id NULL, datos JSON, actor_user_id, profundidad TINYINT NOT NULL DEFAULT 0, procesado_at DATETIME(3) NULL, created_at, INDEX(procesado_at, id))` · `x_regla_ejecucion(id AUTO_INCREMENT, regla_id→x_regla, card_id NULL, evento_id NULL, clave VARCHAR(64) NULL, estado ENUM('ok','error','omitida'), detalle VARCHAR(500), created_at, UNIQUE(regla_id, card_id, clave))`.

**Modelo (JSON):**
- Eventos (`x_evento.tipo`): `tarjeta_creada {listId}`, `tarjeta_movida {fromListId, toListId}`, `etiqueta_agregada {labelId}`, `miembro_agregado {userId}`, `comentario {texto}`, `vencimiento_hecho {valor}`, `checklist_completa {taskListId}`.
- Disparador de `regla`: `{"evento": <tipo>, "listId"?, "labelId"?, "userId"?: id|"@actor", "contiene"?: texto, "porMi"?: bool}`. `programado`: `{"frecuencia": "diaria"|"semanal"|"mensual", "hora": "HH:MM", "dias"?: [1..7] (semanal), "dia"?: 1..31 (mensual; 31 = último día)}` en `America/Argentina/Buenos_Aires`. `vencimiento`: `{"cuando": "antes"|"despues", "cantidad": int, "unidad": "horas"|"dias", "listId"?}`. Botones: `{}` (más `"icono"`).
- Acciones (array, máx. 10, en orden): `mover {listId, arriba: bool}`, `archivar`, `marcar_hecho {valor}`, `fijar_vencimiento {dias, hora}`, `quitar_vencimiento`, `agregar_etiqueta {labelId}`, `quitar_etiqueta {labelId}`, `agregar_miembro {userId|"@actor"}`, `quitar_miembro {userId|"@actor"}`, `comentar {texto}` (`{tarjeta}`, `{actor}`, `{fecha}`), `agregar_checklist {nombre, items: string[]}`, `crear_tarjeta {listId, nombre}` (programado/botón de tablero), `ordenar_lista {listId, fieldName, order}`, `seguir`.

**Interfaces:**
- `x_evento(string $tipo, string $boardId, ?string $cardId, array $datos, string $actorId): void` — no inserta si `$GLOBALS['_profundidad_x'] >= 3`; la profundidad del evento = la actual.
- `automatizacion_procesar(int $limite = 50): int` — toma eventos sin procesar, busca reglas activas del tablero cuyo disparador calza (`regla_calza(array $regla, array $evento): bool`, pura), ejecuta `ejecutar_acciones(array $regla, ?string $cardId, array $contexto): array` con `$GLOBALS['_profundidad_x'] = evento.profundidad + 1`, anota `x_regla_ejecucion`, marca `procesado_at`.
- `ejecutar_acciones()` traduce cada acción a `api_interna()` como el creador de la regla (si ya no puede editar el tablero, `estado='error'`, detalle "El creador de la regla ya no tiene permiso" y la regla se desactiva).
- `x_procesar_al_terminar(): void` — si hubo eventos en el request: `fastcgi_finish_request()` o `litespeed_finish_request()` si existen, después `automatizacion_procesar(20)`.
- `cron_x(DateTimeImmutable $ahoraUtc): array<string,int>` — corre cada tarea de fase 2 en su try/catch con `error_log` y devuelve los conteos; en esta task sólo `automatizacion_cron`; las Tasks 26 y 29 le suman `correo_tablero_leer` y `push_enviar_pendientes`.
- `automatizacion_cron(DateTimeImmutable $ahoraUtc): array` — eventos pendientes; programadas que tocan (`toca_programado(array $disparador, ?DateTimeImmutable $ultima, DateTimeImmutable $ahora): bool`, pura); vencimientos (`clave` = `dueDate` ISO, una vez por tarjeta y fecha).
- API: `GET /api/x/boards/:id/rules` → `{items}` · `POST /api/x/boards/:id/rules {tipo, nombre, disparador, acciones}` · `PATCH /api/x/rules/:id {nombre?, disparador?, acciones?, activa?}` · `DELETE /api/x/rules/:id` · `POST /api/x/rules/:id/run {cardId?}` (botones; corre al toque y devuelve `{item: ejecucion}`) · `GET /api/x/rules/:id/runs?limit=50`. Crear/editar: editor del tablero. Validación estricta del JSON contra el modelo (ids que pertenecen al tablero).

- [ ] **Step 1: Tests que fallan:**
  - `test_regla_mover_a_hecho`: regla "cuando entra en Hecho → marcar_hecho + comentar" → `PATCH /api/cards/:id {listId:Hecho}` por `fx_llamar` + `automatizacion_procesar()` → `is_due_completed=1` y un comentario nuevo.
  - `test_regla_bucle_corta`: A: entra en X → mover a Y; B: entra en Y → mover a X. Después de procesar todo, hay exactamente 3 movimientos y una ejecución `omitida` o ningún evento nuevo con `profundidad >= 3`; el proceso termina.
  - `test_regla_creador_sin_permiso`: al creador le sacan la membresía → `estado='error'` y `activa=0`.
  - `test_boton_tarjeta`: `POST /api/x/rules/:id/run {cardId}` agrega la etiqueta.
  - `test_programado`: `toca_programado({frecuencia:'semanal', hora:'09:00', dias:[1]}, ultima: lunes pasado 09:00, ahora: lunes 09:00:30 ART)` → `true`; a las 08:59 → `false`; ya corrida hoy → `false`; mensual `dia:31` en febrero → corre el 28.
  - `test_vencimiento_una_vez`: regla "1 día antes" corre una vez; correr el cron otra vez no repite; si cambia `dueDate`, vuelve a correr.
  - `test_regla_json_invalido`: `listId` de otro tablero → 400.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: motor de automatización (reglas, botones, programados y vencimientos)`.

### Task 25: Automatización — interfaz

**Files:**
- Create: `pantallas/automatizacion/{reglas,editor_regla,botones}.js`, `test/js/editor_regla.test.js`

**Interfaces:**
- Produces: `fraseRegla(regla, estado, t): string` (pura: "Cuando una tarjeta entra en «Hecho», marcarla como hecha y comentar «…»"); `reglaValida(regla): string[]` (pura; errores con clave de `t()`). Panel "Automatización" del menú del tablero con pestañas Reglas / Botones de tarjeta / Botón de tablero / Programados / Por vencimiento; editor armado por frases (selects encadenados: disparador → condiciones → acciones agregables y reordenables), vista previa de la frase, activar/desactivar, historial de ejecuciones con errores. Botones de tarjeta aparecen en la columna de acciones del detalle; los de tablero, en el encabezado.

- [ ] **Step 1: Test que falla** — `editor_regla.test.js`: `fraseRegla` en `es` y `en` para una regla de cada tipo; `reglaValida` sin acciones → `['regla.error.sinAcciones']`; programado semanal sin días → error.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** crear la regla "entra en Hecho → marcar hecho" y arrastrar una tarjeta a Hecho → en ≤ 5 s aparece hecha (llega por `/changes`); crear un botón de tarjeta "Urgente" (etiqueta + miembro yo) y usarlo.
- [ ] **Step 6:** Commit `feat: editor de automatizaciones y botones`.

### Task 26: Correo a tablero

**Files:**
- Create: `app/db/migraciones/003_x_correo.sql` (`x_cursor(nombre VARCHAR(40) PK, valor VARCHAR(64))` y `ALTER TABLE x_tablero ADD correo_lista_id BIGINT UNSIGNED NULL`), `app/web/app/x/{imap,correo_tablero}.php`, `test/x_correo_tablero_test.php`, `test/casos/correo_*.eml` (texto plano, HTML con imagen, con adjunto PDF, con respuesta citada, con remitente ajeno)
- Modify: `app/web/app/x/cron_x.php` (suma `correo_tablero_leer`), `app/server-config/config.example.php` (`imap` = `{host:'imap.gmail.com', port:993, usuario:'ithos@intellihelp.tech', clave:''}`, la clave es la misma contraseña de aplicación), `app/web/app/x/tableros.php` (`PATCH /api/x/boards/:id {emailEnabled}` genera/borra `correo_token`; `POST /api/x/boards/:id/email/regenerate`), `pantallas/tablero/menu_tablero.js` (sección "Correo a este tablero": dirección, copiar, lista destino, regenerar)

**Interfaces:**
- `x/imap.php`: el cliente por sockets de `CMR/app/web/app/imap.php` (`imap_conectar`, `imap_cmd`, `mime_partes`, `mensaje_partir_cita`, `texto_a_utf8`…) portado con prefijo `ximap_` para no chocar con la extensión `imap` de PHP.
- `correo_tablero_procesar(array $mensaje): ?string` (pura respecto de IMAP: recibe `{para, de, asunto, texto, html, adjuntos:[{nombre, tipo, datos}]}`; devuelve el id de la tarjeta creada o `null`). Destino: el token sale del `+t<token>` de `para` (o `Delivered-To`); el remitente tiene que ser un usuario con membresía `editor` en ese tablero; si no, se ignora (sin respuesta, para no rebotar spam). Tarjeta: nombre = asunto (o "(sin asunto)"), descripción = texto sin la cita, en la primera lista `active` (o la elegida en `x_tablero.correo_lista_id`), creada con `api_interna()` como el remitente, adjuntos ≤ el límite de la API.
- `correo_tablero_leer(): int` — `UID SEARCH UNSEEN TO "+t"` en INBOX, procesa, `UID STORE +FLAGS (\Seen)`, guarda el último UID en `x_cursor('imap_uid')`. Si falta la config `imap`, no hace nada.

- [ ] **Step 0 (pedir confirmación a Brian):** que la cuenta `ithos@intellihelp.tech` tenga IMAP habilitado y que la contraseña de aplicación actual sirva para IMAP; cargar `imap` en `tareas-pruebas.php`.
- [ ] **Step 1: Tests que fallan:** `test_correo_crea_tarjeta` (eml de texto plano de un editor → 1 tarjeta con asunto y cuerpo); `test_correo_quita_cita`; `test_correo_adjunto` (PDF queda como adjunto); `test_correo_remitente_ajeno` (no crea nada); `test_correo_token_invalido`; `test_correo_lector_no_crea` (remitente `viewer` → nada).
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** activar en `ZZ-HUMO`, mandar un mail desde la cuenta de Brian a la dirección mostrada, correr `python bin/deploy.py run "php bin/cron.php" --pruebas` → aparece la tarjeta.
- [ ] **Step 6:** Commit `feat: correo a tablero por IMAP`.

### Task 27: Votos, tarjetas espejo, ítem a tarjeta y envejecimiento

**Files:**
- Create: `app/db/migraciones/004_x_votos_espejos.sql`, `app/web/app/x/{votos,espejos}.php`, tests en `test/x_fase2_test.php`, `test/js/espejos.test.js`
- Modify: `pantallas/tablero/{lista,tarjeta_mini,menu_tablero}.js`, `pantallas/tarjeta/{checklists,acciones}.js`

**Tablas:** `x_voto(card_id→card, user_id→user_account, created_at, PK(card_id,user_id))` · `x_espejo(id BIGINT UNSIGNED PK, card_id→card (origen), board_id→board, list_id→list, posicion DOUBLE, creador_user_id, created_at)`.

**Interfaces:**
- `POST /api/x/cards/:id/vote` · `DELETE /api/x/cards/:id/vote` → `{item: {cardId, userId}}`; 403 si el tablero tiene `voting:'disabled'`; votar requiere ver (los lectores también votan, como en Trello). Extras: `votes`.
- `POST /api/x/cards/:id/mirrors {boardId, listId, position}` → `{item: mirror}` (ver el origen y editar el destino) · `PATCH /api/x/mirrors/:id {listId, position}` · `DELETE /api/x/mirrors/:id`. Extras `mirrors`: `{id, cardId, boardId, listId, position, source: {card, labels, users, boardName, listName}|null}` (`source:null` si el usuario no ve el origen: se muestra "Tarjeta espejo sin acceso").
- UI: votos — botón con contador en el detalle y la mini, lista de quién votó; ajuste del tablero. Espejos — "Crear espejo en…" en Acciones; la mini lleva un ícono de espejo y abre la tarjeta original (`/cards/:cardId`); se arrastra como cualquier tarjeta (PATCH del espejo); se refresca con `GET /api/x/boards/:id` cada 60 s. Ítem → tarjeta: en el menú del ítem, "Convertir en tarjeta" (lista destino) según la decisión 8; el ítem enlazado muestra el nombre de la tarjeta y su lista, y su casilla sigue el `isDueCompleted` de esa tarjeta. Envejecimiento: casilla "Envejecer tarjetas sin actividad" en Ajustes del tablero (`displayCardAges`) con la explicación de los 3 niveles.
- `ordenarConEspejos(tarjetas, espejos): Item[]` (pura: mezcla por `position`).

- [ ] **Step 1: Tests que fallan:** PHP `test_x_votar` (idempotente; 403 desactivado), `test_x_espejo_sin_acceso` (`source:null`), `test_x_espejo_cascada` (borrar la card origen borra el espejo). JS `espejos.test.js`: `ordenarConEspejos` intercala por posición.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5:** Commit `feat: votos, tarjetas espejo, ítem a tarjeta y envejecimiento`.

### Task 28: Exportar e importar

**Files:**
- Create: `app/web/app/x/exportar.php`, `test/x_exportar_test.php`
- Modify: `pantallas/tablero/menu_tablero.js`, `pantallas/inicio.js` (Crear tablero → pestaña "Importar de Trello")

**Interfaces:**
- `GET /api/x/boards/:id/export?format=json` → descarga `Content-Disposition: attachment; filename="<tablero>-AAAA-MM-DD.json"`: `{formato:"tareas-intellihelp/1", exportadoAt, board, included: <todo lo de GET /api/boards/:id> + archivadas y papelera + comments + actions + x extras}` (adjuntos sólo metadatos y URL).
- `GET /api/x/boards/:id/export?format=csv` → UTF-8 con BOM, separador `;` (Excel en español), columnas: `ID;Tarjeta;Lista;Etiquetas;Miembros;Inicio;Vencimiento;Hecho;Checklist;Descripción;Creada;Actualizada;URL`. Celdas que empiezan con `= + - @` se prefijan con `'` (inyección de fórmulas).
- Importar: diálogo que sube el `.json` exportado de Trello a `POST /api/projects/:projectId/boards` (multipart `name`, `position`, `importType=trello`, `importFile`) y muestra el resultado o el error de Planka (`E_INVALID_IMPORT_FILE`). Decisión 10 si la ruta no existe.

- [ ] **Step 1: Tests que fallan:** `test_export_json_completo` (incluye tarjetas archivadas y comentarios; sin `api_key_hash` ni `password` de usuarios); `test_export_csv_formula` (nombre `=HYPERLINK(...)` sale como `'=HYPERLINK(...)`); `test_export_sin_acceso` → 404.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5: Humo:** importar un JSON real chico de Trello (pedir uno a Brian o armar uno de prueba) y ver listas, tarjetas, etiquetas y checklists.
- [ ] **Step 6:** Commit `feat: exportar JSON/CSV e importar de Trello`.

### Task 29: Notificaciones push

**Files:**
- Create: `app/db/migraciones/005_x_push.sql`, `app/web/app/x/{webpush,push}.php`, `bin/generar_vapid.php`, `assets/js/pwa/push.js`, `test/x_webpush_test.php`
- Modify: `app/web/sw.js` (`push` y `notificationclick`), `app/web/app/x/cron_x.php` (suma `push_enviar_pendientes`), `pantallas/perfil.js`, `app/server-config/config.example.php` (`push` = `{publica:'', privada_pem:'', sujeto:'mailto:sistemas@intellihelp.tech'}`), `pages/app.php` (`vapidPublica` en el arranque)

**Tabla:** `x_push(id AUTO_INCREMENT, user_id→user_account, endpoint VARCHAR(500) UNIQUE, p256dh VARCHAR(100), auth VARCHAR(50), created_at, ultimo_error VARCHAR(255) NULL)`.

**Interfaces:**
- `webpush_cifrar(string $payload, string $p256dhB64u, string $authB64u, ?string $privEfimeraPem = null, ?string $sal = null): string` — cuerpo `aes128gcm` de RFC 8291 (ECDH P-256 con `openssl_pkey_derive`, HKDF-SHA256 con `hash_hkdf`, AES-128-GCM con `openssl_encrypt`); los dos últimos parámetros sólo para el test.
- `webpush_vapid(string $endpoint, array $cfg, int $ahora): string` — cabecera `Authorization: vapid t=<JWT ES256>, k=<pública>` (firma DER de `openssl_sign` convertida a R||S de 64 bytes; `aud` = origen del endpoint; `exp` = ahora + 12 h).
- `push_enviar(array $sub, array $mensaje): int` (status HTTP; 404/410 borran la suscripción).
- `push_enviar_pendientes(): int` — notificaciones de Planka nuevas desde `x_cursor('push_notif')` → a las suscripciones del usuario, con `{titulo, cuerpo, url:'/cards/:cardId'}` (texto como `textoNotificacion` pero en PHP, en el idioma del usuario, sin datos de más: sólo nombre de tarjeta y de quien la hizo).
- `GET /api/x/push/key` → `{item:{publicKey}}` · `POST /api/x/push/subscriptions {endpoint, keys:{p256dh, auth}}` · `DELETE /api/x/push/subscriptions {endpoint}`.
- `push.js`: `activarPush()` (pide permiso sólo al tocar el interruptor, nunca solo), `desactivarPush()`.

- [ ] **Step 1: Tests que fallan:** `test_webpush_rfc8291`: con el vector del Apéndice A de RFC 8291 (clave del receptor, `auth`, sal y clave efímera del ejemplo) el cuerpo cifrado es byte a byte el del RFC; `test_vapid_jwt`: el JWT tiene `alg ES256`, `aud` correcto, y verifica con la pública (`openssl_verify` tras pasar R||S a DER); `test_push_410_borra`: con un `push_http` falso que devuelve 410, la suscripción desaparece; `test_push_cursor`: una notificación se manda una sola vez.
- [ ] **Step 2–4:** fallar → implementar → pasar.
- [ ] **Step 5 (pedir confirmación a Brian):** `php bin/generar_vapid.php` genera el par; se carga en `tareas-pruebas.php` y en el repo `-claves` (nunca en este). Humo: activar push en Chrome (agent-browser con ventana) y comentar desde otra sesión → llega la notificación y el clic abre la tarjeta.
- [ ] **Step 6:** Commit `feat: notificaciones push del navegador`.

### Task 30: Despliegue final a pruebas y humo completo

**Files:** ninguno nuevo (arreglos con su test).

- [ ] **Step 1:** `bin/test.sh` y `bin/test-js.sh` en verde.
- [ ] **Step 2:** `python bin/deploy.py app --pruebas`, `python bin/deploy.py migrar --pruebas`, `python bin/deploy.py check --pruebas`, `python bin/deploy.py test --pruebas`: sin errores. Verificar con `curl -I` que `/assets/v/<v>/css/tokens.css` responde `Cache-Control: public, max-age=31536000, immutable` y `Content-Type: text/css`, que una `.woff2` sale `font/woff2` y `/manifest.webmanifest` `application/manifest+json`.
- [ ] **Step 3:** Confirmar que el cron del hosting corre `bin/cron.php` cada minuto (Plan 2) y que en su salida aparecen los conteos de `cron_x`.
- [ ] **Step 4: Humo completo** con agent-browser (como la Task 20) más: las 5 vistas, una plantilla, una regla y un botón, un programado de prueba a la hora siguiente, correo a tablero, votos y un espejo entre dos tableros, exportar CSV y abrirlo, importar de Trello, push. Y `python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech` otra vez: ITHOS no nota nada.
- [ ] **Step 5:** Borrar `ZZ-HUMO` y lo creado por el humo. Avisar a Brian que está listo para la revisión visual con el equipo (§7 paso 2 del spec). Commit de arreglos si los hubo.
