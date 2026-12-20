# ServiceCloud AI — microservicio de reportes (Node.js 22 + Express + pg)
FROM node:22-alpine

ENV NODE_ENV=production \
    PORT=3000
WORKDIR /srv
COPY package.json package-lock.json* ./
RUN npm install --omit=dev --no-audit --no-fund && npm cache clean --force
COPY src ./src
COPY test ./test
USER node

EXPOSE 3000
HEALTHCHECK --interval=15s --timeout=5s --start-period=15s --retries=5 \
  CMD wget -qO- "http://127.0.0.1:${PORT}/salud" > /dev/null || exit 1
CMD ["node", "src/index.js"]
