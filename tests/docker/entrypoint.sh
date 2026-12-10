#!/bin/sh

echo "initializing the container"
echo "=========================="

APPDIR=/app/tests/_data/testapp
RUNTIMEDIR=/app/tests/_output

cd /app || exit

# The vendor directory is a separate volume (see docker-compose); keep it in sync with composer.lock
echo "Installing composer dependencies"
composer install --no-interaction --no-progress --optimize-autoloader || exit 1

cd $APPDIR || exit

echo "Waiting for database container to be ready..."
php app migrate/wait || echo "Timeout connecting to database."

echo "Migrating database"
php app migrate confirm=yes || exit 1

if [ ! -d "$RUNTIMEDIR/logs" ]; then
  mkdir $RUNTIMEDIR/logs -m 0774
  chgrp www-data $RUNTIMEDIR/logs
fi

git describe --tags --abbrev=1 > /app/version 2>/dev/null || echo "unknown" > /app/version

cd /app || exit
exec php vendor/bin/codecept run unit
