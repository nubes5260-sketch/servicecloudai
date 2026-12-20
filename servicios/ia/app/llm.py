"""LLM opcional (Claude, de Anthropic) para redactar las respuestas del asistente.

Solo se usa si IA_LLM_ACTIVO=true y hay credenciales (ANTHROPIC_API_KEY). El contexto que se
envía es el que ya recuperó el motor local (ticket, clasificación, artículos RAG, análisis de
logs), así que el LLM redacta sobre datos reales y no inventa. Si falla o no está configurado,
el asistente responde con el motor local: la IA nunca deja de funcionar por depender de un tercero.
"""

import logging

from .config import config

log = logging.getLogger("ia.llm")

SISTEMA = (
    "Eres ServiceCloud AI, el asistente de una mesa de ayuda de TI (ITSM). Respondes en español, "
    "de forma breve y práctica (máximo 180 palabras), a técnicos y supervisores. Usa solo el CONTEXTO "
    "entregado (tickets, clasificación NLP, artículos de la base de conocimiento y análisis de logs); "
    "si falta información, dilo y pide el dato concreto. Cuando cites un artículo, usa su código (KB-001). "
    "Formato: texto plano; puedes usar **negritas** y listas numeradas cortas. No uses tablas ni encabezados."
)

_cliente = None


def disponible() -> bool:
    return config.llm_activo


def _obtener_cliente():
    global _cliente
    if _cliente is None:
        import anthropic

        _cliente = anthropic.Anthropic(timeout=config.llm_timeout, max_retries=1)
    return _cliente


def responder(pregunta: str, contexto: str, historial: list[dict]) -> tuple[str, int, int] | None:
    """Devuelve (texto, tokens_entrada, tokens_salida) o None si el LLM no está disponible."""
    if not disponible():
        return None
    import anthropic

    mensajes = [{"role": m["rol"], "content": m["contenido"]} for m in historial[-8:] if m["rol"] in ("user", "assistant")]
    # La API exige que el primer mensaje sea del usuario
    while mensajes and mensajes[0]["role"] != "user":
        mensajes.pop(0)
    mensajes.append({"role": "user", "content": f"CONTEXTO:\n{contexto}\n\nPREGUNTA:\n{pregunta}"})
    try:
        respuesta = _obtener_cliente().beta.messages.create(
            model=config.llm_modelo,
            max_tokens=2000,
            system=SISTEMA,
            output_config={"effort": config.llm_esfuerzo},
            betas=["server-side-fallback-2026-07-01"],
            fallbacks="default",
            messages=mensajes,
        )
    except anthropic.RateLimitError:
        log.warning("LLM con límite de peticiones; se usa el motor local")
        return None
    except anthropic.APIStatusError as error:
        log.warning("LLM respondió %s; se usa el motor local", error.status_code)
        return None
    except anthropic.APIConnectionError:
        log.warning("Sin conexión con el LLM; se usa el motor local")
        return None

    if respuesta.stop_reason == "refusal":
        return None
    texto = "".join(b.text for b in respuesta.content if b.type == "text").strip()
    if not texto:
        return None
    return texto, respuesta.usage.input_tokens, respuesta.usage.output_tokens
