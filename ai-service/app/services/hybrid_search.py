"""Hybrid Search Service combining MySQL FULLTEXT candidates + Qdrant semantic search via RRF."""

from __future__ import annotations

import logging
from typing import Any, Optional, Protocol

from pydantic import BaseModel, Field

from app.core.config import Settings
from app.db.mysql_client import MySQLClient
from app.db.qdrant_client import VectorStoreClient
from app.ml.embedder import TextEmbedder
from app.ml.reranker import LightGBMReranker
from app.ml.thai_nlp import tokenize_searchable_text

logger = logging.getLogger(__name__)


class KeywordCandidate(BaseModel):
    """Keyword search candidate supplied by PHP MySQL FULLTEXT."""

    biblio_id: int = Field(..., ge=1)
    score: float = Field(default=0.0)
    rank: int = Field(default=1, ge=1)


class HybridSearchRequest(BaseModel):
    """Input payload for POST /internal/search/hybrid."""

    query: str = Field(default="")
    user_id: Optional[int] = Field(default=None, ge=1)
    keyword_candidates: list[KeywordCandidate] = Field(default_factory=list)
    filters: dict[str, Any] = Field(default_factory=dict)
    page: int = Field(default=1, ge=1)
    limit: int = Field(default=20, ge=1, le=100)


class HybridSearchItem(BaseModel):
    """Ranked bibliographic candidate returned by HybridSearchService."""

    biblio_id: int
    rrf_score: float
    semantic_score: float
    keyword_score: float
    final_score: float


class HybridSearchResponse(BaseModel):
    """Output payload for POST /internal/search/hybrid."""

    items: list[HybridSearchItem]
    total: int
    normalized_query: str
    search_mode: str = "hybrid"


class RerankerProtocol(Protocol):
    """Pluggable re-ranker interface (implemented by LightGBM in Phase 3)."""

    def rerank(
        self,
        *,
        query: str,
        user_id: Optional[int],
        candidates: list[dict[str, Any]],
    ) -> list[dict[str, Any]]: ...


class DefaultRrfReranker:
    """Phase 2 baseline re-ranker using RRF score + mild popularity/rating tie-breaker."""

    def rerank(
        self,
        *,
        query: str,
        user_id: Optional[int],
        candidates: list[dict[str, Any]],
    ) -> list[dict[str, Any]]:
        for item in candidates:
            rrf = float(item["rrf_score"])
            pop = float(item.get("popularity_score") or 0.0)
            avg_rating = float(item.get("avg_rating") or 0.0)
            # Small bounded tie-breaker so RRF ordering stays primary
            tie_break = min(pop, 100.0) * 1e-5 + (avg_rating / 5.0) * 1e-4
            item["final_score"] = round(rrf + tie_break, 8)
        candidates.sort(key=lambda x: (x["final_score"], x["semantic_score"], x["keyword_score"]), reverse=True)
        return candidates


def _matches_filters(meta: dict[str, Any], filters: dict[str, Any]) -> bool:
    """Apply faceted filters (year_from, year_to, lang, subject) against biblio metadata."""
    if not filters:
        return True

    year_from = filters.get("year_from")
    year_to = filters.get("year_to")
    pub_year = meta.get("pub_year")
    if year_from is not None and str(year_from).strip() != "":
        if pub_year is None or int(pub_year) < int(year_from):
            return False
    if year_to is not None and str(year_to).strip() != "":
        if pub_year is None or int(pub_year) > int(year_to):
            return False

    lang = filters.get("lang") or filters.get("language")
    if lang and str(lang).strip():
        rec_lang = str(meta.get("language") or "").strip().lower()
        if rec_lang != str(lang).strip().lower():
            return False

    subject = filters.get("subject")
    if subject and str(subject).strip():
        needle = str(subject).strip().lower()
        subjects = meta.get("subjects") or []
        if isinstance(subjects, str):
            subjects = [subjects]
        if not any(needle in str(s).lower() for s in subjects):
            return False

    return True


class HybridSearchService:
    """Combines keyword candidates and Qdrant semantic matches using Reciprocal Rank Fusion."""

    def __init__(
        self,
        settings: Settings,
        mysql_client: MySQLClient,
        vector_store: VectorStoreClient,
        embedder: TextEmbedder,
        reranker: Optional[RerankerProtocol] = None,
        rrf_k: int = 60,
    ) -> None:
        self._settings = settings
        self._mysql = mysql_client
        self._vectors = vector_store
        self._embedder = embedder
        self._reranker: RerankerProtocol = reranker or LightGBMReranker(settings, vector_store)
        self._rrf_k = max(1, int(rrf_k))

    def search(self, request: HybridSearchRequest) -> HybridSearchResponse:
        """Execute hybrid semantic + keyword RRF search with filtering and re-ranking."""
        normalized_query = tokenize_searchable_text(request.query, remove_stopwords=False)
        k = self._rrf_k

        # 1. Keyword candidates (from PHP or fallback query against MySQL if omitted)
        kw_rank_map: dict[int, tuple[int, float]] = {}
        if request.keyword_candidates:
            for idx, cand in enumerate(request.keyword_candidates, start=1):
                rank = cand.rank if cand.rank >= 1 else idx
                if cand.biblio_id not in kw_rank_map or rank < kw_rank_map[cand.biblio_id][0]:
                    kw_rank_map[cand.biblio_id] = (rank, float(cand.score))
        elif normalized_query:
            try:
                kw_rows = self._mysql.search_biblios_keyword(normalized_query, limit=max(request.limit * 3, 50))
                for idx, row in enumerate(kw_rows, start=1):
                    bid = int(row["id"])
                    kw_rank_map[bid] = (idx, float(row.get("keyword_score") or 0.0))
            except Exception as exc:
                logger.debug("Optional MySQL keyword lookup skipped in hybrid search: %s", exc)

        # 2. Semantic candidates from Qdrant / local vector store (with noise threshold)
        sem_rank_map: dict[int, tuple[int, float]] = {}
        payload_meta: dict[int, dict[str, Any]] = {}
        min_sem_score = 0.28 if kw_rank_map else 0.18
        if request.query.strip():
            query_vec = self._embedder.embed_query(request.query)
            sem_limit = max(request.limit * 5, 50)
            sem_hits = self._vectors.search_books(query_vec, limit=sem_limit)
            sem_rank = 0
            for hit in sem_hits:
                raw_bid = hit.payload.get("biblio_id")
                if raw_bid is None:
                    continue
                bid = int(raw_bid)
                score = float(hit.score)
                # Keep semantic hit if it meets similarity threshold OR corroborates a keyword hit
                if score < min_sem_score and bid not in kw_rank_map:
                    continue
                if bid not in sem_rank_map:
                    sem_rank += 1
                    sem_rank_map[bid] = (sem_rank, score)
                    payload_meta[bid] = dict(hit.payload)

        # 3. Reciprocal Rank Fusion (RRF) with precision lexical weighting
        all_ids = sorted(set(kw_rank_map.keys()) | set(sem_rank_map.keys()))
        if not all_ids:
            return HybridSearchResponse(
                items=[],
                total=0,
                normalized_query=normalized_query,
                search_mode="hybrid",
            )

        # 4. Hydrate metadata from MySQL biblios for authoritative filtering & precision boost
        db_meta: dict[int, dict[str, Any]] = {}
        try:
            db_meta = self._mysql.fetch_biblios_by_ids(all_ids)
        except Exception as exc:
            logger.debug("MySQL metadata hydration unavailable; using vector payload metadata: %s", exc)

        raw_q_lower = request.query.strip().lower()
        q_terms = [t for t in normalized_query.lower().split() if len(t) >= 2]
        if not q_terms and raw_q_lower:
            q_terms = [raw_q_lower]

        fused: list[dict[str, Any]] = []
        for bid in all_ids:
            meta = db_meta.get(bid) or payload_meta.get(bid) or {}
            # If MySQL returned results, drop inactive/deleted biblios not present in active DB set
            if db_meta and bid not in db_meta and bid not in kw_rank_map:
                continue
            if not _matches_filters(meta, request.filters):
                continue

            rrf_score = 0.0
            kw_score = 0.0
            sem_score = 0.0
            if bid in kw_rank_map:
                kw_rank, kw_score = kw_rank_map[bid]
                rrf_score += 1.0 / (k + kw_rank)
            if bid in sem_rank_map:
                sem_rank, sem_score = sem_rank_map[bid]
                rrf_score += 1.0 / (k + sem_rank)

            # Precision lexical boost applied to final_score so exact title/author/call_number/ISBN
            # matches rank #1 while keeping rrf_score mathematically pure (1/(k+rank)).
            lexical_boost = 0.0
            if raw_q_lower:
                title_l = str(meta.get("title") or "").lower()
                subtitle_l = str(meta.get("subtitle") or "").lower()
                author_l = str(meta.get("author") or "").lower()
                call_l = str(meta.get("call_number") or "").lower()
                isbn_l = str(meta.get("isbn") or "").lower()
                subj_raw = meta.get("subjects") or []
                subj_l = " ".join(str(s) for s in subj_raw).lower() if isinstance(subj_raw, list) else str(subj_raw).lower()

                if raw_q_lower == isbn_l or raw_q_lower == call_l or raw_q_lower == title_l:
                    lexical_boost += 0.040
                elif title_l.startswith(raw_q_lower):
                    lexical_boost += 0.028
                elif raw_q_lower in title_l:
                    lexical_boost += 0.020
                if raw_q_lower in author_l or raw_q_lower in call_l:
                    lexical_boost += 0.014
                if raw_q_lower in subtitle_l or raw_q_lower in subj_l:
                    lexical_boost += 0.010

                if len(q_terms) > 1:
                    combined = f"{title_l} {subtitle_l} {author_l} {subj_l}"
                    matched_terms = sum(1 for t in q_terms if t in combined)
                    if matched_terms == len(q_terms):
                        lexical_boost += 0.015
                    elif matched_terms > 0:
                        lexical_boost += 0.005 * (matched_terms / len(q_terms))

            if bid in kw_rank_map:
                lexical_boost += 0.008 / (1.0 + kw_rank_map[bid][0] * 0.1)

            fused.append(
                {
                    "biblio_id": bid,
                    "rrf_score": round(rrf_score, 8),
                    "semantic_score": round(sem_score, 6),
                    "keyword_score": round(kw_score, 6),
                    "lexical_boost": round(lexical_boost, 8),
                    "final_score": round(rrf_score + lexical_boost, 8),
                    "popularity_score": float(meta.get("popularity_score") or 0.0),
                    "avg_rating": float(meta.get("avg_rating") or 0.0),
                    "rating_count": int(meta.get("rating_count") or 0),
                    "pub_year": meta.get("pub_year"),
                }
            )

        # 5. Re-rank (default RRF + tie-breaker; Phase 3 LightGBM plugs in here)
        ranked = self._reranker.rerank(
            query=request.query,
            user_id=request.user_id,
            candidates=fused,
        )
        for item in ranked:
            boost = float(item.get("lexical_boost") or 0.0)
            if boost > 0.0:
                item["final_score"] = round(float(item["final_score"]) + boost, 8)
        ranked.sort(key=lambda x: (x["final_score"], x["rrf_score"], x["keyword_score"]), reverse=True)

        total = len(ranked)
        offset = (request.page - 1) * request.limit
        page_slice = ranked[offset : offset + request.limit]

        return HybridSearchResponse(
            items=[
                HybridSearchItem(
                    biblio_id=int(row["biblio_id"]),
                    rrf_score=float(row["rrf_score"]),
                    semantic_score=float(row["semantic_score"]),
                    keyword_score=float(row["keyword_score"]),
                    final_score=float(row["final_score"]),
                )
                for row in page_slice
            ],
            total=total,
            normalized_query=normalized_query,
            search_mode="hybrid",
        )
