# Observabilidad de ServiceCloud AI

Este directorio reúne lo que vigila el sistema en producción: logs, métricas, el tablero y las alertas.
La aplicación ya trae su parte (salud agregada, logs JSON y el vigilante `salud:vigilar`); los dos scripts de aquí
crean lo que vive en las consolas de Google Cloud y AWS.

| Pieza | Dónde vive | Qué hace |
|---|---|---|
| `GET /api/v1/salud` | Core (Laravel) | Revisa base de datos, caché (Redis), IA y Reportes. Responde 200 si todo está bien y 503 si algo falla. |
| Logs JSON | Pods `app` y `scheduler` (namespace `servicecloud`) | Una línea JSON por evento (`LOG_STDERR_FORMATTER=Monolog\Formatter\JsonFormatter`). |
| `peticion_lenta` / `respuesta_5xx` | Middleware `TiempoRespuesta` | Registra las peticiones de más de `OBSERVABILIDAD_PETICION_LENTA_MS` ms y todo error 5xx. |
| `salud:vigilar` | Scheduler, cada 5 minutos | Envía un correo tras 2 revisiones seguidas con fallas y otro cuando el servicio se recupera. |
| `gcp-monitoreo.sh` | Google Cloud Monitoring | 4 *uptime checks*, 6 políticas de alerta, canal de correo y el tablero «ServiceCloud AI · Operación». |
| `gcp-panel-cloudsql.sh` | Google Cloud Monitoring | Tablero «ServiceCloud AI · Cloud SQL» con 15 mosaicos de la base de datos (sin costo). |
| `aws-alarmas.sh` | Amazon CloudWatch | 3 alarmas de la EC2 (falla del sistema con recuperación automática, CPU alta y créditos de CPU) y el tema SNS de correo. |

## 1. Configurar el correo de alertas de la aplicación

En `k8s/servicecloud.env` (no se sube al repositorio):

```env
OBSERVABILIDAD_ALERTA_CORREO=equipo@ejemplo.com      # varios: separados por coma
OBSERVABILIDAD_PETICION_LENTA_MS=2000
```

Luego se vuelve a desplegar (`bash k8s/desplegar.sh`) para que el Secret tome el valor.
Si la variable queda vacía, `salud:vigilar` solo escribe `alerta_salud` en el log.

## 2. Google Cloud Monitoring (Cloud Shell)

```bash
git clone https://github.com/nubes5260-sketch/servicecloudai.git && cd servicecloudai
bash observabilidad/gcp-monitoreo.sh <instancia-cloud-sql> <correo>
```

El script se puede ejecutar varias veces: si un recurso ya existe, lo deja como está. Crea:

- **Uptime checks** (cada 5 minutos desde Oregón, Iowa y Virginia, con validación TLS):
  `servicecloud-app-salud` (`/api/v1/salud`), `servicecloud-api-ia` (`/api/ia/salud`),
  `servicecloud-api-reportes` (`/api/reportes/salud`) y `servicecloud-landing`.
- **Políticas de alerta** (`gcp/politicas.json`): app caída, landing caída, latencia mayor a 2 s,
  CPU de Cloud SQL mayor a 80 %, más de 300 conexiones y disco de Cloud SQL mayor a 80 %.
  Cada una trae en su documentación los pasos para atender el incidente.
- **Tablero** (`gcp/panel.json`): latencia y disponibilidad de los checks, CPU, conexiones, memoria,
  disco y tráfico de Cloud SQL, y el estado de la alerta de la app.

Costo estimado: unos US$ 0.60 al mes por las 6 condiciones de alerta. Los checks (~105,000 ejecuciones al mes)
caben en el millón gratuito por proyecto.

### Tablero dedicado a Cloud SQL

```bash
bash observabilidad/gcp-panel-cloudsql.sh <instancia-cloud-sql>      # p. ej. servicecloud-db
```

Crea (o reemplaza) el tablero «ServiceCloud AI · Cloud SQL» (`gcp/panel-cloudsql.json`): estado, CPU, memoria y
conexiones en tarjetas; CPU, memoria, conexiones por base, transacciones por segundo, filas procesadas por operación,
operaciones de disco, tráfico de red, disco usado, conexiones nuevas e interbloqueos en gráficos. Los umbrales en rojo
coinciden con las políticas de alerta. Los tableros no tienen costo.

## 3. Amazon CloudWatch (AWS CloudShell, región us-east-2)

```bash
bash observabilidad/aws-alarmas.sh <correo> [ip-de-la-ec2]
```

Después hay que abrir el correo de AWS y pulsar **Confirm subscription**; sin ese paso SNS no entrega las alertas.

| Alarma | Condición | Acción |
|---|---|---|
| `servicecloud-ec2-falla-sistema` | `StatusCheckFailed_System` ≥ 1 durante 2 min | Recupera la instancia en otro hardware y avisa |
| `servicecloud-ec2-cpu-alta` | CPU > 80 % durante 10 min | Avisa |
| `servicecloud-ec2-creditos-cpu` | `CPUCreditBalance` < 30 durante 10 min | Avisa (la t3.medium está por quedarse sin ráfaga) |

Costo estimado: unos US$ 0.30 al mes (3 alarmas estándar); SNS por correo entra en la capa gratuita.

## 4. Consultas útiles en el clúster

```bash
# Estado y consumo de los pods (metrics-server viene con k3s)
kubectl -n servicecloud get pods,hpa
kubectl -n servicecloud top pods

# Solo las peticiones lentas o con error 5xx de la última hora
kubectl -n servicecloud logs deploy/app --since=1h \
  | grep '^{' | jq -c 'select(.message=="peticion_lenta" or .message=="respuesta_5xx") | .context'

# Historial del vigilante de salud
kubectl -n servicecloud logs deploy/scheduler --since=24h \
  | grep '^{' | jq -c 'select(.message|test("salud")) | {hora: .datetime, msg: .message, ctx: .context}'

# Salud agregada desde fuera
curl -s https://app.servicecloud.tech/api/v1/salud | jq
```

## 5. Probarlo en local

```bash
docker compose stop reportes
curl -s localhost:8080/api/v1/salud | jq          # 503, estado "degradado"
docker compose exec -T -e OBSERVABILIDAD_ALERTA_CORREO=equipo@servicecloud.local app php artisan salud:vigilar   # 1.ª falla: no avisa
docker compose exec -T -e OBSERVABILIDAD_ALERTA_CORREO=equipo@servicecloud.local app php artisan salud:vigilar   # 2.ª falla: correo de alerta
docker compose start reportes
docker compose exec -T -e OBSERVABILIDAD_ALERTA_CORREO=equipo@servicecloud.local app php artisan salud:vigilar   # correo de recuperación
```

Los correos se ven en Mailpit: http://localhost:8025.
