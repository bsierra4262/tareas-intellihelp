# tareas-intellihelp

Gestor de tableros propio de IntelliHelp: reemplazo de Planka con API compatible. PHP 8.2 + MariaDB.

## Desarrollo local

1. MariaDB 10.11 local (puerto 3307, solo localhost, root sin clave, fuera del repo en `C:\Users\bsierra\mariadb-dev`):

       powershell -ExecutionPolicy Bypass -File bin/mariadb-dev.ps1 setup   # primera vez: descarga, inicializa y levanta
       powershell -ExecutionPolicy Bypass -File bin/mariadb-dev.ps1 start   # después
       powershell -ExecutionPolicy Bypass -File bin/mariadb-dev.ps1 stop

2. Tests (recrean la base `tareas_test` en cada corrida y cargan `app/db/schema.sql` si existe):

       bin/test.sh

   El PHP de Windows no trae activas `pdo_mysql`, `mbstring`, `openssl` ni `curl`; `bin/test.sh` las carga con
   `php -d extension_dir="<carpeta de php>/ext" -d extension=pdo_mysql ... test/run_tests.php`.
   Si tu PHP ya las trae: `php test/run_tests.php`. Si MariaDB no está levantada, las pruebas con base fallan (no se saltean).

3. Configuración: copiar `app/server-config/config.example.php` a `config.php` (ignorado por git).

## Despliegue a pruebas (Hostinger)

Sitio de pruebas: `https://tareas-nuevo.intellihelp.tech` (plan u566451014, carpeta `public_html/tareas-nuevo`).
Credenciales SSH en `bin/deploy.local.json` y config en `app/server-config/tareas-pruebas.php` (los dos ignorados por git; viven en el repo privado `tareas-intellihelp-claves`).

    python bin/deploy.py config --pruebas     # sube la config a ~/tareas_config/tareas-nuevo.php (fuera de public_html)
    python bin/deploy.py schema --pruebas     # solo en base vacía
    python bin/deploy.py app --pruebas        # sube app/web/ (armado aparte, php -l, mv atómico; --volver para deshacer)
    python bin/deploy.py check --pruebas
    python bin/deploy.py test --pruebas       # corre las baterías en el servidor, contra la base de TESTS (aparte)
    python bin/deploy.py migrar-planka <planka.sql> <data> <tablas-y-filas.txt> --pruebas
    python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech   # cliente real de ITHOS

La config se busca en `$TAREAS_CONFIG`, luego `app/server-config/config.php` y, en el hosting, `~/tareas_config/<carpeta del sitio>.php` (`ruta_config()` en `app/web/app/db.php`).
Los tests en el servidor usan `TAREAS_TEST_DB_USER/PASS/NAME`: esa base se vacía en cada corrida, nunca apuntarla a la de pruebas.

## Producción

Sitio: `https://tareas.intellihelp.tech` (plan u566451014, carpeta `public_html/tareas`, base `u566451014_tareas_pd`).
Es el destino `--produccion` de `bin/deploy.py`; se escribe a propósito en cada comando, nunca hay un destino por defecto.

- **Carpetas** (todas fuera del webroot salvo el código): config en `~/tareas_config/tareas.php` (600), adjuntos en `~/tareas_datos/produccion`,
  cron en `~/tareas_bin/produccion/cron.php`, versiones anteriores en `~/tareas_versiones/produccion`.
- **Config:** `app/server-config/tareas-produccion.php` (ignorado por git; vive en el repo privado `tareas-intellihelp-claves`,
  `servidor/tareas_config/tareas-produccion.php`). `config --produccion` se niega a subir un config que apunte a otra base.
- **Cron** (hPanel, cada minuto): `php ~/tareas_bin/produccion/cron.php --app ~/domains/intellihelp.tech/public_html/tareas/app`.
- **Log del cron:** `~/tareas_logs/cron-produccion-AAAA-MM.log`.
- **CDN de Hostinger apagado** para este sitio (ver Operación).

Los mismos comandos que en pruebas, con `--produccion`:

    python bin/deploy.py config --produccion
    python bin/deploy.py schema --produccion      # solo en base vacía
    python bin/deploy.py migrar --produccion
    python bin/deploy.py app --produccion         # --volver para deshacer
    python bin/deploy.py cron --produccion
    python bin/deploy.py check --produccion
    python bin/deploy.py migrar-planka <planka.sql> <data> <tablas-y-filas.txt> --produccion

`test` también acepta `--produccion`, pero corre contra la base de TESTS aparte, nunca contra la de producción.

## Configuración

`app/server-config/config.example.php` trae todas las claves, vacías y comentadas. Lo que queda vacío usa el valor por defecto
que dice el comentario. Los valores reales no van en el repo: viven en `~/tareas_config/<carpeta>.php` del servidor.

| Clave | Para qué sirve |
|---|---|
| `db`, `base_url`, `secret_key`, `oidc` | Base de datos, dirección pública del sitio, clave de la aplicación y ITHub (OIDC). |
| `admin_defecto_email` | Email del usuario que entra siempre como administrador. |
| `idioma_defecto` | Idioma para quien no eligió uno (`es-ES` si está vacío). |
| `correo.*` | SMTP de Google con clave de aplicación. Sin `clave_app` el correo queda apagado. `correo.max_dia`: tope diario (300). |
| `recordatorios.horas_antes` | Cuántas horas antes del vencimiento se avisa (24 por defecto). |
| `datos_dir` | Carpeta de los archivos subidos, fuera del webroot. |
| `subidas.max_bytes` | Máximo por archivo subido (25 MB por defecto). |
| `backup.dir`, `backup.dias`, `backup.copias_archivos` | Dónde se guardan los backups, cuántas bases diarias (14) y cuántos zips semanales de archivos (4) se conservan. |

## Operación

### Bloqueo por IP

Si una IP acumula 20 intentos fallidos (clave de API o token malo) en 10 minutos, la API le contesta `429` durante 10 minutos,
aunque después mande una credencial buena. Ojo con las IPs compartidas (una oficina, una VPN): si una persona se equivoca
muchas veces, deja afuera a todas las que salen por esa misma IP. Se destraba solo al pasar los 10 minutos.

### CDN de Hostinger

Para el sitio, el **CDN de Hostinger tiene que estar apagado**. Si está prendido, `REMOTE_ADDR` es la IP del CDN y no la del
cliente: el bloqueo por IP pasaría a bloquear a todos juntos.

### Cron

Hostinger (hPanel, Avanzado, Cron jobs), cada minuto:

    * * * * * php ~/tareas_bin/<destino>/cron.php --app ~/domains/<dominio>/public_html/<carpeta>/app

`--app` es la carpeta `app/` del sitio desplegado (de ahí salen el código y la config). Hace el correo, los webhooks, los avisos,
los recordatorios, las purgas, el backup diario y un chequeo de salud diario. A mano se puede correr una sola tarea con `--solo`
(`correo`, `webhooks`, `avisos`, `recordatorios`, `purgas`, `backup`, `salud`), aunque no le toque:

    php cron.php --app <webroot>/app --solo backup

**Log:** el cron de Hostinger tira la salida, así que el cron escribe sus errores en `~/tareas_logs/cron-<destino>-AAAA-MM.log`
(uno por mes, carpeta 0700 fuera del webroot; se borran solos a los 12 meses). Ahí quedan un backup incompleto o salteado,
un SMTP que falla, el tope diario de correo, etc.

**Chequeo de salud:** una vez por día, después del backup, si el último backup completo tiene más de 36 horas, si quedó una
carpeta `<fecha>.incompleto` o si el backup se salteó por falta de espacio, encola **un** correo por día a `admin_defecto_email`.

**Tope de correo:** la cuenta de Google se comparte con ITHOS y Google la corta 24 h si se pasa de su límite diario. Por eso el
cron manda como mucho `correo.max_dia` correos por día de Buenos Aires (300 por defecto); al llegar, el resto queda pendiente
para el día siguiente y se anota una sola vez en el log.

### Probar el correo

Para ver que el SMTP anda: `php cron.php --app <webroot>/app --probar-correo alguien@intellihelp.tech`
(contesta "correo apagado" si falta la `clave_app`). Para probar sin molestar a nadie, poné en `correo.solo_a` tu propia
dirección: **todo** el correo del sistema va a esa dirección, sin importar el destinatario real. Dejalo vacío en producción.

### Backups

Cada día el cron guarda en `backup.dir` (por defecto `~/tareas_backups/<carpeta del sitio>`, fuera del webroot) una carpeta
`AAAA-MM-DD` con `base.sql.gz` (la base entera). Los domingos (o si no queda ningún zip) le suma `archivos.zip` (todo
`datos_dir`). Se conservan las últimas 14 bases (`backup.dias`) y los últimos 4 zips (`backup.copias_archivos`); lo demás se
borra solo. Hace falta la extensión `zip` de PHP en el hosting.

**Cuota de disco:** antes de escribir, el backup mira el espacio libre; si no alcanza para el doble del backup anterior, no lo
hace, lo anota en el log y el chequeo de salud avisa por correo. Igual conviene mirar cuánto ocupa `~/tareas_backups` de vez en
cuando y bajar `backup.dias` o `backup.copias_archivos` si el plan se queda corto.

**Restaurar** (con el sitio sin uso, y mejor probarlo antes en el sitio de pruebas):

    gunzip < base.sql.gz | mariadb -h 127.0.0.1 -u <usuario> -p <base>
    unzip -o archivos.zip -d <datos_dir>      # el archivos.zip más reciente (del último domingo)

Los adjuntos subidos después de ese zip no están en el backup hasta el domingo siguiente.

`base.sql.gz` trae `DROP` y `CREATE` de cada tabla, así que pisa lo que haya.

### Cerrar sesión desde ITHub (back-channel logout)

Cuando alguien sale de ITHub, ITHub avisa a este sitio y se cierran todas sus sesiones. Hay que registrarlo una vez en ITHub, en
el cliente de esta aplicación: **Backchannel logout URI** = `<base_url>/oidc-backchannel-logout`
(por ejemplo `https://tareas-nuevo.intellihelp.tech/oidc-backchannel-logout`). Sin eso el cierre de sesión en ITHub no
llega acá y las sesiones siguen abiertas hasta que vencen.

### Comparar con Planka y tests de Python

`python bin/comparar_planka.py --planka … --nuevo … --exportado-el … [--aplicar]` compara el estado de Planka con el de la aplicación nueva (solo lee de Planka, con `GET`); `--help` lista las opciones. Las pruebas de las herramientas en Python (sin red):

    python -m unittest discover -s test/py -v

### Correr los tests sin pisar a otro

`bin/test.sh` vacía la base `tareas_test` en cada corrida. Si dos corridas van a la vez (o hay otra persona usando esa base),
se pisan. Usá otra base con `TAREAS_TEST_DB_NAME`:

    TAREAS_TEST_DB_NAME=tareas_mia_test bash bin/test.sh

El nombre tiene que terminar en `_test` (o ser una base de tests del hosting): la prueba se niega a vaciar cualquier otra.
