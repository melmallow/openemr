# Structured Citations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make every clinical claim in sidecar responses carry machine-readable citation metadata with PDF bounding-box overlays and visually distinct Patient Data / Clinical Guidelines / Recommendations sections.

**Architecture:** Update the synthesizer prompt to emit `[[cite:N]]` anchors and a fenced `citations` JSON block. Post-process to merge bbox data from stored extractions. Frontend renders sections with distinct styling and interactive citation anchors linked to the PDF viewer.

**Tech Stack:** Python (synthesizer node), JavaScript (copilot-chat.js, copilot-chat-utils.js), CSS

---

## File Structure

| File | Responsibility |
|------|----------------|
| `sidecar/app/nodes/synthesizer.py` | Updated prompt, `_parse_citation_block()`, `_enrich_citations_with_bboxes()`, updated `synthesizer()` flow |
| `sidecar/tests/unit/test_synthesizer.py` | Unit tests for citation parsing and bbox enrichment |
| `public/js/copilot-chat-utils.js` | `formatGroupedSources()` utility |
| `public/js/copilot-chat.js` | `renderCiteAnchors()`, section styling in `formatAssistantContent()`, updated citation footer |
| `public/css/copilot-chat.css` | Section accents, cite anchor styles, tooltips |

All paths are relative to `interface/modules/custom_modules/oe-module-clinical-copilot/`.

---

### Task 1: Citation Block Parser — Tests

**Files:**
- Create: `sidecar/tests/unit/test_synthesizer.py`

- [ ] **Step 1: Write failing tests for `_parse_citation_block`**

```python
"""Tests for synthesizer citation parsing and bbox enrichment."""

from app.nodes.synthesizer import _parse_citation_block, _enrich_citations_with_bboxes


class TestParseCitationBlock:
    def test_extracts_narrative_and_citations(self) -> None:
        raw = (
            "## Patient Data\nHbA1c is 8.2% [[cite:1]]\n\n"
            "## Clinical Guidelines\nADA recommends <7% [[cite:2]]\n\n"
            "## Recommendations\nIntensify therapy [[cite:1]] [[cite:2]]\n\n"
            "```citations\n"
            '[{"cite_id": 1, "source_type": "patient_document", "source_id": "42",'
            ' "page_or_section": 1, "field_or_chunk_id": "hemoglobin_a1c",'
            ' "quote_or_value": "HbA1c 8.2%"},'
            '{"cite_id": 2, "source_type": "guideline", "source_id": "ada-standards-2024.pdf",'
            ' "page_or_section": 12, "field_or_chunk_id": "ada-standards-2024_12",'
            ' "quote_or_value": "A1c target <7% for most adults"}]\n'
            "```"
        )
        narrative, citations = _parse_citation_block(raw)

        assert "[[cite:1]]" in narrative
        assert "```citations" not in narrative
        assert len(citations) == 2
        assert citations[0]["cite_id"] == 1
        assert citations[0]["source_type"] == "patient_document"
        assert citations[1]["cite_id"] == 2
        assert citations[1]["source_type"] == "guideline"

    def test_missing_block_returns_empty_citations(self) -> None:
        raw = "## Patient Data\nHbA1c is 8.2% [[cite:1]]\n\nNo citation block here."
        narrative, citations = _parse_citation_block(raw)

        assert narrative == raw
        assert citations == []

    def test_malformed_json_returns_empty_citations(self) -> None:
        raw = (
            "## Patient Data\nSome text [[cite:1]]\n\n"
            "```citations\n"
            "this is not valid json\n"
            "```"
        )
        narrative, citations = _parse_citation_block(raw)

        assert "[[cite:1]]" in narrative
        assert "```citations" not in narrative
        assert citations == []

    def test_strips_cite_anchors_on_fallback(self) -> None:
        """When no citation block exists, narrative keeps [[cite:N]] anchors as-is."""
        raw = "HbA1c is 8.2% [[cite:1]]"
        narrative, citations = _parse_citation_block(raw)

        assert narrative == raw
        assert citations == []
```

- [ ] **Step 2: Run tests to verify they fail**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/test_synthesizer.py -v
```

Expected: ImportError — `_parse_citation_block` does not exist yet.

---

### Task 2: Citation Block Parser — Implementation

**Files:**
- Modify: `sidecar/app/nodes/synthesizer.py` (add function after line 199)

- [ ] **Step 1: Implement `_parse_citation_block`**

Add this function after `_format_extracted_data` (after line 199):

```python
import json
import re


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
```

- [ ] **Step 2: Add the `json` import at top of file if not present**

The file already imports `time` and `datetime`. Add `import json` and `import re` after line 2:

```python
import json
import re
import time
```

- [ ] **Step 3: Run tests to verify they pass**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/test_synthesizer.py::TestParseCitationBlock -v
```

Expected: All 4 tests PASS.

- [ ] **Step 4: Commit**

```bash
git add sidecar/app/nodes/synthesizer.py sidecar/tests/unit/test_synthesizer.py
git commit -m "feat(copilot): add citation block parser for synthesizer output"
```

---

### Task 3: Bbox Enrichment — Tests

**Files:**
- Modify: `sidecar/tests/unit/test_synthesizer.py` (append to existing file)

- [ ] **Step 1: Add failing tests for `_enrich_citations_with_bboxes`**

Append to `test_synthesizer.py`:

```python
class TestEnrichCitationsWithBboxes:
    def test_attaches_bbox_for_patient_document(self) -> None:
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "HbA1c 8.2%",
            }
        ]
        extracted_data = {
            "results": [
                {
                    "test_name": "hemoglobin_a1c",
                    "value": "8.2",
                    "source_citation": {
                        "source_id": "42",
                        "field_or_chunk_id": "hemoglobin_a1c",
                        "bbox": {"page": 0, "x0": 10, "y0": 20, "x1": 100, "y1": 40,
                                 "page_width": 612, "page_height": 792},
                    },
                }
            ]
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0]["bbox"] is not None
        assert result[0]["bbox"]["page"] == 0
        assert result[0]["bbox"]["x0"] == 10

    def test_guideline_citation_gets_null_bbox(self) -> None:
        citations = [
            {
                "cite_id": 2,
                "source_type": "guideline",
                "source_id": "ada-standards-2024.pdf",
                "page_or_section": 12,
                "field_or_chunk_id": "ada-standards-2024_12",
                "quote_or_value": "A1c target <7%",
            }
        ]
        result = _enrich_citations_with_bboxes(citations, {"results": []})

        assert result[0].get("bbox") is None

    def test_no_extracted_data_returns_citations_unchanged(self) -> None:
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "HbA1c 8.2%",
            }
        ]
        result = _enrich_citations_with_bboxes(citations, None)

        assert result[0].get("bbox") is None

    def test_unmatched_field_gets_null_bbox(self) -> None:
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "glucose",
                "quote_or_value": "Glucose 152",
            }
        ]
        extracted_data = {
            "results": [
                {
                    "test_name": "hemoglobin_a1c",
                    "source_citation": {
                        "source_id": "42",
                        "field_or_chunk_id": "hemoglobin_a1c",
                        "bbox": {"page": 0, "x0": 10, "y0": 20, "x1": 100, "y1": 40,
                                 "page_width": 612, "page_height": 792},
                    },
                }
            ]
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0].get("bbox") is None
```

- [ ] **Step 2: Run tests to verify they fail**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/test_synthesizer.py::TestEnrichCitationsWithBboxes -v
```

Expected: ImportError — `_enrich_citations_with_bboxes` does not exist yet.

---

### Task 4: Bbox Enrichment — Implementation

**Files:**
- Modify: `sidecar/app/nodes/synthesizer.py` (add function after `_parse_citation_block`)

- [ ] **Step 1: Implement `_enrich_citations_with_bboxes`**

Add after `_parse_citation_block`:

```python
def _enrich_citations_with_bboxes(
    citations: list[dict],
    extracted_data: dict | None,
) -> list[dict]:
    """Attach PDF bounding-box data to patient-document citations.

    Builds a lookup from stored extraction results and matches on
    (source_id, field_or_chunk_id). Guideline citations get bbox=None.
    """
    if not extracted_data:
        return citations

    bbox_lookup: dict[tuple[str, str], dict] = {}
    for result in extracted_data.get("results", []):
        cite = result.get("source_citation")
        if not cite or not isinstance(cite, dict):
            continue
        source_id = str(cite.get("source_id", ""))
        field_id = cite.get("field_or_chunk_id", result.get("test_name", ""))
        if source_id and cite.get("bbox"):
            bbox_lookup[(source_id, field_id)] = cite["bbox"]

    for citation in citations:
        if citation.get("source_type") != "patient_document":
            continue
        key = (str(citation.get("source_id", "")), citation.get("field_or_chunk_id", ""))
        citation["bbox"] = bbox_lookup.get(key)

    return citations
```

- [ ] **Step 2: Run tests to verify they pass**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/test_synthesizer.py -v
```

Expected: All 8 tests PASS.

- [ ] **Step 3: Commit**

```bash
git add sidecar/app/nodes/synthesizer.py sidecar/tests/unit/test_synthesizer.py
git commit -m "feat(copilot): add bbox enrichment for structured citations"
```

---

### Task 5: Update Synthesizer Prompt

**Files:**
- Modify: `sidecar/app/nodes/synthesizer.py:11-31` (replace `_SYSTEM_PROMPT`)

- [ ] **Step 1: Replace `_SYSTEM_PROMPT` constant**

Replace lines 11-31 with:

```python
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

source_type must be one of: "patient_document", "guideline".
For patient documents, use the document ID from the Source Documents list as source_id.
For guidelines, use the source filename as source_id.
field_or_chunk_id should identify the specific data point (e.g., test name, chunk index).
quote_or_value is the exact text or value from the source.
"""
```

- [ ] **Step 2: Run existing sidecar unit tests to ensure nothing breaks**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/ -v
```

Expected: All existing tests PASS (the synthesizer function is mocked in test_graph.py).

- [ ] **Step 3: Commit**

```bash
git add sidecar/app/nodes/synthesizer.py
git commit -m "feat(copilot): update synthesizer prompt for structured sections and cite anchors"
```

---

### Task 6: Wire Parser + Enrichment into Synthesizer Function

**Files:**
- Modify: `sidecar/app/nodes/synthesizer.py:34-116` (update `synthesizer()` function)

- [ ] **Step 1: Update the `synthesizer` function to use the new parsing and enrichment**

Replace the section after the Claude API call (lines 92-116) with:

```python
    raw_answer = response.content[0].text if response.content else "Unable to generate response."

    # Parse structured citations from the LLM response
    narrative, llm_citations = _parse_citation_block(raw_answer)

    # Enrich LLM-emitted citations with bbox data from stored extractions
    extracted_data = state.get("extracted_data")
    if llm_citations:
        enriched_citations = _enrich_citations_with_bboxes(llm_citations, extracted_data)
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
```

- [ ] **Step 2: Run all sidecar unit tests**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/ -v
```

Expected: All tests PASS.

- [ ] **Step 3: Commit**

```bash
git add sidecar/app/nodes/synthesizer.py
git commit -m "feat(copilot): wire citation parser and bbox enrichment into synthesizer"
```

---

### Task 7: Frontend — `formatGroupedSources` Utility

**Files:**
- Modify: `public/js/copilot-chat-utils.js:225-229` (add function, update exports)

- [ ] **Step 1: Add `formatGroupedSources` before the export block**

Insert before line 225 (`if (typeof module ...`):

```javascript
/**
 * Group structured citations by source_type for the footer display.
 *
 * @param {Array<object>} citations  Array of {source_type, source_id, document_name, ...}
 * @returns {{ documents: Array<object>, guidelines: Array<object> }}
 */
function formatGroupedSources(citations) {
    var documents = [];
    var guidelines = [];
    var seenDocs = {};
    var seenGuides = {};

    for (var i = 0; i < citations.length; i++) {
        var cit = citations[i];
        if (!cit || !cit.source_type) { continue; }

        if (cit.source_type === 'patient_document') {
            var docKey = cit.source_id || '';
            if (docKey && !seenDocs[docKey]) {
                seenDocs[docKey] = true;
                documents.push(cit);
            }
        } else if (cit.source_type === 'guideline') {
            var guideKey = cit.source_id || '';
            if (guideKey && !seenGuides[guideKey]) {
                seenGuides[guideKey] = true;
                guidelines.push(cit);
            }
        }
    }

    return { documents: documents, guidelines: guidelines };
}
```

- [ ] **Step 2: Update the module exports to include `formatGroupedSources`**

Replace lines 225-229 with:

```javascript
if (typeof module !== 'undefined' && module.exports) {
    module.exports = { formatCitation: formatCitation, formatStatusLine: formatStatusLine, formatGroupedSources: formatGroupedSources };
} else if (typeof window !== 'undefined') {
    window.CopilotChatUtils = { formatCitation: formatCitation, formatStatusLine: formatStatusLine, formatGroupedSources: formatGroupedSources };
}
```

- [ ] **Step 3: Commit**

```bash
git add public/js/copilot-chat-utils.js
git commit -m "feat(copilot): add formatGroupedSources utility for citation footer"
```

---

### Task 8: Frontend — Section Styling in `formatAssistantContent`

**Files:**
- Modify: `public/js/copilot-chat.js:1254-1319` (update `formatAssistantContent`)

- [ ] **Step 1: Add section detection and `[[cite:N]]` rendering**

Replace the `formatAssistantContent` function (lines 1254-1319) with:

```javascript
    var _sectionClasses = {
        'Patient Data': 'copilot-section-patient',
        'Clinical Guidelines': 'copilot-section-guidelines',
        'Recommendations': 'copilot-section-recommendations'
    };

    /**
     * Replace [[cite:N]] anchors with clickable superscript elements.
     * @param {string} text
     * @param {Array<object>} citations  Structured citations with cite_id
     * @returns {DocumentFragment}
     */
    function renderCiteAnchors(text, citations) {
        var frag = document.createDocumentFragment();
        var citeLookup = {};
        for (var i = 0; i < citations.length; i++) {
            if (citations[i] && citations[i].cite_id != null) {
                citeLookup[citations[i].cite_id] = citations[i];
            }
        }

        var parts = text.split(/(\[\[cite:\d+\]\])/g);
        for (var p = 0; p < parts.length; p++) {
            var part = parts[p];
            var citeMatch = part.match(/^\[\[cite:(\d+)\]\]$/);
            if (citeMatch) {
                var citeId = parseInt(citeMatch[1], 10);
                var cit = citeLookup[citeId];
                var sup = document.createElement('sup');
                sup.className = 'copilot-cite-anchor';
                sup.setAttribute('data-cite-id', citeId);
                sup.textContent = '[' + citeId + ']';
                if (cit) {
                    sup.title = cit.quote_or_value || '';
                    sup.addEventListener('click', (function(citation) {
                        return function(e) {
                            e.stopPropagation();
                            if (citation.bbox && citation.source_id) {
                                showPdfViewer(citation.source_id, citation.document_name || 'Document');
                            } else {
                                // Show quote popup for guidelines or docs without bbox
                                var existing = root.querySelector('.copilot-cite-popup-active');
                                if (existing) { existing.remove(); }
                                var popup = document.createElement('div');
                                popup.className = 'copilot-cite-popup copilot-cite-popup-active';
                                popup.textContent = citation.quote_or_value || citation.source_id || '';
                                var rect = e.target.getBoundingClientRect();
                                popup.style.position = 'fixed';
                                popup.style.left = rect.left + 'px';
                                popup.style.top = (rect.bottom + 4) + 'px';
                                document.body.appendChild(popup);
                                setTimeout(function() { popup.remove(); }, 5000);
                            }
                        };
                    })(cit));
                }
                frag.appendChild(sup);
            } else if (part) {
                frag.appendChild(document.createTextNode(part));
            }
        }
        return frag;
    }

    function formatAssistantContent(text, citations) {
        var frag = document.createDocumentFragment();
        // Check if response has structured citations (cite_id present)
        var hasStructuredCitations = citations.some(function(c) { return c && c.cite_id != null; });
        var sections = text.split(/\n\n+/);

        for (var s = 0; s < sections.length; s++) {
            var section = sections[s].trim();
            if (section === '') { continue; }

            var div = document.createElement('div');

            // Detect structured section headers (## Patient Data, etc.)
            var headerMatch = section.match(/^## (.+)/);
            if (headerMatch && _sectionClasses[headerMatch[1]]) {
                var sectionName = headerMatch[1];
                div.className = 'copilot-content-section ' + _sectionClasses[sectionName];

                var chip = document.createElement('span');
                chip.className = 'copilot-section-chip';
                chip.textContent = sectionName;
                div.appendChild(chip);

                // Render remaining lines with cite anchors
                var bodyLines = section.replace(/^## .+\n?/, '').trim();
                if (bodyLines) {
                    var bodyDiv = document.createElement('div');
                    bodyDiv.className = 'copilot-content-value';
                    if (hasStructuredCitations) {
                        bodyDiv.appendChild(renderCiteAnchors(bodyLines, citations));
                    } else {
                        bodyDiv.textContent = bodyLines;
                    }
                    div.appendChild(bodyDiv);
                }
            } else if (patientLinePattern.test(section)) {
                div.className = 'copilot-content-patient';
                div.textContent = section;
            } else if (sectionLabelPattern.test(section)) {
                div.className = 'copilot-content-section';
                var lines = section.split('\n');
                var headerLine = lines[0];
                var labelMatch = headerLine.match(sectionLabelPattern);
                var labelText = labelMatch ? labelMatch[0] : headerLine;
                var headerRemainder = labelMatch ? headerLine.slice(labelText.length).trim() : '';
                var label = document.createElement('div');
                label.className = 'copilot-content-label';
                label.textContent = labelText;

                div.appendChild(label);
                if (headerRemainder !== '') {
                    var hval = document.createElement('div');
                    hval.className = 'copilot-content-value';
                    if (noneOnFilePattern.test(headerRemainder)) {
                        hval.classList.add('copilot-content-empty');
                    }
                    var unverified = processUnverifiedMarkers(headerRemainder);
                    if (unverified) {
                        hval.appendChild(unverified);
                    } else {
                        hval.textContent = headerRemainder;
                    }
                    div.appendChild(hval);
                }
                for (var l = 1; l < lines.length; l++) {
                    var lineText = lines[l];
                    var val = document.createElement('div');
                    val.className = 'copilot-content-value';
                    if (noneOnFilePattern.test(lineText)) {
                        val.classList.add('copilot-content-empty');
                    }
                    var unverifiedLine = processUnverifiedMarkers(lineText);
                    if (unverifiedLine) {
                        val.appendChild(unverifiedLine);
                    } else {
                        val.textContent = lineText;
                    }
                    div.appendChild(val);
                }
            } else {
                div.className = 'copilot-content-section';
                if (hasStructuredCitations) {
                    div.appendChild(renderCiteAnchors(section, citations));
                } else {
                    var unverifiedSection = processUnverifiedMarkers(section);
                    if (unverifiedSection) {
                        div.appendChild(unverifiedSection);
                    } else {
                        div.textContent = section;
                    }
                }
            }
            frag.appendChild(div);
        }
        return frag;
    }
```

- [ ] **Step 2: Commit**

```bash
git add public/js/copilot-chat.js
git commit -m "feat(copilot): render structured sections and cite anchors in chat UI"
```

---

### Task 9: Frontend — Grouped Citation Footer

**Files:**
- Modify: `public/js/copilot-chat.js:1374-1444` (update citation footer in `renderMessageCard`)

- [ ] **Step 1: Load `formatGroupedSources` from utils at top of file**

Update the utils import at line 5-7 to include `formatGroupedSources`:

```javascript
    var _utils = (typeof require === 'function') ? require('./copilot-chat-utils') : window.CopilotChatUtils || {};
    var formatCitationDisplay = _utils.formatCitation || function (c) { return { label: c.tool, body: '' }; };
    var formatStatusLine = _utils.formatStatusLine || function () { return ''; };
    var formatGroupedSources = _utils.formatGroupedSources || function () { return { documents: [], guidelines: [] }; };
```

- [ ] **Step 2: Update the citation footer rendering in `renderMessageCard`**

Replace lines 1374-1444 (the citation rendering block) with:

```javascript
        // Render source attribution list for assistant messages with citations.
        if (isAssistant && Array.isArray(message.citations) && message.citations.length > 0) {
            var hasStructured = message.citations.some(function(c) { return c && c.cite_id != null; });

            if (hasStructured) {
                // Grouped footer for structured citations
                var grouped = formatGroupedSources(message.citations);
                var sourcesDiv = document.createElement('div');
                sourcesDiv.className = 'copilot-sources copilot-sources-grouped';

                if (grouped.documents.length > 0) {
                    var docGroup = document.createElement('div');
                    docGroup.className = 'copilot-source-group';
                    var docLabel = document.createElement('span');
                    docLabel.className = 'copilot-sources-label';
                    docLabel.textContent = 'Patient Documents: ';
                    docGroup.appendChild(docLabel);
                    for (var di = 0; di < grouped.documents.length; di++) {
                        var doc = grouped.documents[di];
                        if (di > 0) { docGroup.appendChild(document.createTextNode(' ')); }
                        var docTag = document.createElement('span');
                        docTag.className = 'copilot-source-tag copilot-source-tag-document';
                        docTag.textContent = doc.document_name || ('Doc #' + doc.source_id);
                        docTag.addEventListener('click', (function(d) {
                            return function() {
                                showPdfViewer(d.source_id, d.document_name || 'Document');
                            };
                        })(doc));
                        docGroup.appendChild(docTag);
                    }
                    sourcesDiv.appendChild(docGroup);
                }

                if (grouped.guidelines.length > 0) {
                    var guideGroup = document.createElement('div');
                    guideGroup.className = 'copilot-source-group';
                    var guideLabel = document.createElement('span');
                    guideLabel.className = 'copilot-sources-label';
                    guideLabel.textContent = 'Guidelines: ';
                    guideGroup.appendChild(guideLabel);
                    for (var gi = 0; gi < grouped.guidelines.length; gi++) {
                        var guide = grouped.guidelines[gi];
                        if (gi > 0) { guideGroup.appendChild(document.createTextNode(' ')); }
                        var guideTag = document.createElement('span');
                        guideTag.className = 'copilot-source-tag copilot-source-tag-guideline';
                        guideTag.textContent = getGuidelineDisplayName(guide.source_id || '');
                        guideTag.title = guide.quote_or_value || '';
                        guideGroup.appendChild(guideTag);
                    }
                    sourcesDiv.appendChild(guideGroup);
                }

                card.appendChild(sourcesDiv);
            } else {
                // Legacy flat footer for Week 1 tool-use citations
                var sourcesDiv = document.createElement('div');
                sourcesDiv.className = 'copilot-sources';
                var sourcesLabel = document.createElement('span');
                sourcesLabel.className = 'copilot-sources-label';
                sourcesLabel.textContent = 'Sources: ';
                sourcesDiv.appendChild(sourcesLabel);
                var seen = {};
                for (var ci = 0; ci < message.citations.length; ci++) {
                    var cit = message.citations[ci];
                    var displayKey, displayLabel, snippetText, popupContent;

                    if (cit.source_type) {
                        displayKey = cit.source_id || cit.field_or_chunk_id || '';
                        if (!displayKey) { continue; }
                        if (seen[displayKey]) { continue; }
                        displayLabel = getGuidelineDisplayName(cit.source_id || '');
                        var quoteText = cit.quote_or_value || '';
                        var section = cit.page_or_section ? ' (\u00a7' + cit.page_or_section + ')' : '';
                        popupContent = quoteText
                            ? ('"' + quoteText.substring(0, 280) + (quoteText.length > 280 ? '\u2026' : '') + '"' + section)
                            : (displayLabel + section);
                    } else {
                        var toolName = cit.tool || cit.name || '';
                        if (!toolName || seen[toolName]) { continue; }
                        var rawSnippet = cit.snippet || '';
                        if (/tool_exception|error/i.test(rawSnippet) && /failed to fetch/i.test(rawSnippet)) {
                            continue;
                        }
                        displayKey = toolName;
                        displayLabel = getToolDisplayName(toolName);
                        snippetText = formatSnippet(rawSnippet);
                        popupContent = snippetText || 'Data from ' + displayLabel;
                    }

                    seen[displayKey] = true;
                    if (Object.keys(seen).length > 1) {
                        sourcesDiv.appendChild(document.createTextNode(' '));
                    }
                    var tagWrapper = document.createElement('span');
                    tagWrapper.className = 'copilot-source-wrapper';
                    var sourceTag = document.createElement('span');
                    sourceTag.className = 'copilot-source-tag';
                    sourceTag.textContent = displayLabel;
                    tagWrapper.appendChild(sourceTag);

                    var popup = document.createElement('div');
                    popup.className = 'copilot-source-popup';
                    popup.style.display = 'none';
                    popup.textContent = popupContent;
                    sourceTag.addEventListener('click', (function(p) {
                        return function(e) {
                            e.stopPropagation();
                            var allPopups = root.querySelectorAll('.copilot-source-popup');
                            for (var pi = 0; pi < allPopups.length; pi++) {
                                if (allPopups[pi] !== p) { allPopups[pi].style.display = 'none'; }
                            }
                            p.style.display = p.style.display === 'none' ? 'block' : 'none';
                        };
                    })(popup));
                    tagWrapper.appendChild(popup);
                    sourcesDiv.appendChild(tagWrapper);
                }
                card.appendChild(sourcesDiv);
            }
        }
```

- [ ] **Step 3: Commit**

```bash
git add public/js/copilot-chat.js
git commit -m "feat(copilot): add grouped citation footer for structured responses"
```

---

### Task 10: CSS — Section Accents, Cite Anchors, Tooltips

**Files:**
- Modify: `public/css/copilot-chat.css` (append new styles before the collapsed rule at line 949)

- [ ] **Step 1: Add CSS for structured sections, cite anchors, and popups**

Insert before line 949 (`.copilot-pdf-highlight`):

```css
/* ── Structured citation sections ──────────────────────────────────── */
.copilot-section-patient {
    border-left: 3px solid #4a90d9;
    padding-left: 0.75rem;
    margin-bottom: 0.5rem;
}
.copilot-section-guidelines {
    border-left: 3px solid #27ae60;
    padding-left: 0.75rem;
    margin-bottom: 0.5rem;
}
.copilot-section-recommendations {
    border-left: 3px solid #e67e22;
    padding-left: 0.75rem;
    margin-bottom: 0.5rem;
}
.copilot-section-chip {
    display: inline-block;
    font-size: 0.65rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    padding: 0.1rem 0.4rem;
    border-radius: 3px;
    margin-bottom: 0.3rem;
}
.copilot-section-patient .copilot-section-chip {
    background: #e8f0fe;
    color: #3367d6;
}
.copilot-section-guidelines .copilot-section-chip {
    background: #e6f4ea;
    color: #1e8e3e;
}
.copilot-section-recommendations .copilot-section-chip {
    background: #fef3e0;
    color: #c77800;
}

/* ── Inline citation anchors ───────────────────────────────────────── */
.copilot-cite-anchor {
    display: inline;
    font-size: 0.65rem;
    font-weight: 600;
    color: #2a7d6a;
    cursor: pointer;
    padding: 0 0.15rem;
    border-radius: 2px;
    user-select: none;
}
.copilot-cite-anchor:hover {
    background: #e9f2f0;
    text-decoration: underline;
}

/* ── Citation popup (for guideline quotes) ─────────────────────────── */
.copilot-cite-popup {
    max-width: 320px;
    padding: 0.5rem 0.65rem;
    background: #fff;
    border: 1px solid #ddd;
    border-radius: 6px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
    font-size: 0.72rem;
    line-height: 1.45;
    color: #333;
    z-index: 1000;
}

/* ── Grouped source footer ─────────────────────────────────────────── */
.copilot-sources-grouped .copilot-source-group {
    margin-bottom: 0.2rem;
}
.copilot-source-tag-document {
    background: #e8f0fe;
    color: #3367d6;
}
.copilot-source-tag-document:hover {
    background: #d2e3fc;
}
.copilot-source-tag-guideline {
    background: #e6f4ea;
    color: #1e8e3e;
}
.copilot-source-tag-guideline:hover {
    background: #ceead6;
}
```

- [ ] **Step 2: Commit**

```bash
git add public/css/copilot-chat.css
git commit -m "style(copilot): add CSS for structured sections and citation anchors"
```

---

### Task 11: Store Bbox from Structured Citations

**Files:**
- Modify: `public/js/copilot-chat.js:1834` (update `storeBboxesFromCitations` call site)

- [ ] **Step 1: Ensure structured citations with `cite_id` also populate the bbox store**

The existing `storeBboxesFromCitations` at line 12-22 already handles this correctly — it checks for `cit.bbox && cit.source_id`. The structured citations from the synthesizer include both fields when a bbox exists. No code change needed here.

Verify by reading `storeBboxesFromCitations` at lines 12-22: the function iterates all citations and stores any with `bbox` and `source_id`. The enriched citations from Task 4 set `citation["bbox"]` which will be picked up automatically.

- [ ] **Step 2: Commit (skip if no changes)**

No changes needed — the existing function already handles the new citation shape.

---

### Task 12: Dismiss Citation Popup on Outside Click

**Files:**
- Modify: `public/js/copilot-chat.js` (add global click listener near event setup, around line 1863)

- [ ] **Step 1: Add document-level click handler to dismiss cite popups**

Insert after the `sendButton` event listener block (around line 1868):

```javascript
    // Dismiss floating citation popups on outside click
    document.addEventListener('click', function () {
        var popup = root.querySelector('.copilot-cite-popup-active');
        if (popup) { popup.remove(); }
    });
```

- [ ] **Step 2: Commit**

```bash
git add public/js/copilot-chat.js
git commit -m "fix(copilot): dismiss citation popup on outside click"
```

---

### Task 13: End-to-End Verification

- [ ] **Step 1: Run all sidecar unit tests**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/unit/ -v
```

Expected: All tests PASS including the 8 new synthesizer tests.

- [ ] **Step 2: Run PHP unit tests for the copilot module**

```bash
cd /Users/melissahargis/openemr
composer phpunit-isolated -- --filter=ClinicalCopilot
```

Expected: All existing PHP tests PASS (no PHP files were modified).

- [ ] **Step 3: Manual verification in browser**

1. Navigate to a patient with uploaded documents (lab PDFs)
2. Open Clinical Co-Pilot
3. Ask: "What is the recommendation based on the lab report?"
4. Verify:
   - Response has three visually distinct sections (Patient Data with blue border, Clinical Guidelines with green border, Recommendations with amber border)
   - Each section has a colored header chip
   - Inline `[N]` superscript citations appear after claims
   - Hovering a citation shows the `quote_or_value` tooltip
   - Clicking a patient-document citation opens the PDF viewer with bbox highlight
   - Clicking a guideline citation shows a quote popup
   - Footer shows grouped sources: "Patient Documents: ..." and "Guidelines: ..."
5. Ask a non-guideline question: "What medications is this patient on?"
   - Verify it still renders with the legacy format (no section headers, flat source tags)

- [ ] **Step 4: Final commit with all files**

```bash
git add -A
git status
```

If any unstaged changes remain, commit them:

```bash
git commit -m "feat(copilot): structured citations with section separation and bbox overlays"
```
