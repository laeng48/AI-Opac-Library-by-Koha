"""Qdrant multi-collection vector store client with automatic FAISS / local cosine fallback."""

from __future__ import annotations

import json
import logging
import math
import uuid
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Optional

from app.core.config import Settings

try:
    from qdrant_client import QdrantClient
    from qdrant_client.http import models as qdrant_models
except ImportError:  # pragma: no cover
    QdrantClient = None  # type: ignore[assignment]
    qdrant_models = None  # type: ignore[assignment]

try:
    import numpy as np
except ImportError:  # pragma: no cover
    np = None  # type: ignore[assignment]

try:
    import faiss  # type: ignore[import-not-found]
except ImportError:  # pragma: no cover
    faiss = None  # type: ignore[assignment]

logger = logging.getLogger(__name__)


def deterministic_book_point_id(biblio_id: int) -> str:
    """Return a stable UUIDv5 string for a biblio_id so re-imports are idempotent."""
    return str(uuid.uuid5(uuid.NAMESPACE_URL, f"opac:biblio:{biblio_id}"))


def deterministic_user_point_id(user_id: int) -> str:
    """Return a stable UUIDv5 string for a user_id in users_vectors."""
    return str(uuid.uuid5(uuid.NAMESPACE_URL, f"opac:user:{user_id}"))


def deterministic_interest_point_id(interest_id: int) -> str:
    """Return a stable UUIDv5 string for a user_interests row in interests_vectors."""
    return str(uuid.uuid5(uuid.NAMESPACE_URL, f"opac:interest:{interest_id}"))


def _l2_normalize(vector: list[float]) -> list[float]:
    norm = math.sqrt(sum(v * v for v in vector))
    if norm <= 1e-12:
        return [0.0] * len(vector)
    return [v / norm for v in vector]


@dataclass(slots=True)
class VectorPoint:
    """Single embedding point to upsert into a vector collection."""

    point_id: str
    vector: list[float]
    payload: dict[str, Any] = field(default_factory=dict)


@dataclass(slots=True)
class VectorMatch:
    """Similarity search hit returned by vector store."""

    point_id: str
    score: float
    payload: dict[str, Any] = field(default_factory=dict)


class LocalVectorStore:
    """Disk-persisted local cosine vector store (FAISS IndexFlatIP when available, else numpy/math)."""

    def __init__(self, index_dir: str, collection_name: str, dim: int) -> None:
        self._dir = Path(index_dir)
        self._dir.mkdir(parents=True, exist_ok=True)
        self._collection = collection_name
        self._dim = dim
        self._meta_path = self._dir / f"{collection_name}_meta.json"
        self._faiss_path = self._dir / f"{collection_name}.faiss"
        self._vectors: dict[str, list[float]] = {}
        self._payloads: dict[str, dict[str, Any]] = {}
        self._load()

    @property
    def engine_name(self) -> str:
        if faiss is not None and np is not None:
            return "faiss"
        if np is not None:
            return "numpy-cosine"
        return "local-cosine"

    def _load(self) -> None:
        if not self._meta_path.is_file():
            return
        try:
            raw = json.loads(self._meta_path.read_text(encoding="utf-8"))
            self._payloads = raw.get("payloads", {})
            self._vectors = raw.get("vectors", {})
        except Exception as exc:
            logger.warning("Failed to load local vector store metadata %s: %s", self._meta_path, exc)
            self._payloads = {}
            self._vectors = {}

    def _persist(self) -> None:
        data = {
            "collection": self._collection,
            "dim": self._dim,
            "payloads": self._payloads,
            "vectors": self._vectors,
        }
        tmp_path = self._meta_path.with_suffix(".json.tmp")
        tmp_path.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
        tmp_path.replace(self._meta_path)

        if faiss is not None and np is not None and self._vectors:
            ids = list(self._vectors.keys())
            matrix = np.array([self._vectors[pid] for pid in ids], dtype="float32")
            index = faiss.IndexFlatIP(self._dim)
            index.add(matrix)
            faiss.write_index(index, str(self._faiss_path))

    def upsert(self, points: list[VectorPoint]) -> int:
        for point in points:
            if len(point.vector) != self._dim:
                raise ValueError(
                    f"Vector dimension mismatch: expected {self._dim}, got {len(point.vector)}"
                )
            self._vectors[point.point_id] = _l2_normalize(point.vector)
            self._payloads[point.point_id] = dict(point.payload)
        self._persist()
        return len(points)

    def get_vector(self, point_id: str) -> Optional[list[float]]:
        vec = self._vectors.get(point_id)
        return list(vec) if vec is not None else None

    def search(
        self,
        query_vector: list[float],
        limit: int = 10,
        score_threshold: Optional[float] = None,
    ) -> list[VectorMatch]:
        if not self._vectors:
            return []
        q_norm = _l2_normalize(query_vector)
        ids = list(self._vectors.keys())

        if faiss is not None and np is not None:
            matrix = np.array([self._vectors[pid] for pid in ids], dtype="float32")
            index = faiss.IndexFlatIP(self._dim)
            index.add(matrix)
            q_arr = np.array([q_norm], dtype="float32")
            k = min(limit, len(ids))
            scores, indices = index.search(q_arr, k)
            matches: list[VectorMatch] = []
            for score, idx in zip(scores[0], indices[0]):
                if idx < 0:
                    continue
                score_f = float(score)
                if score_threshold is not None and score_f < score_threshold:
                    continue
                pid = ids[int(idx)]
                matches.append(
                    VectorMatch(point_id=pid, score=score_f, payload=self._payloads.get(pid, {}))
                )
            return matches

        if np is not None:
            matrix = np.array([self._vectors[pid] for pid in ids], dtype="float32")
            q_arr = np.array(q_norm, dtype="float32")
            scores = matrix @ q_arr
            order = np.argsort(-scores)[:limit]
            matches = []
            for idx in order:
                score_f = float(scores[int(idx)])
                if score_threshold is not None and score_f < score_threshold:
                    continue
                pid = ids[int(idx)]
                matches.append(
                    VectorMatch(point_id=pid, score=score_f, payload=self._payloads.get(pid, {}))
                )
            return matches

        scored: list[tuple[float, str]] = []
        for pid, vec in self._vectors.items():
            dot = sum(a * b for a, b in zip(q_norm, vec))
            if score_threshold is None or dot >= score_threshold:
                scored.append((dot, pid))
        scored.sort(key=lambda item: item[0], reverse=True)
        return [
            VectorMatch(point_id=pid, score=score, payload=self._payloads.get(pid, {}))
            for score, pid in scored[:limit]
        ]

    def count(self) -> int:
        return len(self._vectors)


class VectorStoreClient:
    """Unified Qdrant primary client with automatic FAISS/local-cosine persistence fallback.

    Supports `books_vectors`, `users_vectors`, and `interests_vectors` (all 1024-dim Cosine).
    """

    def __init__(self, settings: Settings) -> None:
        self._settings = settings
        self._books_collection = settings.qdrant_books_collection
        self._users_collection = settings.qdrant_users_collection
        self._interests_collection = settings.qdrant_interests_collection
        self._dim = settings.embedding_dim
        self._qdrant: Any = None
        self._local_stores: dict[str, LocalVectorStore] = {}
        self._active_backend: str = "uninitialized"
        self._initialize_backend()

    def _get_local_store(self, collection: str) -> LocalVectorStore:
        store = self._local_stores.get(collection)
        if store is None:
            store = LocalVectorStore(
                index_dir=self._settings.faiss_index_dir,
                collection_name=collection,
                dim=self._dim,
            )
            self._local_stores[collection] = store
        return store

    def _initialize_backend(self) -> None:
        collections = (
            self._books_collection,
            self._users_collection,
            self._interests_collection,
        )
        if self._settings.vector_backend == "qdrant" and QdrantClient is not None:
            try:
                client = QdrantClient(
                    url=self._settings.qdrant_url,
                    api_key=self._settings.qdrant_api_key or None,
                    timeout=5.0,
                )
                for col in collections:
                    self._ensure_qdrant_collection(client, col)
                self._qdrant = client
                self._active_backend = "qdrant"
                logger.info(
                    "Connected to Qdrant at %s (collections=%s, dim=%d)",
                    self._settings.qdrant_url,
                    ",".join(collections),
                    self._dim,
                )
                return
            except Exception as exc:
                logger.warning(
                    "Qdrant unavailable at %s (%s); activating local persistence fallback in %s",
                    self._settings.qdrant_url,
                    exc,
                    self._settings.faiss_index_dir,
                )

        store = self._get_local_store(self._books_collection)
        self._get_local_store(self._users_collection)
        self._get_local_store(self._interests_collection)
        self._active_backend = store.engine_name

    def _ensure_qdrant_collection(self, client: Any, collection_name: str) -> None:
        existing = {col.name for col in client.get_collections().collections}
        if collection_name not in existing:
            client.create_collection(
                collection_name=collection_name,
                vectors_config=qdrant_models.VectorParams(
                    size=self._dim,
                    distance=qdrant_models.Distance.COSINE,
                ),
            )

    def _fallback_to_local(self, collection: str, exc: Exception) -> LocalVectorStore:
        logger.warning("Qdrant operation on %s failed (%s); falling back to local store", collection, exc)
        self._qdrant = None
        store = self._get_local_store(collection)
        self._active_backend = store.engine_name
        return store

    @property
    def active_backend(self) -> str:
        return self._active_backend

    @property
    def books_collection(self) -> str:
        return self._books_collection

    @property
    def users_collection(self) -> str:
        return self._users_collection

    @property
    def interests_collection(self) -> str:
        return self._interests_collection

    def upsert_points(self, collection: str, points: list[VectorPoint]) -> int:
        """Upsert a batch of points into any named collection."""
        if not points:
            return 0
        if self._qdrant is not None and qdrant_models is not None:
            try:
                self._ensure_qdrant_collection(self._qdrant, collection)
                qdrant_points = [
                    qdrant_models.PointStruct(
                        id=p.point_id,
                        vector=_l2_normalize(p.vector),
                        payload=p.payload,
                    )
                    for p in points
                ]
                self._qdrant.upsert(collection_name=collection, points=qdrant_points, wait=True)
                return len(points)
            except Exception as exc:
                store = self._fallback_to_local(collection, exc)
                return store.upsert(points)

        return self._get_local_store(collection).upsert(points)

    def upsert_point(self, collection: str, point: VectorPoint) -> int:
        """Upsert a single vector point into a collection."""
        return self.upsert_points(collection, [point])

    def get_vector(self, collection: str, point_id: str) -> Optional[list[float]]:
        """Retrieve a stored vector by point_id from a collection."""
        if self._qdrant is not None:
            try:
                records = self._qdrant.retrieve(
                    collection_name=collection,
                    ids=[point_id],
                    with_vectors=True,
                    with_payload=False,
                )
                if records and getattr(records[0], "vector", None):
                    vec = records[0].vector
                    if isinstance(vec, list):
                        return [float(x) for x in vec]
                return None
            except Exception as exc:
                store = self._fallback_to_local(collection, exc)
                return store.get_vector(point_id)

        return self._get_local_store(collection).get_vector(point_id)

    def search_collection(
        self,
        collection: str,
        query_vector: list[float],
        limit: int = 10,
        score_threshold: Optional[float] = None,
    ) -> list[VectorMatch]:
        """Search any named collection by cosine similarity."""
        if self._qdrant is not None:
            try:
                if hasattr(self._qdrant, "query_points"):
                    response = self._qdrant.query_points(
                        collection_name=collection,
                        query=_l2_normalize(query_vector),
                        limit=limit,
                        score_threshold=score_threshold,
                        with_payload=True,
                    )
                    hits = response.points
                else:
                    hits = self._qdrant.search(
                        collection_name=collection,
                        query_vector=_l2_normalize(query_vector),
                        limit=limit,
                        score_threshold=score_threshold,
                        with_payload=True,
                    )
                return [
                    VectorMatch(
                        point_id=str(hit.id),
                        score=float(hit.score),
                        payload=dict(hit.payload or {}),
                    )
                    for hit in hits
                ]
            except Exception as exc:
                store = self._fallback_to_local(collection, exc)
                return store.search(query_vector=query_vector, limit=limit, score_threshold=score_threshold)

        return self._get_local_store(collection).search(
            query_vector=query_vector,
            limit=limit,
            score_threshold=score_threshold,
        )

    def count_collection(self, collection: str) -> int:
        if self._qdrant is not None:
            try:
                res = self._qdrant.count(collection_name=collection, exact=True)
                return int(res.count)
            except Exception as exc:
                logger.warning("Qdrant count failed on %s: %s", collection, exc)
        return self._get_local_store(collection).count()

    # Backwards-compatible convenience wrappers for books_vectors
    def upsert_book_vectors(self, points: list[VectorPoint]) -> int:
        return self.upsert_points(self._books_collection, points)

    def search_books(
        self,
        query_vector: list[float],
        limit: int = 10,
        score_threshold: Optional[float] = None,
    ) -> list[VectorMatch]:
        return self.search_collection(
            self._books_collection,
            query_vector=query_vector,
            limit=limit,
            score_threshold=score_threshold,
        )

    def count_books(self) -> int:
        return self.count_collection(self._books_collection)

    def health(self) -> dict[str, Any]:
        """Return vector store health diagnostics across all collections."""
        return {
            "backend": self._active_backend,
            "collection": self._books_collection,
            "dimension": self._dim,
            "vector_count": self.count_books(),
            "collections": {
                self._books_collection: self.count_collection(self._books_collection),
                self._users_collection: self.count_collection(self._users_collection),
                self._interests_collection: self.count_collection(self._interests_collection),
            },
        }
