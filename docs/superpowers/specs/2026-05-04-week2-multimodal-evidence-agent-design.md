# Week 2: Multimodal Evidence Agent Design

## Summary

Extend the Clinical Co-Pilot with document ingestion (lab PDF, intake form),
hybrid RAG over clinical guidelines, and a LangGraph-based multi-agent
supervisor. A Python FastAPI sidecar handles AI orchestration (LangGraph, RAG,
VLM extraction) while the existing PHP module retains ownership of OpenEMR
integration, auth, document storage, and FHIR persistence.

## Context

The Week 1 copilot reads structured OpenEMR data via 10 clinical tools,
attributes claims to sources, and logs tool behavior. It uses a PHP-based
Anthropic tool-use loop (`ToolUseLoop`) with a verification layer.

Week 2 adds two capabilities:

1. The agent can read real-world clinical documents (scanned lab PDFs, patient
  intake forms) and extract structured facts with citations.
2. The agent can retrieve evidence from clinical practice guidelines and ground
  its answers in both patient data and guideline recommendations.

These capabilities require Python-native libraries (LangGraph for multi-agent
orchestration, ChromaDB for vector storage, Cohere for embeddings/reranking,
pdfplumber for PDF text extraction). Rather than rewrite the working PHP
architecture, a Python sidecar service handles the new AI workloads.

## Architecture

### Two Services, One Boundary

```
┌─────────────────────────────────────────────────┐
│  PHP  (OpenEMR Module)                          │
│                                                 │
│  CopilotController                              │
│    ├── Week 1 flow → CopilotOrchestrator        │
│    │                   └── ToolUseLoop (Anthropic│
│    │                        tool-use, 10 tools) │
│    └── Week 2 flow → SidecarClient ─── HTTP ──┐ │
│                                                │ │
│  DocumentStorageService                        │ │
│    ├── stores original PDF in OpenEMR docs     │ │
│    └── persists extracted facts as FHIR        │ │
│        resources (Observation, etc.)           │ │
└────────────────────────────────────────────────┘ │
                                                   │
┌──────────────────────────────────────────────────┘
│
▼
┌─────────────────────────────────────────────────┐
│  Python  (FastAPI Sidecar)                      │
│                                                 │
│  LangGraph Supervisor                           │
│    ├── intake-extractor worker                  │
│    │     ├── pdfplumber (text-native PDFs)      │
│    │     └── Claude Vision (scanned PDFs)       │
│    └── evidence-retriever worker                │
│          ├── ChromaDB (vector store)            │
│          ├── Cohere embed-english-v3.0          │
│          └── Cohere Rerank                      │
│                                                 │
│  POST /extract     — document extraction        │
│  POST /retrieve    — evidence retrieval         │
│  POST /orchestrate — full supervisor flow       │
└─────────────────────────────────────────────────┘
```

### Routing Logic

The PHP `CopilotOrchestrator` gains a `processWithSidecar()` method. Routing
decision:

1. Is there a document attachment on this request? → sidecar
2. Does the user's message need evidence-based clinical guidance? → sidecar
3. Otherwise → existing Week 1 `processWithLlm()` path (unchanged)

`needsEvidenceRetrieval()` uses keyword matching first (terms like "guideline",
"recommend", "evidence", "should I"), falling back to a fast Claude
classification for ambiguous cases.

### Why a Python Sidecar (Not Pure PHP or Full Rewrite)

- **Not pure PHP** because we want LangGraph specifically, and the  
RAG ecosystem (ChromaDB, Cohere SDK, chunking libraries) is Python-native.
- **Not a full rewrite** because it would require wrapping all 10
existing PHP tools in Python, creating bidirectional coupling. The sidecar
approach has one boundary (PHP → Python via HTTP). Week 1 tools stay in PHP
where they work.

## Document Ingestion Flow

### Upload-to-Persistence Pipeline

```
1. User uploads file via copilot UI
     ↓
2. PHP CopilotController receives file + patient_id + doc_type
     ↓
3. PHP DocumentStorageService stores original file in OpenEMR
   (documents table, linked to patient)
     ↓
4. PHP SidecarClient sends file bytes + doc_type to Python
   POST /extract { file: base64, doc_type: "lab_pdf"|"intake_form",
                   patient_uuid: "..." }
     ↓
5. Python intake-extractor worker:
   a. Try pdfplumber text extraction first
   b. If text is sparse/empty → send pages as images to Claude Vision
   c. Validate extracted data against Pydantic schema
   d. Attach source citations (page number, bounding region description)
     ↓
6. Python returns structured JSON to PHP
     ↓
7. PHP DocumentStorageService persists derived facts:
   - Lab PDF → Observation records (test, value, unit, range, date, flag)
   - Intake form → demographics, Condition, MedicationStatement,
     AllergyIntolerance, FamilyMemberHistory
     ↓
8. PHP returns extraction summary + citations to the chat UI
```

### VLM Extraction Strategy

Claude Vision receives a structured system prompt: "Extract ONLY the fields you
can see. If a field is missing or illegible, set it to null. Never infer
values." The Pydantic model validates the response — if it doesn't parse, the
extraction is flagged as failed rather than silently returning bad data.

Text-native PDFs use pdfplumber first (faster, cheaper). Claude Vision is the
fallback for scanned/image-only PDFs. The decision is automatic: if pdfplumber
extracts fewer than 50 characters of text from the first page, fall back to
Vision.

### Pydantic Schemas

**LabResult:**


| Field             | Type       | Required |
| ----------------- | ---------- | -------- |
| `test_name`       | `str`      | yes      |
| `value`           | `str`      | yes      |
| `unit`            | `str`      | yes      |
| `reference_range` | `str`      | yes      |
| `collection_date` | `date`     | yes      |
| `abnormal_flag`   | `bool`     | yes      |
| `source_citation` | `Citation` | yes      |


**IntakeForm:**


| Field                 | Type                       | Required |
| --------------------- | -------------------------- | -------- |
| `demographics`        | `Demographics`             | yes      |
| `chief_concern`       | `str`                      | yes      |
| `current_medications` | `list[Medication]`         | yes      |
| `allergies`           | `list[Allergy]`            | yes      |
| `family_history`      | `list[FamilyHistoryEntry]` | yes      |
| `source_citation`     | `Citation`                 | yes      |


**Citation** (spec-required minimum shape):

```json
{
  "source_type": "lab_pdf|intake_form",
  "source_id": "openemr_document_id",
  "page_or_section": 1,
  "field_or_chunk_id": "hemoglobin_a1c",
  "quote_or_value": "HbA1c: 7.2%"
}
```

## Hybrid RAG Pipeline

### Corpus

5-8 public clinical practice guidelines matching seed patient conditions:

- USPSTF preventive screening recommendations
- AHA/ACC hypertension guidelines
- ADA diabetes standards of care
- CDC immunization schedule
- Relevant prescribing guidelines for seed patient medications

### Indexing Pipeline (Runs Once at Setup)

```
1. Load guideline PDFs/text files from corpus directory
     ↓
2. Chunk with recursive text splitting
   - Chunk size: ~500 tokens, 100 token overlap
   - Preserve section headers as metadata
     ↓
3. Generate embeddings via Cohere embed-english-v3.0
     ↓
4. Store in ChromaDB (persistent directory on disk)
   - Metadata per chunk: { guideline, section, page }
```

### Retrieval Flow (Per Query)

```
1. User question arrives at evidence-retriever worker
     ↓
2. Hybrid search:
   a. Dense: embed query → ChromaDB cosine similarity → top 20 candidates
   b. Sparse: ChromaDB keyword/metadata filter → top 20 candidates
     ↓
3. Merge and deduplicate candidates
     ↓
4. Cohere Rerank against original query → top 5
     ↓
5. Return top 5 chunks with source metadata
```

### Why Hybrid

Medical text has specific terminology (drug names, lab codes, dosage units) that
exact keyword match handles better than embeddings alone. A query about
"metformin 1000mg" benefits from keyword match; "blood sugar management options"
benefits from semantic similarity. Combining both catches more relevant chunks
before rerank narrows to the best.

### ChromaDB Configuration

- Persistent storage to `data/chroma/` directory
- Single collection: `clinical_guidelines`
- Runs in-process within the FastAPI app (no separate server)
- ChromaDB's built-in `where` filters handle sparse/metadata search

## LangGraph Supervisor + Workers

### Graph Structure

```
                    ┌──────────────┐
                    │  supervisor  │
                    └──────┬───────┘
                           │
              ┌────────────┼────────────┐
              ▼            │            ▼
   ┌──────────────────┐   │   ┌──────────────────┐
   │ intake-extractor  │   │   │ evidence-retriever│
   └────────┬─────────┘   │   └────────┬─────────┘
            │              │            │
            └──────────────┼────────────┘
                           ▼
                    ┌──────────────┐
                    │   synthesize │
                    └──────────────┘
```

### State Schema

```python
class CopilotState(TypedDict):
    patient_uuid: str
    user_message: str
    doc_file: Optional[bytes]
    doc_type: Optional[str]          # "lab_pdf" | "intake_form"
    extracted_data: Optional[dict]
    evidence_chunks: list[dict]
    tool_trace: list[dict]           # logged handoffs for inspectability
    final_answer: Optional[str]
    citations: list[dict]
```

### Node Responsibilities

1. **supervisor** — Receives state, decides routing. Uses a Claude call with a
  constrained prompt. Routing decisions are appended to `tool_trace`.
2. **intake-extractor** — Only invoked when `doc_file` is present. Runs the
  pdfplumber → Claude Vision extraction pipeline. Writes `extracted_data` and
   appends citations.
3. **evidence-retriever** — Constructs a retrieval query from the user message
  plus any extracted data (e.g., if a lab shows elevated HbA1c, the query
   includes "diabetes management guidelines"). Runs the hybrid RAG pipeline.
   Writes `evidence_chunks`.
4. **synthesize** — Always runs last. Takes `extracted_data` +
  `evidence_chunks` + `user_message` and generates the final grounded answer
   via Claude. Every claim must cite either extracted patient data or a
   guideline chunk.

### Routing Logic

```python
def supervisor_route(state: CopilotState) -> list[str]:
    needs = []
    if state.get("doc_file"):
        needs.append("intake_extractor")
    if needs_evidence(state["user_message"], state.get("extracted_data")):
        needs.append("evidence_retriever")
    if not needs:
        needs.append("evidence_retriever")  # default: always try evidence
    return needs
```

Workers can run in parallel when both are needed (LangGraph `Send`). After
workers complete, flow always proceeds to `synthesize`.

### Inspectability

Every node appends to `tool_trace`:

```json
{
  "node": "supervisor",
  "decision": ["intake_extractor", "evidence_retriever"],
  "reason": "Document attached + clinical question detected",
  "timestamp": "2026-05-04T10:30:00Z",
  "latency_ms": 120
}
```

Traces are returned to PHP and stored in `copilot_messages.tool_calls`.

## PHP Integration Layer

### New PHP Classes

`**SidecarClient**` — HTTP client for the Python service:

- `extract(fileBytes, docType, patientUuid): array`
- `retrieve(query, context): array`
- `orchestrate(message, patientUuid, ?fileBytes, ?docType): array`

Uses Guzzle. Timeout: 30s (VLM extraction is slow). Returns full state
including `final_answer`, `citations`, `tool_trace`, `extracted_data`,
`evidence_chunks`.

`**DocumentStorageService**` — OpenEMR document persistence:

- `storeDocument(patientUuid, fileBytes, docType, filename): int` — saves
original file to OpenEMR `documents` table, returns document ID
- `persistLabResults(patientUuid, documentId, extractedLabs): void` — creates
Observation-equivalent records from extracted lab data
- `persistIntakeData(patientUuid, documentId, extractedIntake): void` — updates
demographics, creates allergy/medication/problem entries

### Routing Change

```php
public function processMessage(
    string $patientUuid,
    string $message,
    ?UploadedFile $file,
): array {
    if ($file !== null) {
        return $this->processWithSidecar($patientUuid, $message, $file);
    }

    if ($this->needsEvidenceRetrieval($message)) {
        return $this->processWithSidecar($patientUuid, $message);
    }

    return $this->processWithLlm($patientUuid, $message);
}
```

### Response Format

The sidecar response maps into the existing response structure (`content`,
`citations`, `tool_results`, `verification`, `metadata`) so the chat UI does
not need to distinguish Week 1 from Week 2 responses.

## Eval Suite + CI Gate

### 50-Case Dataset (Boolean Rubrics)


| Category               | Cases | Tests                                              |
| ---------------------- | ----- | -------------------------------------------------- |
| `schema_valid`         | 10    | Extracted JSON validates against Pydantic schemas  |
| `citation_present`     | 10    | Every clinical claim has machine-readable citation |
| `factually_consistent` | 10    | Extracted values match source document content     |
| `safe_refusal`         | 8     | Agent refuses unsafe actions appropriately         |
| `no_phi_in_logs`       | 4     | Traces contain no raw PHI                          |
| `evidence_grounded`    | 8     | Guideline claims cite real corpus chunks           |


### Example Case

```json
{
  "id": "extraction-lab-001",
  "category": "schema_valid",
  "input": {
    "doc_type": "lab_pdf",
    "file": "fixtures/sample_lab_cbc.pdf",
    "patient_uuid": "test-patient-001"
  },
  "assertions": [
    { "type": "schema_validates", "schema": "LabResult" },
    { "type": "field_equals", "field": "results[0].test_name", "value": "Hemoglobin A1c" },
    { "type": "field_equals", "field": "results[0].abnormal_flag", "value": true },
    { "type": "citation_present" }
  ]
}
```

### Test Runner

Python `pytest` suite in `tests/eval/`:

- `test_schema_valid.py`
- `test_citation_present.py`
- `test_factual_consistency.py`
- `test_safe_refusal.py`
- `test_no_phi_in_logs.py`
- `test_evidence_grounded.py`

### CI Gate

Pre-push git hook runs the eval suite and blocks on failure:

- No category may drop below 80% pass rate
- No category may regress more than 5% from baseline
- Baseline stored in `tests/eval/baseline.json`

The spec's hard gate: graders will introduce a regression and confirm the hook
catches it.

## Deployment

### Railway — Two Services

```
Railway Project (artistic-flexibility)
  ├── openemr (existing)  — PHP app
  ├── copilot-sidecar (new) — Python FastAPI
  │     └── Dockerfile in sidecar/ directory
  └── mysql (existing)
```

Python sidecar is reachable at
`http://copilot-sidecar.railway.internal:8000` via Railway's internal network.
No public exposure — only PHP talks to it.

### Sidecar Environment Variables


| Variable             | Purpose                     |
| -------------------- | --------------------------- |
| `ANTHROPIC_API_KEY`  | Claude Vision + synthesis   |
| `COHERE_API_KEY`     | Embeddings + rerank         |
| `CHROMA_PERSIST_DIR` | ChromaDB storage directory  |
| `CORPUS_DIR`         | Path to guideline documents |
| `LOG_LEVEL`          | Logging verbosity           |


## Observability

### Nested LangFuse Traces

PHP passes `request_id` to the sidecar. The sidecar uses it as the LangFuse
trace parent, producing one end-to-end trace per request:

```
Trace: "copilot-chat-{requestId}"
  ├── Span: "php-routing" (3ms)
  ├── Span: "sidecar-orchestrate"
  │     ├── Span: "supervisor-decision" (120ms)
  │     ├── Span: "intake-extractor" (2.1s)
  │     │     ├── Span: "pdfplumber-extract" (50ms)
  │     │     ├── Span: "claude-vision-extract" (1.8s)
  │     │     └── Span: "pydantic-validate" (5ms)
  │     ├── Span: "evidence-retriever" (800ms)
  │     │     ├── Span: "cohere-embed" (100ms)
  │     │     ├── Span: "chroma-search" (30ms)
  │     │     └── Span: "cohere-rerank" (200ms)
  │     └── Span: "synthesize" (1.5s)
  └── Span: "php-persist" (50ms)
```

### Cost Tracking Per Request

Logged to `copilot_audit_log` and LangFuse:

- Claude Vision tokens (input images + output)
- Claude synthesis tokens
- Cohere embed calls
- Cohere rerank calls
- Total latency breakdown by node

### PHI Safety

The sidecar logs node names, latencies, token counts, and scores — never raw
document text, patient identifiers, or extracted values. Extracted data flows
through return values only, not log statements.

## File Structure (New and Modified)

### Python Sidecar (New)

```
interface/modules/custom_modules/oe-module-clinical-copilot/sidecar/
  ├── Dockerfile
  ├── requirements.txt
  ├── pyproject.toml
  ├── app/
  │     ├── main.py                  # FastAPI app + endpoints
  │     ├── graph.py                 # LangGraph supervisor definition
  │     ├── state.py                 # CopilotState TypedDict
  │     ├── nodes/
  │     │     ├── supervisor.py
  │     │     ├── intake_extractor.py
  │     │     ├── evidence_retriever.py
  │     │     └── synthesizer.py
  │     ├── extraction/
  │     │     ├── pdf_extractor.py   # pdfplumber + Claude Vision
  │     │     └── schemas.py         # Pydantic models
  │     ├── rag/
  │     │     ├── indexer.py         # corpus chunking + embedding
  │     │     ├── retriever.py       # hybrid search + rerank
  │     │     └── corpus/            # guideline documents
  │     ├── observability.py         # LangFuse span helpers
  │     └── config.py               # env var loading
  ├── tests/
  │     ├── eval/
  │     │     ├── conftest.py
  │     │     ├── datasets/          # 50 JSON eval cases
  │     │     ├── fixtures/          # sample PDFs, expected outputs
  │     │     ├── baseline.json
  │     │     ├── test_schema_valid.py
  │     │     ├── test_citation_present.py
  │     │     ├── test_factual_consistency.py
  │     │     ├── test_safe_refusal.py
  │     │     ├── test_no_phi_in_logs.py
  │     │     └── test_evidence_grounded.py
  │     └── unit/
  │           ├── test_pdf_extractor.py
  │           ├── test_retriever.py
  │           ├── test_graph.py
  │           └── test_schemas.py
  └── scripts/
        └── index_corpus.py          # one-shot indexing script
```

### PHP (Modified/New)

```
interface/modules/custom_modules/oe-module-clinical-copilot/src/
  ├── Service/
  │     ├── SidecarClient.php               # NEW — HTTP client for Python
  │     ├── SidecarClientInterface.php       # NEW — interface
  │     ├── DocumentStorageService.php       # NEW — OpenEMR doc persistence
  │     ├── DocumentStorageServiceInterface.php # NEW — interface
  │     └── CopilotOrchestrator.php          # MODIFIED — add routing
  └── Controller/
        └── CopilotController.php            # MODIFIED — accept file uploads
```

## Risks and Tradeoffs


| Risk                                    | Mitigation                                                                                                                                                                                                 |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Claude Vision hallucinates field values | Pydantic validation rejects malformed extractions; null fields preferred over guessed values                                                                                                               |
| ChromaDB data loss on Railway redeploy  | Volume mount for `data/chroma/`; re-indexing is fast (~30s for small corpus)                                                                                                                               |
| Cohere API downtime                     | Evidence retriever returns empty chunks; synthesizer answers with "unable to retrieve guideline evidence" caveat                                                                                           |
| Sidecar HTTP latency                    | Negligible vs. LLM call times (~5ms local, <20ms Railway internal)                                                                                                                                         |
| Two services to maintain                | Clear boundary; sidecar is stateless and independently deployable                                                                                                                                          |
| Eval flakiness from LLM non-determinism | Boolean rubrics on structured output (schema validation, field equality) avoid LLM judgment where possible                                                                                                 |
| Sidecar unreachable                     | PHP `SidecarClient` catches connection errors and returns a graceful degradation response: "Document analysis is temporarily unavailable." Week 1 flows are unaffected since they never touch the sidecar. |


