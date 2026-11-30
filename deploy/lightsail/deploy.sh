#!/usr/bin/env bash
# Build and start SecureVest from the code in /opt/securevest/app, then run
# migrations. Run on the server:  bash /opt/securevest/app/deploy/lightsail/deploy.sh
set -euo pipefail

APP_DIR=/opt/securevest/app
ENV_FILE=/opt/securevest/.env
COMPOSE="docker compose --env-file $ENV_FILE -f $APP_DIR/deploy/lightsail/docker-compose.yml"

[ -f "$ENV_FILE" ] || { echo "Missing $ENV_FILE (copy deploy/lightsail/env.production.example)"; exit 1; }

cd "$APP_DIR"

if [ "${1:-}" != "--no-pull" ]; then
  echo "==> Pulling latest main"
  git fetch origin main
  git reset --hard origin/main
fi

echo "==> Building images"
$COMPOSE build

echo "==> Starting"
$COMPOSE up -d --remove-orphans

echo "==> Waiting for the app"
for i in $(seq 1 30); do
  $COMPOSE exec -T app php artisan --version >/dev/null 2>&1 && break
  sleep 2
done

echo "==> Migrations"
$COMPOSE exec -T app php artisan migrate --force

echo "==> Caches"
$COMPOSE exec -T app php artisan config:cache
$COMPOSE exec -T app php artisan route:cache
$COMPOSE exec -T worker php artisan config:cache
$COMPOSE restart worker

echo "==> Cleaning old images"
docker image prune -f >/dev/null

echo "==> Health"
sleep 3
curl -s -o /dev/null -w "https://api.securevests.com/up -> %{http_code}\n" https://api.securevests.com/up || true
