"""MARC 21 (.mrc) Incremental Import, Encoding Detection, Thai NLP, Vectorization & New-Arrival Matching."""

from __future__ import annotations

import hashlib
import io
import json
import logging
import math
import re
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Iterator, Optional

from charset_normalizer import from_bytes as detect_charset

from app.core.config import Settings
from app.db.mysql_client import BiblioRecord, MySQLClient
from app.db.qdrant_client import VectorPoint, VectorStoreClient, deterministic_book_point_id
from app.ml.embedder import TextEmbedder
from app.ml.thai_nlp import build_searchable_text, normalize_text

try:
    from pymarc import MARCReader as PyMarcReader
except ImportError:  # pragma: no cover
    PyMarcReader = None  # type: ignore[assignment]

logger = logging.getLogger(__name__)

FIELD_TERMINATOR = b"\x1e"
RECORD_TERMINATOR = b"\x1d"
SUBFIELD_DELIMITER = b"\x1f"

_YEAR_RE = re.compile(r"\b(1[5-9]\d{2}|20\d{2}|25\d{2}|26\d{2})\b")
_ISBN_CLEAN_RE = re.compile(r"[^0-9Xx]")
_ISBD_TRAIL_RE = re.compile(r"[\s/:;,=]+$")


@dataclass(slots=True)
class ParsedMarcField:
    """Normalized representation of a MARC 21 control or data field."""

    tag: str
    value: Optional[str] = None
    ind1: str = " "
    ind2: str = " "
    subfields: list[tuple[str, str]] = field(default_factory=list)

    def get_subfields(self, *codes: str) -> list[str]:
        code_set = set(codes)
        return [val for code, val in self.subfields if code in code_set and val]


@dataclass(slots=True)
class ParsedMarcRecord:
    """Normalized MARC 21 record with detected source encoding."""

    leader: str
    encoding: str
    fields: list[ParsedMarcField]

    def get_fields(self, *tags: str) -> list[ParsedMarcField]:
        tag_set = set(tags)
        return [f for f in self.fields if f.tag in tag_set]

    def to_marc_json(self) -> str:
        """Serialize to standard MARC-in-JSON format."""
        json_fields: list[dict[str, Any]] = []
        for f in self.fields:
            if f.value is not None and not f.subfields:
                json_fields.append({f.tag: f.value})
            else:
                json_fields.append(
                    {
                        f.tag: {
                            "ind1": f.ind1,
                            "ind2": f.ind2,
                            "subfields": [{code: val} for code, val in f.subfields],
                        }
                    }
                )
        return json.dumps(
            {"leader": self.leader, "encoding": self.encoding, "fields": json_fields},
            ensure_ascii=False,
        )


@dataclass(slots=True)
class MarcImportResult:
    """Summary returned by MarcEtlService.import_file."""

    job_id: Optional[int]
    status: str
    total_records: int
    inserted_count: int
    updated_count: int
    failed_count: int
    vectors_upserted: int
    notifications_created: int
    error_details: list[dict[str, Any]] = field(default_factory=list)


def _strip_isbd(text: Optional[str]) -> Optional[str]:
    if not text:
        return None
    cleaned = _ISBD_TRAIL_RE.sub("", normalize_text(text)).strip()
    return cleaned or None


def _extract_year(raw: Optional[str]) -> Optional[int]:
    if not raw:
        return None
    match = _YEAR_RE.search(raw)
    if not match:
        return None
    year = int(match.group(1))
    return year if 0 < year <= 65535 else None


def _clean_isbn(raw: Optional[str]) -> Optional[str]:
    if not raw:
        return None
    first_part = raw.strip().split()[0]
    cleaned = _ISBN_CLEAN_RE.sub("", first_part).upper()
    if len(cleaned) in (10, 13):
        return cleaned
    return normalize_text(raw)[:64] or None


def detect_record_encoding(raw_record: bytes) -> str:
    """Detect character encoding of a raw ISO 2709 MARC 21 record.

    Handles:
    - UTF-8 (Leader[9] == 'a' or valid multi-byte UTF-8)
    - MARC-8 (contains ESC 0x1B or pure ASCII with Leader[9] == ' ')
    - Legacy Thai TIS-620 / CP874 (bytes in 0xA1-0xFB Thai range)
    - Fallback via charset-normalizer
    """
    leader_enc = chr(raw_record[9]) if len(raw_record) >= 10 else " "

    # Collect payload bytes after the 24-byte leader
    payload = raw_record[24:]
    has_non_ascii = any(b >= 0x80 for b in payload)

    if leader_enc == "a":
        try:
            payload.decode("utf-8")
            return "utf-8"
        except UnicodeDecodeError:
            pass

    if not has_non_ascii:
        if b"\x1b" in payload:
            return "marc8"
        return "utf-8"

    # Valid UTF-8 takes precedence when non-ASCII bytes form valid UTF-8 sequences
    try:
        payload.decode("utf-8")
        return "utf-8"
    except UnicodeDecodeError:
        pass

    # MARC-8 escape sequences
    if b"\x1b" in payload:
        return "marc8"

    # Legacy Thai MARC records encoded in TIS-620 / CP874 (Thai block 0xA1..0xFB)
    non_ascii = [b for b in payload if b >= 0x80]
    thai_range = sum(1 for b in non_ascii if 0xA1 <= b <= 0xFB and b not in (0xDB, 0xDC, 0xDD, 0xDE, 0xFC, 0xFD, 0xFE, 0xFF))
    if non_ascii and (thai_range / len(non_ascii)) >= 0.75:
        try:
            payload.decode("cp874")
            return "cp874"
        except UnicodeDecodeError:
            pass

    best = detect_charset(payload).best()
    if best is not None and best.encoding:
        enc_lower = best.encoding.lower()
        if enc_lower in {"tis-620", "tis_620", "iso-8859-11", "cp874", "windows-874"}:
            return "cp874"
        return enc_lower

    return "cp874"


def iter_raw_iso2709_records(data: bytes) -> Iterator[bytes]:
    """Split a binary .mrc byte stream into individual ISO 2709 record chunks."""
    pos = 0
    total = len(data)
    while pos < total:
        # Skip trailing whitespace/newlines between records if any
        while pos < total and data[pos : pos + 1] in (b"\r", b"\n", b" "):
            pos += 1
        if pos >= total:
            break
        if pos + 24 > total:
            raise ValueError(f"Truncated MARC leader at byte offset {pos}")

        length_field = data[pos : pos + 5]
        if length_field.isdigit():
            rec_len = int(length_field.decode("ascii"))
            if rec_len >= 24 and pos + rec_len <= total and data[pos + rec_len - 1 : pos + rec_len] == RECORD_TERMINATOR:
                yield data[pos : pos + rec_len]
                pos += rec_len
                continue

        # Fallback: locate next Record Terminator (0x1D)
        end_idx = data.find(RECORD_TERMINATOR, pos)
        if end_idx == -1:
            raise ValueError(f"Missing MARC record terminator (0x1D) starting at byte offset {pos}")
        yield data[pos : end_idx + 1]
        pos = end_idx + 1


def _transcode_iso2709_to_utf8(raw_record: bytes, source_encoding: str) -> bytes:
    """Transcode a non-UTF-8 (e.g. TIS-620/CP874) ISO 2709 record into valid UTF-8 ISO 2709 bytes."""
    leader = raw_record[:24].decode("ascii", errors="replace")
    base_addr = int(leader[12:17])
    directory = raw_record[24 : base_addr - 1]
    data_area = raw_record[base_addr:]

    new_dir_parts: list[bytes] = []
    new_data_parts: list[bytes] = []
    current_offset = 0

    for i in range(0, len(directory), 12):
        entry = directory[i : i + 12]
        if len(entry) < 12:
            break
        tag = entry[0:3].decode("ascii", errors="replace")
        field_len = int(entry[3:7].decode("ascii"))
        field_start = int(entry[7:12].decode("ascii"))
        raw_field = data_area[field_start : field_start + field_len]
        if raw_field.endswith(FIELD_TERMINATOR):
            raw_field = raw_field[:-1]

        if tag.isdigit() and int(tag) < 10:
            decoded_text = raw_field.decode(source_encoding, errors="replace")
            encoded_field = decoded_text.encode("utf-8") + FIELD_TERMINATOR
        else:
            indicators = raw_field[:2].decode("ascii", errors="replace").encode("ascii")
            body = raw_field[2:]
            parts = body.split(SUBFIELD_DELIMITER)
            rebuilt_parts: list[bytes] = [indicators]
            for part in parts[1:]:
                if not part:
                    continue
                code = part[:1]
                val_bytes = part[1:].decode(source_encoding, errors="replace").encode("utf-8")
                rebuilt_parts.append(SUBFIELD_DELIMITER + code + val_bytes)
            encoded_field = b"".join(rebuilt_parts) + FIELD_TERMINATOR

        new_dir_parts.append(f"{tag}{len(encoded_field):04d}{current_offset:05d}".encode("ascii"))
        new_data_parts.append(encoded_field)
        current_offset += len(encoded_field)

    dir_bytes = b"".join(new_dir_parts) + FIELD_TERMINATOR
    data_bytes = b"".join(new_data_parts) + RECORD_TERMINATOR
    new_base_addr = 24 + len(dir_bytes)
    new_total_len = new_base_addr + len(data_bytes)
    new_leader = (
        f"{new_total_len:05d}"
        + leader[5:9]
        + "a"
        + leader[10:12]
        + f"{new_base_addr:05d}"
        + leader[17:24]
    ).encode("ascii")
    return new_leader + dir_bytes + data_bytes


def _parse_iso2709_direct(raw_record: bytes, encoding: str) -> ParsedMarcRecord:
    """Parse an ISO 2709 binary MARC 21 record directly with explicit character decoding."""
    if len(raw_record) < 24:
        raise ValueError("Invalid MARC record: shorter than 24-byte leader")

    leader = raw_record[:24].decode("ascii", errors="replace")
    base_addr = int(leader[12:17])
    directory = raw_record[24 : base_addr - 1]
    data_area = raw_record[base_addr:]
    decode_codec = "utf-8" if encoding == "marc8" else encoding

    fields: list[ParsedMarcField] = []
    for i in range(0, len(directory), 12):
        entry = directory[i : i + 12]
        if len(entry) < 12:
            break
        tag = entry[0:3].decode("ascii", errors="replace")
        field_len = int(entry[3:7].decode("ascii"))
        field_start = int(entry[7:12].decode("ascii"))
        raw_field = data_area[field_start : field_start + field_len]
        if raw_field.endswith(FIELD_TERMINATOR):
            raw_field = raw_field[:-1]

        if tag.isdigit() and int(tag) < 10:
            val = raw_field.decode(decode_codec, errors="replace")
            fields.append(ParsedMarcField(tag=tag, value=val))
        else:
            ind1 = chr(raw_field[0]) if len(raw_field) >= 1 else " "
            ind2 = chr(raw_field[1]) if len(raw_field) >= 2 else " "
            subfields: list[tuple[str, str]] = []
            for part in raw_field[2:].split(SUBFIELD_DELIMITER)[1:]:
                if not part:
                    continue
                code = part[:1].decode("ascii", errors="replace")
                val = part[1:].decode(decode_codec, errors="replace")
                subfields.append((code, val))
            fields.append(ParsedMarcField(tag=tag, ind1=ind1, ind2=ind2, subfields=subfields))

    return ParsedMarcRecord(leader=leader, encoding=encoding, fields=fields)


def parse_marc_record_bytes(raw_record: bytes) -> ParsedMarcRecord:
    """Parse one raw ISO 2709 MARC 21 record using pymarc (when installed) + auto encoding."""
    encoding = detect_record_encoding(raw_record)

    if PyMarcReader is not None:
        if encoding in {"utf-8", "marc8"}:
            reader = PyMarcReader(
                io.BytesIO(raw_record),
                to_unicode=True,
                force_utf8=(encoding == "utf-8"),
                utf8_handling="replace",
            )
            rec = next(iter(reader), None)
        else:
            utf8_bytes = _transcode_iso2709_to_utf8(raw_record, encoding)
            reader = PyMarcReader(
                io.BytesIO(utf8_bytes),
                to_unicode=True,
                force_utf8=True,
                utf8_handling="replace",
            )
            rec = next(iter(reader), None)

        if rec is None:
            raise ValueError("pymarc failed to decode MARC record")

        fields: list[ParsedMarcField] = []
        for f in rec.fields:
            if f.is_control_field():
                fields.append(ParsedMarcField(tag=f.tag, value=f.data or ""))
            else:
                ind1 = f.indicator1 if hasattr(f, "indicator1") else (f.indicators[0] if f.indicators else " ")
                ind2 = f.indicator2 if hasattr(f, "indicator2") else (f.indicators[1] if len(f.indicators) > 1 else " ")
                sfs = [(sf.code, sf.value) for sf in f.subfields]
                fields.append(ParsedMarcField(tag=f.tag, ind1=ind1, ind2=ind2, subfields=sfs))
        return ParsedMarcRecord(leader=str(rec.leader), encoding=encoding, fields=fields)

    return _parse_iso2709_direct(raw_record, encoding)


def extract_biblio_record(marc: ParsedMarcRecord) -> BiblioRecord:
    """Extract normalized bibliographic fields from a ParsedMarcRecord."""
    # 001 Control Number
    f001 = marc.get_fields("001")
    control_number = normalize_text(f001[0].value or "") if f001 else ""

    # 245 Title & Subtitle
    f245_list = marc.get_fields("245")
    title = ""
    subtitle: Optional[str] = None
    if f245_list:
        f245 = f245_list[0]
        title_parts = f245.get_subfields("a")
        subtitle_parts = f245.get_subfields("b")
        title = _strip_isbd(" ".join(title_parts)) or ""
        subtitle = _strip_isbd(" ".join(subtitle_parts))

    if not title:
        raise ValueError("MARC record missing required 245$a title")

    if not control_number:
        control_number = "MARC-" + hashlib.sha256(marc.to_marc_json().encode("utf-8")).hexdigest()[:16]

    # 020 ISBN
    isbn: Optional[str] = None
    for f020 in marc.get_fields("020"):
        vals = f020.get_subfields("a")
        if vals:
            isbn = _clean_isbn(vals[0])
            if isbn:
                break

    # 090 (Local Call Number) / 050 (LC) / 082 (DDC) Call Number
    call_number: Optional[str] = None
    for tag in ("090", "050", "082"):
        for cf in marc.get_fields(tag):
            parts = cf.get_subfields("a", "b")
            if parts:
                call_number = _strip_isbd(" ".join(parts))
                break
        if call_number:
            break

    # 100 Primary Author & 700 Additional Authors
    author: Optional[str] = None
    f100_list = marc.get_fields("100")
    if f100_list:
        parts = f100_list[0].get_subfields("a", "c")
        author = _strip_isbd(" ".join(parts))

    additional_authors: list[str] = []
    seen_authors = {author.lower()} if author else set()
    for f700 in marc.get_fields("700"):
        name = _strip_isbd(" ".join(f700.get_subfields("a", "c")))
        if name and name.lower() not in seen_authors:
            seen_authors.add(name.lower())
            additional_authors.append(name)

    # 250 Edition
    edition: Optional[str] = None
    f250_list = marc.get_fields("250")
    if f250_list:
        edition = _strip_isbd(" ".join(f250_list[0].get_subfields("a", "b")))

    # 260 / 264 Publisher & Publication Year
    publisher: Optional[str] = None
    pub_year: Optional[int] = None
    for tag in ("264", "260"):
        for pf in marc.get_fields(tag):
            if not publisher:
                pub_parts = pf.get_subfields("b")
                if pub_parts:
                    publisher = _strip_isbd(" ".join(pub_parts))
            if pub_year is None:
                year_parts = pf.get_subfields("c")
                if year_parts:
                    pub_year = _extract_year(" ".join(year_parts))

    # 520 Abstract / Summary
    abstract_parts: list[str] = []
    for f520 in marc.get_fields("520"):
        text = normalize_text(" ".join(f520.get_subfields("a", "b")))
        if text:
            abstract_parts.append(text)
    abstract = "\n".join(abstract_parts) if abstract_parts else None

    # 650 / 651 Subjects
    subjects: list[str] = []
    seen_subjects: set[str] = set()
    for sf in marc.get_fields("650", "651"):
        parts = [_strip_isbd(p) for p in sf.get_subfields("a", "x", "y", "z")]
        clean_parts = [p for p in parts if p]
        if clean_parts:
            subj = " -- ".join(clean_parts)
            if subj.lower() not in seen_subjects:
                seen_subjects.add(subj.lower())
                subjects.append(subj)

    # 041$a or 008[35:38] Language
    language: Optional[str] = None
    for f041 in marc.get_fields("041"):
        langs = f041.get_subfields("a")
        if langs:
            candidate = normalize_text(langs[0]).lower()[:20]
            if candidate:
                language = candidate
                break
    if not language:
        f008_list = marc.get_fields("008")
        if f008_list and f008_list[0].value and len(f008_list[0].value) >= 38:
            lang_slice = f008_list[0].value[35:38].strip().lower()
            if lang_slice and lang_slice not in {"|||", "   ", "und", "zxx"}:
                language = lang_slice

    # 999$c / 999$d Koha ILS biblionumber
    ils_biblio_id: Optional[str] = None
    for f999 in marc.get_fields("999"):
        c_vals = f999.get_subfields("c", "d")
        if c_vals:
            candidate = normalize_text(c_vals[0])[:100]
            if candidate:
                ils_biblio_id = candidate
                break

    searchable_text = build_searchable_text(
        title=title,
        subtitle=subtitle,
        author=author,
        additional_authors=additional_authors,
        subjects=subjects,
        abstract=abstract,
        publisher=publisher,
        isbn=isbn,
        call_number=call_number,
    )

    return BiblioRecord(
        control_number=control_number,
        isbn=isbn,
        title=title,
        subtitle=subtitle,
        author=author,
        additional_authors=additional_authors,
        publisher=publisher,
        pub_year=pub_year,
        edition=edition,
        call_number=call_number,
        subjects=subjects,
        abstract=abstract,
        language=language,
        ils_biblio_id=ils_biblio_id,
        raw_marc_json=marc.to_marc_json(),
        searchable_tokenized_text=searchable_text,
    )


def _embedding_document_text(record: BiblioRecord) -> str:
    """Build rich bilingual text input for BGE-M3 embedding generation."""
    parts = [record.title]
    if record.subtitle:
        parts.append(record.subtitle)
    if record.author:
        parts.append(f"Author: {record.author}")
    if record.subjects:
        parts.append("Subjects: " + ", ".join(record.subjects))
    if record.abstract:
        parts.append(record.abstract)
    return " | ".join(parts)


def _cosine_similarity(a: list[float], b: list[float]) -> float:
    dot = sum(x * y for x, y in zip(a, b))
    na = math.sqrt(sum(x * x for x in a))
    nb = math.sqrt(sum(y * y for y in b))
    if na <= 1e-12 or nb <= 1e-12:
        return 0.0
    return dot / (na * nb)


class MarcEtlService:
    """End-to-end MARC 21 ETL pipeline: Parse -> Tokenize -> MySQL Upsert -> Embed -> Qdrant -> Notify."""

    def __init__(
        self,
        settings: Settings,
        mysql_client: MySQLClient,
        vector_store: VectorStoreClient,
        embedder: TextEmbedder,
    ) -> None:
        self._settings = settings
        self._mysql = mysql_client
        self._vectors = vector_store
        self._embedder = embedder

    def import_file(self, file_path: str, job_id: Optional[int] = None) -> MarcImportResult:
        """Process a binary .mrc file, update MySQL + Qdrant, and trigger new-arrival alerts."""
        path = Path(file_path)
        started_at = datetime.now(timezone.utc)

        if job_id is not None:
            self._mysql.update_marc_import_job(
                job_id,
                status="processing",
                started_at=started_at,
            )

        if not path.is_file():
            err = [{"record_index": 0, "error": f"MARC file not found: {file_path}"}]
            if job_id is not None:
                self._mysql.update_marc_import_job(
                    job_id,
                    status="failed",
                    failed_count=1,
                    error_details=err,
                    finished_at=datetime.now(timezone.utc),
                )
            raise FileNotFoundError(f"MARC file not found: {file_path}")

        total_records = 0
        inserted_count = 0
        updated_count = 0
        failed_count = 0
        error_details: list[dict[str, Any]] = []

        upserted_items: list[tuple[int, BiblioRecord, bool]] = []

        try:
            raw_bytes = path.read_bytes()
            for idx, raw_rec in enumerate(iter_raw_iso2709_records(raw_bytes), start=1):
                total_records += 1
                try:
                    parsed = parse_marc_record_bytes(raw_rec)
                    biblio = extract_biblio_record(parsed)
                    biblio_id, is_inserted = self._mysql.upsert_biblio(biblio)
                    if is_inserted:
                        inserted_count += 1
                    else:
                        updated_count += 1
                    upserted_items.append((biblio_id, biblio, is_inserted))
                except Exception as rec_exc:
                    failed_count += 1
                    error_details.append({"record_index": idx, "error": str(rec_exc)})
                    logger.warning("Failed to import MARC record #%d: %s", idx, rec_exc)

            # Batch-embed and upsert into Qdrant `books_vectors`
            vectors_upserted = 0
            new_arrivals: list[tuple[int, BiblioRecord, list[float]]] = []
            batch_size = max(1, self._settings.embedding_batch_size)

            for start in range(0, len(upserted_items), batch_size):
                batch = upserted_items[start : start + batch_size]
                docs = [_embedding_document_text(item[1]) for item in batch]
                embeddings = self._embedder.embed_texts(docs)

                points: list[VectorPoint] = []
                for (biblio_id, biblio, is_inserted), vec in zip(batch, embeddings):
                    point_id = deterministic_book_point_id(biblio_id)
                    points.append(
                        VectorPoint(
                            point_id=point_id,
                            vector=vec,
                            payload={
                                "biblio_id": biblio_id,
                                "control_number": biblio.control_number,
                                "isbn": biblio.isbn,
                                "title": biblio.title,
                                "author": biblio.author,
                                "pub_year": biblio.pub_year,
                                "language": biblio.language,
                                "subjects": biblio.subjects,
                                "call_number": biblio.call_number,
                            },
                        )
                    )
                    if is_inserted:
                        new_arrivals.append((biblio_id, biblio, vec))

                vectors_upserted += self._vectors.upsert_book_vectors(points)
                for (biblio_id, _, _), point in zip(batch, points):
                    self._mysql.update_biblio_qdrant_point_id(biblio_id, point.point_id)

            # Match newly inserted biblios against user_interests -> notifications
            notifications_created = self._match_new_arrivals(new_arrivals)

            final_status = "failed" if (total_records > 0 and failed_count == total_records) else "completed"
            if job_id is not None:
                self._mysql.update_marc_import_job(
                    job_id,
                    status=final_status,
                    total_records=total_records,
                    inserted_count=inserted_count,
                    updated_count=updated_count,
                    failed_count=failed_count,
                    error_details=error_details if error_details else None,
                    finished_at=datetime.now(timezone.utc),
                )

            return MarcImportResult(
                job_id=job_id,
                status=final_status,
                total_records=total_records,
                inserted_count=inserted_count,
                updated_count=updated_count,
                failed_count=failed_count,
                vectors_upserted=vectors_upserted,
                notifications_created=notifications_created,
                error_details=error_details,
            )
        except Exception as exc:
            error_details.append({"record_index": total_records, "error": str(exc)})
            if job_id is not None:
                self._mysql.update_marc_import_job(
                    job_id,
                    status="failed",
                    total_records=total_records,
                    inserted_count=inserted_count,
                    updated_count=updated_count,
                    failed_count=failed_count + 1,
                    error_details=error_details,
                    finished_at=datetime.now(timezone.utc),
                )
            raise

    def _match_new_arrivals(
        self,
        new_arrivals: list[tuple[int, BiblioRecord, list[float]]],
    ) -> int:
        """Match newly imported books against opted-in user_interests and insert notifications."""
        if not new_arrivals:
            return 0

        interests = self._mysql.fetch_notifiable_user_interests()
        if not interests:
            return 0

        unique_keywords = sorted({str(row["keyword"]).strip() for row in interests if row.get("keyword")})
        if not unique_keywords:
            return 0

        kw_vectors = dict(zip(unique_keywords, self._embedder.embed_texts(unique_keywords)))
        threshold = self._settings.new_arrival_similarity_threshold
        created = 0

        for biblio_id, biblio, book_vec in new_arrivals:
            searchable_lower = f"{biblio.title} {biblio.subtitle or ''} {' '.join(biblio.subjects)} {biblio.abstract or ''}".lower()
            notified_users: set[int] = set()

            # Check persisted vectors in Qdrant `interests_vectors` collection first
            vector_interest_scores: dict[int, float] = {}
            try:
                iv_hits = self._vectors.search_collection(
                    self._vectors.interests_collection,
                    query_vector=book_vec,
                    limit=50,
                    score_threshold=threshold,
                )
                for hit in iv_hits:
                    raw_iid = hit.payload.get("interest_id")
                    if raw_iid is not None:
                        vector_interest_scores[int(raw_iid)] = float(hit.score)
            except Exception as exc:
                logger.debug("interests_vectors lookup skipped during new-arrival match: %s", exc)

            for row in interests:
                user_id = int(row["user_id"])
                if user_id in notified_users:
                    continue
                keyword = str(row["keyword"]).strip()
                if not keyword:
                    continue

                interest_id = int(row["id"]) if row.get("id") is not None else -1
                if interest_id in vector_interest_scores:
                    sim = vector_interest_scores[interest_id]
                else:
                    kw_vec = kw_vectors.get(keyword)
                    sim = _cosine_similarity(book_vec, kw_vec) if kw_vec else 0.0
                lexical_hit = keyword.lower() in searchable_lower

                if sim >= threshold or lexical_hit:
                    effective_score = max(sim, 0.85) if lexical_hit else sim
                    self._mysql.insert_notification(
                        user_id=user_id,
                        biblio_id=biblio_id,
                        matched_keyword=keyword,
                        similarity_score=effective_score,
                        title=f"หนังสือใหม่ตรงกับความสนใจ: {biblio.title}",
                        message=(
                            f"ห้องสมุดเพิ่งนำเข้า \"{biblio.title}\""
                            + (f" โดย {biblio.author}" if biblio.author else "")
                            + f" ซึ่งตรงกับหัวข้อที่คุณสนใจ ({keyword})"
                        ),
                    )
                    notified_users.add(user_id)
                    created += 1

        return created
