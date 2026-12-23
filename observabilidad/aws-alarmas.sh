#!/usr/bin/env bash
# ServiceCloud AI — alarmas de CloudWatch para la EC2 que ejecuta Kubernetes (k3s).
# Ejecutar UNA vez en AWS CloudShell (región us-east-2):
#
#   bash observabilidad/aws-alarmas.sh <correo-del-equipo> [ip-elastica]
#
# Crea:
#   1. El tema SNS "servicecloud-alertas" con una suscripción por correo (hay que confirmarla
#      desde el enlace que llega al correo).
#   2. Tres alarmas sobre la instancia:
#      - servicecloud-ec2-falla-sistema: falla de hardware o de red de AWS (2 min) -> avisa y
#        RECUPERA la instancia en otro host (misma IP elástica, mismo disco).
#      - servicecloud-ec2-cpu-alta: CPU > 80 % durante 10 min.
#      - servicecloud-ec2-creditos-cpu: créditos de CPU de la t3 por debajo de 30 (la carga
#        sostenida empieza a costar CPU adicional en el modo "unlimited").
# Costo: las métricas básicas de EC2 son gratis; 3 alarmas estándar ~US$ 0.30 al mes.
set -euo pipefail

CORREO="${1:?Uso: bash observabilidad/aws-alarmas.sh <correo> [ip-elastica]}"
IP="${2:-13.58.48.2}"
REGION="${AWS_REGION:-us-east-2}"

INSTANCIA="$(aws ec2 describe-instances --region "$REGION" --filters "Name=ip-address,Values=$IP" \
  --query 'Reservations[0].Instances[0].InstanceId' --output text)"
[ "$INSTANCIA" != "None" ] || { echo "No hay una instancia con la IP $IP en $REGION"; exit 1; }
echo "==> Instancia $INSTANCIA ($IP, $REGION)"

TEMA="$(aws sns create-topic --region "$REGION" --name servicecloud-alertas --query TopicArn --output text)"
SUSCRITO="$(aws sns list-subscriptions-by-topic --region "$REGION" --topic-arn "$TEMA" \
  --query "Subscriptions[?Endpoint=='$CORREO'].SubscriptionArn" --output text)"
if [ -z "$SUSCRITO" ]; then
  aws sns subscribe --region "$REGION" --topic-arn "$TEMA" --protocol email --notification-endpoint "$CORREO" >/dev/null
  echo "    Revisa $CORREO y confirma la suscripción (Confirm subscription)."
fi

alarma() {  # nombre métrica estadística umbral comparación periodos descripción [acciones extra...]
  local nombre="$1" metrica="$2" estadistica="$3" umbral="$4" comparacion="$5" periodos="$6" descripcion="$7"
  shift 7
  aws cloudwatch put-metric-alarm --region "$REGION" --alarm-name "$nombre" --alarm-description "$descripcion" \
    --namespace AWS/EC2 --metric-name "$metrica" --dimensions "Name=InstanceId,Value=$INSTANCIA" \
    --statistic "$estadistica" --period 60 --evaluation-periods "$periodos" --datapoints-to-alarm "$periodos" \
    --threshold "$umbral" --comparison-operator "$comparacion" --treat-missing-data missing \
    --alarm-actions "$TEMA" "$@" --ok-actions "$TEMA"
  echo "    $nombre"
}

echo "==> Alarmas"
alarma servicecloud-ec2-falla-sistema StatusCheckFailed_System Maximum 1 GreaterThanOrEqualToThreshold 2 \
  "Falla de hardware o red de AWS: se recupera la instancia en otro host (misma IP y disco)." \
  "arn:aws:automate:$REGION:ec2:recover"
alarma servicecloud-ec2-cpu-alta CPUUtilization Average 80 GreaterThanThreshold 10 \
  "CPU de la EC2 > 80 % por 10 min: revisar kubectl top pods y el HPA."
alarma servicecloud-ec2-creditos-cpu CPUCreditBalance Minimum 30 LessThanThreshold 10 \
  "Créditos de CPU de la t3 < 30: la carga sostenida genera costo adicional (modo unlimited)."

echo
echo "Listo. CloudWatch > Alarms muestra las 3 alarmas (estado OK o 'Insufficient data' al inicio)."
