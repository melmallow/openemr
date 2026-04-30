# Clinical Co-Pilot Module

This module provides an AI-assisted, read-only clinical copilot for OpenEMR.

## Implemented Surfaces

- API endpoints:
  - `GET /api/copilot/status`
  - `POST /api/copilot/chat`
  - `GET /api/copilot/history/:conversationUuid`
- Patient demographics page widget injection for chat UI.
- Clinical data tools over existing OpenEMR service layer.
- Response verification pass with source attribution and deterministic rule hooks.
- Optional Anthropic tool loop (bounded by global `copilot_max_tool_iterations`), LangSmith run ingest, Redis-backed cache for tool payloads.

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

Tool errors use `{ "error": "…", "message": "…" }` (e.g. ACL `forbidden`).

## Verification limitations

- [SourceAttributionChecker](src/Verification/SourceAttributionChecker.php) matches dates, BP-style fractions, and numeric tokens in `content` against a blob built from `tool_results` + `citations`. It does **not** understand paraphrases or free-text synonyms.
- [DomainRulesEngine](src/Verification/DomainRulesEngine.php) runs plausibility checks on vitals/labs/dates when tool payloads are present; [MedicationInteractionRule](src/Verification/Rules/MedicationInteractionRule.php) is intentionally inert until a citeable drug–drug source exists.

## Security and access boundaries

- Route-level auth via OpenEMR REST authorization path.
- Per-tool ACL in `ToolExecutor` / `CopilotToolAcl`.
- Patient scope uses server-resolved active patient UUID (`PatientContextResolver`).
- Module is read-only and does not write to clinical records.

## Compliance notes

- **External telemetry:** LangSmith payloads are aggregates only (counts, latency, verification status). Do not log raw prompts, tool JSON, or patient identifiers to third parties.
- **Conversation retention:** `copilot_messages` / `copilot_conversations` retain transcript text and tool JSON; align retention with local policy.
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

With composer autoload registered for `OpenEMR\Modules\ClinicalCopilot\`, isolated tests under `tests/Tests/Isolated/Modules/ClinicalCopilot/` cover medication normalization and source attribution. Run:

```bash
composer phpunit-isolated -- --filter MedicationNormalizationIsolatedTest
```

## Manual verification (DB + refresh)

1. Log in, open a patient chart with Co-Pilot enabled. Send a message so `POST /api/copilot/chat` succeeds; note `conversationId` in the JSON (or rely on sessionStorage key `clinicalCopilotConversation:{pid}` set by the widget).
2. In MySQL, `SELECT id, role, LENGTH(content), LENGTH(tool_results) FROM copilot_messages ORDER BY id DESC LIMIT 5;` — confirm new rows and non-null `tool_results` for assistant rows when tools ran.
3. Hard-refresh the chart tab: the widget should `GET` history and repaint prior messages without repeating the auto-briefing when history exists.

## Manual acceptance checklist (Conversation UX)

1. **Initial open + auto-briefing:** open a chart with no stored conversation id; widget submits default briefing and renders assistant card.
2. **Suggestion groups:** verify chips render grouped by category (pre-visit, medications, labs, visit history, preventive care).
3. **Loading state:** send a question and confirm textarea/send are disabled and a transient loading message appears.
4. **Retry flow:** force a recoverable failure (disconnect network or temporary API failure), then click `Retry` and confirm last prompt is re-sent.
5. **New conversation:** click `New conversation`, verify old `conversationId` is dropped and a new thread begins.
6. **Clear view:** click `Clear view`, confirm transcript pane clears without deleting server history.
7. **Refresh restore:** after successful exchange, refresh page and confirm history rehydrates from `GET /history/:conversationUuid`.
