// Pool de PostgreSQL. Las fechas TIMESTAMP (sin zona) llegan como texto "YYYY-MM-DD HH:MM:SS"
// en la hora de Lima, igual que las guarda Laravel; así no se corren por la zona del contenedor.
import pg from 'pg';
import { config } from './config.js';

pg.types.setTypeParser(1114, (valor) => valor); // timestamp
pg.types.setTypeParser(1082, (valor) => valor); // date
pg.types.setTypeParser(1700, (valor) => (valor === null ? null : Number(valor))); // numeric
pg.types.setTypeParser(20, (valor) => Number(valor)); // bigint (conteos)

export const pool = new pg.Pool({
  ...config.baseDatos,
  ssl: config.ssl,
  max: config.poolMaximo,
  idleTimeoutMillis: 30000,
  connectionTimeoutMillis: 10000,
  options: `-c timezone=${config.zonaHoraria}`,
  application_name: 'servicecloud-reportes',
});

export async function consultar(sql, parametros = []) {
  const { rows } = await pool.query(sql, parametros);
  return rows;
}
