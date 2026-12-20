"""Configuración por variables de entorno (12-factor): nada de hosts ni claves en el código."""

import os
from dataclasses import dataclass, field


def _bool(valor: str | None, defecto: bool = False) -> bool:
    if valor is None or valor == "":
        return defecto
    return valor.strip().lower() in {"1", "true", "si", "sí", "yes", "on"}


def _dsn() -> str:
    # DATABASE_URL (Railway, Render...) o las mismas variables DB_* que usa Laravel
    url = os.getenv("DATABASE_URL")
    if url:
        return url
    return (
        f"host={os.getenv('DB_HOST', 'pgsql')} port={os.getenv('DB_PORT', '5432')} "
        f"dbname={os.getenv('DB_DATABASE', 'servicecloud_ai')} user={os.getenv('DB_USERNAME', 'servicecloud')} "
        f"password={os.getenv('DB_PASSWORD', 'secret')} sslmode={os.getenv('DB_SSLMODE', 'prefer')}"
    )


@dataclass(frozen=True)
class Config:
    dsn: str = field(default_factory=_dsn)
    pool_min: int = int(os.getenv("DB_POOL_MIN", "1"))
    pool_max: int = int(os.getenv("DB_POOL_MAX", "10"))
    # Clave compartida entre microservicios (cabecera X-Servicio-Clave)
    servicios_clave: str = os.getenv("SERVICIOS_CLAVE", "")
    # API Core (Laravel) para validar tokens Bearer de Sanctum (introspección)
    core_url: str = os.getenv("CORE_URL", "http://app:8080").rstrip("/")
    cache_token_segundos: int = int(os.getenv("CACHE_TOKEN_SEGUNDOS", "60"))
    zona_horaria: str = os.getenv("APP_TIMEZONE", "America/Lima")
    # Reindexación periódica de la base de conocimiento (RAG)
    rag_revision_segundos: int = int(os.getenv("RAG_REVISION_SEGUNDOS", "60"))
    reentrenar_segundos: int = int(os.getenv("IA_REENTRENAR_SEGUNDOS", "1800"))
    # LLM opcional: si hay clave, el asistente redacta con Claude; si no, responde el motor local
    llm_activo: bool = _bool(os.getenv("IA_LLM_ACTIVO"), defecto=bool(os.getenv("ANTHROPIC_API_KEY")))
    llm_modelo: str = os.getenv("IA_LLM_MODELO", "claude-opus-5-5")
    llm_esfuerzo: str = os.getenv("IA_LLM_ESFUERZO", "low")
    llm_timeout: float = float(os.getenv("IA_LLM_TIMEOUT", "45"))
    # Planes que incluyen el LLM y respuestas generativas al mes por organización
    # (App\Support\CatalogoPlanes del Core)
    llm_planes: tuple[str, ...] = tuple(p.strip() for p in os.getenv("IA_LLM_PLANES", "Enterprise").split(",") if p.strip())
    llm_cuota_mensual: int = int(os.getenv("IA_LLM_CUOTA_MENSUAL", "1000"))


config = Config()
