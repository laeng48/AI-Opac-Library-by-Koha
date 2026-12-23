"""Parameterized PyMySQL client for MySQL 8.0+ (InnoDB, utf8mb4)."""

from __future__ import annotations

import json
import logging
from contextlib import contextmanager
from dataclasses import dataclass, field
from datetime import datetime
from typing import Any, Iterator, Optional

from app.core.config import Settings

try:
    import pymysql
    from pymysql.cursors import DictCursor
except ImportError:  # pragma: no cover - optional in offline environments without pymysql
    pymysql = None  # type: ignore[assignment]
    DictCursor = None  # type: ignore[assignment]

logger = logging.getLogger(__name__)


@dataclass(slots=True)
class BiblioRecord:
    """Normalized bibliographic record extracted from MARC 21."""

    control_number: str
    title: str
    raw_marc_json: str
    searchable_tokenized_text: str
    isbn: Optional[str] = None
    subtitle: Optional[str] = None
    author: Optional[str] = None
    additional_authors: list[str] = field(default_factory=list)
    publisher: Optional[str] = None
    pub_year: Optional[int] = None
    edition: Optional[str] = None
    call_number: Optional[str] = None
    subjects: list[str] = field(default_factory=list)
    abstract: Optional[str] = None
    language: Optional[str] = None
    cover_url: Optional[str] = None
    ils_biblio_id: Optional[str] = None
    qdrant_point_id: Optional[str] = None


UPSERT_BIBLIO_SQL = """
INSERT INTO biblios (
    control_number,
    isbn,
    title,
    subtitle,
    author,
    additional_authors,
    publisher,
    pub_year,
    edition,
    call_number,
    subjects,
    abstract,
    language,
    cover_url,
    ils_biblio_id,
    raw_marc_json,
    searchable_tokenized_text,
    qdrant_point_id,
    is_active
) VALUES (
    %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 1
)
ON DUPLICATE KEY UPDATE
    isbn = VALUES(isbn),
    title = VALUES(title),
    subtitle = VALUES(subtitle),
    author = VALUES(author),
    additional_authors = VALUES(additional_authors),
    publisher = VALUES(publisher),
    pub_year = VALUES(pub_year),
    edition = VALUES(edition),
    call_number = VALUES(call_number),
    subjects = VALUES(subjects),
    abstract = VALUES(abstract),
    language = VALUES(language),
    cover_url = COALESCE(VALUES(cover_url), cover_url),
    ils_biblio_id = COALESCE(VALUES(ils_biblio_id), ils_biblio_id),
    raw_marc_json = VALUES(raw_marc_json),
    searchable_tokenized_text = VALUES(searchable_tokenized_text),
    qdrant_point_id = COALESCE(VALUES(qdrant_point_id), qdrant_point_id),
    is_active = 1,
    updated_at = CURRENT_TIMESTAMP
"""


class MySQLClient:
    """Production MySQL 8.0 client using PyMySQL with 100% parameterized queries."""

    def __init__(self, settings: Settings) -> None:
        self._settings = settings

    def _connect(self) -> Any:
        if pymysql is None:
            raise RuntimeError(
                "PyMySQL is not installed. Install dependencies from ai-service/requirements.txt."
            )
        conn = pymysql.connect(
            host=self._settings.db_host,
            port=self._settings.db_port,
            user=self._settings.db_user,
            password=self._settings.db_pass,
            database=self._settings.db_name,
            charset=self._settings.db_charset,
            cursorclass=DictCursor,
            autocommit=False,
            connect_timeout=10,
            read_timeout=30,
            write_timeout=30,
        )
        with conn.cursor() as cur:
            cur.execute("SET NAMES utf8mb4")
            cur.execute("SET time_zone = %s", ("+07:00",))
        return conn

    @contextmanager
    def connection(self) -> Iterator[Any]:
        """Yield a transactional PyMySQL connection with automatic commit/rollback."""
        conn = self._connect()
        try:
            yield conn
            conn.commit()
        except Exception:
            conn.rollback()
            raise
        finally:
            conn.close()

    def ping(self) -> bool:
        """Verify MySQL connectivity."""
        try:
            with self.connection() as conn:
                with conn.cursor() as cur:
                    cur.execute("SELECT 1 AS ok")
                    row = cur.fetchone()
                    return bool(row and row.get("ok") == 1)
        except Exception as exc:
            logger.warning("MySQL ping failed: %s", exc)
            return False

    def get_biblio_count(self) -> int:
        """Return active bibliographic record count."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute("SELECT COUNT(*) AS cnt FROM biblios WHERE is_active = 1")
                row = cur.fetchone()
                return int(row["cnt"]) if row else 0

    def upsert_biblio(self, record: BiblioRecord) -> tuple[int, bool]:
        """Insert or update a biblio record keyed by control_number.

        Returns:
            Tuple of (biblio_id, is_inserted).
        """
        additional_authors_json = (
            json.dumps(record.additional_authors, ensure_ascii=False)
            if record.additional_authors
            else None
        )
        subjects_json = (
            json.dumps(record.subjects, ensure_ascii=False) if record.subjects else None
        )

        params = (
            record.control_number[:100],
            record.isbn[:64] if record.isbn else None,
            record.title,
            record.subtitle,
            record.author,
            additional_authors_json,
            record.publisher,
            record.pub_year,
            record.edition[:100] if record.edition else None,
            record.call_number[:128] if record.call_number else None,
            subjects_json,
            record.abstract,
            record.language[:20] if record.language else None,
            record.cover_url,
            record.ils_biblio_id[:100] if record.ils_biblio_id else None,
            record.raw_marc_json,
            record.searchable_tokenized_text,
            record.qdrant_point_id,
        )

        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    "SELECT id FROM biblios WHERE control_number = %s LIMIT 1",
                    (record.control_number[:100],),
                )
                existing = cur.fetchone()
                is_inserted = existing is None

                cur.execute(UPSERT_BIBLIO_SQL, params)

                if is_inserted:
                    biblio_id = int(cur.lastrowid)
                    if biblio_id == 0:
                        cur.execute(
                            "SELECT id FROM biblios WHERE control_number = %s LIMIT 1",
                            (record.control_number[:100],),
                        )
                        row = cur.fetchone()
                        biblio_id = int(row["id"])
                else:
                    biblio_id = int(existing["id"])

        return biblio_id, is_inserted

    def update_biblio_qdrant_point_id(self, biblio_id: int, point_id: str) -> None:
        """Persist the Qdrant/vector point UUID back onto the biblios row."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    "UPDATE biblios SET qdrant_point_id = %s WHERE id = %s",
                    (point_id, biblio_id),
                )

    def get_marc_import_job(self, job_id: int) -> Optional[dict[str, Any]]:
        """Fetch a marc_import_jobs row by ID."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    SELECT id, filename, stored_path, uploaded_by, status,
                           total_records, inserted_count, updated_count, failed_count,
                           error_details, started_at, finished_at, created_at
                    FROM marc_import_jobs
                    WHERE id = %s
                    LIMIT 1
                    """,
                    (job_id,),
                )
                return cur.fetchone()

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
        """Update job status and counters in marc_import_jobs using parameterized SQL."""
        assignments = ["status = %s"]
        params: list[Any] = [status]

        if total_records is not None:
            assignments.append("total_records = %s")
            params.append(total_records)
        if inserted_count is not None:
            assignments.append("inserted_count = %s")
            params.append(inserted_count)
        if updated_count is not None:
            assignments.append("updated_count = %s")
            params.append(updated_count)
        if failed_count is not None:
            assignments.append("failed_count = %s")
            params.append(failed_count)
        if error_details is not None:
            assignments.append("error_details = %s")
            params.append(json.dumps(error_details, ensure_ascii=False))
        if started_at is not None:
            assignments.append("started_at = %s")
            params.append(started_at.strftime("%Y-%m-%d %H:%M:%S"))
        if finished_at is not None:
            assignments.append("finished_at = %s")
            params.append(finished_at.strftime("%Y-%m-%d %H:%M:%S"))

        params.append(job_id)
        sql = f"UPDATE marc_import_jobs SET {', '.join(assignments)} WHERE id = %s"

        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql, tuple(params))

    def fetch_notifiable_user_interests(self) -> list[dict[str, Any]]:
        """Fetch all user interests opted in for new-arrival notifications."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    SELECT ui.id, ui.user_id, ui.keyword, ui.qdrant_interest_point_id
                    FROM user_interests ui
                    INNER JOIN users u ON u.id = ui.user_id
                    WHERE ui.notify_new_arrivals = 1 AND u.is_active = 1
                    """
                )
                return list(cur.fetchall())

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
        """Insert a new-arrival notification row, avoiding duplicate (user_id, biblio_id)."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    SELECT id FROM notifications
                    WHERE user_id = %s AND biblio_id = %s
                    LIMIT 1
                    """,
                    (user_id, biblio_id),
                )
                existing = cur.fetchone()
                if existing:
                    return int(existing["id"])

                cur.execute(
                    """
                    INSERT INTO notifications (
                        user_id, biblio_id, matched_keyword, similarity_score, title, message, is_read
                    ) VALUES (%s, %s, %s, %s, %s, %s, 0)
                    """,
                    (
                        user_id,
                        biblio_id,
                        matched_keyword[:255],
                        round(float(similarity_score), 6),
                        title[:255],
                        message,
                    ),
                )
                return int(cur.lastrowid)

    @staticmethod
    def _decode_biblio_row(row: dict[str, Any]) -> dict[str, Any]:
        """Normalize JSON columns on a biblios row."""
        decoded = dict(row)
        for col in ("subjects", "additional_authors"):
            val = decoded.get(col)
            if isinstance(val, str):
                try:
                    parsed = json.loads(val)
                    decoded[col] = parsed if isinstance(parsed, list) else []
                except json.JSONDecodeError:
                    decoded[col] = []
            elif val is None:
                decoded[col] = []
        return decoded

    def fetch_biblios_by_ids(self, biblio_ids: list[int]) -> dict[int, dict[str, Any]]:
        """Fetch active bibliographic records by primary key IDs using parameterized IN clause."""
        clean_ids = [int(bid) for bid in biblio_ids if int(bid) > 0]
        if not clean_ids:
            return {}
        placeholders = ", ".join(["%s"] * len(clean_ids))
        sql = f"""
            SELECT id, control_number, isbn, title, subtitle, author, additional_authors,
                   publisher, pub_year, edition, call_number, subjects, abstract, language,
                   cover_url, ils_biblio_id, qdrant_point_id, popularity_score, avg_rating, rating_count
            FROM biblios
            WHERE is_active = 1 AND id IN ({placeholders})
        """
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql, tuple(clean_ids))
                rows = cur.fetchall()
        return {int(row["id"]): self._decode_biblio_row(row) for row in rows}

    def search_biblios_keyword(self, tokenized_query: str, limit: int = 20) -> list[dict[str, Any]]:
        """Precision multi-field MySQL search (exact/phrase LIKE + multi-term + FULLTEXT) with 100% parameterized SQL."""
        q = tokenized_query.strip()
        if not q:
            return []
        safe_limit = max(1, min(int(limit), 100))
        like_full = f"%{q}%"

        terms: list[str] = []
        for tok in q.split():
            t = tok.strip()
            if len(t) >= 2 and t not in terms:
                terms.append(t)
                if len(terms) >= 6:
                    break

        where_parts = [
            "title LIKE %s",
            "subtitle LIKE %s",
            "author LIKE %s",
            "call_number LIKE %s",
            "isbn LIKE %s",
            "CAST(subjects AS CHAR) LIKE %s",
            "abstract LIKE %s",
            "searchable_tokenized_text LIKE %s",
        ]
        where_params: list[Any] = [like_full] * 8

        use_ft = len(q) >= 3
        if use_ft:
            where_parts.append("MATCH(title, author, searchable_tokenized_text) AGAINST(%s IN NATURAL LANGUAGE MODE) > 0")
            where_params.append(q)

        # Multi-term matching (match any core term so natural-language chat queries always recall real books)
        if len(terms) > 1:
            for t in terms:
                tl = f"%{t}%"
                where_parts.append("(title LIKE %s OR author LIKE %s OR CAST(subjects AS CHAR) LIKE %s OR searchable_tokenized_text LIKE %s)")
                where_params.extend([tl, tl, tl, tl])

        score_parts = [
            "CASE WHEN title LIKE %s THEN 50.0 ELSE 0.0 END",
            "CASE WHEN author LIKE %s THEN 35.0 ELSE 0.0 END",
            "CASE WHEN call_number LIKE %s THEN 35.0 ELSE 0.0 END",
            "CASE WHEN CAST(subjects AS CHAR) LIKE %s THEN 25.0 ELSE 0.0 END",
            "CASE WHEN abstract LIKE %s THEN 12.0 ELSE 0.0 END",
        ]
        score_params: list[Any] = [like_full] * 5
        if use_ft:
            score_parts.append("(MATCH(title, author, searchable_tokenized_text) AGAINST(%s IN NATURAL LANGUAGE MODE) * 8.0)")
            score_params.append(q)
        if len(terms) > 1:
            for t in terms:
                tl = f"%{t}%"
                score_parts.append("CASE WHEN title LIKE %s THEN 16.0 ELSE 0.0 END")
                score_parts.append("CASE WHEN CAST(subjects AS CHAR) LIKE %s THEN 10.0 ELSE 0.0 END")
                score_parts.append("CASE WHEN searchable_tokenized_text LIKE %s THEN 5.0 ELSE 0.0 END")
                score_params.extend([tl, tl, tl])

        sql = (
            "SELECT id, control_number, isbn, title, subtitle, author, additional_authors, "
            "publisher, pub_year, edition, call_number, subjects, abstract, language, "
            "cover_url, ils_biblio_id, qdrant_point_id, popularity_score, avg_rating, rating_count, "
            f"({' + '.join(score_parts)}) AS keyword_score "
            "FROM biblios "
            f"WHERE is_active = 1 AND ({' OR '.join(where_parts)}) "
            "ORDER BY keyword_score DESC, popularity_score DESC, id DESC "
            "LIMIT %s"
        )
        all_params = tuple(score_params + where_params + [safe_limit])

        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql, all_params)
                return [self._decode_biblio_row(r) for r in cur.fetchall()]

    def fetch_similar_biblios(self, biblio_id: int, limit: int = 6) -> list[dict[str, Any]]:
        """Fetch active biblios sharing language or subjects with a reference biblio."""
        safe_limit = max(1, min(int(limit), 20))
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    "SELECT language, subjects FROM biblios WHERE id = %s AND is_active = 1 LIMIT 1",
                    (int(biblio_id),),
                )
                ref = cur.fetchone()
                if not ref:
                    return []
                lang = ref.get("language")
                cur.execute(
                    """
                    SELECT id, control_number, isbn, title, subtitle, author, additional_authors,
                           publisher, pub_year, edition, call_number, subjects, abstract, language,
                           cover_url, popularity_score, avg_rating, rating_count
                    FROM biblios
                    WHERE is_active = 1 AND id <> %s AND (%s IS NULL OR language = %s)
                    ORDER BY popularity_score DESC, avg_rating DESC
                    LIMIT %s
                    """,
                    (int(biblio_id), lang, lang, safe_limit),
                )
                return [self._decode_biblio_row(r) for r in cur.fetchall()]

    def update_user_qdrant_point_id(self, user_id: int, point_id: str) -> None:
        """Persist the user's vector point UUID onto users.qdrant_user_point_id."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    "UPDATE users SET qdrant_user_point_id = %s WHERE id = %s",
                    (point_id, int(user_id)),
                )

    def update_interest_qdrant_point_id(self, interest_id: int, point_id: str) -> None:
        """Persist the interest's vector point UUID onto user_interests.qdrant_interest_point_id."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    "UPDATE user_interests SET qdrant_interest_point_id = %s WHERE id = %s",
                    (point_id, int(interest_id)),
                )

    def fetch_user_bookmarked_ids(self, user_id: int) -> list[int]:
        """Return biblio_ids currently bookmarked by a user."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    "SELECT biblio_id FROM bookmarks WHERE user_id = %s",
                    (int(user_id),),
                )
                return [int(r["biblio_id"]) for r in cur.fetchall()]

    def fetch_popular_recent_biblios(
        self,
        limit: int = 20,
        exclude_ids: Optional[list[int]] = None,
    ) -> list[dict[str, Any]]:
        """Fetch popular/recent active biblios for cold-start recommendation fallback."""
        safe_limit = max(1, min(int(limit), 100))
        clean_excl = [int(x) for x in (exclude_ids or []) if int(x) > 0]
        with self.connection() as conn:
            with conn.cursor() as cur:
                if clean_excl:
                    placeholders = ", ".join(["%s"] * len(clean_excl))
                    sql = f"""
                        SELECT id, control_number, isbn, title, subtitle, author, additional_authors,
                               publisher, pub_year, edition, call_number, subjects, abstract, language,
                               cover_url, popularity_score, avg_rating, rating_count
                        FROM biblios
                        WHERE is_active = 1 AND id NOT IN ({placeholders})
                        ORDER BY popularity_score DESC, avg_rating DESC, imported_at DESC
                        LIMIT %s
                    """
                    cur.execute(sql, tuple(clean_excl) + (safe_limit,))
                else:
                    cur.execute(
                        """
                        SELECT id, control_number, isbn, title, subtitle, author, additional_authors,
                               publisher, pub_year, edition, call_number, subjects, abstract, language,
                               cover_url, popularity_score, avg_rating, rating_count
                        FROM biblios
                        WHERE is_active = 1
                        ORDER BY popularity_score DESC, avg_rating DESC, imported_at DESC
                        LIMIT %s
                        """,
                        (safe_limit,),
                    )
                return [self._decode_biblio_row(r) for r in cur.fetchall()]

    def fetch_training_dataset(self, days: int = 90) -> dict[str, list[dict[str, Any]]]:
        """Fetch anonymized-ready search, interaction, rating, and biblio records for re-ranker training."""
        safe_days = max(1, min(int(days), 365))
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    SELECT id, session_hash, query_text, normalized_query, top_biblio_ids, created_at
                    FROM search_logs
                    WHERE created_at >= DATE_SUB(NOW(), INTERVAL %s DAY)
                      AND top_biblio_ids IS NOT NULL
                    ORDER BY created_at DESC
                    LIMIT 5000
                    """,
                    (safe_days,),
                )
                search_logs = list(cur.fetchall())

                cur.execute(
                    """
                    SELECT search_log_id, biblio_id, event_type, dwell_seconds, rank_position, created_at
                    FROM interaction_events
                    WHERE created_at >= DATE_SUB(NOW(), INTERVAL %s DAY)
                    ORDER BY created_at DESC
                    LIMIT 20000
                    """,
                    (safe_days,),
                )
                interactions = list(cur.fetchall())

                cur.execute(
                    """
                    SELECT search_log_id, biblio_id, feedback_target, rating, created_at
                    FROM ai_ratings
                    WHERE created_at >= DATE_SUB(NOW(), INTERVAL %s DAY)
                      AND biblio_id IS NOT NULL
                    ORDER BY created_at DESC
                    LIMIT 10000
                    """,
                    (safe_days,),
                )
                ratings = list(cur.fetchall())

                cur.execute(
                    """
                    SELECT id, pub_year, popularity_score, avg_rating, rating_count
                    FROM biblios
                    WHERE is_active = 1
                    """
                )
                biblios = list(cur.fetchall())

        return {
            "search_logs": search_logs,
            "interactions": interactions,
            "ratings": ratings,
            "biblios": biblios,
        }

    def get_latest_completed_training_run(self) -> Optional[dict[str, Any]]:
        """Fetch the most recent completed ai_training_runs row."""
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    SELECT id, model_version, trigger_type, training_samples_count,
                           metrics_json, status, artifact_path, started_at, finished_at
                    FROM ai_training_runs
                    WHERE status = 'completed'
                    ORDER BY id DESC
                    LIMIT 1
                    """
                )
                row = cur.fetchone()
                if row and isinstance(row.get("metrics_json"), str):
                    try:
                        row["metrics_json"] = json.loads(row["metrics_json"])
                    except json.JSONDecodeError:
                        row["metrics_json"] = {}
                return row

    def create_training_run(
        self,
        *,
        model_version: str,
        trigger_type: str,
        triggered_by: Optional[int] = None,
    ) -> int:
        """Insert a new running row in ai_training_runs."""
        safe_trigger = "manual" if trigger_type == "manual" else "scheduled"
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    INSERT INTO ai_training_runs (
                        model_version, trigger_type, triggered_by, training_samples_count,
                        metrics_json, status, started_at
                    ) VALUES (%s, %s, %s, 0, %s, 'running', NOW())
                    """,
                    (model_version[:64], safe_trigger, triggered_by, "{}"),
                )
                return int(cur.lastrowid)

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
        """Finalize an ai_training_runs record with metrics and artifact path."""
        safe_status = status if status in {"completed", "failed"} else "failed"
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(
                    """
                    UPDATE ai_training_runs
                    SET status = %s,
                        training_samples_count = %s,
                        metrics_json = %s,
                        artifact_path = %s,
                        finished_at = %s
                    WHERE id = %s
                    """,
                    (
                        safe_status,
                        int(training_samples_count),
                        json.dumps(metrics, ensure_ascii=False),
                        artifact_path[:512] if artifact_path else None,
                        finished_at.strftime("%Y-%m-%d %H:%M:%S"),
                        int(run_id),
                    ),
                )


