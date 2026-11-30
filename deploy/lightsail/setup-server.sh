#!/usr/bin/env bash
# One-time setup of a fresh Lightsail Ubuntu 24.04 instance for SecureVest.
# Run as the ubuntu user:  bash setup-server.sh
set -euo pipefail

echo "==> Updating packages"
sudo apt-get update -y
sudo DEBIAN_FRONTEND=noninteractive apt-get upgrade -y
sudo DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl git unattended-upgrades fail2ban

echo "==> Installing Docker"
if ! command -v docker >/dev/null; then
  curl -fsSL https://get.docker.com | sudo sh
fi
sudo usermod -aG docker "$USER"

echo "==> 2GB swap (protects MySQL from running out of memory during builds)"
if ! sudo swapon --show | grep -q /swapfile; then
  sudo fallocate -l 2G /swapfile
  sudo chmod 600 /swapfile
  sudo mkswap /swapfile
  sudo swapon /swapfile
  echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab >/dev/null
fi

echo "==> SSH: keys only, no root login"
sudo sed -i 's/^#\?PasswordAuthentication .*/PasswordAuthentication no/' /etc/ssh/sshd_config
sudo sed -i 's/^#\?PermitRootLogin .*/PermitRootLogin no/' /etc/ssh/sshd_config
sudo systemctl restart ssh || sudo systemctl restart sshd

echo "==> Automatic security updates"
sudo dpkg-reconfigure -f noninteractive unattended-upgrades

echo "==> App folder"
sudo mkdir -p /opt/securevest
sudo chown "$USER":"$USER" /opt/securevest

echo "==> Deploy key for GitHub (read-only)"
if [ ! -f ~/.ssh/securevest_deploy ]; then
  ssh-keygen -t ed25519 -N "" -f ~/.ssh/securevest_deploy -C "securevest-lightsail"
  cat >> ~/.ssh/config <<CFG
Host github.com
  IdentityFile ~/.ssh/securevest_deploy
  IdentitiesOnly yes
CFG
fi

echo
echo "Done. Next:"
echo "  1. Add this public key to the API repo on GitHub: Settings > Deploy keys > Add (read-only):"
echo
cat ~/.ssh/securevest_deploy.pub
echo
echo "  2. Log out and back in (so docker works without sudo)."
