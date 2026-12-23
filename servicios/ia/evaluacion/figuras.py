"""Figuras de la evaluación del motor de IA a partir de resultados/metricas.json (solo necesita matplotlib).

  docker run --rm -v ./servicios/ia/evaluacion:/e -w /e informe-py python figuras.py
"""

import json
from pathlib import Path

import matplotlib

matplotlib.use("Agg")
import matplotlib.pyplot as plt  # noqa: E402
import numpy as np  # noqa: E402
from matplotlib.ticker import FuncFormatter  # noqa: E402

DIR = Path(__file__).parent / "resultados"
M = json.loads((DIR / "metricas.json").read_text(encoding="utf-8"))

AZUL, NARANJA, AGUA = "#257de0", "#f47230", "#00b894"
GRIS, TEXTO, TEXTO2, REJILLA = "#b8b8b8", "#191919", "#666666", "#e6e6e6"
plt.rcParams.update({
    "font.family": "DejaVu Sans", "font.size": 9, "axes.edgecolor": REJILLA, "axes.labelcolor": TEXTO2,
    "xtick.color": TEXTO2, "ytick.color": TEXTO2, "axes.spines.top": False, "axes.spines.right": False,
    "axes.titleweight": "bold", "axes.titlesize": 10, "axes.titlecolor": TEXTO, "axes.titlelocation": "left",
})
CORTO = {"rendimiento": "Rendimiento", "error_aplicacion": "Error de aplicación", "conectividad": "Conectividad",
         "acceso": "Accesos", "software": "Software", "hardware": "Hardware", "infraestructura": "Infraestructura",
         "correo": "Correo y colab.", "seguridad": "Seguridad"}


UN_DECIMAL = FuncFormatter(lambda v, _: f"{v:.1f}")


def guardar(fig, nombre):
    # Un decimal en los ejes de proporciones (0 a 1); los ejes de categorías tienen límites mayores
    for ax in [a for a in fig.axes if not a.images]:
        if ax.get_xlim()[1] <= 1.2:
            ax.xaxis.set_major_formatter(UN_DECIMAL)
        if ax.get_ylim()[1] <= 1.2:
            ax.yaxis.set_major_formatter(UN_DECIMAL)
    fig.savefig(DIR / nombre, dpi=200, bbox_inches="tight", facecolor="white")
    plt.close(fig)
    print("  ", nombre)


def modelos_f1():
    prueba = M["prueba"]
    nombres = list(prueba)[::-1]
    f1 = [prueba[n]["f1_macro"] for n in nombres]
    lo = [prueba[n]["f1_macro"] - prueba[n]["ic95"]["f1_macro"][0] for n in nombres]
    hi = [prueba[n]["ic95"]["f1_macro"][1] - prueba[n]["f1_macro"] for n in nombres]
    colores = [AZUL if n.startswith("ServiceCloud") else GRIS for n in nombres]
    fig, ax = plt.subplots(figsize=(6.4, 3.0))
    y = np.arange(len(nombres))
    ax.barh(y, f1, color=colores, height=0.55, xerr=[lo, hi], error_kw={"ecolor": TEXTO2, "lw": 1, "capsize": 3})
    for yi, v, h in zip(y, f1, hi):
        ax.text(v + h + 0.015, yi, f"{v:.3f}", va="center", color=TEXTO, fontsize=8.5)
    ax.set_yticks(y, [n.replace(" (TF-IDF híbrido + regresión logística)", "\n(TF-IDF híbrido + reg. logística)") for n in nombres])
    ax.set_xlim(0, 1)
    ax.set_xlabel("F1 macro (barras de error: IC 95 % por bootstrap, 2000 remuestreos)")
    ax.xaxis.grid(True, color=REJILLA, lw=0.6)
    ax.set_axisbelow(True)
    ax.set_title(f"F1 macro por modelo · {M['conjunto_prueba']['casos']} tickets de prueba sintéticos, 9 clases")
    guardar(fig, "fig-modelos-f1.png")


def matriz(valores, filas, columnas, titulo, nombre, xlabel, ylabel, ancho=6.4, alto=5.0):
    v = np.array(valores)
    fig, ax = plt.subplots(figsize=(ancho, alto))
    ax.imshow(v, cmap="Blues", vmin=0, vmax=max(v.max(), 1))
    for i in range(v.shape[0]):
        for j in range(v.shape[1]):
            if v[i, j]:
                ax.text(j, i, v[i, j], ha="center", va="center", fontsize=8.5,
                        color="white" if v[i, j] > v.max() * 0.55 else TEXTO, fontweight="bold" if i == j else "normal")
    ax.set_xticks(range(len(columnas)), columnas, rotation=35, ha="right")
    ax.set_yticks(range(len(filas)), filas)
    ax.set_xlabel(xlabel)
    ax.set_ylabel(ylabel)
    for s in ax.spines.values():
        s.set_visible(False)
    ax.set_title(titulo)
    guardar(fig, nombre)


def por_clase():
    pc = M["produccion"]["por_clase"]
    clases = sorted(pc, key=lambda c: pc[c]["f1"])
    fig, ax = plt.subplots(figsize=(6.4, 3.2))
    y = np.arange(len(clases))
    alto = 0.26
    for k, (met, color, et) in enumerate([("precision", AZUL, "Precisión"), ("recall", NARANJA, "Recall"), ("f1", AGUA, "F1")]):
        ax.barh(y + (1 - k) * alto, [pc[c][met] for c in clases], height=alto - 0.03, color=color, label=et)
    for yi, c in zip(y, clases):
        ax.text(pc[c]["f1"] + 0.01, yi - alto, f"{pc[c]['f1']:.2f}", va="center", fontsize=7.5, color=TEXTO)
    ax.set_yticks(y, [CORTO[c] for c in clases])
    ax.set_xlim(0, 1.08)
    ax.xaxis.grid(True, color=REJILLA, lw=0.6)
    ax.set_axisbelow(True)
    ax.legend(ncol=3, frameon=False, loc="lower center", bbox_to_anchor=(0.45, 1.0), fontsize=8)
    ax.set_title("Precisión, recall y F1 por clase · modelo de producción", pad=22)
    guardar(fig, "fig-por-clase.png")


def calibracion():
    filas = M["produccion"]["calibracion"]["intervalos"]
    fig, ax = plt.subplots(figsize=(4.4, 3.4))
    ax.plot([0, 1], [0, 1], color=GRIS, lw=1, ls="--", label="Calibración perfecta")
    x = [f["confianza_media"] for f in filas]
    y = [f["exactitud"] for f in filas]
    ax.plot(x, y, color=AZUL, lw=2, marker="o", ms=6, label="Modelo de producción")
    for f in filas:
        ax.annotate(f"n={f['casos']}", (f["confianza_media"], f["exactitud"]), textcoords="offset points", xytext=(6, -10), fontsize=7.5, color=TEXTO2)
    ax.set_xlim(0, 1)
    ax.set_ylim(0, 1.05)
    ax.set_xlabel("Confianza media informada")
    ax.set_ylabel("Exactitud observada")
    ax.grid(True, color=REJILLA, lw=0.6)
    ax.legend(frameon=False, fontsize=8, loc="lower right")
    ax.set_title(f"Confianza frente a exactitud (ECE = {M['produccion']['calibracion']['ece']:.2f})")
    guardar(fig, "fig-calibracion.png")


def rag():
    datos = M["rag"]["variantes"]["parafraseadas"]
    variantes = list(datos)
    etiquetas = ["Solo léxica\n(TF-IDF)", "Solo semántica\n(LSA)", "Híbrida sin\nbono de título", "Híbrida de\nproducción"]
    fig, ax = plt.subplots(figsize=(6.4, 3.0))
    x = np.arange(len(variantes))
    ancho = 0.26
    for k, (met, color, et) in enumerate([("hit@1", AZUL, "Hit@1"), ("hit@3", NARANJA, "Hit@3"), ("mrr", AGUA, "MRR")]):
        vals = [datos[v][met] for v in variantes]
        ax.bar(x + (k - 1) * ancho, vals, width=ancho - 0.03, color=color, label=et)
        for xi, val in zip(x, vals):
            ax.text(xi + (k - 1) * ancho, val + 0.015, f"{val:.2f}", ha="center", fontsize=7, color=TEXTO)
    ax.set_xticks(x, etiquetas)
    ax.set_ylim(0, 1.1)
    ax.yaxis.grid(True, color=REJILLA, lw=0.6)
    ax.set_axisbelow(True)
    ax.legend(ncol=3, frameon=False, loc="lower center", bbox_to_anchor=(0.5, 1.0), fontsize=8)
    n = M["rag"]["consultas"]["parafraseadas"]
    ax.set_title(f"Recuperación RAG · {n} consultas parafraseadas, {M['rag']['articulos']} artículos", pad=22)
    guardar(fig, "fig-rag.png")


print("Figuras:")
modelos_f1()
clases = M["clases"]
matriz(M["produccion"]["matriz_confusion"], [CORTO[c] for c in clases], [CORTO[c] for c in clases],
       "Matriz de confusión del tipo de falla · modelo de producción", "fig-confusion.png", "Clase predicha", "Clase real")
por_clase()
calibracion()
matriz(M["prioridad"]["matriz"], ["Baja", "Media", "Alta", "Crítica"], ["Baja", "Media", "Alta", "Crítica"],
       "Prioridad sugerida frente a la de referencia", "fig-prioridad.png", "Prioridad sugerida", "Prioridad de referencia", 4.2, 3.6)
rag()
