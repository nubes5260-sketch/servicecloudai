"""Autenticación entre microservicios.

Dos formas de llamar a esta API:
1. Desde otro microservicio (API Core): cabecera X-Servicio-Clave = SERVICIOS_CLAVE y el
   contexto del usuario en X-Usuario-Id, X-Organizacion-Id y X-Rol.
2. Un cliente externo (k6, Postman, app móvil): el mismo token Bearer que emite la API Core
   (POST /api/v1/token). Se valida por introspección contra GET {CORE_URL}/api/v1/yo y el
   resultado se guarda en caché unos segundos para no consultar al Core en cada petición.
"""

import hashlib
import hmac
import threading
import time
from dataclasses import dataclass
from urllib.parse import unquote

import httpx
from fastapi import HTTPException, Request

from .config import config

ROLES_GESTION = {"ADMIN_SAAS", "ADMIN_ORGANIZACION", "SUPERVISOR"}
ROLES_OPERACION = ROLES_GESTION | {"TECNICO"}


@dataclass(frozen=True)
class Contexto:
    usuario_id: int
    organizacion_id: int | None
    rol: str
    nombre: str = ""

    @property
    def es_admin_saas(self) -> bool:
        return self.rol == "ADMIN_SAAS"

    @property
    def es_gestion(self) -> bool:
        return self.rol in ROLES_GESTION

    def filtro_tickets(self, alias: str = "t") -> tuple[str, list]:
        """Mismo alcance que Ticket::visiblesPara() del Core (SQL + parámetros)."""
        if self.es_admin_saas:
            return "TRUE", []
        condiciones, params = [f"{alias}.organizacion_id = %s"], [self.organizacion_id]
        if self.rol == "TECNICO":
            condiciones.append(f"({alias}.tecnico_id = %s OR {alias}.solicitante_id = %s)")
            params += [self.usuario_id, self.usuario_id]
        elif self.rol not in ROLES_GESTION:
            condiciones.append(f"{alias}.solicitante_id = %s")
            params.append(self.usuario_id)
        return " AND ".join(condiciones), params


_cache: dict[str, tuple[float, Contexto]] = {}
_cerrojo = threading.Lock()
_cliente = httpx.Client(timeout=5.0)


def _introspeccion(token: str) -> Contexto:
    clave = hashlib.sha256(token.encode()).hexdigest()
    ahora = time.monotonic()
    with _cerrojo:
        guardado = _cache.get(clave)
        if guardado and guardado[0] > ahora:
            return guardado[1]
    try:
        respuesta = _cliente.get(
            f"{config.core_url}/api/v1/yo",
            headers={"Authorization": f"Bearer {token}", "Accept": "application/json"},
        )
    except httpx.HTTPError as error:
        raise HTTPException(503, "No se pudo validar el token con la API Core.") from error
    if respuesta.status_code != 200:
        raise HTTPException(401, "Token inválido o vencido.")
    datos = respuesta.json()
    contexto = Contexto(
        usuario_id=int(datos["id"]),
        organizacion_id=datos.get("organizacion_id"),
        rol=datos.get("rol") or "SOLICITANTE",
        nombre=datos.get("nombre") or "",
    )
    with _cerrojo:
        if len(_cache) > 5000:
            _cache.clear()
        _cache[clave] = (ahora + config.cache_token_segundos, contexto)
    return contexto


def contexto_usuario(request: Request) -> Contexto:
    clave = request.headers.get("x-servicio-clave")
    if clave:
        if not config.servicios_clave or not hmac.compare_digest(clave, config.servicios_clave):
            raise HTTPException(401, "Clave de servicio inválida.")
        try:
            org = request.headers.get("x-organizacion-id")
            return Contexto(
                usuario_id=int(request.headers["x-usuario-id"]),
                organizacion_id=int(org) if org not in (None, "") else None,
                rol=request.headers.get("x-rol", "SOLICITANTE"),
                nombre=unquote(request.headers.get("x-usuario-nombre", "")),
            )
        except (KeyError, ValueError) as error:
            raise HTTPException(400, "Faltan las cabeceras de contexto del usuario.") from error

    autorizacion = request.headers.get("authorization", "")
    if autorizacion.lower().startswith("bearer "):
        return _introspeccion(autorizacion[7:].strip())
    raise HTTPException(401, "Se requiere un token Bearer o la clave de servicio.")


def exigir_operacion(contexto: Contexto) -> None:
    if contexto.rol not in ROLES_OPERACION:
        raise HTTPException(403, "Tu rol no tiene acceso a esta función de IA.")
