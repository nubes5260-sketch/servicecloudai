"""Casos de uso del microservicio de IA y su persistencia en las tablas de IA del esquema
(modelos_ia, clasificaciones_ia, recomendaciones_ia, recomendaciones_fuentes, logs_tecnicos,
analisis_logs_ia, analisis_logs_detalle). Este servicio es el dueño de esas tablas; del resto
(tickets, artículos, categorías) solo lee."""

import logging
import threading

from fastapi import HTTPException

from . import db, logs as analizador_logs
from .auth import Contexto
from .clasificador import VERSION as VERSION_NLP, clasificador
from .config import config
from .rag import VERSION as VERSION_RAG, rag

log = logging.getLogger("ia.servicio")

MODELOS = {
    "clasificacion": ("ServiceCloud NLP Clasificador", "ServiceCloud (scikit-learn)", VERSION_NLP, "clasificacion"),
    "embedding": ("ServiceCloud RAG", "ServiceCloud (scikit-learn)", VERSION_RAG, "embedding"),
    "logs": ("ServiceCloud Log Analyzer", "ServiceCloud", "reglas-v1", "logs"),
    "nlp": ("ServiceCloud Asistente local", "ServiceCloud", "intenciones-v1", "nlp"),
    "generativo": ("Claude", "Anthropic", config.llm_modelo, "generativo"),
}
_ids_modelos: dict[str, int] = {}
_cerrojo = threading.Lock()


def asegurar_modelos() -> dict[str, int]:
    """Registra los modelos en modelos_ia (una fila por modelo) y devuelve sus ids."""
    with _cerrojo:
        if _ids_modelos:
            return _ids_modelos
        with db.conexion() as con:
            for clave, (nombre, proveedor, version, tipo) in MODELOS.items():
                fila = con.execute("SELECT id FROM modelos_ia WHERE nombre = %s AND tipo = %s ORDER BY id LIMIT 1", (nombre, tipo)).fetchone()
                activo = clave != "generativo" or config.llm_activo
                if fila:
                    con.execute("UPDATE modelos_ia SET version = %s, activo = %s WHERE id = %s", (version, activo, fila["id"]))
                    _ids_modelos[clave] = fila["id"]
                else:
                    _ids_modelos[clave] = con.execute(
                        "INSERT INTO modelos_ia (nombre, proveedor, version, tipo, activo, configuracion) VALUES (%s, %s, %s, %s, %s, %s) RETURNING id",
                        (nombre, proveedor, version, tipo, activo, db.json({"motor": "local" if clave != "generativo" else "api"})),
                    ).fetchone()["id"]
        return _ids_modelos


def entrenar() -> dict:
    historico = db.todos("""
        SELECT t.titulo || '. ' || t.descripcion AS texto, c.nombre AS categoria
        FROM tickets t JOIN categorias_tickets c ON c.id = t.categoria_id
        ORDER BY t.id DESC LIMIT 5000""")
    return clasificador.entrenar([(f["texto"], f["categoria"]) for f in historico])


# ------------------------------------------------------------------ tickets

_SQL_TICKET = """
    SELECT t.id, t.organizacion_id, t.codigo, t.titulo, t.descripcion, t.tipo, t.prioridad, t.estado, t.impacto, t.urgencia,
           t.categoria_id, c.nombre AS categoria, s.nombre AS servicio, a.codigo AS activo_codigo, a.nombre AS activo,
           u.nombre AS tecnico, t.vencimiento_resolucion, t.creado_en, t.solucion,
           (SELECT string_agg(tc.contenido, ' | ' ORDER BY tc.id) FROM tickets_comentarios tc WHERE tc.ticket_id = t.id) AS comentarios
    FROM tickets t
    LEFT JOIN categorias_tickets c ON c.id = t.categoria_id
    LEFT JOIN servicios s ON s.id = t.servicio_id
    LEFT JOIN activos a ON a.id = t.activo_id
    LEFT JOIN usuarios u ON u.id = t.tecnico_id
"""


def ticket(contexto: Contexto, id_o_codigo: int | str) -> dict:
    filtro, params = contexto.filtro_tickets("t")
    campo = "t.id = %s" if str(id_o_codigo).isdigit() else "t.codigo = %s"
    fila = db.uno(f"{_SQL_TICKET} WHERE {campo} AND {filtro}", [id_o_codigo, *params])
    if not fila:
        raise HTTPException(404, "Ticket no encontrado.")  # otro tenant: 404, igual que el Core
    return fila


def categorias(organizacion_id: int | None) -> list[dict]:
    if organizacion_id is None:
        return []
    return db.todos("SELECT id, nombre FROM categorias_tickets WHERE organizacion_id = %s ORDER BY nombre", (organizacion_id,))


def clasificar_texto(contexto: Contexto, titulo: str, descripcion: str = "", organizacion_id: int | None = None) -> dict:
    org = organizacion_id if contexto.es_admin_saas and organizacion_id else contexto.organizacion_id
    return clasificador.clasificar(titulo, descripcion, categorias(org))


def _consulta_rag(t: dict, clasificacion: dict) -> str:
    return f"{t['titulo']}. {t['descripcion']}. {clasificacion['clasificacion']}. {' '.join(clasificacion['causas_probables'][:2])}"


def analizar_ticket(contexto: Contexto, id_o_codigo: int | str) -> dict:
    """Clasifica el ticket, recupera artículos (RAG), genera la recomendación y la guarda."""
    t = ticket(contexto, id_o_codigo)
    ids = asegurar_modelos()
    texto_extra = f"{t['descripcion']} {t['comentarios'] or ''}"
    clas = clasificador.clasificar(t["titulo"], texto_extra, categorias(t["organizacion_id"]))
    contexto_ticket = Contexto(contexto.usuario_id, t["organizacion_id"], contexto.rol, contexto.nombre)
    fuentes = rag.buscar(_consulta_rag(t, clas), contexto_ticket, limite=3)

    causas = clas["causas_probables"]
    diagnostico = (f"El ticket {t['codigo']} encaja con un {clas['clasificacion'].lower()}. "
                   f"Las causas más probables son {causas[0].lower()} y {causas[1].lower()}. "
                   + (f"Consulta primero {fuentes[0]['codigo']} · {fuentes[0]['titulo']}." if fuentes else "No hay artículos relacionados en la base de conocimiento."))
    confianza_rec = round(0.7 * clas["confianza"] + 0.3 * (fuentes[0]["relevancia"] if fuentes else 0), 4)

    with db.conexion() as con:
        clasificacion_id = con.execute(
            "INSERT INTO clasificaciones_ia (ticket_id, modelo_id, categoria_sugerida_id, prioridad_sugerida, confianza, explicacion) "
            "VALUES (%s, %s, %s, %s, %s, %s) RETURNING id",
            (t["id"], ids["clasificacion"], clas["categoria"]["id"], clas["prioridad_sugerida"], clas["confianza"], clas["explicacion"]),
        ).fetchone()["id"]
        recomendacion_id = con.execute(
            "INSERT INTO recomendaciones_ia (ticket_id, modelo_id, diagnostico, causas_probables, pasos_sugeridos, confianza) "
            "VALUES (%s, %s, %s, %s, %s, %s) RETURNING id",
            (t["id"], ids["embedding"], diagnostico, db.json(causas), db.json(clas["pasos_sugeridos"]), confianza_rec),
        ).fetchone()["id"]
        for f in fuentes:
            con.execute("INSERT INTO recomendaciones_fuentes (recomendacion_id, articulo_id, relevancia) VALUES (%s, %s, %s)",
                        (recomendacion_id, f["articulo_id"], f["relevancia"]))

    return _respuesta_analisis(t, clasificacion_id, clas, recomendacion_id, diagnostico, causas, clas["pasos_sugeridos"],
                               confianza_rec, fuentes, None)


def _respuesta_analisis(t, clasificacion_id, clas, recomendacion_id, diagnostico, causas, pasos, confianza_rec, fuentes, aceptada) -> dict:
    return {
        "ticket": {"id": t["id"], "codigo": t["codigo"], "titulo": t["titulo"], "categoria_id": t["categoria_id"],
                   "categoria": t["categoria"], "prioridad": t["prioridad"]},
        "clasificacion": {
            "id": clasificacion_id, "tipo": clas["clasificacion"], "confianza": clas["confianza"],
            "categoria_id": clas["categoria"]["id"], "categoria": clas["categoria"]["nombre"],
            "prioridad_sugerida": clas["prioridad_sugerida"], "explicacion": clas["explicacion"],
            "terminos_clave": clas.get("terminos_clave", []), "aceptada": aceptada,
        },
        "recomendacion": {"id": recomendacion_id, "diagnostico": diagnostico, "causas_probables": causas,
                          "pasos_sugeridos": pasos, "confianza": confianza_rec},
        "fuentes": [{"articulo_id": f["articulo_id"], "codigo": f["codigo"], "titulo": f["titulo"], "categoria": f.get("categoria"),
                     "icono": f.get("icono"), "relevancia": float(f["relevancia"])} for f in fuentes],
    }


def ultimo_analisis(contexto: Contexto, id_o_codigo: int | str) -> dict:
    t = ticket(contexto, id_o_codigo)
    c = db.uno("SELECT c.*, ct.nombre AS categoria FROM clasificaciones_ia c LEFT JOIN categorias_tickets ct ON ct.id = c.categoria_sugerida_id "
               "WHERE c.ticket_id = %s ORDER BY c.id DESC LIMIT 1", (t["id"],))
    r = db.uno("SELECT * FROM recomendaciones_ia WHERE ticket_id = %s ORDER BY id DESC LIMIT 1", (t["id"],))
    if not c or not r:
        return analizar_ticket(contexto, t["id"])
    fuentes = db.todos("""
        SELECT f.articulo_id, a.codigo, a.titulo, cc.nombre AS categoria, cc.icono, f.relevancia
        FROM recomendaciones_fuentes f JOIN articulos_conocimiento a ON a.id = f.articulo_id
        JOIN categorias_conocimiento cc ON cc.id = a.categoria_id
        WHERE f.recomendacion_id = %s ORDER BY f.relevancia DESC NULLS LAST""", (r["id"],))
    # El tipo de falla se guarda al inicio de la explicación ("Incidente de rendimiento (94 % ...)")
    tipo = (c["explicacion"] or "").split(" (")[0] or "Sin clasificar"
    clas = {"clasificacion": tipo, "confianza": float(c["confianza"] or 0), "categoria": {"id": c["categoria_sugerida_id"], "nombre": c["categoria"]},
            "prioridad_sugerida": c["prioridad_sugerida"], "explicacion": c["explicacion"]}
    return _respuesta_analisis(t, c["id"], clas, r["id"], r["diagnostico"], r["causas_probables"] or [], r["pasos_sugeridos"] or [],
                               float(r["confianza"] or 0), fuentes, c["aceptada"])


def retroalimentacion(contexto: Contexto, clasificacion_id: int, aceptada: bool) -> dict:
    fila = db.uno("SELECT ticket_id FROM clasificaciones_ia WHERE id = %s", (clasificacion_id,))
    if not fila:
        raise HTTPException(404, "Clasificación no encontrada.")
    ticket(contexto, fila["ticket_id"])  # valida el tenant
    with db.conexion() as con:
        con.execute("UPDATE clasificaciones_ia SET aceptada = %s WHERE id = %s", (aceptada, clasificacion_id))
    return {"id": clasificacion_id, "aceptada": aceptada}


# ------------------------------------------------------------------ logs

def analizar_logs(contexto: Contexto, texto: str, ticket_id: int | None = None, servicio_id: int | None = None,
                  origen: str = "manual", guardar: bool = True) -> dict:
    resultado = analizador_logs.analizar(texto)
    lineas = resultado.pop("_lineas")
    fuentes = rag.buscar(resultado["consulta_rag"], contexto, limite=3) if resultado["eventos"] else []
    resultado["fuentes"] = [{"codigo": f["codigo"], "titulo": f["titulo"], "icono": f.get("icono"), "relevancia": f["relevancia"]} for f in fuentes]
    resultado["analisis_id"] = None

    org = contexto.organizacion_id
    if ticket_id:
        t = ticket(contexto, ticket_id)
        org = t["organizacion_id"]
    if guardar and org is not None and lineas:
        ids = asegurar_modelos()
        if servicio_id and not db.uno("SELECT 1 FROM servicios WHERE id = %s AND organizacion_id = %s", (servicio_id, org)):
            servicio_id = None
        en_eventos = {n for e in resultado["eventos"] for n in e["lineas"]}
        with db.conexion() as con:
            analisis_id = con.execute(
                "INSERT INTO analisis_logs_ia (organizacion_id, ticket_id, modelo_id, resumen, posibles_causas, acciones_recomendadas, severidad) "
                "VALUES (%s, %s, %s, %s, %s, %s, %s) RETURNING id",
                (org, ticket_id, ids["logs"], resultado["diagnostico"], db.json(resultado["causas_probables"]),
                 db.json(resultado["acciones_recomendadas"]), resultado["severidad"]),
            ).fetchone()["id"]
            for l in lineas[:500]:
                log_id = con.execute(
                    "INSERT INTO logs_tecnicos (organizacion_id, servicio_id, ticket_id, origen, nivel, mensaje, metadatos, fecha_evento) "
                    "VALUES (%s, %s, %s, %s, %s, %s, %s, coalesce(%s, localtimestamp)) RETURNING id",
                    (org, servicio_id, ticket_id, (l.origen or origen)[:180], l.nivel, l.mensaje or l.texto,
                     db.json({"linea": l.numero, "texto": l.texto[:2000]}), l.fecha),
                ).fetchone()["id"]
                if l.numero in en_eventos:
                    con.execute("INSERT INTO analisis_logs_detalle (organizacion_id, analisis_id, log_id) VALUES (%s, %s, %s)",
                                (org, analisis_id, log_id))
        resultado["analisis_id"] = analisis_id
    return resultado


def logs_recientes(contexto: Contexto, limite: int = 200) -> str:
    if contexto.organizacion_id is None:
        filas = db.todos("SELECT metadatos->>'texto' AS texto, mensaje FROM logs_tecnicos WHERE fecha_evento > localtimestamp - interval '7 days' "
                         "ORDER BY id DESC LIMIT %s", (limite,))
    else:
        filas = db.todos("SELECT metadatos->>'texto' AS texto, mensaje FROM logs_tecnicos WHERE organizacion_id = %s "
                         "AND fecha_evento > localtimestamp - interval '7 days' ORDER BY id DESC LIMIT %s", (contexto.organizacion_id, limite))
    return "\n".join(f["texto"] or f["mensaje"] for f in reversed(filas))


# ------------------------------------------------------------------ métricas (dashboard)

def metricas(contexto: Contexto) -> dict:
    filtro, params = contexto.filtro_tickets("t") if not contexto.es_gestion else (
        ("TRUE", []) if contexto.es_admin_saas else ("t.organizacion_id = %s", [contexto.organizacion_id]))
    clas = db.uno(f"""
        SELECT count(*) AS total, avg(c.confianza) AS confianza, count(*) FILTER (WHERE c.aceptada) AS aceptadas,
               count(*) FILTER (WHERE c.aceptada IS NOT NULL) AS revisadas,
               count(*) FILTER (WHERE c.creado_en > localtimestamp - interval '30 days') AS ultimos_30
        FROM clasificaciones_ia c JOIN tickets t ON t.id = c.ticket_id WHERE {filtro}""", params)
    tickets = db.uno(f"""
        SELECT count(*) AS total, count(*) FILTER (WHERE EXISTS (SELECT 1 FROM clasificaciones_ia c WHERE c.ticket_id = t.id)) AS clasificados
        FROM tickets t WHERE t.creado_en > localtimestamp - interval '30 days' AND {filtro}""", params)
    if contexto.es_admin_saas:
        logs = db.uno("SELECT count(*) AS analisis, coalesce(sum(jsonb_array_length(coalesce(posibles_causas, '[]'))), 0) AS patrones "
                      "FROM analisis_logs_ia WHERE creado_en > localtimestamp - interval '30 days'")
    else:
        logs = db.uno("SELECT count(*) AS analisis, coalesce(sum(jsonb_array_length(coalesce(posibles_causas, '[]'))), 0) AS patrones "
                      "FROM analisis_logs_ia WHERE organizacion_id = %s AND creado_en > localtimestamp - interval '30 days'", (contexto.organizacion_id,))
    ultimas = db.todos(f"""
        SELECT t.codigo, c.explicacion, c.confianza, c.creado_en FROM clasificaciones_ia c JOIN tickets t ON t.id = c.ticket_id
        WHERE {filtro} ORDER BY c.id DESC LIMIT 3""", params)
    estado_rag = rag.estado()
    return {
        "clasificaciones": int(clas["total"]),
        "clasificaciones_30_dias": int(clas["ultimos_30"]),
        "confianza_media": round(float(clas["confianza"] or 0), 4),
        "aceptacion": round(clas["aceptadas"] / clas["revisadas"], 4) if clas["revisadas"] else None,
        "tickets_30_dias": int(tickets["total"]),
        "cobertura_clasificacion": round(tickets["clasificados"] / tickets["total"], 4) if tickets["total"] else None,
        "analisis_logs_30_dias": int(logs["analisis"]),
        "patrones_logs_30_dias": int(logs["patrones"]),
        "fragmentos_indexados": estado_rag.get("fragmentos", 0),
        "articulos_indexados": estado_rag.get("articulos", 0),
        "ultimas": [{"codigo": u["codigo"], "tipo": (u["explicacion"] or "").split(" (")[0], "confianza": float(u["confianza"] or 0),
                     "creado_en": u["creado_en"].isoformat() if u["creado_en"] else None} for u in ultimas],
        "llm": config.llm_modelo if config.llm_activo else None,
    }
