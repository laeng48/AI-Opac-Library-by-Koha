"""Thai & English NLP normalization and word tokenization for MySQL FULLTEXT indexing."""

from __future__ import annotations

import os
import re
import unicodedata
from pathlib import Path
from typing import Iterable, Optional

os.environ.setdefault(
    "PYTHAINLP_DATA_DIR",
    str(Path(__file__).resolve().parents[2] / "data" / "pythainlp"),
)

try:
    from pythainlp.corpus import thai_stopwords as _pythai_stopwords
    from pythainlp.tokenize import word_tokenize as _pythai_word_tokenize
    from pythainlp.util import normalize as _pythai_normalize

    _PYTHAINLP_AVAILABLE = True
except Exception:  # pragma: no cover - fallback when pythainlp is unavailable in local dev
    _pythai_stopwords = None
    _pythai_word_tokenize = None
    _pythai_normalize = None
    _PYTHAINLP_AVAILABLE = False

_ZERO_WIDTH_RE = re.compile(r"[\u200b-\u200f\ufeff]")
_WHITESPACE_RE = re.compile(r"\s+")
_PUNCT_TRIM_RE = re.compile(r"^[!\"#$%&'()*+,\-./:;<=>?@\[\\\]^_`{|}~“”‘’…—–\s]+|[!\"#$%&'()*+,\-./:;<=>?@\[\\\]^_`{|}~“”‘’…—–\s]+$")
_MIXED_SEGMENT_RE = re.compile(
    r"[\u0E00-\u0E7F]+|[A-Za-z0-9]+(?:[._-][A-Za-z0-9]+)*",
    re.UNICODE,
)

# Core Thai academic/library vocabulary for deterministic maximal-matching fallback
# when pythainlp wheels are unavailable (PyThaiNLP newmm is always used when installed).
_FALLBACK_THAI_DICT: frozenset[str] = frozenset(
    {
        "ปัญญาประดิษฐ์",
        "ปัญญา",
        "ประดิษฐ์",
        "การเรียนรู้ของเครื่อง",
        "การเรียนรู้",
        "เรียนรู้",
        "เครื่อง",
        "ข้อมูล",
        "ฐานข้อมูล",
        "วิทยาศาสตร์ข้อมูล",
        "วิทยาศาสตร์",
        "คอมพิวเตอร์",
        "วิทยาการคอมพิวเตอร์",
        "วิทยาการ",
        "ระบบ",
        "ห้องสมุด",
        "ดิจิทัล",
        "อัจฉริยะ",
        "สารสนเทศ",
        "เทคโนโลยี",
        "การจัดการ",
        "จัดการ",
        "เครือข่าย",
        "ความมั่นคง",
        "ปลอดภัย",
        "ไซเบอร์",
        "โปรแกรม",
        "ภาษา",
        "ไพธอน",
        "พัฒนา",
        "เว็บ",
        "แอปพลิเคชัน",
        "วิศวกรรม",
        "ซอฟต์แวร์",
        "โครงสร้างข้อมูล",
        "อัลกอริทึม",
        "การวิจัย",
        "วิจัย",
        "สถิติ",
        "คณิตศาสตร์",
        "เศรษฐศาสตร์",
        "บริหารธุรกิจ",
        "การตลาด",
        "บัญชี",
        "กฎหมาย",
        "แพทยศาสตร์",
        "พยาบาล",
        "สาธารณสุข",
        "การศึกษา",
        "ศึกษา",
        "ประวัติศาสตร์",
        "วรรณกรรม",
        "ภาษาไทย",
        "ภาษาอังกฤษ",
        "หนังสือ",
        "คู่มือ",
        "พื้นฐาน",
        "ประยุกต์",
        "เบื้องต้น",
        "สำหรับ",
        "และ",
        "ของ",
        "ใน",
        "การ",
        "ความ",
        "สมัยใหม่",
        "ยุคใหม่",
        "มหาวิทยาลัย",
        "นักศึกษา",
        "การวิเคราะห์",
        "วิเคราะห์",
        "ออกแบบ",
        "สถาปัตยกรรม",
        "ระบบปฏิบัติการ",
        "ประมวลผล",
        "ธรรมชาติ",
        "ข้อความ",
        "สืบค้น",
        "แนะนำ",
    }
)


def nlp_engine_name() -> str:
    """Return active Thai tokenization engine identifier."""
    return "pythainlp:newmm" if _PYTHAINLP_AVAILABLE else "fallback:maximal-matching"


def normalize_text(text: str) -> str:
    """Normalize Thai vowels/tone marks and Unicode NFC whitespace."""
    if not text:
        return ""
    cleaned = _ZERO_WIDTH_RE.sub("", text)
    cleaned = unicodedata.normalize("NFC", cleaned)
    if _PYTHAINLP_AVAILABLE and _pythai_normalize is not None:
        cleaned = _pythai_normalize(cleaned)
    cleaned = _WHITESPACE_RE.sub(" ", cleaned).strip()
    return cleaned


def _fallback_thai_mm_tokenize(thai_chunk: str) -> list[str]:
    """Deterministic greedy maximal-matching tokenizer for Thai strings."""
    tokens: list[str] = []
    n = len(thai_chunk)
    max_len = max((len(w) for w in _FALLBACK_THAI_DICT), default=1)
    i = 0
    unknown_buf: list[str] = []

    def _flush_unknown() -> None:
        if unknown_buf:
            tokens.append("".join(unknown_buf))
            unknown_buf.clear()

    while i < n:
        matched: Optional[str] = None
        end_limit = min(n, i + max_len)
        for end in range(end_limit, i, -1):
            candidate = thai_chunk[i:end]
            if candidate in _FALLBACK_THAI_DICT:
                matched = candidate
                break
        if matched is not None:
            _flush_unknown()
            tokens.append(matched)
            i += len(matched)
        else:
            unknown_buf.append(thai_chunk[i])
            i += 1
    _flush_unknown()
    return tokens


def tokenize_terms(text: str, remove_stopwords: bool = False) -> list[str]:
    """Tokenize mixed Thai + English text into clean searchable tokens."""
    normalized = normalize_text(text)
    if not normalized:
        return []

    raw_tokens: list[str]
    if _PYTHAINLP_AVAILABLE and _pythai_word_tokenize is not None:
        raw_tokens = _pythai_word_tokenize(normalized, engine="newmm", keep_whitespace=False)
    else:
        raw_tokens = []
        for match in _MIXED_SEGMENT_RE.finditer(normalized):
            seg = match.group(0)
            if "\u0e00" <= seg[0] <= "\u0e7f":
                raw_tokens.extend(_fallback_thai_mm_tokenize(seg))
            else:
                raw_tokens.append(seg)

    stopwords = _pythai_stopwords() if (remove_stopwords and _pythai_stopwords is not None) else set()
    cleaned_tokens: list[str] = []
    for tok in raw_tokens:
        t = _PUNCT_TRIM_RE.sub("", tok.strip())
        if not t:
            continue
        if remove_stopwords and t.lower() in stopwords:
            continue
        cleaned_tokens.append(t)
    return cleaned_tokens


def tokenize_searchable_text(text: str, remove_stopwords: bool = False) -> str:
    """Return space-delimited Thai+English tokens for MySQL FULLTEXT indexing."""
    return " ".join(tokenize_terms(text, remove_stopwords=remove_stopwords))


def build_searchable_text(
    *,
    title: str,
    subtitle: Optional[str] = None,
    author: Optional[str] = None,
    additional_authors: Iterable[str] = (),
    subjects: Iterable[str] = (),
    abstract: Optional[str] = None,
    publisher: Optional[str] = None,
    isbn: Optional[str] = None,
    call_number: Optional[str] = None,
) -> str:
    """Assemble and tokenize all searchable bibliographic fields for MySQL FULLTEXT."""
    parts: list[str] = [title]
    for value in (subtitle, author, publisher, abstract, isbn, call_number):
        if value:
            parts.append(value)
    parts.extend(a for a in additional_authors if a)
    parts.extend(s for s in subjects if s)
    combined = " ".join(parts)
    return tokenize_searchable_text(combined, remove_stopwords=False)
