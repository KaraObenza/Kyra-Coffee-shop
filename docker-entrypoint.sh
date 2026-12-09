#!/bin/sh
set -e

PORT="${PORT:-10000}"
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \\*:[^>]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-enabled/*.conf

exec apache2-foreground
