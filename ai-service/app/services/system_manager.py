"""System & Ollama Model Management Service for Admin Operations (/admin/system).

Provides:
- Ollama version & latest GitHub release check (cached)
- Installed Ollama models listing, background pull/update with progress tracking, hot model switching, and deletion
- Strictly whitelisted systemd service status inspection and delayed background restart/reload
- Structured JSONL audit logging
"""

from __future__ import annotations

import json
import logging
import platform
import re
import shutil
import subprocess
import threading
import time
import uuid
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Literal, Optional
from urllib.parse import urlparse

import httpx
from pydantic import BaseModel, Field

from app.core.config import Settings
from app.db.mysql_client import MySQLClient
from app.db.qdrant_client import VectorStoreClient

logger = logging.getLogger(__name__)

_MODEL_NAME_RE = re.compile(r"^[a-zA-Z0-9][a-zA-Z0-9._:/-]{0,127}$")
_GITHUB_OLLAMA_LATEST_URL = "https://api.github.com/repos/ollama/ollama/releases/latest"

# Immutable service whitelist — prevents arbitrary service or command execution.
WHITELISTED_SERVICES: dict[str, dict[str, Any]] = {
    "opac-ai": {
        "label": "Python AI Microservice (FastAPI)",
        "unit": "opac-ai.service",
        "default_action": "restart",
        "allowed_actions": ("restart",),
        "description": "บริการ Hybrid Search, MARC ETL, LightGBM Re-ranker และ Strict RAG",
    },
    "ollama": {
        "label": "Ollama LLM Server",
        "unit": "ollama.service",
        "default_action": "restart",
        "allowed_actions": ("restart",),
        "description": "เซิร์ฟเวอร์ประมวลผลโมเดลภาษา (LLM) สำหรับแชท AI OPAC",
    },
    "qdrant": {
        "label": "Qdrant Vector Database",
        "unit": "qdrant.service",
        "default_action": "restart",
        "allowed_actions": ("restart",),
        "description": "ฐานข้อมูลเวกเตอร์ 1024-dim สำหรับค้นหาเชิงความหมาย",
    },
    "php-fpm": {
        "label": "PHP 8.2-FPM",
        "unit": "php8.2-fpm.service",
        "default_action": "reload",
        "allowed_actions": ("reload", "restart"),
        "description": "ตัวประมวลผลเว็บ PHP 8.2 (แนะนำใช้ reload เพื่อไม่ให้ผู้ใช้หลุด)",
    },
    "nginx": {
        "label": "Nginx Web Server",
        "unit": "nginx.service",
        "default_action": "reload",
        "allowed_actions": ("reload", "restart"),
        "description": "Reverse Proxy & HTTPS Web Server",
    },
    "apache2": {
        "label": "Apache 2.4 Web Server",
        "unit": "apache2.service",
        "default_action": "reload",
        "allowed_actions": ("reload", "restart"),
        "description": "Apache HTTP Server (กรณีติดตั้งแบบ Apache)",
    },
    "mysql": {
        "label": "MySQL 8.0 Database",
        "unit": "mysql.service",
        "default_action": "restart",
        "allowed_actions": ("restart",),
        "description": "ฐานข้อมูลหลักของระบบ OPAC (ควรรีสตาร์ตเฉพาะเมื่อจำเป็น)",
    },
}


class OllamaPullRequest(BaseModel):
    model: str = Field(..., min_length=1, max_length=128)
    initiated_by: str = Field(default="admin", max_length=128)


class OllamaSwitchRequest(BaseModel):
    model: str = Field(..., min_length=1, max_length=128)
    persist_env: bool = Field(default=True)
    initiated_by: str = Field(default="admin", max_length=128)


class OllamaDeleteRequest(BaseModel):
    model: str = Field(..., min_length=1, max_length=128)
    initiated_by: str = Field(default="admin", max_length=128)


class ServiceActionRequest(BaseModel):
    service: str = Field(..., min_length=1, max_length=64)
    action: Literal["restart", "reload"] = Field(default="restart")
    initiated_by: str = Field(default="admin", max_length=128)


def _utc_now_iso() -> str:
    return datetime.now(timezone.utc).isoformat()


def _parse_version_tuple(version_str: str) -> tuple[int, ...]:
    cleaned = version_str.strip().lstrip("vV")
    parts: list[int] = []
    for piece in re.split(r"[.\-+]", cleaned):
        if piece.isdigit():
            parts.append(int(piece))
        else:
            break
    return tuple(parts)


def derive_ollama_base_url(llm_base_url: str) -> str:
    """Derive Ollama native API base URL (without /v1) from LLM_BASE_URL."""
    raw = (llm_base_url or "http://127.0.0.1:11434/v1").strip().rstrip("/")
    if raw.endswith("/v1"):
        raw = raw[:-3].rstrip("/")
    parsed = urlparse(raw)
    if parsed.scheme in {"http", "https"} and parsed.netloc:
        return f"{parsed.scheme}://{parsed.netloc}"
    return "http://127.0.0.1:11434"


class SystemManagerService:
    """Manages Ollama model updates and whitelisted background service restarts."""

    def __init__(
        self,
        settings: Settings,
        mysql_client: Optional[MySQLClient] = None,
        vector_store: Optional[VectorStoreClient] = None,
        project_root: Optional[Path] = None,
    ) -> None:
        self._settings = settings
        self._mysql = mysql_client
        self._vectors = vector_store
        self._project_root = project_root or Path(__file__).resolve().parents[3]
        self._ollama_base_url = derive_ollama_base_url(settings.llm_base_url)

        self._lock = threading.Lock()
        self._pull_jobs: dict[str, dict[str, Any]] = {}
        self._active_pull_job_id: Optional[str] = None
        self._service_cooldowns: dict[str, float] = {}

        self._release_cache: Optional[dict[str, Any]] = None
        self._release_cache_ts: float = 0.0

        self._audit_path = Path(settings.reranker_model_dir).parent / "system_audit.jsonl"
        self._audit_path.parent.mkdir(parents=True, exist_ok=True)
        self._audit_memory: list[dict[str, Any]] = self._load_recent_audit(limit=30)

    def _is_linux_systemd(self) -> bool:
        return platform.system().lower() == "linux" and shutil.which("systemctl") is not None

    def _load_recent_audit(self, limit: int = 30) -> list[dict[str, Any]]:
        if not self._audit_path.is_file():
            return []
        try:
            lines = self._audit_path.read_text(encoding="utf-8").splitlines()
            entries: list[dict[str, Any]] = []
            for line in lines[-limit:]:
                line = line.strip()
                if not line:
                    continue
                try:
                    obj = json.loads(line)
                    if isinstance(obj, dict):
                        entries.append(obj)
                except json.JSONDecodeError:
                    continue
            return list(reversed(entries))
        except Exception as exc:
            logger.debug("Unable to read system audit log: %s", exc)
            return []

    def _record_audit(
        self,
        *,
        action: str,
        target: str,
        initiated_by: str,
        status: str,
        detail: str = "",
    ) -> dict[str, Any]:
        entry = {
            "timestamp": _utc_now_iso(),
            "action": action,
            "target": target,
            "initiated_by": initiated_by or "admin",
            "status": status,
            "detail": detail[:500],
        }
        with self._lock:
            self._audit_memory.insert(0, entry)
            self._audit_memory = self._audit_memory[:50]
        try:
            with self._audit_path.open("a", encoding="utf-8") as fh:
                fh.write(json.dumps(entry, ensure_ascii=False) + "\n")
        except Exception as exc:
            logger.debug("Unable to write system audit log: %s", exc)
        return entry

    def _fetch_latest_ollama_release(self, force_refresh: bool = False) -> dict[str, Any]:
        now = time.time()
        if not force_refresh and self._release_cache is not None and (now - self._release_cache_ts) < 900:
            return dict(self._release_cache)

        result: dict[str, Any] = {
            "latest_version": None,
            "release_url": "https://github.com/ollama/ollama/releases",
            "published_at": None,
            "checked_at": _utc_now_iso(),
            "error": None,
        }
        try:
            with httpx.Client(timeout=4.0, follow_redirects=True) as client:
                resp = client.get(
                    _GITHUB_OLLAMA_LATEST_URL,
                    headers={"Accept": "application/vnd.github+json", "User-Agent": "AI-OPAC-Admin/1.0"},
                )
            if resp.status_code == 200:
                data = resp.json()
                tag = str(data.get("tag_name") or "").strip()
                if tag:
                    result["latest_version"] = tag.lstrip("vV")
                if data.get("html_url"):
                    result["release_url"] = str(data["html_url"])
                result["published_at"] = data.get("published_at")
            else:
                result["error"] = f"GitHub API HTTP {resp.status_code}"
        except Exception as exc:
            result["error"] = str(exc)

        self._release_cache = result
        self._release_cache_ts = now
        return dict(result)

    def _query_ollama_overview(self, force_release_check: bool = False) -> dict[str, Any]:
        installed_version: Optional[str] = None
        reachable = False
        models: list[dict[str, Any]] = []
        error_msg: Optional[str] = None

        try:
            with httpx.Client(timeout=4.0) as client:
                ver_resp = client.get(f"{self._ollama_base_url}/api/version")
                if ver_resp.status_code == 200:
                    reachable = True
                    ver_data = ver_resp.json()
                    if isinstance(ver_data, dict) and ver_data.get("version"):
                        installed_version = str(ver_data["version"])

                tags_resp = client.get(f"{self._ollama_base_url}/api/tags")
                if tags_resp.status_code == 200:
                    reachable = True
                    tags_data = tags_resp.json()
                    raw_models = tags_data.get("models") if isinstance(tags_data, dict) else []
                    if isinstance(raw_models, list):
                        for m in raw_models:
                            if not isinstance(m, dict):
                                continue
                            details = m.get("details") if isinstance(m.get("details"), dict) else {}
                            name = str(m.get("name") or "")
                            models.append(
                                {
                                    "name": name,
                                    "size_bytes": int(m.get("size") or 0),
                                    "digest": str(m.get("digest") or "")[:16],
                                    "modified_at": m.get("modified_at"),
                                    "family": details.get("family"),
                                    "parameter_size": details.get("parameter_size"),
                                    "quantization_level": details.get("quantization_level"),
                                    "is_active": name == self._settings.llm_model,
                                }
                            )
        except Exception as exc:
            error_msg = str(exc)

        release_info = self._fetch_latest_ollama_release(force_refresh=force_release_check)
        latest_ver = release_info.get("latest_version")
        engine_update_available = False
        if installed_version and latest_ver:
            engine_update_available = _parse_version_tuple(latest_ver) > _parse_version_tuple(installed_version)

        return {
            "reachable": reachable,
            "base_url": self._ollama_base_url,
            "active_model": self._settings.llm_model,
            "installed_version": installed_version,
            "latest_version": latest_ver,
            "engine_update_available": engine_update_available,
            "release_url": release_info.get("release_url"),
            "release_published_at": release_info.get("published_at"),
            "release_check_error": release_info.get("error"),
            "models": models,
            "error": error_msg,
        }

    def list_services(self, ollama_reachable: Optional[bool] = None) -> list[dict[str, Any]]:
        is_systemd = self._is_linux_systemd()
        services_out: list[dict[str, Any]] = []

        for key, cfg in WHITELISTED_SERVICES.items():
            unit = str(cfg["unit"])
            status_str = "unknown"
            started_at: Optional[str] = None
            note: Optional[str] = None

            if is_systemd:
                try:
                    res = subprocess.run(
                        ["systemctl", "is-active", unit],
                        capture_output=True,
                        text=True,
                        timeout=3,
                        check=False,
                    )
                    raw_state = (res.stdout or res.stderr or "").strip()
                    if raw_state in {"active", "activating", "reloading", "inactive", "failed", "deactivating"}:
                        status_str = raw_state
                    elif raw_state:
                        status_str = "not-installed"
                    else:
                        status_str = "unknown"

                    if status_str == "active":
                        ts_res = subprocess.run(
                            ["systemctl", "show", "-p", "ActiveEnterTimestamp", "--value", unit],
                            capture_output=True,
                            text=True,
                            timeout=3,
                            check=False,
                        )
                        ts_val = (ts_res.stdout or "").strip()
                        if ts_val:
                            started_at = ts_val
                except Exception as exc:
                    status_str = "unknown"
                    note = str(exc)
            else:
                # Non-systemd fallback (Windows XAMPP / Docker container): live probe where available
                if key == "opac-ai":
                    status_str = "active"
                    note = "Running (current process)"
                elif key == "ollama":
                    status_str = "active" if ollama_reachable else "inactive"
                elif key == "qdrant" and self._vectors is not None:
                    v_health = self._vectors.health()
                    status_str = "active" if v_health.get("backend") == "qdrant" else "inactive"
                    if v_health.get("backend") != "qdrant":
                        note = f"Using {v_health.get('backend', 'faiss')} backend"
                elif key == "mysql" and self._mysql is not None:
                    status_str = "active" if self._mysql.ping() else "inactive"
                else:
                    status_str = "not-managed"
                    note = "ควบคุมได้บน Ubuntu Server (systemd)"

            services_out.append(
                {
                    "key": key,
                    "label": cfg["label"],
                    "unit": unit,
                    "description": cfg["description"],
                    "status": status_str,
                    "started_at": started_at,
                    "default_action": cfg["default_action"],
                    "allowed_actions": list(cfg["allowed_actions"]),
                    "control_supported": is_systemd and status_str != "not-installed",
                    "note": note,
                }
            )

        return services_out

    def get_status(self, force_release_check: bool = False) -> dict[str, Any]:
        ollama = self._query_ollama_overview(force_release_check=force_release_check)
        services = self.list_services(ollama_reachable=bool(ollama["reachable"]))
        with self._lock:
            active_pull = (
                dict(self._pull_jobs[self._active_pull_job_id])
                if self._active_pull_job_id and self._active_pull_job_id in self._pull_jobs
                else None
            )
            audit_logs = list(self._audit_memory[:20])

        return {
            "platform": {
                "os": platform.system(),
                "release": platform.release(),
                "systemd_available": self._is_linux_systemd(),
                "embedding_model": self._settings.embedding_model,
                "vector_backend": self._settings.vector_backend,
            },
            "ollama": ollama,
            "pull_job": active_pull,
            "services": services,
            "audit_logs": audit_logs,
        }

    def start_model_pull(self, payload: OllamaPullRequest) -> dict[str, Any]:
        model = payload.model.strip()
        if not _MODEL_NAME_RE.match(model):
            raise ValueError("Invalid Ollama model name format.")

        with self._lock:
            if self._active_pull_job_id and self._active_pull_job_id in self._pull_jobs:
                current = self._pull_jobs[self._active_pull_job_id]
                if current.get("status") in {"queued", "running"}:
                    raise RuntimeError(f"Another model pull is already running ({current.get('model')}).")

            job_id = str(uuid.uuid4())
            job: dict[str, Any] = {
                "job_id": job_id,
                "model": model,
                "initiated_by": payload.initiated_by,
                "status": "running",
                "message": "กำลังเชื่อมต่อ Ollama เพื่อตรวจสอบ/ดาวน์โหลดโมเดล...",
                "percent": 0,
                "completed_bytes": 0,
                "total_bytes": 0,
                "started_at": _utc_now_iso(),
                "finished_at": None,
                "error": None,
            }
            self._pull_jobs[job_id] = job
            self._active_pull_job_id = job_id

        self._record_audit(
            action="ollama_pull_start",
            target=model,
            initiated_by=payload.initiated_by,
            status="running",
            detail="Started background Ollama model pull/update",
        )

        thread = threading.Thread(
            target=self._run_ollama_pull_worker,
            args=(job_id, model, payload.initiated_by),
            daemon=True,
            name=f"ollama-pull-{job_id[:8]}",
        )
        thread.start()
        return dict(job)

    def _run_ollama_pull_worker(self, job_id: str, model: str, initiated_by: str) -> None:
        url = f"{self._ollama_base_url}/api/pull"
        try:
            with httpx.Client(timeout=httpx.Timeout(connect=10.0, read=1800.0, write=30.0, pool=10.0)) as client:
                with client.stream("POST", url, json={"name": model, "stream": True}) as resp:
                    if resp.status_code >= 400:
                        err_body = resp.read().decode("utf-8", errors="replace")[:300]
                        raise RuntimeError(f"Ollama returned HTTP {resp.status_code}: {err_body}")

                    for raw_line in resp.iter_lines():
                        if not raw_line:
                            continue
                        try:
                            chunk = json.loads(raw_line)
                        except json.JSONDecodeError:
                            continue
                        if not isinstance(chunk, dict):
                            continue
                        if chunk.get("error"):
                            raise RuntimeError(str(chunk["error"]))

                        msg = str(chunk.get("status") or "downloading")
                        total = int(chunk.get("total") or 0)
                        completed = int(chunk.get("completed") or 0)
                        with self._lock:
                            job = self._pull_jobs[job_id]
                            job["message"] = msg
                            if total > 0:
                                job["total_bytes"] = total
                                job["completed_bytes"] = completed
                                job["percent"] = min(100, int(round((completed / total) * 100)))
                            elif msg.lower() == "success":
                                job["percent"] = 100

            with self._lock:
                job = self._pull_jobs[job_id]
                job["status"] = "completed"
                job["percent"] = 100
                job["message"] = "อัปเดต/ดาวน์โหลดโมเดลเสร็จสมบูรณ์"
                job["finished_at"] = _utc_now_iso()

            self._record_audit(
                action="ollama_pull_complete",
                target=model,
                initiated_by=initiated_by,
                status="completed",
                detail="Ollama model pull/update succeeded",
            )
        except Exception as exc:
            logger.warning("Ollama pull failed for %s: %s", model, exc)
            with self._lock:
                job = self._pull_jobs[job_id]
                job["status"] = "failed"
                job["error"] = str(exc)
                job["message"] = f"เกิดข้อผิดพลาด: {exc}"
                job["finished_at"] = _utc_now_iso()

            self._record_audit(
                action="ollama_pull_failed",
                target=model,
                initiated_by=initiated_by,
                status="failed",
                detail=str(exc),
            )

    def get_pull_status(self, job_id: Optional[str] = None) -> dict[str, Any]:
        with self._lock:
            target_id = job_id or self._active_pull_job_id
            if target_id and target_id in self._pull_jobs:
                return dict(self._pull_jobs[target_id])
        return {"status": "idle", "job_id": None}

    def switch_active_model(self, payload: OllamaSwitchRequest) -> dict[str, Any]:
        model = payload.model.strip()
        if not _MODEL_NAME_RE.match(model):
            raise ValueError("Invalid Ollama model name format.")

        old_model = self._settings.llm_model
        self._settings.llm_model = model

        env_persisted = False
        env_error: Optional[str] = None
        if payload.persist_env:
            env_path = self._project_root / ".env"
            try:
                if env_path.is_file():
                    content = env_path.read_text(encoding="utf-8")
                    if re.search(r"^LLM_MODEL=.*$", content, flags=re.MULTILINE):
                        updated = re.sub(
                            r"^LLM_MODEL=.*$",
                            f"LLM_MODEL={model}",
                            content,
                            count=1,
                            flags=re.MULTILINE,
                        )
                    else:
                        updated = content.rstrip("\n") + f"\nLLM_MODEL={model}\n"
                    env_path.write_text(updated, encoding="utf-8")
                    env_persisted = True
            except Exception as exc:
                env_error = str(exc)

        self._record_audit(
            action="ollama_switch_model",
            target=model,
            initiated_by=payload.initiated_by,
            status="completed",
            detail=f"Switched LLM_MODEL from {old_model} to {model} (persisted={env_persisted})",
        )
        return {
            "previous_model": old_model,
            "active_model": model,
            "env_persisted": env_persisted,
            "env_error": env_error,
        }

    def delete_model(self, payload: OllamaDeleteRequest) -> dict[str, Any]:
        model = payload.model.strip()
        if not _MODEL_NAME_RE.match(model):
            raise ValueError("Invalid Ollama model name format.")
        if model == self._settings.llm_model:
            raise RuntimeError("ไม่สามารถลบโมเดลที่กำลังใช้งานอยู่ได้ กรุณาสลับไปใช้โมเดลอื่นก่อน")

        with httpx.Client(timeout=15.0) as client:
            resp = client.request("DELETE", f"{self._ollama_base_url}/api/delete", json={"name": model})
        if resp.status_code >= 400:
            raise RuntimeError(f"Ollama delete failed (HTTP {resp.status_code}): {resp.text[:200]}")

        self._record_audit(
            action="ollama_delete_model",
            target=model,
            initiated_by=payload.initiated_by,
            status="completed",
            detail="Deleted unused Ollama model",
        )
        return {"deleted_model": model, "status": "deleted"}

    def schedule_service_action(self, payload: ServiceActionRequest) -> dict[str, Any]:
        key = payload.service.strip().lower()
        if key not in WHITELISTED_SERVICES:
            raise ValueError(f"Service '{key}' is not in the allowed whitelist.")

        cfg = WHITELISTED_SERVICES[key]
        action = payload.action
        if action not in cfg["allowed_actions"]:
            raise ValueError(f"Action '{action}' is not permitted for service '{key}'.")

        if not self._is_linux_systemd():
            self._record_audit(
                action=f"service_{action}",
                target=key,
                initiated_by=payload.initiated_by,
                status="rejected",
                detail="systemd is not available on this OS/environment",
            )
            raise RuntimeError("การสั่งรีสตาร์ต Service ผ่านเว็บใช้งานได้บน Ubuntu/Linux Server ที่มี systemd เท่านั้น")

        now = time.time()
        with self._lock:
            last_ts = self._service_cooldowns.get(key, 0.0)
            if (now - last_ts) < 5.0:
                raise RuntimeError(f"กรุณารอสักครู่ก่อนสั่ง {action} บริการ {key} ซ้ำ")
            self._service_cooldowns[key] = now

        unit = str(cfg["unit"])
        self._record_audit(
            action=f"service_{action}",
            target=unit,
            initiated_by=payload.initiated_by,
            status="queued",
            detail=f"Scheduled background systemctl {action} {unit}",
        )

        # Delay execution by 1.2s so the HTTP response finishes cleanly even if restarting opac-ai itself.
        thread = threading.Thread(
            target=self._run_systemd_action_worker,
            args=(key, unit, action, payload.initiated_by),
            daemon=True,
            name=f"svc-{action}-{key}",
        )
        thread.start()

        return {
            "service": key,
            "unit": unit,
            "action": action,
            "status": "queued",
            "message": f"รับคำสั่ง {action} บริการ {cfg['label']} ({unit}) แล้ว กำลังดำเนินการเบื้องหลัง...",
        }

    def _run_systemd_action_worker(self, key: str, unit: str, action: str, initiated_by: str) -> None:
        time.sleep(1.2)
        systemctl_bin = shutil.which("systemctl") or "/usr/bin/systemctl"
        sudo_bin = shutil.which("sudo") or "/usr/bin/sudo"
        cmd = [sudo_bin, "-n", systemctl_bin, action, unit]
        try:
            res = subprocess.run(
                cmd,
                capture_output=True,
                text=True,
                timeout=30,
                check=False,
            )
            if res.returncode == 0:
                self._record_audit(
                    action=f"service_{action}",
                    target=unit,
                    initiated_by=initiated_by,
                    status="completed",
                    detail=f"systemctl {action} {unit} succeeded",
                )
            else:
                err = (res.stderr or res.stdout or f"exit code {res.returncode}").strip()
                logger.warning("Service %s %s failed: %s", action, unit, err)
                self._record_audit(
                    action=f"service_{action}",
                    target=unit,
                    initiated_by=initiated_by,
                    status="failed",
                    detail=f"{err} (ตรวจสอบ /etc/sudoers.d/opac-service-control)",
                )
        except Exception as exc:
            logger.warning("Service %s %s exception: %s", action, unit, exc)
            self._record_audit(
                action=f"service_{action}",
                target=unit,
                initiated_by=initiated_by,
                status="failed",
                detail=str(exc),
            )
