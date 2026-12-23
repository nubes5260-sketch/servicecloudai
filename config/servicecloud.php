<?php

use App\Enums\Rol;

$todos = array_column(Rol::cases(), 'value');
$gestion = [Rol::AdminSaas->value, Rol::AdminOrganizacion->value, Rol::Supervisor->value];
$operacion = [...$gestion, Rol::Tecnico->value];

return [

    /*
    |--------------------------------------------------------------------------
    | Menú lateral (mismo orden e íconos Lucide que el arreglo `menu` del mockup)
    |--------------------------------------------------------------------------
    | clave => ruta, ícono, etiqueta, roles que lo ven, función del plan que exige (opcional,
    | App\Support\CatalogoPlanes) y textos del pageHeader.
    */
    'menu' => [
        'dashboard' => [
            'ruta' => 'dashboard', 'icono' => 'layout-dashboard', 'etiqueta' => 'Dashboard', 'roles' => $todos,
            'titulo' => 'Dashboard',
            'descripcion' => 'Visión ejecutiva del servicio, salud de SLA y señales de la operación.',
        ],
        'organizaciones' => [
            'ruta' => 'organizaciones.index', 'icono' => 'building-2', 'etiqueta' => 'Organizaciones',
            'roles' => [Rol::AdminSaas->value, Rol::AdminOrganizacion->value],
            'titulo' => 'Organizaciones',
            'descripcion' => 'Gestiona clientes SaaS, planes, usuarios y servicios asociados.',
        ],
        'usuarios' => [
            'ruta' => 'usuarios.index', 'icono' => 'users', 'etiqueta' => 'Usuarios', 'roles' => $gestion,
            'titulo' => 'Usuarios',
            'descripcion' => 'Administra usuarios, roles, acceso y estado dentro de cada organización.',
        ],
        'activos' => [
            'ruta' => 'activos.index', 'icono' => 'monitor-cog', 'etiqueta' => 'Activos', 'roles' => $operacion,
            'titulo' => 'Activos',
            'descripcion' => 'Inventario centralizado de infraestructura, endpoints y recursos cloud.',
        ],
        'servicios' => [
            'ruta' => 'servicios.index', 'icono' => 'server-cog', 'etiqueta' => 'Servicios', 'roles' => $operacion,
            'titulo' => 'Servicios',
            'descripcion' => 'Catálogo de servicios TI con disponibilidad, responsables y SLA.',
        ],
        'contratos' => [
            'ruta' => 'contratos.index', 'icono' => 'file-signature', 'etiqueta' => 'Contratos', 'roles' => $operacion,
            'titulo' => 'Contratos',
            'descripcion' => 'Contratos vigentes, cobertura de soporte y acuerdos comerciales.',
        ],
        'tickets' => [
            'ruta' => 'tickets.index', 'icono' => 'ticket-check', 'etiqueta' => 'Tickets', 'roles' => $todos,
            'titulo' => 'Tickets',
            'descripcion' => 'Gestión centralizada de tickets, prioridades, SLA y asignaciones técnicas.',
        ],
        'incidencias' => [
            'ruta' => 'incidencias.index', 'icono' => 'triangle-alert', 'etiqueta' => 'Incidencias', 'roles' => $operacion,
            'titulo' => 'Incidencias',
            'descripcion' => 'Control de incidentes operativos por impacto, urgencia, prioridad y servicio afectado.',
        ],
        'problemas' => [
            'ruta' => 'problemas.index', 'icono' => 'bug', 'etiqueta' => 'Problemas', 'roles' => $operacion,
            'titulo' => 'Problemas',
            'descripcion' => 'Gestión de causa raíz, errores conocidos y workarounds.',
        ],
        'solicitudes' => [
            'ruta' => 'solicitudes.index', 'icono' => 'clipboard-list', 'etiqueta' => 'Solicitudes', 'roles' => $todos,
            'titulo' => 'Solicitudes',
            'descripcion' => 'Solicitudes de servicio, accesos, software y requerimientos de usuarios.',
        ],
        'sla' => [
            'ruta' => 'sla.index', 'icono' => 'timer', 'etiqueta' => 'SLA', 'roles' => $gestion,
            'titulo' => 'Acuerdos de nivel de servicio (SLA)',
            'descripcion' => 'Políticas de respuesta y resolución por nivel de prioridad, con seguimiento de cumplimiento.',
        ],
        'asignaciones' => [
            'ruta' => 'asignaciones.index', 'icono' => 'columns-3', 'etiqueta' => 'Asignaciones', 'roles' => $operacion,
            'titulo' => 'Asignaciones',
            'descripcion' => 'Tablero Kanban para distribuir y mover trabajo entre técnicos y estados.',
        ],
        'conocimiento' => [
            'ruta' => 'conocimiento.index', 'icono' => 'book-open-check', 'etiqueta' => 'Base de conocimiento', 'roles' => $todos,
            'titulo' => 'Base de conocimiento',
            'descripcion' => 'Artículos técnicos con procedimientos y soluciones reutilizables.',
        ],
        'asistente' => [
            'ruta' => 'asistente.index', 'icono' => 'bot', 'etiqueta' => 'Asistente IA', 'roles' => $operacion, 'funcion' => 'ia_avanzada',
            'titulo' => 'ServiceCloud AI Assistant',
            'descripcion' => 'Asistente empresarial con contexto ITSM, clasificación NLP y recuperación RAG.',
        ],
        'logs' => [
            'ruta' => 'logs.index', 'icono' => 'scroll-text', 'etiqueta' => 'Análisis de Logs', 'roles' => $operacion, 'funcion' => 'ia_avanzada',
            'titulo' => 'AI Log Analyzer',
            'descripcion' => 'Pega logs técnicos para detectar errores, patrones, severidad y recomendaciones asistidas por IA.',
        ],
        'notificaciones' => [
            'ruta' => 'notificaciones.index', 'icono' => 'bell-ring', 'etiqueta' => 'Notificaciones', 'roles' => $todos,
            'titulo' => 'Notificaciones',
            'descripcion' => 'Centro de alertas de SLA, asignaciones y cambios operativos.',
        ],
        'reportes' => [
            'ruta' => 'reportes.index', 'icono' => 'chart-no-axes-combined', 'etiqueta' => 'Reportes', 'roles' => $gestion, 'funcion' => 'reportes',
            'titulo' => 'Reportes',
            'descripcion' => 'Genera reportes operativos y ejecutivos de la mesa de ayuda.',
        ],
        'configuracion' => [
            'ruta' => 'configuracion.index', 'icono' => 'settings', 'etiqueta' => 'Configuración', 'roles' => $todos,
            'titulo' => 'Configuración',
            'descripcion' => 'Preferencias de automatización, notificaciones y seguridad del entorno SaaS.',
        ],
    ],

    'paginacion' => 15,

    /*
    | API JSON (pruebas de rendimiento): límites por minuto. Súbelos solo para las pruebas de carga.
    */
    'api' => [
        'limite_por_minuto' => (int) env('API_RATE_LIMIT', 600),
        'limite_login_por_minuto' => (int) env('API_LOGIN_RATE_LIMIT', 30),
    ],

    /*
    | Disco para adjuntos de tickets: local (storage/app/private) o s3 (compatible: Cloudflare R2, AWS S3,
    | MinIO, GCS en modo interoperable). En Kubernetes o con varias instancias usar s3 (en producción, R2).
    | Para pasar los adjuntos existentes de un disco a otro: php artisan adjuntos:migrar.
    */
    'adjuntos_disco' => env('ADJUNTOS_DISK', 'local'),

    /*
    | Sitio comercial separado de la aplicación (p. ej. https://servicecloud.tech en el VPS de Hostinger,
    | generado con php artisan landing:exportar). Si está definido, /inicio y la raíz para visitantes
    | sin sesión redirigen ahí; vacío, la aplicación muestra su propia landing.
    */
    'landing_url' => env('LANDING_URL'),

    /*
    | Microservicios (Unidad II). El Core (esta app) llama a las APIs de IA y de Reportes con la
    | clave compartida SERVICIOS_CLAVE y el contexto del usuario en cabeceras. Si una URL está vacía,
    | el Core sigue funcionando: sin IA (paneles con aviso) y con los reportes calculados localmente.
    */
    'microservicios' => [
        'ia' => env('IA_URL'),
        'reportes' => env('REPORTES_URL'),
        'clave' => env('SERVICIOS_CLAVE'),
        'timeout' => (float) env('MICROSERVICIOS_TIMEOUT', 8),
    ],

    /*
    | Notificaciones fuera de la app (observación del docente, 20/12/2026): cada aviso de la campana
    | también sale por correo (Laravel Mail, ver MAIL_*) y por WhatsApp al usuarios.telefono.
    | whatsapp: log (solo escribe en el log; desarrollo), waha (WAHA, compose.whatsapp.yaml), meta (WhatsApp Cloud API), twilio (API de Twilio) o desactivado.
    | Los números de 9 dígitos se asumen peruanos (+51).
    */
    'notificaciones' => [
        'correo' => (bool) env('NOTIFICACIONES_CORREO', true),
        'whatsapp' => env('NOTIFICACIONES_WHATSAPP', 'log'),
        'prefijo_pais' => env('NOTIFICACIONES_PREFIJO_PAIS', '51'),
    ],

    /*
    | Observabilidad (Unidad III). GET /api/v1/salud revisa base, caché, IA y Reportes; la tarea
    | salud:vigilar (cada 5 min) lo registra en el log y, tras `fallas_para_alertar` revisiones
    | seguidas con falla, avisa por correo a `alerta_correo` (lista separada por comas; vacío = solo log).
    | El middleware TiempoRespuesta registra las peticiones lentas y las respuestas 5xx.
    */
    'observabilidad' => [
        'alerta_correo' => env('OBSERVABILIDAD_ALERTA_CORREO'),
        'fallas_para_alertar' => (int) env('OBSERVABILIDAD_FALLAS_PARA_ALERTAR', 2),
        'peticion_lenta_ms' => (int) env('OBSERVABILIDAD_PETICION_LENTA_MS', 2000),
        'timeout_segundos' => (float) env('OBSERVABILIDAD_TIMEOUT', 3),
    ],
];
