"""FastAPI application for the Clinical Co-Pilot sidecar."""

import logging
from collections.abc import AsyncGenerator
from contextlib import asynccontextmanager
from pathlib import Path

from fastapi import FastAPI, status
from pydantic import BaseModel

from app.config import settings

logging.basicConfig(level=getattr(logging, settings.log_level.upper(), logging.INFO))

# Attach the PHI scrubber to the root logger so every handler in this process
# (stdout, file, aggregator) is covered.  The filter redacts recognised PHI
# patterns with typed placeholders before any log record is emitted.
from app.phi_scrubber import PhiScrubberFilter as _PhiScrubberFilter  # noqa: E402
logging.getLogger().addFilter(_PhiScrubberFilter())

logger = logging.getLogger(__name__)


@asynccontextmanager
async def lifespan(app: FastAPI) -> AsyncGenerator[None]:
    """Index the clinical guideline corpus on startup if not already indexed."""
    chroma_dir = Path(settings.chroma_persist_dir)
    bm25_path = chroma_dir / "bm25_index.json"
    if not chroma_dir.exists() or not bm25_path.exists():
        logger.info("Corpus index not found — building on startup...")
        from app.rag.indexer import index_corpus
        count = index_corpus()
        logger.info("Indexed %d chunks on startup.", count)
    else:
        logger.info("Corpus index already exists at %s, skipping.", chroma_dir)
    yield


app = FastAPI(title="Clinical Co-Pilot Sidecar", version="0.1.0", lifespan=lifespan)


class HealthResponse(BaseModel):
    status: str
    version: str


@app.get("/health", response_model=HealthResponse)
def health() -> HealthResponse:
    return HealthResponse(status="ok", version="0.1.0")


class ExtractRequest(BaseModel):
    file: str  # base64-encoded
    doc_type: str  # "lab_pdf" | "intake_form"
    patient_uuid: str
    media_type: str = "application/pdf"  # MIME type of the file
    request_id: str = ""
    parent_observation_id: str = ""


class RetrieveRequest(BaseModel):
    query: str
    context: dict = {}
    request_id: str = ""
    parent_observation_id: str = ""


class OrchestrateRequest(BaseModel):
    message: str
    patient_uuid: str
    file: str | None = None
    doc_type: str | None = None
    media_type: str = "application/pdf"
    patient_context: str = ""
    document_references: list[dict] = []
    previous_extractions: dict | None = None
    document_files: dict[str, str] = {}  # doc_id → base64-encoded PDF bytes
    request_id: str = ""
    parent_observation_id: str = ""


@app.post("/extract", status_code=status.HTTP_200_OK)
def extract(req: ExtractRequest) -> dict:
    """Document extraction endpoint — delegates to intake-extractor."""
    from app.graph import run_extraction
    return run_extraction(
        req.file,
        req.doc_type,
        req.patient_uuid,
        req.request_id,
        req.parent_observation_id,
        req.media_type,
    )


@app.post("/retrieve", status_code=status.HTTP_200_OK)
def retrieve(req: RetrieveRequest) -> dict:
    """Evidence retrieval endpoint — delegates to evidence-retriever."""
    from app.graph import run_retrieval
    return run_retrieval(req.query, req.context, req.request_id, req.parent_observation_id)


@app.post("/orchestrate", status_code=status.HTTP_200_OK)
def orchestrate(req: OrchestrateRequest) -> dict:
    """Full supervisor flow — routes to workers and synthesizes."""
    from app.graph import run_orchestration
    return run_orchestration(
        message=req.message,
        patient_uuid=req.patient_uuid,
        file_b64=req.file,
        doc_type=req.doc_type,
        media_type=req.media_type,
        patient_context=req.patient_context,
        document_references=req.document_references,
        previous_extractions=req.previous_extractions,
        document_files=req.document_files,
        request_id=req.request_id,
        parent_observation_id=req.parent_observation_id,
    )
