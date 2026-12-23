"""Application configuration loaded from environment variables and .env files."""

from __future__ import annotations

import os
from functools import lru_cache
from pathlib import Path
from typing import Literal

from dotenv import load_dotenv
from pydantic import BaseModel, Field

# Load project root .env first, then ai-service/.env if present (never override explicit OS env)
_AI_SERVICE_ROOT = Path(__file__).resolve().parents[2]
_PROJECT_ROOT = _AI_SERVICE_ROOT.parent
for _env_path in (_PROJECT_ROOT / ".env", _AI_SERVICE_ROOT / ".env"):
    if _env_path.is_file():
        load_dotenv(_env_path, override=False)


def _env_bool(key: str, default: bool = False) -> bool:
    raw = os.getenv(key)
    if raw is None:
        return default
    return raw.strip().lower() in {"1", "true", "yes", "on"}


def _env_int(key: str, default: int) -> int:
    raw = os.getenv(key)
    if raw is None or not raw.strip():
        return default
    return int(raw.strip())


def _env_float(key: str, default: float) -> float:
    raw = os.getenv(key)
    if raw is None or not raw.strip():
        return default
    return float(raw.strip())


class Settings(BaseModel):
    """Typed runtime settings aligned with the project's .env.example."""

    app_env: str = Field(default_factory=lambda: os.getenv("APP_ENV", "production"))
    app_timezone: str = Field(default_factory=lambda: os.getenv("APP_TIMEZONE", "Asia/Bangkok"))
    app_debug: bool = Field(default_factory=lambda: _env_bool("APP_DEBUG", False))

    # MySQL 8.0
    db_host: str = Field(default_factory=lambda: os.getenv("DB_HOST", "127.0.0.1"))
    db_port: int = Field(default_factory=lambda: _env_int("DB_PORT", 3306))
    db_name: str = Field(default_factory=lambda: os.getenv("DB_NAME", "opac_ai"))
    db_user: str = Field(default_factory=lambda: os.getenv("DB_USER", "opac_user"))
    db_pass: str = Field(default_factory=lambda: os.getenv("DB_PASS", ""))
    db_charset: str = Field(default_factory=lambda: os.getenv("DB_CHARSET", "utf8mb4"))

    # Internal API security
    internal_api_key: str = Field(default_factory=lambda: os.getenv("INTERNAL_API_KEY", ""))

    # Vector Database (Qdrant primary, FAISS local fallback)
    vector_backend: Literal["qdrant", "faiss"] = Field(
        default_factory=lambda: (
            "faiss" if os.getenv("VECTOR_BACKEND", "qdrant").strip().lower() == "faiss" else "qdrant"
        )
    )
    qdrant_url: str = Field(default_factory=lambda: os.getenv("QDRANT_URL", "http://127.0.0.1:6333"))
    qdrant_api_key: str = Field(default_factory=lambda: os.getenv("QDRANT_API_KEY", ""))
    qdrant_books_collection: str = Field(
        default_factory=lambda: os.getenv("QDRANT_BOOKS_COLLECTION", "books_vectors")
    )
    qdrant_users_collection: str = Field(
        default_factory=lambda: os.getenv("QDRANT_USERS_COLLECTION", "users_vectors")
    )
    qdrant_interests_collection: str = Field(
        default_factory=lambda: os.getenv("QDRANT_INTERESTS_COLLECTION", "interests_vectors")
    )
    faiss_index_dir: str = Field(
        default_factory=lambda: os.getenv("FAISS_INDEX_DIR", str(_AI_SERVICE_ROOT / "data" / "faiss"))
    )
    reranker_model_dir: str = Field(
        default_factory=lambda: os.getenv("RERANKER_MODEL_DIR", str(_AI_SERVICE_ROOT / "data" / "models"))
    )
    retrain_cron_enabled: bool = Field(
        default_factory=lambda: _env_bool("RETRAIN_CRON_ENABLED", False)
    )
    retrain_cron_hour: int = Field(
        default_factory=lambda: _env_int("RETRAIN_CRON_HOUR", 3)
    )

    # Embedding Model (BAAI/bge-m3 1024-dim or OpenAI-compatible API)
    embedding_model: str = Field(default_factory=lambda: os.getenv("EMBEDDING_MODEL", "BAAI/bge-m3"))
    embedding_dim: int = Field(default_factory=lambda: _env_int("EMBEDDING_DIM", 1024))
    embedding_device: str = Field(default_factory=lambda: os.getenv("EMBEDDING_DEVICE", "auto"))
    embedding_batch_size: int = Field(default_factory=lambda: _env_int("EMBEDDING_BATCH_SIZE", 32))
    embedding_api_base_url: str = Field(
        default_factory=lambda: os.getenv("EMBEDDING_API_BASE_URL", "").strip()
    )
    embedding_api_key: str = Field(
        default_factory=lambda: os.getenv("EMBEDDING_API_KEY", os.getenv("LLM_API_KEY", "")).strip()
    )

    # LLM / RAG settings (used by Phase 2)
    llm_base_url: str = Field(default_factory=lambda: os.getenv("LLM_BASE_URL", "http://127.0.0.1:11434/v1"))
    llm_api_key: str = Field(default_factory=lambda: os.getenv("LLM_API_KEY", "ollama"))
    llm_model: str = Field(default_factory=lambda: os.getenv("LLM_MODEL", "qwen2.5:14b-instruct"))
    llm_max_tokens: int = Field(default_factory=lambda: max(64, _env_int("LLM_MAX_TOKENS", 280)))
    rag_max_context_books: int = Field(default_factory=lambda: _env_int("RAG_MAX_CONTEXT_BOOKS", 5))
    rag_max_history_turns: int = Field(default_factory=lambda: max(0, _env_int("RAG_MAX_HISTORY_TURNS", 4)))

    # MARC ETL & New Arrival matching
    marc_upload_dir: str = Field(
        default_factory=lambda: os.getenv("MARC_UPLOAD_DIR", str(_PROJECT_ROOT / "web" / "storage" / "uploads" / "marc"))
    )
    marc_max_upload_mb: int = Field(default_factory=lambda: _env_int("MARC_MAX_UPLOAD_MB", 100))
    new_arrival_similarity_threshold: float = Field(
        default_factory=lambda: _env_float("NEW_ARRIVAL_SIMILARITY_THRESHOLD", 0.65)
    )


@lru_cache(maxsize=1)
def get_settings() -> Settings:
    """Return cached Settings instance."""
    return Settings()
