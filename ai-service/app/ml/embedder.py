"""Multilingual 1024-dim text embedder (BAAI/bge-m3 via sentence-transformers or OpenAI-compatible API)."""

from __future__ import annotations

import hashlib
import logging
import math
from typing import Any, Optional

import httpx

from app.core.config import Settings
from app.ml.thai_nlp import tokenize_terms

try:
    from sentence_transformers import SentenceTransformer
except ImportError:  # pragma: no cover
    SentenceTransformer = None  # type: ignore[assignment]

try:
    import torch
except ImportError:  # pragma: no cover
    torch = None  # type: ignore[assignment]

logger = logging.getLogger(__name__)


def _l2_normalize(vec: list[float]) -> list[float]:
    norm = math.sqrt(sum(v * v for v in vec))
    if norm <= 1e-12:
        return [0.0] * len(vec)
    return [v / norm for v in vec]


def _resolve_device(configured: str) -> str:
    pref = (configured or "auto").strip().lower()
    if pref in {"cuda", "cpu", "mps"}:
        return pref
    if torch is not None and torch.cuda.is_available():
        return "cuda"
    return "cpu"


class TextEmbedder:
    """Produces 1024-dim L2-normalized multilingual embeddings for Thai & English biblios.

    Backends in priority order:
    1. OpenAI-compatible embeddings endpoint if `EMBEDDING_API_BASE_URL` is configured.
    2. Local `sentence-transformers` model (`BAAI/bge-m3`, 1024-dim) on CUDA or CPU.
    3. Deterministic multi-scale Thai/English feature-hashing projection (Weinberger hashing trick)
       when `sentence-transformers` is not installed in the runtime environment.
    """

    def __init__(self, settings: Settings) -> None:
        self._settings = settings
        self._dim = settings.embedding_dim
        self._batch_size = max(1, settings.embedding_batch_size)
        self._model: Any = None
        self._backend: str = "uninitialized"
        self._init_backend()

    def _init_backend(self) -> None:
        if self._settings.embedding_api_base_url:
            self._backend = "openai-compatible-api"
            logger.info(
                "Embedder configured for OpenAI-compatible API: %s (model=%s, dim=%d)",
                self._settings.embedding_api_base_url,
                self._settings.embedding_model,
                self._dim,
            )
            return

        if SentenceTransformer is not None:
            self._backend = "sentence-transformers"
            logger.info(
                "Embedder configured for SentenceTransformer: %s (device=%s, dim=%d)",
                self._settings.embedding_model,
                _resolve_device(self._settings.embedding_device),
                self._dim,
            )
            return

        self._backend = "ngram-feature-hash"
        logger.warning(
            "sentence-transformers is not installed; using deterministic %d-dim "
            "Thai/English word+char n-gram feature hashing fallback.",
            self._dim,
        )

    @property
    def backend(self) -> str:
        return self._backend

    @property
    def dimension(self) -> int:
        return self._dim

    def _get_st_model(self) -> Any:
        if self._model is None:
            assert SentenceTransformer is not None
            device = _resolve_device(self._settings.embedding_device)
            self._model = SentenceTransformer(self._settings.embedding_model, device=device)
        return self._model

    def _embed_via_api(self, texts: list[str]) -> list[list[float]]:
        base = self._settings.embedding_api_base_url.rstrip("/")
        url = f"{base}/embeddings"
        headers: dict[str, str] = {"Content-Type": "application/json"}
        if self._settings.embedding_api_key:
            headers["Authorization"] = f"Bearer {self._settings.embedding_api_key}"

        vectors: list[list[float]] = []
        with httpx.Client(timeout=60.0) as client:
            for start in range(0, len(texts), self._batch_size):
                batch = texts[start : start + self._batch_size]
                resp = client.post(
                    url,
                    headers=headers,
                    json={"model": self._settings.embedding_model, "input": batch},
                )
                resp.raise_for_status()
                payload = resp.json()
                data = sorted(payload["data"], key=lambda item: item["index"])
                for item in data:
                    vec = [float(x) for x in item["embedding"]]
                    vectors.append(_l2_normalize(self._fit_dim(vec)))
        return vectors

    def _embed_via_sentence_transformers(self, texts: list[str]) -> list[list[float]]:
        model = self._get_st_model()
        raw_vecs = model.encode(
            texts,
            batch_size=self._batch_size,
            normalize_embeddings=True,
            show_progress_bar=False,
        )
        return [_l2_normalize(self._fit_dim([float(x) for x in row])) for row in raw_vecs]

    def _embed_via_ngram_hash(self, texts: list[str]) -> list[list[float]]:
        """Deterministic L2-normalized word + character n-gram feature hashing."""
        results: list[list[float]] = []
        for text in texts:
            vec = [0.0] * self._dim
            tokens = [t.lower() for t in tokenize_terms(text, remove_stopwords=False)]
            features: list[tuple[str, float]] = []
            for tok in tokens:
                features.append((f"w:{tok}", 2.0))
                if len(tok) >= 3:
                    for i in range(len(tok) - 2):
                        features.append((f"c3:{tok[i:i+3]}", 1.0))
            for i in range(len(tokens) - 1):
                features.append((f"bi:{tokens[i]}_{tokens[i+1]}", 1.5))

            for feat, weight in features:
                digest = hashlib.blake2b(feat.encode("utf-8"), digest_size=8).digest()
                h = int.from_bytes(digest, "little")
                bucket = h % self._dim
                sign = 1.0 if ((h >> 63) & 1) == 0 else -1.0
                vec[bucket] += sign * weight
            results.append(_l2_normalize(vec))
        return results

    def _fit_dim(self, vec: list[float]) -> list[float]:
        if len(vec) == self._dim:
            return vec
        if len(vec) > self._dim:
            return vec[: self._dim]
        return vec + [0.0] * (self._dim - len(vec))

    def embed_texts(self, texts: list[str]) -> list[list[float]]:
        """Encode a batch of texts into 1024-dim L2-normalized vectors."""
        if not texts:
            return []
        if self._backend == "openai-compatible-api":
            return self._embed_via_api(texts)
        if self._backend == "sentence-transformers":
            return self._embed_via_sentence_transformers(texts)
        return self._embed_via_ngram_hash(texts)

    def embed_query(self, text: str) -> list[float]:
        """Encode a single query or interest keyword."""
        vectors = self.embed_texts([text])
        return vectors[0] if vectors else [0.0] * self._dim

    def health(self) -> dict[str, Any]:
        return {
            "backend": self._backend,
            "model": self._settings.embedding_model,
            "dimension": self._dim,
        }
