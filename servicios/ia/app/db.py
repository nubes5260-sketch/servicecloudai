"""Acceso a PostgreSQL con un pool de conexiones (psycopg 3)."""

from contextlib import contextmanager
from typing import Any, Iterator

from psycopg.rows import dict_row
from psycopg.types.json import Jsonb
from psycopg_pool import ConnectionPool

from .config import config

_pool: ConnectionPool | None = None


def pool() -> ConnectionPool:
    global _pool
    if _pool is None:
        _pool = ConnectionPool(
            config.dsn,
            min_size=config.pool_min,
            max_size=config.pool_max,
            kwargs={"row_factory": dict_row, "options": f"-c timezone={config.zona_horaria}"},
            open=True,
            timeout=10,
        )
    return _pool


def cerrar() -> None:
    global _pool
    if _pool is not None:
        _pool.close()
        _pool = None


@contextmanager
def conexion() -> Iterator[Any]:
    with pool().connection() as con:
        yield con


def todos(sql: str, params: Any = None) -> list[dict]:
    with conexion() as con:
        return con.execute(sql, params).fetchall()


def uno(sql: str, params: Any = None) -> dict | None:
    with conexion() as con:
        return con.execute(sql, params).fetchone()


def json(valor: Any) -> Jsonb:
    return Jsonb(valor)
