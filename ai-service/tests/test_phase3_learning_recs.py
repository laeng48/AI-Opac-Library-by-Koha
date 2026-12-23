"""Phase 3 tests for Online EMA Personalization, Recommendations, New Arrivals & Re-ranker Trainer."""

from __future__ import annotations

import json
import math
import os
import sys
import tempfile
import unittest
from datetime import datetime
from pathlib import Path
from typing import Any, Optional

from fastapi.testclient import TestClient

_AI_SERVICE_DIR = Path(__file__).resolve().parents[1]
if str(_AI_SERVICE_DIR) not in sys.path:
    sys.path.insert(0, str(_AI_SERVICE_DIR))

from app.core.config import Settings, get_settings
from app.db.mysql_client import BiblioRecord
from app.db.qdrant_client import (
    VectorPoint,
    VectorStoreClient,
    deterministic_book_point_id,
    deterministic_interest_point_id,
    deterministic_user_point_id,
)
from app.main import ServiceContainer, create_app
from app.ml.embedder import TextEmbedder
from app.ml.reranker import LightGBMReranker
from app.ml.trainer import (
    RerankerTrainer,
    TrainRerankerRequest,
    build_anonymized_training_groups,
    compute_ctr_at_k,
    compute_mrr,
    compute_ndcg_at_k,
)
from app.services.marc_etl import MarcEtlService
from app.services.recommender import (
    RecommendationsRequest,
    RecommenderService,
    UserVectorUpdateRequest,
    resolve_signal_weight,
)


def _cosine(a: list[float], b: list[float]) -> float:
    dot = sum(x * y for x, y in zip(a, b))
    na = math.sqrt(sum(x * x for x in a))
    nb = math.sqrt(sum(y * y for y in b))
    return (dot / (na * nb)) if (na > 1e-12 and nb > 1e-12) else 0.0


class InMemoryPhase3DB:
    """In-memory test double for MySQLClient Phase 3 operations (unit-test only)."""

    def __init__(self, biblios: list[dict[str, Any]]) -> None:
        self.biblios: dict[int, dict[str, Any]] = {int(b["id"]): dict(b) for b in biblios}
        self.user_point_ids: dict[int, str] = {}
        self.interest_point_ids: dict[int, str] = {}
        self.bookmarks: dict[int, list[int]] = {}
        self.user_interests: list[dict[str, Any]] = []
        self.notifications: list[dict[str, Any]] = []
        self.training_runs: list[dict[str, Any]] = []
        self.search_logs: list[dict[str, Any]] = []
        self.interactions: list[dict[str, Any]] = []
        self.ratings: list[dict[str, Any]] = []

    def ping(self) -> bool:
        return True

    def fetch_biblios_by_ids(self, biblio_ids: list[int]) -> dict[int, dict[str, Any]]:
        return {int(bid): dict(self.biblios[int(bid)]) for bid in biblio_ids if int(bid) in self.biblios}

    def update_user_qdrant_point_id(self, user_id: int, point_id: str) -> None:
        self.user_point_ids[int(user_id)] = point_id

    def update_interest_qdrant_point_id(self, interest_id: int, point_id: str) -> None:
        self.interest_point_ids[int(interest_id)] = point_id

    def fetch_user_bookmarked_ids(self, user_id: int) -> list[int]:
        return list(self.bookmarks.get(int(user_id), []))

    def fetch_popular_recent_biblios(
        self,
        limit: int = 20,
        exclude_ids: Optional[list[int]] = None,
    ) -> list[dict[str, Any]]:
        excl = set(exclude_ids or [])
        rows = [dict(b) for bid, b in self.biblios.items() if bid not in excl]
        rows.sort(key=lambda r: (float(r.get("popularity_score") or 0), float(r.get("avg_rating") or 0)), reverse=True)
        return rows[:limit]

    def fetch_notifiable_user_interests(self) -> list[dict[str, Any]]:
        return list(self.user_interests)

    def insert_notification(
        self,
        *,
        user_id: int,
        biblio_id: int,
        matched_keyword: str,
        similarity_score: float,
        title: str,
        message: str,
    ) -> int:
        nid = len(self.notifications) + 1
        self.notifications.append(
            {
                "id": nid,
                "user_id": user_id,
                "biblio_id": biblio_id,
                "matched_keyword": matched_keyword,
                "similarity_score": similarity_score,
                "title": title,
                "message": message,
            }
        )
        return nid

    def fetch_training_dataset(self, days: int = 90) -> dict[str, list[dict[str, Any]]]:
        return {
            "search_logs": list(self.search_logs),
            "interactions": list(self.interactions),
            "ratings": list(self.ratings),
            "biblios": list(self.biblios.values()),
        }

    def get_latest_completed_training_run(self) -> Optional[dict[str, Any]]:
        completed = [r for r in self.training_runs if r["status"] == "completed"]
        return completed[-1] if completed else None

    def create_training_run(
        self,
        *,
        model_version: str,
        trigger_type: str,
        triggered_by: Optional[int] = None,
    ) -> int:
        rid = len(self.training_runs) + 1
        self.training_runs.append(
            {
                "id": rid,
                "model_version": model_version,
                "trigger_type": trigger_type,
                "triggered_by": triggered_by,
                "status": "running",
                "training_samples_count": 0,
                "metrics_json": {},
                "artifact_path": None,
            }
        )
        return rid

    def finish_training_run(
        self,
        run_id: int,
        *,
        status: str,
        training_samples_count: int,
        metrics: dict[str, Any],
        artifact_path: Optional[str],
        finished_at: datetime,
    ) -> None:
        for run in self.training_runs:
            if run["id"] == run_id:
                run["status"] = status
                run["training_samples_count"] = training_samples_count
                run["metrics_json"] = dict(metrics)
                run["artifact_path"] = artifact_path
                run["finished_at"] = finished_at


def _setup_phase3_env(tmpdir: str) -> tuple[Settings, InMemoryPhase3DB, VectorStoreClient, TextEmbedder, LightGBMReranker]:
    biblios = [
        {
            "id": 1,
            "title": "ปัญญาประดิษฐ์และการเรียนรู้ของเครื่อง",
            "subtitle": "Deep Learning & Neural Networks",
            "author": "สมชาย วิทยาการ",
            "subjects": ["ปัญญาประดิษฐ์", "Machine Learning"],
            "pub_year": 2024,
            "popularity_score": 25.0,
            "avg_rating": 4.9,
            "rating_count": 15,
        },
        {
            "id": 2,
            "title": "Database Systems and SQL Optimization",
            "subtitle": "MySQL 8 InnoDB Internals",
            "author": "Silberschatz",
            "subjects": ["Database", "SQL"],
            "pub_year": 2023,
            "popularity_score": 18.0,
            "avg_rating": 4.6,
            "rating_count": 10,
        },
        {
            "id": 3,
            "title": "ประวัติศาสตร์เศรษฐกิจไทยสมัยใหม่",
            "subtitle": "การพัฒนาเศรษฐกิจและสังคม",
            "author": "ดร. เศรษฐกิจ",
            "subjects": ["เศรษฐศาสตร์", "ประวัติศาสตร์"],
            "pub_year": 2021,
            "popularity_score": 10.0,
            "avg_rating": 4.3,
            "rating_count": 6,
        },
        {
            "id": 4,
            "title": "Python for Data Science and AI",
            "subtitle": "Practical Machine Learning",
            "author": "Jane Researcher",
            "subjects": ["Python", "AI", "Machine Learning"],
            "pub_year": 2025,
            "popularity_score": 20.0,
            "avg_rating": 4.8,
            "rating_count": 12,
        },
    ]

    settings = Settings(
        internal_api_key="phase3-secret-key",
        vector_backend="faiss",
        faiss_index_dir=str(Path(tmpdir) / "faiss"),
        reranker_model_dir=str(Path(tmpdir) / "models"),
        embedding_dim=1024,
        embedding_api_base_url="",
        retrain_cron_enabled=False,
    )
    db = InMemoryPhase3DB(biblios)
    vectors = VectorStoreClient(settings)
    embedder = TextEmbedder(settings)
    reranker = LightGBMReranker(settings, vectors)

    docs = [f"{b['title']} {b['subtitle']} {' '.join(b['subjects'])}" for b in biblios]
    embs = embedder.embed_texts(docs)
    vectors.upsert_book_vectors(
        [
            VectorPoint(
                point_id=deterministic_book_point_id(b["id"]),
                vector=vec,
                payload={"biblio_id": b["id"], "title": b["title"], "pub_year": b["pub_year"]},
            )
            for b, vec in zip(biblios, embs)
        ]
    )
    return settings, db, vectors, embedder, reranker


class TestPhase3LearningAndRecommendations(unittest.TestCase):
    """Phase 3 EMA Personalization, Recommendations, New Arrivals & Re-ranker Trainer tests."""

    def test_ema_signal_weight_ordering_and_vector_shift(self) -> None:
        # Strict weight ordering per spec: rating_5 > bookmark > borrow_click > dwell > click > search
        w_r5 = resolve_signal_weight("rating", rating=5)
        w_bm = resolve_signal_weight("bookmark")
        w_bc = resolve_signal_weight("borrow_click")
        w_dw = resolve_signal_weight("dwell")
        w_cl = resolve_signal_weight("click")
        w_sr = resolve_signal_weight("search")
        w_r1 = resolve_signal_weight("rating", rating=1)

        self.assertGreater(w_r5, w_bm)
        self.assertGreater(w_bm, w_bc)
        self.assertGreater(w_bc, w_dw)
        self.assertGreater(w_dw, w_cl)
        self.assertGreater(w_cl, w_sr)
        self.assertLess(w_r1, 0.0)

        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder, reranker = _setup_phase3_env(tmpdir)
            rec_svc = RecommenderService(settings, db, vectors, embedder, reranker)  # type: ignore[arg-type]

            # Initial positive interaction on Book 1 (AI)
            r1 = rec_svc.update_user_vector(
                UserVectorUpdateRequest(user_id=42, event_type="bookmark", biblio_id=1)
            )
            self.assertTrue(r1.updated)
            self.assertEqual(db.user_point_ids[42], deterministic_user_point_id(42))

            v_after_ai = vectors.get_vector(vectors.users_collection, r1.point_id)
            v_book1 = vectors.get_vector(vectors.books_collection, deterministic_book_point_id(1))
            v_book2 = vectors.get_vector(vectors.books_collection, deterministic_book_point_id(2))
            assert v_after_ai is not None and v_book1 is not None and v_book2 is not None
            sim_b2_before = _cosine(v_after_ai, v_book2)

            # Strong 5-star rating on Book 2 (Database) shifts user vector toward Book 2
            r2 = rec_svc.update_user_vector(
                UserVectorUpdateRequest(user_id=42, event_type="rating", biblio_id=2, rating=5)
            )
            self.assertTrue(r2.updated)
            v_after_db = vectors.get_vector(vectors.users_collection, r2.point_id)
            assert v_after_db is not None
            sim_b2_after = _cosine(v_after_db, v_book2)
            self.assertGreater(sim_b2_after, sim_b2_before)

            # Negative 1-star rating on Book 2 gently attenuates similarity toward Book 2
            rec_svc.update_user_vector(
                UserVectorUpdateRequest(user_id=42, event_type="rating", biblio_id=2, rating=1)
            )
            v_after_neg = vectors.get_vector(vectors.users_collection, r2.point_id)
            assert v_after_neg is not None
            self.assertLess(_cosine(v_after_neg, v_book2), sim_b2_after)

    def test_cold_start_and_personalized_recommendations(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder, reranker = _setup_phase3_env(tmpdir)
            rec_svc = RecommenderService(settings, db, vectors, embedder, reranker)  # type: ignore[arg-type]

            # Cold-start with interests + faculty (no user vector yet)
            cold = rec_svc.get_recommendations(
                RecommendationsRequest(
                    user_id=77,
                    faculty="คณะวิศวกรรมศาสตร์",
                    interests=["ปัญญาประดิษฐ์", "Machine Learning"],
                    limit=3,
                )
            )
            self.assertEqual(cold.strategy, "cold_start_profile")
            self.assertGreaterEqual(len(cold.items), 2)
            self.assertIn(cold.items[0].biblio_id, {1, 4})

            # After EMA update on Book 1 + bookmarking Book 1, personalized recs exclude Book 1 & rank Book 4 high
            db.bookmarks[77] = [1]
            rec_svc.update_user_vector(
                UserVectorUpdateRequest(user_id=77, event_type="bookmark", biblio_id=1)
            )
            pers = rec_svc.get_recommendations(RecommendationsRequest(user_id=77, limit=3))
            self.assertEqual(pers.strategy, "personalized_ema")
            rec_ids = [i.biblio_id for i in pers.items]
            self.assertNotIn(1, rec_ids)
            self.assertEqual(rec_ids[0], 4)

    def test_interests_vectors_sync_and_new_arrival_notifications(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder, reranker = _setup_phase3_env(tmpdir)
            rec_svc = RecommenderService(settings, db, vectors, embedder, reranker)  # type: ignore[arg-type]

            ipid = rec_svc.sync_interest_vector(interest_id=55, user_id=99, keyword="Machine Learning")
            self.assertEqual(ipid, deterministic_interest_point_id(55))
            self.assertEqual(db.interest_point_ids[55], ipid)
            self.assertEqual(vectors.count_collection(vectors.interests_collection), 1)

            # New arrival match against interests_vectors
            db.user_interests = [
                {"id": 55, "user_id": 99, "keyword": "Machine Learning", "qdrant_interest_point_id": ipid}
            ]
            etl = MarcEtlService(settings, db, vectors, embedder)  # type: ignore[arg-type]
            new_bib = BiblioRecord(
                control_number="NEW-ML-999",
                title="Advanced Machine Learning in Practice",
                subjects=["Machine Learning", "AI"],
                raw_marc_json="{}",
                searchable_tokenized_text="Advanced Machine Learning in Practice",
            )
            new_vec = embedder.embed_query("Advanced Machine Learning in Practice")
            created = etl._match_new_arrivals([(999, new_bib, new_vec)])
            self.assertEqual(created, 1)
            self.assertEqual(db.notifications[0]["user_id"], 99)
            self.assertEqual(db.notifications[0]["biblio_id"], 999)

    def test_pdpa_anonymized_trainer_metrics_logging_and_hotswap(self) -> None:
        # Verify exact metric math
        self.assertAlmostEqual(compute_ndcg_at_k([5, 3, 0, 0, 0], k=5), 1.0, places=6)
        self.assertAlmostEqual(compute_mrr([0, 2, 0]), 0.5, places=6)
        self.assertEqual(compute_ctr_at_k([0, 0, 1, 0, 0], k=5), 1.0)
        self.assertEqual(compute_ctr_at_k([0, 0, 0, 0, 0], k=5), 0.0)

        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder, reranker = _setup_phase3_env(tmpdir)

            # Seed 5 search_logs + interactions + ratings
            for i in range(1, 6):
                db.search_logs.append(
                    {
                        "id": i,
                        "user_id": 100 + i,  # Must be stripped by PDPA anonymization
                        "session_hash": f"sess-{i}",
                        "query_text": "machine learning",
                        "top_biblio_ids": json.dumps([3, 2, 1, 4]),
                    }
                )
                db.interactions.append(
                    {"search_log_id": i, "biblio_id": 1, "event_type": "bookmark", "dwell_seconds": 90, "rank_position": 3}
                )
                db.interactions.append(
                    {"search_log_id": i, "biblio_id": 4, "event_type": "click", "dwell_seconds": 25, "rank_position": 4}
                )
                db.ratings.append({"search_log_id": i, "biblio_id": 1, "feedback_target": "search_result", "rating": 5})

            groups = build_anonymized_training_groups(db.fetch_training_dataset())
            self.assertEqual(len(groups), 5)
            # Confirm group hashes do not expose raw user_id or session_hash
            for ghash in groups:
                self.assertEqual(len(ghash), 16)
                self.assertNotIn("sess-", ghash)

            trainer = RerankerTrainer(settings, db, reranker)  # type: ignore[arg-type]
            res = trainer.train(TrainRerankerRequest(trigger_type="manual", triggered_by=1))

            self.assertEqual(res.status, "completed")
            self.assertEqual(res.training_samples_count, 20)
            self.assertTrue(res.metrics["pdpa_anonymized"])
            self.assertIn("ndcg_at_5", res.metrics)
            self.assertIn("mrr", res.metrics)
            self.assertIn("ctr_at_5", res.metrics)
            self.assertGreater(res.metrics["ndcg_at_5"], 0.0)
            self.assertTrue(res.promoted)
            self.assertIsNotNone(res.artifact_path)
            self.assertTrue(Path(str(res.artifact_path)).is_file())
            self.assertEqual(reranker.active_version, res.model_version)
            self.assertEqual(len(db.training_runs), 1)
            self.assertEqual(db.training_runs[0]["status"], "completed")

    def test_phase3_endpoints_security_and_contract(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder, reranker = _setup_phase3_env(tmpdir)
            secret = settings.internal_api_key
            os.environ["INTERNAL_API_KEY"] = secret
            get_settings.cache_clear()
            try:
                container = ServiceContainer.__new__(ServiceContainer)
                container.settings = settings
                container.mysql = db  # type: ignore[assignment]
                container.vectors = vectors
                container.embedder = embedder
                container.reranker = reranker
                container.recommender = RecommenderService(settings, db, vectors, embedder, reranker)  # type: ignore[arg-type]
                container.trainer = RerankerTrainer(settings, db, reranker)  # type: ignore[arg-type]

                app = create_app(container=container)
                client = TestClient(app)

                # Unauthorized -> 401
                self.assertEqual(
                    client.post("/internal/users/update-vector", json={"user_id": 1, "event_type": "click"}).status_code,
                    401,
                )
                self.assertEqual(
                    client.post("/internal/users/recommendations", json={"user_id": 1}).status_code,
                    401,
                )
                self.assertEqual(
                    client.post("/internal/train/reranker", json={"trigger_type": "manual"}).status_code,
                    401,
                )

                headers = {"X-Internal-API-Key": secret}

                r_upd = client.post(
                    "/internal/users/update-vector",
                    headers=headers,
                    json={"user_id": 10, "event_type": "bookmark", "biblio_id": 1, "interest_id": 5, "interest_keyword": "AI"},
                )
                self.assertEqual(r_upd.status_code, 200)
                self.assertTrue(r_upd.json()["updated"])
                self.assertIsNotNone(r_upd.json()["interest_point_id"])

                r_rec = client.post(
                    "/internal/users/recommendations",
                    headers=headers,
                    json={"user_id": 10, "limit": 3},
                )
                self.assertEqual(r_rec.status_code, 200)
                self.assertEqual(r_rec.json()["strategy"], "personalized_ema")
                self.assertGreaterEqual(len(r_rec.json()["items"]), 1)

                r_tr = client.post(
                    "/internal/train/reranker",
                    headers=headers,
                    json={"trigger_type": "manual", "triggered_by": 1},
                )
                self.assertEqual(r_tr.status_code, 200)
                self.assertEqual(r_tr.json()["status"], "completed")
            finally:
                os.environ.pop("INTERNAL_API_KEY", None)
                get_settings.cache_clear()


if __name__ == "__main__":
    unittest.main()
