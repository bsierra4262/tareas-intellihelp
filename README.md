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
