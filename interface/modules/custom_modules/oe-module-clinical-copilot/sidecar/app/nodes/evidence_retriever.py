"""Evidence retriever node: queries RAG pipeline for guideline evidence."""

import re
import time
from datetime import datetime, timezone

from app.config import settings
from app.extraction.schemas import Citation
from app.observability import trace_span
from app.rag.retriever import HybridRetriever
from app.state import CopilotState


def _extract_clinical_terms(patient_context: str) -> str:
    """Pull diagnoses, medications, and abnormal labs from patient context.

    The patient context uses [PATIENT_DATA:section] headers from PHP.
    We extract the high-signal sections (problems, medications, labs)
    and skip low-signal ones (demographics, encounters) to keep the
    retrieval query focused.
    """
    relevant_sections = {"problems", "medications", "labs", "allergies", "vitals"}
    terms: list[str] = []

    # Split on [PATIENT_DATA:...] headers
    sections = re.split(r"\[PATIENT_DATA:(\w+)\]", patient_context)
    # sections alternates: [preamble, label, content, label, content, ...]
    for i in range(1, len(sections) - 1, 2):
        label = sections[i]
        content = sections[i + 1].strip()
        if label in relevant_sections and content and content != "None on file.":
            terms.append(content)

    return " | ".join(terms)


def _build_retrieval_query(
    message: str,
    extracted_data: dict | None,
    patient_context: str = "",
) -> str:
    """Build a retrieval query combining user message with extracted context."""
    parts = [message]

    if extracted_data and "results" in extracted_data:
        abnormal = [
            r["test_name"]
            for r in extracted_data["results"]
            if isinstance(r, dict) and r.get("abnormal_flag")
        ]
        if abnormal:
            parts.append(f"Abnormal lab results: {', '.join(abnormal)}")

    if extracted_data and "chief_concern" in extracted_data:
        parts.append(f"Chief concern: {extracted_data['chief_concern']}")

    # Extract clinically relevant terms from patient context for retrieval
    if patient_context:
        clinical_terms = _extract_clinical_terms(patient_context)
        if clinical_terms:
            parts.append(clinical_terms)

    return " | ".join(parts)


def evidence_retriever(state: CopilotState) -> CopilotState:
    """Retrieve relevant clinical guideline evidence."""
    t0 = time.time()

    query = _build_retrieval_query(
        state.get("user_message", ""),
        state.get("extracted_data"),
        state.get("patient_context", ""),
    )

    retrieval_collection = state.get("retrieval_collection", "guidelines")

    # Wrap the retrieval in a LangFuse span so the actual Chroma + BM25 +
    # Cohere rerank work is captured with real wall-clock duration. Metadata
    # that depends on the result (hit count, relevance scores) is attached
    # at the end via span.update().
    with trace_span(
        name="evidence_retriever",
        parent_id=state.get("request_id", ""),
        parent_observation_id=state.get("parent_observation_id", ""),
        metadata={"query_length": len(query)},
    ) as span_info:
        if retrieval_collection == "both":
            retriever_guidelines = HybridRetriever(
                cohere_api_key=settings.cohere_api_key,
                chroma_persist_dir=settings.chroma_persist_dir,
                collection_name="clinical_guidelines",
            )
            retriever_prognosis = HybridRetriever(
                cohere_api_key=settings.cohere_api_key,
                chroma_persist_dir=settings.chroma_persist_dir,
                collection_name="prognosis",
            )
            chunks_g = retriever_guidelines.retrieve(query, top_k=5)
            chunks_p = retriever_prognosis.retrieve(query, top_k=5)
            # Merge and sort by relevance score, take top 5
            all_chunks = chunks_g + chunks_p
            all_chunks.sort(key=lambda c: c.get("relevance_score", 0.0), reverse=True)
            chunks = all_chunks[:5]
        elif retrieval_collection == "prognosis":
            retriever = HybridRetriever(
                cohere_api_key=settings.cohere_api_key,
                chroma_persist_dir=settings.chroma_persist_dir,
                collection_name="prognosis",
            )
            chunks = retriever.retrieve(query, top_k=5)
        else:
            retriever = HybridRetriever(
                cohere_api_key=settings.cohere_api_key,
                chroma_persist_dir=settings.chroma_persist_dir,
            )
            chunks = retriever.retrieve(query, top_k=5)

        retrieval_hit_count = len(chunks)
        top_k_scores = [float(c.get("relevance_score", 0.0)) for c in chunks]

        # Surface hit count + per-chunk Cohere rerank scores on the span so
        # they show up directly in the LangFuse Tracing UI.
        span = span_info.get("span")
        if span is not None:
            try:
                span.update(
                    metadata={
                        "retrieval_hit_count": retrieval_hit_count,
                        "top_k_scores": top_k_scores,
                        "collection_queried": retrieval_collection,
                    },
                    output={
                        "hit_count": retrieval_hit_count,
                        "top_score": top_k_scores[0] if top_k_scores else 0.0,
                        "collection_queried": retrieval_collection,
                    },
                )
            except Exception:  # noqa: BLE001 — telemetry must never break the graph
                pass

    citations = list(state.get("citations", []))
    for chunk in chunks:
        citations.append(
            {
                "source_type": "guideline",
                "source_id": chunk.get("source_file", ""),
                "page_or_section": chunk.get("chunk_index", 0),
                "field_or_chunk_id": f"{chunk.get('guideline', '')}_{chunk.get('chunk_index', 0)}",
                "quote_or_value": chunk.get("text", "")[:200],
            }
        )

    latency_ms = int((time.time() - t0) * 1000)

    trace_entry = {
        "node": "evidence_retriever",
        "decision": None,
        "reason": f"Retrieved {retrieval_hit_count} chunks",
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "latency_ms": latency_ms,
        "collection_queried": retrieval_collection,
    }

    tool_trace = list(state.get("tool_trace", []))
    tool_trace.append(trace_entry)

    return {
        **state,
        "evidence_chunks": chunks,
        "citations": citations,
        "tool_trace": tool_trace,
        "retrieval_hit_count": retrieval_hit_count,
        "top_k_scores": top_k_scores,
    }
