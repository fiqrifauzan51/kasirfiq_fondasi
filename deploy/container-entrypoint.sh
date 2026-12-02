#!/bin/sh
set -eu

PORT="${PORT:-80}"
case "$PORT" in
    ''|*[!0-9]*)
        echo "PORT must be a number." >&2
        exit 64
        ;;
esac
if [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then
    echo "PORT must be between 1 and 65535." >&2
    exit 64
fi

sed "s/__PORT__/$PORT/g" /etc/apache2/ports.conf.template > /etc/apache2/ports.conf
sed "s/__PORT__/$PORT/g" \
    /etc/apache2/sites-available/000-default.conf.template \
    > /etc/apache2/sites-available/000-default.conf

exec /usr/local/bin/docker-php-entrypoint "$@"
