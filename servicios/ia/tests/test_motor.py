"""Pruebas del motor de IA sin base de datos: clasificador NLP, fragmentación RAG y analizador de logs.
Ejecutar: docker compose exec -T ia python -m pytest -q
"""

from app.clasificador import Clasificador
from app.logs import analizar
from app.rag import fragmentar

CATEGORIAS = [{"id": i, "nombre": n} for i, n in enumerate(["Aplicaciones", "Redes", "Accesos", "Software", "Hardware", "Infraestructura"], 1)]


def _clasificador() -> Clasificador:
    c = Clasificador()
    c.entrenar()
    return c


def test_caso_del_enunciado_es_rendimiento_de_aplicaciones_con_prioridad_alta():
    r = _clasificador().clasificar("La aplicación demora demasiado y finalmente muestra error al consultar clientes", "", CATEGORIAS)
    assert r["sintoma"] == "rendimiento"
    assert r["clasificacion"] == "Incidente de rendimiento"
    assert r["categoria"]["nombre"] == "Aplicaciones"
    assert r["prioridad_sugerida"] == "alta"
    assert 0 < r["confianza"] <= 1
    assert "Saturación del pool de conexiones" in r["causas_probables"]


def test_clasifica_textos_nuevos_que_no_estan_en_el_corpus():
    c = _clasificador()
    casos = {
        "No puedo entrar al sistema, me dice usuario bloqueado": ("acceso", "Accesos"),
        "La impresora del segundo piso no imprime": ("hardware", "Hardware"),
        "Se cayó la red en toda la oficina de Trujillo": ("conectividad", "Redes"),
        "Me llegó un correo raro pidiendo mi clave del banco": ("seguridad", None),
    }
    for texto, (sintoma, categoria) in casos.items():
        r = c.clasificar(texto, "", CATEGORIAS)
        assert r["sintoma"] == sintoma, (texto, r["sintoma"])
        if categoria:
            assert r["categoria"]["nombre"] == categoria


def test_prioridad_baja_para_solicitudes_simples():
    r = _clasificador().clasificar("Solicito instalar Adobe Acrobat en mi laptop", "Cuando puedan, no es urgente.", CATEGORIAS)
    assert r["prioridad_sugerida"] == "baja"


def test_el_historico_de_la_base_entrena_la_categoria():
    c = Clasificador()
    estado = c.entrenar([("Falla en el lector biométrico de asistencia", "Hardware")] * 3)
    assert estado["tickets_historicos"] == 3


def test_fragmentar_articulo():
    contenido = "\n\n".join(f"Paso {i} — " + "texto " * 60 for i in range(1, 5))
    fragmentos = fragmentar("Optimización de consultas SQL", "Resumen", contenido)
    assert fragmentos[0].startswith("Optimización de consultas SQL")
    assert len(fragmentos) >= 3


LOG_MOCKUP = """2026-10-03 21:14:12 ERROR [api] Database connection timeout to crm-db.company.com
2026-10-03 21:14:13 WARN  [service] Response time detected (5230ms)
2026-10-03 21:14:14 INFO  [pool] Active connections: 92 / 100
2026-10-03 21:14:15 WARN  [pool] Wait queue length: 18
2026-10-03 21:14:16 INFO  [cache] Cache hit ratio: 61%
2026-10-03 21:14:18 ERROR [api] Retry limit exceeded for customer-query"""


def test_analizador_detecta_los_patrones_del_mockup():
    r = analizar(LOG_MOCKUP)
    claves = [e["clave"] for e in r["eventos"]]
    assert r["lineas"] == 6
    assert claves[0] == "timeout_bd"
    assert {"respuesta_lenta", "pool", "cola", "reintentos", "cache"} <= set(claves)
    assert r["severidad"] == "critical"
    assert "saturación del pool" in r["diagnostico"]
    assert "Revisar conexiones no liberadas." in r["acciones_recomendadas"]
    assert r["confianza"] > 0.8
    pool = next(e for e in r["eventos"] if e["clave"] == "pool")
    assert pool["titulo"] == "Connection pool usage 92%" and pool["nivel"] == "info"


def test_analizador_con_formatos_variados_y_sin_errores():
    texto = """[2026-10-03 10:00:01] production.ERROR: SQLSTATE[40P01]: deadlock detected
Oct 3 10:00:02 web01 nginx: 10.0.0.1 - - "GET / HTTP/1.1" 502 157
2026-10-03T10:00:03Z FATAL java.lang.OutOfMemoryError: Java heap space"""
    r = analizar(texto)
    claves = {e["clave"] for e in r["eventos"]}
    assert {"deadlock", "memoria"} <= claves
    assert r["severidad"] == "critical"
    vacio = analizar("2026-10-03 10:00:00 INFO todo bien\n2026-10-03 10:00:01 INFO sigue bien")
    assert vacio["eventos"] == [] and vacio["severidad"] == "info"
