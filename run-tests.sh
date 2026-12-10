#!/bin/bash
# Runs the static checks (php lint + phpstan) and the unit tests of the library in docker (test-runner + test-db),
# without an application.
# Extra arguments are passed to `docker compose up`, e.g. `./run-tests.sh --build`
# Set SKIP_STATIC_CHECKS=1 to skip the static checks, e.g. `SKIP_STATIC_CHECKS=1 ./run-tests.sh`
cd "$(dirname "$0")" || exit 1
if [ ! -f tests/.env ]; then
  cp tests/.env-template tests/.env
fi
if [ ! -f tests/docker-compose.yml ]; then
  cp tests/docker-compose-template.yml tests/docker-compose.yml
fi
COMPOSE="docker compose --file tests/docker-compose.yml"

if [ "${SKIP_STATIC_CHECKS:-0}" != "1" ]; then
  BUILD=
  for arg in "$@"; do
    [ "$arg" = "--build" ] && BUILD=--build
  done
  echo "Running static checks (php lint + phpstan)"
  echo "=========================================="
  # The database is not needed for the static checks
  $COMPOSE run --rm --no-deps $BUILD --entrypoint sh test-runner \
    -c "composer install --no-interaction --no-progress --optimize-autoloader && composer check" || exit 1
fi

$COMPOSE up "$@" --exit-code-from test-runner test-runner
#docker exec -it umvc-php-1 sh -c "php /app/vendor/bin/codecept run"
