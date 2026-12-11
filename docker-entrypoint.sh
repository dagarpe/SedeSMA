#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-10000}"

# Ajustar Apache al puerto dinámico que asigna Render
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

mkdir -p /var/www/html/data
chown -R www-data:www-data /var/www/html/data
chown www-data:www-data /var/www/html

exec apache2-foreground
