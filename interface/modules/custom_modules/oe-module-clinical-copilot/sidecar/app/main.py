"""FastAPI application for the Clinical Co-Pilot sidecar."""

import logging

from fastapi import FastAPI, status
from pydantic import BaseModel

from app.config import settings

logging.basicConfig(level=getattr(logging, settings.log_level.upper(), logging.INFO))
logger = logging.getLogger(__name__)

app = FastAPI(title="Clinical Co-Pilot Sidecar", version="0.1.0")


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
    request_id: str = ""


class RetrieveRequest(BaseModel):
    query: str
    context: dict = {}
    request_id: str = ""


class OrchestrateRequest(BaseModel):
    message: str
    patient_uuid: str
    file: str | None = None
    doc_type: str | None = None
    patient_context: str = ""
    document_references: list[dict] = []
    request_id: str = ""


@app.post("/extract", status_code=status.HTTP_200_OK)
def extract(req: ExtractRequest) -> dict:
    """Document extraction endpoint — delegates to intake-extractor."""
    from app.graph import run_extraction
    return run_extraction(req.file, req.doc_type, req.patient_uuid, req.request_id)


@app.post("/retrieve", status_code=status.HTTP_200_OK)
def retrieve(req: RetrieveRequest) -> dict:
    """Evidence retrieval endpoint — delegates to evidence-retriever."""
    from app.graph import run_retrieval
    return run_retrieval(req.query, req.context, req.request_id)


@app.post("/orchestrate", status_code=status.HTTP_200_OK)
def orchestrate(req: OrchestrateRequest) -> dict:
    """Full supervisor flow — routes to workers and synthesizes."""
    from app.graph import run_orchestration
    return run_orchestration(
        message=req.message,
        patient_uuid=req.patient_uuid,
        file_b64=req.file,
        doc_type=req.doc_type,
        patient_context=req.patient_context,
        document_references=req.document_references,
        request_id=req.request_id,
    )
