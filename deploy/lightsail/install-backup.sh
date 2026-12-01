#!/usr/bin/env bash
# One-time: turn on nightly backups.
#   bash /opt/securevest/app/deploy/lightsail/install-backup.sh
set -euo pipefail

STATE=/opt/securevest
DIR=$STATE/app/deploy/lightsail

sudo apt-get install -y gnupg >/dev/null

if [ ! -s "$STATE/backup.pass" ]; then
  openssl rand -base64 48 | tr -d '\n' > "$STATE/backup.pass"
  chmod 600 "$STATE/backup.pass"
  echo "Created $STATE/backup.pass. Save a copy in your password manager:"
  echo "  cat $STATE/backup.pass"
  echo "Without it the backups cannot be opened."
fi

sudo cp "$DIR/securevest-backup.service" /etc/systemd/system/
sudo cp "$DIR/securevest-backup.timer" /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now securevest-backup.timer

touch "$STATE/backup.log"
systemctl list-timers securevest-backup.timer --no-pager
echo
echo "Nightly backups are on. Run one now with:  sudo systemctl start securevest-backup.service"
echo "Then check:  tail -20 $STATE/backup.log"
