"""Phase 1 tests for FastAPI internal security, Thai NLP, MARC 21 ETL, and vector persistence."""

from __future__ import annotations

import json
import os
import sys
import tempfile
import unittest
from datetime import datetime
from pathlib import Path
from typing import Any, Optional

from fastapi.testclient import TestClient

# Ensure ai-service/ is on sys.path whether invoked via pytest or unittest from repo root
_AI_SERVICE_DIR = Path(__file__).resolve().parents[1]
if str(_AI_SERVICE_DIR) not in sys.path:
    sys.path.insert(0, str(_AI_SERVICE_DIR))

from app.core.config import Settings, get_settings
from app.db.mysql_client import UPSERT_BIBLIO_SQL, BiblioRecord
from app.db.qdrant_client import LocalVectorStore, VectorStoreClient, deterministic_book_point_id
from app.main import ServiceContainer, create_app
from app.ml.embedder import TextEmbedder
from app.ml.thai_nlp import build_searchable_text, normalize_text, tokenize_searchable_text
from app.services.marc_etl import (
    FIELD_TERMINATOR,
    RECORD_TERMINATOR,
    SUBFIELD_DELIMITER,
    MarcEtlService,
    detect_record_encoding,
    extract_biblio_record,
    iter_raw_iso2709_records,
    parse_marc_record_bytes,
)

try:
    from pymarc import Field as PyMarcField
    from pymarc import Record as PyMarcRecord
    from pymarc import Subfield as PyMarcSubfield
except ImportError:
    PyMarcRecord = None  # type: ignore[assignment]
    PyMarcField = None  # type: ignore[assignment]
    PyMarcSubfield = None  # type: ignore[assignment]


def build_iso2709_record(
    *,
    control_fields: list[tuple[str, str]],
    data_fields: list[tuple[str, str, str, list[tuple[str, str]]]],
    encoding: str = "utf-8",
) -> bytes:
    """Build a valid binary ISO 2709 MARC 21 record in UTF-8 or legacy CP874/TIS-620."""
    if encoding == "utf-8" and PyMarcRecord is not None and PyMarcField is not None and PyMarcSubfield is not None:
        rec = PyMarcRecord(force_utf8=True)
        for tag, val in control_fields:
            rec.add_field(PyMarcField(tag=tag, data=val))
        for tag, ind1, ind2, subfields in data_fields:
            rec.add_field(
                PyMarcField(
                    tag=tag,
                    indicators=[ind1, ind2],
                    subfields=[PyMarcSubfield(code=c, value=v) for c, v in subfields],
                )
            )
        return rec.as_marc()

    dir_parts: list[bytes] = []
    data_parts: list[bytes] = []
    offset = 0

    for tag, val in control_fields:
        encoded = val.encode(encoding) + FIELD_TERMINATOR
        dir_parts.append(f"{tag}{len(encoded):04d}{offset:05d}".encode("ascii"))
        data_parts.append(encoded)
        offset += len(encoded)

    for tag, ind1, ind2, subfields in data_fields:
        chunks = [f"{ind1}{ind2}".encode("ascii")]
        for code, val in subfields:
            chunks.append(SUBFIELD_DELIMITER + code.encode("ascii") + val.encode(encoding))
        encoded = b"".join(chunks) + FIELD_TERMINATOR
        dir_parts.append(f"{tag}{len(encoded):04d}{offset:05d}".encode("ascii"))
        data_parts.append(encoded)
        offset += len(encoded)

    directory = b"".join(dir_parts) + FIELD_TERMINATOR
    body = b"".join(data_parts) + RECORD_TERMINATOR
    base_addr = 24 + len(directory)
    total_len = base_addr + len(body)
    char_coding = "a" if encoding == "utf-8" else " "
    leader = f"{total_len:05d}nam {char_coding}22{base_addr:05d} a 4500".encode("ascii")
    assert len(leader) == 24
    return leader + directory + body


class InMemoryBiblioRepository:
    """In-memory test double for MySQLClient (used only inside unit tests to verify ETL logic)."""

    def __init__(self) -> None:
        self.biblios_by_cn: dict[str, dict[str, Any]] = {}
        self.biblios_by_id: dict[int, dict[str, Any]] = {}
        self.next_biblio_id = 1
        self.jobs: dict[int, dict[str, Any]] = {
            1: {"id": 1, "status": "pending", "total_records": 0, "inserted_count": 0, "updated_count": 0, "failed_count": 0}
        }
        self.user_interests: list[dict[str, Any]] = [
            {"id": 10, "user_id": 101, "keyword": "ปัญญาประดิษฐ์", "qdrant_interest_point_id": None},
            {"id": 11, "user_id": 102, "keyword": "Database Systems", "qdrant_interest_point_id": None},
        ]
        self.notifications: list[dict[str, Any]] = []

    def ping(self) -> bool:
        return True

    def upsert_biblio(self, record: BiblioRecord) -> tuple[int, bool]:
        existing = self.biblios_by_cn.get(record.control_number)
        if existing is None:
            bid = self.next_biblio_id
            self.next_biblio_id += 1
            row = {
                "id": bid,
                "control_number": record.control_number,
                "isbn": record.isbn,
                "title": record.title,
                "subtitle": record.subtitle,
                "author": record.author,
                "additional_authors": record.additional_authors,
                "publisher": record.publisher,
                "pub_year": record.pub_year,
                "edition": record.edition,
                "call_number": record.call_number,
                "subjects": record.subjects,
                "abstract": record.abstract,
                "language": record.language,
                "raw_marc_json": record.raw_marc_json,
                "searchable_tokenized_text": record.searchable_tokenized_text,
                "qdrant_point_id": record.qdrant_point_id,
            }
            self.biblios_by_cn[record.control_number] = row
            self.biblios_by_id[bid] = row
            return bid, True

        existing.update(
            {
                "isbn": record.isbn,
                "title": record.title,
                "subtitle": record.subtitle,
                "author": record.author,
                "additional_authors": record.additional_authors,
                "publisher": record.publisher,
                "pub_year": record.pub_year,
                "edition": record.edition,
                "call_number": record.call_number,
                "subjects": record.subjects,
                "abstract": record.abstract,
                "language": record.language,
                "raw_marc_json": record.raw_marc_json,
                "searchable_tokenized_text": record.searchable_tokenized_text,
            }
        )
        return int(existing["id"]), False

    def update_biblio_qdrant_point_id(self, biblio_id: int, point_id: str) -> None:
        self.biblios_by_id[biblio_id]["qdrant_point_id"] = point_id

    def update_marc_import_job(
        self,
        job_id: int,
        *,
        status: str,
        total_records: Optional[int] = None,
        inserted_count: Optional[int] = None,
        updated_count: Optional[int] = None,
        failed_count: Optional[int] = None,
        error_details: Optional[list[dict[str, Any]]] = None,
        started_at: Optional[datetime] = None,
        finished_at: Optional[datetime] = None,
    ) -> None:
        job = self.jobs.setdefault(job_id, {"id": job_id})
        job["status"] = status
        if total_records is not None:
            job["total_records"] = total_records
        if inserted_count is not None:
            job["inserted_count"] = inserted_count
        if updated_count is not None:
            job["updated_count"] = updated_count
        if failed_count is not None:
            job["failed_count"] = failed_count
        if error_details is not None:
            job["error_details"] = error_details
        if started_at is not None:
            job["started_at"] = started_at
        if finished_at is not None:
            job["finished_at"] = finished_at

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
        for existing in self.notifications:
            if existing["user_id"] == user_id and existing["biblio_id"] == biblio_id:
                return int(existing["id"])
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


def _sample_marc_records() -> bytes:
    """Create a 3-record binary .mrc stream containing UTF-8 Thai/EN + legacy CP874 Thai + EN."""
    rec_utf8_thai = build_iso2709_record(
        control_fields=[
            ("001", "TH-LIB-0001"),
            ("008", "240101s2024    th a          000 0 tha d"),
        ],
        data_fields=[
            ("020", " ", " ", [("a", "978-616-123-456-7 (pbk.)")]),
            ("041", "0", " ", [("a", "tha"), ("b", "eng")]),
            ("050", "0", "0", [("a", "Q335"), ("b", ".S65 2024")]),
            ("100", "1", " ", [("a", "สมชาย วิทยาการ,")]),
            ("245", "1", "0", [("a", "ปัญญาประดิษฐ์และการเรียนรู้ของเครื่อง /"), ("b", "คู่มือพื้นฐานสำหรับนักศึกษา")]),
            ("250", " ", " ", [("a", "พิมพ์ครั้งที่ 2.")]),
            ("264", " ", "1", [("a", "กรุงเทพฯ :"), ("b", "สำนักพิมพ์มหาวิทยาลัย,"), ("c", "2567.")]),
            ("520", " ", " ", [("a", "หนังสือเล่มนี้อธิบายหลักการปัญญาประดิษฐ์และการเรียนรู้ของเครื่องด้วยภาษาไพธอน")]),
            ("650", " ", "0", [("a", "ปัญญาประดิษฐ์"), ("x", "การประยุกต์ใช้")]),
            ("650", " ", "0", [("a", "การเรียนรู้ของเครื่อง")]),
            ("700", "1", " ", [("a", "สุดา พัฒนาซอฟต์แวร์")]),
        ],
        encoding="utf-8",
    )

    rec_cp874_thai = build_iso2709_record(
        control_fields=[
            ("001", "TH-OLD-0002"),
            ("008", "050101s2005    th            000 0 tha d"),
        ],
        data_fields=[
            ("020", " ", " ", [("a", "974-888-111-2")]),
            ("082", "0", "4", [("a", "025.04"), ("b", "ห123ร")]),
            ("100", "0", " ", [("a", "วิชัย สารสนเทศ")]),
            ("245", "1", "0", [("a", "ระบบห้องสมุดดิจิทัลสมัยใหม่ :"), ("b", "การจัดการสารสนเทศและฐานข้อมูล")]),
            ("260", " ", " ", [("a", "เชียงใหม่ :"), ("b", "ศูนย์หนังสือวิชาการ,"), ("c", "2548.")]),
            ("520", " ", " ", [("a", "แนวทางการออกแบบและพัฒนาระบบห้องสมุดดิจิทัลสำหรับมหาวิทยาลัย")]),
            ("650", " ", "0", [("a", "ห้องสมุดดิจิทัล")]),
            ("651", " ", "0", [("a", "ประเทศไทย")]),
        ],
        encoding="cp874",
    )

    rec_en = build_iso2709_record(
        control_fields=[
            ("001", "EN-LIB-0003"),
            ("008", "230510s2023    nyu           001 0 eng d"),
        ],
        data_fields=[
            ("020", " ", " ", [("a", "9780134685991")]),
            ("050", "0", "0", [("a", "QA76.9.D3"), ("b", "S56 2023")]),
            ("100", "1", " ", [("a", "Silberschatz, Abraham.")]),
            ("245", "1", "0", [("a", "Database Systems Concepts :"), ("b", "Modern Relational and Vector Storage /")]),
            ("250", " ", " ", [("a", "7th ed.")]),
            ("260", " ", " ", [("b", "McGraw-Hill Education,"), ("c", "[2023]")]),
            ("520", " ", " ", [("a", "Comprehensive textbook covering SQL, InnoDB indexing, and vector search.")]),
            ("650", " ", "0", [("a", "Database management")]),
            ("700", "1", " ", [("a", "Korth, Henry F.")]),
            ("700", "1", " ", [("a", "Sudarshan, S.")]),
        ],
        encoding="utf-8",
    )

    return rec_utf8_thai + rec_cp874_thai + rec_en


class TestPhase1MarcEtl(unittest.TestCase):
    """Comprehensive Phase 1 verification suite."""

    def test_thai_nlp_normalization_and_tokenization(self) -> None:
        raw = "  ปัญญาประดิษฐ์\u200bและการเรียนรู้ของเครื่อง   Python 3.11  "
        norm = normalize_text(raw)
        self.assertNotIn("\u200b", norm)
        self.assertNotIn("  ", norm)

        tokenized = tokenize_searchable_text(raw)
        tokens = tokenized.split()
        self.assertIn("ปัญญาประดิษฐ์", tokens)
        self.assertIn("Python", tokens)
        self.assertIn("3.11", tokens)

        searchable = build_searchable_text(
            title="ระบบห้องสมุดดิจิทัล",
            author="วิชัย สารสนเทศ",
            subjects=["ฐานข้อมูล", "AI"],
        )
        self.assertIn("ห้องสมุด", searchable)
        self.assertIn("AI", searchable)

    def test_marc_encoding_detection_and_field_extraction(self) -> None:
        raw_stream = _sample_marc_records()
        chunks = list(iter_raw_iso2709_records(raw_stream))
        self.assertEqual(len(chunks), 3)

        self.assertEqual(detect_record_encoding(chunks[0]), "utf-8")
        self.assertEqual(detect_record_encoding(chunks[1]), "cp874")
        self.assertEqual(detect_record_encoding(chunks[2]), "utf-8")

        # Record 1: UTF-8 Thai
        bib1 = extract_biblio_record(parse_marc_record_bytes(chunks[0]))
        self.assertEqual(bib1.control_number, "TH-LIB-0001")
        self.assertEqual(bib1.isbn, "9786161234567")
        self.assertEqual(bib1.call_number, "Q335 .S65 2024")
        self.assertEqual(bib1.author, "สมชาย วิทยาการ")
        self.assertEqual(bib1.additional_authors, ["สุดา พัฒนาซอฟต์แวร์"])
        self.assertEqual(bib1.title, "ปัญญาประดิษฐ์และการเรียนรู้ของเครื่อง")
        self.assertEqual(bib1.subtitle, "คู่มือพื้นฐานสำหรับนักศึกษา")
        self.assertEqual(bib1.edition, "พิมพ์ครั้งที่ 2.")
        self.assertEqual(bib1.publisher, "สำนักพิมพ์มหาวิทยาลัย")
        self.assertEqual(bib1.pub_year, 2567)
        self.assertEqual(bib1.language, "tha")
        self.assertIn("ปัญญาประดิษฐ์ -- การประยุกต์ใช้", bib1.subjects)
        self.assertTrue(json.loads(bib1.raw_marc_json)["fields"])

        # Record 2: Legacy CP874 / TIS-620 Thai
        bib2 = extract_biblio_record(parse_marc_record_bytes(chunks[1]))
        self.assertEqual(bib2.control_number, "TH-OLD-0002")
        self.assertEqual(bib2.title, "ระบบห้องสมุดดิจิทัลสมัยใหม่")
        self.assertEqual(bib2.subtitle, "การจัดการสารสนเทศและฐานข้อมูล")
        self.assertEqual(bib2.author, "วิชัย สารสนเทศ")
        self.assertEqual(bib2.call_number, "025.04 ห123ร")
        self.assertEqual(bib2.pub_year, 2548)
        self.assertEqual(bib2.language, "tha")
        self.assertIn("ประเทศไทย", bib2.subjects)

        # Record 3: English with multiple 700 authors
        bib3 = extract_biblio_record(parse_marc_record_bytes(chunks[2]))
        self.assertEqual(bib3.control_number, "EN-LIB-0003")
        self.assertEqual(bib3.isbn, "9780134685991")
        self.assertEqual(bib3.pub_year, 2023)
        self.assertEqual(bib3.language, "eng")
        self.assertEqual(bib3.additional_authors, ["Korth, Henry F.", "Sudarshan, S."])

    def test_idempotent_etl_upsert_vectors_and_notifications(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            mrc_path = Path(tmpdir) / "sample_catalog.mrc"
            mrc_path.write_bytes(_sample_marc_records())

            settings = Settings(
                internal_api_key="test-secret-key-12345",
                vector_backend="faiss",
                faiss_index_dir=str(Path(tmpdir) / "faiss"),
                embedding_dim=1024,
                embedding_api_base_url="",
            )
            repo = InMemoryBiblioRepository()
            vectors = VectorStoreClient(settings)
            embedder = TextEmbedder(settings)
            etl = MarcEtlService(settings, repo, vectors, embedder)  # type: ignore[arg-type]

            # First import: 3 inserts, 0 updates, 3 vectors, notifications created
            first = etl.import_file(str(mrc_path), job_id=1)
            self.assertEqual(first.status, "completed")
            self.assertEqual(first.total_records, 3)
            self.assertEqual(first.inserted_count, 3)
            self.assertEqual(first.updated_count, 0)
            self.assertEqual(first.failed_count, 0)
            self.assertEqual(first.vectors_upserted, 3)
            self.assertGreaterEqual(first.notifications_created, 2)
            self.assertEqual(vectors.count_books(), 3)
            self.assertEqual(repo.jobs[1]["status"], "completed")
            self.assertEqual(repo.jobs[1]["inserted_count"], 3)

            # Verify deterministic qdrant_point_id was persisted on biblios
            bib1_row = repo.biblios_by_cn["TH-LIB-0001"]
            self.assertEqual(bib1_row["qdrant_point_id"], deterministic_book_point_id(bib1_row["id"]))

            # Verify notifications matched user_interests
            matched_keywords = {n["matched_keyword"] for n in repo.notifications}
            self.assertIn("ปัญญาประดิษฐ์", matched_keywords)
            self.assertIn("Database Systems", matched_keywords)

            # Second import of identical .mrc: idempotent (0 inserts, 3 updates, still 3 vectors)
            second = etl.import_file(str(mrc_path), job_id=1)
            self.assertEqual(second.status, "completed")
            self.assertEqual(second.total_records, 3)
            self.assertEqual(second.inserted_count, 0)
            self.assertEqual(second.updated_count, 3)
            self.assertEqual(second.failed_count, 0)
            self.assertEqual(vectors.count_books(), 3)

            # Verify vector persistence reload from disk and semantic search accuracy
            reloaded = LocalVectorStore(settings.faiss_index_dir, settings.qdrant_books_collection, 1024)
            self.assertEqual(reloaded.count(), 3)
            q_vec = embedder.embed_query("ปัญญาประดิษฐ์ การเรียนรู้ของเครื่อง")
            self.assertEqual(len(q_vec), 1024)
            hits = reloaded.search(q_vec, limit=3)
            self.assertGreater(len(hits), 0)
            self.assertEqual(hits[0].payload["control_number"], "TH-LIB-0001")

    def test_internal_api_key_security_and_marc_endpoint(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            mrc_path = Path(tmpdir) / "api_upload.mrc"
            mrc_path.write_bytes(_sample_marc_records())

            secret = "super-strong-internal-api-key-phase1"
            os.environ["INTERNAL_API_KEY"] = secret
            get_settings.cache_clear()
            try:
                settings = Settings(
                    internal_api_key=secret,
                    vector_backend="faiss",
                    faiss_index_dir=str(Path(tmpdir) / "faiss"),
                    embedding_dim=1024,
                    embedding_api_base_url="",
                )
                repo = InMemoryBiblioRepository()
                vectors = VectorStoreClient(settings)
                embedder = TextEmbedder(settings)

                container = ServiceContainer.__new__(ServiceContainer)
                container.settings = settings
                container.mysql = repo  # type: ignore[assignment]
                container.vectors = vectors
                container.embedder = embedder
                container.marc_etl = MarcEtlService(settings, repo, vectors, embedder)  # type: ignore[arg-type]

                app = create_app(container=container)
                client = TestClient(app)

                # Missing header -> 401
                r_missing = client.get("/internal/health")
                self.assertEqual(r_missing.status_code, 401)

                # Wrong key -> 401
                r_wrong = client.get("/internal/health", headers={"X-Internal-API-Key": "wrong-key"})
                self.assertEqual(r_wrong.status_code, 401)

                # Correct key -> 200
                r_ok = client.get("/internal/health", headers={"X-Internal-API-Key": secret})
                self.assertEqual(r_ok.status_code, 200)
                body = r_ok.json()
                self.assertEqual(body["status"], "ok")
                self.assertEqual(body["vector_store"]["dimension"], 1024)

                # POST /internal/marc/import without key -> 401
                r_unauth = client.post("/internal/marc/import", json={"job_id": 1, "file_path": str(mrc_path)})
                self.assertEqual(r_unauth.status_code, 401)

                # POST /internal/marc/import with non-.mrc extension -> 400
                txt_path = Path(tmpdir) / "bad.txt"
                txt_path.write_text("not marc", encoding="utf-8")
                r_bad_ext = client.post(
                    "/internal/marc/import",
                    headers={"X-Internal-API-Key": secret},
                    json={"job_id": 1, "file_path": str(txt_path)},
                )
                self.assertEqual(r_bad_ext.status_code, 400)

                # POST /internal/marc/import with missing file -> 404
                r_missing_file = client.post(
                    "/internal/marc/import",
                    headers={"X-Internal-API-Key": secret},
                    json={"job_id": 1, "file_path": str(Path(tmpdir) / "does_not_exist.mrc")},
                )
                self.assertEqual(r_missing_file.status_code, 404)

                # POST /internal/marc/import with key -> 200
                r_imp = client.post(
                    "/internal/marc/import",
                    headers={"X-Internal-API-Key": secret},
                    json={"job_id": 1, "stored_path": str(mrc_path), "run_async": False},
                )
                self.assertEqual(r_imp.status_code, 200)
                imp_data = r_imp.json()
                self.assertEqual(imp_data["status"], "completed")
                self.assertEqual(imp_data["inserted_count"], 3)
                self.assertEqual(imp_data["vectors_upserted"], 3)

                # Unconfigured server key -> fails closed with 503
                os.environ["INTERNAL_API_KEY"] = ""
                get_settings.cache_clear()
                r_unconf = client.get("/internal/health", headers={"X-Internal-API-Key": secret})
                self.assertEqual(r_unconf.status_code, 503)
            finally:
                os.environ.pop("INTERNAL_API_KEY", None)
                get_settings.cache_clear()

    def test_partial_failure_records_error_details_without_aborting_batch(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            valid_rec = build_iso2709_record(
                control_fields=[("001", "OK-001")],
                data_fields=[("245", "0", "0", [("a", "Valid Book Title")])],
                encoding="utf-8",
            )
            missing_title_rec = build_iso2709_record(
                control_fields=[("001", "BAD-002")],
                data_fields=[("100", "1", " ", [("a", "Author Without Title")])],
                encoding="utf-8",
            )
            mrc_path = Path(tmpdir) / "partial.mrc"
            mrc_path.write_bytes(valid_rec + missing_title_rec)

            settings = Settings(
                internal_api_key="test-key",
                vector_backend="faiss",
                faiss_index_dir=str(Path(tmpdir) / "faiss"),
                embedding_dim=1024,
                embedding_api_base_url="",
            )
            repo = InMemoryBiblioRepository()
            vectors = VectorStoreClient(settings)
            embedder = TextEmbedder(settings)
            etl = MarcEtlService(settings, repo, vectors, embedder)  # type: ignore[arg-type]

            res = etl.import_file(str(mrc_path), job_id=1)
            self.assertEqual(res.status, "completed")
            self.assertEqual(res.total_records, 2)
            self.assertEqual(res.inserted_count, 1)
            self.assertEqual(res.failed_count, 1)
            self.assertEqual(len(res.error_details), 1)
            self.assertEqual(res.error_details[0]["record_index"], 2)

    def test_mysql_upsert_sql_is_strictly_parameterized(self) -> None:
        self.assertEqual(UPSERT_BIBLIO_SQL.count("%s"), 18)
        self.assertIn("ON DUPLICATE KEY UPDATE", UPSERT_BIBLIO_SQL)


if __name__ == "__main__":
    unittest.main()
