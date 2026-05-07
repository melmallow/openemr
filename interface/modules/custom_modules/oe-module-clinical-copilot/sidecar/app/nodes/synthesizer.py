"""Synthesizer node: generates final grounded answer from extracted data + evidence."""

import json
import re
import time
from datetime import datetime, timezone

from anthropic import Anthropic

from app.config import settings
from app.extraction.document_extractor import _find_bbox_for_quote
from app.state import CopilotState

_SYSTEM_PROMPT = """\
You are a Clinical Co-Pilot assistant. Generate a grounded clinical summary based on the
patient data and guideline evidence provided.

Rules:
1. Every clinical claim MUST cite its source using a [[cite:N]] anchor (N is a sequential
   integer starting at 1).
2. If data is missing or uncertain, say so explicitly.
3. Never fabricate data, diagnoses, or recommendations.
4. Be concise and clinically actionable.

Response format — you MUST use these three sections in this order:

## Patient Data
Facts from the patient's record or uploaded documents. Every factual claim must end
with a citation anchor: [[cite:N]].

## Clinical Guidelines
Evidence from clinical guidelines relevant to this patient's situation. Every guideline
claim must end with [[cite:N]].

## Recommendations
Your clinical recommendations that synthesize patient data and guideline evidence.
Reference prior citations with [[cite:N]] where relevant.

After the three sections, emit a JSON citation map fenced as shown below. Every [[cite:N]]
anchor in the text above MUST have a matching entry. Use the exact field names shown.

```citations
[
  {"cite_id": 1, "source_type": "patient_document", "source_id": "42",
   "page_or_section": 1, "field_or_chunk_id": "hemoglobin_a1c",
   "quote_or_value": "HbA1c 8.2%"},
  {"cite_id": 2, "source_type": "guideline", "source_id": "ada-standards-2024.pdf",
   "page_or_section": 12, "field_or_chunk_id": "ada-standards-2024_12",
   "quote_or_value": "A1c target <7% for most adults with diabetes"}
]
```

source_type must be one of: "patient_document", "guideline", "ehr_record".
For patient documents, use the document ID from the Source Documents list as source_id.
For guidelines, use the source filename as source_id.
For ehr_record (data from the OpenEMR patient record such as allergies, medications,
problems, vitals), use "OpenEMR" as source_id.
field_or_chunk_id should identify the specific data point (e.g., test name, chunk index).
quote_or_value is the exact text or value from the source.
"""


def synthesizer(state: CopilotState) -> CopilotState:
    """Generate the final grounded answer."""
    t0 = time.time()

    client = Anthropic(api_key=settings.copilot_anthropic_api_key)

    # Build context from patient data, extracted data, and evidence
    context_parts: list[str] = []

    # Document references — tell the model which source documents exist
    doc_refs = state.get("document_references", [])
    if doc_refs:
        context_parts.append("## Source Documents on File")
        context_parts.append(
            "These documents have been uploaded and extracted for this patient. "
            "Reference these documents using [[cite:N]] anchors and include them in the citations block."
        )
        for doc in doc_refs:
            doc_type = "Lab Report" if doc.get("category") == "Lab Report" else "Intake Form"
            context_parts.append(
                f"  - Doc #{doc.get('id', '?')} | {doc.get('name', 'Unknown')} | "
                f"{doc_type} | {doc.get('date', '')}"
            )
        context_parts.append("")

    if state.get("patient_context"):
        context_parts.append("## Patient Record (from OpenEMR)")
        context_parts.append(state["patient_context"])

    if state.get("extracted_data"):
        context_parts.append("## Extracted Document Data")
        context_parts.append(_format_extracted_data(state["extracted_data"]))

    if state.get("evidence_chunks"):
        context_parts.append("## Clinical Guideline Evidence")
        for i, chunk in enumerate(state["evidence_chunks"], 1):
            guideline = chunk.get("guideline", "Unknown")
            text = chunk.get("text", "")
            score = chunk.get("relevance_score", 0)
            context_parts.append(f"[Evidence {i} | {guideline} | relevance={score:.2f}]")
            context_parts.append(text[:500])
            context_parts.append("")

    context = "\n".join(context_parts)
    user_message = state.get("user_message", "")

    response = client.messages.create(
        model="claude-sonnet-4-20250514",
        max_tokens=2048,
        system=_SYSTEM_PROMPT,
        messages=[
            {
                "role": "user",
                "content": f"Patient question: {user_message}\n\n{context}",
            }
        ],
    )

    raw_answer = response.content[0].text if response.content else "Unable to generate response."

    # Parse structured citations from the LLM response
    narrative, llm_citations = _parse_citation_block(raw_answer)

    # Enrich LLM-emitted citations with bbox data from stored extractions
    extracted_data = state.get("extracted_data")
    # page_words can come from state (upload flow) or embedded in extracted_data (chat flow)
    page_words = state.get("page_words") or (
        extracted_data.get("_page_words", []) if extracted_data else []
    )
    if llm_citations:
        enriched_citations = _enrich_citations_with_bboxes(llm_citations, extracted_data, page_words)
    else:
        # Fallback: use the existing extraction-based citation builder
        enriched_citations = _extract_document_citations(extracted_data, doc_refs)
        # Strip [[cite:N]] anchors from narrative since they have no matching metadata
        narrative = re.sub(r"\[\[cite:\d+\]\]", "", narrative).strip()

    latency_ms = int((time.time() - t0) * 1000)

    trace_entry = {
        "node": "synthesizer",
        "decision": None,
        "reason": f"Generated {len(narrative)} char response",
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "latency_ms": latency_ms,
    }

    tool_trace = list(state.get("tool_trace", []))
    tool_trace.append(trace_entry)

    # Merge guideline citations from evidence_retriever with document citations
    all_citations = list(state.get("citations", []))
    all_citations.extend(enriched_citations)

    return {
        **state,
        "final_answer": narrative,
        "citations": all_citations,
        "tool_trace": tool_trace,
    }


def _format_extracted_data(data: dict) -> str:
    """Format extracted data for the synthesis prompt, including source citations."""
    parts: list[str] = []

    if "results" in data:
        parts.append("Lab Results:")
        for r in data["results"]:
            flag = " [ABNORMAL]" if r.get("abnormal_flag") else ""
            line = (
                f"  - {r.get('test_name', '?')}: {r.get('value', '?')} {r.get('unit', '')}"
                f" (ref: {r.get('reference_range', '?')}){flag}"
            )
            cite = r.get("source_citation", {})
            if cite and cite.get("source_id"):
                line += f"  [from doc {cite['source_id']}]"
            parts.append(line)

    if "chief_concern" in data:
        parts.append(f"Chief Concern: {data['chief_concern']}")

    if "current_medications" in data:
        parts.append("Medications:")
        for med in data["current_medications"]:
            detail = f"{med.get('name', '?')} {med.get('dose', '')} {med.get('frequency', '')}".strip()
            extras = []
            if med.get("route"):
                extras.append(med["route"])
            if med.get("reason"):
                extras.append(f"for {med['reason']}")
            if med.get("rxnorm"):
                extras.append(f"RxNorm:{med['rxnorm']}")
            if extras:
                detail += f" ({', '.join(extras)})"
            parts.append(f"  - {detail}")

    if "allergies" in data:
        parts.append("Allergies:")
        for a in data["allergies"]:
            detail = f"{a.get('substance', '?')}: {a.get('reaction', '?')}"
            if a.get("severity"):
                detail += f" [{a['severity']}]"
            parts.append(f"  - {detail}")

    if data.get("active_problems"):
        parts.append("Active Problems:")
        for p in data["active_problems"]:
            detail = p.get("condition", "?")
            codes = []
            if p.get("icd10"):
                codes.append(p["icd10"])
            if p.get("snomed_code"):
                codes.append(f"SNOMED:{p['snomed_code']}")
            if codes:
                detail += f" ({', '.join(codes)})"
            parts.append(f"  - {detail}")

    if data.get("surgical_history"):
        parts.append("Surgical History:")
        for s in data["surgical_history"]:
            parts.append(f"  - {s}")

    if data.get("social_history"):
        sh = data["social_history"]
        sh_parts = []
        if sh.get("tobacco"):
            sh_parts.append(f"Tobacco: {sh['tobacco']}")
        if sh.get("alcohol"):
            sh_parts.append(f"Alcohol: {sh['alcohol']}")
        if sh.get("exercise"):
            sh_parts.append(f"Exercise: {sh['exercise']}")
        if sh.get("occupation"):
            sh_parts.append(f"Occupation: {sh['occupation']}")
        if sh_parts:
            parts.append("Social History: " + "; ".join(sh_parts))

    if data.get("family_history"):
        parts.append("Family History:")
        for f in data["family_history"]:
            parts.append(f"  - {f.get('relation', '?')}: {f.get('condition', '?')}")

    return "\n".join(parts)


def _parse_citation_block(raw_response: str) -> tuple[str, list[dict]]:
    """Split LLM response into narrative + structured citation list.

    Looks for a fenced ```citations block at the end of the response.
    Returns (narrative_with_cite_anchors, parsed_citation_list).
    On parse failure, returns the raw text (with ```citations fence stripped)
    and an empty list.
    """
    pattern = r"```citations\s*\n(.*?)```"
    match = re.search(pattern, raw_response, re.DOTALL)
    if not match:
        return raw_response, []

    narrative = raw_response[: match.start()].rstrip()
    json_text = match.group(1).strip()

    try:
        citations = json.loads(json_text)
    except (json.JSONDecodeError, ValueError):
        return narrative, []

    if not isinstance(citations, list):
        return narrative, []

    return narrative, citations


def _enrich_citations_with_bboxes(
    citations: list[dict],
    extracted_data: dict | None,
    page_words: list[dict] | None = None,
) -> list[dict]:
    """Attach PDF bounding-box data to patient-document citations.

    Strategy (in priority order):
    1. Exact match on (source_id, field_or_chunk_id) from extraction results
    2. Search for quote_or_value text in PDF page words via _find_bbox_for_quote
    3. Fallback to first bbox from the same document
    """
    bbox_lookup: dict[tuple[str, str], dict] = {}
    doc_bboxes: dict[str, list[dict]] = {}  # source_id → [bbox, ...]

    if extracted_data:
        def _index_citation(cite: dict, fallback_field: str = "") -> None:
            if not cite or not isinstance(cite, dict):
                return
            source_id = str(cite.get("source_id", ""))
            field_id = cite.get("field_or_chunk_id", fallback_field)
            if source_id and cite.get("bbox"):
                bbox_lookup[(source_id, field_id)] = cite["bbox"]
                doc_bboxes.setdefault(source_id, []).append(cite["bbox"])

        # Index per-result citations (lab reports)
        for result in extracted_data.get("results", []):
            _index_citation(result.get("source_citation"), result.get("test_name", ""))

        # Index top-level citation (intake forms)
        _index_citation(extracted_data.get("source_citation"), "intake_form")

    for citation in citations:
        if citation.get("source_type") != "patient_document":
            continue
        sid = str(citation.get("source_id", ""))
        key = (sid, citation.get("field_or_chunk_id", ""))
        bbox = bbox_lookup.get(key)

        # Try searching for the quote text in the PDF page words
        if bbox is None and page_words:
            quote = citation.get("quote_or_value", "")
            found = _find_bbox_for_quote(quote, page_words)
            if found:
                bbox = found.model_dump()

        # Fallback: use first bbox from same document
        if bbox is None:
            fallback = doc_bboxes.get(sid, [])
            bbox = fallback[0] if fallback else None
        citation["bbox"] = bbox

    return citations


def _extract_document_citations(
    extracted_data: dict | None,
    doc_refs: list[dict],
) -> list[dict]:
    """Build citation entries from extracted document data (labs, intake).

    These complement the guideline citations added by evidence_retriever,
    linking patient-specific facts back to the source PDF.
    """
    if not extracted_data:
        return []

    # Build a quick lookup: doc_id → doc name
    doc_names: dict[str, str] = {}
    for d in doc_refs:
        doc_id = str(d.get("id", ""))
        if doc_id:
            doc_names[doc_id] = d.get("name", f"Document {doc_id}")

    citations: list[dict] = []
    seen: set[str] = set()

    # Lab result citations
    for r in extracted_data.get("results", []):
        cite = r.get("source_citation")
        if not cite or not isinstance(cite, dict):
            continue
        key = f"{cite.get('source_type', '')}:{cite.get('source_id', '')}:{cite.get('quote_or_value', '')[:50]}"
        if key in seen:
            continue
        seen.add(key)
        source_id = str(cite.get("source_id", ""))
        citations.append({
            "source_type": "patient_document",
            "source_id": source_id,
            "document_name": doc_names.get(source_id, f"Document {source_id}"),
            "page_or_section": cite.get("page_or_section", ""),
            "field_or_chunk_id": cite.get("field_or_chunk_id", r.get("test_name", "")),
            "quote_or_value": cite.get("quote_or_value", ""),
            "bbox": cite.get("bbox"),
        })

    # Intake-level citation (single top-level citation for intake forms)
    intake_cite = extracted_data.get("source_citation")
    if intake_cite and isinstance(intake_cite, dict):
        source_id = str(intake_cite.get("source_id", ""))
        citations.append({
            "source_type": "patient_document",
            "source_id": source_id,
            "document_name": doc_names.get(source_id, f"Document {source_id}"),
            "page_or_section": intake_cite.get("page_or_section", ""),
            "field_or_chunk_id": intake_cite.get("field_or_chunk_id", "intake_form"),
            "quote_or_value": intake_cite.get("quote_or_value", ""),
            "bbox": intake_cite.get("bbox"),
        })

    return citations
