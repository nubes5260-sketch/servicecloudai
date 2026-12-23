# Evaluación del motor de IA

Este directorio mide la calidad del clasificador de tickets, de la prioridad sugerida y de la búsqueda RAG
con un conjunto de prueba etiquetado y reproducible.

| Archivo | Contenido |
|---|---|
| `conjunto_prueba.py` | 135 tickets de prueba (15 por clase), con tipo de falla y prioridad de referencia, más 22 consultas directas y 14 parafraseadas para el RAG. **Son datos sintéticos**, redactados con asistencia de IA generativa y revisados por el equipo, y no repiten frases del corpus semilla. |
| `evaluar.py` | Entrena todos los modelos con el mismo corpus semilla (96 ejemplos de `app/dominio.py`) y los prueba con el mismo conjunto. Calcula exactitud, precisión, recall y F1 macro, intervalos de confianza al 95 % por bootstrap, la prueba de McNemar, una validación cruzada estratificada (5 pliegues × 10 repeticiones), la calibración (ECE), la prioridad (exactitud, MAE, κ ponderado) y Hit@1, Hit@3 y MRR del RAG. |
| `figuras.py` | Genera las figuras PNG de `resultados/` a partir de `resultados/metricas.json`. |

## Cómo ejecutarla

Requiere el entorno local encendido (`docker compose up -d`). El script solo lee los artículos publicados: no escribe en la base.

```bash
docker run --rm -u root --network servicecloudai_default -v ./servicios/ia:/srv -w /srv \
  -e DB_HOST=pgsql -e DB_DATABASE=servicecloud_ai -e DB_USERNAME=servicecloud -e DB_PASSWORD=secret \
  servicecloudai-ia:dev python -m evaluacion.evaluar

docker run --rm -v ./servicios/ia/evaluacion:/e -w /e informe-py python figuras.py   # cualquier imagen con matplotlib
```

El script verifica que el modelo evaluado da las mismas predicciones que `Clasificador.clasificar` y
que la variante híbrida del RAG reproduce el orden de `rag.buscar`; si no, se detiene.

## Resultados (21/12/2026)

**Tipo de falla, 135 tickets de prueba**

| Modelo | Exactitud | F1 macro | IC 95 % (F1) | McNemar frente a producción |
|---|---|---|---|---|
| Clase mayoritaria | 0.111 | 0.022 | 0.014–0.031 | p < 0.001 |
| Reglas por palabras clave | 0.556 | 0.570 | 0.473–0.643 | p < 0.001 |
| Naive Bayes (TF-IDF de palabras) | 0.607 | 0.612 | 0.521–0.682 | p = 0.001 |
| Regresión logística, solo palabras | 0.652 | 0.651 | 0.566–0.719 | p = 0.019 |
| Regresión logística, solo caracteres | 0.704 | 0.706 | 0.625–0.776 | p = 0.344 |
| **Producción: TF-IDF híbrido + regresión logística** | **0.733** | **0.730** | 0.650–0.798 | — |

- La clase correcta está entre las 2 primeras en el 85.9 % de los casos. Una clasificación tarda 3.5 ms (mediana).
- La confianza informada es baja en valor absoluto (ECE 0.31), pero ordena bien: con confianza ≥ 0.4 el modelo acierta entre el 87 % y el 100 %.
- La clase más difícil es hardware (F1 0.54), que se confunde con infraestructura, conectividad y error de aplicación.
- La validación cruzada sobre las 96 semillas da F1 0.45 ± 0.03. Es más baja porque las semillas son frases cortas sin descripción y cada pliegue entrena con solo 77 ejemplos.

**Prioridad sugerida.** Exactitud 0.267, error absoluto medio 0.99 niveles y κ ponderado 0.21. Responder siempre «media»
logra 0.407 de exactitud (κ = 0). Las reglas de palabras clave **subestiman** la prioridad: nunca proponen «crítica»
y 9 de las 15 críticas quedan en «media» o «baja». Por eso la prioridad se muestra como sugerencia y la decide el técnico.

**RAG, 7 artículos y 22 fragmentos.** Con las 22 consultas directas todas las variantes aciertan el primer
resultado (Hit@1 = 1.0). Con las 14 consultas parafraseadas:

| Variante | Hit@1 | Hit@3 | MRR |
|---|---|---|---|
| Solo léxica (TF-IDF) | 0.71 | 0.86 | 0.80 |
| Solo semántica (LSA) | 0.57 | 0.93 | 0.75 |
| Híbrida de producción | 0.57 | 0.93 | 0.75 |

La parte semántica recupera más artículos dentro de los tres primeros (la recomendación del ticket usa 3 fuentes, `limite=3`), pero acierta menos el primero.
Con solo 7 artículos estas cifras son orientativas: una consulta cambia el Hit@1 en 7 puntos.
