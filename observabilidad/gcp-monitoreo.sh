#!/usr/bin/env bash
# ServiceCloud AI — monitoreo y alertas en Google Cloud Monitoring.
# Ejecutar UNA vez en Cloud Shell, dentro del proyecto donde está Cloud SQL:
#
#   bash observabilidad/gcp-monitoreo.sh <instancia-cloud-sql> <correo-del-equipo>
#
# Crea (y si ya existen, los reutiliza):
#   1. Un canal de notificación por correo.
#   2. Cuatro verificaciones de disponibilidad (cada 5 min desde Oregón, Iowa y Virginia):
#      app (/api/v1/salud, exige "estado":"ok"), API de IA, API de Reportes y landing.
#   3. Seis políticas de alerta (observabilidad/gcp/politicas.json): app caída, landing caída,
#      latencia > 2 s, CPU de Cloud SQL > 80 %, conexiones > 300 y disco > 80 %.
#   4. El panel "ServiceCloud AI · Operación" (observabilidad/gcp/panel.json).
# Costo estimado: ~US$ 0.60 al mes (US$ 0.10 por condición de alerta); las ~105 000 verificaciones
# al mes quedan dentro del millón gratuito por proyecto.
set -euo pipefail

INSTANCIA="${1:?Uso: bash observabilidad/gcp-monitoreo.sh <instancia-cloud-sql> <correo>}"
CORREO="${2:?Falta el correo que recibe las alertas}"
DOMINIO_APP="${DOMINIO_APP:-app.servicecloud.tech}"
DOMINIO_LANDING="${DOMINIO_LANDING:-servicecloud.tech}"
PROYECTO="$(gcloud config get-value project 2>/dev/null)"
[ -n "$PROYECTO" ] || { echo "Configura el proyecto: gcloud config set project <id>"; exit 1; }
DATABASE_ID="$PROYECTO:$INSTANCIA"
DIR="$(cd "$(dirname "$0")" && pwd)"
API="https://monitoring.googleapis.com/v3/projects/$PROYECTO"
TOKEN="$(gcloud auth print-access-token)"
REGIONES="usa-oregon,usa-iowa,usa-virginia"

echo "==> Proyecto $PROYECTO · Cloud SQL $DATABASE_ID"
gcloud sql instances describe "$INSTANCIA" --format='value(name)' >/dev/null \
  || { echo "No existe la instancia de Cloud SQL '$INSTANCIA' en $PROYECTO"; exit 1; }
gcloud services enable monitoring.googleapis.com

echo "==> 1/4 Canal de notificación por correo"
CANAL="$(curl -fsS -H "Authorization: Bearer $TOKEN" "$API/notificationChannels" \
  | python3 -c "import sys, json; c = [x['name'] for x in json.load(sys.stdin).get('notificationChannels', []) if x.get('labels', {}).get('email_address') == sys.argv[1]]; print(c[0] if c else '')" "$CORREO")"
if [ -z "$CANAL" ]; then
  CANAL="$(curl -fsS -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' "$API/notificationChannels" \
    -d "{\"type\":\"email\",\"displayName\":\"Equipo ServiceCloud AI\",\"labels\":{\"email_address\":\"$CORREO\"}}" \
    | python3 -c "import sys, json; print(json.load(sys.stdin)['name'])")"
fi
echo "    $CANAL"

verificacion() {  # nombre host ruta [contenido-esperado]
  local nombre="$1" host="$2" ruta="$3" contenido="${4:-}" existente
  existente="$(gcloud monitoring uptime list-configs --filter="displayName=\"$nombre\"" --format='value(name)' | head -1)"
  if [ -z "$existente" ]; then
    local extra=()
    [ -n "$contenido" ] && extra=(--matcher-type=contains-string "--matcher-content=$contenido")
    existente="$(gcloud monitoring uptime create "$nombre" --resource-type=uptime-url \
      --resource-labels="host=$host,project_id=$PROYECTO" --protocol=https --port=443 --path="$ruta" \
      --validate-ssl=true --period=5 --timeout=10 --regions="$REGIONES" "${extra[@]}" --format='value(name)')"
  fi
  echo "${existente##*/}"
}

echo "==> 2/4 Verificaciones de disponibilidad"
CHECK_SALUD="$(verificacion servicecloud-app-salud "$DOMINIO_APP" /api/v1/salud '"estado":"ok"')"
CHECK_IA="$(verificacion servicecloud-api-ia "$DOMINIO_APP" /api/ia/salud '"estado":"ok"')"
CHECK_REPORTES="$(verificacion servicecloud-api-reportes "$DOMINIO_APP" /api/reportes/salud '"estado":"ok"')"
CHECK_LANDING="$(verificacion servicecloud-landing "$DOMINIO_LANDING" /)"
echo "    salud=$CHECK_SALUD ia=$CHECK_IA reportes=$CHECK_REPORTES landing=$CHECK_LANDING"

echo "==> 3/4 Políticas de alerta"
TMP="$(mktemp -d)"
sed -e "s|__CANAL__|$CANAL|g" -e "s|__CHECK_SALUD__|$CHECK_SALUD|g" -e "s|__CHECK_LANDING__|$CHECK_LANDING|g" \
    -e "s|__DATABASE_ID__|$DATABASE_ID|g" "$DIR/gcp/politicas.json" > "$TMP/politicas.json"
TOTAL="$(python3 -c "import json, sys; print(len(json.load(open(sys.argv[1]))))" "$TMP/politicas.json")"
POLITICA_SALUD=""
for i in $(seq 0 $((TOTAL - 1))); do
  python3 -c "import json, sys; json.dump(json.load(open(sys.argv[1]))[int(sys.argv[2])], open(sys.argv[3], 'w'))" "$TMP/politicas.json" "$i" "$TMP/p$i.json"
  NOMBRE="$(python3 -c "import json, sys; print(json.load(open(sys.argv[1]))['displayName'])" "$TMP/p$i.json")"
  ID="$(gcloud monitoring policies list --filter="displayName=\"$NOMBRE\"" --format='value(name)' | head -1)"
  [ -n "$ID" ] || ID="$(gcloud monitoring policies create --policy-from-file="$TMP/p$i.json" --format='value(name)')"
  echo "    $NOMBRE"
  [ "$i" -eq 0 ] && POLITICA_SALUD="$ID"
done

echo "==> 4/4 Panel"
sed -e "s|__DATABASE_ID__|$DATABASE_ID|g" -e "s|__POLITICA_SALUD__|$POLITICA_SALUD|g" "$DIR/gcp/panel.json" > "$TMP/panel.json"
PANEL="$(gcloud monitoring dashboards list --filter='displayName="ServiceCloud AI · Operación"' --format='value(name)')"
if [ -n "$PANEL" ]; then
  echo "    El panel ya existe (bórralo en la consola si quieres recrearlo)."
else
  gcloud monitoring dashboards create --config-from-file="$TMP/panel.json" --format='value(name)'
fi
rm -rf "$TMP"

cat <<FIN

Listo. Revisa en la consola de Google Cloud:
  - Monitoring > Uptime checks: 4 verificaciones (verdes en unos 5 minutos).
  - Monitoring > Alerting: 6 políticas con el canal $CORREO.
  - Monitoring > Dashboards > "ServiceCloud AI · Operación".
Para probar una alerta: kubectl -n servicecloud scale deploy/reportes --replicas=0  (y luego --replicas=1).
FIN
