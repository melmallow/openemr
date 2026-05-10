"""LangGraph graph definitions for the copilot sidecar."""

import base64
import logging
from typing import Any

from langgraph.graph import END, StateGraph

from app.extraction.document_extractor import compute_extraction_confidence
from app.nodes.evidence_retriever import evidence_retriever
from app.nodes.intake_extractor import intake_extractor
from app.nodes.supervisor import supervisor
from app.nodes.synthesizer import synthesizer
from app.state import CopilotState

logger = logging.getLogger(__name__)


def _route_after_supervisor(state: CopilotState) -> list[str]:
    """Conditional edge: route based on supervisor's _next decision."""
    decisions = state.get("_next", ["evidence_retriever"])
    return decisions


def _build_full_graph() -> Any:
    """Build the full supervisor → workers → synthesizer graph."""
    graph = StateGraph(CopilotState)

    # Add nodes
    graph.add_node("supervisor", supervisor)
    graph.add_node("intake_extractor", intake_extractor)
    graph.add_node("evidence_retriever", evidence_retriever)
    graph.add_node("synthesizer", synthesizer)

    # Entry point
    graph.set_entry_point("supervisor")

    # Conditional routing from supervisor to workers (or directly to synthesizer
    # for data-lookup questions that require no evidence retrieval)
    graph.add_conditional_edges(
        "supervisor",
        _route_after_supervisor,
        {
            "intake_extractor": "intake_extractor",
            "evidence_retriever": "evidence_retriever",
            "synthesizer": "synthesizer",
        },
    )

    # Workers flow to synthesizer
    graph.add_edge("intake_extractor", "synthesizer")
    graph.add_edge("evidence_retriever", "synthesizer")

    # Synthesizer ends the graph
    graph.add_edge("synthesizer", END)

    return graph.compile()


def _build_extraction_graph() -> Any:
    """Build a subgraph for extraction only."""
    graph = StateGraph(CopilotState)
    graph.add_node("intake_extractor", intake_extractor)
    graph.set_entry_point("intake_extractor")
    graph.add_edge("intake_extractor", END)
    return graph.compile()


def _build_retrieval_graph() -> Any:
    """Build a subgraph for retrieval only."""
    graph = StateGraph(CopilotState)
    graph.add_node("evidence_retriever", evidence_retriever)
    graph.set_entry_point("evidence_retriever")
    graph.add_edge("evidence_retriever", END)
    return graph.compile()


def run_extraction(
    file_b64: str,
    doc_type: str,
    patient_uuid: str,
    request_id: str,
    parent_observation_id: str = "",
    media_type: str = "application/pdf",
) -> dict[str, Any]:
    """Run document extraction via the extraction subgraph."""
    file_bytes = base64.b64decode(file_b64)

    initial_state: CopilotState = {
        "patient_uuid": patient_uuid,
        "user_message": "",
        "doc_file": file_bytes,
        "doc_type": doc_type,
        "media_type": media_type,
        "document_id": "",
        "extracted_data": None,
        "evidence_chunks": [],
        "tool_trace": [],
        "final_answer": None,
        "citations": [],
        "request_id": request_id,
        "parent_observation_id": parent_observation_id,
        "error": None,
    }

    graph = _build_extraction_graph()
    result = graph.invoke(initial_state)

    extracted_data = result.get("extracted_data")
    return {
        "extracted_data": extracted_data,
        "citations": result.get("citations", []),
        "tool_trace": result.get("tool_trace", []),
        "error": result.get("error"),
        "extraction_confidence": compute_extraction_confidence(extracted_data, doc_type),
    }


def run_retrieval(
    query: str,
    context: dict,
    request_id: str,
    parent_observation_id: str = "",
) -> dict[str, Any]:
    """Run evidence retrieval via the retrieval subgraph."""
    initial_state: CopilotState = {
        "patient_uuid": "",
        "user_message": query,
        "doc_file": None,
        "doc_type": None,
        "media_type": "application/pdf",
        "document_id": "",
        "extracted_data": context.get("extracted_data") if context else None,
        "evidence_chunks": [],
        "tool_trace": [],
        "final_answer": None,
        "citations": [],
        "request_id": request_id,
        "parent_observation_id": parent_observation_id,
        "error": None,
    }

    graph = _build_retrieval_graph()
    result = graph.invoke(initial_state)

    return {
        "evidence_chunks": result.get("evidence_chunks", []),
        "citations": result.get("citations", []),
        "tool_trace": result.get("tool_trace", []),
        "retrieval_hit_count": result.get("retrieval_hit_count", 0),
        "top_k_scores": result.get("top_k_scores", []),
    }


def run_orchestration(
    message: str,
    patient_uuid: str,
    file_b64: str | None = None,
    doc_type: str | None = None,
    media_type: str = "application/pdf",
    patient_context: str = "",
    document_references: list[dict] | None = None,
    previous_extractions: dict | None = None,
    document_files: dict[str, str] | None = None,
    request_id: str = "",
    parent_observation_id: str = "",
) -> dict[str, Any]:
    """Run the full supervisor flow."""
    doc_file = base64.b64decode(file_b64) if file_b64 else None

    # For question-only flows, seed extracted_data from previously stored extractions
    # so the synthesizer can build document-level citations
    initial_extracted = previous_extractions if (doc_file is None and previous_extractions) else None

    # Build page_words from document files for bbox search
    page_words: list[dict] = []
    if document_files:
        from app.extraction.document_extractor import _extract_page_words
        for _doc_id, b64_data in document_files.items():
            try:
                pdf_bytes = base64.b64decode(b64_data)
                pw = _extract_page_words(pdf_bytes)
                logger.info("page_words: doc %s → %d pages extracted", _doc_id, len(pw))
                page_words.extend(pw)
            except Exception:
                logger.warning("Could not extract page words from document %s", _doc_id, exc_info=True)

    initial_state: CopilotState = {
        "patient_uuid": patient_uuid,
        "user_message": message,
        "doc_file": doc_file,
        "doc_type": doc_type,
        "media_type": media_type,
        "document_id": "",
        "extracted_data": initial_extracted,
        "page_words": page_words,
        "evidence_chunks": [],
        "tool_trace": [],
        "final_answer": None,
        "citations": [],
        "patient_context": patient_context,
        "document_references": document_references or [],
        "request_id": request_id,
        "parent_observation_id": parent_observation_id,
        "error": None,
    }

    graph = _build_full_graph()
    result = graph.invoke(initial_state)

    extracted_data = result.get("extracted_data")
    # doc_type is None for question-only flows; confidence is computed from the
    # doc_type that was passed in (may be None if no document was uploaded).
    effective_doc_type = doc_type if doc_file is not None else None

    return {
        "final_answer": result.get("final_answer"),
        "extracted_data": extracted_data,
        "evidence_chunks": result.get("evidence_chunks", []),
        "citations": result.get("citations", []),
        "tool_trace": result.get("tool_trace", []),
        "error": result.get("error"),
        "retrieval_hit_count": result.get("retrieval_hit_count", 0),
        "top_k_scores": result.get("top_k_scores", []),
        "extraction_confidence": compute_extraction_confidence(extracted_data, effective_doc_type),
    }
