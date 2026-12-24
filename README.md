# ServiceCloud AI

Plataforma SaaS multi-organización de **IT Service Management** (mesa de ayuda): tickets con SLA, asignación automática por carga, incidencias, problemas, solicitudes, activos, servicios, contratos y base de conocimiento.

> **Unidad II.** La IA (clasificación de tickets, sugerencias desde la base de conocimiento con RAG, análisis de logs y asistente) se agregó como **microservicios**: API Core (Laravel), API de IA (Python) y API de Reportes (Node.js) detrás  de un API Gateway (Nginx), desplegables en Hostinger, Google Cloud, AWS y Railway para comparar su rendimiento (`docs/DESPLIEGUE-MULTINUBE.md`).

Proyecto N°9 del curso de Nubes (UNS). Laravel 13 · PHP 8.4 · PostgreSQL 17 · Blade + JavaScript vanilla · Python 3.12 (FastAPI, scikit-learn) · Node.js 22 (Express) · Nginx · Docker.

## Requisitos

- **Docker Desktop** (en Windows con WSL 2) y **Git**. No hace falta instalar PHP, Composer ni PostgreSQL.

## Instalación

```powershell
git clone <url-del-repositorio> servicecloudai
cd servicecloudai
copy .env.example .env
docker compose up -d --build
docker compose exec -u root app sh -c "composer install && chown -R www-data:www-data vendor && chmod -R a+rwX storage bootstrap/cache"
docker compose exec -u root app php artisan key:generate
docker compose exec app php artisan migrate:fresh --seed
```

| Servicio | URL |
|---|---|
| Aplicación (directo al Core) | http://localhost:8000 |
| API Gateway (Core + IA + Reportes) | http://localhost:8080 |
| Contrato de la API (Swagger UI + colección Postman) | http://localhost:8080/api/docs |
| API de IA (Swagger) | http://localhost:8001/api/ia/docs |
| API de Reportes | http://localhost:8002/api/reportes/salud |
| pgAdmin | http://localhost:5050 (`admin@servicecloud.ai` / `admin`) |
| Mailpit (correos de las notificaciones) | http://localhost:8025 |
| PostgreSQL | `localhost:5432` (`servicecloud` / `secret`, bases `servicecloud_ai` y `servicecloud_ai_test`) |

El servicio `scheduler` ejecuta las tareas programadas (`sla:revisar` cada 5 min, `tickets:cerrar-resueltos` cada 15 min, estado de contratos a diario y `salud:vigilar` cada 5 min, que avisa por correo si un componente deja de responder).

## Usuarios demo

Contraseña de todos: **`password`**.

| Rol | Correo | Organización |
|---|---|---|
| Administrador SaaS | `admin@servicecloud.ai` | Plataforma |
| Administrador de organización | `rosa.villanueva@andesmarket.pe` | AndesMarket S.A.C. |
| Supervisor | `ana.torres@andesmarket.pe` | AndesMarket S.A.C. |
| Técnico de soporte | `maria.pena@andesmarket.pe` | AndesMarket S.A.C. |
| Solicitante | `lucia.vega@andesmarket.pe` | AndesMarket S.A.C. |
| Técnico (otra organización) | `luis.ramirez@novatech.pe` | Grupo NovaTech |

> **Datos sintéticos.** Todos los datos que carga `migrate:fresh --seed` son ficticios: organizaciones, RUC, personas, correos y teléfonos. Son pocos a propósito: 3 organizaciones, 12 usuarios y 12 tickets escritos a mano, uno por cada situación del flujo (del 00001 al 00012). El caso del enunciado es `TKT-2026-00010`. Se crearon para demostrar y probar el sistema y son coherentes con el dominio ITSM. No corresponden a empresas ni personas reales. La contraseña `password` es solo para la demo.

## Comandos frecuentes

Todo se ejecuta dentro de los contenedores:

> `migrate:fresh --seed` elimina las tablas existentes y las crea de nuevo con datos demo. No lo ejecutes en una base con información que quieras conservar.

| Tarea | Comando |
|---|---|
| Encender / apagar | `docker compose up -d` / `docker compose stop` |
| Reconstruir la base con datos demo | `docker compose exec app php artisan migrate:fresh --seed` |
| Tests (contra `servicecloud_ai_test`) | `docker compose exec app php artisan test` |
| Formato PSR-12 | `docker compose exec -u root app ./vendor/bin/pint` |
| Tests de los microservicios | `docker compose exec -T ia python -m pytest -q` · `docker compose exec -T reportes npm test` |
| Comparar nubes (k6) | `docs/DESPLIEGUE-MULTINUBE.md`, sección 8 |
| Revisar SLA a mano | `docker compose exec app php artisan sla:revisar` |
| Vencer pruebas y renovar planes a mano | `docker compose exec app php artisan suscripciones:revisar` |
| Recordar y cerrar tickets resueltos sin confirmar | `docker compose exec app php artisan tickets:cerrar-resueltos` |
| Agregar un paquete | `docker compose exec -u root app sh -c "composer require vendor/paquete && chown -R www-data:www-data vendor"` |
| Logs | `docker compose logs app --tail=100` |

## Flujo central del negocio

1. El **solicitante** reporta un problema desde "Mis tickets".
2. El sistema calcula la prioridad (impacto × urgencia) y el SLA, y lo **asigna solo** al técnico con menor carga.
3. El **técnico** lo atiende desde su cola de trabajo. Puede pedir información al usuario: el SLA queda en pausa hasta que responda.
4. El técnico lo resuelve y el **solicitante confirma** la solución, o lo reabre si sigue fallando. Si no responde, recibe un recordatorio y el ticket se **cierra solo a las 72 horas** (plazo configurable por organización en Configuración; 0 lo desactiva).
5. El **supervisor** ve la carga del equipo, reasigna, gestiona incidencias, problemas y SLA, y consulta dashboard y reportes.

Cada paso notifica en la campana y, según las preferencias de cada usuario (Configuración > Notificaciones), también **por correo y por WhatsApp** a su celular. El correo no tiene límite; WhatsApp tiene una cuota mensual por plan (100 / 400 / 1,000) porque cada mensaje tiene costo. Configuración en `.env`: `MAIL_*` para el correo y `NOTIFICACIONES_WHATSAPP` (`log`, `waha`, `meta`, `twilio` o `desactivado`) con `WAHA_*` (WAHA en `compose.whatsapp.yaml`: número vinculado por QR, gratis; `php artisan whatsapp:estado` muestra si está vinculado), `META_WHATSAPP_*` (WhatsApp Cloud API de Meta; su número de prueba es gratis para 5 celulares) o `TWILIO_*`. En desarrollo los correos llegan a Mailpit y los WhatsApp se escriben en el log. Cada envío queda en la tabla `entregas_notificaciones`.

## Planes y suscripciones

La raíz (`/`) muestra la landing comercial a los visitantes y el dashboard a quien inició sesión. Desde la landing se elige un plan y se crea la cuenta en `/registro` con **14 días de prueba gratis**. El administrador de la organización gestiona su plan en **Plan y facturación** (`/suscripcion`) con un checkout **simulado**: no hay cobros reales y la tarjeta `4000 0000 0000 0002` siempre se rechaza.

| Plan | Precio mensual (sin IGV) | Incluye |
|---|---|---|
| Starter | S/ 149 | Mesa de ayuda, SLA, base de conocimiento, clasificación con IA · 25 usuarios, 100 activos, 500 tickets/mes, 100 WhatsApp/mes |
| Business | S/ 449 | + RAG, asistente y análisis de logs con IA, reportes, API · 150 usuarios, 1,000 activos, 5,000 tickets/mes, 400 WhatsApp/mes |
| Enterprise | S/ 1,390 | + IA generativa (1,000 respuestas/mes), sin límites, soporte 24x7, 1,000 WhatsApp/mes |

El pago anual cobra 10 meses. Precios, límites y funciones: `app/Support/CatalogoPlanes.php`.

## API REST

API JSON v1 en `/api/v1` con autenticación por token Bearer (Laravel Sanctum). Aplica los mismos permisos, validaciones, SLA y aislamiento por organización que la interfaz web.

| Método | Ruta | Parámetros | Respuesta |
|---|---|---|---|
| `POST` | `/api/v1/token` | `email`, `password`, `dispositivo` | `201` con el token y los datos del usuario; `422` si los datos son inválidos |
| `DELETE` | `/api/v1/token` | — | Revoca el token usado |
| `GET` | `/api/v1/yo` | — | `200` con nombre, correo, rol y organización |
| `GET` | `/api/v1/tickets` | `estado`, `prioridad`, `q`, `por_pagina` (1–100), `page` | `200` con la lista paginada según el rol |
| `GET` | `/api/v1/tickets/{codigo}` | — | `200` con el ticket; `404` si es de otra organización |
| `POST` | `/api/v1/tickets` | `titulo`, `descripcion`, `tipo`, `impacto`, `urgencia` y opcionales | `201` con el ticket, su prioridad, el SLA y el técnico asignado; `422` con errores por campo |

Errores: `401` sin token o token vencido · `403` sin permiso · `404` no existe o pertenece a otra organización · `422` validación · `429` límite de peticiones (`API_RATE_LIMIT`, 600 por minuto por defecto). Prueba rápida:

```bash
curl -X POST http://localhost:8000/api/v1/token -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"ana.torres@andesmarket.pe","password":"password","dispositivo":"curl"}'
curl http://localhost:8000/api/v1/tickets -H "Accept: application/json" -H "Authorization: Bearer <token>"
```

## Base de datos

PostgreSQL 17 con un esquema normalizado de 46 tablas, multi-tenant, con FK compuestas por organización y triggers de integridad. El script reproducible es [`database/sql/servicecloud_ai_schema.sql`](database/sql/servicecloud_ai_schema.sql): lo carga una migración y los seeders agregan los datos demo. El microservicio de IA llena las tablas de inteligencia artificial (`clasificaciones_ia`, `recomendaciones_ia`, `documentos_rag`, `fragmentos_rag`, `conversaciones_ia` y `mensajes_ia`).

## Despliegue

| Ambiente | Archivos |
|---|---|
| Local (virtualizado con Docker) | `compose.yaml` (ver Instalación) |
| Servidor con Docker (VPS) | `compose.prod.yaml` + `compose.https.yaml` (HTTPS con Caddy) y `.env` creado desde `.env.produccion.example` |
| Máquina virtual de Google Compute Engine | Los mismos archivos que el VPS |
| **Microservicios en Hostinger, Google Cloud, AWS y Railway** | `compose.prod.yaml` + `compose.microservicios.yaml` (VMs) o `railway.json` por servicio — guía `docs/DESPLIEGUE-MULTINUBE.md` |
| **Producción en varias nubes (actual)** | App en **Kubernetes** (k3s en AWS EC2), base en **Cloud SQL** (Google Cloud), adjuntos y respaldos en **Cloudflare R2**, landing en el **VPS de Hostinger** (`compose.landing.yaml`) — guía [`k8s/README.md`](k8s/README.md) |

```bash
docker build --target production -t servicecloudai:prod .
```

La imagen arranca en el puerto **8080**, ejecuta las migraciones y cachea la configuración sola. Todo se configura con variables de entorno: plantillas `.env.example` (desarrollo) y `.env.produccion.example` (servidor), sin secretos reales.

En el servidor, la primera vez:

```bash
cp .env.produccion.example .env   # completar APP_KEY, DB_PASSWORD y APP_URL (y DOMINIO para HTTPS)
docker compose -f compose.prod.yaml -f compose.https.yaml up -d --build
docker compose -f compose.prod.yaml exec app php artisan migrate:fresh --seed --force
```

## Arquitectura

- **Microservicios:** API Core (Laravel: web, tickets, SLA, `/api/v1`), API de IA (`servicios/ia`, Python/FastAPI: NLP, RAG, logs, asistente) y API de Reportes (`servicios/reportes`, Node.js/Express: reportes, KPIs, latencia de BD), detrás de un API Gateway (`servicios/gateway`, Nginx). Se autentican entre sí con una clave compartida y propagan el contexto del usuario; si la IA o Reportes caen, el Core sigue funcionando.
- **API REST versionada** (`/api/v1`, `/api/ia/v1`, `/api/reportes/v1`) con el mismo token Bearer. El contrato está en OpenAPI 3.1 (`public/api-docs/openapi.yaml`), se navega en `/api/docs` (Swagger UI) y se prueba con la colección Postman `public/api-docs/ServiceCloudAI.postman_collection.json`; resumen en `docs/API.md`.
- **Contenedores sin estado:** la sesión y la caché van en Redis dentro del clúster (en local, en la base de datos) y la cola en la base de datos; los adjuntos, en un volumen o en almacenamiento de objetos (R2/S3, `ADJUNTOS_DISK=s3`). El programador de tareas corre en su propio contenedor (`scheduler`). Por eso en Kubernetes la app escala con un HPA sin cambiar el código.
- **Clasificación automática con IA:** al crear un ticket, el microservicio de IA lo clasifica (TF-IDF + regresión logística), le asigna la categoría si no tiene y sugiere la prioridad; cada organización puede desactivarlo en Configuración.
- **Observabilidad:** salud agregada en `/api/v1/salud` (base, caché, IA y Reportes), logs JSON con las peticiones lentas y los errores 5xx, alertas por correo desde la app y, en la nube, *uptime checks*, alertas y tablero en Google Cloud Monitoring y alarmas de CloudWatch para la EC2: [`observabilidad/README.md`](observabilidad/README.md).
- **Multi-tenant en la base:** cada registro pertenece a una organización y las FK compuestas impiden mezclar datos entre organizaciones.

## Estructura

```
app/Enums/                Estados, prioridades y tipos (etiqueta + color de badge)
app/Models/               Un modelo por tabla; Concerns/PerteneceAOrganizacion (multi-tenant)
app/Http/Controllers/     Un controlador por módulo (+ Api/ para la API JSON)
app/Http/Requests/        Validación (FormularioTenant valida relaciones de la misma organización)
app/Policies/             Permisos por rol
app/Services/             Tickets, SLA, asignaciones, notificaciones, reportes, dashboard
database/sql/             Esquema v2 (46 tablas) cargado por una migración
servicios/ia/             Microservicio de IA (Python 3.12, FastAPI, scikit-learn)
servicios/reportes/       Microservicio de Reportes (Node.js 22, Express)
servicios/gateway/        API Gateway (Nginx)
observabilidad/           Scripts de alertas y tablero (Google Cloud Monitoring y CloudWatch)
public/api-docs/          Contrato OpenAPI 3.1 y colección Postman
k8s/                      Manifiestos de Kubernetes (k3s), scripts de instalación/despliegue y respaldo a R2
landing/sitio/            Landing estática para Hostinger (php artisan landing:exportar)
database/seeders/         Datos demo sintéticos
resources/views/          Vistas Blade
public/css, public/js     Estilos y JavaScript vanilla
tests/                    Pruebas automatizadas (PHPUnit)
```
