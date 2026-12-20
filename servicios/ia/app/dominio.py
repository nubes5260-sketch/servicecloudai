"""Conocimiento del dominio ITSM que usa el clasificador.

- SINTOMAS: cada tipo de falla con su etiqueta, la categoría del catálogo de tickets que le
  corresponde (en orden de preferencia), causas probables y pasos de diagnóstico.
- EJEMPLOS: corpus semilla etiquetado (español) con el que se entrena el modelo NLP. Al arrancar
  se le suman los tickets históricos de la base que ya tienen categoría.
"""

SINTOMAS: dict[str, dict] = {
    "rendimiento": {
        "etiqueta": "Incidente de rendimiento",
        "categorias": ["Aplicaciones", "Infraestructura"],
        "causas": ["Consulta SQL lenta o sin índices", "Saturación del pool de conexiones", "Latencia de red",
                   "Recursos insuficientes (CPU/RAM)", "Dependencia externa lenta"],
        "pasos": ["Medir el tiempo de respuesta y ubicar la operación lenta", "Revisar consultas lentas y su plan de ejecución (EXPLAIN ANALYZE)",
                  "Revisar conexiones activas del pool y la cola de espera", "Revisar CPU, memoria y latencia hacia dependencias",
                  "Aplicar la corrección y comparar tiempos antes y después"],
    },
    "error_aplicacion": {
        "etiqueta": "Error funcional de aplicación",
        "categorias": ["Aplicaciones", "Software"],
        "causas": ["Error en una versión desplegada recientemente", "Datos inválidos o incompletos", "Permisos de la aplicación mal configurados",
                   "Integración con otro sistema caída", "Configuración del módulo incorrecta"],
        "pasos": ["Reproducir el error y anotar el mensaje exacto", "Revisar los logs de la aplicación a esa hora",
                  "Verificar despliegues o cambios recientes", "Probar con otro usuario y otros datos", "Escalar al equipo de desarrollo con la evidencia"],
    },
    "conectividad": {
        "etiqueta": "Falla de conectividad",
        "categorias": ["Redes", "Infraestructura"],
        "causas": ["Caída del enlace o del proveedor", "Configuración de VPN o DNS", "DHCP sin direcciones disponibles",
                   "Firewall bloqueando el tráfico", "Señal Wi-Fi débil o interferencia"],
        "pasos": ["Confirmar el alcance (un usuario, un área o toda la sede)", "Probar ping, DNS y traceroute",
                  "Revisar el estado del enlace, VPN y DHCP", "Revisar reglas de firewall recientes", "Reiniciar o reconfigurar el equipo de red afectado"],
    },
    "acceso": {
        "etiqueta": "Gestión de accesos y cuentas",
        "categorias": ["Accesos"],
        "causas": ["Contraseña vencida u olvidada", "Cuenta bloqueada por intentos fallidos", "Permisos no asignados al rol",
                   "MFA desincronizado", "Usuario dado de baja o inactivo"],
        "pasos": ["Validar la identidad del usuario", "Revisar el estado de la cuenta en el directorio",
                  "Restablecer la contraseña o desbloquear la cuenta", "Asignar los permisos con aprobación del responsable", "Confirmar el acceso con el usuario"],
    },
    "software": {
        "etiqueta": "Instalación o licencia de software",
        "categorias": ["Software", "Aplicaciones"],
        "causas": ["Software no instalado o versión desactualizada", "Licencia vencida o sin asignar",
                   "Incompatibilidad con el sistema operativo", "Falta de permisos de administrador"],
        "pasos": ["Confirmar el software, versión y licencia requeridos", "Validar compatibilidad del equipo",
                  "Instalar o actualizar desde el repositorio aprobado", "Asignar la licencia y verificar que abra correctamente"],
    },
    "hardware": {
        "etiqueta": "Falla de hardware",
        "categorias": ["Hardware"],
        "causas": ["Desgaste o daño físico del equipo", "Controlador desactualizado", "Consumible agotado o atascado",
                   "Falla de alimentación eléctrica", "Disco con sectores dañados (SMART)"],
        "pasos": ["Identificar el equipo (código de activo) y el síntoma", "Revisar conexiones, alimentación y consumibles",
                  "Actualizar o reinstalar controladores", "Ejecutar el diagnóstico del fabricante", "Reemplazar la pieza o el equipo si está en garantía"],
    },
    "infraestructura": {
        "etiqueta": "Incidente de infraestructura",
        "categorias": ["Infraestructura", "Aplicaciones"],
        "causas": ["Disco del servidor lleno", "Servicio o proceso detenido", "Memoria o CPU saturadas",
                   "Respaldo fallido", "Certificado SSL vencido"],
        "pasos": ["Revisar el monitoreo del servidor (disco, CPU, memoria)", "Liberar espacio o ampliar el volumen",
                  "Reiniciar el servicio afectado de forma controlada", "Verificar respaldos y certificados", "Configurar alertas preventivas"],
    },
    "correo": {
        "etiqueta": "Correo y colaboración",
        "categorias": ["Software", "Aplicaciones"],
        "causas": ["Buzón lleno", "Perfil de Outlook dañado", "Sincronización de OneDrive/Teams detenida",
                   "Credenciales en caché vencidas", "Regla o filtro de correo mal configurado"],
        "pasos": ["Revisar el tamaño del buzón y el estado de sincronización", "Cerrar sesión y volver a autenticar",
                  "Recrear el perfil o reiniciar el cliente de sincronización", "Revisar reglas y filtros", "Confirmar con el usuario"],
    },
    "seguridad": {
        "etiqueta": "Incidente de seguridad",
        "categorias": ["Seguridad", "Accesos", "Infraestructura"],
        "causas": ["Correo de phishing", "Malware o ransomware en el equipo", "Credenciales comprometidas",
                   "Acceso no autorizado", "Vulnerabilidad sin parchar"],
        "pasos": ["Aislar el equipo o la cuenta afectada", "Cambiar credenciales y revocar sesiones",
                  "Analizar el equipo con el antivirus corporativo", "Revisar logs de acceso", "Notificar al responsable de seguridad"],
    },
}

EJEMPLOS: list[tuple[str, str]] = [
    # rendimiento
    ("La aplicación demora demasiado y finalmente muestra error al consultar clientes", "rendimiento"),
    ("El sistema está muy lento al cargar la lista de pedidos", "rendimiento"),
    ("El ERP tarda más de 30 segundos en responder en horas de carga", "rendimiento"),
    ("Timeout al generar la consulta de ventas, la página se queda cargando", "rendimiento"),
    ("Alta latencia en el CRM durante el cierre comercial", "rendimiento"),
    ("La web responde lento y a veces da tiempo de espera agotado", "rendimiento"),
    ("Las búsquedas en el módulo de inventario se demoran varios minutos", "rendimiento"),
    ("El portal se congela al abrir reportes grandes", "rendimiento"),
    ("Consultas a la base de datos muy lentas desde la aplicación", "rendimiento"),
    ("El sistema de facturación se pone lento y luego muestra error de conexión", "rendimiento"),
    ("Demora excesiva al guardar registros en el sistema", "rendimiento"),
    ("La API responde con lentitud y se agota el pool de conexiones", "rendimiento"),
    # error de aplicación
    ("Error al generar el reporte de ventas en el ERP", "error_aplicacion"),
    ("El botón guardar muestra una excepción no controlada", "error_aplicacion"),
    ("Aparece error 500 al registrar un cliente nuevo", "error_aplicacion"),
    ("El sistema calcula mal los impuestos en la factura", "error_aplicacion"),
    ("Después de la actualización el módulo de compras no abre", "error_aplicacion"),
    ("Mensaje de error inesperado al exportar a Excel", "error_aplicacion"),
    ("La aplicación se cierra sola al aprobar una orden", "error_aplicacion"),
    ("No se puede adjuntar documentos en el sistema, sale un error", "error_aplicacion"),
    ("El formulario no valida los datos y se pierde la información", "error_aplicacion"),
    ("La integración con el banco devuelve error y no se registran los pagos", "error_aplicacion"),
    # conectividad
    ("El Wi-Fi de invitados no asigna IP", "conectividad"),
    ("La VPN se desconecta al iniciar sesión remota", "conectividad"),
    ("No tengo internet en mi computadora", "conectividad"),
    ("Toda el área de ventas se quedó sin red", "conectividad"),
    ("No se puede acceder a las carpetas compartidas del servidor por red", "conectividad"),
    ("La conexión remota es intermitente y se cae cada rato", "conectividad"),
    ("El cable de red no conecta, aparece sin acceso a internet", "conectividad"),
    ("Problema de DNS, no resuelven las páginas internas", "conectividad"),
    ("La señal inalámbrica es muy débil en la sala de reuniones", "conectividad"),
    ("El enlace con la sucursal está caído", "conectividad"),
    # acceso
    ("Restablecer la contraseña del correo", "acceso"),
    ("Mi usuario está bloqueado por intentos fallidos", "acceso"),
    ("Permiso para la carpeta de Finanzas", "acceso"),
    ("Necesito acceso al módulo de contabilidad", "acceso"),
    ("Olvidé mi clave y no puedo iniciar sesión", "acceso"),
    ("Crear usuario para un nuevo colaborador", "acceso"),
    ("El código de doble factor no llega y no puedo ingresar", "acceso"),
    ("Dar de baja la cuenta de un empleado que renunció", "acceso"),
    ("No tengo permisos para aprobar solicitudes en el sistema", "acceso"),
    ("Mi contraseña expiró y no me deja cambiarla", "acceso"),
    # software
    ("Instalar la VPN en una laptop nueva", "software"),
    ("Instalar el software contable en la laptop de finanzas", "software"),
    ("Necesito licencia de Office para mi equipo", "software"),
    ("Actualizar el navegador porque la versión no es compatible", "software"),
    ("Solicito instalar Adobe Acrobat para editar PDF", "software"),
    ("El antivirus pide renovar la licencia", "software"),
    ("Instalar los controladores del lector de código de barras", "software"),
    ("No puedo instalar programas, pide permisos de administrador", "software"),
    ("Activar la licencia de AutoCAD", "software"),
    ("Actualizar Windows en las computadoras del área", "software"),
    # hardware
    ("La impresora del área administrativa atasca papel", "hardware"),
    ("Mi laptop no enciende", "hardware"),
    ("La pantalla del monitor parpadea", "hardware"),
    ("El teclado tiene teclas que no funcionan", "hardware"),
    ("La computadora hace un ruido extraño y se apaga", "hardware"),
    ("El mouse no responde", "hardware"),
    ("La batería de la laptop dura muy poco", "hardware"),
    ("La impresora no imprime y muestra luz roja", "hardware"),
    ("El disco duro de mi PC hace ruido y está lento al arrancar", "hardware"),
    ("Se rompió el cargador de la laptop", "hardware"),
    # infraestructura
    ("Alerta de espacio en disco del servidor DB-PROD-01", "infraestructura"),
    ("El servidor de archivos está caído", "infraestructura"),
    ("La memoria del servidor de aplicaciones está al 98 por ciento", "infraestructura"),
    ("Falló el respaldo nocturno de la base de datos", "infraestructura"),
    ("El certificado SSL del portal está vencido", "infraestructura"),
    ("El contenedor de la API se reinicia constantemente", "infraestructura"),
    ("CPU del servidor de base de datos al 100 por ciento", "infraestructura"),
    ("El servicio de PostgreSQL no levanta después del reinicio", "infraestructura"),
    ("La máquina virtual en la nube no responde", "infraestructura"),
    ("Se llenó el volumen de logs del servidor web", "infraestructura"),
    # correo
    ("OneDrive no sincroniza la carpeta de reportes", "correo"),
    ("Outlook no envía correos, se quedan en la bandeja de salida", "correo"),
    ("Mi buzón está lleno y no recibo correos", "correo"),
    ("Teams no carga los chats ni las reuniones", "correo"),
    ("No recibo correos externos desde ayer", "correo"),
    ("El calendario compartido no se actualiza", "correo"),
    ("Outlook pide la contraseña a cada rato", "correo"),
    ("No puedo compartir archivos en SharePoint", "correo"),
    ("Los correos llegan a la carpeta de spam", "correo"),
    ("La firma del correo no aparece", "correo"),
    # seguridad
    ("Recibí un correo sospechoso pidiendo mis credenciales", "seguridad"),
    ("El antivirus detectó un virus en mi computadora", "seguridad"),
    ("Creo que hackearon mi cuenta, hay correos que no envié", "seguridad"),
    ("Los archivos aparecen cifrados y piden un rescate", "seguridad"),
    ("Hay inicios de sesión desde otro país en mi cuenta", "seguridad"),
    ("Hice clic en un enlace de phishing", "seguridad"),
    ("Una USB desconocida instaló un programa extraño", "seguridad"),
    ("Se detectaron intentos de acceso no autorizado al servidor", "seguridad"),
    ("Ventanas emergentes extrañas y el equipo actúa solo", "seguridad"),
    ("Vulnerabilidad crítica reportada en el servidor web", "seguridad"),
    ("Me llegó un correo extraño que suplanta al banco y pide mi clave", "seguridad"),
    ("Mensaje sospechoso por WhatsApp pidiendo datos de la tarjeta corporativa", "seguridad"),
    ("Un correo falso de soporte pide que ingrese mi usuario y contraseña en un enlace", "seguridad"),
    ("Posible fraude: piden transferir dinero con un correo que parece del gerente", "seguridad"),
]

# Señales de impacto y urgencia para estimar la prioridad (se buscan como palabras completas
# sobre el texto normalizado, sin tildes)
SENALES_IMPACTO_ALTO = [
    "todos", "toda la", "todo el", "area", "areas", "equipo comercial", "sucursal", "sede", "clientes", "produccion",
    "prod", "servidor", "base de datos", "caido", "caida", "no funciona", "nadie", "empresa", "masivo", "ventas",
    "facturacion", "ransomware", "cifrados", "hackearon", "no autorizado",
]
SENALES_IMPACTO_BAJO = ["mi laptop", "mi pc", "mi computadora", "mi equipo", "mi mouse", "mi teclado", "firma", "un usuario",
                        "instalar", "solicito", "necesito licencia", "nuevo colaborador"]
SENALES_URGENCIA_ALTA = [
    "urgente", "inmediato", "no puedo trabajar", "se cayo", "cayo", "bloqueado", "detenido", "caido", "error", "no funciona",
    "no enciende", "timeout", "tiempo de espera", "cierre", "critico", "critica", "virus", "phishing", "rescate",
    "hackearon", "vencido", "100 por ciento", "98 por ciento", "lleno",
]
SENALES_URGENCIA_BAJA = ["cuando puedan", "no es urgente", "consulta", "solicito", "nuevo colaborador", "la proxima semana", "firma"]

# Peso extra por tipo de falla (seguridad e infraestructura suelen afectar a muchos usuarios)
PESO_SINTOMA = {"seguridad": 1.5, "infraestructura": 0.5, "rendimiento": 0.5}
