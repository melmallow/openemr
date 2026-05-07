# Clinical Co-Pilot Module

This module provides an AI-assisted, read-only clinical copilot for OpenEMR.

**Running application:** https://openemr-production-f23e.up.railway.app/

**How to use the chat:**
1. Log in with username `admin` / password `pass`
2. Select **Patient Search** in the nav, then **New/Search**
3. Scroll to the bottom and click **Search**
4. Click any patient in the results list
5. The Clinical Co-Pilot chat panel appears in the bottom-right of the patient record

## Implemented Surfaces

- API endpoints:
  - `GET /api/copilot/status`
  - `POST /api/copilot/chat`
  - `GET /api/copilot/briefing` — fast deterministic pre-visit briefing (bypasses LLM)
  - `GET /api/copilot/history/:conversationUuid`
  - `POST /api/copilot/feedback` — records physician feedback (thumbs up/down) with optional comment
- Patient demographics page widget injection for chat UI.
- Clinical data tools over existing OpenEMR service layer.
- Response verification pass with source attribution and deterministic rule hooks.
- Optional Anthropic tool loop (bounded by global `copilot_max_tool_iterations`), observability ingest (LangFuse or LangSmith), Redis-backed cache for tool payloads.
- Python sidecar (FastAPI + LangGraph) for document extraction (PDF lab reports, intake forms) and RAG-backed clinical guideline retrieval.
- Document storage service that writes extracted facts (labs, allergies, medications, problems, family/social history) back into OpenEMR database tables.

## Architecture Overview

The module has two runtime layers:

**PHP layer (OpenEMR)** — handles auth, patient context, conversation persistence, the agentic LLM tool-use loop, verification, and observability. Lives in `src/`.

**Python sidecar** — handles document extraction (PDF → structured JSON) and retrieval-augmented generation (RAG) over a clinical guideline corpus. Deployed as a separate FastAPI service (`sidecar/`). The PHP layer calls it via `SidecarClient` when a document upload or guideline question is detected.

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

## Refusal classifier

`RefusalClassifier::isOutOfScope()` runs before any patient data is fetched. It blocks clearly non-clinical queries (weather, recipes, stock market, general knowledge questions, etc.) and garbage inputs shorter than three characters. The check is intentionally conservative — ambiguous or contextual queries pass through and are handled by the LLM.

## Python sidecar (LangGraph)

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
    ├── evidence_retriever  (guideline-intent question detected)
    │       ↓
    │   synthesizer → END
    │
    └── synthesizer (data-lookup, no workers needed) → END
```

**Supervisor routing logic:**
1. If a document file is present and not yet extracted → `intake_extractor`
2. If the question contains guideline-intent patterns (`should`, `recommend`, `guideline`, `standard of care`, `first-line`, `is it safe`, etc.) → `evidence_retriever`
3. Otherwise (plain data-lookup) → `synthesizer` directly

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

Guideline documents live in `sidecar/app/rag/corpus/`:
- `ada_diabetes_standards_2024.txt`
- `aha_acc_hypertension_2023.txt`
- `cdc_immunization_schedule_2024.txt`
- `uspstf_preventive_screening.txt`

The corpus is indexed on sidecar startup if not already indexed. Index is persisted to `data/chroma/` (ChromaDB for vector search) alongside a `bm25_index.json` for keyword search. Hybrid retrieval combines both.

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

New test classes added in Week 2:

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
