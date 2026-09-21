#!/bin/sh
set -e

# Ensure writable directories are owned by www-data (ignoring read-only mounts like qz)
chown -R www-data:www-data /var/www/html/storage/logs /var/www/html/storage/framework /var/www/html/storage/app /var/www/html/bootstrap/cache 2>/dev/null || true
chmod -R 775 /var/www/html/storage/logs /var/www/html/storage/framework /var/www/html/storage/app /var/www/html/bootstrap/cache 2>/dev/null || true

exec "$@"
