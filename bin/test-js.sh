#!/usr/bin/env bash
# Corre la batería de JS (node --test) sobre test/js. Uso: bin/test-js.sh [archivo.test.js ...]
cd "$(dirname "$0")/.." || exit 1
# Las pruebas de fechas asumen la zona de Argentina (UTC-3).
export TZ=America/Argentina/Buenos_Aires
if [ "$#" -gt 0 ]; then exec node --test "$@"; fi
exec node --test test/js/
