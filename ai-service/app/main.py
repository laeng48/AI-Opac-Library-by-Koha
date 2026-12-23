"""FastAPI entrypoint for the Next-Gen AI OPAC Python AI Microservice."""

from __future__ import annotations

import logging
from contextlib import asynccontextmanager
from pathlib import Path
from typing import Any, Optional

from fastapi import APIRouter, BackgroundTasks, Depends, FastAPI, HTTPException, Request, status
from fastapi.responses import JSONResponse, StreamingResponse
from pydantic import AliasChoices, BaseModel, Field

from app.core.config import Settings, get_settings
from app.core.security import verify_internal_api_key
from app.db.mysql_client import MySQLClient
from app.db.qdrant_client import VectorStoreClient
from app.ml.embedder import TextEmbedder
from app.ml.reranker import LightGBMReranker
from app.ml.thai_nlp import nlp_engine_name
from app.ml.trainer import RerankerTrainer, TrainRerankerRequest, TrainRerankerResponse
from app.services.hybrid_search import HybridSearchRequest, HybridSearchResponse, HybridSearchService
from app.services.marc_etl import MarcEtlService
from app.services.rag_engine import RagChatRequest, StrictRagEngine
from app.services.recommender import (
    RecommendationsRequest,
    RecommendationsResponse,
    RecommenderService,
    UserVectorUpdateRequest,
    UserVectorUpdateResponse,
)
from app.services.system_manager import (
    OllamaDeleteRequest,
    OllamaPullRequest,
    OllamaSwitchRequest,
    ServiceActionRequest,
    SystemManagerService,
)

try:
    from apscheduler.schedulers.background import BackgroundScheduler  # type: ignore[import-not-found]
except ImportError:  # pragma: no cover
    BackgroundScheduler = None  # type: ignore[assignment]

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s %(levelname)s [%(name)s] %(message)s",
)
logger = logging.getLogger(__name__)


class ServiceContainer:
    """Holds initialized singleton clients for the FastAPI application."""

    def __init__(self, settings: Settings) -> None:
        self.settings = settings
        self.mysql = MySQLClient(settings)
        self.vectors = VectorStoreClient(settings)
        self.embedder = TextEmbedder(settings)
        self.reranker = LightGBMReranker(settings, self.vectors)
        self.marc_etl = MarcEtlService(
            settings=settings,
            mysql_client=self.mysql,
            vector_store=self.vectors,
            embedder=self.embedder,
        )
        self.hybrid_search = HybridSearchService(
            settings=settings,
            mysql_client=self.mysql,
            vector_store=self.vectors,
            embedder=self.embedder,
            reranker=self.reranker,
        )
        self.rag_engine = StrictRagEngine(
            settings=settings,
            mysql_client=self.mysql,
            vector_store=self.vectors,
            embedder=self.embedder,
        )
        self.recommender = RecommenderService(
            settings=settings,
            mysql_client=self.mysql,
            vector_store=self.vectors,
            embedder=self.embedder,
            reranker=self.reranker,
        )
        self.trainer = RerankerTrainer(
            settings=settings,
            mysql_client=self.mysql,
            reranker=self.reranker,
        )
        self.system_manager = SystemManagerService(
            settings=settings,
            mysql_client=self.mysql,
            vector_store=self.vectors,
        )


class MarcImportRequest(BaseModel):
    """Request body for POST /internal/marc/import."""

    job_id: Optional[int] = Field(default=None, ge=1)
    file_path: str = Field(
        ...,
        min_length=1,
        validation_alias=AliasChoices("file_path", "stored_path"),
    )
    run_async: bool = Field(default=False)


class MarcImportResponse(BaseModel):
    """Response body for POST /internal/marc/import."""

    job_id: Optional[int] = None
    status: str
    total_records: int = 0
    inserted_count: int = 0
    updated_count: int = 0
    failed_count: int = 0
    vectors_upserted: int = 0
    notifications_created: int = 0
    error_details: list[dict[str, Any]] = Field(default_factory=list)


def get_container(request: Request) -> ServiceContainer:
    container: Optional[ServiceContainer] = getattr(request.app.state, "container", None)
    if container is None:
        container = ServiceContainer(get_settings())
        request.app.state.container = container
    return container


def create_app(container: Optional[ServiceContainer] = None) -> FastAPI:
    """Build and configure the FastAPI application."""

    @asynccontextmanager
    async def lifespan(app: FastAPI):
        if container is not None:
            app.state.container = container
        elif not hasattr(app.state, "container"):
            app.state.container = ServiceContainer(get_settings())

        scheduler = None
        svc: ServiceContainer = app.state.container
        if svc.settings.retrain_cron_enabled and BackgroundScheduler is not None:
            scheduler = BackgroundScheduler(timezone=svc.settings.app_timezone)
            scheduler.add_job(
                lambda: svc.trainer.train(TrainRerankerRequest(trigger_type="scheduled")),
                trigger="cron",
                hour=svc.settings.retrain_cron_hour,
                minute=0,
                id="nightly_reranker_retrain",
                replace_existing=True,
            )
            scheduler.start()
            logger.info("APScheduler nightly retrain job enabled (hour=%d)", svc.settings.retrain_cron_hour)

        try:
            yield
        finally:
            if scheduler is not None:
                scheduler.shutdown(wait=False)

    app = FastAPI(
        title="Next-Gen AI OPAC — Python AI Microservice",
        version="2.0.0",
        docs_url=None,
        redoc_url=None,
        lifespan=lifespan,
    )
    if container is not None:
        app.state.container = container

    @app.exception_handler(Exception)
    async def unhandled_exception_handler(_request: Request, exc: Exception) -> JSONResponse:
        logger.exception("Unhandled error in AI microservice: %s", exc)
        return JSONResponse(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            content={"success": False, "error": {"code": "INTERNAL_ERROR", "message": "Internal server error"}},
        )

    internal_router = APIRouter(
        prefix="/internal",
        dependencies=[Depends(verify_internal_api_key)],
    )

    @internal_router.get("/health")
    async def internal_health(svc: ServiceContainer = Depends(get_container)) -> dict[str, Any]:
        mysql_ok = svc.mysql.ping()
        return {
            "status": "ok" if mysql_ok else "degraded",
            "mysql": {"connected": mysql_ok},
            "vector_store": svc.vectors.health(),
            "embedder": svc.embedder.health(),
            "reranker": svc.reranker.health() if hasattr(svc, "reranker") else {"engine": "default"},
            "thai_nlp": {"engine": nlp_engine_name()},
        }

    @internal_router.post("/marc/import", response_model=MarcImportResponse)
    async def import_marc(
        payload: MarcImportRequest,
        background_tasks: BackgroundTasks,
        svc: ServiceContainer = Depends(get_container),
    ) -> MarcImportResponse:
        path = Path(payload.file_path)
        if path.suffix.lower() != ".mrc":
            raise HTTPException(
                status_code=status.HTTP_400_BAD_REQUEST,
                detail="Only .mrc MARC 21 binary files are supported.",
            )
        if not path.is_file():
            raise HTTPException(
                status_code=status.HTTP_404_NOT_FOUND,
                detail=f"MARC file not found: {payload.file_path}",
            )

        if payload.run_async:
            background_tasks.add_task(svc.marc_etl.import_file, str(path), payload.job_id)
            return MarcImportResponse(job_id=payload.job_id, status="processing")

        result = svc.marc_etl.import_file(str(path), payload.job_id)
        return MarcImportResponse(
            job_id=result.job_id,
            status=result.status,
            total_records=result.total_records,
            inserted_count=result.inserted_count,
            updated_count=result.updated_count,
            failed_count=result.failed_count,
            vectors_upserted=result.vectors_upserted,
            notifications_created=result.notifications_created,
            error_details=result.error_details,
        )

    @internal_router.post("/search/hybrid", response_model=HybridSearchResponse)
    async def hybrid_search_endpoint(
        payload: HybridSearchRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> HybridSearchResponse:
        return svc.hybrid_search.search(payload)

    @internal_router.post("/chat/rag")
    async def chat_rag_endpoint(
        payload: RagChatRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> StreamingResponse:
        return StreamingResponse(
            svc.rag_engine.stream_chat(payload),
            media_type="text/event-stream",
            headers={
                "Cache-Control": "no-cache",
                "Connection": "keep-alive",
                "X-Accel-Buffering": "no",
            },
        )

    @internal_router.post("/users/update-vector", response_model=UserVectorUpdateResponse)
    async def update_user_vector_endpoint(
        payload: UserVectorUpdateRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> UserVectorUpdateResponse:
        return svc.recommender.update_user_vector(payload)

    @internal_router.post("/users/recommendations", response_model=RecommendationsResponse)
    async def user_recommendations_endpoint(
        payload: RecommendationsRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> RecommendationsResponse:
        return svc.recommender.get_recommendations(payload)

    @internal_router.post("/train/reranker", response_model=TrainRerankerResponse)
    async def train_reranker_endpoint(
        payload: TrainRerankerRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> TrainRerankerResponse:
        return svc.trainer.train(payload)

    @internal_router.get("/system/status")
    async def system_status_endpoint(
        refresh: bool = False,
        svc: ServiceContainer = Depends(get_container),
    ) -> dict[str, Any]:
        return svc.system_manager.get_status(force_release_check=refresh)

    @internal_router.post("/system/ollama/pull", status_code=status.HTTP_202_ACCEPTED)
    async def system_ollama_pull_endpoint(
        payload: OllamaPullRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> dict[str, Any]:
        try:
            return svc.system_manager.start_model_pull(payload)
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc
        except RuntimeError as exc:
            raise HTTPException(status_code=status.HTTP_409_CONFLICT, detail=str(exc)) from exc

    @internal_router.get("/system/ollama/pull-status")
    async def system_ollama_pull_status_endpoint(
        job_id: Optional[str] = None,
        svc: ServiceContainer = Depends(get_container),
    ) -> dict[str, Any]:
        return svc.system_manager.get_pull_status(job_id=job_id)

    @internal_router.post("/system/ollama/switch")
    async def system_ollama_switch_endpoint(
        payload: OllamaSwitchRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> dict[str, Any]:
        try:
            return svc.system_manager.switch_active_model(payload)
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc

    @internal_router.post("/system/ollama/delete")
    async def system_ollama_delete_endpoint(
        payload: OllamaDeleteRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> dict[str, Any]:
        try:
            return svc.system_manager.delete_model(payload)
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc
        except RuntimeError as exc:
            raise HTTPException(status_code=status.HTTP_409_CONFLICT, detail=str(exc)) from exc

    @internal_router.post("/system/services/action", status_code=status.HTTP_202_ACCEPTED)
    async def system_service_action_endpoint(
        payload: ServiceActionRequest,
        svc: ServiceContainer = Depends(get_container),
    ) -> dict[str, Any]:
        try:
            return svc.system_manager.schedule_service_action(payload)
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc
        except RuntimeError as exc:
            raise HTTPException(status_code=status.HTTP_409_CONFLICT, detail=str(exc)) from exc

    app.include_router(internal_router)
    return app


app = create_app()
