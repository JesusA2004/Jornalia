#!/usr/bin/env bash
# Sirve la API de PRUEBAS para la app Android en el puerto 8030 contra la base
# jornalia_movil, con almacenamiento aparte (docs/cambios/storage-movil, ignorado por git).
# Se usa `php -S` directamente (no `artisan serve`) para que las variables de entorno
# lleguen tal cual al proceso del servidor y nunca se lea la base de desarrollo.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
export DB_DATABASE=jornalia_movil
export LARAVEL_STORAGE_PATH="${LARAVEL_STORAGE_PATH:-$ROOT/docs/cambios/storage-movil}"
export APP_URL="http://localhost:${PORT:-8030}"
mkdir -p "$LARAVEL_STORAGE_PATH"/{app/private,app/public,framework/cache/data,framework/sessions,framework/views,logs}
cd "$ROOT/Web/public"
exec php -d memory_limit=512M -S "0.0.0.0:${PORT:-8030}" "$ROOT/Web/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
