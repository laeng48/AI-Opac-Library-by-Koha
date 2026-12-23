"""Online EMA User Personalization & Cold-Start Recommendation Service."""

from __future__ import annotations

import logging
import math
from typing import Any, Optional

from pydantic import BaseModel, Field

from app.core.config import Settings
from app.db.mysql_client import MySQLClient
from app.db.qdrant_client import (
    VectorPoint,
    VectorStoreClient,
    deterministic_book_point_id,
    deterministic_interest_point_id,
    deterministic_user_point_id,
)
from app.ml.embedder import TextEmbedder
from app.ml.reranker import LightGBMReranker

logger = logging.getLogger(__name__)

# Strict signal weight ordering per spec:
# rating_5 (1.0) > bookmark (0.85) > borrow_click (0.75) > dwell (0.55) > click (0.35) > search (0.20)
POSITIVE_SIGNAL_WEIGHTS: dict[str, float] = {
    "rating_5": 1.00,
    "rating_4": 0.80,
    "rating_3": 0.40,
    "bookmark": 0.85,
    "borrow_click": 0.75,
    "check_availability": 0.60,
    "dwell": 0.55,
    "rec_click": 0.45,
    "click": 0.35,
    "interest": 0.65,
    "search": 0.20,
}

NEGATIVE_SIGNAL_WEIGHTS: dict[str, float] = {
    "rating_1": -0.20,
    "rating_2": -0.10,
    "unbookmark": -0.12,
}

# EMA learning rate scaling factor so a single interaction smoothly updates user taste
EMA_BASE_ALPHA = 0.30


def _l2_normalize(vec: list[float]) -> list[float]:
    norm = math.sqrt(sum(v * v for v in vec))
    if norm <= 1e-12:
        return [0.0] * len(vec)
    return [v / norm for v in vec]


def resolve_signal_weight(event_type: str, rating: Optional[int] = None, dwell_seconds: int = 0) -> float:
    """Resolve signed EMA signal weight from event_type / explicit rating."""
    ev = (event_type or "").strip().lower()
    if rating is not None:
        r = max(1, min(5, int(rating)))
        key = f"rating_{r}"
        if key in POSITIVE_SIGNAL_WEIGHTS:
            return POSITIVE_SIGNAL_WEIGHTS[key]
        return NEGATIVE_SIGNAL_WEIGHTS[key]

    if ev in POSITIVE_SIGNAL_WEIGHTS:
        weight = POSITIVE_SIGNAL_WEIGHTS[ev]
        if ev == "dwell" and dwell_seconds >= 60:
            weight = min(0.70, weight + 0.10)
        return weight
    if ev in NEGATIVE_SIGNAL_WEIGHTS:
        return NEGATIVE_SIGNAL_WEIGHTS[ev]
    return POSITIVE_SIGNAL_WEIGHTS["click"]


class UserVectorUpdateRequest(BaseModel):
    """Payload for POST /internal/users/update-vector."""

    user_id: int = Field(..., ge=1)
    event_type: str = Field(default="click")
    biblio_id: Optional[int] = Field(default=None, ge=1)
    rating: Optional[int] = Field(default=None, ge=1, le=5)
    dwell_seconds: int = Field(default=0, ge=0)
    query_text: Optional[str] = Field(default=None, max_length=1000)
    interest_id: Optional[int] = Field(default=None, ge=1)
    interest_keyword: Optional[str] = Field(default=None, max_length=255)


class UserVectorUpdateResponse(BaseModel):
    """Response for POST /internal/users/update-vector."""

    user_id: int
    point_id: str
    signal_weight: float
    alpha: float
    updated: bool
    interest_point_id: Optional[str] = None


class RecommendationsRequest(BaseModel):
    """Payload for POST /internal/users/recommendations."""

    user_id: int = Field(..., ge=1)
    faculty: Optional[str] = Field(default=None, max_length=255)
    interests: list[str] = Field(default_factory=list)
    exclude_biblio_ids: list[int] = Field(default_factory=list)
    limit: int = Field(default=12, ge=1, le=50)


class RecommendationItem(BaseModel):
    """Single personalized book recommendation."""

    biblio_id: int
    score: float
    reason: str


class RecommendationsResponse(BaseModel):
    """Response for POST /internal/users/recommendations."""

    user_id: int
    strategy: str
    items: list[RecommendationItem]


class RecommenderService:
    """Manages online EMA user vectors, interest vectors, and personalized recommendations."""

    def __init__(
        self,
        settings: Settings,
        mysql_client: MySQLClient,
        vector_store: VectorStoreClient,
        embedder: TextEmbedder,
        reranker: LightGBMReranker,
    ) -> None:
        self._settings = settings
        self._mysql = mysql_client
        self._vectors = vector_store
        self._embedder = embedder
        self._reranker = reranker

    def sync_interest_vector(self, *, interest_id: int, user_id: int, keyword: str) -> str:
        """Embed a user interest keyword into interests_vectors and persist point ID in MySQL."""
        point_id = deterministic_interest_point_id(interest_id)
        vec = self._embedder.embed_query(keyword)
        self._vectors.upsert_point(
            self._vectors.interests_collection,
            VectorPoint(
                point_id=point_id,
                vector=vec,
                payload={
                    "interest_id": int(interest_id),
                    "user_id": int(user_id),
                    "keyword": keyword.strip(),
                },
            ),
        )
        try:
            self._mysql.update_interest_qdrant_point_id(interest_id, point_id)
        except Exception as exc:
            logger.debug("Skipping MySQL interest point_id update: %s", exc)
        return point_id

    def update_user_vector(self, request: UserVectorUpdateRequest) -> UserVectorUpdateResponse:
        """Apply online Exponential Moving Average (EMA) update to a user's vector."""
        point_id = deterministic_user_point_id(request.user_id)
        interest_point_id: Optional[str] = None

        if request.interest_id is not None and request.interest_keyword:
            interest_point_id = self.sync_interest_vector(
                interest_id=request.interest_id,
                user_id=request.user_id,
                keyword=request.interest_keyword,
            )

        # Resolve target embedding vector
        target_vec: Optional[list[float]] = None
        if request.biblio_id is not None:
            book_pid = deterministic_book_point_id(request.biblio_id)
            target_vec = self._vectors.get_vector(self._vectors.books_collection, book_pid)
            if target_vec is None:
                try:
                    rows = self._mysql.fetch_biblios_by_ids([request.biblio_id])
                    row = rows.get(request.biblio_id)
                    if row:
                        doc = f"{row.get('title') or ''} {row.get('subtitle') or ''} {' '.join(row.get('subjects') or [])}"
                        target_vec = self._embedder.embed_query(doc)
                except Exception as exc:
                    logger.debug("Fallback biblio lookup for EMA skipped: %s", exc)
        elif request.interest_keyword:
            target_vec = self._embedder.embed_query(request.interest_keyword)
        elif request.query_text:
            target_vec = self._embedder.embed_query(request.query_text)

        weight = resolve_signal_weight(
            request.event_type,
            rating=request.rating,
            dwell_seconds=request.dwell_seconds,
        )
        alpha = round(EMA_BASE_ALPHA * weight, 6)

        if target_vec is None:
            return UserVectorUpdateResponse(
                user_id=request.user_id,
                point_id=point_id,
                signal_weight=weight,
                alpha=alpha,
                updated=False,
                interest_point_id=interest_point_id,
            )

        target_norm = _l2_normalize(target_vec)
        existing = self._vectors.get_vector(self._vectors.users_collection, point_id)

        if existing is None:
            if weight < 0:
                # Never initialize a brand-new user profile with an inverted negative vector
                return UserVectorUpdateResponse(
                    user_id=request.user_id,
                    point_id=point_id,
                    signal_weight=weight,
                    alpha=alpha,
                    updated=False,
                    interest_point_id=interest_point_id,
                )
            new_vec = target_norm
        else:
            if weight >= 0:
                eff_alpha = min(0.85, max(0.05, alpha))
                new_vec = _l2_normalize(
                    [(1.0 - eff_alpha) * old + eff_alpha * tgt for old, tgt in zip(existing, target_norm)]
                )
            else:
                # Negative signal gently moves user vector away from disliked book
                repel = min(0.25, abs(alpha))
                new_vec = _l2_normalize(
                    [old - repel * tgt for old, tgt in zip(existing, target_norm)]
                )

        self._vectors.upsert_point(
            self._vectors.users_collection,
            VectorPoint(
                point_id=point_id,
                vector=new_vec,
                payload={"user_id": int(request.user_id)},
            ),
        )
        try:
            self._mysql.update_user_qdrant_point_id(request.user_id, point_id)
        except Exception as exc:
            logger.debug("Skipping MySQL user point_id update: %s", exc)

        return UserVectorUpdateResponse(
            user_id=request.user_id,
            point_id=point_id,
            signal_weight=weight,
            alpha=alpha,
            updated=True,
            interest_point_id=interest_point_id,
        )

    def get_recommendations(self, request: RecommendationsRequest) -> RecommendationsResponse:
        """Retrieve personalized book recommendations with Cold-Start & LightGBM re-ranking."""
        exclude_set: set[int] = {int(x) for x in request.exclude_biblio_ids}
        try:
            exclude_set.update(self._mysql.fetch_user_bookmarked_ids(request.user_id))
        except Exception as exc:
            logger.debug("Optional bookmarked ID lookup skipped: %s", exc)

        user_pid = deterministic_user_point_id(request.user_id)
        user_vec = self._vectors.get_vector(self._vectors.users_collection, user_pid)

        strategy = "personalized_ema"
        reason = "ตรงกับความสนใจและประวัติการอ่านของคุณ"
        query_vec = user_vec

        if query_vec is None:
            cold_parts: list[str] = [kw.strip() for kw in request.interests if kw and kw.strip()]
            if request.faculty and request.faculty.strip():
                cold_parts.append(request.faculty.strip())
            if cold_parts:
                strategy = "cold_start_profile"
                reason = "แนะนำตามหัวข้อที่สนใจและสาขา/คณะของคุณ"
                query_vec = self._embedder.embed_query(" ".join(cold_parts))
            else:
                strategy = "cold_start_popular"
                reason = "หนังสือยอดนิยมและเข้าใหม่ในห้องสมุด"

        candidates: list[dict[str, Any]] = []
        if query_vec is not None:
            hits = self._vectors.search_books(query_vec, limit=max(request.limit * 4, 40))
            hit_ids = [
                int(h.payload["biblio_id"])
                for h in hits
                if h.payload.get("biblio_id") is not None and int(h.payload["biblio_id"]) not in exclude_set
            ]
            db_meta: dict[int, dict[str, Any]] = {}
            try:
                db_meta = self._mysql.fetch_biblios_by_ids(hit_ids)
            except Exception as exc:
                logger.debug("MySQL metadata hydration skipped in recommendations: %s", exc)

            for rank, hit in enumerate(hits, start=1):
                raw_bid = hit.payload.get("biblio_id")
                if raw_bid is None:
                    continue
                bid = int(raw_bid)
                if bid in exclude_set:
                    continue
                if db_meta and bid not in db_meta:
                    continue
                meta = db_meta.get(bid) or hit.payload
                candidates.append(
                    {
                        "biblio_id": bid,
                        "rrf_score": round(1.0 / (60 + rank), 8),
                        "semantic_score": round(float(hit.score), 6),
                        "keyword_score": 0.0,
                        "user_book_cosine": round(float(hit.score), 6),
                        "popularity_score": float(meta.get("popularity_score") or 0.0),
                        "avg_rating": float(meta.get("avg_rating") or 0.0),
                        "rating_count": int(meta.get("rating_count") or 0),
                        "pub_year": meta.get("pub_year"),
                    }
                )

        # Fallback to popular/recent MySQL biblios if vector store had insufficient results
        if len(candidates) < request.limit:
            existing_ids = exclude_set | {int(c["biblio_id"]) for c in candidates}
            try:
                pop_rows = self._mysql.fetch_popular_recent_biblios(
                    limit=request.limit - len(candidates),
                    exclude_ids=list(existing_ids),
                )
                for rank, row in enumerate(pop_rows, start=len(candidates) + 1):
                    candidates.append(
                        {
                            "biblio_id": int(row["id"]),
                            "rrf_score": round(1.0 / (60 + rank), 8),
                            "semantic_score": 0.0,
                            "keyword_score": 0.0,
                            "user_book_cosine": 0.0,
                            "popularity_score": float(row.get("popularity_score") or 0.0),
                            "avg_rating": float(row.get("avg_rating") or 0.0),
                            "rating_count": int(row.get("rating_count") or 0),
                            "pub_year": row.get("pub_year"),
                        }
                    )
            except Exception as exc:
                logger.debug("Popular fallback query skipped: %s", exc)

        ranked = self._reranker.rerank(
            query=" ".join(request.interests),
            user_id=request.user_id,
            candidates=candidates,
        )

        return RecommendationsResponse(
            user_id=request.user_id,
            strategy=strategy,
            items=[
                RecommendationItem(
                    biblio_id=int(row["biblio_id"]),
                    score=float(row["final_score"]),
                    reason=reason,
                )
                for row in ranked[: request.limit]
            ],
        )
