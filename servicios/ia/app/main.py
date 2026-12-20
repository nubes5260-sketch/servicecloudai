"""API de IA de ServiceCloud AI (FastAPI). Prefijo /api/ia/v1 (el gateway enruta por prefijo).

Documentación interactiva: /api/ia/docs (OpenAPI generado por FastAPI).
"""

import logging
import threading
import time
from contextlib import asynccontextmanager

from fastapi import Depends, FastAPI, HTTPException, Query, Request
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

from . import asistente, db, llm, servicio
from .auth import Contexto, contexto_usuario, exigir_operacion
from .clasificador import clasificador
from .config import config
from .rag import rag

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s [%(name)s] %(message)s")
log = logging.getLogger("ia")
_detener = threading.Event()


def _preparar() -> None:
    """Registra modelos, entrena el clasificador e indexa la base de conocimiento.
    Reintenta mientras la base no esté lista (p. ej. el Core aún está migrando)."""
    for intento in range(60):
        try:
            servicio.asegurar_modelos()
            servicio.entrenar()
            rag.reindexar()
            log.info("IA lista: %s · %s", clasificador.estado(), rag.estado())
            return
        except Exception as error:  # la base o las tablas todavía no existen
            log.warning("IA esperando a la base de datos (%s/60): %s", intento + 1, error)
            if _detener.wait(5):
                return


def _mantenimiento() -> None:
    _preparar()
    while not _detener.wait(config.rag_revision_segundos):
        try:
            if rag.necesita_reindexar():
                rag.reindexar()
            if clasificador.edad_segundos > config.reentrenar_segundos:
                servicio.entrenar()
        except Exception as error:
            log.warning("Mantenimiento de IA falló: %s", error)


@asynccontextmanager
async def ciclo_vida(_: FastAPI):
    hilo = threading.Thread(target=_mantenimiento, name="ia-mantenimiento", daemon=True)
    hilo.start()
    yield
    _detener.set()
    db.cerrar()


app = FastAPI(title="ServiceCloud AI · API de IA", version="1.0.0", lifespan=ciclo_vida,
              docs_url="/api/ia/docs", openapi_url="/api/ia/openapi.json", redoc_url=None)


@app.middleware("http")
async def tiempo_respuesta(request: Request, call_next):
    inicio = time.perf_counter()
    respuesta = await call_next(request)
    respuesta.headers["X-Servicio"] = "ia"
    respuesta.headers["X-Tiempo-Ms"] = f"{(time.perf_counter() - inicio) * 1000:.1f}"
    return respuesta


@app.exception_handler(Exception)
async def error_no_controlado(_: Request, error: Exception):
    log.exception("Error no controlado: %s", error)
    return JSONResponse({"mensaje": "Error interno del servicio de IA."}, status_code=500)


# ------------------------------------------------------------------ salud

@app.get("/salud")
@app.get("/api/ia/salud")
def salud():
    try:
        db.uno("SELECT 1 AS ok")
        bd = "ok"
    except Exception:
        bd = "error"
    listo = bd == "ok" and clasificador.estado().get("entrenado", False)
    cuerpo = {"servicio": "ia", "estado": "ok" if listo else "iniciando", "bd": bd,
              "clasificador": clasificador.estado(), "rag": rag.estado(), "llm": config.llm_modelo if llm.disponible() else None}
    return JSONResponse(cuerpo, status_code=200 if bd == "ok" else 503)


# ------------------------------------------------------------------ esquemas

class TextoTicket(BaseModel):
    titulo: str = Field(min_length=3, max_length=255)
    descripcion: str = Field(default="", max_length=10000)
    organizacion_id: int | None = None


class Retroalimentacion(BaseModel):
    aceptada: bool


class LogsEntrada(BaseModel):
    logs: str = Field(min_length=1, max_length=200_000)
    ticket_id: int | None = None
    servicio_id: int | None = None
    guardar: bool = True


class MensajeAsistente(BaseModel):
    mensaje: str = Field(min_length=1, max_length=20_000)
    conversacion_id: int | None = None


# ------------------------------------------------------------------ clasificación y recomendación

@app.post("/api/ia/v1/clasificar")
def clasificar(datos: TextoTicket, ctx: Contexto = Depends(contexto_usuario)):
    """Clasifica un texto (sin guardar): tipo de falla, categoría, prioridad sugerida, causas."""
    return servicio.clasificar_texto(ctx, datos.titulo, datos.descripcion, datos.organizacion_id)


@app.post("/api/ia/v1/tickets/{ticket}/analizar")
def analizar_ticket(ticket: str, ctx: Contexto = Depends(contexto_usuario)):
    """Clasifica el ticket, busca artículos (RAG), guarda la recomendación y la devuelve."""
    return servicio.analizar_ticket(ctx, ticket)


@app.get("/api/ia/v1/tickets/{ticket}/analisis")
def analisis_ticket(ticket: str, ctx: Contexto = Depends(contexto_usuario)):
    """Último análisis guardado del ticket (si no existe, lo genera)."""
    exigir_operacion(ctx)
    return servicio.ultimo_analisis(ctx, ticket)


@app.post("/api/ia/v1/clasificaciones/{clasificacion_id}/retroalimentacion")
def retroalimentacion(clasificacion_id: int, datos: Retroalimentacion, ctx: Contexto = Depends(contexto_usuario)):
    exigir_operacion(ctx)
    return servicio.retroalimentacion(ctx, clasificacion_id, datos.aceptada)


@app.post("/api/ia/v1/modelo/reentrenar")
def reentrenar(ctx: Contexto = Depends(contexto_usuario)):
    if not ctx.es_gestion:
        raise HTTPException(403, "Solo la gestión puede reentrenar el modelo.")
    return servicio.entrenar()


# ------------------------------------------------------------------ RAG

@app.get("/api/ia/v1/rag/buscar")
def rag_buscar(q: str = Query(min_length=2, max_length=500), limite: int = Query(5, ge=1, le=20),
               ctx: Contexto = Depends(contexto_usuario)):
    resultados = rag.buscar(q, ctx, limite=limite)
    return {"consulta": q, "resultados": [{k: v for k, v in r.items() if k != "fragmentos"} for r in resultados], "indice": rag.estado()}


@app.post("/api/ia/v1/rag/reindexar")
def rag_reindexar(ctx: Contexto = Depends(contexto_usuario)):
    exigir_operacion(ctx)
    return rag.reindexar()


# ------------------------------------------------------------------ logs y asistente

@app.post("/api/ia/v1/logs/analizar")
def logs_analizar(datos: LogsEntrada, ctx: Contexto = Depends(contexto_usuario)):
    exigir_operacion(ctx)
    return servicio.analizar_logs(ctx, datos.logs, datos.ticket_id, datos.servicio_id, guardar=datos.guardar)


@app.post("/api/ia/v1/asistente/mensajes")
def asistente_mensaje(datos: MensajeAsistente, ctx: Contexto = Depends(contexto_usuario)):
    exigir_operacion(ctx)
    return asistente.responder(ctx, datos.mensaje, datos.conversacion_id)


@app.get("/api/ia/v1/metricas")
def metricas(ctx: Contexto = Depends(contexto_usuario)):
    exigir_operacion(ctx)
    return servicio.metricas(ctx)
