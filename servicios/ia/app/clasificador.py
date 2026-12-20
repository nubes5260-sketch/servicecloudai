"""Clasificación NLP de tickets: tipo de falla, categoría del catálogo y prioridad sugerida.

Modelo: TF-IDF híbrido (palabras + n-gramas de caracteres) con regresión logística (scikit-learn).
Se entrena al arrancar con el corpus semilla de dominio.py y con los tickets históricos de la base
que ya tienen categoría; se reentrena periódicamente o con POST /api/ia/v1/modelo/reentrenar.
"""

import re
import threading
import time
import warnings
from collections import Counter
from dataclasses import dataclass

import numpy as np
from sklearn.linear_model import LogisticRegression
from sklearn.pipeline import Pipeline

from . import dominio
from .texto import normalizar, palabras, vectorizador_hibrido

# Aviso inofensivo de SciPy reciente con el solver lbfgs de scikit-learn 1.6 ("Unknown solver options: iprint")
warnings.filterwarnings("ignore", message="Unknown solver options")

VERSION = "tfidf-logreg-v1"
PRIORIDADES = ["baja", "media", "alta", "critica"]
ETIQUETA_PRIORIDAD = {"baja": "Baja", "media": "Media", "alta": "Alta", "critica": "Crítica"}


def _contiene(texto: str, senal: str) -> bool:
    return re.search(r"\b" + re.escape(senal) + r"\b", texto) is not None


@dataclass
class _Modelos:
    sintoma: Pipeline
    categoria: Pipeline | None
    clases_categoria: list[str]
    vocabulario_sintoma: dict[str, Counter]
    ejemplos: int
    historicos: int
    entrenado_en: float


class Clasificador:
    def __init__(self) -> None:
        self._modelos: _Modelos | None = None
        self._cerrojo = threading.Lock()

    # ------------------------------------------------------------------ entrenamiento

    def entrenar(self, historico: list[tuple[str, str]] | None = None) -> dict:
        historico = [(t, c) for t, c in (historico or []) if t and c]
        textos = [t for t, _ in dominio.EJEMPLOS]
        sintomas = [s for _, s in dominio.EJEMPLOS]

        modelo_sintoma = Pipeline([("tfidf", vectorizador_hibrido()),
                                   ("lr", LogisticRegression(C=12, max_iter=3000, class_weight="balanced"))])
        modelo_sintoma.fit(textos, sintomas)

        # Categoría: el corpus semilla aporta su categoría preferida y la base aporta lo real
        textos_cat = textos + [t for t, _ in historico]
        categorias = [dominio.SINTOMAS[s]["categorias"][0] for s in sintomas] + [c for _, c in historico]
        modelo_categoria = None
        if len(set(categorias)) >= 2:
            modelo_categoria = Pipeline([("tfidf", vectorizador_hibrido()),
                                         ("lr", LogisticRegression(C=8, max_iter=3000, class_weight="balanced"))])
            modelo_categoria.fit(textos_cat, categorias)

        vocabulario = {s: Counter() for s in dominio.SINTOMAS}
        for texto, sintoma in dominio.EJEMPLOS:
            vocabulario[sintoma].update(set(palabras(texto)))

        nuevos = _Modelos(
            sintoma=modelo_sintoma, categoria=modelo_categoria,
            clases_categoria=list(modelo_categoria.classes_) if modelo_categoria else [],
            vocabulario_sintoma=vocabulario, ejemplos=len(textos), historicos=len(historico),
            entrenado_en=time.time(),
        )
        with self._cerrojo:
            self._modelos = nuevos
        return self.estado()

    def estado(self) -> dict:
        m = self._modelos
        if not m:
            return {"entrenado": False}
        return {"entrenado": True, "version": VERSION, "ejemplos_semilla": m.ejemplos,
                "tickets_historicos": m.historicos, "categorias": m.clases_categoria,
                "entrenado_en": time.strftime("%Y-%m-%dT%H:%M:%S", time.localtime(m.entrenado_en))}

    @property
    def edad_segundos(self) -> float:
        return time.time() - self._modelos.entrenado_en if self._modelos else float("inf")

    # ------------------------------------------------------------------ predicción

    def clasificar(self, titulo: str, descripcion: str = "", categorias_org: list[dict] | None = None) -> dict:
        if self._modelos is None:
            self.entrenar()
        m = self._modelos
        texto = f"{titulo}. {titulo}. {descripcion or ''}"  # el título pesa doble

        probas = m.sintoma.predict_proba([texto])[0]
        orden = np.argsort(probas)[::-1]
        clases = list(m.sintoma.classes_)
        sintoma = clases[orden[0]]
        confianza = float(probas[orden[0]])
        alternativa = clases[orden[1]] if len(orden) > 1 else None
        info = dominio.SINTOMAS[sintoma]

        categoria = self._elegir_categoria(texto, sintoma, categorias_org)
        prioridad, senales = self._prioridad(f"{titulo} {descripcion or ''}", sintoma)
        clave = self._terminos_clave(texto, sintoma)

        explicacion = (
            f"{info['etiqueta']} ({round(confianza * 100)} % de confianza). "
            + (f"Términos determinantes: {', '.join(clave)}. " if clave else "")
            + (f"Señales de impacto/urgencia: {', '.join(senales)}. " if senales else "Sin señales fuertes de urgencia. ")
            + f"Prioridad sugerida: {ETIQUETA_PRIORIDAD[prioridad]}."
        )
        return {
            "sintoma": sintoma,
            "clasificacion": info["etiqueta"],
            "confianza": round(confianza, 4),
            "alternativa": dominio.SINTOMAS[alternativa]["etiqueta"] if alternativa else None,
            "categoria": categoria,
            "prioridad_sugerida": prioridad,
            "prioridad_etiqueta": ETIQUETA_PRIORIDAD[prioridad],
            "causas_probables": info["causas"],
            "pasos_sugeridos": info["pasos"],
            "terminos_clave": clave,
            "senales": senales,
            "explicacion": explicacion,
            "modelo": VERSION,
        }

    def _elegir_categoria(self, texto: str, sintoma: str, categorias_org: list[dict] | None) -> dict:
        preferidas = dominio.SINTOMAS[sintoma]["categorias"]
        m = self._modelos
        probas: dict[str, float] = {}
        if m.categoria is not None:
            probas = dict(zip(m.clases_categoria, m.categoria.predict_proba([texto])[0]))

        if not categorias_org:
            nombre = max(probas, key=probas.get) if probas else preferidas[0]
            return {"id": None, "nombre": nombre}

        mejor, puntaje_mejor = None, -1.0
        for cat in categorias_org:
            nombre = cat["nombre"]
            puntaje = probas.get(nombre, 0.0)
            coincidencias = [i for i, p in enumerate(preferidas) if normalizar(p) == normalizar(nombre)]
            if coincidencias:
                puntaje += 0.35 / (1 + coincidencias[0])
            if puntaje > puntaje_mejor:
                mejor, puntaje_mejor = cat, puntaje
        return {"id": mejor["id"], "nombre": mejor["nombre"]} if mejor else {"id": None, "nombre": preferidas[0]}

    def _prioridad(self, texto: str, sintoma: str) -> tuple[str, list[str]]:
        t = normalizar(texto)
        impacto = [s for s in dominio.SENALES_IMPACTO_ALTO if _contiene(t, s)]
        urgencia = [s for s in dominio.SENALES_URGENCIA_ALTA if _contiene(t, s)]
        bajas = [s for s in dominio.SENALES_IMPACTO_BAJO + dominio.SENALES_URGENCIA_BAJA if _contiene(t, s)]
        puntaje = len(impacto) + len(urgencia) - len(bajas) + dominio.PESO_SINTOMA.get(sintoma, 0)
        if puntaje >= 5:
            prioridad = "critica"
        elif puntaje >= 2:
            prioridad = "alta"
        elif puntaje >= 1:
            prioridad = "media"
        else:
            prioridad = "baja"
        return prioridad, list(dict.fromkeys(impacto + urgencia))[:6]

    def _terminos_clave(self, texto: str, sintoma: str) -> list[str]:
        vocabulario = self._modelos.vocabulario_sintoma.get(sintoma, Counter())
        vistos = []
        for p in palabras(texto):
            if p in vocabulario and p not in vistos:
                vistos.append(p)
        return vistos[:5]


clasificador = Clasificador()
