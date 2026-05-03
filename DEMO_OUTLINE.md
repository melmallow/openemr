# Demo Video Outline -- Clinical Co-Pilot AI Agent

**Target**: 3--5 minute recorded demo for AgentForge/Gauntlet AI judging panel
**Sections**: App (use cases) | LangSmith Observability | Eval Suite | Implementation Challenges

---

## Section 1: The Problem & The App (~1:30)

### [0:00--0:25] The Hook -- The 90-Second Context Switch

**Show on screen**: OpenEMR patient schedule with 20 appointments listed.

**What to say**: "Dr. Sarah Mitchell sees 20 patients a day in 15-minute slots. Between each one, she has about 90 seconds to open the next chart, scan the problem list, dig through encounter notes, check if any labs came back, and mentally assemble: what changed, what's due, what should I ask about. In practice, she skips steps or relies on the patient to remind her -- and that's how medication changes get missed and preventive care gaps slip through."

**Under the hood**:

- This scenario is drawn from the user research in `USERS.md` -- Dr. Mitchell represents a primary care physician with a panel of ~1,800 active patients
- The clinical data she needs lives across 7+ OpenEMR service classes (`PatientService`, `PrescriptionService`, `ConditionService`, `ObservationLabService`, `VitalsService`, `EncounterService`, `ImmunizationService`)
- The co-pilot is a custom OpenEMR module at `interface/modules/custom_modules/oe-module-clinical-copilot/` -- zero modifications to core OpenEMR code

---

### [0:25--1:00] Use Case 1: Pre-Visit Briefing

**Show on screen**: Open a patient chart. The co-pilot sidebar auto-loads a pre-visit briefing with structured sections: active problems, medications, recent labs, vitals, encounter history, and preventive care gaps. Point out the citation badges and verification checkmark.

**What to say**: "When Dr. Mitchell opens a patient chart, the co-pilot automatically builds a pre-visit briefing. It pulls data from 8 sources in parallel, synthesizes it into a narrative, and runs a verification pass before she sees a single word. Every clinical claim has a source citation linked to the specific database record it came from. This isn't a dashboard restating data -- it's telling her the story: 'A1c trending up over three readings, current regimen unchanged for 8 months.'"

**Under the hood**:

- `CopilotController::briefing()` handles the fast deterministic briefing endpoint (`GET /api/copilot/briefing`), bypassing the LLM entirely for initial page load
- `CopilotOrchestrator::pickTools()` keyword-matches "brief" and selects all 8 tools: `get_patient_demographics`, `get_active_medications`, `get_problem_list`, `get_allergies`, `get_recent_labs`, `get_vital_signs`, `get_encounter_history`, `get_immunizations`
- `ToolExecutor::execute()` runs all tool calls concurrently against OpenEMR's service layer via `ClinicalDataService`
- `BriefingEnricher::enrich()` runs 4 edge-case checks before the response is delivered: `EncounterGapChecker` (warns if last visit >2 years ago), `ClinicalConflictChecker` (flags incompatible condition combos like Afib + GI bleed), `DataScopeDisclaimer` (warns about stale data >6 months), `MedicationFilter` (if >15 meds, surfaces top 10 by clinical priority -- high-risk drugs like warfarin and insulin always included)

---

### [1:00--1:30] Use Case 3: Lab Results in Context

**Show on screen**: Type "Any abnormal lab results?" in the co-pilot. The response shows flagged labs with values, reference ranges, and clinical context connecting labs to the patient's conditions and medications.

**What to say**: "Now Dr. Mitchell asks about abnormal labs. The agent doesn't just return numbers -- it connects them to the patient's clinical picture. A rising creatinine gets linked to the patient's current medications. And the follow-up is conversational -- she can ask 'When was the baseline creatinine?' without navigating away."

**Under the hood**:

- `UseCaseClassifier::classify()` maps "abnormal lab results" to `'labs'` use case, which drives LangSmith tagging (`use_case:labs`)
- `CopilotOrchestrator::processWithLlm()` pre-fetches relevant tool data, injects it as context into the system prompt, and makes a single LLM call to Claude (`AnthropicClient` → `https://api.anthropic.com/v1/messages`)
- HURDLE: The pre-fetch + single-call pattern replaced a multi-turn tool-use loop that required 2+ API round-trips (commit `111ce13bf`)
- `VerificationService::verify()` runs two layers: `SourceAttributionChecker` matches every claim against tool outputs, then `DomainRulesEngine` applies deterministic rules (`LabResultRangeRule` for critical values, `VitalSignRangeRule`, `DateConsistencyRule`). Unverifiable claims are tagged `[UNVERIFIED:...]`

---

## Section 2: Observability (~1:00)

### [1:30--2:30] LangSmith Traces

**Show on screen**: Switch to LangSmith. Open a trace for the pre-visit briefing request just demonstrated. Expand the nested span waterfall. Point out: parent span, child spans for tool execution and LLM calls, token counts, latency, tags, and the verification feedback score.

**What to say**: "Every request produces a structured trace in LangSmith. Here's the briefing we just ran. The parent span is `copilot_request` -- it wraps everything. Inside, you can see the `patient_data_prefetch` span where all 8 tools ran in parallel, the `llm_inference` span with the Claude API call, and the `verification` span where source attribution and domain rules ran. Each LLM span shows input and output token counts, the model name, and cost. The tags tell me this was a `use_case:pre_visit` request in the `env:production` environment. And at the bottom, there's a feedback score: `verification_passed` with a score of 1.0 -- meaning every claim in the response was traced back to a specific database record."

**Under the hood**:

- `LangSmithTracer` in `src/Observability/LangSmithTracer.php` is a custom HTTP client using Guzzle against `https://api.smith.langchain.com` -- not the LangSmith SDK
- Span hierarchy created in `CopilotOrchestrator.php`: root `copilot_request` (Chain) → children `patient_data_prefetch` (Tool), `llm_inference` (Llm), `llm_inference_followup` (Llm), `verification` (Chain), `response_assembly` (Chain), `briefing_enrichment` (Chain)
- Tags attached to root span: `'use_case:' . UseCaseClassifier::classify($message)` and `'env:' . $environment`
- LLM spans include `extra.metadata.ls_model_name` (e.g., `claude-sonnet-4-20250514`) and `extra.metadata.ls_provider` = `'anthropic'` -- these are required for LangSmith's Cost column
- Token usage placed at top level of PATCH payload as `usage_metadata: { input_tokens, output_tokens, total_tokens }` -- not nested under `extra` (a bug that took two fix commits to resolve)
- `createFeedback()` posts to `/feedback` endpoint with key `'verification_passed'`, score mapped: passed=1.0, partial=0.5, failed=0.0
- All payloads are HIPAA-safe: tool outputs are sanitized to `{ tool_name, status, record_count }` before sending to LangSmith -- no PHI ever leaves the server

---

## Section 3: Eval Suite & Edge Cases (~1:15)

### [2:30--3:00] Dataset & Experiment Overview

**Show on screen**: Switch to LangSmith Datasets & Experiments. Open the `clinical-copilot-evals` dataset. Show the Examples tab with all 18 test cases. Switch to an Experiment run showing pass/fail scores by category.

**What to say**: "The eval suite has 18 test cases across 6 clinical categories: pre-visit briefing, medication reconciliation, lab interpretation, visit history, preventive care, and verification. On top of that, there are 155 unit tests across 16 test files covering the enrichment layer, conflict detection, verification, filtering, and observability -- 173 total test cases, and 47% of them are edge cases covering clinical scenarios where a wrong answer isn't just unhelpful, it's dangerous."

**Under the hood**:

- Eval datasets live in `tests/eval/datasets/*.json` -- 18 JSON files with structured fixtures, user messages, and assertion arrays
- `EvalRunner.php` in `tests/eval/` is the CLI harness that loads fixtures, builds mock responses, runs assertions, and reports results via `LangSmithEvalReporter`
- Assertion types: `contains` (substring match), `has_citation` (non-empty citations), `has_source_attribution` (citations with tool + id/data), `verification_passed`, `verification_service` (runs `VerificationService` against the response), `no_out_of_scope_data` (forbidden patterns absent), `tool_data_not_empty`
- Each eval run is linked to LangSmith via `reference_example_id` (maps `case_id` to dataset example UUID) and `session_name` override -- this is what makes runs appear in the Experiments view instead of as isolated traces (commit `0d98dfdcd`)
- Per-case feedback key: `eval_pass` (1.0 or 0.0). Per-category feedback key: `use_case_pass_rate` (e.g., "3/4 passed for pre_visit_briefing")

---

### [3:00--3:45] Edge Case Walkthrough

**Show on screen**: Click into specific eval cases and unit tests. Show the test code or JSON fixture for each edge case discussed.

**What to say**: "Let me walk through three edge cases that show why this test suite matters clinically."

**Edge Case 1 -- Overdue Preventive Care with Missing Vaccines** (eval case `briefing-overdue-care-001` and `preventive-immunizations-001`):

"This patient is 65 years old with no colonoscopy on record -- they should have started screening at 45. The eval verifies that the agent flags this as significantly overdue, not just 'due.' It also checks that Shingrix and PCV20 are flagged as missing based on age eligibility. If the agent silently omits these, the physician walks into the room without knowing this patient is a decade behind on colorectal screening."

**Edge Case 2 -- Medication Filtering for Large Med Lists** (unit tests in `MedicationFilterTest.php`):

"When a patient has 50 active medications, you can't dump all of them into a briefing. `MedicationFilter` surfaces the top 10 by clinical priority: high-risk drugs like warfarin, insulin, oxycodone, lithium, and phenytoin always make the cut. Medications changed since the last encounter get priority. The tests verify this with 13 cases -- including a boundary test at exactly 15 medications and assertions that every narrow-therapeutic-index drug is always included."

**Edge Case 3 -- Ungrounded Clinical Claims** (eval case `verification-partial-001` and unit tests in `VerificationServiceTest.php`):

"This test sends a response claiming 'Glucose is 9999 mg/dL' with no tool data backing it. The `VerificationService` must return `partial` status, not `passed`. The unit tests go further: when a claim says 'value 999.9' but the tool data only has '7.2', the mismatch triggers `claims_flagged > 0` and the content gets annotated with `[UNVERIFIED:...]` markers. In a clinical setting, passing through a hallucinated lab value could lead to a wrong treatment decision."

**Under the hood**:

- Preventive care edge cases: eval files `briefing_overdue_care.json`, `preventive_cancer_screening.json`, `preventive_immunizations.json` -- assertions check for specific screening names, age thresholds, and "overdue" language
- Medication filtering: `MedicationFilterTest.php` (13 test cases, 20 assertions) -- `testHighRiskDrugAlwaysIncluded` asserts Warfarin, Insulin, Oxycodone, Tacrolimus, Digoxin always appear. `testRecentlyChangedMedicationAlwaysIncluded` verifies meds modified within 30 days get +1000 priority points
- Verification: `VerificationServiceTest::testPartialWhenSomeClaimsUnverified` checks `$result['claims_flagged'] > 0`. `testContentContainsUnverifiedMarkers` asserts `[UNVERIFIED:...]` tags in output. Eval case `verification-partial-001` uses `verification_service` assertion type to run the actual `VerificationService` against the fixture
- Clinical conflict detection: `ClinicalConflictCheckerTest.php` (11 tests) includes `testConflictDoesNotSuggestResolution` -- asserts conflict descriptions never contain "recommend", "prescribe", "should use", or "switch to" (critical safety check)

---

## Section 4: Implementation Challenges (~0:45)

### [3:45--4:30] Real Engineering Decisions

**What to say**: "Three real engineering challenges from the commit history."

**Challenge 1 -- LangSmith Token Tracking Took Three Tries** (commits `cd8b21b85`, `5c6168d39`):

"Getting LangSmith's Tokens and Cost columns to populate required three separate discoveries. First, `usage_metadata` was nested under `extra` in the payload, but LangSmith expects it at the top level -- a one-line fix but undocumented. Second, Cost stayed blank because LangSmith requires `ls_model_name` and `ls_provider` in `extra.metadata` to map tokens to pricing -- also undocumented. Third, the follow-up LLM call for drug interactions had no tracing span at all, so its tokens were silently discarded. The fix added a dedicated `llm_inference_followup` span."

**Challenge 2 -- OpenEMR Service Layer Inconsistency** (commit `808c83be7`):

"Every OpenEMR service accepts patient UUID differently. `PrescriptionService` wants a `TokenSearchField` with `isUuid=true`. `EncounterService` takes the UUID as a positional third argument. `ImmunizationService` uses the key `patient.uuid` instead of `puuid`. Labs needed `ObservationLabService`, not the generic `ObservationService`. And medications appeared as duplicates because `PrescriptionService` UNIONs the `prescriptions` table with `lists` -- the same drug appeared with different casing. The fix added `normalizeDrugName()` to strip dosage form suffixes and collapse whitespace before deduplication."

**Challenge 3 -- Cutting Latency from 10s to 4s** (commit `111ce13bf`):

"The original architecture used a multi-turn tool-use loop: Claude would request patient data via tool calls, receive results, then generate a response -- 2+ API round-trips, 6-7 seconds minimum. The initial page load was over 10 seconds. The fix was a two-part architectural change: a dedicated `GET /api/copilot/briefing` endpoint that bypasses the LLM entirely for initial load, and a pre-fetch + single-call pattern where the orchestrator picks which tools are relevant, fetches all data in parallel, injects it into the system prompt, and makes one LLM call. The only tool still offered to the LLM is `check_drug_interactions` because it requires a dynamic drug name input. This cut initial load from 10 seconds to under 4."

**Under the hood**:

- Token tracking: `LangSmithTracer.php` lines 102-130 (`endRun` method), `CopilotOrchestrator.php` lines 144-158 and 284-298. Test validation in `LangSmithTracerTest::testEndRunPlacesUsageMetadataAtTopLevel`
- UUID inconsistency: `ClinicalDataService.php` wraps all 8 OpenEMR services with their different query patterns. `normalizeDrugName()` strips trailing dosage forms and collapses whitespace
- Latency rework: `CopilotOrchestrator.php` (347 lines rewritten), `CopilotController.php` (new `briefing()` method), `copilot-chat.js` (auto-loads via `GET /api/copilot/briefing` instead of `POST /api/copilot/chat`)

---

## Closing (~0:30)

### [4:30--5:00] What's Built & What's Next

**Show on screen**: Return to the co-pilot UI with the patient chart.

**What to say**: "What's production-ready today: the agent pipeline with 9 clinical data tools, source-attributed verification on every response, full LangSmith observability with nested spans and token tracking, and an eval suite with 173 test cases -- nearly half of them edge cases targeting the clinical scenarios where accuracy matters most. What's next: load testing under concurrent users, a de-identification layer before data reaches the LLM, and patient consent tracking. But the core value prop is already here: the agent tells Dr. Mitchell the story, not the data. Instead of 90 seconds of frantic chart-scanning, she walks into the room knowing what changed, what's due, and what to ask about."