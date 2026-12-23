"""Phase 2 tests for Hybrid Search (Qdrant + RRF) and Strict RAG Chat (SSE + Anti-Hallucination)."""

from __future__ import annotations

import asyncio
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from typing import Any, AsyncIterator

from fastapi.testclient import TestClient

_AI_SERVICE_DIR = Path(__file__).resolve().parents[1]
if str(_AI_SERVICE_DIR) not in sys.path:
    sys.path.insert(0, str(_AI_SERVICE_DIR))

from app.core.config import Settings, get_settings
from app.db.qdrant_client import VectorPoint, VectorStoreClient, deterministic_book_point_id
from app.main import ServiceContainer, create_app
from app.ml.embedder import TextEmbedder
from app.services.hybrid_search import HybridSearchRequest, HybridSearchService, KeywordCandidate
from app.services.rag_engine import (
    ChatMessage,
    RagChatRequest,
    StrictRagEngine,
    sanitize_and_verify_citations,
)


class InMemoryCatalogDB:
    """Test double for MySQLClient Phase 2 read methods (unit-test only)."""

    def __init__(self, rows: list[dict[str, Any]]) -> None:
        self._rows: dict[int, dict[str, Any]] = {int(r["id"]): dict(r) for r in rows}

    def ping(self) -> bool:
        return True

    def fetch_biblios_by_ids(self, biblio_ids: list[int]) -> dict[int, dict[str, Any]]:
        return {int(bid): dict(self._rows[int(bid)]) for bid in biblio_ids if int(bid) in self._rows}

    def search_biblios_keyword(self, tokenized_query: str, limit: int = 20) -> list[dict[str, Any]]:
        terms = [t.lower() for t in tokenized_query.split() if t.strip()]
        if not terms:
            return []
        hits: list[dict[str, Any]] = []
        for row in self._rows.values():
            haystack = (
                f"{row.get('title', '')} {row.get('subtitle', '')} {row.get('author', '')} "
                f"{' '.join(row.get('subjects') or [])} {row.get('abstract', '')}"
            ).lower()
            score = sum(1.0 for t in terms if t in haystack)
            if score > 0:
                entry = dict(row)
                entry["keyword_score"] = score
                hits.append(entry)
        hits.sort(key=lambda r: r["keyword_score"], reverse=True)
        return hits[:limit]


def _parse_sse_stream(raw_text: str) -> list[tuple[str, dict[str, Any]]]:
    """Parse raw SSE text into a list of (event_name, json_data) tuples."""
    events: list[tuple[str, dict[str, Any]]] = []
    for block in raw_text.strip().split("\n\n"):
        if not block.strip():
            continue
        event_name = "message"
        data_lines: list[str] = []
        for line in block.splitlines():
            if line.startswith("event:"):
                event_name = line[6:].strip()
            elif line.startswith("data:"):
                data_lines.append(line[5:].strip())
        if data_lines:
            events.append((event_name, json.loads("\n".join(data_lines))))
    return events


def _seed_catalog(tmpdir: str) -> tuple[Settings, InMemoryCatalogDB, VectorStoreClient, TextEmbedder]:
    rows = [
        {
            "id": 1,
            "control_number": "TH-001",
            "isbn": "9786161234567",
            "title": "ปัญญาประดิษฐ์และการเรียนรู้ของเครื่อง",
            "subtitle": "คู่มือพื้นฐานด้วย Python",
            "author": "สมชาย วิทยาการ",
            "call_number": "Q335 .S65 2024",
            "pub_year": 2024,
            "language": "tha",
            "subjects": ["ปัญญาประดิษฐ์", "การเรียนรู้ของเครื่อง"],
            "abstract": "หนังสืออธิบายโครงข่ายประสาทเทียมและ Machine Learning ด้วย Python",
            "popularity_score": 12.0,
            "avg_rating": 4.8,
        },
        {
            "id": 2,
            "control_number": "EN-002",
            "isbn": "9780134685991",
            "title": "Database Systems Concepts",
            "subtitle": "Relational and Vector Databases",
            "author": "Silberschatz, Abraham",
            "call_number": "QA76.9.D3 S56 2023",
            "pub_year": 2023,
            "language": "eng",
            "subjects": ["Database management", "SQL"],
            "abstract": "Comprehensive guide to MySQL InnoDB, indexing, and vector storage.",
            "popularity_score": 8.0,
            "avg_rating": 4.5,
        },
        {
            "id": 3,
            "control_number": "TH-003",
            "isbn": "9748881112",
            "title": "ระบบห้องสมุดดิจิทัลสมัยใหม่",
            "subtitle": "การจัดการสารสนเทศ",
            "author": "วิชัย สารสนเทศ",
            "call_number": "025.04 ห123ร",
            "pub_year": 2019,
            "language": "tha",
            "subjects": ["ห้องสมุดดิจิทัล", "สารสนเทศ"],
            "abstract": "การออกแบบระบบห้องสมุดดิจิทัลและมาตรฐาน MARC 21",
            "popularity_score": 5.0,
            "avg_rating": 4.2,
        },
    ]

    settings = Settings(
        internal_api_key="phase2-secret-key",
        vector_backend="faiss",
        faiss_index_dir=str(Path(tmpdir) / "faiss"),
        embedding_dim=1024,
        embedding_api_base_url="",
        llm_base_url="",  # Default to offline grounded fallback unless explicitly overridden
        rag_max_context_books=10,
    )
    db = InMemoryCatalogDB(rows)
    vectors = VectorStoreClient(settings)
    embedder = TextEmbedder(settings)

    docs = [f"{r['title']} {r['subtitle']} {' '.join(r['subjects'])} {r['abstract']}" for r in rows]
    embs = embedder.embed_texts(docs)
    points = [
        VectorPoint(
            point_id=deterministic_book_point_id(r["id"]),
            vector=vec,
            payload={
                "biblio_id": r["id"],
                "title": r["title"],
                "pub_year": r["pub_year"],
                "language": r["language"],
                "subjects": r["subjects"],
            },
        )
        for r, vec in zip(rows, embs)
    ]
    vectors.upsert_book_vectors(points)
    return settings, db, vectors, embedder


class TestPhase2HybridSearchAndStrictRag(unittest.TestCase):
    """Phase 2 Hybrid Search (RRF) & Strict RAG Chat verification suite."""

    def test_rrf_fusion_ranking_and_faceted_filters(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder = _seed_catalog(tmpdir)
            svc = HybridSearchService(settings, db, vectors, embedder)  # type: ignore[arg-type]

            # Book 1 appears in BOTH keyword (rank 1) and semantic (rank 1) -> highest RRF score
            req = HybridSearchRequest(
                query="ปัญญาประดิษฐ์ การเรียนรู้ของเครื่อง",
                keyword_candidates=[
                    KeywordCandidate(biblio_id=1, score=9.5, rank=1),
                    KeywordCandidate(biblio_id=3, score=2.1, rank=2),
                ],
                page=1,
                limit=10,
            )
            res = svc.search(req)
            self.assertEqual(res.search_mode, "hybrid")
            self.assertGreaterEqual(res.total, 2)
            self.assertEqual(res.items[0].biblio_id, 1)
            # RRF for rank 1 in both = 1/61 + 1/61 = 0.03278689
            self.assertAlmostEqual(res.items[0].rrf_score, 2.0 / 61.0, places=5)
            self.assertGreater(res.items[0].semantic_score, 0.0)
            self.assertEqual(res.items[0].keyword_score, 9.5)

            # Faceted filtering: lang=eng & year_from=2022 -> only Book 2
            req_filtered = HybridSearchRequest(
                query="Database",
                keyword_candidates=[
                    KeywordCandidate(biblio_id=1, score=5.0, rank=1),
                    KeywordCandidate(biblio_id=2, score=4.0, rank=2),
                ],
                filters={"lang": "eng", "year_from": 2022, "subject": "SQL"},
                page=1,
                limit=10,
            )
            res_filtered = svc.search(req_filtered)
            self.assertEqual([item.biblio_id for item in res_filtered.items], [2])

    def test_anti_hallucination_citation_sanitizer(self) -> None:
        raw = (
            "แนะนำหนังสือ ปัญญาประดิษฐ์ [biblio_id:1] "
            "และหนังสือแต่งเอง [biblio_id:99999] รวมถึง Database [biblio_id:2] "
            "ซ้ำ [biblio_id:1] และปลอม [biblio_id:777]"
        )
        cleaned, cited = sanitize_and_verify_citations(raw, valid_biblio_ids={1, 2})
        self.assertIn("[biblio_id:1]", cleaned)
        self.assertIn("[biblio_id:2]", cleaned)
        self.assertNotIn("99999", cleaned)
        self.assertNotIn("777", cleaned)
        self.assertEqual(cited, [1, 2])

    def test_strict_rag_zero_match_never_hallucinates(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings = Settings(
                internal_api_key="phase2-secret-key",
                vector_backend="faiss",
                faiss_index_dir=str(Path(tmpdir) / "empty_faiss"),
                embedding_dim=1024,
                embedding_api_base_url="",
                llm_base_url="",
            )
            empty_db = InMemoryCatalogDB([])
            vectors = VectorStoreClient(settings)
            embedder = TextEmbedder(settings)
            rag = StrictRagEngine(settings, empty_db, vectors, embedder)  # type: ignore[arg-type]

            async def _collect() -> str:
                chunks = [c async for c in rag.stream_chat(RagChatRequest(query="Quantum Teleportation 3000"))]
                return "".join(chunks)

            events = _parse_sse_stream(asyncio.run(_collect()))
            event_names = [e[0] for e in events]
            self.assertEqual(event_names, ["books", "token", "done"])
            self.assertEqual(events[0][1]["books"], [])
            self.assertEqual(events[2][1]["cited_biblio_ids"], [])
            self.assertFalse(events[2][1]["llm_used"])
            self.assertIn("ไม่พบรายการหนังสือ", events[2][1]["response_text"])

    def test_strict_rag_strips_hallucinated_ids_during_llm_streaming(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder = _seed_catalog(tmpdir)
            rag = StrictRagEngine(settings, db, vectors, embedder)  # type: ignore[arg-type]

            # Simulate an LLM stream split mid-bracket that attempts to hallucinate [biblio_id:999]
            async def _fake_llm_stream(**_kwargs: Any) -> AsyncIterator[str]:
                for piece in [
                    "ขอแนะนำ ",
                    "ปัญญาประดิษฐ์ [biblio_",
                    "id:1] และเล่มปลอม [biblio_id:999] ครับ",
                ]:
                    yield piece

            rag._stream_llm_tokens = _fake_llm_stream  # type: ignore[method-assign]

            async def _collect() -> str:
                req = RagChatRequest(
                    query="ปัญญาประดิษฐ์",
                    history=[ChatMessage(role="user", content="สวัสดี")],
                )
                return "".join([c async for c in rag.stream_chat(req)])

            events = _parse_sse_stream(asyncio.run(_collect()))
            done_payload = [data for name, data in events if name == "done"][-1]
            token_text = "".join(data["delta"] for name, data in events if name == "token")

            self.assertTrue(done_payload["llm_used"])
            self.assertIn("[biblio_id:1]", token_text)
            self.assertNotIn("999", token_text)
            self.assertNotIn("999", done_payload["response_text"])
            self.assertEqual(done_payload["cited_biblio_ids"], [1])

    def test_phase2_endpoints_security_and_sse_contract(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            settings, db, vectors, embedder = _seed_catalog(tmpdir)
            secret = settings.internal_api_key
            os.environ["INTERNAL_API_KEY"] = secret
            get_settings.cache_clear()
            try:
                container = ServiceContainer.__new__(ServiceContainer)
                container.settings = settings
                container.mysql = db  # type: ignore[assignment]
                container.vectors = vectors
                container.embedder = embedder
                container.hybrid_search = HybridSearchService(settings, db, vectors, embedder)  # type: ignore[arg-type]
                container.rag_engine = StrictRagEngine(settings, db, vectors, embedder)  # type: ignore[arg-type]

                app = create_app(container=container)
                client = TestClient(app)

                # Unauthorized checks (401)
                self.assertEqual(client.post("/internal/search/hybrid", json={"query": "AI"}).status_code, 401)
                self.assertEqual(client.post("/internal/chat/rag", json={"query": "AI"}).status_code, 401)

                headers = {"X-Internal-API-Key": secret}

                # Authorized hybrid search
                r_search = client.post(
                    "/internal/search/hybrid",
                    headers=headers,
                    json={
                        "query": "Database Systems",
                        "keyword_candidates": [{"biblio_id": 2, "score": 8.0, "rank": 1}],
                        "page": 1,
                        "limit": 5,
                    },
                )
                self.assertEqual(r_search.status_code, 200)
                s_data = r_search.json()
                self.assertEqual(s_data["search_mode"], "hybrid")
                self.assertEqual(s_data["items"][0]["biblio_id"], 2)

                # Authorized SSE RAG chat (grounded fallback when LLM_BASE_URL is empty)
                r_rag = client.post(
                    "/internal/chat/rag",
                    headers=headers,
                    json={"query": "ปัญญาประดิษฐ์"},
                )
                self.assertEqual(r_rag.status_code, 200)
                self.assertTrue(r_rag.headers["content-type"].startswith("text/event-stream"))
                events = _parse_sse_stream(r_rag.text)
                names = [n for n, _ in events]
                self.assertIn("books", names)
                self.assertIn("token", names)
                self.assertEqual(names[-1], "done")
                books_event = [d for n, d in events if n == "books"][0]
                self.assertGreaterEqual(len(books_event["books"]), 1)
                self.assertEqual(books_event["grounding_mode"], "strict_database_only")
            finally:
                os.environ.pop("INTERNAL_API_KEY", None)
                get_settings.cache_clear()


if __name__ == "__main__":
    unittest.main()
