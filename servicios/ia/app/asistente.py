"""Asistente ServiceCloud AI: detecta la intención de la pregunta, arma el contexto ITSM real
(ticket, clasificación NLP, artículos RAG, logs, SLA) y responde. Con LLM configurado, Claude
redacta sobre ese contexto; sin LLM, la respuesta la compone el motor local. Las conversaciones
se guardan en conversaciones_ia y mensajes_ia."""

import re


from . import db, llm, servicio
from .auth import Contexto
from .config import config
from .rag import rag
from .texto import normalizar

CODIGO_TICKET = re.compile(r"\bTKT-\d{4}-\d{5}\b", re.I)
PRIORIDAD = {"baja": "Baja", "media": "Media", "alta": "Alta", "critica": "Crítica"}
ESTADO = {"abierto": "Abierto", "asignado": "Asignado", "en_progreso": "En progreso", "en_espera": "En espera"}


def _parece_log(texto: str) -> bool:
    lineas = [l for l in texto.splitlines() if l.strip()]
    marcadas = sum(1 for l in lineas if re.search(r"\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}|\b(ERROR|WARN|WARNING|INFO|CRITICAL|FATAL|DEBUG)\b", l))
    return len(lineas) >= 2 and marcadas >= 2


def _intencion(mensaje: str, historial: list[dict]) -> tuple[str, str | None]:
    t = normalizar(mensaje)
    codigo = CODIGO_TICKET.search(mensaje)
    if codigo:
        return "ticket", codigo.group(0).upper()
    if _parece_log(mensaje):
        return "logs_pegados", None
    if re.search(r"\b(sla|vencer|vence|vencen|vencidos?|incumpl\w*|riesgo)\b", t):
        return "sla", None
    if re.search(r"\blogs?\b|anomal", t):
        return "logs", None
    if re.search(r"\b(diagnostic\w*|ticket|causas?)\b", t):
        for m in reversed(historial):  # último ticket mencionado en la conversación
            previo = CODIGO_TICKET.search(m["contenido"])
            if previo:
                return "ticket", previo.group(0).upper()
        if "ticket" in t or "diagnostic" in t:
            return "ticket_sin_codigo", None
    if re.fullmatch(r"(hola|buen[oa]s?( dias| tardes| noches)?|ayuda|que puedes hacer\??|gracias)\W*", t):
        return "ayuda", None
    return "conocimiento", None


def _lista(items: list[str]) -> str:
    return "\n".join(f"{i}. {x}" for i, x in enumerate(items, start=1))


def _fuentes(resultados: list[dict]) -> list[dict]:
    return [{"codigo": r["codigo"], "titulo": r["titulo"], "icono": r.get("icono"), "relevancia": r["relevancia"]} for r in resultados]


# ------------------------------------------------------------------ respuestas locales

def _ticket(contexto: Contexto, codigo: str) -> tuple[str, str, list[dict]]:
    a = servicio.ultimo_analisis(contexto, codigo)
    c, r, t = a["clasificacion"], a["recomendacion"], a["ticket"]
    det = servicio.ticket(contexto, codigo)
    rag_txt = f"{len(a['fuentes'])} artículos relevantes" if a["fuentes"] else "sin artículos relacionados"
    local = (f"**Diagnóstico sugerido:**\n{r['diagnostico']}\n\n"
             f"**Causas más probables:**\n{_lista(r['causas_probables'][:4])}\n\n"
             f"**Pasos recomendados:**\n{_lista(r['pasos_sugeridos'][:5])}\n\n"
             f"**Confianza:** {round(c['confianza'] * 100)} % · **Prioridad sugerida:** {PRIORIDAD.get(c['prioridad_sugerida'], '—')} · **RAG:** {rag_txt}.")
    contexto_llm = (f"Ticket {t['codigo']}: {det['titulo']}\nDescripción: {det['descripcion']}\nEstado: {det['estado']} · Prioridad: {det['prioridad']} · "
                    f"Servicio: {det['servicio'] or '—'} · Activo: {det['activo_codigo'] or '—'} · Técnico: {det['tecnico'] or 'sin asignar'}\n"
                    f"Comentarios: {det['comentarios'] or '—'}\nClasificación NLP: {c['tipo']} ({round(c['confianza'] * 100)} %), categoría {c['categoria']}\n"
                    f"Causas probables: {', '.join(r['causas_probables'])}\nPasos sugeridos: {'; '.join(r['pasos_sugeridos'])}\n"
                    + "\n".join(f"Artículo {f['codigo']} · {f['titulo']} (relevancia {round(f['relevancia'] * 100)} %)" for f in a["fuentes"]))
    return local, contexto_llm, a["fuentes"]


def _logs(contexto: Contexto, texto: str, origen: str) -> tuple[str, str, list[dict]]:
    res = servicio.analizar_logs(contexto, texto, origen=origen)
    if not res["lineas"]:
        return ("No encontré logs recientes de tu organización. Pega aquí las líneas (con fecha y nivel) o usa **Análisis de Logs** en el menú.", "", [])
    eventos = "\n".join(f"- [{e['nivel_etiqueta']}] {e['titulo']} ({e['ocurrencias']}×)" for e in res["eventos"][:6]) or "- Sin patrones conocidos."
    local = (f"**Análisis de {res['lineas']} líneas** · severidad {res['severidad'].upper()} · confianza {round(res['confianza'] * 100)} %\n{eventos}\n\n"
             f"**Diagnóstico:** {res['diagnostico']}\n\n**Recomendaciones:**\n{_lista(res['acciones_recomendadas'][:5])}")
    return local, f"Análisis de logs:\n{local}\nLogs (extracto):\n{texto[:3000]}", res["fuentes"]


def _sla(contexto: Contexto) -> tuple[str, str, list[dict]]:
    filtro, params = contexto.filtro_tickets("t")
    filas = db.todos(f"""
        SELECT t.codigo, t.titulo, t.prioridad, t.estado, u.nombre AS tecnico,
               round(extract(epoch FROM (t.vencimiento_resolucion - localtimestamp)) / 60) AS minutos
        FROM tickets t LEFT JOIN usuarios u ON u.id = t.tecnico_id
        WHERE {filtro} AND t.estado IN ('abierto','asignado','en_progreso','en_espera') AND t.vencimiento_resolucion IS NOT NULL
        ORDER BY t.vencimiento_resolucion LIMIT 5""", params)
    if not filas:
        return "No hay tickets activos con SLA en tu alcance.", "", []

    def lapso(m: int) -> str:
        if m >= 1440:
            return f"{m // 1440} d {(m % 1440) // 60} h"
        return f"{m // 60}h {m % 60:02d}m"

    def restante(m) -> str:
        m = int(m)
        return f"vencido hace {lapso(abs(m))}" if m < 0 else f"{lapso(m)} restantes"

    lineas = [f"{i}. **{f['codigo']}** · {f['titulo']} — {PRIORIDAD[f['prioridad']]}, {ESTADO.get(f['estado'], f['estado'])}, "
              f"{restante(f['minutos'])} ({f['tecnico'] or 'sin asignar'})" for i, f in enumerate(filas, start=1)]
    vencidos = sum(1 for f in filas if f["minutos"] < 0)
    riesgo = sum(1 for f in filas if 0 <= f["minutos"] <= 120)
    local = (f"**Tickets con mayor riesgo de incumplir el SLA:**\n" + "\n".join(lineas) +
             f"\n\n{vencidos} vencidos y {riesgo} vencen en menos de 2 horas. Prioriza los vencidos y los de prioridad Alta/Crítica; "
             "si un técnico tiene varios en riesgo, reasigna desde Asignaciones.")
    return local, local, []


def _conocimiento(contexto: Contexto, pregunta: str) -> tuple[str, str, list[dict]]:
    resultados = rag.buscar(pregunta, contexto, limite=3, minimo=0.08)
    if not resultados:
        return ("No encontré artículos relacionados en la base de conocimiento. Prueba con otras palabras, comparte el código del ticket "
                "(por ejemplo TKT-2026-00010) o pega los logs relevantes.", "", [])
    top = resultados[0]
    pasos = [p for frag in top["fragmentos"] for p in re.split(r"(?<=[.])\s+(?=Paso \d)", frag) if p.lower().startswith("paso")]
    cuerpo = _lista([re.sub(r"^Paso \d+ — ", "", p)[:240] for p in pasos[:5]]) if pasos else top["fragmento"][:600]
    otros = ", ".join(f"{r['codigo']} · {r['titulo']}" for r in resultados[1:])
    local = (f"**Solución RAG recomendada** ({top['codigo']} · {top['titulo']}, relevancia {round(top['relevancia'] * 100)} %):\n{cuerpo}"
             + (f"\n\nTambién te pueden servir: {otros}." if otros else ""))
    contexto_llm = "\n\n".join(f"Artículo {r['codigo']} · {r['titulo']} (relevancia {round(r['relevancia'] * 100)} %):\n" + "\n".join(r["fragmentos"])
                               for r in resultados)
    return local, contexto_llm, resultados


AYUDA = ("Hola{nombre}. Puedo ayudarte a analizar tickets (escribe su código, p. ej. TKT-2026-00010), correlacionar síntomas, "
         "buscar soluciones en la base de conocimiento (RAG), revisar el SLA o interpretar logs. ¿Qué necesitas?")


# ------------------------------------------------------------------ conversación

def _conversacion_propia(contexto: Contexto, conversacion_id: int | None) -> int | None:
    """La conversación solo se continúa si es del usuario. Si no (otra sesión en la misma pestaña,
    una conversación borrada), se empieza una nueva en lugar de fallar o leer mensajes ajenos."""
    if not conversacion_id:
        return None
    fila = db.uno("SELECT id FROM conversaciones_ia WHERE id = %s AND usuario_id = %s", (conversacion_id, contexto.usuario_id))
    return fila["id"] if fila else None


def _conversacion(contexto: Contexto, conversacion_id: int | None, titulo: str, organizacion_id: int | None) -> int | None:
    if conversacion_id:
        return conversacion_id
    if organizacion_id is None:
        return None  # conversaciones_ia exige organización: el Admin SaaS sin ticket no guarda historial
    with db.conexion() as con:
        return con.execute("INSERT INTO conversaciones_ia (organizacion_id, usuario_id, titulo) VALUES (%s, %s, %s) RETURNING id",
                           (organizacion_id, contexto.usuario_id, titulo[:255])).fetchone()["id"]


def historial(conversacion_id: int | None) -> list[dict]:
    if not conversacion_id:
        return []
    return db.todos("SELECT rol, contenido FROM mensajes_ia WHERE conversacion_id = %s ORDER BY id DESC LIMIT 12", (conversacion_id,))[::-1]


def _cuota_llm(organizacion_id: int | None) -> bool:
    """El LLM solo redacta para los planes que lo incluyen (Enterprise) y hasta la cuota mensual
    de respuestas generativas de la organización; fuera de eso responde el motor local."""
    if organizacion_id is None:
        return True
    fila = db.uno("SELECT p.nombre FROM organizaciones o JOIN planes_saas p ON p.id = o.plan_id WHERE o.id = %s", (organizacion_id,))
    if not fila or fila["nombre"] not in config.llm_planes:
        return False
    usadas = db.uno(
        "SELECT count(*) AS n FROM mensajes_ia m JOIN conversaciones_ia c ON c.id = m.conversacion_id "
        "WHERE c.organizacion_id = %s AND m.rol = 'assistant' AND m.modelo_id = %s AND m.creado_en >= date_trunc('month', now())",
        (organizacion_id, servicio.asegurar_modelos()["generativo"]),
    )["n"]
    return usadas < config.llm_cuota_mensual


def responder(contexto: Contexto, mensaje: str, conversacion_id: int | None = None) -> dict:
    mensaje = mensaje.strip()
    conversacion_id = _conversacion_propia(contexto, conversacion_id)
    previo = historial(conversacion_id) if conversacion_id else []
    intencion, codigo = _intencion(mensaje, previo)

    org_conversacion = contexto.organizacion_id
    if intencion == "ticket":
        local, ctx_llm, fuentes = _ticket(contexto, codigo)
        org_conversacion = org_conversacion or servicio.ticket(contexto, codigo)["organizacion_id"]
    elif intencion == "logs_pegados":
        local, ctx_llm, fuentes = _logs(contexto, mensaje, "asistente")
    elif intencion == "logs":
        local, ctx_llm, fuentes = _logs(contexto, servicio.logs_recientes(contexto), "asistente")
    elif intencion == "sla":
        local, ctx_llm, fuentes = _sla(contexto)
    elif intencion == "ticket_sin_codigo":
        local, ctx_llm, fuentes = ("Para darte un diagnóstico necesito el código del ticket (por ejemplo **TKT-2026-00010**). "
                                   "También puedes abrir el ticket y usar **Preguntar a la IA**.", "", [])
    elif intencion == "ayuda":
        local, ctx_llm, fuentes = AYUDA.format(nombre=f", {contexto.nombre.split()[0]}" if contexto.nombre else ""), "", []
    else:
        local, ctx_llm, fuentes = _conocimiento(contexto, mensaje)

    respuesta, motor, tokens = local, "local", (None, None)
    if ctx_llm and llm.disponible() and _cuota_llm(org_conversacion):
        generado = llm.responder(mensaje, ctx_llm, previo)
        if generado:
            respuesta, motor, tokens = generado[0], config.llm_modelo, (generado[1], generado[2])

    ids = servicio.asegurar_modelos()
    conversacion = _conversacion(contexto, conversacion_id, mensaje, org_conversacion)
    if conversacion:
        with db.conexion() as con:
            con.execute("INSERT INTO mensajes_ia (conversacion_id, rol, contenido) VALUES (%s, 'user', %s)", (conversacion, mensaje))
            con.execute("INSERT INTO mensajes_ia (conversacion_id, rol, contenido, modelo_id, tokens_entrada, tokens_salida) VALUES (%s, 'assistant', %s, %s, %s, %s)",
                        (conversacion, respuesta, ids["generativo"] if motor != "local" else ids["nlp"], tokens[0], tokens[1]))
            if intencion == "ticket":
                con.execute("UPDATE conversaciones_ia SET ticket_id = (SELECT id FROM tickets WHERE codigo = %s) WHERE id = %s AND ticket_id IS NULL",
                            (codigo, conversacion))
    return {"conversacion_id": conversacion, "intencion": intencion, "motor": motor, "respuesta": respuesta,
            "fuentes": _fuentes(fuentes) if fuentes and "codigo" in fuentes[0] else [], "ticket": codigo}
