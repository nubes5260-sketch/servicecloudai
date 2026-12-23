#!/usr/bin/env bash
# ServiceCloud AI — tablero "ServiceCloud AI · Cloud SQL" en Google Cloud Monitoring.
# Ejecutar en Cloud Shell, dentro del proyecto donde está la instancia de Cloud SQL:
#
#   bash observabilidad/gcp-panel-cloudsql.sh <instancia-cloud-sql>      # p. ej. servicecloudsql
#
# Muestra estado, CPU, memoria, disco, conexiones, transacciones, filas procesadas, operaciones de disco,
# red, conexiones nuevas e interbloqueos de la instancia (observabilidad/gcp/panel-cloudsql.json).
# Si el tablero ya existe, lo reemplaza. Los tableros de Cloud Monitoring no tienen costo.
set -euo pipefail

INSTANCIA="${1:?Uso: bash observabilidad/gcp-panel-cloudsql.sh <instancia-cloud-sql>}"
PROYECTO="$(gcloud config get-value project 2>/dev/null)"
[ -n "$PROYECTO" ] || { echo "Configura el proyecto: gcloud config set project <id>"; exit 1; }
DIR="$(cd "$(dirname "$0")" && pwd)"
NOMBRE="ServiceCloud AI · Cloud SQL"

gcloud sql instances describe "$INSTANCIA" --format='value(name)' >/dev/null \
  || { echo "No existe la instancia de Cloud SQL '$INSTANCIA' en $PROYECTO"; exit 1; }
gcloud services enable monitoring.googleapis.com

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
sed -e "s|__DATABASE_ID__|$PROYECTO:$INSTANCIA|g" -e "s|__INSTANCIA__|$INSTANCIA|g" \
  "$DIR/gcp/panel-cloudsql.json" > "$TMP/panel.json"

for viejo in $(gcloud monitoring dashboards list --filter="displayName=\"$NOMBRE\"" --format='value(name)' 2>/dev/null); do
  gcloud monitoring dashboards delete "$viejo" --quiet
done
PANEL="$(gcloud monitoring dashboards create --config-from-file="$TMP/panel.json" --format='value(name)')"

echo "==> Tablero creado: $NOMBRE"
echo "    https://console.cloud.google.com/monitoring/dashboards/builder/${PANEL##*/}?project=$PROYECTO"
