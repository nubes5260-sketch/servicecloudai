import { config } from './config.js';
import { pool } from './db.js';
import { crearApp } from './servidor.js';

const servidor = crearApp().listen(config.puerto, config.host, () => {
  console.log(`ServiceCloud Reportes escuchando en el puerto ${config.puerto}`);
});
servidor.keepAliveTimeout = 65000; // mayor que el keepalive del gateway

const apagar = () => servidor.close(() => pool.end().then(() => process.exit(0)));
process.on('SIGTERM', apagar);
process.on('SIGINT', apagar);
