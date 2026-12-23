"""Evaluación offline del motor de IA: clasificación, prioridad sugerida y recuperación RAG.

Ejecutar (desde la raíz del repo, con el entorno local encendido; solo lee la base):
  docker run --rm -u root --network servicecloudai_default -v ./servicios/ia:/srv -w /srv \
    -e DB_HOST=pgsql -e DB_DATABASE=servicecloud_ai -e DB_USERNAME=servicecloud -e DB_PASSWORD=secret \
    servicecloudai-ia:dev python -m evaluacion.evaluar

Escribe evaluacion/resultados/metricas.json. Las figuras se generan aparte con evaluacion/figuras.py.
"""

import json
import random
import statistics
import time
from collections import Counter
from pathlib import Path

import numpy as np
from scipy.stats import binomtest
from sklearn.dummy import DummyClassifier
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import (accuracy_score, cohen_kappa_score, confusion_matrix,
                             precision_recall_fscore_support)
from sklearn.model_selection import StratifiedKFold
from sklearn.naive_bayes import MultinomialNB
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import normalize

from app import dominio
from app.clasificador import PRIORIDADES, Clasificador
from app.texto import STOPWORDS, normalizar, palabras, vectorizador_hibrido

from .conjunto_prueba import CASOS, CONSULTAS_RAG, CONSULTAS_RAG_PARAFRASEADAS

SEMILLA = 42
CLASES = list(dominio.SINTOMAS)
SALIDA = Path(__file__).parent / "resultados"


# ---------------------------------------------------------------------- modelos comparados

def _texto(titulo: str, descripcion: str) -> str:
    return f"{titulo}. {titulo}. {descripcion}"  # igual que Clasificador.clasificar (el título pesa doble)


def _tfidf_palabras() -> TfidfVectorizer:
    return TfidfVectorizer(preprocessor=normalizar, stop_words=STOPWORDS, ngram_range=(1, 2),
                           sublinear_tf=True, token_pattern=r"(?u)\b[a-z0-9]{3,}\b")


def _tfidf_caracteres() -> TfidfVectorizer:
    return TfidfVectorizer(preprocessor=normalizar, analyzer="char_wb", ngram_range=(3, 5), sublinear_tf=True)


class ReglasPalabrasClave:
    """Línea base léxica: gana la clase cuyo vocabulario del corpus semilla comparte más palabras con el ticket."""

    def fit(self, textos, etiquetas):
        self.vocab = {c: set() for c in CLASES}
        for t, e in zip(textos, etiquetas):
            self.vocab[e].update(palabras(t))
        self.mayoritaria = Counter(etiquetas).most_common(1)[0][0]
        return self

    def predict(self, textos):
        salida = []
        for t in textos:
            p = set(palabras(t))
            puntajes = {c: len(p & v) for c, v in self.vocab.items()}
            mejor = max(puntajes.values())
            salida.append(self.mayoritaria if mejor == 0 else max(puntajes, key=puntajes.get))
        return salida


def _lr(c: float = 12) -> LogisticRegression:
    return LogisticRegression(C=c, max_iter=3000, class_weight="balanced")


MODELOS = {
    "Clase mayoritaria": lambda: DummyClassifier(strategy="most_frequent"),
    "Reglas por palabras clave": ReglasPalabrasClave,
    "Naive Bayes (TF-IDF de palabras)": lambda: Pipeline([("tfidf", _tfidf_palabras()), ("nb", MultinomialNB(alpha=0.3))]),
    "Regresión logística, solo palabras": lambda: Pipeline([("tfidf", _tfidf_palabras()), ("lr", _lr())]),
    "Regresión logística, solo caracteres": lambda: Pipeline([("tfidf", _tfidf_caracteres()), ("lr", _lr())]),
    "ServiceCloud AI (TF-IDF híbrido + regresión logística)": lambda: Pipeline([("tfidf", vectorizador_hibrido()), ("lr", _lr())]),
}
PRODUCCION = "ServiceCloud AI (TF-IDF híbrido + regresión logística)"


# ---------------------------------------------------------------------- métricas

def metricas(y, p) -> dict:
    pr, re, f1, _ = precision_recall_fscore_support(y, p, labels=CLASES, average="macro", zero_division=0)
    return {"exactitud": accuracy_score(y, p), "precision_macro": pr, "recall_macro": re, "f1_macro": f1}


def intervalo_bootstrap(y, p, n: int = 2000) -> dict:
    """IC 95 % por percentiles remuestreando los casos de prueba."""
    rng = np.random.default_rng(SEMILLA)
    y, p = np.array(y), np.array(p)
    exactitudes, f1s = [], []
    for _ in range(n):
        idx = rng.integers(0, len(y), len(y))
        m = metricas(y[idx], p[idx])
        exactitudes.append(m["exactitud"])
        f1s.append(m["f1_macro"])
    q = lambda v: [float(np.percentile(v, 2.5)), float(np.percentile(v, 97.5))]  # noqa: E731
    return {"exactitud": q(exactitudes), "f1_macro": q(f1s)}


def mcnemar(y, a, b) -> dict:
    """Prueba exacta de McNemar: ¿los dos modelos se equivocan en casos distintos con distinta frecuencia?"""
    solo_a = sum(1 for yi, ai, bi in zip(y, a, b) if ai == yi and bi != yi)
    solo_b = sum(1 for yi, ai, bi in zip(y, a, b) if bi == yi and ai != yi)
    n = solo_a + solo_b
    valor_p = binomtest(solo_a, n, 0.5).pvalue if n else 1.0
    return {"acierta_solo_produccion": solo_a, "acierta_solo_base": solo_b, "valor_p": float(valor_p)}


def validacion_cruzada(textos, etiquetas, repeticiones: int = 10) -> dict:
    """5 pliegues estratificados × 10 repeticiones sobre el corpus semilla (96 ejemplos)."""
    resultado = {}
    for nombre, fabrica in MODELOS.items():
        exactitudes, f1s = [], []
        for r in range(repeticiones):
            skf = StratifiedKFold(n_splits=5, shuffle=True, random_state=SEMILLA + r)
            pred = [None] * len(textos)
            for entrenamiento, prueba in skf.split(textos, etiquetas):
                m = fabrica().fit([textos[i] for i in entrenamiento], [etiquetas[i] for i in entrenamiento])
                for i, pi in zip(prueba, m.predict([textos[i] for i in prueba])):
                    pred[i] = pi
            mm = metricas(etiquetas, pred)
            exactitudes.append(mm["exactitud"])
            f1s.append(mm["f1_macro"])
        resultado[nombre] = {"exactitud_media": statistics.mean(exactitudes), "exactitud_de": statistics.stdev(exactitudes),
                             "f1_macro_media": statistics.mean(f1s), "f1_macro_de": statistics.stdev(f1s)}
    return resultado


def calibracion(confianzas, aciertos, bins: int = 5) -> dict:
    bordes = np.linspace(0, 1, bins + 1)
    filas, ece = [], 0.0
    for i in range(bins):
        sel = [j for j, c in enumerate(confianzas) if bordes[i] <= c < bordes[i + 1] or (i == bins - 1 and c == 1)]
        if not sel:
            continue
        conf = float(np.mean([confianzas[j] for j in sel]))
        exa = float(np.mean([aciertos[j] for j in sel]))
        ece += len(sel) / len(confianzas) * abs(conf - exa)
        filas.append({"desde": float(bordes[i]), "hasta": float(bordes[i + 1]), "casos": len(sel),
                      "confianza_media": conf, "exactitud": exa})
    return {"intervalos": filas, "ece": ece}


# ---------------------------------------------------------------------- RAG

def evaluar_rag() -> dict:
    from app import db
    from app.auth import Contexto
    from app.rag import Rag, fragmentar

    articulos = db.todos("""
        SELECT a.id, a.organizacion_id, a.codigo, a.titulo, a.resumen, a.contenido, a.visibilidad,
               c.nombre AS categoria, c.icono
        FROM articulos_conocimiento a JOIN categorias_conocimiento c ON c.id = a.categoria_id
        WHERE a.estado = 'publicado' ORDER BY a.id""")  # solo lectura: no toca documentos_rag
    fragmentos = []
    for art in articulos:
        for numero, texto in enumerate(fragmentar(art["titulo"], art["resumen"], art["contenido"])):
            fragmentos.append({"id": len(fragmentos), "numero": numero, "contenido": texto, "documento_id": art["id"], "articulo": art})

    rag = Rag()
    rag._indice = rag._construir(fragmentos, firma=())
    i = rag._indice
    admin = Contexto(usuario_id=0, organizacion_id=None, rol="ADMIN_SAAS")

    def ranking(consulta: str, peso_semantico: float, bono_titulo: bool) -> list[str]:
        q = normalize(i.vectorizador.transform([consulta]))
        lexica = (i.matriz_tfidf @ q.T).toarray().ravel()
        semantica = np.clip(i.matriz_lsa @ normalize(i.svd.transform(q)).ravel(), 0, 1)
        puntajes = peso_semantico * semantica + (1 - peso_semantico) * lexica
        terminos = set(palabras(consulta))
        por_articulo: dict[str, float] = {}
        for idx, f in enumerate(i.fragmentos):
            art = f["articulo"]
            valor = float(puntajes[idx]) + (0.08 if bono_titulo and terminos & set(palabras(art["titulo"])) else 0)
            por_articulo[art["codigo"]] = max(por_articulo.get(art["codigo"], -1), valor)
        return sorted(por_articulo, key=por_articulo.get, reverse=True)

    todas = CONSULTAS_RAG + CONSULTAS_RAG_PARAFRASEADAS
    # Control: la variante híbrida reproduce el orden del servicio en producción (rag.buscar)
    for consulta, _ in todas:
        servicio = [r["codigo"] for r in rag.buscar(consulta, admin, limite=10, minimo=-1)]
        assert servicio == ranking(consulta, 0.55, True)[:len(servicio)], consulta

    variantes = {
        "Solo léxica (TF-IDF)": (0.0, False),
        "Solo semántica (LSA)": (1.0, False),
        "Híbrida sin bono de título": (0.55, False),
        "Híbrida de producción (0,55 LSA + 0,45 TF-IDF + título)": (0.55, True),
    }
    conjuntos = {"directas": CONSULTAS_RAG, "parafraseadas": CONSULTAS_RAG_PARAFRASEADAS}
    resultado, detalle = {}, []
    for nombre_conjunto, consultas in conjuntos.items():
        resultado[nombre_conjunto] = {}
        for nombre, (peso, bono) in variantes.items():
            h1 = h3 = rr = 0.0
            for consulta, relevantes in consultas:
                orden = ranking(consulta, peso, bono)
                posicion = next(k for k, c in enumerate(orden, 1) if c in relevantes)
                h1 += posicion == 1
                h3 += posicion <= 3
                rr += 1 / posicion
                if bono:
                    detalle.append({"conjunto": nombre_conjunto, "consulta": consulta, "relevantes": sorted(relevantes),
                                    "top3": orden[:3], "posicion": posicion})
            n = len(consultas)
            resultado[nombre_conjunto][nombre] = {"hit@1": h1 / n, "hit@3": h3 / n, "mrr": rr / n}

    tiempos = []
    for consulta, _ in todas * 5:
        t0 = time.perf_counter()
        rag.buscar(consulta, admin)
        tiempos.append((time.perf_counter() - t0) * 1000)
    return {"articulos": len(articulos), "fragmentos": len(fragmentos), "dimensiones_lsa": int(i.matriz_lsa.shape[1]),
            "consultas": {k: len(v) for k, v in conjuntos.items()}, "variantes": resultado, "detalle_produccion": detalle,
            "latencia_ms": {"mediana": statistics.median(tiempos), "p95": float(np.percentile(tiempos, 95))}}


# ---------------------------------------------------------------------- principal

def main() -> None:
    random.seed(SEMILLA)
    np.random.seed(SEMILLA)
    semillas_txt = [t for t, _ in dominio.EJEMPLOS]
    semillas_y = [s for _, s in dominio.EJEMPLOS]
    textos = [_texto(t, d) for t, d, _, _ in CASOS]
    y = [s for _, _, s, _ in CASOS]
    y_prio = [p for _, _, _, p in CASOS]

    # 1) Modelo de producción tal como responde el servicio (Clasificador.clasificar)
    motor = Clasificador()
    motor.entrenar()
    respuestas, tiempos = [], []
    for titulo, descripcion, _, _ in CASOS:
        t0 = time.perf_counter()
        respuestas.append(motor.clasificar(titulo, descripcion))
        tiempos.append((time.perf_counter() - t0) * 1000)
    pred_prod = [r["sintoma"] for r in respuestas]

    # 2) Todos los modelos entrenados con el mismo corpus semilla y probados con el mismo conjunto
    prueba = {}
    predicciones = {}
    for nombre, fabrica in MODELOS.items():
        p = list(fabrica().fit(semillas_txt, semillas_y).predict(textos))
        predicciones[nombre] = p
        prueba[nombre] = {**metricas(y, p), "ic95": intervalo_bootstrap(y, p)}
    assert predicciones[PRODUCCION] == pred_prod, "el pipeline evaluado debe coincidir con el servicio"
    for nombre, p in predicciones.items():
        if nombre != PRODUCCION:
            prueba[nombre]["mcnemar_vs_produccion"] = mcnemar(y, pred_prod, p)

    pr, re, f1, soporte = precision_recall_fscore_support(y, pred_prod, labels=CLASES, zero_division=0)
    por_clase = {c: {"etiqueta": dominio.SINTOMAS[c]["etiqueta"], "precision": float(pr[k]), "recall": float(re[k]),
                     "f1": float(f1[k]), "soporte": int(soporte[k])} for k, c in enumerate(CLASES)}
    matriz = confusion_matrix(y, pred_prod, labels=CLASES).tolist()

    pipeline = MODELOS[PRODUCCION]().fit(semillas_txt, semillas_y)
    probas = pipeline.predict_proba(textos)
    clases_modelo = list(pipeline.classes_)
    top2 = np.mean([y[k] in [clases_modelo[j] for j in np.argsort(probas[k])[::-1][:2]] for k in range(len(y))])
    confianzas = [r["confianza"] for r in respuestas]
    aciertos = [int(a == b) for a, b in zip(pred_prod, y)]
    errores = [{"titulo": CASOS[k][0], "real": y[k], "predicho": pred_prod[k], "confianza": confianzas[k],
                "alternativa": respuestas[k]["alternativa"]} for k in range(len(y)) if not aciertos[k]]

    # 3) Prioridad sugerida (reglas de impacto/urgencia + peso por tipo de falla)
    ordinal = {p: k for k, p in enumerate(PRIORIDADES)}
    pred_prio = [r["prioridad_sugerida"] for r in respuestas]
    real_n = [ordinal[p] for p in y_prio]

    def eval_prioridad(pred: list[str]) -> dict:
        pn = [ordinal[p] for p in pred]
        return {"exactitud": accuracy_score(y_prio, pred),
                "error_absoluto_medio": float(np.mean(np.abs(np.array(pn) - np.array(real_n)))),
                "exactitud_a_un_nivel": float(np.mean(np.abs(np.array(pn) - np.array(real_n)) <= 1)),
                "kappa_ponderado": float(cohen_kappa_score(real_n, pn, weights="quadratic"))}

    prioridad = {
        "distribucion_real": dict(Counter(y_prio)),
        "produccion": eval_prioridad(pred_prio),
        "siempre_media": eval_prioridad(["media"] * len(y_prio)),
        "matriz": confusion_matrix(y_prio, pred_prio, labels=PRIORIDADES).tolist(),
        "subestima_criticas": sum(1 for r, p in zip(y_prio, pred_prio) if r == "critica" and ordinal[p] < ordinal["alta"]),
    }

    resultado = {
        "generado_en": time.strftime("%Y-%m-%dT%H:%M:%S"),
        "corpus_semilla": {"ejemplos": len(semillas_txt), "por_clase": dict(Counter(semillas_y))},
        "conjunto_prueba": {"casos": len(CASOS), "por_clase": dict(Counter(y))},
        "clases": CLASES,
        "validacion_cruzada": validacion_cruzada(semillas_txt, semillas_y),
        "prueba": prueba,
        "produccion": {"por_clase": por_clase, "matriz_confusion": matriz, "exactitud_top2": float(top2),
                       "calibracion": calibracion(confianzas, aciertos), "errores": errores,
                       "latencia_ms": {"mediana": statistics.median(tiempos), "p95": float(np.percentile(tiempos, 95))}},
        "prioridad": prioridad,
        "rag": evaluar_rag(),
    }
    SALIDA.mkdir(exist_ok=True)
    (SALIDA / "metricas.json").write_text(json.dumps(resultado, ensure_ascii=False, indent=2), encoding="utf-8")

    print(f"Prueba ({len(CASOS)} casos)")
    for nombre, m in prueba.items():
        mc = m.get("mcnemar_vs_produccion", {})
        print(f"  {nombre:58s} exact={m['exactitud']:.3f} F1={m['f1_macro']:.3f} "
              f"IC95 F1=[{m['ic95']['f1_macro'][0]:.3f}, {m['ic95']['f1_macro'][1]:.3f}]"
              + (f"  McNemar p={mc['valor_p']:.4f}" if mc else ""))
    print("Validación cruzada (semillas)")
    for nombre, m in resultado["validacion_cruzada"].items():
        print(f"  {nombre:58s} exact={m['exactitud_media']:.3f}±{m['exactitud_de']:.3f} F1={m['f1_macro_media']:.3f}±{m['f1_macro_de']:.3f}")
    print("Top-2:", round(top2, 3), "ECE:", round(resultado["produccion"]["calibracion"]["ece"], 3))
    print("Prioridad:", prioridad["produccion"], "| siempre media:", prioridad["siempre_media"])
    print("RAG:", json.dumps(resultado["rag"]["variantes"], ensure_ascii=False))
    print("Matriz prioridad (filas real baja..critica):", prioridad["matriz"])
    print("Calibración:", json.dumps(resultado["produccion"]["calibracion"], ensure_ascii=False))
    print("RAG fallas:", [d for d in resultado["rag"]["detalle_produccion"] if d["posicion"] > 1])
    print("Errores:", len(errores))
    for e in errores:
        print("  -", e["titulo"], "|", e["real"], "->", e["predicho"], e["confianza"])


if __name__ == "__main__":
    main()
