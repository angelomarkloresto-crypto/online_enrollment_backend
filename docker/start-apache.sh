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

listen_config=/etc/apache2/ports.conf
vhost_config=/etc/apache2/sites-enabled/000-default.conf

if ! grep -Eq "^[[:space:]]*Listen[[:space:]]+${port}([[:space:]]|$)" "$listen_config"; then
    echo "Apache Listen directive for PORT=${port} was not found in ${listen_config}." >&2
    exit 1
fi
if ! grep -Fqx "<VirtualHost *:${port}>" "$vhost_config"; then
    echo "Apache VirtualHost for PORT=${port} was not found in ${vhost_config}." >&2
    exit 1
fi

echo "Starting Apache on PORT=${port}." >&2
grep -E '^[[:space:]]*Listen[[:space:]]+[0-9]+' "$listen_config" >&2
grep -E '^[[:space:]]*<VirtualHost[[:space:]]+' "$vhost_config" >&2

if ! apache2ctl -t; then
    echo "Apache configuration validation failed for PORT=${port}; refusing to start." >&2
    exit 1
fi

exec apache2-foreground
