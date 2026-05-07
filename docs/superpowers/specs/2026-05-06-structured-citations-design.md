# Structured Citations with Section Separation and Bbox Overlays

**Date:** 2026-05-06
**Status:** Draft
**Scope:** Synthesizer prompt, citation post-processing, frontend rendering

## Problem

When a clinician asks a recommendation question (e.g., "What is the recommendation
based on the lab report?"), the response:

1. Mixes patient-record facts and guideline evidence in a single narrative
2. Uses text-only inline citations (`[Source: Doc #42 - name]`) that lack
   machine-readable metadata
3. Does not link citations to PDF bounding-box overlays for uploaded documents

The requirement is:
- Every clinical claim must include machine-readable citation metadata:
  `{source_type, source_id, page_or_section, field_or_chunk_id, quote_or_value}`
- Visual PDF bounding-box overlay for patient document citations
- Every answer must separate patient-record facts from guideline evidence

## What Already Works

The infrastructure for all three requirements exists but isn't fully wired:

- **Graph architecture**: supervisor -> intake_extractor / evidence_retriever ->
  synthesizer (LangGraph) — working
- **Hybrid retrieval**: BM25 + Cohere dense + RRF + reranking — working
- **Citation schema**: `Citation(source_type, source_id, page_or_section,
  field_or_chunk_id, quote_or_value, bbox)` in `schemas.py` — defined
- **Routing**: "recommendation" triggers sidecar path via `needsEvidenceRetrieval()` — working
- **Previous extractions**: PHP passes stored extraction data (with bboxes) to
  sidecar for question-only flows — working
- **PDF viewer**: Frontend has PDF.js viewer with bbox highlight rendering — working

## Design

### 1. Synthesizer Prompt — Structured Sections + Citation Anchors

**File:** `sidecar/app/nodes/synthesizer.py`

Update `_SYSTEM_PROMPT` to enforce three mandatory sections and per-claim
citation anchors.

**New prompt structure:**

```
Response format — you MUST use these three sections in this order:

## Patient Data
Facts from the patient's record or uploaded documents. Every claim must end
with a citation anchor: [[cite:N]] where N is a sequential integer starting at 1.

## Clinical Guidelines
Evidence from clinical guidelines relevant to this patient. Every claim must
end with [[cite:N]].

## Recommendations
Your clinical recommendations that synthesize patient data and guideline
evidence. Reference prior citations with [[cite:N]].

After the three sections, emit a JSON citation map fenced in ```citations
[
  {"cite_id": 1, "source_type": "patient_document", "source_id": "42",
   "page_or_section": 1, "field_or_chunk_id": "hemoglobin_a1c",
   "quote_or_value": "HbA1c 8.2%"},
  {"cite_id": 2, "source_type": "guideline",
   "source_id": "ada-standards-2024.pdf", "page_or_section": 12,
   "field_or_chunk_id": "ada-standards-2024_12",
   "quote_or_value": "A1c target <7% for most adults..."}
]
```

The `[[cite:N]]` anchors in the narrative link each claim to a specific entry
in the citation map. The post-processor enriches the map with bbox data from
stored extractions.

### 2. Citation Post-Processing — Parse + Merge Bbox Data

**File:** `sidecar/app/nodes/synthesizer.py`

Add two new functions after the LLM call:

#### `_parse_citation_block(raw_response: str) -> tuple[str, list[dict]]`

- Split response at ` ```citations` fence
- Parse the JSON array from the fenced block
- Return (clean narrative with `[[cite:N]]` intact, parsed citation list)

#### `_enrich_citations_with_bboxes(citations: list[dict], extracted_data: dict | None) -> list[dict]`

- Build a lookup from stored extractions: `{(source_id, field_or_chunk_id): bbox}`
- For each citation with `source_type == "patient_document"`: attach matching `bbox`
- For `source_type == "guideline"`: `bbox` stays `None`

**Bbox matching logic:**

```python
bbox_lookup = {}
for result in extracted_data.get("results", []):
    cite = result.get("source_citation", {})
    if cite.get("source_id") and cite.get("bbox"):
        key = (str(cite["source_id"]),
               cite.get("field_or_chunk_id", result.get("test_name", "")))
        bbox_lookup[key] = cite["bbox"]

for citation in parsed_citations:
    key = (str(citation["source_id"]), citation["field_or_chunk_id"])
    citation["bbox"] = bbox_lookup.get(key)
```

**Fallback:** If the LLM emits malformed or missing ` ```citations` block, fall
back to current behavior — extract document citations from `extracted_data` and
strip `[[cite:N]]` anchors from text.

### 3. Frontend Rendering — Sections + Clickable Anchors

**Files:** `public/js/copilot-chat.js`, `public/js/copilot-chat-utils.js`,
`public/css/copilot.css`

#### Section styling

When the response contains `## Patient Data`, `## Clinical Guidelines`, and
`## Recommendations` headers, each section renders with a distinct left border:

- **Patient Data** — blue left border, "Patient Record" header chip
- **Clinical Guidelines** — green left border, "Guidelines" header chip
- **Recommendations** — amber left border, "Recommendations" header chip

Applied via CSS on the existing markdown `<h2>` elements — match on header text
content and style the containing block.

#### Inline citation anchors

Replace `[[cite:N]]` in rendered HTML with interactive superscript badges:

```html
<sup class="copilot-cite-anchor" data-cite-id="N">[N]</sup>
```

- **Hover:** tooltip showing `quote_or_value` from matching citation
- **Click (patient document with bbox):** open PDF viewer via existing
  `showPdfViewer(sourceId, docName)` with bounding box highlighted
- **Click (guideline, no bbox):** expand popup with full quote text

#### Grouped sources footer

The existing flat source tags at the bottom render grouped by type:

- "Patient Documents: Doc #42 - Lab Report" (clickable -> PDF viewer)
- "Guidelines: ADA Standards of Care 2024" (clickable -> quote popup)

Add `formatGroupedSources()` to `copilot-chat-utils.js`.

#### Bbox store integration

The existing `storeBboxesFromCitations()` already indexes bboxes by document ID.
The `[[cite:N]]` click handler looks up the citation's `source_id` in the
enriched citations array and calls `showPdfViewer()` with the stored bboxes.

## Files Changed

| File | Change |
|------|--------|
| `sidecar/app/nodes/synthesizer.py` | New prompt, `_parse_citation_block()`, `_enrich_citations_with_bboxes()` |
| `public/js/copilot-chat.js` | `renderCiteAnchors()`, section styling in `renderMessageCard()`, grouped footer |
| `public/js/copilot-chat-utils.js` | `formatGroupedSources()` |
| `public/css/copilot.css` | Section border accents, cite anchor styles, tooltips |

## Files NOT Changed

| File | Reason |
|------|--------|
| `sidecar/app/graph.py` | Graph structure unchanged |
| `sidecar/app/nodes/supervisor.py` | Routing logic unchanged |
| `sidecar/app/nodes/evidence_retriever.py` | Retrieval pipeline unchanged |
| `sidecar/app/extraction/schemas.py` | Citation schema already correct |
| `src/Service/CopilotOrchestrator.php` | PHP routing unchanged |
| `src/Service/SidecarClient.php` | Client API unchanged |

## Risks and Mitigations

**LLM may not consistently emit the ` ```citations` block.** Mitigated by
fallback to current citation extraction from `extracted_data`. The prompt is
explicit and structured; Claude models reliably follow fenced-block output
formats.

**Bbox matching may miss if `field_or_chunk_id` doesn't exactly match.**
The matching uses the same field names the extraction produces, so mismatches
are unlikely. If no match is found, the citation renders without a bbox overlay
(graceful degradation — still shows quote text).
