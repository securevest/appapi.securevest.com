#!/usr/bin/env bash
# Nightly backup of SecureVest (run by securevest-backup.timer, 02:30 Lagos).
#
#   1. MySQL dump (consistent, without locking the app)
#   2. The storage volume (KYC documents, card files, logs)
#   3. Both encrypted with the passphrase in /opt/securevest/backup.pass
#   4. Copied to the Lightsail bucket in /opt/securevest/backup.env
#   5. Old copies removed: 7 days on the server, 30 days in the bucket
#
# Restore (on a server with the same setup):
#   gpg --batch --passphrase-file /opt/securevest/backup.pass -d db-....sql.gz.gpg | gunzip \
#     | docker compose ... exec -T mysql sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
#   gpg --batch --passphrase-file /opt/securevest/backup.pass -d storage-....tar.gz.gpg \
#     | docker run --rm -i -v securevest_storage:/data alpine tar xzf - -C /data
set -euo pipefail

STATE=/opt/securevest
DIR=$STATE/backups
PASS=$STATE/backup.pass
REMOTE_ENV=$STATE/backup.env
COMPOSE="docker compose --env-file $STATE/.env -f $STATE/app/deploy/lightsail/docker-compose.yml"
STAMP=$(date -u +%Y%m%d-%H%M)
LOG=$STATE/backup.log

mkdir -p "$DIR"
exec >>"$LOG" 2>&1
echo
echo "===== $(date -u '+%Y-%m-%d %H:%M:%S UTC') backup $STAMP"

[ -s "$PASS" ] || { echo "Missing $PASS"; exit 1; }

DB_FILE=$DIR/db-$STAMP.sql.gz.gpg
FILES_FILE=$DIR/storage-$STAMP.tar.gz.gpg

echo "-- database"
$COMPOSE exec -T mysql sh -c 'exec mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" --single-transaction --quick --routines --triggers --no-tablespaces "$MYSQL_DATABASE"' \
  | gzip -9 \
  | gpg --batch --yes --symmetric --cipher-algo AES256 --passphrase-file "$PASS" -o "$DB_FILE"

echo "-- files"
docker run --rm -v securevest_storage:/data:ro alpine \
  tar czf - -C /data app \
  | gpg --batch --yes --symmetric --cipher-algo AES256 --passphrase-file "$PASS" -o "$FILES_FILE"

# A dump of a working database is never tiny; stop if something went wrong.
DB_SIZE=$(stat -c %s "$DB_FILE")
if [ "$DB_SIZE" -lt 2000 ]; then
  echo "Database backup is only $DB_SIZE bytes; something is wrong. Not uploading."
  exit 1
fi

ls -lh "$DB_FILE" "$FILES_FILE"

if [ -s "$REMOTE_ENV" ]; then
  # shellcheck disable=SC1090
  source "$REMOTE_ENV"
  echo "-- uploading to s3://$BACKUP_BUCKET/"
  AWS="docker run --rm -v $DIR:/b:ro -e AWS_ACCESS_KEY_ID -e AWS_SECRET_ACCESS_KEY -e AWS_DEFAULT_REGION amazon/aws-cli"
  export AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_DEFAULT_REGION
  $AWS s3 cp "/b/$(basename "$DB_FILE")" "s3://$BACKUP_BUCKET/db/" --only-show-errors
  $AWS s3 cp "/b/$(basename "$FILES_FILE")" "s3://$BACKUP_BUCKET/storage/" --only-show-errors

  # Remove bucket copies older than 30 days (names carry the date).
  CUTOFF=$(date -u -d '30 days ago' +%Y%m%d)
  for prefix in db storage; do
    docker run --rm -e AWS_ACCESS_KEY_ID -e AWS_SECRET_ACCESS_KEY -e AWS_DEFAULT_REGION amazon/aws-cli \
      s3 ls "s3://$BACKUP_BUCKET/$prefix/" | awk '{print $4}' | while read -r name; do
        day=$(echo "$name" | grep -oE '[0-9]{8}' | head -1)
        if [ -n "$day" ] && [ "$day" -lt "$CUTOFF" ]; then
          docker run --rm -e AWS_ACCESS_KEY_ID -e AWS_SECRET_ACCESS_KEY -e AWS_DEFAULT_REGION amazon/aws-cli \
            s3 rm "s3://$BACKUP_BUCKET/$prefix/$name" --only-show-errors
          echo "removed old $prefix/$name"
        fi
      done
  done
else
  echo "-- no $REMOTE_ENV: kept on this server only"
fi

# Keep 7 days on the server.
find "$DIR" -name '*.gpg' -mtime +7 -delete

echo "===== backup $STAMP done"
