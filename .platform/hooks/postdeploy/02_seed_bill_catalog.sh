#!/bin/bash
# One-off: fills the bill catalog, only while the environment property
# SEED_BILL_CATALOG is "true". Remove the property after one deploy, so later
# deploys never undo price changes made in the dashboard.
set -euo pipefail

FLAG="$(/opt/elasticbeanstalk/bin/get-config environment -k SEED_BILL_CATALOG 2>/dev/null || true)"

if [ "$FLAG" != "true" ]; then
  echo "SEED_BILL_CATALOG is not true; bill catalog left alone."
  exit 0
fi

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

echo "Seeding the bill catalog in container $CONTAINER"
docker exec "$CONTAINER" php artisan db:seed --class=BillCatalogSeeder --force --no-interaction
