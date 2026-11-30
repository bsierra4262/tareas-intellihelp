# Plan 4 — Día del cambio (Planka → Tareas IntelliHelp) — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que `https://tareas.intellihelp.tech` pase a ser Tareas IntelliHelp en Hostinger, con los datos de Planka al día, sin que el equipo ni ITHOS noten el cambio, y con una vuelta atrás probada para esa misma noche.

**Architecture:** Se arma una instalación de producción nueva en el hosting web (sitio `tareas.intellihelp.tech`, carpeta `public_html/tareas`, base y config propias) con el export del 30/11 ya migrado. La noche del cambio se congela Planka, se apunta el registro A público a Hostinger, Brian saca la entrada de la VPN que lo pisa, y un script nuevo (`bin/comparar_planka.py`) compara Planka vivo (solo lectura, por su API con la clave de ITHOS) con lo migrado y pasa lo que cambió después del export por nuestra propia API. Planka no se toca: si algo falla esa noche, se vuelven los dos DNS y listo.

**Tech Stack:** Python 3.12 solo con la biblioteca estándar (`urllib`/`http.client`, `ssl`, `unittest`) para el script; `bin/deploy.py` (paramiko) para el hosting; MCP de Hostinger (DNS y hosting) para la zona, la base, el sitio y el cron.

**Spec:** `docs/superpowers/specs/2026-11-30-tareas-intellihelp-design.md` (§7 migración y vuelta atrás, §8 calidad). Operación: `README.md` § Operación.

## Quién hace qué

Cada paso lleva una marca:

- **[Agente]** lo hace el agente solo.
- **[OK de Brian]** lo hace el agente, pero **solo después de que Brian diga "dale" en ese momento** (no vale un permiso anterior). Son los pasos hacia afuera o que no se deshacen solos: cambios de DNS, deploy y config de producción, cambios en ITHub, mails reales.
- **[Brian]** lo hace Brian (el agente no tiene acceso): la VPN, el VPS de ITHOS, el servidor de la oficina, avisar al equipo, entrar por ITHub.

Si un paso **[OK de Brian]** no recibe el OK, se frena ahí y se pregunta; no se busca otro camino.

## Datos fijos

| Qué | Valor |
|---|---|
| Fuente de datos | `Documentacion-DC/03-Base-de-datos/planka.sql`, `Documentacion-DC/04-Adjuntos-y-datos/data`, `Documentacion-DC/03-Base-de-datos/tablas-y-filas.txt` (export del 30/11; Brian: "está todo al día") |
| Hora del export (corte) | `2026-11-30T03:39:00Z` (fecha de `planka.sql`: 30/11 00:39 hora de Buenos Aires) |
| Registro A público hoy | `tareas` → `152.171.145.3` (servidor de la oficina, Planka en Docker) |
| Entrada de la VPN hoy | `tareas.intellihelp.tech` → `100.64.0.3` (pisa al DNS público para quien está conectado) |
| Sitio de producción | `tareas.intellihelp.tech`, webroot `/home/u566451014/domains/intellihelp.tech/public_html/tareas` |
| Base de producción | `u566451014_tareas_pd` (usuario con el mismo nombre; si Hostinger pide otro, se anota en `DESTINOS` de `deploy.py`) |
| Config de producción | local `app/server-config/tareas-produccion.php` (ignorada por git) → servidor `~/tareas_config/tareas.php` (600) |
| Datos y backups | `~/tareas_datos/produccion`, `~/tareas_backups/tareas` |
| Cron de producción | `* * * * * php /home/u566451014/tareas_bin/produccion/cron.php --app /home/u566451014/domains/intellihelp.tech/public_html/tareas/app` |
| Log del cron | `~/tareas_logs/cron-produccion-AAAA-MM.log` |
| Pruebas (queda como está) | `https://tareas-nuevo.intellihelp.tech`, base `u566451014_tareas_pr`, cron uid `Zowfhho98h`, `~/tareas_config/tareas-nuevo.php` |
| Carpeta de la noche (fuera del repo) | `C:\Users\bsierra\Desktop\Desarrollos\TRELLO\dia-del-cambio\` — `notas.md`, `zona-antes.json`, informes del comparador. Nada de esto va al repo (tiene nombres de personas). |

## Global Constraints

- **Planka no se modifica nunca** desde este plan: a Planka solo se le hacen `GET`, con la clave de ITHOS. No se apaga ni se borra nada hasta la Task 7 (dos semanas estables), y eso lo hace Brian.
- **Sin SSH al servidor de la oficina.** La única fuente de datos es el export del 30/11; lo posterior se trae por la API (Task 1).
- **ITHOS no se toca**: ni código, ni `clientes.json`, ni su `docker-compose.yml`. Misma URL, misma API key, mismos IDs.
- **Secretos**: nunca se imprimen (ni la API key, ni contraseñas de base, ni el `client_secret`, ni la clave de aplicación de Google), nunca van al repo público. La config de producción vive en `~/tareas_config/tareas.php` (600) y en el repo privado `tareas-intellihelp-claves` (`servidor/tareas_config/tareas-produccion.php`). Las contraseñas nuevas se generan con `secrets.token_urlsafe(32)` y se escriben directo al archivo, sin mostrarlas. **No abrir `Documentacion-DC/02-Configuracion`.**
- **CDN de Hostinger apagado** para el sitio (README § CDN): si no, el bloqueo por IP bloquea a todos juntos.
- **DNS**: el registro `tareas` se cambia **reemplazando** el que existe (en la API de Hostinger, `overwrite: true` sobre nombre `tareas` y tipo `A`), nunca agregando otro A al lado (dos A = la mitad de la gente va a cada servidor). Después de cada cambio se compara la zona entera con `zona-antes.json`: solo puede haber cambiado ese registro.
- Commits chicos; `git add` solo de los archivos de la task; push solo si Brian lo pide. Mensajes en español como los anteriores, con `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Comandos: PHP `bin/test.sh`; Python `python -m unittest discover -s test/py -v`; deploy `python bin/deploy.py <cmd> --produccion` (o `--pruebas`).
- La ventana elegida **no cruza un cambio de semana ni de mes** (domingo → lunes, fin de mes): ahí ITHOS crea el tablero nuevo de la semana o del mes y guarda su ID; si eso pasa en Planka durante la ventana, el ID se pierde (ver Task 1, "creada por ITHOS").

## Review Focus

1. **ITHOS (o alguien) crea una tarjeta en la app nueva después del cambio y no está en Planka**: el comparador no la propone para borrar ni la toca. Test `test_solo_en_nuevo_posterior_se_respeta` (Task 1).
2. **La misma tarjeta cambió en Planka y en la app nueva después del export**: no se pisa ninguna de las dos; queda como "decisión" para Brian. Test `test_conflicto_no_se_aplica` (Task 1).
3. **Algo creado en Planka después del export que ITHOS referencia por ID** (un tablero, una lista, una tarjeta creada por el usuario de ITHOS): no se recrea con un ID nuevo en silencio; el script frena con código 3. Tests `test_tablero_nuevo_en_planka_frena` y `test_tarjeta_nueva_de_ithos_frena` (Task 1).
4. **Planka o la app nueva responden 401/429/500 o se corta la red a mitad de la lectura**: no se escribe nada (primero se leen los dos lados enteros, después se aplica). Test `test_error_de_lectura_no_escribe` (Task 1).
5. **El config de pruebas se sube por error a producción** (o al revés): `deploy.py config --produccion` se niega si la base no es `u566451014_tareas_pd`. Test `test_config_de_pruebas_no_sube_a_produccion` (Task 2).

---

## Estructura de archivos

| Archivo | Qué hace |
|---|---|
| `bin/comparar_planka.py` (nuevo) | Lee Planka vivo (solo GET) y la app nueva por API con la clave de ITHOS, arma un plan de diferencias y, con `--aplicar`, lo pasa por la API de la app nueva. |
| `test/py/test_comparar_planka.py` (nuevo) | Tests de la parte pura (`planificar`) y de `ejecutar` con clientes falsos. |
| `test/py/test_deploy.py` (nuevo) | Tests del destino `produccion` de `deploy.py`. |
| `bin/deploy.py` (modificar) | `DESTINOS["produccion"]` real, `EXCLUIR` con `*-produccion.php`, docstring. |
| `.gitignore` (modificar) | `app/server-config/*-produccion.php`. |
| `README.md` (modificar) | Sección "Producción" y comandos del comparador. |

---

### Task 1: `bin/comparar_planka.py` — comparar Planka vivo con lo migrado y pasar las diferencias

**Files:**
- Create: `bin/comparar_planka.py`, `test/py/test_comparar_planka.py`

**Interfaces:**
- Produces (lo usan las Tasks 4, 5 y 6):
  - `class Cliente(base: str, clave: str, ip: str | None = None, solo_lectura: bool = False)` con `pedir(metodo: str, ruta: str, cuerpo: dict | None = None) -> dict`. `base` tiene que ser `https://`. Con `ip`, abre la conexión TCP a esa IP pero valida el certificado y manda SNI/`Host` con el nombre de `base` (subclase de `http.client.HTTPSConnection` que pisa `connect()`); así se puede hablar con Planka por `152.171.145.3` cuando el DNS ya apunta a Hostinger. Con `solo_lectura=True`, cualquier método que no sea `GET` tira `PermissionError` **antes** de abrir la conexión. Error HTTP → `ErrorApi(status: int, ruta: str)` (sin cuerpo ni headers en el mensaje). La clave va en `X-API-Key` y no aparece en `repr()` ni en ningún mensaje.
  - `leer_estado(cli: Cliente) -> dict` — `GET /api/projects` y `GET /api/boards/:id` de cada board del `included`. Devuelve (todas las claves de ID como `str`):
    `{"projects": {id: {id, name, createdAt, updatedAt}}, "boards": {id: {id, projectId, name, createdAt, updatedAt}}, "lists": {id: {id, boardId, name, position, color, type, createdAt, updatedAt}}, "cards": {id: {id, boardId, listId, name, description, position, dueDate, isDueCompleted, commentsTotal, creatorUserId, createdAt, updatedAt}}, "cardMemberships": {"<cardId>:<userId>": {cardId, userId, createdAt}}, "conteos": {boardId: {labels, cardLabels, taskLists, tasks, attachments, customFieldValues}}, "users": {id: name}}`
  - `@dataclass Paso(metodo: str, ruta: str, cuerpo: dict | None, motivo: str, crea_tarjeta_de: str | None = None)` — `metodo` es `GET/POST/PATCH/DELETE` o `COPIAR_COMENTARIOS`.
  - `@dataclass Plan(pasos: list[Paso], decisiones: list[str], avisos: list[str])`; `Plan.vacio() -> bool` (sin pasos ni decisiones ni avisos).
  - `planificar(planka: dict, nuevo: dict, corte: datetime, ithos_user: str) -> Plan` — pura, sin red.
  - `ejecutar(planka: Cliente, nuevo: Cliente, corte: datetime, ithos_user: str, aplicar: bool, informe: Path | None) -> int` — 0 = iguales (o todo aplicado bien), 1 = error de lectura o de escritura, 3 = quedan diferencias (sin `--aplicar`) o hay decisiones.
- CLI: `python bin/comparar_planka.py --planka <url> [--planka-ip IP] --nuevo <url> [--nuevo-ip IP] --exportado-el 2026-11-30T03:39:00Z [--aplicar] [--informe <ruta.json>]`. La clave y `ithos_user_id` salen de `ITHOS/central/clientes.json` (`clientes[0].planka.api_key` / `.ithos_user_id`; carpeta en `ITHOS_DIR`, por defecto `C:\Users\bsierra\Pictures\jarvis-cloud\ITHOS`) o de `ITHOS_PLANKA_KEY`, que manda. El cliente de Planka siempre se crea con `solo_lectura=True`.

**Reglas de `planificar`** (una fecha "es posterior" si es `> corte`; `updatedAt` nulo vale `createdAt`; las fechas ISO con o sin milisegundos y con `Z`):

| Caso | Resultado |
|---|---|
| Tarjeta en los dos, cambió solo en Planka después del corte | `PATCH /api/cards/<id>` con los campos distintos entre `name, description, dueDate, isDueCompleted, listId, position, boardId` (si cambia `boardId` van `boardId` y `listId` juntos) |
| Tarjeta en los dos, cambió en los dos después del corte | decisión "conflicto", sin paso |
| Tarjeta en los dos, distinta y ninguna cambió después del corte | aviso "difiere sin cambios posteriores (revisar la migración)" |
| Tarjeta solo en Planka, creada después del corte, `creatorUserId != ithos_user` | `POST /api/lists/<listId>/cards` con `{type:"project", name, position, description, dueDate}` y `crea_tarjeta_de=<id de Planka>` (queda con ID nuevo: se avisa) |
| Tarjeta solo en Planka, creada después del corte por ITHOS | decisión "la creó ITHOS: ITHOS guarda ese ID" |
| Tarjeta solo en Planka, creada antes del corte | decisión "debería estar migrada" |
| Tarjeta solo en la app nueva, creada antes del corte | decisión "borrada en Planka después del export" (no se borra sola) |
| Tarjeta solo en la app nueva, creada después del corte | nada (la creó alguien en la app nueva) |
| Lista en los dos, cambió solo en Planka | `PATCH /api/lists/<id>` con lo distinto entre `name, position, color, type` |
| Proyecto, tablero o lista solo en Planka | decisión (ITHOS referencia esos IDs; no se recrean por API) |
| Miembro de tarjeta solo en Planka, agregado después del corte | `POST /api/cards/<cardId>/card-memberships` `{userId}` |
| Miembro de tarjeta solo en la app nueva, agregado antes del corte | `DELETE /api/cards/<cardId>/card-memberships/userId:<userId>` |
| `commentsTotal` de Planka mayor | `Paso("COPIAR_COMENTARIOS", "/api/cards/<id>/comments", None, …)` |
| `conteos` de un tablero distintos | aviso con el ID del tablero y el campo (etiquetas, checklists, adjuntos y campos se pasan a mano) |

**`ejecutar`**: lee los dos estados enteros (si uno falla → 1, sin escribir nada), planifica, imprime un resumen (conteos por tipo, pasos, decisiones, avisos; nombres de tarjeta sí, claves nunca), guarda el informe JSON si se pidió, y con `aplicar=True` y **sin decisiones** corre los pasos en orden: guarda `id Planka → id nuevo` de cada tarjeta creada y reemplaza ese ID en las rutas siguientes; `COPIAR_COMENTARIOS` hace `GET` a Planka de los comentarios de la tarjeta y `POST` a la app nueva de los creados después del corte, con el texto `"(De Planka · <nombre del autor> · <fecha local>) <texto>"` (quedan a nombre de ITHOS: la API no permite otro autor). Con decisiones pendientes no aplica nada y devuelve 3.

- [ ] **Step 1: Tests que fallan** — `test/py/test_comparar_planka.py` (`unittest`; un ayudante `estado(**partes)` arma el dict de `leer_estado`; `CORTE = 2026-11-30T03:39:00Z`, `ITHOS = "900"`):
  - `test_iguales_sin_pasos`: mismo estado → `planificar(...).vacio()`.
  - `test_tarjeta_movida_en_planka`: Planka `listId="L2", position=131072, updatedAt=2026-12-05…`, nuevo `listId="L1", updatedAt=2026-11-29…` → un paso `PATCH /api/cards/C1` con cuerpo `{"listId": "L2", "position": 131072}`.
  - `test_conflicto_no_se_aplica`: los dos con `updatedAt` posterior y distinto `name` → 0 pasos, 1 decisión que contiene `C1`.
  - `test_tarjeta_nueva_en_planka`: solo en Planka, `createdAt` posterior, creador `"7"` → paso `POST /api/lists/L1/cards`, `cuerpo["type"] == "project"`, `crea_tarjeta_de == "C9"`.
  - `test_tarjeta_nueva_de_ithos_frena`: igual con creador `"900"` → 0 pasos, 1 decisión.
  - `test_solo_en_nuevo_posterior_se_respeta`: solo en la app nueva, `createdAt` posterior → `vacio()`.
  - `test_borrada_en_planka_pide_decision`: solo en la app nueva, `createdAt` anterior → 1 decisión, 0 pasos.
  - `test_falta_migrada_pide_decision`: solo en Planka, `createdAt` anterior → 1 decisión.
  - `test_tablero_nuevo_en_planka_frena`: un board (y aparte una lista, y aparte un proyecto) solo en Planka → 1 decisión cada uno, 0 pasos.
  - `test_miembros`: miembro solo en Planka posterior → `POST /api/cards/C1/card-memberships` `{"userId": "7"}`; miembro solo en la app nueva anterior → `DELETE /api/cards/C1/card-memberships/userId:8`.
  - `test_comentarios_nuevos`: `commentsTotal` 2 vs 1 → un paso `COPIAR_COMENTARIOS` con ruta `/api/cards/C1/comments`.
  - `test_conteos_distintos_avisan`: `conteos["B1"]["tasks"]` 3 vs 2 → 1 aviso que contiene `B1` y `tasks`.
  - `test_fechas_iso`: `"2026-11-30T03:39:00.123Z"` es posterior al corte y `"2026-11-30T03:38:59Z"` no; `updatedAt=None` usa `createdAt`.
  - `test_planka_solo_lectura`: `Cliente("https://192.0.2.1", "k", solo_lectura=True).pedir("PATCH", "/api/cards/1", {})` tira `PermissionError` (sin red: 192.0.2.1 no responde, el test termina al instante).
  - `test_error_de_lectura_no_escribe`: clientes falsos (misma interfaz `pedir`); el de Planka tira `ErrorApi(500, …)` en el segundo board → `ejecutar(..., aplicar=True)` devuelve 1 y el falso de la app nueva registró 0 llamadas que no sean `GET`.
  - `test_aplicar_usa_id_nuevo`: Planka tiene la tarjeta nueva `C9` con un miembro posterior; el falso de la app nueva responde `{"item": {"id": "N1", …}}` al `POST` de la tarjeta → la siguiente llamada es `POST /api/cards/N1/card-memberships`; `ejecutar` devuelve 0.
  - `test_con_decisiones_no_aplica`: hay una decisión y un paso → `ejecutar(..., aplicar=True)` devuelve 3 y no hubo escrituras.
- [ ] **Step 2:** `python -m unittest discover -s test/py -v` → FALLA (no existe el módulo; el test lo importa con `importlib` desde `bin/comparar_planka.py`).
- [ ] **Step 3:** Implementar `bin/comparar_planka.py` con las interfaces de arriba (solo biblioteca estándar, salida en UTF-8 como `prueba_ithos.py`, `main()` bajo `if __name__ == "__main__"`, código de salida 2 para errores de uso: URL sin `https://`, `--exportado-el` sin zona).
- [ ] **Step 4:** `python -m unittest discover -s test/py -v` → PASA.
- [ ] **Step 5: Ensayo real, solo lectura [Agente]** — contra las dos instalaciones que existen hoy (Planka sigue siendo `tareas.intellihelp.tech`):

      python bin/comparar_planka.py --planka https://tareas.intellihelp.tech --nuevo https://tareas-nuevo.intellihelp.tech --exportado-el 2026-11-30T03:39:00Z --informe ../dia-del-cambio/ensayo-1.json

  Esperado: termina con 0 o 3, sin traza de error; los 5 proyectos y 25 tableros aparecen leídos de los dos lados; las diferencias que muestra son actividad real en Planka desde el export o pruebas hechas en `tareas-nuevo`. Revisar a mano 2 o 3 diferencias contra la interfaz para confirmar que el script las ve bien. Si Planka tiene **decisiones** (tableros nuevos, tarjetas de ITHOS), avisarle a Brian ya: es lo que va a pasar la noche del cambio.
- [ ] **Step 6: Ensayo de `--aplicar` contra pruebas [Agente]** — el mismo comando con `--aplicar` (escribe solo en `tareas-nuevo`). Si hubo decisiones, no aplica: está bien, se anota. Si aplicó, correrlo otra vez → tiene que dar 0 o solo decisiones/avisos.
- [ ] **Step 7:** Commit `feat: comparador de Planka vivo contra lo migrado` (`bin/comparar_planka.py`, `test/py/test_comparar_planka.py`).

---

### Task 2: Destino `--produccion` en `deploy.py`

**Files:**
- Modify: `bin/deploy.py` (`DESTINOS`, `EXCLUIR`, `leer_argumentos`, docstring), `.gitignore`, `README.md`
- Create: `test/py/test_deploy.py`

**Interfaces:**
- Produces: `DESTINOS["produccion"] = {"webroot": BASE_HTML + "/tareas", "datos": HOME + "/tareas_datos/produccion", "db": "u566451014_tareas_pd", "url": "https://tareas.intellihelp.tech", "config": "tareas-produccion.php", "config_remoto": "tareas.php"}`. Todos los comandos existentes (`config`, `schema`, `migrar`, `app`, `cron`, `check`, `run`, `migrar-planka`) andan con `--produccion` sin más cambios; `test` sigue usando la base de tests aparte.

- [ ] **Step 1: Tests que fallan** — `test/py/test_deploy.py` (importa `bin/deploy.py` con `importlib`; no conecta a nada):
  - `test_produccion_existe`: `leer_argumentos(["check", "--produccion"])[1] == "produccion"`.
  - `test_config_de_pruebas_no_sube_a_produccion`: `config_coincide("produccion", "<?php return ['db' => ['name' => 'u566451014_tareas_pr', 'user' => 'x', 'pass' => 'y']];")` devuelve un motivo (no `None`); con `u566451014_tareas_pd` devuelve `None`.
  - `test_no_sube_config_produccion`: `excluido("tareas-produccion.php")` es `True`.
  - `test_un_solo_destino`: `leer_argumentos(["app", "--pruebas", "--produccion"])` tira `ErrorUso`.
- [ ] **Step 2:** `python -m unittest discover -s test/py -v` → FALLAN `test_produccion_existe` y `test_no_sube_config_produccion`.
- [ ] **Step 3:** Cargar el destino, sumar `"*-produccion.php"` a `EXCLUIR`, sacar el corte "produccion todavia no existe" de `leer_argumentos` (el mensaje de falta de destino pasa a "agregá --pruebas o --produccion") y actualizar el docstring. `.gitignore`: `app/server-config/*-produccion.php`.
- [ ] **Step 4:** `python -m unittest discover -s test/py -v` → PASA. `git status --short` no muestra ningún `tareas-produccion.php`.
- [ ] **Step 5:** `README.md`: sección "Producción" (sitio, carpetas, config, cron, log, comandos con `--produccion`) y, en Operación, cómo correr `bin/comparar_planka.py` y `python -m unittest discover -s test/py -v`.
- [ ] **Step 6:** Commit `feat: destino de producción en deploy.py`.

---

### Task 3: Instalación de producción en Hostinger (días antes, sin mover el DNS)

Nada de esta task es visible para el equipo: el DNS sigue apuntando a la oficina. Pero crea cosas reales en el hosting, así que arranca con el OK de Brian.

**Files:** ninguno del repo (config local ignorada y repo `-claves`).

- [ ] **Step 1 [Agente]:** Crear `C:\Users\bsierra\Desktop\Desarrollos\TRELLO\dia-del-cambio\` y guardar la zona DNS completa de `intellihelp.tech` (MCP `hostinger-dns`, lectura de registros) en `zona-antes.json`. Anotar en `notas.md` el registro `tareas` exacto (tipo, valor, TTL).
- [ ] **Step 2 [OK de Brian]:** Crear el sitio/subdominio `tareas.intellihelp.tech` con carpeta `public_html/tareas` (MCP `hostinger-hosting`; esperar a que la creación termine). **Enseguida** volver a leer la zona y compararla con `zona-antes.json`: Hostinger puede agregar o cambiar el registro `tareas` al crear el subdominio. Si lo tocó, dejarlo como estaba (un solo A `152.171.145.3`, mismo TTL) en el acto y contárselo a Brian (deshacer un cambio no buscado no espera el OK). Confirmar con `nslookup tareas.intellihelp.tech 8.8.8.8` → `152.171.145.3`.
- [ ] **Step 3 [Agente]:** CDN apagado para el sitio (MCP; si no hay operación, **[Brian]** en hPanel → el sitio → Rendimiento → CDN → desactivar). Anotar la **IP del servidor web** del plan (detalles del sitio en el MCP o en hPanel; no la del CDN, que es la que hoy devuelve `tareas-nuevo`) en `notas.md` como `IP_HOSTINGER`.
- [ ] **Step 4 [Agente]:** Crear la base `u566451014_tareas_pd` con su usuario (MCP). La contraseña se genera con `secrets.token_urlsafe(32)` y se escribe directo en la config del paso siguiente, sin mostrarla.
- [ ] **Step 5 [Agente]:** Armar `app/server-config/tareas-produccion.php` copiando `tareas-pruebas.php` y cambiando solo: `db` (base/usuario/clave nuevos, host `127.0.0.1`), `base_url` = `https://tareas.intellihelp.tech`, `datos_dir` = `/home/u566451014/tareas_datos/produccion`, `backup.dir` = `/home/u566451014/tareas_backups/tareas`, `correo.solo_a` = el mail de Brian **por ahora** (se vacía la noche del cambio, Task 5; así el cron puede correr desde ya sin mandarle recordatorios al equipo antes de tiempo). Mismos `secret_key`, `oidc` (cliente `tareas`, mismo secreto), `correo` (cuenta de ITHOS), `admin_defecto_email`. Si la config de pruebas ya tiene IMAP (correo a tablero) o VAPID, ver la nota del Step 9. Guardar una copia en el repo privado `tareas-intellihelp-claves` (`servidor/tareas_config/tareas-produccion.php`) y commitear ahí.
- [ ] **Step 6 [OK de Brian]:** Subir y armar:

      python bin/deploy.py config --produccion
      python bin/deploy.py schema --produccion
      python bin/deploy.py app --produccion
      python bin/deploy.py check --produccion
      python bin/deploy.py migrar-planka ../Documentacion-DC/03-Base-de-datos/planka.sql ../Documentacion-DC/04-Adjuntos-y-datos/data ../Documentacion-DC/03-Base-de-datos/tablas-y-filas.txt --produccion
      python bin/deploy.py cron --produccion

  Esperado: `Sintaxis PHP: OK`, `Verificación OK: los conteos coinciden` (1846 filas en 16 tablas, como en pruebas), archivos de data copiados, `planka.sql borrado del servidor.`
- [ ] **Step 7 [Agente]:** Crear el cron de producción (MCP de hosting o **[Brian]** en hPanel → Avanzado → Cron jobs) con la línea de "Datos fijos". Anotar su uid en `notas.md`. Correr a mano `python bin/deploy.py run "php ~/tareas_bin/produccion/cron.php --app ~/domains/intellihelp.tech/public_html/tareas/app --solo backup" --produccion` y ver que aparece `~/tareas_backups/tareas/<fecha>/base.sql.gz`. Al otro minuto, el log del mes no tiene errores.
- [ ] **Step 8 [Agente]:** Prueba sin DNS: `curl -sk --resolve tareas.intellihelp.tech:443:<IP_HOSTINGER> -o /dev/null -w "%{http_code} %{redirect_url}\n" https://tareas.intellihelp.tech/` → `302` a `https://ithub.intellihelp.tech/oauth/authorize?client_id=tareas&redirect_uri=https%3A%2F%2Ftareas.intellihelp.tech%2Foidc-callback…` (el `-k` es solo porque el certificado todavía no existe; **no** mandar la API key así). Si el servidor contesta con la página de Hostinger y no con la app, el webroot está mal.
- [ ] **Step 9 [Agente]:** Si hay correo a tablero (IMAP) en pruebas: un mismo buzón no puede ser leído por los dos sitios. Proponerle a Brian que producción lo tome la noche del cambio (Task 5, Step 12) y pruebas lo apague. VAPID: se pueden reusar las de pruebas (las suscripciones son por sitio).

---

### Task 4: La previa (entre 1 y 3 días antes)

- [ ] **Step 1 [Brian]:** Elegir la noche (fuera de horario, que no cruce domingo → lunes ni fin de mes, ver Global Constraints) y una hora de inicio. Anotar en `notas.md`.
- [ ] **Step 2 [Brian]:** En el VPS de ITHOS, con lo que dice el spec §7c:

      getent hosts tareas.intellihelp.tech
      docker compose exec <servicio de ITHOS> getent hosts tareas.intellihelp.tech

  Esperado en los dos: `152.171.145.3`. Si alguno da `100.64.0.3`, el VPS está usando el DNS de la VPN: la Task 5 Step 4 es obligatoria **antes** de verificar ITHOS (y avisar al agente).
- [ ] **Step 3 [Brian]:** Ubicar exactamente dónde está la entrada `tareas.intellihelp.tech → 100.64.0.3` de la VPN (por ejemplo: consola de Tailscale → DNS → servidores/registros; o el DNS local de la oficina que reparte la VPN) y anotar en `notas.md` dónde está y cómo se escribe, para poder volver a cargarla igual en la vuelta atrás.
- [ ] **Step 4 [OK de Brian]:** Bajar el TTL del registro `tareas` a 300 s (mismo valor `152.171.145.3`, `overwrite: true`), al menos un TTL viejo antes de la noche. Comparar la zona con `zona-antes.json`: solo cambió el TTL de `tareas`. Anotar el TTL viejo.
- [ ] **Step 5 [Agente]:** Volver a correr el ensayo de la Task 1 Step 5 (solo lectura) y mandarle a Brian el resumen: cuántas diferencias y si hay decisiones. Si hay decisiones, resolverlas con Brian **antes** de la noche (por ejemplo, posponer, o aceptar un ID nuevo y que Brian revise ITHOS).
- [ ] **Step 6 [Agente]:** `python bin/deploy.py test --produccion` (corre contra la base de tests, no la de producción) → todas correctas. `python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech` → 0 con error (el código desplegado en producción es el mismo).
- [ ] **Step 7 [Brian]:** Texto del aviso al equipo listo: "Esta noche desde HH:MM no usen Tareas (Planka). Mañana entran igual que siempre desde el botón Tareas de ITHub."

**Go / no-go** (Brian decide, el agente lo presenta): Plan 3 fase 1 terminado y revisado con el equipo (§7.2), Task 3 completa, getent bien, entrada de la VPN ubicada, TTL bajo hace más de un TTL viejo, sin decisiones abiertas del comparador.

---

### Task 5: La noche del cambio (unos 45 minutos)

Anotar en `notas.md` la hora de cada paso. La **hora del cambio** (Step 3) se usa en la vuelta atrás.

- [ ] **Step 1 [Brian]:** Mandar el aviso al equipo. Desde ese momento Planka queda congelado (nadie lo usa). ITHOS sigue andando: lo que escriba en Planka hasta que cambie el DNS lo trae el comparador.
- [ ] **Step 2 [Agente]:** Backup de producción antes de tocar nada: `cron.php … --solo backup` (como en la Task 3 Step 7). Volver a guardar la zona en `zona-noche.json` y confirmar que el registro `tareas` es el esperado.
- [ ] **Step 3 [OK de Brian] — hacia afuera:** Cambiar el registro A `tareas` → `IP_HOSTINGER`, TTL 300, `overwrite: true` (MCP `hostinger-dns`). Leer la zona y compararla con `zona-noche.json`: solo cambió ese registro y hay **un solo** A para `tareas`. Anotar la hora del cambio.
- [ ] **Step 4 [Brian] — hacia afuera:** Borrar la entrada `tareas.intellihelp.tech → 100.64.0.3` de la VPN (donde se anotó en la Task 4 Step 3). En la PC de Brian, conectado a la VPN: `ipconfig /flushdns` y `nslookup tareas.intellihelp.tech` → `IP_HOSTINGER`.
- [ ] **Step 5 [Agente]:** Desde afuera: `nslookup tareas.intellihelp.tech 8.8.8.8` y `nslookup tareas.intellihelp.tech 1.1.1.1` → `IP_HOSTINGER` (repetir cada minuto; con TTL 300 tarda hasta 5 minutos).
- [ ] **Step 6 [Agente]:** SSL del sitio (MCP de hosting; si no hay operación o no sale en 15 minutos, **[Brian]** en hPanel → Seguridad → SSL → instalar el gratuito para `tareas.intellihelp.tech`). Verificar: `curl -sI https://tareas.intellihelp.tech/` sin `-k` → `302` a ITHub, y que la respuesta no trae cabeceras del CDN de Hostinger.
- [ ] **Step 7 [OK de Brian] — hacia afuera:** ITHub, cliente `tareas`, con el método de la vez anterior: respaldar la fila de `aplicaciones` con `REPLACE INTO` en `~/tareas_migracion/ithub_cliente_tareas_backup-<fecha>.sql` (600); ver con `DESCRIBE aplicaciones` cómo se llama la columna del back-channel y cargar `https://tareas.intellihelp.tech/oidc-backchannel-logout`. Las `redirect_uris` quedan como están (la de `tareas.intellihelp.tech` ya estaba; la de `tareas-nuevo` sigue para pruebas). Las credenciales de la base de ITHub salen de `~/ithub_config/config.php` y van por archivo de opciones, nunca en la línea de comandos ni en pantalla. Si ITHub no tiene columna para el back-channel, no se toca código de ITHub: se anota y se sigue (las sesiones vencen solas).
- [ ] **Step 8 [Brian]:** En el VPS de ITHOS, los dos `getent` de la Task 4 Step 2 → `IP_HOSTINGER`. Si alguno sigue con la IP vieja, esperar el TTL y repetir; recién con los dos bien se sigue (desde acá ITHOS ya no escribe en Planka).
- [ ] **Step 9 [Agente]:** Comparar Planka (por la IP de la oficina) contra producción, primero sin aplicar:

      python bin/comparar_planka.py --planka https://tareas.intellihelp.tech --planka-ip 152.171.145.3 --nuevo https://tareas.intellihelp.tech --nuevo-ip <IP_HOSTINGER> --exportado-el 2026-11-30T03:39:00Z --informe ../dia-del-cambio/noche-1.json

  (Con el mismo nombre en los dos lados, `--aplicar` exige `--planka-ip` y `--nuevo-ip` explícitas y distintas, y se niega si `--nuevo-ip` es una IP de Planka. Si desde la PC `152.171.145.3` no responde, usar la de la VPN, `100.64.0.3`.)

  Mostrarle a Brian el resumen. Si hay **decisiones**: se resuelven con Brian ahí (o se va a la Task 6). Si hay pasos y Brian da el OK **[OK de Brian]**: el mismo comando con `--aplicar` e informe `noche-2.json`. Si se corta a la mitad, se vuelve a correr igual: las tarjetas creadas quedan anotadas en `../dia-del-cambio/comparar_planka-ids.json` (junto al informe; no borrarlo esa noche) y no se duplican, y los comentarios ya copiados se reconocen por su texto. Correrlo una tercera vez sin `--aplicar` → código 0, o solo avisos que se pasan a mano en la interfaz (etiquetas, checklists, adjuntos, campos) antes de seguir.

  **Tarjeta archivada o en la papelera en Planka:** el comparador solo ve las tarjetas de listas activas/cerradas, así que una tarjeta que alguien archivó (o mandó a la papelera) en Planka después del export aparece como decisión "está solo en la app nueva y es anterior al corte: borrada (o archivada) en Planka". Se resuelve a mano: abrir la tarjeta en Planka (buscarla por nombre o por su ID en el archivo del tablero) para ver qué le pasó y hacer lo mismo en la app nueva (archivarla o mandarla a la papelera desde el menú de la tarjeta). Al volver a correr sin `--aplicar` la decisión desaparece y, si quedan pasos, se aplican.
- [ ] **Step 10 [Agente]:** `python bin/prueba_ithos.py --url https://tareas.intellihelp.tech` → todos los pasos bien y el proyecto `ZZ-PRUEBA-ITHOS-*` borrado al final. (La parte "Comparacion del board real" ahora compara la app consigo misma: no cuenta; la comparación de verdad es la del Step 9.)
- [ ] **Step 11 [Brian]:** Prueba de humo en el navegador, en la PC con VPN y en el celular sin VPN: botón "Tareas" de ITHub → entra sin pedir nada raro, ve sus espacios y tableros, abre una tarjeta con adjunto y descarga el adjunto, ve los avatares. Mover una tarjeta de prueba y verla moverse en otra pestaña en unos segundos. Salir de ITHub y comprobar que Tareas pide entrar de nuevo (si el Step 7 cargó el back-channel).
- [ ] **Step 12 [OK de Brian] — hacia afuera:** Vaciar `correo.solo_a` en `tareas-produccion.php` (y, si se decidió en la Task 3 Step 9, pasar el IMAP a producción y sacarlo de pruebas), `python bin/deploy.py config --produccion`, copia al repo `-claves`. Desde ahora salen mails reales al equipo.
- [ ] **Step 13 [Agente + Brian]:** Notificaciones y servicios: Brian comenta en una tarjeta de prueba mencionando a Brian → aparece en la campana y llega el mail (`php cron.php … --probar-correo <mail de Brian>` si no llega). Si hay webhooks cargados (`SELECT COUNT(*) FROM webhook` en producción por `deploy.py run` con archivo de opciones), un cambio en un tablero suyo aparece en la cola sin errores. Log del cron del mes sin errores y `cron_estado` actualizado en el último minuto.
- [ ] **Step 14 [Brian]:** En el VPS, los logs de ITHOS de los últimos 30 minutos no tienen errores de Planka (por ejemplo `docker compose logs --since 30m <servicio> | grep -i planka`), y ITHOS hizo al menos una consulta con éxito.
- [ ] **Step 15 [Brian]:** Si todo lo anterior dio bien: avisar al equipo que ya pueden usar Tareas. Si algo falló y no se arregla en el momento: **Task 6**. Límite para decidir: Brian lo fija antes de empezar (por ejemplo, dos horas después del Step 3).

---

### Task 6: Vuelta atrás (solo si falla, esa misma noche)

Planka no se tocó ni se apagó, así que volver es devolver los dos DNS.

- [ ] **Step 1 [OK de Brian] — hacia afuera:** Registro A `tareas` → `152.171.145.3` con el TTL que tenía (`overwrite: true`). Comparar la zona con `zona-antes.json` (solo puede diferir el TTL si se decidió dejarlo bajo). `nslookup tareas.intellihelp.tech 8.8.8.8` → `152.171.145.3`.
- [ ] **Step 2 [Brian]:** Volver a cargar la entrada de la VPN `tareas.intellihelp.tech → 100.64.0.3` tal como estaba anotada. `ipconfig /flushdns` y `nslookup` → `100.64.0.3`.
- [ ] **Step 3 [Brian]:** En el VPS de ITHOS, los dos `getent` → `152.171.145.3`. Probar el login de Planka por ITHub (la URI de vuelta `tareas.intellihelp.tech/oidc-callback` nunca dejó de estar en ITHub).
- [ ] **Step 4 [Agente]:** Si en el Step 7 de la Task 5 se cargó el back-channel, volver a poner la fila de ITHub con el respaldo (`REPLACE INTO`), para que ITHub no llame a Planka a una ruta que no tiene.
- [ ] **Step 5 [Agente]:** Listar lo que se escribió en la app nueva después de la hora del cambio, para que Brian lo pase a mano a Planka (el comparador con los papeles al revés, solo lectura en los dos lados):

      python bin/comparar_planka.py --planka https://tareas.intellihelp.tech --planka-ip <IP_HOSTINGER> --nuevo https://tareas.intellihelp.tech --nuevo-ip 152.171.145.3 --exportado-el <hora del cambio en UTC> --informe ../dia-del-cambio/vuelta.json

  Sin `--aplicar`: lo que aparezca como "solo en Planka, posterior" es lo nuevo de la app nueva.
- [ ] **Step 6 [Agente]:** Pausar el cron de producción (que no mande recordatorios) y volver a poner `correo.solo_a` = mail de Brian (`deploy.py config --produccion`). El sitio queda armado para el próximo intento.
- [ ] **Step 7 [Brian]:** Avisar al equipo que sigue Planka. Anotar en `notas.md` qué falló. Para reintentar otro día: vaciar la base de producción (borrar todas las tablas), `schema`, `migrar-planka` con el mismo export, y la Task 5 de nuevo (el comparador trae todo lo de Planka posterior al export).

---

### Task 7: Las dos semanas siguientes y el apagado de Planka

- [ ] **Step 1 [Agente], días 1, 2, 3 y 7:** Mirar el log del cron del mes, que exista el backup del día en `~/tareas_backups/tareas/` y que no haya carpetas `.incompleto`. Revisar `api_uso` / errores 4xx–5xx de la clave de ITHOS de las últimas 24 h. Contarle a Brian en dos líneas.
- [ ] **Step 2 [Agente]:** Primer backup fuera de Hostinger (quedó pendiente en el Plan 2): bajar por SFTP la carpeta del día (`base.sql.gz` y, el domingo, `archivos.zip`) a `C:\Users\bsierra\Desktop\Desarrollos\TRELLO\backups-tareas\` (fuera del repo). Proponerle a Brian una rutina semanal.
- [ ] **Step 3 [Brian + Agente]:** Decidir qué pasa con `tareas-nuevo`: queda como sitio de pruebas (con `solo_a` = Brian y sin IMAP) o se apaga (pausar cron uid `Zowfhho98h`, borrar el sitio y la base `_pr`, y **[OK de Brian]** sacar su `redirect_uri` de ITHub con respaldo previo de la fila).
- [ ] **Step 4 [Agente]:** Volver a subir el TTL de `tareas` a su valor de antes **[OK de Brian]**. Marcar el spec como "en producción" y actualizar `README.md` (producción ya no es "Plan 5"). Commit `docs: producción en marcha`.
- [ ] **Step 5 [Brian], después de 2 semanas estables — irreversible:** En DC-ITH-001, en la carpeta del `docker-compose.yml` de Planka:

      docker compose exec -T postgres pg_dump -U <usuario> -Fc <base> > planka-final-AAAAMMDD.dump
      docker compose ps --format '{{.Name}}'          # anotar los contenedores
      docker volume ls | grep -i planka                # anotar los volúmenes (base y data)
      docker run --rm -v <volumen de data>:/v -v "$PWD":/b alpine tar czf /b/planka-data-final-AAAAMMDD.tgz -C /v .

  Copiar los dos archivos a `Documentacion-DC` (por ejemplo una carpeta `06-Backup-final`) y comprobar que pesan algo razonable (el `.dump` del 30/11 pesaba 352 KB). Recién entonces:

      docker compose down
      docker volume rm <volumen de la base> <volumen de data>

  Y en la oficina: sacar del proxy inverso / reenvío de puertos lo que era solo de Planka (con cuidado si el puerto 443 de `152.171.145.3` lo usa otro servicio).
- [ ] **Step 6 [Agente]:** Anotar en `notas.md` la fecha del apagado y cerrar el plan.
