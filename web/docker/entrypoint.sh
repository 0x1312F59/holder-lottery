#!/bin/sh
# Shared start-up for every role: an application key, then the role's command.
set -eu

# A key is generated on first start and kept in the shared storage volume, so every
# container decrypts the same data and nothing secret is baked into the image or the repo.
if [ -z "${APP_KEY:-}" ]; then
  KEY_FILE=/app/storage/app/app-key
  [ -f "$KEY_FILE" ] || php artisan key:generate --show > "$KEY_FILE"
  APP_KEY=$(cat "$KEY_FILE")
  export APP_KEY
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate --force
fi

php artisan config:cache >/dev/null
exec "$@"
