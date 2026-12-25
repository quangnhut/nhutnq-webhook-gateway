#!/bin/sh
# Cache config, routes, views and events with this container's environment, then run the command.
set -e

php artisan optimize --no-interaction

exec "$@"
