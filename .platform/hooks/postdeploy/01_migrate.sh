#!/bin/bash
# Runs database migrations inside the app container after each deploy.
# On the Docker platform PHP only exists inside the container, so commands
# run on the server itself (.ebextensions container_commands) cannot use it.
set -euo pipefail

# The running container that holds the Laravel app (has "artisan" in its working directory).
app_container() {
  for c in $(docker ps -q); do
    if docker exec "$c" sh -c 'test -f artisan' >/dev/null 2>&1; then
      echo "$c"
      return 0
    fi
  done
  return 1
}

CONTAINER="$(app_container)" || { echo "No running Laravel container found"; exit 1; }

echo "Running migrations in container $CONTAINER"
docker exec "$CONTAINER" php artisan migrate --force --isolated --no-interaction
