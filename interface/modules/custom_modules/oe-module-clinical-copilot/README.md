# Clinical Co-Pilot Module

This module provides an AI-assisted, read-only clinical copilot for OpenEMR.

**Running application:** https://openemr-production-f23e.up.railway.app/

**Cost analysis:** [AI_COST_ANALYSIS.md](AI_COST_ANALYSIS.md)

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
- Module is read-only and does not write to clinical records.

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

## Eval runner (CI-friendly)

From the OpenEMR repo root (requires PHP):

```bash
php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php all
```

Exit code `0` when all dataset cases pass, `1` otherwise. JSON report is printed to stdout. Datasets live under [tests/eval/datasets/](tests/eval/datasets/).

## PHPUnit (isolated)

Copilot unit tests run without a database via the `copilot` test suite in `phpunit-isolated.xml`:

```bash
composer phpunit-isolated -- --testsuite=copilot
```

To run a specific test class:

```bash
composer phpunit-isolated -- --testsuite=copilot --filter RxNavInteractionServiceTest
```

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
