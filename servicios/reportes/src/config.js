// Configuración por variables de entorno (12-factor). Mismas variables DB_* que Laravel.
const env = process.env;

export const config = {
  puerto: Number(env.PORT || 3000),
  // En Railway: HOST=:: (red privada IPv6)
  host: env.HOST || '0.0.0.0',
  baseDatos: env.DATABASE_URL
    ? { connectionString: env.DATABASE_URL }
    : {
        host: env.DB_HOST || 'pgsql',
        port: Number(env.DB_PORT || 5432),
        database: env.DB_DATABASE || 'servicecloud_ai',
        user: env.DB_USERNAME || 'servicecloud',
        password: env.DB_PASSWORD || 'secret',
      },
  ssl: ['require', 'verify-full', 'verify-ca'].includes(env.DB_SSLMODE) ? { rejectUnauthorized: env.DB_SSLMODE !== 'require' } : false,
  poolMaximo: Number(env.DB_POOL_MAX || 10),
  zonaHoraria: env.APP_TIMEZONE || 'America/Lima',
  serviciosClave: env.SERVICIOS_CLAVE || '',
  coreUrl: (env.CORE_URL || 'http://app:8080').replace(/\/$/, ''),
  cacheTokenSegundos: Number(env.CACHE_TOKEN_SEGUNDOS || 60),
};
