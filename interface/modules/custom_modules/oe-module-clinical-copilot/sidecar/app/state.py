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
    parent_observation_id: str
    error: str | None
    # Observability metrics forwarded to Langfuse
    retrieval_hit_count: int  # number of guideline chunks returned by the retriever
    top_k_scores: list[float]  # Cohere relevance_score for each returned chunk
    extraction_confidence: float | None  # field-fill rate for the extracted document (0–1)
    # Per-encounter eval outcome from deterministic live checks (eval_outcome.py).
    # Keys: citation_present, no_phi_in_response, schema_valid,
    #       missing_data_acknowledged, passed, failures.
    eval_outcome: dict | None
    retrieval_collection: str  # "guidelines" | "prognosis" | "both"
