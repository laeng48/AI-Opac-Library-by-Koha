"""Self-Improving LightGBM Re-ranker Trainer with PDPA Anonymization & NDCG@5/MRR/CTR@5 Metrics."""

from __future__ import annotations

import hashlib
import json
import logging
import math
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Optional

from pydantic import BaseModel, Field

from app.core.config import Settings
from app.db.mysql_client import MySQLClient
from app.ml.reranker import (
    DEFAULT_LINEAR_WEIGHTS,
    FEATURE_NAMES,
    LightGBMReranker,
    extract_candidate_features,
)

try:
    import lightgbm as lgb  # type: ignore[import-not-found]
    import numpy as np
except ImportError:  # pragma: no cover
    lgb = None  # type: ignore[assignment]
    np = None  # type: ignore[assignment]

logger = logging.getLogger(__name__)


class TrainRerankerRequest(BaseModel):
    """Input payload for POST /internal/train/reranker."""

    trigger_type: str = Field(default="manual", pattern="^(manual|scheduled)$")
    triggered_by: Optional[int] = Field(default=None, ge=1)
    lookback_days: int = Field(default=90, ge=1, le=365)


class TrainRerankerResponse(BaseModel):
    """Output payload for POST /internal/train/reranker."""

    run_id: int
    model_version: str
    status: str
    training_samples_count: int
    metrics: dict[str, Any]
    artifact_path: Optional[str] = None
    promoted: bool = False


@dataclass(slots=True)
class AnonymizedSample:
    """Single PDPA-anonymized (query_group, biblio_feature_vector, graded_relevance) sample."""

    group_hash: str
    features: list[float]
    label: int


def compute_ndcg_at_k(labels_in_predicted_order: list[int], k: int = 5) -> float:
    """Compute Normalized Discounted Cumulative Gain at K."""
    if not labels_in_predicted_order:
        return 0.0
    dcg = sum(
        (2**rel - 1) / math.log2(idx + 2)
        for idx, rel in enumerate(labels_in_predicted_order[:k])
    )
    ideal = sorted(labels_in_predicted_order, reverse=True)[:k]
    idcg = sum((2**rel - 1) / math.log2(idx + 2) for idx, rel in enumerate(ideal))
    return (dcg / idcg) if idcg > 0 else 0.0


def compute_mrr(labels_in_predicted_order: list[int]) -> float:
    """Compute Mean Reciprocal Rank for first relevant item (label > 0)."""
    for idx, rel in enumerate(labels_in_predicted_order, start=1):
        if rel > 0:
            return 1.0 / idx
    return 0.0


def compute_ctr_at_k(labels_in_predicted_order: list[int], k: int = 5) -> float:
    """Compute binary hit-rate / CTR@K (whether any top-K item had positive engagement)."""
    return 1.0 if any(rel > 0 for rel in labels_in_predicted_order[:k]) else 0.0


def evaluate_ranking_groups(
    groups: dict[str, list[AnonymizedSample]],
    score_fn: Any,
) -> dict[str, float]:
    """Compute mean NDCG@5, MRR, and CTR@5 across validation query groups."""
    ndcgs: list[float] = []
    mrrs: list[float] = []
    ctrs: list[float] = []

    for samples in groups.values():
        if not samples:
            continue
        scores = score_fn([s.features for s in samples])
        ordered = [s.label for _, s in sorted(zip(scores, samples), key=lambda pair: pair[0], reverse=True)]
        ndcgs.append(compute_ndcg_at_k(ordered, k=5))
        mrrs.append(compute_mrr(ordered))
        ctrs.append(compute_ctr_at_k(ordered, k=5))

    if not ndcgs:
        return {"ndcg_at_5": 0.0, "mrr": 0.0, "ctr_at_5": 0.0}

    return {
        "ndcg_at_5": round(sum(ndcgs) / len(ndcgs), 6),
        "mrr": round(sum(mrrs) / len(mrrs), 6),
        "ctr_at_5": round(sum(ctrs) / len(ctrs), 6),
    }


def _graded_label(interactions: list[dict[str, Any]], ratings: list[int]) -> int:
    """Assign graded relevance 0..5: rating 5 > bookmark > borrow_click > dwell > click."""
    best = 0
    for r in ratings:
        if r >= 5:
            best = max(best, 5)
        elif r == 4:
            best = max(best, 4)
        elif r == 3:
            best = max(best, 2)
    for ev in interactions:
        etype = str(ev.get("event_type") or "").lower()
        dwell = int(ev.get("dwell_seconds") or 0)
        if etype == "bookmark":
            best = max(best, 4)
        elif etype in {"borrow_click", "check_availability"}:
            best = max(best, 3)
        elif etype == "dwell" and dwell >= 15:
            best = max(best, 2)
        elif etype in {"click", "rec_click"}:
            best = max(best, 1)
    return best


def build_anonymized_training_groups(
    dataset: dict[str, list[dict[str, Any]]],
) -> dict[str, list[AnonymizedSample]]:
    """Transform MySQL logs into PDPA-anonymized query groups (strips user_id & PII)."""
    biblio_map: dict[int, dict[str, Any]] = {
        int(b["id"]): b for b in dataset.get("biblios", [])
    }

    # Index interactions & ratings by (search_log_id, biblio_id)
    inter_by_pair: dict[tuple[int, int], list[dict[str, Any]]] = {}
    for ev in dataset.get("interactions", []):
        slid = ev.get("search_log_id")
        bid = ev.get("biblio_id")
        if slid is None or bid is None:
            continue
        inter_by_pair.setdefault((int(slid), int(bid)), []).append(ev)

    rating_by_pair: dict[tuple[int, int], list[int]] = {}
    for rt in dataset.get("ratings", []):
        slid = rt.get("search_log_id")
        bid = rt.get("biblio_id")
        if slid is None or bid is None:
            continue
        rating_by_pair.setdefault((int(slid), int(bid)), []).append(int(rt.get("rating") or 0))

    groups: dict[str, list[AnonymizedSample]] = {}
    for log in dataset.get("search_logs", []):
        slid = int(log["id"])
        raw_ids = log.get("top_biblio_ids")
        if isinstance(raw_ids, str):
            try:
                top_ids = json.loads(raw_ids)
            except json.JSONDecodeError:
                continue
        elif isinstance(raw_ids, list):
            top_ids = raw_ids
        else:
            continue

        if not top_ids:
            continue

        # PDPA Anonymization: irreversible SHA-256 group key, zero user_id/session PII
        group_hash = hashlib.sha256(f"opac-anon-group:{slid}".encode("utf-8")).hexdigest()[:16]
        samples: list[AnonymizedSample] = []

        for rank, raw_bid in enumerate(top_ids, start=1):
            bid = int(raw_bid)
            bmeta = biblio_map.get(bid, {})
            evs = inter_by_pair.get((slid, bid), [])
            rts = rating_by_pair.get((slid, bid), [])
            label = _graded_label(evs, rts)

            cand = {
                "biblio_id": bid,
                "rrf_score": 1.0 / (60 + rank),
                "semantic_score": max(0.0, 1.0 - (rank - 1) * 0.08),
                "keyword_score": max(0.0, 10.0 - (rank - 1) * 0.8),
                "popularity_score": float(bmeta.get("popularity_score") or 0.0),
                "avg_rating": float(bmeta.get("avg_rating") or 0.0),
                "rating_count": int(bmeta.get("rating_count") or 0),
                "pub_year": bmeta.get("pub_year"),
            }
            features = extract_candidate_features(cand, user_book_cosine=0.0)
            samples.append(AnonymizedSample(group_hash=group_hash, features=features, label=label))

        if len(samples) >= 2 and any(s.label > 0 for s in samples):
            groups[group_hash] = samples

    return groups


def _train_pairwise_linear_weights(
    train_groups: dict[str, list[AnonymizedSample]],
    epochs: int = 30,
    lr: float = 0.05,
) -> tuple[list[float], float]:
    """Pure-Python pairwise ranking gradient optimizer (used when lightgbm is unavailable)."""
    weights = [DEFAULT_LINEAR_WEIGHTS[f] for f in FEATURE_NAMES]
    bias = 0.0

    for _ in range(epochs):
        for samples in train_groups.values():
            for i in range(len(samples)):
                for j in range(len(samples)):
                    if samples[i].label <= samples[j].label:
                        continue
                    s_pos = sum(w * x for w, x in zip(weights, samples[i].features))
                    s_neg = sum(w * x for w, x in zip(weights, samples[j].features))
                    margin = s_pos - s_neg
                    # Pairwise logistic loss gradient: -sigmoid(-margin) * (x_pos - x_neg)
                    prob = 1.0 / (1.0 + math.exp(max(-20.0, min(20.0, margin))))
                    label_diff = float(samples[i].label - samples[j].label)
                    step = lr * prob * label_diff
                    for idx in range(len(weights)):
                        diff = samples[i].features[idx] - samples[j].features[idx]
                        weights[idx] += step * diff
        # Mild L2 regularization
        weights = [w * 0.995 for w in weights]

    return weights, bias


class RerankerTrainer:
    """Trains versioned LightGBM/linear re-ranker models and logs runs to ai_training_runs."""

    def __init__(
        self,
        settings: Settings,
        mysql_client: MySQLClient,
        reranker: LightGBMReranker,
    ) -> None:
        self._settings = settings
        self._mysql = mysql_client
        self._reranker = reranker
        self._model_dir = Path(settings.reranker_model_dir)
        self._model_dir.mkdir(parents=True, exist_ok=True)

    def train(self, request: TrainRerankerRequest) -> TrainRerankerResponse:
        """Execute end-to-end anonymized training, evaluation, persistence, and conditional hot-swap."""
        version = "reranker-" + datetime.now(timezone.utc).strftime("%Y%m%d%H%M%S")
        run_id = self._mysql.create_training_run(
            model_version=version,
            trigger_type=request.trigger_type,
            triggered_by=request.triggered_by,
        )

        try:
            dataset = self._mysql.fetch_training_dataset(days=request.lookback_days)
            groups = build_anonymized_training_groups(dataset)
            group_keys = sorted(groups.keys())
            total_samples = sum(len(v) for v in groups.values())

            if len(group_keys) < 2:
                metrics = {
                    "ndcg_at_5": 0.0,
                    "mrr": 0.0,
                    "ctr_at_5": 0.0,
                    "groups_count": len(group_keys),
                    "pdpa_anonymized": True,
                    "note": "Insufficient labeled search groups for retraining (minimum 2).",
                }
                self._mysql.finish_training_run(
                    run_id,
                    status="completed",
                    training_samples_count=total_samples,
                    metrics=metrics,
                    artifact_path=None,
                    finished_at=datetime.now(timezone.utc),
                )
                return TrainRerankerResponse(
                    run_id=run_id,
                    model_version=version,
                    status="completed",
                    training_samples_count=total_samples,
                    metrics=metrics,
                    artifact_path=None,
                    promoted=False,
                )

            split_idx = max(1, int(len(group_keys) * 0.8))
            if split_idx >= len(group_keys):
                split_idx = len(group_keys) - 1
            train_groups = {k: groups[k] for k in group_keys[:split_idx]}
            val_groups = {k: groups[k] for k in group_keys[split_idx:]}

            # Evaluate baseline before training
            baseline_metrics = evaluate_ranking_groups(val_groups, self._reranker.score_feature_matrix)

            artifact_path: Path
            engine_used: str

            if lgb is not None and np is not None:
                x_train = np.array([s.features for g in train_groups.values() for s in g], dtype="float32")
                y_train = np.array([s.label for g in train_groups.values() for s in g], dtype="int32")
                q_train = [len(g) for g in train_groups.values()]

                model = lgb.LGBMRanker(
                    objective="lambdarank",
                    n_estimators=50,
                    learning_rate=0.05,
                    num_leaves=15,
                    min_child_samples=2,
                    random_state=42,
                    verbose=-1,
                )
                model.fit(x_train, y_train, group=q_train)
                artifact_path = self._model_dir / f"{version}.txt"
                model.booster_.save_model(str(artifact_path))
                engine_used = "lightgbm"
                val_metrics = evaluate_ranking_groups(
                    val_groups,
                    lambda mat: [float(x) for x in model.booster_.predict(mat)],
                )
            else:
                weights, bias = _train_pairwise_linear_weights(train_groups)
                artifact_path = self._model_dir / f"{version}.json"
                artifact_payload = {
                    "model_version": version,
                    "engine": "pairwise-linear",
                    "feature_names": list(FEATURE_NAMES),
                    "weights": {name: round(w, 8) for name, w in zip(FEATURE_NAMES, weights)},
                    "bias": bias,
                    "trained_at": datetime.now(timezone.utc).isoformat(),
                }
                artifact_path.write_text(
                    json.dumps(artifact_payload, ensure_ascii=False, indent=2),
                    encoding="utf-8",
                )
                engine_used = "pairwise-linear"
                val_metrics = evaluate_ranking_groups(
                    val_groups,
                    lambda mat: [bias + sum(w * x for w, x in zip(weights, row)) for row in mat],
                )

            # Determine previous best NDCG@5 from ai_training_runs
            prev_run = self._mysql.get_latest_completed_training_run()
            prev_best_ndcg = 0.0
            if prev_run and isinstance(prev_run.get("metrics_json"), dict):
                prev_best_ndcg = float(prev_run["metrics_json"].get("ndcg_at_5") or 0.0)

            promoted = val_metrics["ndcg_at_5"] >= prev_best_ndcg
            if promoted:
                self._reranker.reload(str(artifact_path), version=version)
                pointer = self._model_dir / "active_model.json"
                pointer.write_text(
                    json.dumps(
                        {
                            "model_version": version,
                            "artifact_path": str(artifact_path),
                            "ndcg_at_5": val_metrics["ndcg_at_5"],
                            "promoted_at": datetime.now(timezone.utc).isoformat(),
                        },
                        ensure_ascii=False,
                        indent=2,
                    ),
                    encoding="utf-8",
                )

            full_metrics = {
                "ndcg_at_5": val_metrics["ndcg_at_5"],
                "mrr": val_metrics["mrr"],
                "ctr_at_5": val_metrics["ctr_at_5"],
                "baseline_ndcg_at_5": baseline_metrics["ndcg_at_5"],
                "previous_best_ndcg_at_5": prev_best_ndcg,
                "train_groups": len(train_groups),
                "val_groups": len(val_groups),
                "engine": engine_used,
                "pdpa_anonymized": True,
                "promoted": promoted,
            }

            self._mysql.finish_training_run(
                run_id,
                status="completed",
                training_samples_count=total_samples,
                metrics=full_metrics,
                artifact_path=str(artifact_path),
                finished_at=datetime.now(timezone.utc),
            )

            return TrainRerankerResponse(
                run_id=run_id,
                model_version=version,
                status="completed",
                training_samples_count=total_samples,
                metrics=full_metrics,
                artifact_path=str(artifact_path),
                promoted=promoted,
            )
        except Exception as exc:
            logger.exception("Re-ranker training run %s failed: %s", run_id, exc)
            self._mysql.finish_training_run(
                run_id,
                status="failed",
                training_samples_count=0,
                metrics={"error": str(exc), "pdpa_anonymized": True},
                artifact_path=None,
                finished_at=datetime.now(timezone.utc),
            )
            raise
