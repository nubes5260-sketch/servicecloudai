"""El LLM solo redacta para los planes que lo incluyen y hasta la cuota mensual (sin base de datos)."""

from app import asistente


def _simular(monkeypatch, plan: str | None, usadas: int) -> None:
    def uno(sql, params=None):
        if "planes_saas" in sql:
            return {"nombre": plan} if plan else None
        return {"n": usadas}

    monkeypatch.setattr(asistente.db, "uno", uno)
    monkeypatch.setattr(asistente.servicio, "asegurar_modelos", lambda: {"generativo": 9})


def test_enterprise_dentro_de_la_cuota_usa_llm(monkeypatch):
    _simular(monkeypatch, "Enterprise", 10)
    assert asistente._cuota_llm(1) is True


def test_enterprise_con_la_cuota_agotada_responde_local(monkeypatch):
    _simular(monkeypatch, "Enterprise", asistente.config.llm_cuota_mensual)
    assert asistente._cuota_llm(1) is False


def test_planes_sin_llm_responden_local(monkeypatch):
    for plan in ("Starter", "Business", None):
        _simular(monkeypatch, plan, 0)
        assert asistente._cuota_llm(1) is False


def test_admin_saas_sin_organizacion_no_tiene_cuota(monkeypatch):
    _simular(monkeypatch, None, 0)
    assert asistente._cuota_llm(None) is True
