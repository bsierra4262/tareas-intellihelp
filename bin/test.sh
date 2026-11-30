#!/usr/bin/env bash
# Corre la batería cargando las extensiones que el PHP de Windows no trae activas.
# Uso: bin/test.sh   (desde cualquier carpeta)
cd "$(dirname "$0")/.." || exit 1
EXT="$(dirname "$(command -v php)")/ext"
exec php -d extension_dir="$EXT" -d extension=mbstring -d extension=openssl \
  -d extension=curl -d extension=pdo_mysql -d extension=gd -d extension=zip -d extension=fileinfo test/run_tests.php "$@"
