"""Synthesizer node: generates final grounded answer from extracted data + evidence."""

import json
import logging
import re
import time
from datetime import datetime, timezone

from anthropic import Anthropic

from app.config import settings
from app.eval_outcome import evaluate_live
from app.extraction.document_extractor import _find_bbox_for_quote
from app.extraction.schemas import BoundingBox
from app.observability import log_eval_scores, trace_generation
from app.state import CopilotState

logger = logging.getLogger(__name__)

# Strips a single trailing parenthetical group from a quote, e.g.
# "Myocardial infarction (heart attack)" → "Myocardial infarction".
# Used as a fallback when literal substring search fails because the
# parenthetical wrapped onto a different visual line in the PDF.
_STRIP_TRAILING_PAREN_RE = re.compile(r"\s*\([^)]*\)\s*$")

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

IMPORTANT — source_type selection priority:
- If a fact appears in the "Extracted Document Data" section AND a matching document
  exists in the "Source Documents on File" list, you MUST use "patient_document" with
  the numeric document ID from that list. This is required so the UI can open the PDF
  viewer with a bounding-box highlight over the cited text.
- Use "ehr_record" ONLY for facts that come exclusively from the "Patient Record
  (from OpenEMR)" section and do NOT appear in any uploaded document.
- Use "guideline" for clinical guideline evidence.

For patient documents, use the numeric document ID from the Source Documents list as source_id.
For guidelines, use the source filename as source_id.
For ehr_record, use "OpenEMR" as source_id.
field_or_chunk_id should identify the specific data point (e.g., test name, chunk index).
quote_or_value is a SHORT exact quote or value from the source (max ~30 words). For lab
results use just the test name and value, e.g. "Hemoglobin A1c 8.2%". Do NOT include
reference ranges, flags, or full paragraphs in quote_or_value.

IMPORTANT — per-field citations:
- Use a DIFFERENT cite_id for each distinct data field, even when multiple fields come
  from the same source document. For example, if an intake form provides chief concern,
  medications, and allergies, each should get its own cite_id with its own
  field_or_chunk_id (e.g. "chief_concern", "current_medications", "allergies").
- Do NOT reuse the same cite_id for claims about different data fields.
- The field identifiers in the Extracted Document Data section (shown as [field: ...])
  tell you which field_or_chunk_id to use in the citation map.
"""


def synthesizer(state: CopilotState) -> CopilotState:
    """Generate the final grounded answer."""
    t0 = time.time()

    # Low-confidence refusal for prognostic queries
    PROGNOSTIC_MIN_SCORE = 0.3
    retrieval_collection = state.get("retrieval_collection", "guidelines")
    if retrieval_collection in ("prognosis", "both"):
        hit_count = state.get("retrieval_hit_count", 0)
        top_scores = state.get("top_k_scores", [])
        if hit_count == 0 or (top_scores and all(s < PROGNOSTIC_MIN_SCORE for s in top_scores)):
            refusal_msg = (
                "I don't have sufficient prognostic reference data to answer this question "
                "reliably. Please consult clinical references or the patient's care team "
                "for prognosis information."
            )
            trace_entry = {
                "node": "synthesizer",
                "decision": None,
                "reason": f"Low-confidence prognostic refusal (hits={hit_count}, top_score={top_scores[0] if top_scores else 0})",
                "timestamp": datetime.now(timezone.utc).isoformat(),
                "latency_ms": 0,
            }
            tool_trace = list(state.get("tool_trace", []))
            tool_trace.append(trace_entry)
            return {
                **state,
                "final_answer": refusal_msg,
                "tool_trace": tool_trace,
            }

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

    # Wrap the Anthropic call in a LangFuse generation so the actual model
    # latency, token counts, and auto-computed cost surface in the Tracing
    # UI. Token usage is unknown until the response returns, so it's
    # attached via gen.update() before the context manager exits.
    model_name = "claude-sonnet-4-20250514"
    with trace_generation(
        name="synthesizer_llm",
        model=model_name,
        parent_id=state.get("request_id", ""),
        parent_observation_id=state.get("parent_observation_id", ""),
        metadata={
            "request_id": state.get("request_id", ""),
            "retrieval_hit_count": state.get("retrieval_hit_count"),
            "top_k_scores": state.get("top_k_scores"),
            "extraction_confidence": state.get("extraction_confidence"),
        },
    ) as gen_info:
        response = client.messages.create(
            model=model_name,
            max_tokens=4096,
            system=_SYSTEM_PROMPT,
            messages=[
                {
                    "role": "user",
                    "content": f"Patient question: {user_message}\n\n{context}",
                }
            ],
        )

        raw_answer = response.content[0].text if response.content else "Unable to generate response."

        input_tokens = response.usage.input_tokens if response.usage else 0
        output_tokens = response.usage.output_tokens if response.usage else 0

        # Push the realised token counts onto the generation so cost
        # auto-computation works. Anthropic occasionally rewrites the model
        # alias in the response (e.g. dated suffix) — prefer that over the
        # alias we sent so cost lookups match LangFuse's pricing table.
        gen = gen_info.get("generation")
        if gen is not None:
            try:
                gen.update(
                    model=response.model,
                    usage_details={"input": input_tokens, "output": output_tokens},
                )
            except Exception:  # noqa: BLE001 — telemetry must never break the graph
                pass

    # Parse structured citations from the LLM response
    narrative, llm_citations = _parse_citation_block(raw_answer)
    if llm_citations:
        narrative = _strip_legacy_source_labels(narrative)

    # Enrich LLM-emitted citations with bbox data from stored extractions
    extracted_data = state.get("extracted_data")
    # page_words can come from state (upload flow) or embedded in extracted_data (chat flow)
    page_words = state.get("page_words") or (
        extracted_data.get("_page_words", []) if extracted_data else []
    )
    logger.info(
        "bbox enrichment: page_words=%d pages, doc_refs=%d, llm_citations=%d",
        len(page_words) if page_words else 0,
        len(doc_refs),
        len(llm_citations),
    )
    if llm_citations:
        enriched_citations = _enrich_citations_with_bboxes(llm_citations, extracted_data, page_words, doc_refs)
        bbox_count = sum(1 for c in enriched_citations if c.get("bbox"))
        logger.info("bbox enrichment: %d/%d citations got bbox", bbox_count, len(enriched_citations))
        for c in enriched_citations:
            if c.get("source_type") == "patient_document":
                logger.info(
                    "  cite %s: field=%s quote=%.50s bbox=%s",
                    c.get("cite_id"), c.get("field_or_chunk_id"),
                    c.get("quote_or_value", ""), "YES" if c.get("bbox") else "NO",
                )
    else:
        # Fallback: use the existing extraction-based citation builder
        enriched_citations = _extract_document_citations(extracted_data, doc_refs)
        # Strip [[cite:N]] anchors from narrative since they have no matching metadata
        narrative = re.sub(r"\[\[cite:\d+\]\]", "", narrative).strip()

    latency_ms = int((time.time() - t0) * 1000)

    # Merge guideline citations from evidence_retriever with document citations
    all_citations = list(state.get("citations", []))
    all_citations.extend(enriched_citations)

    # ── Per-encounter eval outcome ────────────────────────────────────────────
    # Run deterministic quality checks against the live response and push each
    # as a named LangFuse score so they appear alongside cost and latency in
    # the Tracing UI.  Also carried in tool_trace back to the PHP orchestrator.
    outcome = evaluate_live(
        final_answer=narrative,
        citations=all_citations,
        extracted_data=state.get("extracted_data"),
        evidence_chunks=state.get("evidence_chunks", []),
        doc_type=state.get("doc_type"),
    )
    log_eval_scores(state.get("request_id", ""), outcome)
    if outcome.get("failures"):
        logger.info("eval_outcome failures: %s", outcome["failures"])

    trace_entry = {
        "node": "synthesizer",
        "decision": None,
        "reason": f"Generated {len(narrative)} char response",
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "latency_ms": latency_ms,
        "input_tokens": input_tokens,
        "output_tokens": output_tokens,
        "model": response.model,
        "eval_outcome": outcome,
    }

    tool_trace = list(state.get("tool_trace", []))
    tool_trace.append(trace_entry)

    return {
        **state,
        "final_answer": narrative,
        "citations": all_citations,
        "tool_trace": tool_trace,
        "eval_outcome": outcome,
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
        parts.append(f"Chief Concern [field: chief_concern]: {data['chief_concern']}")

    if "current_medications" in data:
        parts.append("Medications [field: current_medications]:")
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
        parts.append("Allergies [field: allergies]:")
        for a in data["allergies"]:
            detail = f"{a.get('substance', '?')}: {a.get('reaction', '?')}"
            if a.get("severity"):
                detail += f" [{a['severity']}]"
            parts.append(f"  - {detail}")

    if data.get("active_problems"):
        parts.append("Active Problems [field: active_problems]:")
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
        parts.append("Surgical History [field: surgical_history]:")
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
            parts.append("Social History [field: social_history]: " + "; ".join(sh_parts))

    if data.get("family_history"):
        parts.append("Family History [field: family_history]:")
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


def _strip_legacy_source_labels(text: str) -> str:
    """Remove legacy 'Source: ...' labels from structured-citation narratives."""
    cleaned = text
    # Remove bracketed markers: [Source: ...]
    cleaned = re.sub(r"\[\s*Source:\s*[^\]]+\]", "", cleaned, flags=re.IGNORECASE)
    # Remove inline labels, e.g. "Source: Problem List" in sentence text.
    cleaned = re.sub(
        r"(^|[\s(])Source:\s*(?:Doc\s*#\d+\s*-\s*)?[^\[\]\n,.;:)]*(?=(?:\s*\[\[cite:[\d,\s]+\]\])|[,\.;:)\]]|$)",
        r"\1",
        cleaned,
        flags=re.IGNORECASE,
    )
    # Normalize spacing after source-label removal.
    cleaned = re.sub(r"\s+([,\.;:)])", r"\1", cleaned)
    cleaned = re.sub(r"([(\[])\s+", r"\1", cleaned)
    cleaned = re.sub(r"[ \t]{2,}", " ", cleaned)
    cleaned = re.sub(r"\n{3,}", "\n\n", cleaned)
    return cleaned.strip()


def _fuzzy_find_bbox(
    quote: str,
    page_words: list[dict],
    exclude: list[dict] | None = None,
) -> BoundingBox | None:
    """Try to locate a quote in PDF page words with progressive fallbacks.

    Attempts in order:
    1. Full quote
    2. Quote stripped of trailing parentheticals, e.g. "(INR-adjusted)"
    3. Comma-separated fragments in reverse order (most recent value last)
       with date and flag markers stripped

    ``exclude`` lets callers reject matches that overlap with regions
    already claimed by another field (e.g. the medications-table row band)
    so a fuzzy fallback for an active_problems citation can't end up
    pointing at a medication's REASON column.
    """
    if not quote or not page_words:
        return None

    # 1. Full quote
    found = _find_bbox_for_quote(quote, page_words, exclude=exclude)
    if found:
        return found

    # 2. Strip trailing parenthetical
    stripped = re.sub(r"\s*\([^)]*\)\s*$", "", quote).strip()
    if stripped and stripped != quote:
        found = _find_bbox_for_quote(stripped, page_words, exclude=exclude)
        if found:
            return found

    # 3. Comma-separated fragments (reverse: most recent value first)
    fragments = [f.strip() for f in quote.split(",") if f.strip()]
    if len(fragments) > 1:
        for frag in reversed(fragments):
            clean = re.sub(r"\([^)]*\)", "", frag).strip()
            clean = re.sub(r"\[(?:HIGH|LOW|ABNORMAL|NORMAL)\]:?", "", clean, flags=re.IGNORECASE).strip()
            if len(clean) >= 5:
                found = _find_bbox_for_quote(clean, page_words, exclude=exclude)
                if found:
                    return found

    # 4. Strip punctuation/brackets and try cleaned text
    #    e.g. "Penicillin: Hives all over body (Wheal) [Moderate]" → "Penicillin Hives all over body"
    cleaned = re.sub(r"\[.*?\]", "", quote)       # strip [Moderate] etc.
    cleaned = re.sub(r"\(.*?\)", "", cleaned)      # strip (Wheal) etc.
    cleaned = re.sub(r"[:\-;,]+", " ", cleaned)   # strip colons, dashes, semicolons
    cleaned = re.sub(r"\s+", " ", cleaned).strip()
    if cleaned and cleaned != quote and len(cleaned) >= 5:
        found = _find_bbox_for_quote(cleaned, page_words, exclude=exclude)
        if found:
            return found

    # 5. Try significant word sequences (first 3+ consecutive words, min 8 chars)
    words = [w for w in cleaned.split() if len(w) >= 2]
    if len(words) >= 2:
        for size in range(min(len(words), 4), 1, -1):
            substr = " ".join(words[:size])
            if len(substr) >= 8:
                found = _find_bbox_for_quote(substr, page_words, exclude=exclude)
                if found:
                    return found

    # 6. Numeric values — lab results like "8.2", "152" are typically unique on the page
    #    Skip 4-digit years (1900–2099) — they appear everywhere and cause false matches
    #    Require whole-token matches (whole_word=True) so a needle like
    #    "38" doesn't match the "38" hidden inside a longer code such as
    #    SNOMED "763875007" or RxNorm "861007".
    numbers = re.findall(r"\d+\.?\d*", quote)
    for num in numbers:
        if len(num) < 2:
            continue
        if re.fullmatch(r"(?:19|20)\d{2}", num):
            continue  # skip years
        found = _find_bbox_for_quote(num, page_words, exclude=exclude, whole_word=True)
        if found:
            return found

    return None


def _slugify_field_id(value: str) -> str:
    """Normalize field IDs/test names to a stable snake_case-like key."""
    lowered = str(value or "").strip().lower()
    lowered = re.sub(r"[^a-z0-9]+", "_", lowered)
    lowered = re.sub(r"_+", "_", lowered).strip("_")
    return lowered


def _field_aliases(field_id: str, fallback_field: str = "") -> set[str]:
    """Generate equivalent field IDs used across extraction and LLM outputs."""
    aliases: set[str] = set()
    for raw in (field_id, fallback_field):
        slug = _slugify_field_id(raw)
        if not slug:
            continue
        aliases.add(slug)
        aliases.add(slug.replace("_mdrd", ""))
        if slug.endswith("_result"):
            aliases.add(slug[:-7])
        if slug.endswith("_value"):
            aliases.add(slug[:-6])
    aliases.discard("")
    return aliases


def _extract_numeric_tokens(text: str) -> list[str]:
    """Extract stable numeric tokens for lab-value fallback matching."""
    tokens: list[str] = []
    for token in re.findall(r"\d+\.?\d*", text or ""):
        if len(token) < 2:
            continue
        if re.fullmatch(r"(?:19|20)\d{2}", token):
            continue
        if token not in tokens:
            tokens.append(token)
    return tokens


def _union_bbox_dicts(a: dict, b: dict) -> dict:
    """Merge two bbox dicts on the same page into the smallest enclosing rect.

    Used when a single intake-form field (e.g. ``current_medications``) maps
    to many values whose word boxes are scattered across multiple rows; the
    LLM citation that references the section gets a single bbox covering the
    whole block instead of just the first row.

    If the bboxes live on different pages or one is missing, the more
    complete one wins — we cannot meaningfully union across pages.
    """
    if not isinstance(a, dict):
        return b
    if not isinstance(b, dict):
        return a
    if a.get("page") != b.get("page"):
        return a
    return {
        "page": a.get("page", 0),
        "x0": min(float(a.get("x0", 0.0)), float(b.get("x0", 0.0))),
        "y0": min(float(a.get("y0", 0.0)), float(b.get("y0", 0.0))),
        "x1": max(float(a.get("x1", 0.0)), float(b.get("x1", 0.0))),
        "y1": max(float(a.get("y1", 0.0)), float(b.get("y1", 0.0))),
        "page_width": a.get("page_width") or b.get("page_width"),
        "page_height": a.get("page_height") or b.get("page_height"),
    }


def _collect_intake_field_values(extracted_data: dict) -> list[tuple[str, list[str]]]:
    """Return (field_id, [searchable_text, ...]) tuples for unambiguous intake fields.

    Multi-value fields (medications, allergies, family history, surgical
    history) keep ALL their values so the caller can union the resulting
    bboxes into a single enclosing rectangle.
    """
    items: list[tuple[str, list[str]]] = []

    chief_concern = extracted_data.get("chief_concern", "")
    if chief_concern:
        items.append(("chief_concern", [str(chief_concern)]))

    substances = [
        a.get("substance", "")
        for a in extracted_data.get("allergies", []) or []
        if isinstance(a, dict) and a.get("substance")
    ]
    if substances:
        items.append(("allergies", substances))

    med_names = [
        m.get("name", "")
        for m in extracted_data.get("current_medications", []) or []
        if isinstance(m, dict) and m.get("name")
    ]
    if med_names:
        items.append(("current_medications", med_names))

    family_entries = [
        f"{f.get('relation', '')} {f.get('condition', '')}".strip()
        for f in extracted_data.get("family_history", []) or []
        if isinstance(f, dict)
    ]
    family_entries = [e for e in family_entries if e]
    if family_entries:
        items.append(("family_history", family_entries))

    surgical = [
        s for s in extracted_data.get("surgical_history", []) or []
        if isinstance(s, str) and s
    ]
    if surgical:
        items.append(("surgical_history", surgical))

    return items


def _row_band_for_exclusion(bbox: dict) -> dict:
    """Expand a bbox into the full-width horizontal band it occupies.

    Pass-2 exclusion uses 2D overlap, but pass-1 fields like
    ``current_medications`` only claim the medication-name column. That
    leaves columns to the right (e.g. the REASON column of a meds table)
    open for pass-2 active_problems matches to latch onto, even though
    they're on the same row as a medication and almost certainly the
    wrong location for a problem-list highlight.

    By widening the exclusion to a full-width band at the union's
    y-range, pass 2 will skip every column on the same rows as the
    pass-1 union — preventing cross-column collisions like
    "Atrial fibrillation" inside the Warfarin row's REASON cell being
    chosen for the active_problems citation.
    """
    if not isinstance(bbox, dict):
        return bbox
    page_width = bbox.get("page_width") or 1_000_000.0
    return {
        "page": bbox.get("page", 0),
        "x0": 0.0,
        "y0": float(bbox.get("y0", 0.0)),
        "x1": float(page_width),
        "y1": float(bbox.get("y1", 0.0)),
    }


def _index_intake_field_bboxes(
    extracted_data: dict,
    source_id: str,
    page_words: list[dict],
    bbox_lookup: dict[tuple[str, str], dict],
    doc_bboxes: dict[str, list[dict]],
) -> list[dict]:
    """Pre-compute per-field bboxes for intake form fields.

    Searches the actual extracted text values in the PDF page words so that
    LLM citations with field_or_chunk_id like "chief_concern", "allergies",
    etc. can get exact bboxes without fuzzy matching.

    For multi-value fields (medications, allergies, family history,
    surgical history, active problems), all matching word boxes are unioned
    into a single enclosing rectangle so a citation that references the
    whole section highlights the whole block — not just the first row.

    Fields that may share text with other sections (e.g. active_problems vs
    family_history) are processed in two passes: unambiguous fields first,
    then ambiguous fields with exclusion of already-claimed regions. The
    exclusion zone is the full-width row band of pass-1 unions, not the
    union itself, so pass 2 can't latch onto same-row text in a different
    column (e.g. the REASON cell next to a medication name).

    Returns the row-band exclusion zones derived from this source. The
    caller threads them into ``_fuzzy_find_bbox`` later so quote-based
    fallbacks can't sneak around the row-band exclusion either.
    """
    # The bbox we actually store in bbox_lookup stays the tight union of
    # matched words. exclusion_zones is the wider row-band derivation used
    # only for "don't pick this region again" checks during pass 2.
    exclusion_zones: list[dict] = []

    for field_id, texts in _collect_intake_field_values(extracted_data):
        key = (source_id, field_id)
        if key in bbox_lookup:
            continue

        union: dict | None = None
        for text in texts:
            found = _find_bbox_for_quote(text, page_words)
            if found is None:
                # Tabular forms (e.g. FAMILY HEALTH HISTORY) often wrap
                # parenthetical clarifications onto a second indented line:
                #
                #     Father  Myocardial infarction (heart   61  No  ...
                #                                    attack)
                #
                # pdfplumber emits words in geometric reading order, so the
                # running text becomes "...Myocardial infarction (heart 61
                # ... attack) Mother...", and the literal substring
                # "Father Myocardial infarction (heart attack)" never
                # matches. Stripping the trailing parenthetical lets the
                # head of the entry anchor to the row.
                stripped = _STRIP_TRAILING_PAREN_RE.sub("", text).strip()
                if stripped and stripped != text:
                    found = _find_bbox_for_quote(stripped, page_words)
            if found is None:
                continue
            bbox_dict = found.model_dump()
            union = bbox_dict if union is None else _union_bbox_dicts(union, bbox_dict)

        if union is not None:
            bbox_lookup[key] = union
            doc_bboxes.setdefault(source_id, []).append(union)
            exclusion_zones.append(_row_band_for_exclusion(union))

    # Pass 2: active_problems — condition names often overlap with
    # family_history entries (e.g. "Type 2 diabetes mellitus" may appear
    # in both) and frequently re-appear inside the medications-table
    # REASON column. Exclude full-width row bands claimed by pass 1, and
    # union all surviving condition matches into one enclosing bbox.
    problems_key = (source_id, "active_problems")
    if problems_key not in bbox_lookup:
        union: dict | None = None
        for problem in extracted_data.get("active_problems", []) or []:
            if not isinstance(problem, dict):
                continue
            condition = problem.get("condition", "")
            if not condition:
                continue
            found = _find_bbox_for_quote(condition, page_words, exclude=exclusion_zones)
            if found is None:
                continue
            bbox_dict = found.model_dump()
            union = bbox_dict if union is None else _union_bbox_dicts(union, bbox_dict)
            # Treat each match as claimed (also as a row band) so
            # subsequent active_problems lookups don't re-grab the same
            # region.
            exclusion_zones.append(_row_band_for_exclusion(bbox_dict))

        if union is not None:
            bbox_lookup[problems_key] = union
            doc_bboxes.setdefault(source_id, []).append(union)

    return exclusion_zones


def _enrich_citations_with_bboxes(
    citations: list[dict],
    extracted_data: dict | None,
    page_words: list[dict] | None = None,
    doc_refs: list[dict] | None = None,
) -> list[dict]:
    """Attach PDF bounding-box data to patient-document citations.

    Strategy (in priority order):
    1. Exact match on (source_id, field_or_chunk_id) from extraction results
    2. Search for quote_or_value text in PDF page words via _find_bbox_for_quote
    3. Fallback to first bbox from the same document

    Also reclassifies ehr_record citations as patient_document when the quoted
    text can be found in the PDF page words (the LLM sometimes misclassifies).
    """
    bbox_lookup: dict[tuple[str, str], dict] = {}
    doc_bboxes: dict[str, list[dict]] = {}  # source_id → [bbox, ...]
    value_bbox_by_source: dict[str, dict[str, dict | None]] = {}
    # Row-band exclusion zones produced while indexing intake fields. Used
    # to keep fuzzy quote fallbacks from highlighting same-row text in a
    # different column (e.g. an active_problems quote landing in a
    # medications-table REASON cell because that's the only place the
    # condition string appears verbatim in the PDF).
    exclusion_zones_by_source: dict[str, list[dict]] = {}

    # Build document name lookup from doc_refs
    doc_names: dict[str, str] = {}
    # Collect all known document IDs for ehr_record reclassification
    known_doc_ids: list[str] = []
    if doc_refs:
        for d in doc_refs:
            did = str(d.get("id", ""))
            if did:
                doc_names[did] = d.get("name", f"Document {did}")
                known_doc_ids.append(did)

    if extracted_data:
        def _index_citation(cite: dict, fallback_field: str = "") -> None:
            if not cite or not isinstance(cite, dict):
                return
            source_id = str(cite.get("source_id", "")).strip()
            if not source_id or not cite.get("bbox"):
                return

            bbox = cite["bbox"]
            field_id = str(cite.get("field_or_chunk_id", fallback_field))
            aliases = _field_aliases(field_id, fallback_field)
            if not aliases and field_id:
                aliases = {field_id}

            source_ids_for_index = [source_id]
            # Some extractor payloads store placeholders ("<will be provided>") rather than
            # the numeric OpenEMR doc ID. If there is exactly one uploaded document, map
            # that bbox to its numeric ID as well so downstream citations can resolve.
            if not source_id.isdigit() and len(known_doc_ids) == 1:
                source_ids_for_index.append(known_doc_ids[0])

            for sid in source_ids_for_index:
                for alias in aliases:
                    bbox_lookup[(sid, alias)] = bbox
                doc_bboxes.setdefault(sid, []).append(bbox)

        # Index per-result citations (lab reports)
        for result in extracted_data.get("results", []):
            _index_citation(result.get("source_citation"), result.get("test_name", ""))
            cite = result.get("source_citation") or {}
            bbox = cite.get("bbox")
            if not bbox:
                continue
            source_id = str(cite.get("source_id", "")).strip()
            source_ids_for_index = [source_id] if source_id else []
            if source_id and (not source_id.isdigit()) and len(known_doc_ids) == 1:
                source_ids_for_index.append(known_doc_ids[0])
            for sid in source_ids_for_index:
                source_map = value_bbox_by_source.setdefault(sid, {})
                for token in _extract_numeric_tokens(str(result.get("value", ""))):
                    if token not in source_map:
                        source_map[token] = bbox
                    elif source_map[token] != bbox:
                        source_map[token] = None

        # Index top-level citation (intake forms)
        _index_citation(extracted_data.get("source_citation"), "intake_form")

        # Build per-field bboxes for intake form fields by searching extracted values in page_words
        if page_words:
            top_cite = extracted_data.get("source_citation")
            intake_source_id = str(top_cite.get("source_id", "")) if top_cite else ""
            if intake_source_id:
                zones = _index_intake_field_bboxes(
                    extracted_data, intake_source_id, page_words, bbox_lookup, doc_bboxes
                )
                if zones:
                    exclusion_zones_by_source.setdefault(intake_source_id, []).extend(zones)
                    # Single-doc patients often see citations target the
                    # numeric OpenEMR doc id instead of the placeholder used
                    # at extraction time — mirror the zones onto that id too.
                    if (
                        not intake_source_id.isdigit()
                        and len(known_doc_ids) == 1
                    ):
                        exclusion_zones_by_source.setdefault(known_doc_ids[0], []).extend(zones)

        # Index Vision-derived per-field bboxes (image intake forms). This is
        # the path that fires for photo/scan uploads where OCR substring
        # matching can't reliably anchor each section, so we let Claude
        # Vision report each section's coordinates directly.
        #
        # Two shapes are accepted:
        #   1. _field_bboxes_by_doc: {doc_id: {field_id: bbox}} — produced by
        #      the PHP merge step so multi-document patients keep each
        #      document's coordinates intact.
        #   2. _field_bboxes: {field_id: bbox} — flat shape produced by a
        #      single fresh extraction (used by upload paths and tests). We
        #      attribute it to the intake citation's source_id, falling back
        #      to the sole uploaded doc when the LLM emitted a placeholder.
        if isinstance(extracted_data, dict):
            by_doc = extracted_data.get("_field_bboxes_by_doc")
            if isinstance(by_doc, dict):
                for doc_id_key, field_map in by_doc.items():
                    if not isinstance(field_map, dict):
                        continue
                    sid = str(doc_id_key).strip()
                    if not sid:
                        continue
                    for field_id, bbox_dict in field_map.items():
                        if not isinstance(bbox_dict, dict):
                            continue
                        aliases = _field_aliases(str(field_id)) or {str(field_id)}
                        for alias in aliases:
                            # Vision-derived bboxes are higher signal for
                            # image uploads than OCR fallback — let them win
                            # on collisions with previously indexed bboxes.
                            bbox_lookup[(sid, alias)] = bbox_dict
                        doc_bboxes.setdefault(sid, []).append(bbox_dict)

            flat = extracted_data.get("_field_bboxes")
            if isinstance(flat, dict) and flat:
                top_cite = extracted_data.get("source_citation") or {}
                intake_source_id = str(top_cite.get("source_id", "")).strip()
                source_ids_for_index = [intake_source_id] if intake_source_id else []
                if (
                    intake_source_id
                    and not intake_source_id.isdigit()
                    and len(known_doc_ids) == 1
                ):
                    source_ids_for_index.append(known_doc_ids[0])
                elif not intake_source_id and len(known_doc_ids) == 1:
                    source_ids_for_index.append(known_doc_ids[0])
                for field_id, bbox_dict in flat.items():
                    if not isinstance(bbox_dict, dict):
                        continue
                    aliases = _field_aliases(str(field_id)) or {str(field_id)}
                    for sid in source_ids_for_index:
                        for alias in aliases:
                            bbox_lookup[(sid, alias)] = bbox_dict
                        doc_bboxes.setdefault(sid, []).append(bbox_dict)

    # Reclassify misclassified ehr_record citations when quote is found in PDF.
    if page_words and known_doc_ids:
        reclass_exclude = exclusion_zones_by_source.get(known_doc_ids[0])
        for citation in citations:
            if citation.get("source_type") != "ehr_record":
                continue
            quote = citation.get("quote_or_value", "")
            if not quote:
                continue
            found = _fuzzy_find_bbox(quote, page_words, exclude=reclass_exclude)
            if found:
                citation["source_type"] = "patient_document"
                citation["source_id"] = known_doc_ids[0]
                citation["bbox"] = found.model_dump()
                citation["document_name"] = doc_names.get(known_doc_ids[0], "Document")

    for citation in citations:
        if citation.get("source_type") != "patient_document":
            continue
        sid = str(citation.get("source_id", ""))

        # Add document_name if not already set
        if not citation.get("document_name") and sid in doc_names:
            citation["document_name"] = doc_names[sid]

        # Skip if bbox already set (e.g. from reclassification above)
        if citation.get("bbox"):
            continue

        key = (sid, citation.get("field_or_chunk_id", ""))
        bbox = bbox_lookup.get(key)

        # Fallback: normalized field aliases for the same source.
        if bbox is None:
            for alias in _field_aliases(citation.get("field_or_chunk_id", "")):
                bbox = bbox_lookup.get((sid, alias))
                if bbox is not None:
                    break

        # Fallback: match by field_or_chunk_id alone (handles source_id mismatches)
        if bbox is None:
            fid = citation.get("field_or_chunk_id", "")
            if fid:
                aliases = _field_aliases(fid)
                for (_, lookup_fid), lookup_bbox in bbox_lookup.items():
                    if lookup_fid == fid or lookup_fid in aliases:
                        bbox = lookup_bbox
                        break

        # Try searching for the quote text in the PDF page words (with fuzzy fallbacks)
        if bbox is None and page_words:
            quote = citation.get("quote_or_value", "")
            if quote:
                found = _fuzzy_find_bbox(
                    quote, page_words, exclude=exclusion_zones_by_source.get(sid)
                )
                if found:
                    bbox = found.model_dump()

        # Fallback for stored document citations when page_words are unavailable:
        # map lab numeric values (e.g. 8.2, 152, 88) to pre-indexed extraction bboxes.
        if bbox is None:
            source_map = value_bbox_by_source.get(sid, {})
            for token in _extract_numeric_tokens(citation.get("quote_or_value", "")):
                candidate = source_map.get(token)
                if candidate:
                    bbox = candidate
                    break

        # No generic fallback — a wrong highlight is worse than no highlight.
        # Only set bbox when we have a precise match for this citation's text.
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
