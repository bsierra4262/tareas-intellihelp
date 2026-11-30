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
