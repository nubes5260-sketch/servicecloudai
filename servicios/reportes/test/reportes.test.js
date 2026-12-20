// Pruebas sin base de datos: formato, CSV, período y autenticación.
// Ejecutar: docker compose exec -T reportes npm test
import assert from 'node:assert/strict';
import { test } from 'node:test';

process.env.SERVICIOS_CLAVE = 'clave-de-prueba';
const { celda, generarCsv } = await import('../src/csv.js');
const { duracion, fechaHora, textoSla } = await import('../src/formato.js');
const { periodo } = await import('../src/reportes.js');
const { crearApp } = await import('../src/servidor.js');
const { pool } = await import('../src/db.js');

test('formatos iguales al Core', () => {
  assert.equal(fechaHora('2026-10-03 21:18:05.123'), '03/10/2026 21:18');
  assert.equal(duracion(72), '01h 12m');
  assert.equal(duracion(3000), '2d 02h');
  assert.equal(textoSla({ estado: 'en_progreso', minutos_restantes: -5 }), 'Vencido');
  assert.equal(textoSla({ estado: 'resuelto', resuelto_en: '2026-01-01 10:00:00', vencimiento_resolucion: '2026-01-01 11:00:00' }), 'Cumplido');
});

test('CSV con BOM y sin inyección de fórmulas', () => {
  assert.equal(celda('=SUMA(A1)'), "'=SUMA(A1)");
  assert.equal(celda('a,"b"'), '"a,""b"""');
  const csv = generarCsv(['Código', 'Título'], [['TKT-1', 'Hola']]);
  assert.ok(csv.startsWith('﻿Código,Título\n'));
});

test('período por defecto de 30 días y máximo un año', () => {
  const p = periodo({ desde: '2026-01-10', hasta: '2026-01-20' });
  assert.equal(p.desdeTs, '2026-01-10 00:00:00');
  assert.equal(periodo({ desde: '2020-01-01', hasta: '2026-01-20' }).desde, '2025-01-20');
  const defecto = periodo();
  assert.equal((Date.parse(defecto.hasta) - Date.parse(defecto.desde)) / 86400000, 29);
});

async function llamar(ruta, cabeceras = {}, fetchImpl) {
  const servidor = crearApp({ fetchImpl }).listen(0);
  const puerto = servidor.address().port;
  try {
    return await fetch(`http://127.0.0.1:${puerto}${ruta}`, { headers: cabeceras });
  } finally {
    servidor.close();
  }
}

test('sin credenciales responde 401 y un rol sin acceso 403', async () => {
  assert.equal((await llamar('/api/reportes/v1/catalogo')).status, 401);
  assert.equal((await llamar('/api/reportes/v1/catalogo', { 'X-Servicio-Clave': 'mala', 'X-Usuario-Id': '1' })).status, 401);
  const tecnico = { 'X-Servicio-Clave': 'clave-de-prueba', 'X-Usuario-Id': '5', 'X-Organizacion-Id': '1', 'X-Rol': 'TECNICO' };
  assert.equal((await llamar('/api/reportes/v1/catalogo', tecnico)).status, 403);
  const supervisor = { ...tecnico, 'X-Rol': 'SUPERVISOR' };
  const r = await llamar('/api/reportes/v1/catalogo', supervisor);
  assert.equal(r.status, 200);
  assert.equal((await r.json()).length, 5);
});

test('token Bearer validado por introspección en la API Core', async () => {
  const core = async () => new Response(JSON.stringify({ id: 3, organizacion_id: 1, rol: 'SUPERVISOR' }), { status: 200 });
  assert.equal((await llamar('/api/reportes/v1/catalogo', { Authorization: 'Bearer abc' }, core)).status, 200);
  const rechazo = async () => new Response('{}', { status: 401 });
  assert.equal((await llamar('/api/reportes/v1/catalogo', { Authorization: 'Bearer otro' }, rechazo)).status, 401);
  await pool.end();
});
