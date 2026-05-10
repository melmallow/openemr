"""Intake extractor node: extracts structured data from uploaded documents."""

import logging
import time
from datetime import datetime, timezone

from app.config import settings
from app.extraction.document_extractor import DocumentExtractor, _extract_page_words, _extract_page_words_from_image
from app.observability import trace_span
from app.state import CopilotState

logger = logging.getLogger(__name__)


def intake_extractor(state: CopilotState) -> CopilotState:
    """Extract structured data from the uploaded document."""
    t0 = time.time()

    doc_file = state.get("doc_file")
    doc_type = state.get("doc_type", "lab_pdf")
    document_id = state.get("document_id", "unknown")
    media_type = state.get("media_type", "application/pdf")

    if doc_file is None:
        return state

    extracted_data: dict | None = None
    citations: list[dict] = list(state.get("citations", []))
    page_words: list[dict] = []

    # Wrap the whole extraction (including the underlying Claude calls inside
    # DocumentExtractor) in a LangFuse span so the duration of the
    # extraction step shows up next to the supervisor / synthesizer spans.
    with trace_span(
        name="intake_extractor",
        parent_id=state.get("request_id", ""),
        parent_observation_id=state.get("parent_observation_id", ""),
        metadata={
            "doc_type": doc_type,
            "media_type": media_type,
            "document_id": document_id,
            "doc_size_bytes": len(doc_file) if doc_file else 0,
        },
    ) as span_info:
        extractor = DocumentExtractor(anthropic_api_key=settings.copilot_anthropic_api_key)

        try:
            if media_type == "application/pdf":
                page_words = _extract_page_words(doc_file)
            else:
                page_words = _extract_page_words_from_image(doc_file)
        except Exception:
            logger.debug("Could not extract page words for bbox search")

        if doc_type == "lab_pdf":
            report = extractor.extract_lab(doc_file, document_id=document_id, media_type=media_type)
            if report is not None:
                extracted_data = report.model_dump(mode="json")
                for result in extracted_data.get("results", []):
                    if "source_citation" in result:
                        citations.append(result["source_citation"])
        elif doc_type == "intake_form":
            form = extractor.extract_intake(doc_file, document_id=document_id, media_type=media_type)
            if form is not None:
                extracted_data = form.model_dump(mode="json")
                if "source_citation" in extracted_data:
                    citations.append(extracted_data["source_citation"])
                # For image intake forms, OCR-based bbox lookup in the synthesizer
                # is unreliable on photos of paper forms. Ask Claude Vision to
                # locate each populated section directly so per-field citations
                # render with the correct overlay.
                try:
                    field_bboxes = extractor.extract_intake_field_bboxes(
                        file_bytes=doc_file,
                        media_type=media_type,
                        extracted_data=extracted_data,
                    )
                except Exception:
                    logger.exception("Vision-based intake field bbox extraction failed")
                    field_bboxes = {}
                if field_bboxes:
                    extracted_data["_field_bboxes"] = field_bboxes

        # Surface the extraction outcome (success/failure + key counts) on
        # the span so failed extractions are easy to find in the UI without
        # opening the trace.
        span = span_info.get("span")
        if span is not None:
            try:
                if extracted_data is not None:
                    output = {
                        "extracted": True,
                        "doc_type": doc_type,
                        "result_count": len(extracted_data.get("results", []) or []),
                        "page_word_pages": len(page_words),
                    }
                else:
                    output = {"extracted": False, "doc_type": doc_type}
                span.update(output=output)
            except Exception:  # noqa: BLE001 — telemetry must never break the graph
                pass

    latency_ms = int((time.time() - t0) * 1000)

    trace_entry = {
        "node": "intake_extractor",
        "decision": None,
        "reason": f"Extracted {doc_type}" if extracted_data else f"Failed to extract {doc_type}",
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "latency_ms": latency_ms,
    }

    tool_trace = list(state.get("tool_trace", []))
    tool_trace.append(trace_entry)

    # Embed page_words inside extracted_data so they survive the PHP round-trip
    # (PHP stores extracted_data and sends it back as previous_extractions on chat)
    if extracted_data is not None and page_words:
        extracted_data["_page_words"] = page_words

    return {
        **state,
        "extracted_data": extracted_data,
        "page_words": page_words,
        "citations": citations,
        "tool_trace": tool_trace,
    }
