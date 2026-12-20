// API de Reportes de ServiceCloud AI (Express). Prefijo /api/reportes/v1 (el gateway enruta por prefijo).
import express from 'express';
import { exigirGestion, ErrorHttp } from './auth.js';
import { generarCsv } from './csv.js';
import { consultar, pool } from './db.js';
import { CATALOGO, generar, kpis, latenciaBd, periodo, resumen } from './reportes.js';

export function crearApp({ fetchImpl = fetch } = {}) {
  const app = express();
  app.disable('x-powered-by');
  app.set('trust proxy', true);
  const gestion = exigirGestion(fetchImpl);

  // Tiempo de respuesta en cada petición (sirve para comparar nubes)
  app.use((req, res, next) => {
    const inicio = process.hrtime.bigint();
    const cabeceras = res.writeHead;
    res.writeHead = function (...args) {
      res.setHeader('X-Servicio', 'reportes');
      res.setHeader('X-Tiempo-Ms', (Number(process.hrtime.bigint() - inicio) / 1e6).toFixed(1));
      return cabeceras.apply(this, args);
    };
    next();
  });

  const salud = async (_req, res) => {
    try {
      await consultar('SELECT 1');
      res.json({ servicio: 'reportes', estado: 'ok', bd: 'ok', pool: { total: pool.totalCount, libres: pool.idleCount, esperando: pool.waitingCount },
        memoria_mb: Math.round(process.memoryUsage().rss / 1048576), activo_s: Math.round(process.uptime()) });
    } catch {
      res.status(503).json({ servicio: 'reportes', estado: 'error', bd: 'error' });
    }
  };
  app.get('/salud', salud);
  app.get('/api/reportes/salud', salud);

  const r = express.Router();
  r.get('/catalogo', gestion, (_req, res) => res.json(Object.entries(CATALOGO).map(([clave, [icono, titulo, descripcion]]) => ({ clave, icono, titulo, descripcion }))));
  r.get('/resumen', gestion, async (req, res) => {
    const p = periodo(req.query);
    res.json({ desde: p.desde, hasta: p.hasta, conteos: await resumen(req.contexto, p) });
  });
  r.get('/kpis', gestion, async (req, res) => res.json(await kpis(req.contexto)));
  r.get('/bd/latencia', gestion, async (_req, res) => res.json(await latenciaBd()));
  r.get('/:reporte', gestion, async (req, res) => {
    const reporte = req.params.reporte;
    if (!CATALOGO[reporte]) throw new ErrorHttp(404, 'Reporte no encontrado.');
    const p = periodo(req.query);
    const datos = await generar(reporte, req.contexto, p);
    if (req.query.formato === 'json') {
      return res.json({ reporte, desde: p.desde, hasta: p.hasta, total: datos.filas.length, encabezados: datos.encabezados, filas: datos.filas });
    }
    const nombre = `servicecloud_${reporte}_${new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Lima' }).format(new Date())}.csv`;
    res.setHeader('Content-Type', 'text/csv; charset=UTF-8');
    res.setHeader('Content-Disposition', `attachment; filename=${nombre}`);
    res.send(generarCsv(datos.encabezados, datos.filas));
  });
  app.use('/api/reportes/v1', r);

  app.use((_req, res) => res.status(404).json({ mensaje: 'Ruta no encontrada.' }));
  // eslint-disable-next-line no-unused-vars
  app.use((error, _req, res, _next) => {
    if (error instanceof ErrorHttp) return res.status(error.estado).json({ mensaje: error.message });
    console.error(error);
    res.status(500).json({ mensaje: 'Error interno del servicio de reportes.' });
  });
  return app;
}
