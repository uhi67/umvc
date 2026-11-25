#!/bin/bash
# Runs the unit tests of the library in docker (test-runner + test-db), without an application.
# Extra arguments are passed to `docker compose up`, e.g. `./run-tests.sh --build`
cd "$(dirname "$0")" || exit 1
if [ ! -f tests/.env ]; then
  cp tests/.env-template tests/.env
fi
if [ ! -f tests/docker-compose.yml ]; then
  cp tests/docker-compose-template.yml tests/docker-compose.yml
fi
docker compose --file tests/docker-compose.yml up "$@" --exit-code-from test-runner test-runner
#docker exec -it umvc-php-1 sh -c "php /app/vendor/bin/codecept run"
