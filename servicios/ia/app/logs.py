"""Análisis inteligente de logs técnicos.

1. Parser: reconoce fecha, nivel y componente de cada línea (formatos tipo log4j, Laravel, Nginx,
   syslog y JSON simple). Normaliza el nivel a debug/info/warning/error/critical.
2. Detección de patrones: reglas con expresiones regulares que extraen métricas (ms de respuesta,
   uso del pool, cola de espera, CPU, caché...) y asignan severidad.
3. Correlación: combina patrones (p. ej. timeout de BD + pool > 80 %) para formular un diagnóstico,
   causas probables y acciones, y calcula una confianza según la cobertura del análisis.
"""

import re
from dataclasses import dataclass, field
from datetime import datetime

NIVELES = {
    "trace": "debug", "debug": "debug", "info": "info", "information": "info", "notice": "info",
    "warn": "warning", "warning": "warning", "err": "error", "error": "error", "severe": "error",
    "crit": "critical", "critical": "critical", "fatal": "critical", "alert": "critical", "emerg": "critical", "emergency": "critical",
}
ORDEN = {"debug": 0, "info": 1, "warning": 2, "error": 3, "critical": 4}
ETIQUETA = {"info": "INFO", "warning": "WARNING", "error": "ERROR", "critical": "CRÍTICO", "debug": "DEBUG"}

_LINEA = re.compile(
    r"^\s*\[?(?P<fecha>\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?(?:Z|[+-]\d{2}:?\d{2})?)\]?\s*"
    r"(?:(?:\w+\.)?(?P<nivel>[A-Za-z]+)\s*:?)?\s*(?:\[(?P<origen>[^\]]+)\])?\s*:?\s*(?P<mensaje>.*)$"
)
_NIVEL_SUELTO = re.compile(r"\b(TRACE|DEBUG|INFO|NOTICE|WARN(?:ING)?|ERR(?:OR)?|SEVERE|CRIT(?:ICAL)?|FATAL|ALERT|EMERG(?:ENCY)?)\b", re.I)


@dataclass
class Linea:
    numero: int
    texto: str
    fecha: datetime | None
    nivel: str
    origen: str | None
    mensaje: str


@dataclass
class Evento:
    clave: str
    titulo: str
    descripcion: str
    nivel: str
    lineas: list[int] = field(default_factory=list)
    valor: float | None = None


def _fecha(texto: str | None) -> datetime | None:
    if not texto:
        return None
    limpio = texto.replace("T", " ").replace(",", ".").rstrip("Z")
    limpio = re.sub(r"[+-]\d{2}:?\d{2}$", "", limpio)
    for formato in ("%Y-%m-%d %H:%M:%S.%f", "%Y-%m-%d %H:%M:%S"):
        try:
            return datetime.strptime(limpio, formato)
        except ValueError:
            continue
    return None


def parsear(texto: str, maximo: int = 2000) -> list[Linea]:
    lineas = []
    for numero, cruda in enumerate((texto or "").splitlines()[:maximo], start=1):
        if not cruda.strip():
            continue
        m = _LINEA.match(cruda)
        nivel, origen, mensaje, fecha = None, None, cruda.strip(), None
        if m:
            fecha = _fecha(m.group("fecha"))
            candidato = (m.group("nivel") or "").lower()
            if candidato in NIVELES:
                nivel = NIVELES[candidato]
                origen = m.group("origen")
                mensaje = m.group("mensaje").strip()
        if nivel is None:
            suelto = _NIVEL_SUELTO.search(cruda)
            nivel = NIVELES.get(suelto.group(1).lower(), "info") if suelto else "info"
        lineas.append(Linea(numero, cruda.rstrip(), fecha, nivel, origen, mensaje))
    return lineas


def _numero(patron: str, texto: str) -> float | None:
    m = re.search(patron, texto, re.I)
    return float(m.group(1).replace(",", ".")) if m else None


def detectar(lineas: list[Linea]) -> dict[str, Evento]:
    eventos: dict[str, Evento] = {}

    def registrar(clave, titulo, descripcion, nivel, linea, valor=None):
        ev = eventos.get(clave)
        if ev is None:
            ev = eventos[clave] = Evento(clave, titulo, descripcion, nivel)
        ev.lineas.append(linea.numero)
        if ORDEN[nivel] > ORDEN[ev.nivel]:
            ev.nivel = nivel
        if valor is not None and (ev.valor is None or valor > ev.valor):
            ev.valor, ev.descripcion = valor, descripcion

    for l in lineas:
        t = l.texto.lower()
        if re.search(r"(connection|conexi[oó]n).{0,40}(time ?d? ?out|tiempo de espera)|(time ?d? ?out|tiempo de espera).{0,40}(database|db|sql|postgres|mysql|base de datos)", t) \
                and re.search(r"database|\bdb\b|-db|sql|postgres|mysql|base de datos|pool", t):
            registrar("timeout_bd", "Database connection timeout", "La conexión a la base de datos agotó el tiempo de espera.", "critical", l)
        elif re.search(r"time ?d? ?out|tiempo de espera agotado", t):
            registrar("timeout", "Timeout en una operación", "Una operación excedió el tiempo de espera.", "error", l)

        ms = _numero(r"(?:response time|tiempo de respuesta|took|duration|latency|latencia)[^0-9]{0,30}(\d+(?:[.,]\d+)?)\s*ms", t)
        if ms is None:
            segundos = _numero(r"(?:response time|tiempo de respuesta|took|duration|latency|latencia)[^0-9]{0,30}(\d+(?:[.,]\d+)?)\s*s\b", t)
            ms = segundos * 1000 if segundos is not None else None
        if ms is not None and ms >= 1000:
            nivel = "error" if ms >= 10000 else "warning"
            registrar("respuesta_lenta", f"Response time > {int(ms // 1000)} segundos", f"Se detectó una respuesta de {int(ms)} ms.", nivel, l, ms)

        activos = re.search(r"(?:active connections|conexiones activas|pool)[^0-9]{0,30}(\d+)\s*/\s*(\d+)", t)
        porcentaje = None
        if activos and int(activos.group(2)) > 0:
            porcentaje = int(activos.group(1)) * 100 / int(activos.group(2))
            detalle = f"{activos.group(1)} de {activos.group(2)} conexiones se encuentran activas."
        else:
            porcentaje = _numero(r"pool[^0-9]{0,30}(\d+(?:[.,]\d+)?)\s*%", t)
            detalle = f"El pool de conexiones está al {porcentaje:.0f} %." if porcentaje is not None else ""
        if porcentaje is not None:
            # Se muestra como INFO (igual que el mockup); el umbral eleva la severidad del análisis global
            registrar("pool", f"Connection pool usage {porcentaje:.0f}%", detalle, "info", l, porcentaje)

        cola = _numero(r"(?:wait queue|queue length|cola de espera)[^0-9]{0,20}(\d+)", t)
        if cola is not None and cola > 0:
            registrar("cola", f"Cola de espera de conexiones: {int(cola)}", f"{int(cola)} peticiones esperan una conexión libre.",
                      "warning" if cola >= 10 else "info", l, cola)

        cache = _numero(r"cache hit (?:ratio|rate)[^0-9]{0,10}(\d+(?:[.,]\d+)?)\s*%", t)
        if cache is not None and cache < 80:
            registrar("cache", f"Cache hit ratio {cache:.0f}%", "La tasa de aciertos de caché es baja: más consultas llegan a la base.", "info" if cache >= 60 else "warning", l)

        if re.search(r"retry limit|max(?:imum)? retries|reintentos agotados|retries exceeded", t):
            registrar("reintentos", "Retry limit exceeded", "Se agotaron los reintentos de una operación.", "error", l)
        if re.search(r"deadlock|interbloqueo", t):
            registrar("deadlock", "Deadlock en base de datos", "Dos transacciones se bloquearon mutuamente.", "error", l)
        if re.search(r"out ?of ?memory|oom|memoria insuficiente|allowed memory size", t):
            registrar("memoria", "Memoria agotada", "El proceso se quedó sin memoria.", "critical", l)
        if re.search(r"no space left|disk full|disco lleno|espacio en disco", t):
            registrar("disco", "Disco lleno", "No queda espacio en disco.", "critical", l)
        if re.search(r"connection refused|econnrefused|conexi[oó]n rechazada", t):
            registrar("rechazada", "Conexión rechazada", "El servicio destino no acepta conexiones (¿caído?).", "error", l)
        if re.search(r"certificate (?:has )?expired|ssl.{0,20}(?:error|expired)|certificado vencido", t):
            registrar("ssl", "Error de certificado SSL", "Hay un certificado vencido o inválido.", "error", l)
        if re.search(r"authentication failed|unauthori[sz]ed|\b401\b|\b403\b|acceso denegado|login failed", t):
            registrar("autenticacion", "Fallos de autenticación", "Se rechazaron credenciales o permisos.", "warning", l)
        http = re.search(r"\b(?:status|http)[^0-9]{0,6}(5\d\d)\b|\s(5\d\d)\s\d+\s", t)
        if http:
            registrar("http5xx", "Errores HTTP 5xx", f"El servidor respondió con error {http.group(1) or http.group(2)}.", "error", l)
        cpu = _numero(r"cpu[^0-9]{0,20}(\d+(?:[.,]\d+)?)\s*%", t)
        if cpu is not None and cpu >= 85:
            registrar("cpu", f"CPU al {cpu:.0f}%", "Uso de CPU elevado.", "warning" if cpu < 95 else "error", l, cpu)
        if not any(l.numero in e.lineas for e in eventos.values()) and l.nivel in ("error", "critical"):
            registrar(f"otro_{l.nivel}", "Errores no clasificados" if l.nivel == "error" else "Eventos críticos no clasificados",
                      "Líneas de error sin un patrón conocido; revisarlas manualmente.", l.nivel, l)
    return eventos


def diagnosticar(eventos: dict[str, Evento]) -> tuple[str, list[str], list[str]]:
    """Correlaciona patrones: diagnóstico, causas probables y acciones recomendadas."""
    hay = eventos.__contains__
    pool = eventos.get("pool")
    pool_alto = pool is not None and (pool.valor or 0) >= 80
    causas: list[str] = []
    acciones: list[str] = []

    if hay("timeout_bd") and (pool_alto or hay("cola")):
        diagnostico = ("Existe alta probabilidad de saturación del pool de conexiones acompañada de consultas lentas. "
                       "La cola de espera y el timeout sugieren presión sostenida sobre la base de datos.")
        causas += ["Saturación del pool de conexiones", "Consultas SQL lentas que retienen conexiones", "Conexiones no liberadas por la aplicación"]
        acciones += ["Revisar conexiones no liberadas.", "Analizar query plan e índices.", "Medir latencia de DB y red.",
                     "Ajustar pool solo después de validar capacidad.", "Crear alerta preventiva al superar 80%."]
    elif hay("timeout_bd"):
        diagnostico = "La aplicación no logra conectarse a tiempo con la base de datos: posible caída, red lenta o base sobrecargada."
        causas += ["Base de datos sobrecargada o caída", "Latencia de red hacia la base", "Firewall o DNS mal configurado"]
        acciones += ["Verificar que la base de datos esté disponible.", "Medir latencia de red hacia el host de la base.",
                     "Revisar consultas activas y bloqueos."]
    elif hay("respuesta_lenta") or hay("timeout"):
        diagnostico = "Se observan tiempos de respuesta elevados; el cuello de botella puede estar en la aplicación, la base o una dependencia externa."
        causas += ["Consulta o proceso costoso", "Dependencia externa lenta", "Recursos insuficientes"]
        acciones += ["Perfilar la operación lenta.", "Revisar el plan de ejecución de las consultas.", "Revisar CPU y memoria del servidor."]
    else:
        diagnostico = ""

    mapa = {
        "memoria": (["Fuga de memoria o límite de memoria bajo"], ["Revisar el consumo de memoria y aumentar el límite si corresponde.", "Buscar fugas de memoria en el proceso."]),
        "disco": (["Logs o datos sin rotación llenaron el disco"], ["Liberar espacio y configurar rotación de logs.", "Ampliar el volumen."]),
        "deadlock": (["Transacciones que bloquean filas en distinto orden"], ["Revisar el orden de bloqueo en las transacciones.", "Acortar la duración de las transacciones."]),
        "rechazada": (["Servicio destino detenido o puerto cerrado"], ["Verificar que el servicio destino esté arriba.", "Revisar reglas de firewall."]),
        "ssl": (["Certificado vencido"], ["Renovar el certificado y automatizar su renovación."]),
        "autenticacion": (["Credenciales inválidas o vencidas"], ["Revisar credenciales y permisos de la cuenta de servicio."]),
        "http5xx": (["Errores internos del servidor"], ["Revisar el log de la aplicación en la hora de los errores 5xx."]),
        "cpu": (["Uso intensivo de CPU"], ["Identificar el proceso que consume CPU.", "Escalar verticalmente u horizontalmente."]),
        "reintentos": (["Dependencia inestable"], ["Aplicar reintentos solo a operaciones idempotentes, con espera exponencial."]),
        "cache": (["Baja eficiencia de caché"], ["Revisar claves y tiempos de expiración de la caché."]),
    }
    for clave, (c, a) in mapa.items():
        if hay(clave):
            causas += c
            acciones += a
    if not diagnostico:
        if eventos:
            diagnostico = "Se detectaron eventos relevantes: " + ", ".join(e.titulo for e in eventos.values()) + "."
        else:
            diagnostico = "No se detectaron patrones de error conocidos en los logs analizados."
    return diagnostico, list(dict.fromkeys(causas)), list(dict.fromkeys(acciones))


def analizar(texto: str) -> dict:
    lineas = parsear(texto)
    eventos = detectar(lineas)
    diagnostico, causas, acciones = diagnosticar(eventos)

    severidad = "info"
    for e in eventos.values():
        if ORDEN[e.nivel] > ORDEN[severidad]:
            severidad = e.nivel
    pool = eventos.get("pool")
    if pool and (pool.valor or 0) >= 80 and ORDEN[severidad] < ORDEN["warning"]:
        severidad = "warning"  # el umbral del pool eleva la severidad del análisis
    if severidad == "debug":
        severidad = "info"

    reconocidas = {n for e in eventos.values() for n in e.lineas}
    cobertura = len(reconocidas) / len(lineas) if lineas else 0
    con_fecha = sum(1 for l in lineas if l.fecha) / len(lineas) if lineas else 0
    confianza = 0.0 if not lineas else min(0.97, 0.45 + 0.35 * cobertura + 0.1 * con_fecha + 0.03 * min(len(eventos), 3))

    niveles: dict[str, int] = {}
    for l in lineas:
        niveles[l.nivel] = niveles.get(l.nivel, 0) + 1
    ordenados = sorted(eventos.values(), key=lambda e: (-ORDEN[e.nivel], e.lineas[0]))
    return {
        "lineas": len(lineas),
        "niveles": niveles,
        "severidad": severidad,
        "confianza": round(confianza, 4),
        "eventos": [{"clave": e.clave, "titulo": e.titulo, "descripcion": e.descripcion, "nivel": e.nivel,
                     "nivel_etiqueta": ETIQUETA[e.nivel], "ocurrencias": len(e.lineas), "lineas": e.lineas[:20]} for e in ordenados],
        "diagnostico": diagnostico,
        "causas_probables": causas,
        "acciones_recomendadas": acciones,
        "consulta_rag": " ".join(e.titulo for e in ordenados[:4]) + " " + " ".join(causas[:3]),
        "_lineas": lineas,
    }
