// CSV igual que App\Support\Csv del Core: UTF-8 con BOM, separador coma y protección contra
// inyección de fórmulas al abrirlo en Excel (=, +, -, @ al inicio).

export function celda(valor) {
  let texto = valor == null ? '' : typeof valor === 'boolean' ? (valor ? 'Sí' : 'No') : String(valor);
  if (/^[=+\-@]/.test(texto)) texto = `'${texto}`;
  return /[",\r\n]/.test(texto) ? `"${texto.replace(/"/g, '""')}"` : texto;
}

export function generarCsv(encabezados, filas) {
  const lineas = [encabezados.map(celda).join(',')];
  for (const fila of filas) lineas.push(fila.map(celda).join(','));
  return '﻿' + lineas.join('\n') + '\n';
}
