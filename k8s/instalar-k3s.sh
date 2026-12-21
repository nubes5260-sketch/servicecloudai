#!/usr/bin/env bash
# ServiceCloud AI — instala Kubernetes (k3s) en la EC2 de AWS, una sola vez.
#
#   sudo bash k8s/instalar-k3s.sh
#
# k3s es una distribución de Kubernetes certificada por la CNCF, liviana (un solo binario) e incluye Traefik
# (Ingress en 80/443), CoreDNS, metrics-server (para el HPA) y local-path (volúmenes). Además instala
# cert-manager (certificados de Let's Encrypt) y deja kubectl listo para el usuario que ejecutó sudo.
# Antes: detener el despliegue con Docker Compose (docker compose down), porque Traefik necesita los puertos 80 y 443.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
  echo "Ejecuta con sudo: sudo bash $0" >&2
  exit 1
fi
USUARIO="${SUDO_USER:-root}"
HOGAR="$(getent passwd "$USUARIO" | cut -d: -f6)"
RAIZ="$(cd "$(dirname "$0")/.." && pwd)"

if [[ -n "$(ss -Hltn '( sport = :80 or sport = :443 )')" ]] && ! command -v k3s >/dev/null 2>&1; then
  echo "Los puertos 80/443 están ocupados (¿sigue levantado Docker Compose?)." >&2
  echo "Detenlo primero sin borrar volúmenes:  docker compose down" >&2
  exit 1
fi

echo "==> Instalando k3s (canal estable)"
if ! command -v k3s >/dev/null 2>&1; then
  curl -sfL https://get.k3s.io | INSTALL_K3S_EXEC="--write-kubeconfig-mode 600" sh -
fi
export KUBECONFIG=/etc/rancher/k3s/k3s.yaml

echo "==> Firewall: permitir la red interna de los pods (10.42.0.0/16) y de los servicios (10.43.0.0/16)"
if command -v ufw >/dev/null 2>&1; then
  ufw allow from 10.42.0.0/16 to any >/dev/null
  ufw allow from 10.43.0.0/16 to any >/dev/null
  # Tráfico reenviado hacia y desde los pods (Traefik → pods, pods → Cloud SQL y R2)
  ufw route allow from 10.42.0.0/16 to any >/dev/null
  ufw route allow from any to 10.42.0.0/16 >/dev/null
fi

echo "==> kubectl para el usuario ${USUARIO}"
install -d -m 700 -o "$USUARIO" -g "$USUARIO" "${HOGAR}/.kube"
install -m 600 -o "$USUARIO" -g "$USUARIO" /etc/rancher/k3s/k3s.yaml "${HOGAR}/.kube/config"
grep -q 'KUBECONFIG=' "${HOGAR}/.bashrc" 2>/dev/null || echo 'export KUBECONFIG="$HOME/.kube/config"' >> "${HOGAR}/.bashrc"

echo "==> Esperando a que el nodo esté listo"
until [[ "$(kubectl get nodes --no-headers 2>/dev/null)" == *' Ready '* ]]; do sleep 3; done
kubectl get nodes

echo "==> cert-manager (${CERT_MANAGER_VERSION:-última versión})"
if [[ -n "${CERT_MANAGER_VERSION:-}" ]]; then
  URL_CM="https://github.com/cert-manager/cert-manager/releases/download/${CERT_MANAGER_VERSION}/cert-manager.yaml"
else
  URL_CM="https://github.com/cert-manager/cert-manager/releases/latest/download/cert-manager.yaml"
fi
kubectl apply -f "$URL_CM"
kubectl -n cert-manager rollout status deployment/cert-manager-webhook --timeout=300s
# El webhook tarda unos segundos más en aceptar recursos después de estar "Ready"
for _ in $(seq 1 20); do
  kubectl apply -f "${RAIZ}/k8s/cert-manager/emisor.yaml" && break
  sleep 6
done

echo
echo "Listo: Kubernetes (k3s) y cert-manager instalados."
echo "Cierra y vuelve a abrir la sesión SSH (o ejecuta: export KUBECONFIG=~/.kube/config) y sigue con:"
echo "  cp k8s/servicecloud.env.example k8s/servicecloud.env && nano k8s/servicecloud.env"
echo "  bash k8s/desplegar.sh"
