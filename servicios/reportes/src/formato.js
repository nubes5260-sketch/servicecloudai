// Etiquetas de UI (mismas que los Enums de Laravel) y formatos de fecha/duración del Core.

export const ETIQUETAS = {
  prioridad: { baja: 'Baja', media: 'Media', alta: 'Alta', critica: 'Crítica' },
  estado: { abierto: 'Abierto', asignado: 'Asignado', en_progreso: 'En progreso', en_espera: 'En espera', resuelto: 'Resuelto', cerrado: 'Cerrado', cancelado: 'Cancelado' },
  tipo: { incidente: 'Incidente', solicitud: 'Solicitud', consulta: 'Consulta', cambio: 'Cambio' },
  origen: { portal: 'Portal', email: 'Email', telefono: 'Teléfono', api: 'API', monitorizacion: 'Monitorización' },
  impacto: { bajo: 'Bajo', medio: 'Medio', alto: 'Alto' },
  urgencia: { baja: 'Baja', media: 'Media', alta: 'Alta' },
  estadoServicio: { operativo: 'Operativo', degradado: 'Degradado', interrumpido: 'Interrumpido', mantenimiento: 'Mantenimiento', retirado: 'Retirado' },
  estadoIncidencia: { abierta: 'Abierta', investigando: 'Investigando', en_progreso: 'En progreso', monitoreando: 'Monitoreando', resuelta: 'Resuelta', cerrada: 'Cerrada' },
  estadoUsuario: { activo: 'Activo', inactivo: 'Inactivo', bloqueado: 'Bloqueado' },
  horario: { '24x7': '24x7', laboral: 'Laboral (L-V 08:00-18:00)' },
};

export const etiqueta = (grupo, valor) => (valor == null ? '' : ETIQUETAS[grupo]?.[valor] ?? valor);

// "2026-10-03 21:18:05.123" -> "03/10/2026 21:18"
export function fechaHora(valor) {
  if (!valor) return '';
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(valor));
  return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : String(valor);
}

// Igual que Formato::duracion(): "01h 12m" o "3d 04h" desde 2 días
export function duracion(minutos) {
  const m = Math.max(0, Math.round(Number(minutos) || 0));
  const dos = (n) => String(n).padStart(2, '0');
  if (m >= 2880) return `${Math.floor(m / 1440)}d ${dos(Math.floor((m % 1440) / 60))}h`;
  return `${dos(Math.floor(m / 60))}h ${dos(m % 60)}m`;
}

export const siNo = (valor) => (valor == null ? 'Pendiente' : valor ? 'Sí' : 'No');

// Igual que SlaService::estadoSla() (texto); en horario laboral el restante es aproximado (minutos de calendario)
export function textoSla({ estado, resuelto_en, vencimiento_resolucion, minutos_restantes, prioridad }) {
  if (estado === 'resuelto' || estado === 'cerrado') {
    return resuelto_en && vencimiento_resolucion && resuelto_en <= vencimiento_resolucion ? 'Cumplido' : 'Incumplido';
  }
  if (estado === 'cancelado' || minutos_restantes == null) return '—';
  if (minutos_restantes < 0) return 'Vencido';
  return duracion(minutos_restantes) + (estado === 'en_espera' ? ' · en pausa' : prioridad === 'critica' || minutos_restantes <= 30 ? ' · en riesgo' : '');
}
