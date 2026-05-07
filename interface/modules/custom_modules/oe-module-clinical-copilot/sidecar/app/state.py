"""LangGraph state schema for the copilot sidecar."""

from typing import TypedDict


class TraceEntry(TypedDict):
    node: str
    decision: list[str] | None
    reason: str
    timestamp: str
    latency_ms: int


class CopilotState(TypedDict, total=False):
    """State passed through the LangGraph supervisor graph."""

    patient_uuid: str
    user_message: str
    doc_file: bytes | None
    doc_type: str | None  # "lab_pdf" | "intake_form"
    media_type: str  # MIME type: "application/pdf", "image/jpeg", etc.
    document_id: str  # OpenEMR document ID (passed from PHP)
    extracted_data: dict | None
    page_words: list[dict]  # pdfplumber word data per page for bbox search
    evidence_chunks: list[dict]
    tool_trace: list[TraceEntry]
    final_answer: str | None
    citations: list[dict]
    patient_context: str  # pre-fetched patient data from PHP (labs, meds, vitals, etc.)
    document_references: list[dict]  # [{id, name, date, category, doc_type}] from OpenEMR
    request_id: str
    error: str | None
