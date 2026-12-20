// Autenticación entre microservicios (igual que el servicio de IA):
// 1) X-Servicio-Clave = SERVICIOS_CLAVE + contexto del usuario en X-Usuario-Id, X-Organizacion-Id, X-Rol (llamadas del Core).
// 2) Token Bearer de la API Core, validado por introspección en GET {CORE_URL}/api/v1/yo (con caché).
import crypto from 'node:crypto';
import { config } from './config.js';

export const ROLES_GESTION = ['ADMIN_SAAS', 'ADMIN_ORGANIZACION', 'SUPERVISOR'];
const cache = new Map();

function iguales(a, b) {
  const x = Buffer.from(a);
  const y = Buffer.from(b);
  return x.length === y.length && crypto.timingSafeEqual(x, y);
}

export class ErrorHttp extends Error {
  constructor(estado, mensaje) {
    super(mensaje);
    this.estado = estado;
  }
}

async function introspeccion(token, fetchImpl = fetch) {
  const clave = crypto.createHash('sha256').update(token).digest('hex');
  const ahora = Date.now();
  const guardado = cache.get(clave);
  if (guardado && guardado.vence > ahora) return guardado.contexto;

  let respuesta;
  try {
    respuesta = await fetchImpl(`${config.coreUrl}/api/v1/yo`, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
      signal: AbortSignal.timeout(5000),
    });
  } catch {
    throw new ErrorHttp(503, 'No se pudo validar el token con la API Core.');
  }
  if (respuesta.status !== 200) throw new ErrorHttp(401, 'Token inválido o vencido.');
  const datos = await respuesta.json();
  const contexto = { usuarioId: Number(datos.id), organizacionId: datos.organizacion_id ?? null, rol: datos.rol || 'SOLICITANTE' };
  if (cache.size > 5000) cache.clear();
  cache.set(clave, { vence: ahora + config.cacheTokenSegundos * 1000, contexto });
  return contexto;
}

export async function contextoDe(req, fetchImpl = fetch) {
  const clave = req.get('x-servicio-clave');
  if (clave) {
    if (!config.serviciosClave || !iguales(clave, config.serviciosClave)) throw new ErrorHttp(401, 'Clave de servicio inválida.');
    const usuario = Number(req.get('x-usuario-id'));
    if (!usuario) throw new ErrorHttp(400, 'Faltan las cabeceras de contexto del usuario.');
    const org = req.get('x-organizacion-id');
    return { usuarioId: usuario, organizacionId: org ? Number(org) : null, rol: req.get('x-rol') || 'SOLICITANTE' };
  }
  const autorizacion = req.get('authorization') || '';
  if (autorizacion.toLowerCase().startsWith('bearer ')) return introspeccion(autorizacion.slice(7).trim(), fetchImpl);
  throw new ErrorHttp(401, 'Se requiere un token Bearer o la clave de servicio.');
}

// Middleware: solo la gestión (Admin SaaS, Admin de organización y Supervisor) accede a reportes
export function exigirGestion(fetchImpl = fetch) {
  return async (req, _res, next) => {
    try {
      const contexto = await contextoDe(req, fetchImpl);
      if (!ROLES_GESTION.includes(contexto.rol)) throw new ErrorHttp(403, 'Tu rol no tiene acceso a los reportes.');
      req.contexto = contexto;
      next();
    } catch (error) {
      next(error);
    }
  };
}
