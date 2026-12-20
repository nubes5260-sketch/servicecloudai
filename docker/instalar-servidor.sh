#!/usr/bin/env bash
# ServiceCloud AI — prepara un servidor Ubuntu 22.04/24.04 limpio (VPS de Hostinger, VM de GCP o EC2 de AWS)
# con la MISMA configuración en todas las nubes, para que la comparación de rendimiento sea justa.
#
# Uso (como root o con sudo, una sola vez):
#   curl -fsSL https://raw.githubusercontent.com/<usuario>/<repo>/main/docker/instalar-servidor.sh -o instalar.sh
#   sudo bash instalar.sh
# o, si ya clonaste el repositorio:  sudo bash docker/instalar-servidor.sh
#
# Qué hace: zona horaria de Lima, 2 GB de swap, Docker Engine + plugin compose, firewall (22, 80, 443)
# y agrega al usuario que lo ejecutó al grupo docker. No toca el código ni el .env.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
  echo "Ejecuta con sudo: sudo bash $0" >&2
  exit 1
fi
USUARIO="${SUDO_USER:-root}"

echo "==> Actualizando el sistema y fijando la zona horaria"
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get upgrade -y
apt-get install -y ca-certificates curl git ufw htop
timedatectl set-timezone America/Lima || true

echo "==> Swap de 2 GB (evita quedarse sin memoria al construir las imágenes)"
if ! swapon --show | grep -q '/swapfile'; then
  fallocate -l 2G /swapfile
  chmod 600 /swapfile
  mkswap /swapfile
  swapon /swapfile
  grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi
sysctl -w vm.swappiness=10 >/dev/null
grep -q 'vm.swappiness' /etc/sysctl.conf || echo 'vm.swappiness=10' >> /etc/sysctl.conf

echo "==> Docker Engine + compose (script oficial)"
if ! command -v docker >/dev/null 2>&1; then
  curl -fsSL https://get.docker.com | sh
fi
systemctl enable --now docker
if [[ "$USUARIO" != "root" ]]; then
  usermod -aG docker "$USUARIO"
fi

echo "==> Firewall del sistema (además del firewall de la nube)"
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable

echo
echo "Listo. Versiones:"
docker --version
docker compose version
echo
echo "Siguientes pasos (cierra y vuelve a abrir la sesión SSH para usar docker sin sudo):"
echo "  git clone <url-del-repositorio> servicecloudai && cd servicecloudai"
echo "  cp .env.produccion.example .env && nano .env      # APP_KEY, APP_URL, DB_PASSWORD, SERVICIOS_CLAVE…"
echo "  docker compose -f compose.prod.yaml -f compose.microservicios.yaml up -d --build"
echo "  docker compose -f compose.prod.yaml -f compose.microservicios.yaml exec app php artisan db:seed --force"
echo "  docker compose -f compose.prod.yaml -f compose.microservicios.yaml restart ia"
