// Los 5 reportes de la mesa de ayuda (mismas columnas que ReporteService del Core), el resumen
// del período y los KPIs, con SQL directo sobre PostgreSQL (solo lectura).
import { consultar } from './db.js';
import { config } from './config.js';
import { duracion, etiqueta, fechaHora, siNo, textoSla } from './formato.js';

export const CATALOGO = {
  mesa_ayuda: ['file-chart-column', 'Rendimiento de mesa de ayuda', 'KPIs de tickets, tiempos, backlog y resolución.'],
  sla: ['timer', 'Cumplimiento SLA', 'Detalle de cumplimiento por prioridad, cliente y servicio.'],
  servicios: ['server', 'Disponibilidad de servicios', 'Disponibilidad, degradaciones e incidentes por servicio.'],
  tecnicos: ['users-round', 'Productividad técnica', 'Asignaciones, resolución y carga por técnico.'],
  incidencias: ['triangle-alert', 'Incidencias críticas', 'Histórico de incidentes de alto impacto y causa raíz.'],
};

const ABIERTOS = `('abierto','asignado','en_progreso','en_espera')`;

// ------------------------------------------------------------------ período y alcance

const hoyLima = () => new Intl.DateTimeFormat('en-CA', { timeZone: config.zonaHoraria }).format(new Date());
const sumarDias = (fecha, dias) => new Date(Date.parse(`${fecha}T00:00:00Z`) + dias * 86400000).toISOString().slice(0, 10);
const FECHA = /^\d{4}-\d{2}-\d{2}$/;

/** Período del filtro: por defecto los últimos 30 días; máximo un año (igual que el Core). */
export function periodo({ desde, hasta } = {}) {
  const h = FECHA.test(hasta || '') ? hasta : hoyLima();
  let d = FECHA.test(desde || '') ? desde : sumarDias(h, -29);
  if (d > h) d = h;
  if ((Date.parse(h) - Date.parse(d)) / 86400000 > 366) d = sumarDias(h, -365);
  return { desde: d, hasta: h, desdeTs: `${d} 00:00:00`, hastaTs: `${h} 23:59:59.999999` };
}

/** Condición de organización: Admin SaaS ve todo; la gestión de una organización, solo la suya. */
function alcance(contexto, alias, params) {
  if (contexto.rol === 'ADMIN_SAAS') return 'TRUE';
  // El id de organización se agrega una sola vez a los parámetros y se reutiliza en cada subconsulta
  if (!params.indiceOrg) {
    params.push(contexto.organizacionId);
    params.indiceOrg = params.length;
  }
  return `${alias}.organizacion_id = $${params.indiceOrg}`;
}

// ------------------------------------------------------------------ reportes

async function mesaAyuda(ctx, p) {
  const params = [p.desdeTs, p.hastaTs];
  const filas = await consultar(`
    SELECT t.codigo, t.titulo, o.razon_social, t.tipo, c.nombre AS categoria, s.nombre AS servicio, t.prioridad, t.estado, t.origen,
           u.nombre AS tecnico, t.creado_en, t.primera_respuesta_en, t.resuelto_en,
           floor(extract(epoch FROM (t.resuelto_en - t.creado_en)) / 60) AS minutos
    FROM tickets t JOIN organizaciones o ON o.id = t.organizacion_id
    LEFT JOIN categorias_tickets c ON c.id = t.categoria_id LEFT JOIN servicios s ON s.id = t.servicio_id
    LEFT JOIN usuarios u ON u.id = t.tecnico_id
    WHERE t.creado_en BETWEEN $1 AND $2 AND ${alcance(ctx, 't', params)} ORDER BY t.creado_en`, params);
  return {
    encabezados: ['Código', 'Título', 'Organización', 'Tipo', 'Categoría', 'Servicio', 'Prioridad', 'Estado', 'Canal', 'Técnico',
      'Creado', 'Primera respuesta', 'Resuelto', 'Minutos de resolución', 'Situación'],
    filas: filas.map((t) => [t.codigo, t.titulo, t.razon_social, etiqueta('tipo', t.tipo), t.categoria, t.servicio, etiqueta('prioridad', t.prioridad),
      etiqueta('estado', t.estado), etiqueta('origen', t.origen), t.tecnico ?? 'Sin asignar', fechaHora(t.creado_en), fechaHora(t.primera_respuesta_en),
      fechaHora(t.resuelto_en), t.minutos ?? '', ['resuelto', 'cerrado', 'cancelado'].includes(t.estado) ? 'Atendido' : 'Backlog']),
  };
}

async function sla(ctx, p) {
  const params = [p.desdeTs, p.hastaTs];
  const filas = await consultar(`
    SELECT t.codigo, o.razon_social, s.nombre AS servicio, t.prioridad, t.estado, pol.nombre AS politica, r.respuesta_minutos, r.resolucion_minutos,
           r.horario_servicio, t.vencimiento_respuesta, t.vencimiento_resolucion, t.resuelto_en, ts.respuesta_cumplida, ts.resolucion_cumplida,
           coalesce(ts.minutos_pausados, 0) AS minutos_pausados,
           floor(extract(epoch FROM (t.vencimiento_resolucion - CASE WHEN t.estado = 'en_espera' AND ts.ultima_pausa_en IS NOT NULL
                 THEN ts.ultima_pausa_en ELSE localtimestamp END)) / 60) AS minutos_restantes
    FROM tickets t JOIN organizaciones o ON o.id = t.organizacion_id LEFT JOIN servicios s ON s.id = t.servicio_id
    LEFT JOIN tickets_sla ts ON ts.ticket_id = t.id LEFT JOIN reglas_sla r ON r.id = ts.regla_sla_id
    LEFT JOIN politicas_sla pol ON pol.id = r.politica_sla_id
    WHERE t.creado_en BETWEEN $1 AND $2 AND ${alcance(ctx, 't', params)} ORDER BY t.creado_en`, params);
  return {
    encabezados: ['Código', 'Organización', 'Servicio', 'Prioridad', 'Política', 'Respuesta (min)', 'Resolución (min)', 'Horario',
      'Vence respuesta', 'Vence resolución', 'Respuesta cumplida', 'Resolución cumplida', 'Minutos en pausa', 'SLA'],
    filas: filas.map((t) => [t.codigo, t.razon_social, t.servicio, etiqueta('prioridad', t.prioridad), t.politica, t.respuesta_minutos, t.resolucion_minutos,
      etiqueta('horario', t.horario_servicio), fechaHora(t.vencimiento_respuesta), fechaHora(t.vencimiento_resolucion), siNo(t.respuesta_cumplida),
      siNo(t.resolucion_cumplida), t.minutos_pausados, textoSla(t)]),
  };
}

async function servicios(ctx, p) {
  const params = [p.desdeTs, p.hastaTs];
  const filas = await consultar(`
    SELECT s.codigo, s.nombre, o.razon_social, s.estado, pol.nombre AS sla, s.disponibilidad_objetivo,
      (SELECT count(*) FROM tickets t WHERE t.servicio_id = s.id AND t.creado_en BETWEEN $1 AND $2) AS tickets,
      (SELECT count(*) FROM incidencias i WHERE i.servicio_id = s.id AND i.inicio_en BETWEEN $1 AND $2) AS incidencias,
      (SELECT count(*) FROM incidencias i WHERE i.servicio_id = s.id AND i.inicio_en BETWEEN $1 AND $2 AND i.prioridad IN ('critica','alta')) AS criticas,
      (SELECT coalesce(sum(extract(epoch FROM (coalesce(i.resuelta_en, least(localtimestamp, $2::timestamp)) - i.inicio_en)) / 60), 0)
         FROM incidencias i WHERE i.servicio_id = s.id AND i.inicio_en BETWEEN $1 AND $2 AND i.prioridad IN ('critica','alta')) AS minutos_caida
    FROM servicios s JOIN organizaciones o ON o.id = s.organizacion_id LEFT JOIN politicas_sla pol ON pol.id = s.politica_sla_id
    WHERE ${alcance(ctx, 's', params)} ORDER BY s.codigo`, params);
  const minutosPeriodo = Math.max(1, (Date.parse(p.hastaTs.replace(' ', 'T')) - Date.parse(p.desdeTs.replace(' ', 'T'))) / 60000);
  return {
    encabezados: ['Código', 'Servicio', 'Organización', 'Estado', 'SLA', 'Disponibilidad objetivo', 'Disponibilidad estimada',
      'Tickets', 'Incidencias', 'Incidencias alta/crítica', 'Minutos con incidencia'],
    filas: filas.map((s) => [s.codigo, s.nombre, s.razon_social, etiqueta('estadoServicio', s.estado), s.sla,
      s.disponibilidad_objetivo != null ? `${Number(s.disponibilidad_objetivo).toFixed(2)}%` : '',
      `${Math.round(Math.max(0, 100 - (s.minutos_caida * 100) / minutosPeriodo) * 100) / 100}%`,
      s.tickets, s.incidencias, s.criticas, Math.floor(s.minutos_caida)]),
  };
}

async function tecnicos(ctx, p) {
  const params = [p.desdeTs, p.hastaTs];
  const filas = await consultar(`
    SELECT u.nombre, o.razon_social, u.estado, e.asignados, e.resueltos, e.en_curso, e.minutos_promedio, e.en_sla, c.carga
    FROM usuarios u
    JOIN usuarios_roles ur ON ur.usuario_id = u.id JOIN roles r ON r.id = ur.rol_id AND r.codigo = 'TECNICO'
    LEFT JOIN organizaciones o ON o.id = u.organizacion_id
    LEFT JOIN LATERAL (
      SELECT count(*) AS asignados, count(*) FILTER (WHERE t.estado IN ('resuelto','cerrado')) AS resueltos,
             count(*) FILTER (WHERE t.estado IN ${ABIERTOS}) AS en_curso,
             avg(extract(epoch FROM (t.resuelto_en - t.creado_en)) / 60) FILTER (WHERE t.resuelto_en IS NOT NULL) AS minutos_promedio,
             count(*) FILTER (WHERE t.resuelto_en IS NOT NULL AND t.resuelto_en <= t.vencimiento_resolucion) AS en_sla
      FROM tickets t WHERE t.tecnico_id = u.id AND t.creado_en BETWEEN $1 AND $2) e ON TRUE
    LEFT JOIN LATERAL (SELECT count(*) AS carga FROM tickets t WHERE t.tecnico_id = u.id AND t.estado IN ${ABIERTOS}) c ON TRUE
    WHERE ${alcance(ctx, 'u', params)} ORDER BY u.nombre`, params);
  return {
    encabezados: ['Técnico', 'Organización', 'Estado', 'Asignados', 'Resueltos', 'En curso', 'Carga actual', 'Tiempo medio de resolución', 'Resueltos dentro del SLA'],
    filas: filas.map((u) => [u.nombre, u.razon_social, etiqueta('estadoUsuario', u.estado), u.asignados, u.resueltos, u.en_curso, u.carga,
      u.minutos_promedio ? duracion(u.minutos_promedio) : '', u.resueltos > 0 ? `${Math.round((u.en_sla * 1000) / u.resueltos) / 10}%` : '']),
  };
}

async function incidencias(ctx, p) {
  const params = [p.desdeTs, p.hastaTs];
  const filas = await consultar(`
    SELECT i.codigo, i.descripcion, o.razon_social, s.nombre AS servicio, i.impacto, i.urgencia, i.prioridad, i.estado, u.nombre AS responsable,
           i.inicio_en, i.resuelta_en, floor(extract(epoch FROM (i.resuelta_en - i.inicio_en)) / 60) AS minutos,
           t.codigo AS ticket, pr.codigo AS problema, pr.causa_raiz, pr.solucion_temporal
    FROM incidencias i JOIN organizaciones o ON o.id = i.organizacion_id LEFT JOIN servicios s ON s.id = i.servicio_id
    LEFT JOIN usuarios u ON u.id = i.responsable_id LEFT JOIN tickets t ON t.id = i.ticket_id LEFT JOIN problemas pr ON pr.id = i.problema_id
    WHERE i.prioridad IN ('critica','alta') AND i.inicio_en BETWEEN $1 AND $2 AND ${alcance(ctx, 'i', params)} ORDER BY i.inicio_en DESC`, params);
  return {
    encabezados: ['Código', 'Descripción', 'Organización', 'Servicio', 'Impacto', 'Urgencia', 'Prioridad', 'Estado', 'Responsable',
      'Inicio', 'Resuelta', 'Duración (min)', 'Ticket', 'Problema', 'Causa raíz', 'Workaround', 'Situación'],
    filas: filas.map((i) => [i.codigo, i.descripcion, i.razon_social, i.servicio, etiqueta('impacto', i.impacto), etiqueta('urgencia', i.urgencia),
      etiqueta('prioridad', i.prioridad), etiqueta('estadoIncidencia', i.estado), i.responsable, fechaHora(i.inicio_en), fechaHora(i.resuelta_en),
      i.minutos ?? '', i.ticket, i.problema, i.causa_raiz, i.solucion_temporal, ['resuelta', 'cerrada'].includes(i.estado) ? 'Cerrada' : 'Activa']),
  };
}

const GENERADORES = { mesa_ayuda: mesaAyuda, sla, servicios, tecnicos, incidencias };

export function generar(reporte, contexto, p) {
  return GENERADORES[reporte](contexto, p);
}

/** Conteo de filas de cada reporte en el período (tarjetas de la pantalla Reportes). */
export async function resumen(ctx, p) {
  const params = [p.desdeTs, p.hastaTs];
  const t = alcance(ctx, 't', params);
  const s = alcance(ctx, 's', params);
  const u = alcance(ctx, 'u', params);
  const i = alcance(ctx, 'i', params);
  const [fila] = await consultar(`
    SELECT (SELECT count(*) FROM tickets t WHERE t.creado_en BETWEEN $1 AND $2 AND ${t}) AS mesa_ayuda,
           (SELECT count(*) FROM tickets t WHERE t.creado_en BETWEEN $1 AND $2 AND t.vencimiento_resolucion IS NOT NULL AND ${t}) AS sla,
           (SELECT count(*) FROM servicios s WHERE ${s}) AS servicios,
           (SELECT count(*) FROM usuarios u JOIN usuarios_roles ur ON ur.usuario_id = u.id JOIN roles r ON r.id = ur.rol_id
             WHERE r.codigo = 'TECNICO' AND ${u}) AS tecnicos,
           (SELECT count(*) FROM incidencias i WHERE i.prioridad IN ('critica','alta') AND i.inicio_en BETWEEN $1 AND $2 AND ${i}) AS incidencias`, params);
  return fila;
}

/** KPIs de la mesa de ayuda en JSON (para tableros externos y pruebas de carga). */
export async function kpis(ctx) {
  const params = [];
  const t = alcance(ctx, 't', params);
  const i = alcance(ctx, 'i', params);
  const [k] = await consultar(`
    SELECT
      (SELECT count(*) FROM tickets t WHERE t.estado IN ${ABIERTOS} AND ${t}) AS abiertos,
      (SELECT count(*) FROM tickets t WHERE t.estado IN ${ABIERTOS} AND t.vencimiento_resolucion < localtimestamp AND ${t}) AS sla_vencidos,
      (SELECT count(*) FROM incidencias i WHERE i.prioridad = 'critica' AND i.estado NOT IN ('resuelta','cerrada') AND ${i}) AS incidencias_criticas,
      (SELECT round(100.0 * count(*) FILTER (WHERE t.resuelto_en <= t.vencimiento_resolucion) / nullif(count(*), 0), 1)
         FROM tickets t WHERE t.resuelto_en > localtimestamp - interval '30 days' AND t.vencimiento_resolucion IS NOT NULL AND ${t}) AS cumplimiento_sla,
      (SELECT round(avg(extract(epoch FROM (t.resuelto_en - t.creado_en)) / 60)) FROM tickets t
         WHERE t.resuelto_en > localtimestamp - interval '30 days' AND ${t}) AS minutos_resolucion`, params);
  const porEstado = await consultar(`SELECT t.estado, count(*) AS total FROM tickets t WHERE ${t} GROUP BY t.estado ORDER BY total DESC`, params);
  const porPrioridad = await consultar(`SELECT t.prioridad, count(*) AS total FROM tickets t WHERE t.estado IN ${ABIERTOS} AND ${t} GROUP BY t.prioridad`, params);
  const porCategoria = await consultar(`
    SELECT coalesce(c.nombre, 'Sin categoría') AS categoria, count(*) AS total FROM tickets t LEFT JOIN categorias_tickets c ON c.id = t.categoria_id
    WHERE t.creado_en > localtimestamp - interval '30 days' AND ${t} GROUP BY 1 ORDER BY total DESC`, params);
  return {
    ...k,
    tiempo_medio_resolucion: k.minutos_resolucion != null ? duracion(k.minutos_resolucion) : null,
    por_estado: porEstado.map((f) => ({ estado: f.estado, etiqueta: etiqueta('estado', f.estado), total: f.total })),
    por_prioridad: porPrioridad.map((f) => ({ prioridad: f.prioridad, etiqueta: etiqueta('prioridad', f.prioridad), total: f.total })),
    por_categoria_30_dias: porCategoria,
  };
}

/** Latencia de la base de datos vista desde este servicio (para comparar nubes). */
export async function latenciaBd() {
  const medir = async (nombre, sql) => {
    const inicio = process.hrtime.bigint();
    await consultar(sql);
    return [nombre, Number(process.hrtime.bigint() - inicio) / 1e6];
  };
  const resultados = Object.fromEntries([
    await medir('ping', 'SELECT 1'),
    await medir('conteo', 'SELECT count(*) FROM tickets'),
    await medir('agregado', `SELECT o.razon_social, t.estado, count(*), avg(extract(epoch FROM (coalesce(t.resuelto_en, localtimestamp) - t.creado_en)))
                             FROM tickets t JOIN organizaciones o ON o.id = t.organizacion_id GROUP BY 1, 2`),
    await medir('busqueda_texto', `SELECT id FROM articulos_conocimiento WHERE to_tsvector('spanish', titulo || ' ' || contenido) @@ plainto_tsquery('spanish', 'consultas lentas') LIMIT 5`),
  ]);
  const [version] = await consultar('SELECT version() AS version');
  return {
    milisegundos: Object.fromEntries(Object.entries(resultados).map(([k, v]) => [k, Math.round(v * 100) / 100])),
    total_ms: Math.round(Object.values(resultados).reduce((a, b) => a + b, 0) * 100) / 100,
    postgres: version.version.split(' on ')[0],
  };
}
