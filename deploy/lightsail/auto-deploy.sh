#!/usr/bin/env bash
# Run every minute by securevest-deploy.timer. Deploys the commit GitHub
# tagged "production" (only done after the tests pass), once.
#
#   /opt/securevest/deployed_sha   the commit running now
#   /opt/securevest/failed_sha     a commit that failed to deploy (not retried
#                                  until a new commit is tagged)
#   /opt/securevest/deploy.log     what happened
set -uo pipefail

APP_DIR=/opt/securevest/app
STATE=/opt/securevest
LOG=$STATE/deploy.log

exec 9>"$STATE/deploy.lock"
flock -n 9 || exit 0   # a deploy is already running

cd "$APP_DIR" || exit 1

WANTED=$(git ls-remote origin refs/tags/production 2>/dev/null | awk '{print $1}')
[ -n "$WANTED" ] || exit 0

CURRENT=$(cat "$STATE/deployed_sha" 2>/dev/null || true)
FAILED=$(cat "$STATE/failed_sha" 2>/dev/null || true)

[ "$WANTED" = "$CURRENT" ] && exit 0
[ "$WANTED" = "$FAILED" ] && exit 0

{
  echo
  echo "===== $(date -u '+%Y-%m-%d %H:%M:%S UTC') deploying $WANTED (was ${CURRENT:-none})"

  git fetch --force origin "refs/tags/production:refs/tags/production" \
    && git reset --hard "$WANTED" \
    && echo "$WANTED" > public/release.txt \
    && bash "$APP_DIR/deploy/lightsail/deploy.sh" --no-pull
  STATUS=$?

  if [ $STATUS -eq 0 ]; then
    echo "$WANTED" > "$STATE/deployed_sha"
    rm -f "$STATE/failed_sha"
    echo "===== deployed $WANTED"
  else
    echo "$WANTED" > "$STATE/failed_sha"
    echo "===== FAILED $WANTED (exit $STATUS); still running ${CURRENT:-nothing}"
  fi
} >>"$LOG" 2>&1
