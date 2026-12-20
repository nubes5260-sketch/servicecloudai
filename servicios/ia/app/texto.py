"""Preprocesamiento de texto en español (NLP): normalización, stopwords y vectorizadores."""

import re
import unicodedata

from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.pipeline import FeatureUnion

STOPWORDS = sorted({
    "a", "al", "algo", "algun", "alguna", "algunas", "alguno", "algunos", "ante", "antes", "aqui", "asi", "aun",
    "bien", "cada", "como", "con", "contra", "cual", "cuando", "de", "del", "desde", "donde", "dos", "el", "ella",
    "ellas", "ellos", "en", "entre", "era", "es", "esa", "ese", "eso", "esta", "estaba", "estan", "estar", "este",
    "esto", "estos", "fue", "ha", "hace", "hacia", "han", "hasta", "hay", "la", "las", "le", "les", "lo", "los",
    "me", "mi", "mis", "mucho", "muy", "nos", "o", "otra", "otro", "para", "pero", "poco", "por", "porque", "que",
    "se", "sea", "segun", "ser", "si", "sin", "sobre", "son", "su", "sus", "tambien", "te", "tiene", "tienen",
    "todo", "tu", "un", "una", "uno", "unos", "unas", "y", "ya", "yo", "favor", "hola", "buenos", "buenas", "dias",
    "tardes", "gracias", "saludos", "estimados", "equipo", "necesito", "por favor",
})


def normalizar(texto: str) -> str:
    """Minúsculas, sin tildes y sin signos: 'Demoró MUCHO!' -> 'demoro mucho'."""
    texto = unicodedata.normalize("NFKD", texto or "").encode("ascii", "ignore").decode("ascii").lower()
    texto = re.sub(r"[^a-z0-9%./_\- ]+", " ", texto)
    return re.sub(r"\s+", " ", texto).strip()


def palabras(texto: str) -> list[str]:
    return [p for p in re.findall(r"[a-z0-9]+", normalizar(texto)) if p not in STOPWORDS and len(p) > 2]


def vectorizador_hibrido() -> FeatureUnion:
    """TF-IDF de palabras (1-2 gramas) + n-gramas de caracteres: tolera conjugaciones y errores
    de tipeo ("demora", "demorando", "demoro") con pocos datos de entrenamiento."""
    return FeatureUnion([
        ("palabras", TfidfVectorizer(preprocessor=normalizar, stop_words=STOPWORDS, ngram_range=(1, 2),
                                     sublinear_tf=True, min_df=1, token_pattern=r"(?u)\b[a-z0-9]{3,}\b")),
        ("caracteres", TfidfVectorizer(preprocessor=normalizar, analyzer="char_wb", ngram_range=(3, 5),
                                       sublinear_tf=True, min_df=1)),
    ])
