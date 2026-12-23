# ServiceCloud AI en varias nubes con Kubernetes

El mismo código se despliega de dos formas: **distribuido en la nube** (esta guía, `app.servicecloud.tech`) y
**todo en uno en Hostinger** (`servicecloud.tech`, Fase 7), para comparar ambos. En la nube, cada parte vive en un
proveedor distinto:

| Parte | Dónde | Servicio |
|---|---|---|
| Sistema completo todo en uno `servicecloud.tech` (línea base de la comparativa) | **Hostinger** | VPS KVM 1 con Docker Compose y Caddy (`.env.hostinger.example`, Fase 7) |
| Aplicación `app.servicecloud.tech`: API Core, IA, Reportes, gateway, programador y WhatsApp | **AWS** | EC2 t3.medium (us-east-2, Ohio) con **Kubernetes (k3s)** |
| Base de datos PostgreSQL 17 | **Google Cloud** | **Cloud SQL** en us-east5 (Columbus, Ohio, junto a AWS) |
| Adjuntos de tickets y respaldos de la base | **Cloudflare** | **R2** (almacenamiento de objetos compatible con S3) |

```
Usuarios ──▶ servicecloud.tech ──▶ Hostinger VPS: Caddy ─▶ gateway ─▶ app · ia · reportes · scheduler · pgsql
   │                               (todo en uno, Docker Compose; Fase 7)
   ▼
app.servicecloud.tech ──▶ AWS EC2 · k3s
                           Traefik (Ingress, HTTPS con cert-manager)
                             └▶ gateway ─▶ app (HPA 1-3) · ia (HPA 1-2) · reportes (HPA 1-2)
                                scheduler · redis (caché y sesiones) · waha (volumen) · CronJob respaldo-bd
                                   │ SSL                          │ S3 API
                                   ▼                              ▼
                       Google Cloud SQL (PostgreSQL 17)   Cloudflare R2: servicecloud-adjuntos
                                   └──── pg_dump diario ─────▶ servicecloud-respaldos
```

Como los pods no guardan nada (la base está en Cloud SQL y los archivos en R2), Kubernetes puede crear, quitar
o reemplazar copias sin perder datos. Los respaldos quedan en una nube distinta de la que guarda la base.

## Archivos

| Archivo | Qué es |
|---|---|
| `namespace.yaml` | Espacio de nombres `servicecloud` |
| `app.yaml` | Deployment + Service de la API Core (Laravel) y Deployment del programador (`schedule:work`) |
| `microservicios.yaml` | Deployments + Services de IA, Reportes y gateway |
| `redis.yaml` | Redis dentro del clúster: caché, sesiones y límite de peticiones (no van a Cloud SQL) |
| `waha.yaml` | WhatsApp (WAHA) con un volumen persistente para la sesión |
| `hpa.yaml` | Escalado automático por CPU (app 1-3 copias, ia y reportes 1-2) |
| `ingress.yaml` | Entrada pública por Traefik con HTTPS y redirección de HTTP a HTTPS |
| `respaldo.yaml` | CronJob diario (3:00 a. m. de Lima): `pg_dump` de Cloud SQL → R2 |
| `trabajos/migrar.yaml` | Job de migraciones (`php artisan migrate --force`) antes de cada despliegue |
| `cert-manager/emisor.yaml` | Emisor de certificados de Let's Encrypt |
| `servicecloud.env.example` | Plantilla de la configuración (se convierte en el Secret `servicecloud-env`) |
| `instalar-k3s.sh` | Instala k3s y cert-manager en la EC2 (una vez) |
| `desplegar.sh` | Construye las imágenes, las carga en k3s, migra y despliega (cada actualización) |

## Puesta en marcha (orden recomendado)

Corte estimado del servicio: 20-30 minutos (fase 3). Los volúmenes de Docker no se borran en ningún paso, así que
siempre se puede volver atrás (ver "Reversión").

### Fase 1. Cloud SQL (consola de Google Cloud)

1. **SQL → Crear instancia → PostgreSQL**. Edición **Enterprise**, versión **PostgreSQL 17**, ID `servicecloudsql`,
   contraseña del usuario `postgres` (guárdala), región **us-east5 (Columbus)**, zona única.
2. Máquina: **db-g1-small** (1 vCPU compartida, 1.7 GB; admite 50 conexiones). La db-f1-micro es más barata pero
   solo admite 25 conexiones y se queda corta con varias copias de la app. Almacenamiento SSD de 10 GB con aumento automático.
3. **Conexiones**: IP pública activada; en **Redes autorizadas** agrega `aws-ec2` = `13.58.48.2/32` (IP elástica de AWS).
4. **Protección de datos**: respaldos automáticos y recuperación de un momento determinado activados; protección contra
   eliminación activada.
5. Crear. Luego, en la instancia: **Conexiones → Seguridad → Solo permitir conexiones SSL**.
6. **Bases de datos → Crear**: `servicecloud_ai`. **Usuarios → Agregar** (autenticación integrada): `servicecloud` con una
   contraseña nueva (`openssl rand -hex 16`).
7. Anota la **IP pública** de la instancia (Descripción general).

### Fase 2. Cloudflare R2 (panel de Cloudflare)

1. **R2 Object Storage**: actívalo (pide un medio de pago aunque se use el nivel gratuito: 10 GB al mes y descarga sin costo).
2. Crea dos buckets privados: `servicecloud-adjuntos` y `servicecloud-respaldos` (ubicación: Este de Norteamérica).
3. En `servicecloud-respaldos` → **Configuración → Reglas de ciclo de vida**: eliminar objetos con prefijo `postgres/`
   después de **30 días**.
4. **Administrar tokens de API de R2 → Crear token**: permiso **Object Read & Write**, solo para esos dos buckets.
   Copia el **Access Key ID**, el **Secret Access Key** y el endpoint `https://<ID de cuenta>.r2.cloudflarestorage.com`
   (el secreto se muestra una sola vez).

### Fase 3. Datos: adjuntos a R2 y base a Cloud SQL (en la EC2, todavía con Docker Compose)

```bash
cd ~/servicecloudai && git pull
nano .env        # agrega las variables de R2 (deja ADJUNTOS_DISK=local por ahora):
#   AWS_ACCESS_KEY_ID=...  AWS_SECRET_ACCESS_KEY=...  AWS_DEFAULT_REGION=auto
#   AWS_BUCKET=servicecloud-adjuntos  AWS_ENDPOINT=https://<ID de cuenta>.r2.cloudflarestorage.com
#   AWS_USE_PATH_STYLE_ENDPOINT=true  AWS_REQUEST_CHECKSUM_CALCULATION=when_required
#   AWS_RESPONSE_CHECKSUM_VALIDATION=when_required
docker compose up -d --build --force-recreate

# Modo mantenimiento: nadie escribe mientras se copian los datos
docker compose exec app php artisan down
docker compose exec app php artisan adjuntos:migrar --simular
docker compose exec app php artisan adjuntos:migrar           # copia los adjuntos a R2 (no borra los locales)
docker compose stop app scheduler gateway ia reportes waha     # pgsql sigue encendido

# Copia de la base actual (formato comprimido) y restauración en Cloud SQL
docker compose exec -T pgsql pg_dump -U servicecloud -d servicecloud_ai -Fc --no-owner --no-privileges > ~/migracion.dump
ls -lh ~/migracion.dump
read -rsp "Contraseña de servicecloud en Cloud SQL: " PGPASSWORD; echo; export PGPASSWORD
CLOUDSQL=<IP pública de Cloud SQL>
docker run --rm -e PGPASSWORD -e PGSSLMODE=require -v ~/:/r postgres:17-alpine \
  pg_restore -h $CLOUDSQL -U servicecloud -d servicecloud_ai --no-owner --no-privileges /r/migracion.dump

# Verificación: los mismos números en las dos bases
Q="select (select count(*) from organizaciones) org, (select count(*) from usuarios) usu, (select count(*) from tickets) tic, (select count(*) from tickets_adjuntos) adj"
docker compose exec -T pgsql psql -U servicecloud -d servicecloud_ai -c "$Q"
docker run --rm -e PGPASSWORD -e PGSSLMODE=require postgres:17-alpine psql -h $CLOUDSQL -U servicecloud -d servicecloud_ai -c "$Q"
```

### Fase 4. Kubernetes en la EC2

1. **DNS** (hPanel de Hostinger → Dominios → servicecloud.tech → DNS): registro **A** `app` → `13.58.48.2`, TTL 300.
   Comprueba con `nslookup app.servicecloud.tech 8.8.8.8`.
2. Apaga Docker Compose **sin borrar volúmenes** (son la vía de regreso) e instala k3s:

```bash
docker compose down                 # SIN -v
sudo bash k8s/instalar-k3s.sh
exit                                # vuelve a entrar por SSH para que kubectl quede configurado
```

3. Configuración y despliegue:

```bash
cd ~/servicecloudai
cp k8s/servicecloud.env.example k8s/servicecloud.env
grep -E '^(APP_KEY|SERVICIOS_CLAVE|MAIL_|WAHA_)' .env    # valores a reutilizar (escríbelos SIN comillas)
nano k8s/servicecloud.env
bash k8s/desplegar.sh
kubectl -n servicecloud get certificate          # READY = True en 1-2 minutos
curl -I https://app.servicecloud.tech/up
```

4. **WhatsApp**: en el celular del número secundario, **Dispositivos vinculados** → cierra la sesión anterior. Luego:

```bash
kubectl -n servicecloud logs -f deploy/waha       # escanea el QR; Ctrl+C al ver WORKING
kubectl -n servicecloud exec deploy/app -- php artisan whatsapp:estado --probar=51XXXXXXXXX
```

5. **Respaldo de prueba** a R2:

```bash
kubectl -n servicecloud create job --from=cronjob/respaldo-bd respaldo-prueba
kubectl -n servicecloud logs -f job/respaldo-prueba
```

### Fase 5. Landing en Hostinger

> Reemplazada por la Fase 7, que vuelve a poner el sistema completo en el VPS.

1. **DNS**: registros **A** `@` y `www` → IP del VPS de Hostinger (`179.197.80.201`), TTL 300; sin registros AAAA.
2. En el VPS:

```bash
cd ~/servicecloudai
docker compose down                                # la app anterior, SIN -v
git pull
docker compose -f compose.landing.yaml up -d
docker compose -f compose.landing.yaml logs -f landing   # "certificate obtained successfully"
```

Si cambian los precios: `php artisan landing:exportar --app-url=https://app.servicecloud.tech` en local, commit,
y `git pull` en el VPS (no hace falta reiniciar Caddy).

### Fase 6. Google Cloud

Detén (o elimina después de la presentación) la VM `servicecloud-vm`: ya no se usa, la base vive en Cloud SQL.
Si la eliminas, libera también la IP estática `servicecloud-ip`, que se cobra aunque no esté asignada.

### Fase 7. Sistema completo en Hostinger (comparativa todo en uno frente a la nube)

Para comparar el mismo sistema en un solo servidor con la arquitectura distribuida, el VPS de Hostinger vuelve a
ejecutar **todo**: landing, Core, IA, Reportes, gateway, programador y PostgreSQL, con HTTPS de Caddy, en
`https://servicecloud.tech`. La raíz `/` muestra la landing a los visitantes, y «Iniciar sesión» y «Probar gratis»
se quedan en el mismo servidor. La nube sigue en `https://app.servicecloud.tech` sin cambios de arquitectura.

| | Hostinger (todo en uno) | Nube distribuida |
|---|---|---|
| URL | `https://servicecloud.tech` | `https://app.servicecloud.tech` |
| Orquestación | Docker Compose (4 archivos) | Kubernetes (k3s) |
| Base de datos | Contenedor `pgsql` en el mismo VPS | Cloud SQL (Google Cloud) |
| Adjuntos | Volumen local | Cloudflare R2 |
| Avisos | Solo en el log (para no duplicar los de la nube) | Correo y WhatsApp |

1. En el VPS de Hostinger:

```bash
cd ~/servicecloudai
docker compose -f compose.landing.yaml down          # libera los puertos 80 y 443 (SIN -v)
git pull
docker volume ls | grep servicecloudai-prod          # pgdata, storage y caddy_data del sistema anterior
cp .env .env.antes-fase7                             # copia del .env anterior
grep -E '^(APP_KEY|DB_PASSWORD|SERVICIOS_CLAVE)=' .env.antes-fase7
cp .env.hostinger.example .env
nano .env                                            # pegar esos tres valores en los <...>
docker compose up -d --build                         # 5 a 10 min la primera vez (1 vCPU)
docker compose ps                                    # app healthy; caddy, gateway, ia, reportes, scheduler, pgsql Up
docker compose logs caddy | grep -i certificate      # certificado de servicecloud.tech
curl -s https://servicecloud.tech/api/v1/salud       # {"estado":"ok", ...}
```

La app aplica sola las migraciones pendientes al arrancar. Si `pgdata` no existía (base vacía), carga los datos
de demostración **una sola vez**: `docker compose exec app php artisan db:seed --force`.

2. (Opcional) Los mismos datos que la nube, para comparar con igual volumen: descarga el último respaldo de R2
(ver «Restaurar un respaldo desde R2») y restáuralo **en la base del VPS**. Reemplaza los datos de Hostinger, nunca
los de Cloud SQL:

```bash
docker compose stop app scheduler ia reportes
docker compose cp ~/<archivo>.dump pgsql:/tmp/respaldo.dump
docker compose exec pgsql pg_restore -U servicecloud -d servicecloud_ai --clean --if-exists --no-owner --no-privileges /tmp/respaldo.dump
docker compose up -d
```

Los adjuntos de esa copia siguen en R2 y no se abren desde Hostinger (usa disco local).

3. En la EC2 de AWS, para que la raíz de `app.servicecloud.tech` muestre su propia landing en lugar de enviar al VPS:
borra la línea `LANDING_URL=` de `k8s/servicecloud.env` y ejecuta `bash k8s/desplegar.sh`.

Para volver a dejar solo la landing en Hostinger: `docker compose down` (sin `-v`) y
`docker compose -f compose.landing.yaml up -d`.

## Latencia entre nubes

La base está en otra nube: aunque Cloud SQL (us-east5) y la EC2 (us-east-2) están ambas en Ohio, el tráfico va por
internet y cada viaje de ida y vuelta a la base tarda unos 23 ms (en una sola máquina es menos de 1 ms). Una petición
de la API que hace 20 consultas pasa de unos 125 ms a casi 2 s si no se cuida el número de viajes. Por eso los
manifiestos activan:

| Ajuste | Dónde | Efecto |
|---|---|---|
| `DB_EMULATE_PREPARES=true` | `app.yaml` | Cada consulta es 1 viaje en lugar de 2 (preparar + ejecutar) |
| `DB_PERSISTENT=true` | `app.yaml` (solo `app`) | Cada proceso de PHP-FPM reutiliza su conexión SSL en lugar de abrir una por petición |
| `CACHE_STORE=redis`, `SESSION_DRIVER=redis` | `app.yaml` + `redis.yaml` | Caché, sesiones y límite de peticiones dejan de consultar la base |
| `PHP_FPM_PM_MAX_CHILDREN=8`, `DB_POOL_MAX` (ia 3, reportes 4) | `app.yaml`, `microservicios.yaml` | Tope de conexiones abiertas: 3 copias × 8 + 2 × 3 + 2 × 4 + programador ≈ 40, por debajo del límite de Cloud SQL |

PHP-FPM trabaja en modo *ondemand* (cierra los procesos inactivos a los 10 s), así que las conexiones persistentes no
quedan abiertas sin uso. Si la instancia de Cloud SQL es muy pequeña, revisa su límite:

```bash
kubectl -n servicecloud exec deploy/app -- php artisan tinker --execute 'echo DB::selectOne("show max_connections")->max_connections;'
```

Redis guarda solo datos que se pueden regenerar (caché y sesiones); si se pierde, los usuarios vuelven a iniciar sesión.

## Operación diaria

```bash
git pull && bash k8s/desplegar.sh                      # actualizar
kubectl -n servicecloud get pods,hpa                   # estado y escalado
kubectl -n servicecloud logs -f deploy/app             # registros (también ia, reportes, gateway, scheduler)
kubectl -n servicecloud exec -it deploy/app -- php artisan tinker
kubectl -n servicecloud scale deployment app --replicas=2   # escalar a mano (el HPA puede cambiarlo)
```

Nunca ejecutes `migrate:fresh` ni `db:wipe` contra Cloud SQL: borran todos los datos.

## Restaurar un respaldo desde R2

```bash
# Listar y descargar (credenciales del token de R2)
docker run --rm -e AWS_ACCESS_KEY_ID -e AWS_SECRET_ACCESS_KEY -v ~/:/r amazon/aws-cli \
  s3 ls s3://servicecloud-respaldos/postgres/ --endpoint-url https://<ID de cuenta>.r2.cloudflarestorage.com --region auto
docker run --rm -e AWS_ACCESS_KEY_ID -e AWS_SECRET_ACCESS_KEY -v ~/:/r amazon/aws-cli \
  s3 cp s3://servicecloud-respaldos/postgres/<archivo>.dump /r/ --endpoint-url https://<ID de cuenta>.r2.cloudflarestorage.com --region auto
# Restaurar (reemplaza los objetos existentes)
docker run --rm -e PGPASSWORD -e PGSSLMODE=require -v ~/:/r postgres:17-alpine \
  pg_restore -h <IP Cloud SQL> -U servicecloud -d servicecloud_ai --clean --if-exists --no-owner --no-privileges /r/<archivo>.dump
```

Cloud SQL también permite restaurar sus respaldos automáticos o volver a un minuto exacto desde la consola.

## Reversión (volver a Docker Compose)

La base local y los adjuntos siguen en los volúmenes de Docker, intactos hasta el momento del corte:

```bash
sudo /usr/local/bin/k3s-killall.sh          # libera los puertos 80/443
docker compose up -d
docker compose exec app php artisan up
```

Los datos creados después del corte solo están en Cloud SQL y R2.
