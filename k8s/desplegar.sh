#!/usr/bin/env bash
# ServiceCloud AI — construye las imágenes en el servidor, las carga en k3s y despliega (o actualiza) todo.
# Se ejecuta la primera vez y después de cada "git pull":
#
#   bash k8s/desplegar.sh
#
# Pasos: 1) docker build de las 4 imágenes, 2) importarlas en el containerd de k3s, 3) Secret desde
# k8s/servicecloud.env, 4) Job de migraciones contra Cloud SQL, 5) kubectl apply -k k8s y reinicio ordenado.
set -euo pipefail
cd "$(dirname "$0")/.."

NS=servicecloud
ENV_FILE=k8s/servicecloud.env
export KUBECONFIG="${KUBECONFIG:-$HOME/.kube/config}"

if [[ ! -f "$ENV_FILE" ]]; then
  echo "Falta ${ENV_FILE}: cp k8s/servicecloud.env.example ${ENV_FILE} y completa los valores." >&2
  exit 1
fi
chmod 600 "$ENV_FILE"
if grep -qE '^[A-Z_]+=.*<[^>]+>' "$ENV_FILE"; then
  echo "Hay valores sin completar (<...>) en ${ENV_FILE}:" >&2
  grep -nE '^[A-Z_]+=.*<[^>]+>' "$ENV_FILE" | cut -d= -f1 >&2
  exit 1
fi
if grep -qE '^[A-Z_]+="' "$ENV_FILE"; then
  echo "Quita las comillas de los valores en ${ENV_FILE} (Kubernetes las guardaría como parte del valor):" >&2
  grep -nE '^[A-Z_]+="' "$ENV_FILE" | cut -d= -f1 >&2
  exit 1
fi

echo "==> 1/5 Construyendo imágenes"
docker build --target production -t servicecloudai:prod .
docker build -t servicecloudai-gateway:prod servicios/gateway
docker build -t servicecloudai-ia:prod servicios/ia
docker build -t servicecloudai-reportes:prod servicios/reportes

echo "==> 2/5 Importando imágenes en k3s"
docker save servicecloudai:prod servicecloudai-gateway:prod servicecloudai-ia:prod servicecloudai-reportes:prod \
  | sudo k3s ctr images import -
docker image prune -f >/dev/null

echo "==> 3/5 Secret con la configuración (${ENV_FILE})"
kubectl apply -f k8s/namespace.yaml
kubectl -n "$NS" create secret generic servicecloud-env --from-env-file="$ENV_FILE" \
  --dry-run=client -o yaml | kubectl apply -f -

echo "==> 4/5 Migraciones de la base (Cloud SQL)"
kubectl -n "$NS" delete job migrar --ignore-not-found --wait=true
kubectl apply -f k8s/trabajos/migrar.yaml
if ! kubectl -n "$NS" wait --for=condition=complete job/migrar --timeout=600s; then
  echo "Las migraciones fallaron:" >&2
  kubectl -n "$NS" logs job/migrar --tail=60 >&2 || true
  exit 1
fi
kubectl -n "$NS" logs job/migrar --tail=20 || true

echo "==> 5/5 Aplicando manifiestos y reiniciando los servicios"
kubectl apply -k k8s
# La app usa Redis para caché y sesiones: debe estar listo antes de reiniciarla
kubectl -n "$NS" rollout status deployment/redis --timeout=300s
kubectl -n "$NS" rollout restart deployment app scheduler ia reportes gateway
for d in app ia reportes gateway scheduler; do
  kubectl -n "$NS" rollout status "deployment/${d}" --timeout=600s
done

echo
kubectl -n "$NS" get pods,svc,ingress,hpa
echo
echo "Desplegado. Comprueba: curl -I https://app.servicecloud.tech/up"
