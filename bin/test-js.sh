#!/usr/bin/env bash
# Corre la batería de JS (node --test) sobre test/js. Uso: bin/test-js.sh [archivo.test.js ...]
cd "$(dirname "$0")/.." || exit 1
if [ "$#" -gt 0 ]; then exec node --test "$@"; fi
exec node --test test/js/
