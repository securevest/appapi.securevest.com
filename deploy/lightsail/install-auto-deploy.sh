#!/usr/bin/env bash
# One-time: turn on automatic deploys on the server.
#   bash /opt/securevest/app/deploy/lightsail/install-auto-deploy.sh
set -euo pipefail

DIR=/opt/securevest/app/deploy/lightsail

sudo cp "$DIR/securevest-deploy.service" /etc/systemd/system/
sudo cp "$DIR/securevest-deploy.timer" /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now securevest-deploy.timer

# The deploy writes public/release.txt; keep git from listing it as a change.
grep -qx 'public/release.txt' /opt/securevest/app/.git/info/exclude 2>/dev/null \
  || echo 'public/release.txt' >> /opt/securevest/app/.git/info/exclude

touch /opt/securevest/deploy.log
systemctl list-timers securevest-deploy.timer --no-pager
echo
echo "Automatic deploys are on. Watch them with:  tail -f /opt/securevest/deploy.log"
