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

sed -ri "s/^([[:space:]]*Listen[[:space:]]+)[0-9]+([[:space:]]+.*)?$/\1${port}\2/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${port}>/" \
    /etc/apache2/sites-available/000-default.conf

listen_config=/etc/apache2/ports.conf
vhost_config=/etc/apache2/sites-enabled/000-default.conf

if [ ! -f "$listen_config" ]; then
    echo "Apache Listen configuration was not found: ${listen_config}." >&2
    exit 1
fi
if [ ! -f "$vhost_config" ]; then
    echo "Active Apache VirtualHost configuration was not found: ${vhost_config}." >&2
    exit 1
fi

listen_directives=$(grep -E '^[[:space:]]*Listen[[:space:]]+' "$listen_config" || true)
if [ -z "$listen_directives" ] \
    || printf '%s\n' "$listen_directives" \
        | grep -Ev "^[[:space:]]*Listen[[:space:]]+${port}([[:space:]]|$)" >/dev/null; then
    echo "Apache Listen directives do not all match PORT=${port} in ${listen_config}." >&2
    exit 1
fi

vhost_directives=$(grep -E '^[[:space:]]*<VirtualHost[[:space:]]+' "$vhost_config" || true)
if [ -z "$vhost_directives" ] \
    || printf '%s\n' "$vhost_directives" \
        | grep -Ev "^[[:space:]]*<VirtualHost[[:space:]]+\\*:${port}>[[:space:]]*$" >/dev/null; then
    echo "Active Apache VirtualHost directives do not all match PORT=${port} in ${vhost_config}." >&2
    exit 1
fi

echo "Resolved Apache PORT=${port}." >&2
echo "Apache Listen directives from ${listen_config}:" >&2
printf '%s\n' "$listen_directives" >&2
echo "Active Apache VirtualHost directives from ${vhost_config}:" >&2
printf '%s\n' "$vhost_directives" >&2

if ! apache2ctl configtest; then
    echo "Apache configuration validation failed for PORT=${port}; refusing to start." >&2
    exit 1
fi

"${NODE_BINARY:-node}" --version >&2
echo "Starting Apache in the foreground on PORT=${port}." >&2
exec apache2-foreground
