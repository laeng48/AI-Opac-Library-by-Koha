"""LightGBM Personalized Re-ranker with hot-swap artifact loading and deterministic fallback."""

from __future__ import annotations

import json
import logging
import math
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Optional

from app.core.config import Settings
from app.db.qdrant_client import (
    VectorStoreClient,
    deterministic_book_point_id,
    deterministic_user_point_id,
)

try:
    import lightgbm as lgb  # type: ignore[import-not-found]
except ImportError:  # pragma: no cover
    lgb = None  # type: ignore[assignment]

logger = logging.getLogger(__name__)

FEATURE_NAMES: tuple[str, ...] = (
    "rrf_score",
    "semantic_score",
    "keyword_score",
    "user_book_cosine",
    "popularity_score",
    "avg_rating",
    "rating_count",
    "recency_score",
)

DEFAULT_LINEAR_WEIGHTS: dict[str, float] = {
    "rrf_score": 4.0,
    "semantic_score": 1.2,
    "keyword_score": 0.4,
    "user_book_cosine": 1.5,
    "popularity_score": 0.15,
    "avg_rating": 0.25,
    "rating_count": 0.10,
    "recency_score": 0.20,
}


def compute_recency_score(pub_year: Optional[int], current_year: Optional[int] = None) -> float:
    """Normalize publication year (CE or Buddhist Era B.E.) into [0.0, 1.0]."""
    if pub_year is None or pub_year <= 0:
        return 0.0
    ce_year = pub_year - 543 if pub_year >= 2400 else pub_year
    now_year = current_year or datetime.now(timezone.utc).year
    age = max(0, now_year - ce_year)
    return round(math.exp(-age / 15.0), 6)


def _cosine(a: list[float], b: list[float]) -> float:
    dot = sum(x * y for x, y in zip(a, b))
    na = math.sqrt(sum(x * x for x in a))
    nb = math.sqrt(sum(y * y for y in b))
    if na <= 1e-12 or nb <= 1e-12:
        return 0.0
    return max(-1.0, min(1.0, dot / (na * nb)))


def extract_candidate_features(
    candidate: dict[str, Any],
    *,
    user_book_cosine: float = 0.0,
    current_year: Optional[int] = None,
) -> list[float]:
    """Extract the 8-element feature vector in canonical FEATURE_NAMES order."""
    rrf_score = float(candidate.get("rrf_score") or 0.0)
    semantic_score = float(candidate.get("semantic_score") or 0.0)
    keyword_score = math.log1p(max(0.0, float(candidate.get("keyword_score") or 0.0)))
    popularity = math.log1p(max(0.0, float(candidate.get("popularity_score") or 0.0)))
    avg_rating = float(candidate.get("avg_rating") or 0.0) / 5.0
    rating_count = math.log1p(max(0.0, float(candidate.get("rating_count") or 0.0)))
    pub_year = candidate.get("pub_year")
    recency = compute_recency_score(int(pub_year) if pub_year is not None else None, current_year=current_year)
    return [
        rrf_score,
        semantic_score,
        keyword_score,
        float(user_book_cosine),
        popularity,
        avg_rating,
        rating_count,
        recency,
    ]


class LightGBMReranker:
    """Personalized Learning-to-Rank re-ranker supporting LightGBM Booster and linear JSON artifacts."""

    def __init__(
        self,
        settings: Settings,
        vector_store: Optional[VectorStoreClient] = None,
    ) -> None:
        self._settings = settings
        self._vectors = vector_store
        self._model_dir = Path(settings.reranker_model_dir)
        self._model_dir.mkdir(parents=True, exist_ok=True)
        self._booster: Any = None
        self._weights: list[float] = [DEFAULT_LINEAR_WEIGHTS[f] for f in FEATURE_NAMES]
        self._bias: float = 0.0
        self._active_version: str = "baseline-linear-v1"
        self._active_artifact: Optional[str] = None
        self._load_active_artifact()

    @property
    def active_version(self) -> str:
        return self._active_version

    @property
    def active_artifact(self) -> Optional[str]:
        return self._active_artifact

    @property
    def engine_name(self) -> str:
        if self._booster is not None:
            return "lightgbm"
        if self._active_artifact is not None:
            return "trained-linear"
        return "baseline-linear"

    def _load_active_artifact(self) -> None:
        pointer = self._model_dir / "active_model.json"
        if pointer.is_file():
            try:
                meta = json.loads(pointer.read_text(encoding="utf-8"))
                artifact = meta.get("artifact_path")
                if artifact and Path(artifact).is_file():
                    self.reload(str(artifact), version=meta.get("model_version"))
            except Exception as exc:
                logger.warning("Failed to load active_model.json pointer: %s", exc)

    def reload(self, artifact_path: str, version: Optional[str] = None) -> bool:
        """Hot-swap the active re-ranker model from a saved .txt (LightGBM) or .json artifact."""
        path = Path(artifact_path)
        if not path.is_file():
            raise FileNotFoundError(f"Re-ranker artifact not found: {artifact_path}")

        if path.suffix.lower() == ".txt" and lgb is not None:
            self._booster = lgb.Booster(model_file=str(path))
            self._active_artifact = str(path)
            self._active_version = version or path.stem
            logger.info("Hot-swapped LightGBM Booster re-ranker: %s", self._active_version)
            return True

        if path.suffix.lower() == ".json":
            payload = json.loads(path.read_text(encoding="utf-8"))
            weights_map = payload.get("weights") or {}
            self._weights = [float(weights_map.get(f, DEFAULT_LINEAR_WEIGHTS[f])) for f in FEATURE_NAMES]
            self._bias = float(payload.get("bias", 0.0))
            self._booster = None
            self._active_artifact = str(path)
            self._active_version = version or str(payload.get("model_version") or path.stem)
            logger.info("Hot-swapped trained linear re-ranker: %s", self._active_version)
            return True

        logger.warning("Unsupported artifact format or LightGBM unavailable for %s", artifact_path)
        return False

    def score_feature_matrix(self, matrix: list[list[float]]) -> list[float]:
        """Predict ranking scores for a batch of 8-dim feature vectors."""
        if not matrix:
            return []
        if self._booster is not None:
            preds = self._booster.predict(matrix)
            return [float(x) for x in preds]
        return [
            self._bias + sum(w * x for w, x in zip(self._weights, row))
            for row in matrix
        ]

    def rerank(
        self,
        *,
        query: str,
        user_id: Optional[int],
        candidates: list[dict[str, Any]],
    ) -> list[dict[str, Any]]:
        """Score and sort candidates using 8 ranking features + user interest similarity."""
        if not candidates:
            return []

        user_vec: Optional[list[float]] = None
        if user_id is not None and self._vectors is not None:
            try:
                user_vec = self._vectors.get_vector(
                    self._vectors.users_collection,
                    deterministic_user_point_id(int(user_id)),
                )
            except Exception as exc:
                logger.debug("User vector lookup skipped for user_id=%s: %s", user_id, exc)

        feature_matrix: list[list[float]] = []
        for cand in candidates:
            user_cos = float(cand.get("user_book_cosine") or 0.0)
            if user_vec is not None and user_cos == 0.0 and self._vectors is not None:
                bid = int(cand["biblio_id"])
                book_vec = self._vectors.get_vector(
                    self._vectors.books_collection,
                    deterministic_book_point_id(bid),
                )
                if book_vec is not None:
                    user_cos = _cosine(user_vec, book_vec)
            cand["user_book_cosine"] = round(user_cos, 6)
            feature_matrix.append(extract_candidate_features(cand, user_book_cosine=user_cos))

        scores = self.score_feature_matrix(feature_matrix)
        for cand, score in zip(candidates, scores):
            cand["final_score"] = round(float(score), 8)

        candidates.sort(
            key=lambda x: (x["final_score"], x.get("rrf_score", 0.0), x.get("semantic_score", 0.0)),
            reverse=True,
        )
        return candidates

    def health(self) -> dict[str, Any]:
        return {
            "engine": self.engine_name,
            "model_version": self._active_version,
            "artifact_path": self._active_artifact,
        }
