# ServiceCloud AI — API Gateway (Nginx 1.27: "resolve" en upstream permite keepalive y DNS dinámico)
FROM nginx:1.27-alpine

# Valores por defecto para Docker Compose; en Railway u otra nube se cambian por variables de entorno
ENV PORT=80 \
    CORE_UPSTREAM=app:8080 \
    IA_UPSTREAM=ia:8000 \
    REPORTES_UPSTREAM=reportes:3000 \
    NGINX_RESOLVER=127.0.0.11 \
    NGINX_RESOLVER_IPV6=off \
    NGINX_ENVSUBST_FILTER="^(PORT|CORE_UPSTREAM|IA_UPSTREAM|REPORTES_UPSTREAM|NGINX_RESOLVER|NGINX_RESOLVER_IPV6)$"

RUN rm /etc/nginx/conf.d/default.conf
COPY default.conf.template /etc/nginx/templates/default.conf.template

HEALTHCHECK --interval=15s --timeout=3s --retries=5 CMD wget -qO- "http://127.0.0.1:${PORT}/gateway/salud" > /dev/null || exit 1
