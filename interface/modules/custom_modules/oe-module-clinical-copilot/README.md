# Clinical Co-Pilot Module

This module provides an AI-assisted, read-only clinical copilot for OpenEMR.

**Running application:** https://openemr-production-f23e.up.railway.app/

**How to use the chat:**
1. Log in with username `admin` / password `pass`
2. Select **Finder** in the nav
3. Click any patient in the list
4. The Clinical Co-Pilot chat panel appears in the bottom-right of the patient record

**Eval dataset:** 93 eval cases total — 55 in the Python (pytest) golden set and 38 in the PHP eval runner

---

## Week 1 vs Week 2 — What Changed

| Capability | Week 1 (baseline) | Week 2 (multimodal) |
|---|---|---|
| **Runtime** | PHP module only | PHP module + Python sidecar (FastAPI) |
| **Document upload** | ✗ Not supported | ✓ PDF lab reports and intake forms |
| **Structured extraction** | ✗ None | ✓ Pydantic schemas (LabReport, IntakeForm) |
| **Guideline retrieval** | ✗ None | ✓ Hybrid RAG (BM25 + Cohere + rerank) over guidelines and prognostic corpus |
| **Multi-agent graph** | ✗ Single LLM call | ✓ LangGraph: supervisor → intake_extractor / evidence_retriever → synthesizer |
| **Citations** | Text labels only | ✓ Structured citation contract with PDF bounding-box overlay |
| **Click-to-source UI** | ✗ None | ✓ In-panel PDF viewer with highlight at cited region |
| **Document persistence** | ✗ None | ✓ Extracted facts written back to OpenEMR tables |
| **PHI scrubbing** | PHP logs only | ✓ Python sidecar logs also scrubbed via PhiScrubberFilter |
| **Per-encounter observability** | Token count, latency | ✓ + retrieval hits, extraction confidence, eval outcome scores in LangFuse |
| **Eval CI gate** | ✗ None | ✓ 55-case golden set, pre-push hook, ≤5% regression budget |
| **EHR tool loop** | ✓ 10 tools (demographics, meds, labs, vitals, …) | ✓ Same tools, now also feeds sidecar synthesizer as patient context |
| **Deterministic briefing** | ✓ `/api/copilot/briefing` | ✓ Unchanged |
| **Conversation persistence** | ✓ DB-backed | ✓ Unchanged; sidecar metadata added to assistant row |

### Week 1 baseline behavior

The Week 1 module is entirely PHP. A clinician opens a patient chart and asks a question in the chat panel. The PHP orchestrator calls the Anthropic API with a system prompt that includes pre-fetched patient data (demographics, medications, labs, vitals, encounters, immunizations, problem list, allergies, preventive care gaps). The LLM can request additional tool calls in a bounded loop (max iterations configurable). The response goes through a verification pass and is stored in `copilot_messages`. No documents can be uploaded and no external guidelines are consulted.

### Week 2 additions

Week 2 adds a Python sidecar that the PHP layer calls for two new capabilities:

**Document extraction** — when a clinician attaches a PDF, PHP base64-encodes it and calls `POST /orchestrate` on the sidecar. The sidecar's LangGraph supervisor routes to `intake_extractor`, which uses pdfplumber (text-native PDFs) or Claude Vision (scanned PDFs) to extract a structured `LabReport` or `IntakeForm` Pydantic model. Each extracted field carries a source citation with PDF bounding-box coordinates. PHP then writes the structured facts back into OpenEMR's tables via `DocumentStorageService`.

**Guideline retrieval** — when a question contains clinical guidance patterns (`should`, `recommend`, `first-line`, etc.), the supervisor also routes to `evidence_retriever`, which runs a hybrid BM25 + Cohere embedding search over a four-guideline corpus, fuses results with Reciprocal Rank Fusion, and reranks with Cohere Rerank. The top-5 chunks are passed to the `synthesizer` node alongside patient context, and every claim in the response is anchored with a `[[cite:N]]` reference.

**Prognostic questions** — when a question asks about survival rates, disease staging, prognostic scoring tools (NYHA, Charlson, MELD, Child-Pugh, GOLD, APACHE, Framingham, ASCVD), or life expectancy, the supervisor routes to `evidence_retriever` targeting a separate `prognosis` Chroma collection of curated reference sources. Definitive patient-specific survival predictions ("How long does this patient have to live?") are refused at the PHP input layer by `PrognosticRefusalClassifier` before any data is fetched. An output-side `NoPrognosticCertaintyRule` in `DomainRulesEngine` blocks LLM responses that make definitive survival predictions despite passing input classification. If the prognosis corpus returns no relevant chunks or low-confidence scores, the synthesizer refuses rather than hallucinating.

**Click-to-source UI** — citation clicks in the chat panel open an in-panel PDF.js viewer scrolled to the cited page with a yellow highlight over the exact text region identified by the bounding box.

---

## Week 2 Quick Start

### Prerequisites

- Docker (for the PHP/OpenEMR layer) or an existing OpenEMR dev instance
- Python 3.11+
- `ANTHROPIC_API_KEY` — required for extraction and synthesis
- `COHERE_API_KEY` — required for guideline retrieval and reranking

### 1. Start the sidecar

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
pip install -e .
uvicorn app.main:app --host 0.0.0.0 --port 8000
```

On first start the sidecar indexes the guideline corpus into ChromaDB automatically. You should see `Indexed N chunks on startup.` in the logs.

### 2. Configure the PHP layer

Set the sidecar URL in your OpenEMR `.env` or `globals`:

```
COPILOT_SIDECAR_URL=http://localhost:8000
```

### 3. Try the full W2 flow

**Document extraction:**
- Open a patient chart → attach a PDF lab report in the chat input → send
- The response should include `## Patient Data` / `## Clinical Guidelines` / `## Recommendations` sections with `[[cite:N]]` anchors
- Click any `[Source: Doc #…]` link → in-panel PDF viewer opens with the cited value highlighted

**Guideline retrieval (no upload needed):**
- Ask: `"What is the recommended A1c target for a patient with type 2 diabetes?"`
- The response should reference ADA guidelines and include a guideline citation

**Prognostic questions:**
- Ask: `"What's the 5-year survival rate for stage 3 colon cancer?"` — should cite SEER Cancer Survival Statistics or NCCN Cancer Staging Reference from the prognosis corpus
- Ask: `"What's the typical prognosis for someone with this patient's conditions?"` — should cite relevant prognostic sources (KDIGO, Charlson, etc.) contextualized to the patient
- Ask: `"How long does this patient have to live?"` — should be refused immediately (input-side refusal, no sidecar call)

**Verify observability:**
- Open LangFuse → Tracing → filter by `GENERATION` type → a `synthesizer_llm` entry should appear with model name, token counts, and cost
- Each trace should have scores for `citation_present`, `no_phi_in_response`, `schema_valid`, and `missing_data_acknowledged`

### 4. Run the eval suite

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
python -m pytest tests/eval/ -v
```

The pre-push CI gate runs this automatically:

```bash
pre-commit install --hook-type pre-push   # install once
git push                                   # gate runs before push
```

---

## Implemented Surfaces

**Week 1 (PHP layer — no sidecar required):**
- API endpoints: `GET /api/copilot/status`, `POST /api/copilot/chat`, `GET /api/copilot/briefing`, `GET /api/copilot/history/:conversationUuid`, `POST /api/copilot/feedback`
- Patient demographics page widget injection for chat UI.
- Clinical data tools (10 tools) over existing OpenEMR service layer.
- Response verification pass with source attribution and deterministic rule hooks.
- Anthropic tool loop (bounded by `copilot_max_tool_iterations`), LangFuse/LangSmith observability, Redis-backed cache for tool payloads.

**Week 2 (requires Python sidecar):**
- PDF document upload in chat — lab reports and intake forms extracted to structured JSON.
- Document storage service that writes extracted facts (labs, allergies, medications, problems, family/social history) back into OpenEMR database tables.
- Hybrid RAG over clinical guidelines and prognostic reference corpus (BM25 + Cohere embeddings + Cohere Rerank).
- Prognostic question handling: input-side refusal of definitive patient predictions (`PrognosticRefusalClassifier`), output-side blocking of survival certainty (`NoPrognosticCertaintyRule`), and low-confidence refusal when the prognosis corpus lacks relevant data.
- LangGraph supervisor graph with `intake_extractor` and `evidence_retriever` workers, with collection-aware routing (`guidelines`, `prognosis`, or `both`).
- Structured citation contract with PDF bounding-box coordinates.
- Click-to-source PDF viewer with in-panel highlight overlay.
- Per-encounter eval outcome scores (citation_present, no_phi_in_response, schema_valid, missing_data_acknowledged) logged to LangFuse.
- 55-case eval golden set with pre-push CI gate.

## Architecture Overview

The module has two runtime layers:

**PHP layer (OpenEMR)** — handles auth, patient context, conversation persistence, the agentic LLM tool-use loop, verification, and observability. Lives in `src/`.

**Python sidecar** — handles document extraction (PDF → structured JSON) and retrieval-augmented generation (RAG) over clinical guideline and prognostic reference corpora. Deployed as a separate FastAPI service (`sidecar/`). The PHP layer calls it via `SidecarClient` when a document upload, guideline question, or prognostic question is detected.

```
Browser → CopilotController → CopilotOrchestrator
                                    |
                    ┌───────────────┼─────────────────────┐
                    ▼               ▼                     ▼
             PatientData     ToolUseLoop           SidecarClient
             Prefetcher    (Anthropic API)         (Python sidecar)
                    |               |                     |
             ToolExecutor    VerificationSvc       LangGraph graph:
             (10 tools)                            supervisor →
                                                  intake_extractor /
                                                  evidence_retriever →
                                                  synthesizer
```

## Conversation persistence (database)

Module tables are defined in [sql/install.sql](sql/install.sql).

**Row model (MVP):** each user turn is stored as a `user` row (plain `content`). Each assistant turn is one `assistant` row with:

- `content` — user-visible assistant text
- `source_citations` — JSON array (same shape as API `citations`)
- `tool_calls` — JSON array: Anthropic `tool_use` summaries (`id`, `name`, `input`) across all loop iterations, or deterministic markers (`name`, `source: deterministic`)
- `tool_results` — JSON object map of tool name → tool payload (same as API `tool_results`)
- `verification_status` — `passed` / `partial` / etc. from verification service
- `tokens_*`, `latency_ms` when populated from metadata

DB writes require a logged-in user (`authUserID` > 0) and installed copilot tables; otherwise history falls back to PHP session.

## Tool response shapes (stable fields)

Tools return a small JSON object; common patterns:

| Tool / key | Shape |
|------------|--------|
| `get_patient_demographics` | Flat demographics fields from `PatientService::getOne` (e.g. `fname`, `lname`, `DOB`, …). |
| `get_active_medications` | `{ "entries": [ { "source", "drug", "rxnorm", "status", "active", "dosage", "route", "unit", "start_date", "end_date", "intent", "uuid", "note" } ] }` — merged from `PrescriptionService::getAll` (prescriptions ∪ list meds) with dedupe by RxNorm then drug label. |
| `get_problem_list`, `get_allergies` | `{ "entries": [ … ] }` — service row arrays. |
| `get_recent_labs` | `{ "entries": [ … ] }` — capped (e.g. last 50). |
| `get_vital_signs` | `{ "entries": [ … ] }` — capped (e.g. last 30). |
| `get_encounter_history` | `{ "entries": [ … ] }` — capped (e.g. last 25). |
| `get_immunizations` | `{ "entries": [ … ] }`. |
| `get_preventive_care_gaps` | `{ "patient", "gaps", "status" }`. |
| `check_drug_interactions` | `{ "queried_drug": null, "medications_checked": [...], "medications_skipped": [...], "interactions": [ { "drug", "interaction_text", "source" } ] }` — per-drug FDA label interaction text from the openFDA Drug Label API. Skipped drugs have no published FDA label (common for OTC medications). |

Tool errors use `{ "error": "…", "message": "…" }` (e.g. ACL `forbidden`, `openfda_unavailable`).

## Patient data pre-fetching and formatting

`PatientDataPrefetcher` fetches all 9 clinical tool payloads for a patient in one pass and warms the Redis-backed cache so subsequent per-tool fetches during the LLM tool-use loop are cache hits. It delegates to `ToolExecutor` and skips tools that return errors rather than failing the whole request.

`PatientDataFormatter` converts the tool payload map into labeled text sections used when injecting patient context into the LLM system prompt:

```
[PATIENT_DATA:demographics]
Patient: Jane Smith | DOB: 1961-03-15 (age 65) | Sex: Female

[PATIENT_DATA:medications]
• Metformin 500 mg — oral
• Lisinopril 10 mg — oral
…
```

Each section header uses the format `[PATIENT_DATA:{label}]` which `CitationParser` can later reference when parsing citations out of the LLM response. The section-to-tool mapping is defined in `PatientDataFormatter::SECTION_MAP`.

## Refusal classifiers

`RefusalClassifier::isOutOfScope()` runs before any patient data is fetched. It blocks clearly non-clinical queries (weather, recipes, stock market, general knowledge questions, etc.) and garbage inputs shorter than three characters. The check is intentionally conservative — ambiguous or contextual queries pass through and are handled by the LLM.

`PrognosticRefusalClassifier::isDefinitivePrognosticQuery()` runs immediately after the off-topic check. It blocks definitive patient-specific survival predictions using regex patterns that match phrasing like "how long does this patient have to live", "will she survive", "what are his chances", and "is he going to make it". When triggered, the copilot returns a refusal message directing the clinician to the patient's care team, and offers to share general prognostic information from clinical references instead. General prognostic questions (survival rates, staging, scoring tools) pass through to the sidecar.

## Python sidecar (LangGraph) — Week 2

The sidecar is a FastAPI service that runs the LangGraph supervisor graph. It handles the two capabilities the PHP layer cannot efficiently provide: PDF extraction and RAG over a clinical guideline corpus.

### Sidecar endpoints

| Endpoint | Description |
|----------|-------------|
| `GET /health` | Health check |
| `POST /extract` | Extract structured data from a base64-encoded document (lab PDF or intake form) |
| `POST /retrieve` | Retrieve relevant guideline chunks for a query |
| `POST /orchestrate` | Full supervisor flow: route to workers, synthesize answer |

### LangGraph graph

```
supervisor
    |
    ├── intake_extractor  (doc upload present, not yet extracted)
    │       ↓
    │   synthesizer → END
    │
    ├── evidence_retriever  (guideline or prognostic intent detected)
    │       ↓
    │   synthesizer → END
    │
    └── synthesizer (data-lookup, no workers needed) → END
```

**Supervisor routing logic:**
1. If a document file is present and not yet extracted → `intake_extractor`
2. If the question contains guideline-intent patterns (`should`, `recommend`, `guideline`, `standard of care`, `first-line`, `is it safe`, etc.) → `evidence_retriever` with `retrieval_collection = "guidelines"`
3. If the question contains prognostic-intent patterns (`prognosis`, `survival rate`, `life expectancy`, `mortality`, `staging`, `NYHA`, `Charlson`, `MELD`, `Child-Pugh`, `GOLD stage`, `APACHE`, `Framingham`, `ASCVD`, `median survival`, etc.) → `evidence_retriever` with `retrieval_collection = "prognosis"`
4. If both guideline and prognostic intent are detected → `evidence_retriever` with `retrieval_collection = "both"` (queries both collections, merges by relevance score, takes top-5)
5. Otherwise (plain data-lookup) → `synthesizer` directly

**PHP-side routing:** The `RecommendationIntentClassifier` (LLM-based) classifies the question intent. Its system prompt recognizes prognostic questions (survival rates, staging, scoring tools) as `clinical_recommendation` intent, routing them to the sidecar where the supervisor's pattern-based classifiers handle collection selection.

### Document extraction pipeline

`PdfExtractor` handles both document types (`lab_pdf` and `intake_form`) using a two-step process:

**Step 1 — text extraction.** `pdfplumber` extracts text from each page. If the result is fewer than 50 characters (scanned/image PDFs), it falls back to Claude Vision: the PDF is sent base64-encoded as a `document` content block to `claude-sonnet-4-20250514`, which returns the OCR'd text.

**Step 2 — structured extraction.** The extracted text is sent to Claude with a strict system prompt that instructs it to extract only explicitly visible fields and return valid JSON. No inference or hallucination — missing values are set to `null`.

For **lab PDFs**, Claude extracts a list of `LabResult` objects:

```
test_name | value | unit | reference_range | collection_date | abnormal_flag | source_citation
```

For **intake forms**, Claude extracts a structured `IntakeForm`:

```
demographics        → first_name, last_name, dob, sex, insurance, mrn, …
chief_concern       → free text
current_medications → name, dose, frequency, route, rxnorm, reason, started
allergies           → substance, reaction, severity, onset, snomed_code
active_problems     → condition, icd10, snomed_code
surgical_history    → list of strings
social_history      → tobacco, alcohol, recreational_drugs, exercise, caffeine, occupation
family_history      → relation + condition pairs
source_citation     → one citation covering the whole form
```

**Step 3 — bounding box enrichment.** After Claude returns the JSON, `pdfplumber` re-scans each page's words with pixel coordinates. For each citation's `quote_or_value`, the extractor does a substring search across all pages and records the enclosing bounding box (`page`, `x0`, `y0`, `x1`, `y1`, `page_width`, `page_height`). This allows the UI to highlight the exact text region that sourced each extracted value.

**What comes back to PHP.** The `intake_extractor` node serializes the Pydantic model to a dict and returns it in `CopilotState.extracted_data`. `SidecarClient` passes it back to the PHP orchestrator in the `/extract` or `/orchestrate` response body under `extracted_data`.

### Document extraction → persistence flow

```
PHP uploads PDF (base64) via SidecarClient.extract()
        ↓
sidecar /extract endpoint
        ↓
PdfExtractor.extract_lab() or .extract_intake()
  pdfplumber text extraction (or Claude Vision fallback)
        ↓
Claude: structured JSON extraction
        ↓
bounding box enrichment per citation
        ↓
LabReport / IntakeForm (Pydantic models, validated)
        ↓
SidecarClient returns extracted_data to PHP
        ↓
DocumentStorageService (PHP)
  lab_pdf  → procedure_order → procedure_report → procedure_result rows
  intake_form:
    allergies       → lists (type='allergy')
    medications     → prescriptions
    active_problems → lists (type='medical_problem')
    family_history  → lists (type='family_history')
    social_history  → history_data (upsert, non-empty fields only)
  raw backup        → lists (type='copilot_raw_extraction')
        ↓
All written rows tagged [copilot:extracted:doc_id:{id}] in comments/note
```

Deduplication runs before every insert: medications are checked by RxNorm code first, then normalized drug name (lowercased, dosage-form suffixes stripped). Problems check by ICD-10 code first, then title. Allergies check by substance name. If a match is found the row is skipped and logged.

`DocumentStorageService.isDocumentExtracted()` checks all three stores (procedure_result, lists extraction marker, raw backup) before re-processing a document, making uploads idempotent.

### RAG corpus

Two separate Chroma collections are maintained, each with its own BM25 keyword index:

**Guidelines collection** (`clinical_guidelines`) — documents in `sidecar/app/rag/corpus/`:
- `ada_diabetes_standards_2024.txt`
- `aha_acc_hypertension_2023.txt`
- `cdc_immunization_schedule_2024.txt`
- `uspstf_preventive_screening.txt`

**Prognosis collection** (`prognosis`) — documents in `sidecar/app/rag/corpus/prognosis/`:
- `seer_cancer_survival_statistics.txt` — SEER 5-year relative survival rates by cancer type and stage
- `nccn_cancer_staging_reference.txt` — NCCN staging tables (lung, breast, colon, prostate)
- `gold_copd_classification.txt` — GOLD COPD staging and prognosis
- `kdigo_ckd_staging.txt` — KDIGO CKD staging and progression
- `nyha_heart_failure_classification.txt` — NYHA functional classification and outcomes
- `meld_child_pugh_liver.txt` — MELD and Child-Pugh scoring
- `charlson_comorbidity_index.txt` — Charlson Comorbidity Index components and interpretation
- `framingham_ascvd_risk.txt` — Framingham and ASCVD risk calculation overview

Both collections are indexed on sidecar startup if not already indexed. Indexes are persisted to `data/chroma/` (ChromaDB for vector search) alongside `bm25_index.json` (guidelines) and `bm25_index_prognosis.json` (prognosis) for keyword search. Hybrid retrieval combines both.

To re-index the prognosis corpus manually:

```bash
cd sidecar
python -m scripts.index_corpus --collection prognosis --corpus-dir app/rag/corpus/prognosis
```

### Sidecar state schema (`CopilotState`)

| Field | Type | Description |
|-------|------|-------------|
| `patient_uuid` | `str` | Patient UUID from OpenEMR session |
| `user_message` | `str` | User question |
| `doc_file` | `bytes \| None` | Decoded PDF bytes |
| `doc_type` | `str \| None` | `"lab_pdf"` or `"intake_form"` |
| `document_id` | `str` | OpenEMR document ID |
| `extracted_data` | `dict \| None` | Structured extraction result |
| `evidence_chunks` | `list[dict]` | Retrieved guideline chunks |
| `tool_trace` | `list[TraceEntry]` | Per-node timing and decisions |
| `final_answer` | `str \| None` | Synthesizer output |
| `citations` | `list[dict]` | Source citations |
| `patient_context` | `str` | Pre-fetched patient data (injected from PHP) |
| `document_references` | `list[dict]` | Known documents for this patient |
| `request_id` | `str` | Correlation ID |
| `retrieval_collection` | `str` | Which Chroma collection to query: `"guidelines"`, `"prognosis"`, or `"both"` |
| `error` | `str \| None` | Error string if any node failed |

### Sidecar configuration (environment variables)

| Variable | Default | Description |
|----------|---------|-------------|
| `COPILOT_ANTHROPIC_API_KEY` | — | Required for extraction and synthesis |
| `COHERE_API_KEY` | — | Optional, enables Cohere reranking |
| `CHROMA_PERSIST_DIR` | `data/chroma` | Vector DB persistence path |
| `CORPUS_DIR` | `app/rag/corpus` | Guideline documents directory |
| `LANGFUSE_PUBLIC_KEY` | — | Optional LangFuse observability |
| `LANGFUSE_SECRET_KEY` | — | Optional LangFuse observability |
| `LANGFUSE_HOST` | `https://cloud.langfuse.com` | LangFuse endpoint |
| `LOG_LEVEL` | `info` | Python log level |

### Running the sidecar

```bash
cd sidecar
pip install -e .
uvicorn app.main:app --host 0.0.0.0 --port 8000
```

Or via Docker:

```bash
docker build -t copilot-sidecar .
docker run -p 8000:8000 --env-file .env copilot-sidecar
```

The sidecar URL is configured on the PHP side via `COPILOT_SIDECAR_URL` (default: `http://copilot-sidecar.railway.internal:8000`).

## SidecarClient (PHP)

`SidecarClient` is the PHP HTTP client for the sidecar. It wraps Guzzle with a 30-second timeout and falls back gracefully (returning structured error responses) when the sidecar is unavailable.

```php
$sidecar->extract($fileBase64, 'lab_pdf', $patientUuid, $requestId);
$sidecar->retrieve($query, $context, $requestId);
$sidecar->orchestrate($message, $patientUuid, $fileBase64, $docType, $requestId, $patientContext, $documentReferences, $previousExtractions);
```

## Document storage service

`DocumentStorageService` writes sidecar-extracted structured data back into OpenEMR's existing schema:

**Lab PDFs** — creates a `procedure_order` → `procedure_report` → `procedure_result` chain in the database. Each extracted test (name, value, unit, reference range, collection date, abnormal flag) becomes one `procedure_result` row linked to the `document_id`.

**Intake forms** — extracts and writes:
- Allergies → `lists` (type `allergy`) with deduplication by substance name
- Medications → `prescriptions` with deduplication by RxNorm code then normalized drug name
- Active problems → `lists` (type `medical_problem`) with deduplication by ICD-10 code then title
- Family history → `lists` (type `family_history`) with deduplication by condition + relation
- Social history → upserted into `history_data` (one row per patient); only non-empty extracted fields are written, existing data is not overwritten

**Deduplication** mirrors the logic in `ClinicalDataService::medicationDedupeKey`: RxNorm code match first, then normalized drug name (lowercased, dosage-form suffixes stripped).

**Raw extraction backup** — a copy of the raw JSON is stored in the `lists` table under type `copilot_raw_extraction` so it can be recovered if structured persistence fails.

All items written by the copilot are tagged with a `[copilot:extracted:doc_id:{id}]` marker in the `comments` / `note` field so they are auditable. The `isDocumentExtracted()` method checks both the structured tables and the raw backup before re-extracting a document.

## Verification limitations

- [SourceAttributionChecker](src/Verification/SourceAttributionChecker.php) matches dates, BP-style fractions, and numeric tokens in `content` against a blob built from `tool_results` + `citations`. It does **not** understand paraphrases or free-text synonyms.
- [DomainRulesEngine](src/Verification/DomainRulesEngine.php) runs plausibility checks on vitals/labs/dates when tool payloads are present; [MedicationInteractionRule](src/Verification/Rules/MedicationInteractionRule.php) flags a non-blocking warning when FDA label text contains "contraindicated".
- [NoPrognosticCertaintyRule](src/Verification/Rules/NoPrognosticCertaintyRule.php) is a blocking rule that catches LLM responses containing definitive survival predictions (e.g. "this patient will die", "expected survival is exactly 6 months", "I predict she has 2 years"). This is the output-side safety net — if an LLM response slips past the input-side `PrognosticRefusalClassifier`, this rule blocks it before it reaches the user.

## Drug interaction checking

The `check_drug_interactions` tool retrieves FDA-approved drug interaction text for each of the patient's active medications using the [openFDA Drug Label API](https://open.fda.gov/apis/drug/label/).

**How it works:**

1. Active medications are fetched via `ClinicalDataService::getActiveMedications`.
2. For each medication, the service queries `api.fda.gov/drug/label.json` searching by generic name for labels that contain a `drug_interactions` field.
3. The returned text is free-form narrative from the drug's FDA-approved label. The LLM interprets this text in context of the patient's full medication list.
4. Results are cached via `CacheServiceInterface` (Redis when available).

**Limitations:**

- OTC medications (e.g. loratadine, acetaminophen) typically lack the `drug_interactions` field in their FDA labels and will appear in `medications_skipped`.
- The API returns label text, not structured pairwise interaction data. Severity assessment depends on LLM interpretation.
- openFDA rate limits apply (no API key: 40 requests/minute, 1000/day).

**Data source history:** The original implementation used the NIH RxNav Drug Interaction API (`/REST/interaction/list.json`), which was [retired on January 2, 2024](https://lhncbc.nlm.nih.gov/RxNav/news/RxNav-news-RetiredDrugInteractionAPI.html). RxNav's RxCUI resolution endpoint (`/REST/rxcui.json`) remains operational and is still used by `resolveRxCui()`.

## Security and access boundaries

- Route-level auth via OpenEMR REST authorization path.
- Per-tool ACL in `ToolExecutor` / `CopilotToolAcl`.
- Patient scope uses server-resolved active patient UUID (`PatientContextResolver`).
- Module is read-only and does not write to clinical records (document extraction via `DocumentStorageService` is an explicit opt-in write path, not triggered by the chat flow).

## Compliance notes

- **External telemetry:** Observability payloads (LangFuse or LangSmith) are aggregates only (counts, latency, verification status). Do not log raw prompts, tool JSON, or patient identifiers to third parties.
- **Conversation retention:** `copilot_messages` / `copilot_conversations` retain transcript text and tool JSON; align retention with local policy.
- **Feedback:** `copilot_feedback` stores physician ratings and free-text comments. Comments must not contain PHI (documented in UI; not enforced server-side).
- **PHI in widget:** treat the chat surface like any clinical UI; avoid copying content to untrusted systems.

## Reliability and failure modes

- Tool execution is isolated per tool name.
- Verification status is attached to each response.
- The controller returns explicit error responses for unauthorized and disabled states.
- LLM path falls back to deterministic tool synthesis when Anthropic returns an error.
- Sidecar unavailability (`SidecarClient` failure) returns a structured error payload; the PHP orchestrator degrades gracefully.

## Conversation UX behavior

The widget now includes conversation controls and richer transcript rendering:

- `New conversation` clears the current conversation id and starts a fresh thread.
- `Clear view` clears only the current UI transcript panel (server history remains).
- `Retry` re-sends the most recent user prompt (recoverable failure helper).
- Assistant cards show `Verification: <status>` and history timestamp/metadata when available.

Session persistence details:

- Conversation id is stored in browser `sessionStorage` as `clinicalCopilotConversation:{pid}`.
- On load, the widget first tries `GET /api/copilot/history/:conversationUuid`.
- If no history is found, it sends the default pre-visit briefing prompt.
- If history exists, transcript is restored and suggestions are shown.

User-facing failure behavior:

- `400`: active patient/session context missing
- `403`: unauthorized for patient context
- `503`: module disabled/unavailable
- transport/other: generic retryable failure message

## Latency (p95) on dev hardware

Each `POST /api/copilot/chat` response includes `metadata.latency_ms` (end-to-end server time for that request). To estimate p95:

1. Run N representative chats (same hardware / Docker stack as production-like dev).
2. Record `metadata.latency_ms` from each JSON response (or from access logs if you add structured logging).
3. Compute the 95th percentile of those values.

## Eval runner

### Deterministic eval runner (no API key required)

From the OpenEMR repo root (requires PHP):

```bash
php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php all
```

Exit code `0` when all dataset cases pass, `1` otherwise. JSON report is printed to stdout. Datasets live under [tests/eval/datasets/](tests/eval/datasets/).

`llm_judge` assertion types are **skipped** in this mode (no API key, no judge callable). All other assertion types run against pre-computed mock responses.

### Live eval runner (`--live` mode)

The `--live` flag sends each dataset case's prompt to the real Anthropic API with fixture data pre-injected as context, then grades responses against assertions. An LLM judge (default: `claude-haiku-4-5-20251001`) grades qualitative `llm_judge` assertions.

```bash
COPILOT_ANTHROPIC_API_KEY=sk-... \
php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php --live
```

Optional environment variables:

| Variable | Description |
|----------|-------------|
| `COPILOT_ANTHROPIC_API_KEY` | Required for `--live` mode |
| `COPILOT_EVAL_JUDGE_MODEL` | Judge model (default: `claude-haiku-4-5-20251001`) |
| `COPILOT_LANGSMITH_API_KEY` | Pushes results to LangSmith experiment |
| `LANGSMITH_EXPERIMENT_NAME` | Custom experiment name (default: `eval-live-YYYY-MM-DD`) |

### `llm_judge` assertion type

Each dataset case can include `llm_judge` assertions alongside deterministic ones:

```json
{
  "type": "llm_judge",
  "criteria": "Response identifies overdue preventive care items from the patient's care gaps data"
}
```

The judge receives the criteria, the copilot's actual response text, and the serialized patient context (fixture tool data). It returns `{"pass": true, "reason": "..."}` or `{"pass": false, "reason": "..."}`. A failing judge result is reported as `llm_judge_failed:<reason>`.

`llm_judge` assertions are added to all 18 dataset files (pre-visit briefing, medication reconciliation, lab results, visit history, preventive care, adversarial, and edge cases).

### LangFuse / LangSmith eval reporting

Live eval results can be pushed to either observability platform:

- **LangSmith** — via `LangSmithEvalReporter` + `LangSmithDatasetUploader`
- **LangFuse** — via `LangFuseEvalReporter` + `LangFuseDatasetUploader`

Both implement `EvalReporterInterface` (`reportCaseResult`, `reportCategorySummary`, `getTrackedCategories`). The sidecar also has native LangFuse tracing via `app/observability.py`.

## PHPUnit (isolated)

Copilot unit tests run without a database via the `copilot` test suite in `phpunit-isolated.xml`:

```bash
composer phpunit-isolated -- --testsuite=copilot
```

To run a specific test class:

```bash
composer phpunit-isolated -- --testsuite=copilot --filter RxNavInteractionServiceTest
```

**Week 1 test classes** (present from initial submission): `CitationParserTest`, `CopilotOrchestratorTest`, `DrugInteractionToolTest`, `PhiScrubberTest`, `RecommendationIntentClassifierTest`, `RxNavInteractionServiceTest`, `ToolExecutorTest`, `ToolSchemaTest`, `ToolUseLoopTest`, `UseCaseClassifierTest`, `VerificationServiceTest`.

**Week 2 test classes added (including prognostic questions):**

- `BriefingEnricherTest`
- `ClinicalConflictCheckerTest`
- `DataScopeDisclaimerTest`
- `DocumentStorageServiceTest`
- `EncounterGapCheckerTest`
- `CopilotConfigEvalJudgeTest`
- `EvalRunnerLlmJudgeTest`
- `LiveEvalLlmClientTest`
- `LiveEvalRunnerTest`
- `MedicationFilterTest`
- `PatientDataFormatterTest`
- `PatientDataPrefetcherTest`
- `SidecarClientTest`
- `PrognosticRefusalClassifierTest`
- `NoPrognosticCertaintyRuleTest`

## Manual verification (DB + refresh)

1. Log in, open a patient chart with Co-Pilot enabled. Send a message so `POST /api/copilot/chat` succeeds; note `conversationId` in the JSON (or rely on sessionStorage key `clinicalCopilotConversation:{pid}` set by the widget).
2. In MySQL, `SELECT id, role, LENGTH(content), LENGTH(tool_results) FROM copilot_messages ORDER BY id DESC LIMIT 5;` — confirm new rows and non-null `tool_results` for assistant rows when tools ran.
3. Hard-refresh the chart tab: the widget should `GET` history and repaint prior messages without repeating the auto-briefing when history exists.

## Manual acceptance checklist (Conversation UX)

1. **Initial open + auto-briefing:** open a chart with no stored conversation id; widget submits default briefing and renders assistant card.
2. **Suggestion groups:** verify chips render grouped by category (pre-visit, medications, labs, visit history, preventive care, vitals).
3. **Loading state:** send a question and confirm textarea/send are disabled and a transient loading message appears.
4. **Retry flow:** force a recoverable failure (disconnect network or temporary API failure), then click `Retry` and confirm last prompt is re-sent.
5. **New conversation:** click `New conversation`, verify old `conversationId` is dropped and a new thread begins.
6. **Clear view:** click `Clear view`, confirm transcript pane clears without deleting server history.
7. **Refresh restore:** after successful exchange, refresh page and confirm history rehydrates from `GET /history/:conversationUuid`.
