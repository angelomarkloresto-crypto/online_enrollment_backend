#!/bin/sh
set -eu

port="${PORT:-10000}"
case "$port" in
    ""|*[!0-9]*)
        echo "PORT must be an integer." >&2
        exit 1
        ;;
esac
if [ "$port" -lt 1 ] || [ "$port" -gt 65535 ]; then
    echo "PORT must be between 1 and 65535." >&2
    exit 1
fi

mkdir -p /var/www/html/uploads
chown www-data:www-data /var/www/html/uploads

sed -ri "s/^Listen [0-9]+$/Listen ${port}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${port}>/" \
    /etc/apache2/sites-available/000-default.conf

exec apache2-foreground
