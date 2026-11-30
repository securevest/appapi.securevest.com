#!/bin/bash
# Runs database migrations inside the app container after each deploy.
# On the Docker platform PHP only exists inside the container, so commands
# run on the server itself (.ebextensions container_commands) cannot use it.
#
# Guard: if the database already has tables but no "migrations" table (it was
# set up some other way), Laravel would try to create every table again. In
# that case this stops WITHOUT changing anything and says so in the log
# (/var/log/eb-hooks.log), and the deploy is marked as failed so it is noticed.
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

STATE="$(docker exec "$CONTAINER" php artisan tinker --execute="echo 'DBSTATE:' . (Illuminate\Support\Facades\Schema::hasTable('migrations') ? 'm1' : 'm0') . (Illuminate\Support\Facades\Schema::hasTable('users') ? 'u1' : 'u0');" 2>&1 | grep -o 'DBSTATE:m[01]u[01]' | tail -1 || true)"

case "$STATE" in
  DBSTATE:m1u1|DBSTATE:m1u0|DBSTATE:m0u0)
    # Normal database, or a brand new empty one.
    echo "Database check passed ($STATE). Running migrations in container $CONTAINER"
    docker exec "$CONTAINER" php artisan migrate --force --isolated --no-interaction
    ;;
  DBSTATE:m0u1)
    echo "STOPPED: the database has tables (users) but no 'migrations' table."
    echo "Migrations were NOT run and nothing was changed."
    echo "The existing migrations must be marked as already applied before migrating. Ask for help with this step."
    exit 1
    ;;
  *)
    echo "STOPPED: could not check the database from the container (no answer)."
    echo "Migrations were NOT run and nothing was changed. Check the database connection settings."
    exit 1
    ;;
esac
