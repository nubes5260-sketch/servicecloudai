"""RAG sobre la base de conocimiento.

Indexación: cada artículo publicado se registra en documentos_rag y se divide en fragmentos
(fragmentos_rag) de ~120 palabras. Cada fragmento recibe un embedding LSA (TF-IDF híbrido +
SVD truncada) que se guarda en embedding_json. Si el contenido de un artículo no cambia (mismo
hash SHA-256), se reutilizan sus fragmentos.

Recuperación: búsqueda híbrida = similitud coseno en el espacio LSA (semántica: relaciona
"lentitud" con "consulta lenta") + similitud TF-IDF (coincidencia léxica). Respeta el tenant:
un usuario solo recupera artículos globales o de su organización, y el solicitante no ve los internos.
"""

import hashlib
import logging
import re
import threading
import time
from dataclasses import dataclass

import numpy as np
from sklearn.decomposition import TruncatedSVD
from sklearn.preprocessing import normalize

from . import db
from .auth import Contexto
from .texto import normalizar, palabras, vectorizador_hibrido

log = logging.getLogger("ia.rag")
VERSION = "lsa-hibrido-v1"
PALABRAS_POR_FRAGMENTO = 120


@dataclass
class _Indice:
    fragmentos: list[dict]
    vectorizador: object
    svd: TruncatedSVD | None
    matriz_tfidf: object
    matriz_lsa: np.ndarray | None
    firma: tuple
    indexado_en: float


def fragmentar(titulo: str, resumen: str | None, contenido: str) -> list[str]:
    """Fragmento 0 = título + resumen; luego párrafos agrupados hasta ~120 palabras."""
    fragmentos = [f"{titulo}. {resumen or ''}".strip()]
    actual: list[str] = []
    for parrafo in [p.strip() for p in re.split(r"\n\s*\n", contenido or "") if p.strip()]:
        if actual and len(" ".join(actual + [parrafo]).split()) > PALABRAS_POR_FRAGMENTO:
            fragmentos.append(" ".join(actual))
            actual = []
        actual.append(parrafo)
    if actual:
        fragmentos.append(" ".join(actual))
    return fragmentos


class Rag:
    def __init__(self) -> None:
        self._indice: _Indice | None = None
        self._cerrojo = threading.Lock()

    # ------------------------------------------------------------------ indexación

    def firma_actual(self) -> tuple:
        fila = db.uno("SELECT count(*) AS n, max(actualizado_en) AS ultima, coalesce(sum(id), 0) AS ids "
                      "FROM articulos_conocimiento WHERE estado = 'publicado'")
        return (fila["n"], str(fila["ultima"]), int(fila["ids"]))

    def necesita_reindexar(self) -> bool:
        return self._indice is None or self._indice.firma != self.firma_actual()

    def reindexar(self) -> dict:
        with self._cerrojo:
            inicio = time.perf_counter()
            firma = self.firma_actual()
            articulos = db.todos("""
                SELECT a.id, a.organizacion_id, a.codigo, a.titulo, a.resumen, a.contenido, a.visibilidad,
                       c.nombre AS categoria, c.icono
                FROM articulos_conocimiento a JOIN categorias_conocimiento c ON c.id = a.categoria_id
                WHERE a.estado = 'publicado' ORDER BY a.id""")

            with db.conexion() as con:
                # Documentos de artículos que ya no están publicados
                con.execute("DELETE FROM documentos_rag WHERE articulo_id IS NOT NULL AND articulo_id NOT IN "
                            "(SELECT id FROM articulos_conocimiento WHERE estado = 'publicado')")
                existentes = {f["articulo_id"]: f for f in con.execute(
                    "SELECT id, articulo_id, contenido_hash FROM documentos_rag WHERE articulo_id IS NOT NULL").fetchall()}

                fragmentos: list[dict] = []
                for art in articulos:
                    huella = hashlib.sha256(f"{art['titulo']}\n{art['resumen']}\n{art['contenido']}".encode()).hexdigest()
                    doc = existentes.get(art["id"])
                    if doc and doc["contenido_hash"] == huella:
                        doc_id = doc["id"]
                        filas = con.execute("SELECT id, numero, contenido FROM fragmentos_rag WHERE documento_id = %s ORDER BY numero",
                                            (doc_id,)).fetchall()
                    else:
                        if doc:
                            con.execute("DELETE FROM documentos_rag WHERE id = %s", (doc["id"],))
                        doc_id = con.execute(
                            "INSERT INTO documentos_rag (organizacion_id, articulo_id, nombre, fuente_uri, contenido_hash, estado) "
                            "VALUES (%s, %s, %s, %s, %s, 'pendiente') RETURNING id",
                            (art["organizacion_id"], art["id"], f"{art['codigo']} · {art['titulo']}", f"kb://{art['codigo']}", huella),
                        ).fetchone()["id"]
                        filas = []
                        for numero, texto in enumerate(fragmentar(art["titulo"], art["resumen"], art["contenido"])):
                            fid = con.execute(
                                "INSERT INTO fragmentos_rag (documento_id, numero, contenido, token_count) VALUES (%s, %s, %s, %s) RETURNING id",
                                (doc_id, numero, texto, len(texto.split())),
                            ).fetchone()["id"]
                            filas.append({"id": fid, "numero": numero, "contenido": texto})
                    for f in filas:
                        fragmentos.append({**f, "documento_id": doc_id, "articulo": art})

                indice = self._construir(fragmentos, firma)
                if indice.matriz_lsa is not None:
                    modelo = f"{VERSION}:{indice.matriz_lsa.shape[1]}"
                    with con.cursor() as cur:
                        cur.executemany("UPDATE fragmentos_rag SET embedding_modelo = %s, embedding_json = %s WHERE id = %s",
                                        [(modelo, db.json([round(float(v), 5) for v in vector]), f["id"])
                                         for f, vector in zip(fragmentos, indice.matriz_lsa)])
                con.execute("UPDATE documentos_rag SET estado = 'indexado', indexado_en = now() WHERE articulo_id IS NOT NULL")

            self._indice = indice
            resultado = {"articulos": len(articulos), "fragmentos": len(fragmentos),
                         "dimensiones": int(indice.matriz_lsa.shape[1]) if indice.matriz_lsa is not None else 0,
                         "segundos": round(time.perf_counter() - inicio, 3)}
            log.info("RAG reindexado: %s", resultado)
            return resultado

    def _construir(self, fragmentos: list[dict], firma: tuple) -> _Indice:
        textos = [f"{f['articulo']['titulo']}. {f['contenido']}" for f in fragmentos]
        vectorizador = vectorizador_hibrido()
        if not textos:
            return _Indice([], vectorizador, None, None, None, firma, time.time())
        tfidf = normalize(vectorizador.fit_transform(textos))
        svd, lsa = None, None
        dimensiones = max(2, min(64, len(textos) // 2, tfidf.shape[1] - 1))
        if len(textos) >= 3:
            svd = TruncatedSVD(n_components=dimensiones, random_state=42)
            lsa = normalize(svd.fit_transform(tfidf))
        return _Indice(fragmentos, vectorizador, svd, tfidf, lsa, firma, time.time())

    def estado(self) -> dict:
        i = self._indice
        if not i:
            return {"indexado": False, "fragmentos": 0}
        return {"indexado": True, "version": VERSION, "fragmentos": len(i.fragmentos),
                "articulos": len({f["articulo"]["id"] for f in i.fragmentos}),
                "dimensiones": int(i.matriz_lsa.shape[1]) if i.matriz_lsa is not None else 0,
                "indexado_en": time.strftime("%Y-%m-%dT%H:%M:%S", time.localtime(i.indexado_en))}

    # ------------------------------------------------------------------ recuperación

    def buscar(self, consulta: str, contexto: Contexto, limite: int = 5, minimo: float = 0.05) -> list[dict]:
        if self._indice is None:
            self.reindexar()
        i = self._indice
        if not i.fragmentos or not normalizar(consulta):
            return []

        q_tfidf = normalize(i.vectorizador.transform([consulta]))
        lexica = (i.matriz_tfidf @ q_tfidf.T).toarray().ravel()
        if i.svd is not None:
            q_lsa = normalize(i.svd.transform(q_tfidf))
            semantica = np.clip(i.matriz_lsa @ q_lsa.ravel(), 0, 1)
            puntajes = 0.55 * semantica + 0.45 * lexica
        else:
            puntajes = lexica

        terminos = set(palabras(consulta))
        por_articulo: dict[int, dict] = {}
        for idx in np.argsort(puntajes)[::-1]:
            f = i.fragmentos[idx]
            art = f["articulo"]
            if not self._visible(art, contexto):
                continue
            puntaje = float(puntajes[idx])
            if terminos & set(palabras(art["titulo"])):
                puntaje += 0.08  # el título coincide con la consulta
            actual = por_articulo.get(art["id"])
            if actual is None:
                por_articulo[art["id"]] = {
                    "articulo_id": art["id"], "codigo": art["codigo"], "titulo": art["titulo"],
                    "categoria": art["categoria"], "icono": art["icono"], "resumen": art["resumen"],
                    "relevancia": puntaje, "fragmento": f["contenido"], "fragmentos": [f["contenido"]],
                }
            elif len(actual["fragmentos"]) < 3:
                actual["fragmentos"].append(f["contenido"])

        resultados = sorted(por_articulo.values(), key=lambda r: r["relevancia"], reverse=True)
        resultados = [r for r in resultados if r["relevancia"] >= minimo][:limite]
        for r in resultados:
            r["relevancia"] = round(min(r["relevancia"], 0.99), 4)
        return resultados

    @staticmethod
    def _visible(articulo: dict, contexto: Contexto) -> bool:
        if not contexto.es_admin_saas and articulo["organizacion_id"] not in (None, contexto.organizacion_id):
            return False
        return not (articulo["visibilidad"] == "interna" and contexto.rol == "SOLICITANTE")


rag = Rag()
