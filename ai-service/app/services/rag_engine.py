"""Strict Database-Only RAG Chat Engine with SSE Streaming and Anti-Hallucination Guardrail."""

from __future__ import annotations

import json
import logging
import re
from typing import Any, AsyncIterator, Optional

import httpx
from pydantic import BaseModel, Field

from app.core.config import Settings
from app.db.mysql_client import MySQLClient
from app.db.qdrant_client import VectorStoreClient
from app.ml.embedder import TextEmbedder
from app.ml.thai_nlp import tokenize_searchable_text

logger = logging.getLogger(__name__)

_CITATION_RE = re.compile(r"\[biblio_id:(\d+)\]")


class ChatMessage(BaseModel):
    """Single conversational turn from client chat history."""

    role: str = Field(..., pattern="^(user|assistant)$")
    content: str = Field(..., min_length=1, max_length=4000)


class RagChatRequest(BaseModel):
    """Input payload for POST /internal/chat/rag."""

    query: str = Field(..., min_length=1, max_length=2000)
    user_id: Optional[int] = Field(default=None, ge=1)
    history: list[ChatMessage] = Field(default_factory=list)
    max_context_books: Optional[int] = Field(default=None, ge=1, le=20)


def format_sse_event(event_name: str, data: Any) -> str:
    """Serialize a Server-Sent Event frame."""
    payload = json.dumps(data, ensure_ascii=False)
    return f"event: {event_name}\ndata: {payload}\n\n"


def sanitize_and_verify_citations(text: str, valid_biblio_ids: set[int]) -> tuple[str, list[int]]:
    """Strip any hallucinated [biblio_id:N] citations not present in MySQL context.

    Returns:
        (sanitized_text, ordered_unique_verified_biblio_ids)
    """
    verified_ids: list[int] = []
    seen: set[int] = set()

    def _replace(match: re.Match[str]) -> str:
        bid = int(match.group(1))
        if bid in valid_biblio_ids:
            if bid not in seen:
                seen.add(bid)
                verified_ids.append(bid)
            return match.group(0)
        return ""

    cleaned = _CITATION_RE.sub(_replace, text)
    cleaned = re.sub(r"[ \t]{2,}", " ", cleaned)
    return cleaned, verified_ids


def _format_book_card(row: dict[str, Any]) -> dict[str, Any]:
    bid = int(row["id"])
    return {
        "id": bid,
        "biblio_id": bid,
        "control_number": row.get("control_number"),
        "title": row.get("title") or "",
        "subtitle": row.get("subtitle"),
        "author": row.get("author"),
        "call_number": row.get("call_number"),
        "pub_year": row.get("pub_year"),
        "isbn": row.get("isbn"),
        "language": row.get("language"),
        "subjects": row.get("subjects") or [],
        "url": f"/books/{bid}",
    }


def _build_strict_system_prompt(books: list[dict[str, Any]]) -> str:
    lines = [
        "คุณคือผู้ช่วยบรรณารักษ์ห้องสมุด (Strict Database-Only RAG)",
        "กฎ: 1) แนะนำเฉพาะหนังสือในรายการด้านล่าง ห้ามแต่งชื่อเรื่อง/ผู้แต่ง/เลขเรียกเอง "
        "2) แนบอ้างอิง [biblio_id:ID] ทุกเล่มที่พูดถึง "
        "3) ตอบภาษาเดียวกับผู้ใช้ให้สั้นกระชับ ชัดเจน (แนะนำ 1-3 เล่มที่ตรงที่สุด พร้อมเลขเรียกและเหตุผลสั้นๆ เล่มละ 1 บรรทัด)",
        "",
        "หนังสือจากฐานข้อมูลห้องสมุด:",
    ]
    for idx, b in enumerate(books, start=1):
        subjects = ", ".join(b.get("subjects") or [])[:80]
        abstract = (b.get("abstract") or "")[:100]
        lines.append(
            f"{idx}. [biblio_id:{b['id']}] {b.get('title') or ''}"
            + (f" — {b['subtitle']}" if b.get("subtitle") else "")
            + (f" | ผู้แต่ง: {b['author']}" if b.get("author") else "")
            + (f" | ปี: {b['pub_year']}" if b.get("pub_year") else "")
            + (f" | เลขเรียก: {b['call_number']}" if b.get("call_number") else "")
            + (f" | หัวเรื่อง: {subjects}" if subjects else "")
            + (f" | ย่อ: {abstract}" if abstract else "")
        )
    return "\n".join(lines)


def _build_grounded_fallback_summary(query: str, books: list[dict[str, Any]]) -> str:
    """Deterministic grounded catalog summary used when external LLM API is unreachable."""
    lines = [
        f"พบหนังสือที่เกี่ยวข้องในฐานข้อมูลห้องสมุดสำหรับคำถาม \"{query}\" จำนวน {len(books)} รายการ "
        "(ระบบสรุปด้วย LLM ภายนอกไม่พร้อมใช้งานชั่วคราว จึงแสดงรายการอ้างอิงตรงจากฐานข้อมูลห้องสมุด):",
        "",
    ]
    for idx, b in enumerate(books, start=1):
        parts = [f"{idx}. **{b.get('title') or ''}** [biblio_id:{b['id']}]"]
        if b.get("author"):
            parts.append(f"โดย {b['author']}")
        if b.get("pub_year"):
            parts.append(f"({b['pub_year']})")
        if b.get("call_number"):
            parts.append(f"— เลขเรียกหนังสือ: {b['call_number']}")
        lines.append(" ".join(parts))
    return "\n".join(lines)


_RAG_FILLER_WORDS = {
    "แนะนำ", "หนังสือ", "เกี่ยวกับ", "เรื่อง", "หน่อย", "ช่วยหา", "ช่วย", "หา", "ค้นหา",
    "มี", "ไหม", "มั้ย", "ครับ", "ค่ะ", "คะ", "จ้า", "อยากอ่าน", "อยากได้", "อยาก",
    "ขอ", "เล่ม", "เล่มไหน", "ดี", "บ้าง", "ที่", "ของ", "ใน", "ห้องสมุด", "ให้", "ด้วย",
    "recommend", "book", "books", "about", "please", "find", "search", "any", "the", "for", "me",
}


def _extract_rag_keywords(query: str) -> tuple[str, list[str]]:
    """Extract core topic terms from a natural-language Thai/English chat question."""
    tokenized = tokenize_searchable_text(query, remove_stopwords=False)
    # Also preserve technical tokens with symbols (e.g. C#, C++, .NET) that punctuation-trimming may strip
    symbol_tokens = [tok.strip(".,!?;:\"'()[]") for tok in query.split() if any(ch in tok for ch in ("#", "+"))]
    raw_tokens = symbol_tokens + [t.strip() for t in tokenized.split() if t.strip()]
    core_tokens: list[str] = []
    seen: set[str] = set()
    for tok in raw_tokens:
        tl = tok.lower()
        if tl in _RAG_FILLER_WORDS or len(tl) < 2:
            continue
        if tl not in seen:
            seen.add(tl)
            core_tokens.append(tok)
    if not core_tokens:
        core_tokens = [t for t in raw_tokens if len(t) >= 2] or ([query.strip()] if query.strip() else [])
    return " ".join(core_tokens), core_tokens


class StrictRagEngine:
    """Strict database-grounded RAG chat engine streaming SSE events."""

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

    def retrieve_grounded_books(self, query: str, max_books: int) -> list[dict[str, Any]]:
        """Retrieve up to max_books verified rows from MySQL `biblios` prioritizing exact MySQL hits + semantic RRF."""
        raw_q = query.strip()
        if not raw_q:
            return []

        core_query, core_terms = _extract_rag_keywords(raw_q)
        kw_scores: dict[int, float] = {}
        sem_scores: dict[int, float] = {}
        candidate_order: list[int] = []
        seen: set[int] = set()

        # 1. PRIORITY: Keyword retrieval from MySQL (try both raw title query and filler-stripped topic query)
        search_queries = [raw_q]
        if core_query and core_query.lower() != raw_q.lower():
            search_queries.append(core_query)

        for sq in search_queries:
            try:
                kw_rows = self._mysql.search_biblios_keyword(sq, limit=max(max_books * 3, 15))
                for rank, row in enumerate(kw_rows, start=1):
                    bid = int(row["id"])
                    score = float(row.get("keyword_score") or 1.0)
                    # Blend direct MySQL field score with rank bonus
                    combined_kw = score + (10.0 / (rank + 2.0))
                    if bid not in kw_scores or combined_kw > kw_scores[bid]:
                        kw_scores[bid] = combined_kw
                    if bid not in seen:
                        seen.add(bid)
                        candidate_order.append(bid)
            except Exception as exc:
                logger.warning("RAG keyword retrieval failed for %r: %s", sq, exc)

        # 2. Semantic retrieval from Qdrant / local vector store (augmented, never displacing exact MySQL matches)
        sem_query = core_query or raw_q
        query_vec = self._embedder.embed_query(sem_query)
        sem_hits = self._vectors.search_books(query_vec, limit=max(max_books * 3, 15))
        min_sem_threshold = 0.25 if kw_scores else 0.15
        for hit in sem_hits:
            raw_bid = hit.payload.get("biblio_id")
            if raw_bid is None:
                continue
            bid = int(raw_bid)
            h_score = float(hit.score)
            if h_score < min_sem_threshold and bid not in kw_scores:
                continue
            if bid not in sem_scores or h_score > sem_scores[bid]:
                sem_scores[bid] = h_score
            if bid not in seen:
                seen.add(bid)
                candidate_order.append(bid)

        if not candidate_order:
            return []

        # 3. Verify every candidate strictly against MySQL `biblios` (anti-hallucination anchor)
        db_rows = self._mysql.fetch_biblios_by_ids(candidate_order)
        if not db_rows:
            return []

        # 4. Score and rank verified MySQL rows so exact title/subject/author matches ALWAYS come first
        raw_q_l = raw_q.lower()
        core_l = core_query.lower()
        terms_l = [t.lower() for t in core_terms if len(t) >= 2]

        scored_rows: list[tuple[float, dict[str, Any]]] = []
        for bid, row in db_rows.items():
            title_l = str(row.get("title") or "").lower()
            subtitle_l = str(row.get("subtitle") or "").lower()
            author_l = str(row.get("author") or "").lower()
            call_l = str(row.get("call_number") or "").lower()
            subj_raw = row.get("subjects") or []
            subj_l = " ".join(str(s) for s in subj_raw).lower() if isinstance(subj_raw, list) else str(subj_raw).lower()
            abs_l = str(row.get("abstract") or "").lower()
            haystack = f"{title_l} {subtitle_l} {author_l} {call_l} {subj_l} {abs_l}"

            score = kw_scores.get(bid, 0.0) + sem_scores.get(bid, 0.0) * 15.0
            if raw_q_l in title_l or (core_l and core_l in title_l):
                score += 80.0
            if raw_q_l in author_l or (core_l and core_l in author_l):
                score += 45.0
            if raw_q_l in subj_l or (core_l and core_l in subj_l):
                score += 40.0
            if terms_l:
                matched = sum(1 for t in terms_l if t in haystack)
                title_matched = sum(1 for t in terms_l if t in title_l)
                score += (matched / len(terms_l)) * 35.0 + (title_matched / len(terms_l)) * 30.0

            scored_rows.append((score, row))

        scored_rows.sort(key=lambda pair: pair[0], reverse=True)
        return [row for _, row in scored_rows[:max_books]]

    async def _stream_llm_tokens(
        self,
        *,
        system_prompt: str,
        history: list[ChatMessage],
        query: str,
    ) -> AsyncIterator[str]:
        """Stream assistant token deltas from an OpenAI-compatible Chat Completions endpoint."""
        base_url = self._settings.llm_base_url.strip().rstrip("/")
        if not base_url:
            raise RuntimeError("LLM_BASE_URL is not configured")

        url = f"{base_url}/chat/completions"
        headers: dict[str, str] = {"Content-Type": "application/json"}
        if self._settings.llm_api_key:
            headers["Authorization"] = f"Bearer {self._settings.llm_api_key}"

        messages: list[dict[str, str]] = [{"role": "system", "content": system_prompt}]
        max_hist = self._settings.rag_max_history_turns
        if max_hist > 0 and history:
            for turn in history[-max_hist:]:
                messages.append({"role": turn.role, "content": turn.content[:300]})
        messages.append({"role": "user", "content": query})

        payload = {
            "model": self._settings.llm_model,
            "messages": messages,
            "temperature": 0.2,
            "max_tokens": self._settings.llm_max_tokens,
            "stream": True,
        }

        async with httpx.AsyncClient(timeout=httpx.Timeout(60.0, connect=5.0)) as client:
            async with client.stream("POST", url, headers=headers, json=payload) as resp:
                resp.raise_for_status()
                async for line in resp.aiter_lines():
                    if not line or not line.startswith("data:"):
                        continue
                    data_str = line[5:].strip()
                    if data_str == "[DONE]":
                        break
                    try:
                        chunk = json.loads(data_str)
                    except json.JSONDecodeError:
                        continue
                    choices = chunk.get("choices") or []
                    if not choices:
                        continue
                    delta = choices[0].get("delta") or {}
                    content = delta.get("content")
                    if content:
                        yield str(content)

    async def stream_chat(self, request: RagChatRequest) -> AsyncIterator[str]:
        """Stream SSE events (`books`, `token`, `done`, `error`) strictly grounded in MySQL `biblios`."""
        max_books = min(
            request.max_context_books or self._settings.rag_max_context_books,
            self._settings.rag_max_context_books,
        )

        try:
            grounded_books = self.retrieve_grounded_books(request.query, max_books=max_books)
        except Exception as exc:
            logger.exception("Strict RAG retrieval failed: %s", exc)
            yield format_sse_event("error", {"code": "RETRIEVAL_ERROR", "message": "Unable to query library catalog."})
            return

        book_cards = [_format_book_card(b) for b in grounded_books]
        valid_ids = {int(b["id"]) for b in grounded_books}

        # Always emit verified grounded books first
        yield format_sse_event("books", {"books": book_cards, "grounding_mode": "strict_database_only"})

        # Zero-match guardrail: NEVER call LLM to invent books when MySQL has 0 matches
        if not grounded_books:
            no_match_text = (
                "ไม่พบรายการหนังสือที่ตรงกับคำถามของคุณในฐานข้อมูลห้องสมุดขณะนี้ "
                "(No matching books were found in the library catalog for your query. "
                "Please try broader keywords, author names, or subjects.)"
            )
            yield format_sse_event("token", {"delta": no_match_text})
            yield format_sse_event(
                "done",
                {
                    "response_text": no_match_text,
                    "cited_biblio_ids": [],
                    "grounded_books": [],
                    "llm_used": False,
                    "grounding_mode": "strict_database_only",
                },
            )
            return

        system_prompt = _build_strict_system_prompt(grounded_books)
        raw_parts: list[str] = []
        pending_bracket = ""
        llm_used = False

        try:
            async for delta in self._stream_llm_tokens(
                system_prompt=system_prompt,
                history=request.history,
                query=request.query,
            ):
                llm_used = True
                combined = pending_bracket + delta
                pending_bracket = ""

                # Hold back incomplete `[biblio_id:...` suffix until closing `]` arrives
                open_idx = combined.rfind("[")
                if open_idx != -1 and "]" not in combined[open_idx:]:
                    pending_bracket = combined[open_idx:]
                    emit_part = combined[:open_idx]
                else:
                    emit_part = combined

                if emit_part:
                    safe_part, _ = sanitize_and_verify_citations(emit_part, valid_ids)
                    raw_parts.append(safe_part)
                    if safe_part:
                        yield format_sse_event("token", {"delta": safe_part})

            if pending_bracket:
                safe_tail, _ = sanitize_and_verify_citations(pending_bracket, valid_ids)
                raw_parts.append(safe_tail)
                if safe_tail:
                    yield format_sse_event("token", {"delta": safe_tail})

            full_text, cited_ids = sanitize_and_verify_citations("".join(raw_parts), valid_ids)
        except Exception as exc:
            logger.warning("LLM streaming unavailable (%s); emitting grounded catalog fallback.", exc)
            fallback_text = _build_grounded_fallback_summary(request.query, grounded_books)
            full_text, cited_ids = sanitize_and_verify_citations(fallback_text, valid_ids)
            llm_used = False
            yield format_sse_event("token", {"delta": full_text})

        yield format_sse_event(
            "done",
            {
                "response_text": full_text,
                "cited_biblio_ids": cited_ids,
                "grounded_books": book_cards,
                "llm_used": llm_used,
                "grounding_mode": "strict_database_only",
            },
        )
