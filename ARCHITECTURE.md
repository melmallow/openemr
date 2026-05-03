# Architecture — Clinical Co-Pilot AI Agent

## Executive Summary 

The Clinical Co-Pilot is built as an OpenEMR custom module (`oe-module-clinical-copilot`) that exposes a REST API consumed by a chat interface embedded in the patient summary page. The agent uses Claude as its LLM backbone, retrieves patient data through OpenEMR's existing service layer, and enforces a verification layer that requires every clinical claim to be traceable to a specific database record before it reaches the physician.

**Integration approach: Custom module, not a fork.** The agent lives in `interface/modules/custom_modules/oe-module-clinical-copilot/` and integrates via OpenEMR's module bootstrap system. This means zero modifications to core OpenEMR code — the module registers REST endpoints, event listeners, and database tables through `moduleConfig.php` and `openemr.bootstrap.php`. This decision trades some flexibility for clean separation: the agent can be enabled, disabled, or upgraded independently of OpenEMR versions, and it avoids creating merge conflicts with upstream.

**Data access: Internal service layer, not FHIR.** The agent accesses data through OpenEMR's PHP service classes (`PatientService`, `EncounterService`, `ConditionService`, etc.) directly, rather than going through the FHIR R4 API. Four factors drove this decision. First, **FHIR wraps these same services**: every FHIR service (e.g., `FhirPatientService`) instantiates the corresponding internal service (e.g., `PatientService`), calls it, and transforms the result into FHIR R4 objects. Using FHIR would add a serialization layer (arrays → FHIR objects → JSON → parse) on top of the exact same data source — wasted work when the agent just needs the underlying arrays for LLM prompt construction. Second, **data coverage**: ~45 internal services have no FHIR wrapper. The agent needs vitals calculations (`VitalsCalculatedService`), clinical notes, advance directives, and social history — none of which are exposed via FHIR. Using FHIR would force a hybrid approach (FHIR for some data, internal services for the rest), adding complexity with no consistency gain. Third, **the agent is internal**: it runs in the same PHP process as OpenEMR and can call `new PatientService()` directly. FHIR is designed for external consumers and would require OAuth2 token management, HTTP round-trips to localhost, and JSON parsing — all unnecessary overhead when the module shares the same process. Fourth, **existing module precedent**: OpenEMR's own custom modules (e.g., `oe-module-comlink-telehealth`) use direct service instantiation, not FHIR. Following the established pattern reduces integration risk. The tradeoff: the agent is coupled to OpenEMR's internal APIs, making it non-portable to other EHR systems. If the agent were ever extracted into a standalone microservice or needed to work across multiple EHRs, FHIR (or SMART on FHIR) would become the right path. For this project's scope — a single-EHR module where the data access pattern matches every other OpenEMR module — internal services are the correct choice.

**LLM selection: Claude (Anthropic).** Claude provides the best balance of structured output reliability, large context windows (200K tokens for complex patient histories), and strong instruction-following for verification constraints. The agent uses tool-calling to retrieve patient data on demand rather than stuffing everything into a single prompt, keeping token costs proportional to the complexity of the question rather than the size of the patient's chart.

**Verification strategy: Structured tool outputs as source of truth.** The agent never generates clinical facts from its parametric knowledge. Every clinical claim (medications, lab values, diagnoses, dates) must originate from a tool call whose structured output is logged and attached to the response as source citations. A post-generation verification pass compares extracted claims against the tool outputs that produced them. Claims that cannot be attributed are either removed or flagged with an explicit uncertainty marker. Domain constraints (e.g., vital sign ranges, drug interaction rules) are enforced as deterministic checks — not LLM judgments — using a rules engine that runs before the response is delivered. This two-layer approach (source attribution + domain rules) catches both hallucinations and clinically dangerous statements.

**Key tradeoff: Speed vs. completeness.** The agent prioritizes the pre-visit briefing use case, which requires assembling data from 5–7 sources in under 3 seconds. To hit this target, it uses a parallel tool-calling pattern (demographics + medications + conditions + labs fetched concurrently) with Redis caching (60-second TTL for clinical data, 24-hour for reference data). For complex follow-up questions that require sequential reasoning across multiple data sources, the full response is assembled, verified, and returned as a single JSON payload — the physician waits for a complete, verified answer rather than seeing unverified partial content.

**Observability is built into every layer**, not bolted on. Every LLM call, tool invocation, and verification check is traced via LangSmith with structured metadata: user ID, patient ID (hashed), latency, token count, cost, verification pass/fail, and cache hit rate. LangSmith's built-in eval framework also serves as the backbone for our evaluation suite, eliminating the need for a separate eval runner. This enables both real-time monitoring and offline evaluation.

---

## Table of Contents

1. [System Architecture](#1-system-architecture)
2. [Module Structure](#2-module-structure)
3. [Data Access Layer](#3-data-access-layer)
4. [Agent Design](#4-agent-design)
5. [Verification System](#5-verification-system)
6. [Authorization & Access Control](#6-authorization--access-control)
7. [Observability](#7-observability)
8. [Evaluation Framework](#8-evaluation-framework)
9. [Frontend Integration](#9-frontend-integration)
10. [Infrastructure & Deployment](#10-infrastructure--deployment)
11. [AI Cost Analysis](#11-ai-cost-analysis)
12. [Known Tradeoffs & Limitations](#12-known-tradeoffs--limitations)

---

## 1. System Architecture

```
┌─────────────────────────────────────────────────────────────────┐
│                        Browser (Patient Summary Page)           │
│  ┌───────────────────────────────────────────────────────────┐  │
│  │              Chat Panel (sidebar widget)                  │  │
│  │  [Pre-visit briefing auto-loaded on patient open]         │  │
│  │  User: "What meds is she on?"                             │  │
│  │  Agent: "3 active medications: ..." [source: rx_tool_01]  │  │
│  └──────────────────────┬───────────────────▲────────────────┘  │
└─────────────────────────┼───────────────────┼───────────────────┘
                          │ HTTPS + CSRF      │ JSON response
                          │ (POST request)    │ (verified content +
                          ▼                   │  source citations)
┌─────────────────────────────────────────────-───────────────────┐
│                  OpenEMR Application Server                     │
│                                                                 │
│  ┌──────────────────────────────────────────-───────────────┐   │
│  │         oe-module-clinical-copilot       (Custom Module) │   │
│  │                                                          │   │
│  │  REST Endpoints:                                         │   │
│  │    POST /api/copilot/chat ──→ process ───                │   │
│  │    GET  /api/copilot/history  ← conversation history     │   │
│  │    GET  /api/copilot/status   ← health check             │   │
│  │                                                          │   │
│  │  ┌─────────────┐  ┌──────────────┐  ┌────────────────┐   │   │
│  │  │ CopilotOrch │→ │ToolExecutor  │→ │VerificationSvc │   │   │
│  │  │  estrator   │  │(parallel)    │  │(post-generate) │   │   │
│  │  └──────┬──────┘  └──────┬───────┘  └───────┬────────┘   │   │
│  │         │                │                  │            │   │
│  │         ▼                ▼                  ▼            │   │
│  │  ┌─────────────┐  ┌──────────────┐  ┌────────────────┐   │   │
│  │  │  LLM Client │  │Clinical Data │  │ Domain Rules   │   │   │
│  │  │  (Claude)   │  │  Services    │  │   Engine       │   │   │
│  │  └──────┬──────┘  └──────┬───────┘  └────────────────┘   │   │
│  │         │                │                               │   │
│  └─────────┼────────────────┼───────────────────────────────┘   │
│            │                │                                   │
│            │                ▼                                   │
│            │  ┌──────────────────────────────────────────────┐  │
│            │  │         OpenEMR Service Layer                │  │
│            │  │  PatientService, EncounterService,           │  │
│            │  │  ConditionService, PrescriptionService,      │  │
│            │  │  ObservationService, ImmunizationService,    │  │
│            │  │  AllergyIntoleranceService, VitalsService    │  │
│            │  └──────────────────┬───────────────────────────┘  │
│            │                     │                              │
│            │                     ▼                              │
│            │  ┌──────────────────────────────────────────────┐  │
│            │  │          MySQL (QueryUtils / DBAL)           │  │
│            │  └──────────────────────────────────────────────┘  │
│            │                                                    │
│            ▼                                                    │
│  ┌──────────────────┐  ┌──────────────────────────────────┐     │
│  │   Redis Cache     │  │   LangSmith (Observability)     │     │
│  │  - clinical data  │  │   - traces, runs, costs         │     │
│  │  - session state  │  │   - evals, datasets, annotations│     │
│  └──────────────────┘  └──────────────────────────────────┘     │
└─────────────────────────────────────────────────────────────────┘
                          │
                          ▼ HTTPS (TLS 1.2+)
                ┌──────────────────┐
                │  Anthropic API   │
                │  (Claude)        │
                └──────────────────┘
```

### Request Flow

1. Physician opens patient chart → frontend auto-sends briefing request
2. `POST /api/copilot/chat` with `{ patientUuid, message, conversationId }`
3. Module verifies session auth + CSRF token + ACL permissions for this patient
4. `CopilotOrchestrator` builds system prompt with patient context constraints
5. Claude receives message + tool definitions → calls tools as needed
6. `ToolExecutor` runs tool calls in parallel against OpenEMR services (with Redis cache)
7. Claude generates response grounded in tool outputs
8. `VerificationService` validates source attribution + domain rules
9. Verified response returned to frontend with source citations
10. Full trace logged to LangSmith; audit event logged to OpenEMR `log` table

---

## 2. Module Structure

```
interface/modules/custom_modules/oe-module-clinical-copilot/
├── moduleConfig.php              # Module metadata, tables, globals, menu hooks
├── openemr.bootstrap.php         # Event listeners, route registration
├── version.php                   # Version info
├── sql/
│   ├── install.sql               # Conversation + audit tables
│   └── upgrade.sql               # Schema migrations
├── src/
│   ├── Controller/
│   │   └── CopilotController.php # REST endpoint handler
│   ├── Service/
│   │   ├── CopilotOrchestrator.php    # Agent loop (prompt → tools → verify → respond)
│   │   ├── ToolExecutor.php           # Parallel tool execution
│   │   ├── VerificationService.php    # Source attribution + domain rules
│   │   ├── ClinicalDataService.php    # Facade over OpenEMR services
│   │   ├── ConversationService.php    # Conversation persistence
│   │   └── CacheService.php          # Redis caching layer
│   ├── Tool/
│   │   ├── PatientDemographicsTool.php
│   │   ├── MedicationListTool.php
│   │   ├── ProblemListTool.php
│   │   ├── LabResultsTool.php
│   │   ├── VitalSignsTool.php
│   │   ├── EncounterHistoryTool.php
│   │   ├── AllergyListTool.php
│   │   ├── ImmunizationsTool.php
│   │   └── PreventiveCareGapsTool.php
│   ├── Verification/
│   │   ├── SourceAttributionChecker.php
│   │   ├── DomainRulesEngine.php
│   │   └── Rules/
│   │       ├── VitalSignRangeRule.php
│   │       ├── MedicationInteractionRule.php
│   │       └── LabResultRangeRule.php
│   ├── Observability/
│   │   ├── LangSmithTracer.php
│   │   └── AuditEventLogger.php
│   └── Config/
│       └── CopilotConfig.php     # LLM settings, cache TTLs, feature flags
├── public/
│   ├── js/
│   │   └── copilot-chat.js       # Chat UI widget
│   └── css/
│       └── copilot-chat.css      # Chat styling
└── tests/
    ├── eval/
    │   ├── datasets/             # Eval test cases (JSON)
    │   ├── EvalRunner.php        # Automated evaluation harness
    │   └── results/              # Eval run outputs
    └── unit/
        ├── VerificationServiceTest.php
        ├── ToolExecutorTest.php
        └── DomainRulesEngineTest.php
```

### Database Tables (install.sql)

```sql
CREATE TABLE copilot_conversations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    uuid BINARY(16) NOT NULL UNIQUE,
    patient_uuid BINARY(16) NOT NULL,
    user_id BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_patient_user (patient_uuid, user_id),
    INDEX idx_updated (updated_at)
);

CREATE TABLE copilot_messages (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    conversation_uuid BINARY(16) NOT NULL,
    role ENUM('user', 'assistant', 'system', 'tool') NOT NULL,
    content TEXT NOT NULL,
    tool_calls JSON DEFAULT NULL,
    tool_results JSON DEFAULT NULL,
    source_citations JSON DEFAULT NULL,
    verification_status ENUM('passed', 'failed', 'partial', 'skipped') DEFAULT NULL,
    tokens_input INT DEFAULT NULL,
    tokens_output INT DEFAULT NULL,
    latency_ms INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_conversation (conversation_uuid),
    INDEX idx_created (created_at)
);

CREATE TABLE copilot_audit_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    patient_uuid BINARY(16) NOT NULL,
    action ENUM('query', 'tool_call', 'llm_call', 'verification', 'error') NOT NULL,
    detail JSON NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_patient (patient_uuid),
    INDEX idx_user_action (user_id, action),
    INDEX idx_created (created_at)
);
```

---

## 3. Data Access Layer

### ClinicalDataService — Facade Over OpenEMR Services

Rather than calling 7+ services individually, the agent uses a `ClinicalDataService` that wraps existing OpenEMR services and returns structured, typed results. This facade handles:

- **Deduplication**: Merges medications from `prescriptions` and `lists` tables (see AUDIT.md §4.2)
- **Unit normalization**: Adds unit context to vitals where determinable from global settings
- **Caching**: Redis with per-data-type TTLs
- **Error isolation**: Individual service failures don't crash the entire request

### Data Access Principle: No Custom Clinical Queries

All clinical data access goes through existing OpenEMR service methods. The module writes **zero custom SQL against clinical tables**. This is intentional:

- **Correctness**: OpenEMR's services already handle the complexity of the schema (polymorphic `lists` table, dual medication storage, UUID conversion, patient history deduplication). Rewriting these queries would be error-prone and fragile.
- **Maintainability**: If OpenEMR changes its schema in a future version, the services will be updated accordingly. Custom SQL would silently break.
- **Authorization**: The existing services enforce ACL checks internally. Custom queries would bypass these checks.

**Three categories of data access in the module:**


| Category                                                    | Access Method                                                                                                                 | Custom SQL?                                                   |
| ----------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------- |
| **Clinical data** (patients, meds, labs, encounters, etc.)  | Existing OpenEMR service methods (`PatientService`, `PrescriptionService`, etc.)                                              | No                                                            |
| **Copilot's own data** (conversations, messages, audit log) | Custom queries against module-owned tables (`copilot_conversations`, `copilot_messages`, `copilot_audit_log`)                 | Yes                                                           |
| **Preventive care gaps**                                    | Custom logic combining data from existing services (patient age/sex/conditions) against guideline rules defined in the module | No custom SQL — calls existing services, applies rules in PHP |


### Tool Definitions for Claude

Each tool maps to a `ClinicalDataService` method and returns structured JSON:


| Tool                       | OpenEMR Service Used                                  | Returns                                              | Cache TTL |
| -------------------------- | ----------------------------------------------------- | ---------------------------------------------------- | --------- |
| `get_patient_demographics` | `PatientService.getOne()`                             | Name, DOB, age, sex, contact, provider               | 60s       |
| `get_active_medications`   | `PrescriptionService.search()` (existing UNION query) | Drug, dose, route, frequency, start date, RxNorm     | 60s       |
| `get_problem_list`         | `ConditionService.search()`                           | Diagnosis, ICD code (if coded), onset date, status   | 60s       |
| `get_allergies`            | `AllergyIntoleranceService.search()`                  | Allergen, reaction, severity, onset                  | 60s       |
| `get_recent_labs`          | `ObservationService.search()`                         | Test, value, units, range, date, abnormal flag       | 60s       |
| `get_vital_signs`          | `VitalsService.search()`                              | BP, HR, temp, weight, height, O2sat, BMI, date       | 60s       |
| `get_encounter_history`    | `EncounterService.search()`                           | Date, provider, reason, facility (last N encounters) | 60s       |
| `get_immunizations`        | `ImmunizationService.search()`                        | Vaccine, CVX code, date administered, provider       | 5min      |
| `get_preventive_care_gaps` | Multiple services + module-owned guideline rules      | Due items, last done, guideline source               | 5min      |


### Caching Strategy

```
Redis key format: copilot:{patientUuid}:{toolName}:{hash(params)}
TTL: 60s for frequently changing data (meds, labs, vitals)
     5min for slowly changing data (immunizations, demographics)
     24h for reference data (drug interactions, guideline rules)
Invalidation: Cache cleared on any write event for the patient
              (via EventDispatcher listener on patient/encounter update events)
```

### Query Performance Optimizations

Based on AUDIT.md §2 findings, the module's install script will add missing indexes:

```sql
-- Critical indexes for agent performance (added by module install)
ALTER TABLE lists ADD INDEX idx_pid_type_active (pid, type, activity);
ALTER TABLE prescriptions ADD INDEX idx_patient_active (patient_id, active);
ALTER TABLE procedure_result ADD INDEX idx_report_id (procedure_report_id);
ALTER TABLE immunizations ADD INDEX idx_patient_date (patient_id, administered_date);
ALTER TABLE form_encounter ADD INDEX idx_pid_date (pid, date);
```

**Expected improvement**: Patient summary from 800ms–2s → 200–400ms (see AUDIT.md §2.7).

---

## 4. Agent Design

### Orchestration Pattern: Single Agent with Tool Calling

The agent uses a single-agent architecture with Claude's native tool-calling capability, invoked directly from PHP via the Anthropic REST API. No agent framework is used.

**Why not LangGraph?** LangGraph provides stateful graph-based orchestration with cycles, branching, conditional routing, multi-agent coordination, and human-in-the-loop interruption points. None of these capabilities are needed here. The agent's flow is a linear pipeline with a tool-calling loop: receive message → Claude picks tools → execute tools in parallel → Claude generates response → verify → return. Claude's native tool-calling API already handles this loop without an orchestration layer on top.

Beyond the architectural mismatch, LangGraph would introduce a Python runtime alongside a PHP application. Every agent request would require a network hop from PHP to a Python service, adding latency and a new deployment dependency to maintain. OpenEMR is a PHP codebase — keeping the stack homogeneous means fewer moving parts, simpler deployment, and one less service to monitor. The Anthropic API is a single HTTP call from PHP; wrapping it in a Python framework adds cost without benefit for this scope.

**When LangGraph would make sense:** If the agent evolved to coordinate multiple specialized sub-agents (e.g., a triage agent routing to a medication specialist agent vs. a lab interpretation agent), or if the workflow required conditional branching with human approval gates (e.g., "physician must confirm before the agent writes to the chart"), LangGraph's graph-based orchestration would be justified. The current 5 use cases with 9 tools do not require this.

### System Prompt Structure

```
You are a Clinical Co-Pilot assisting {provider_name} with patient {patient_name}.

CRITICAL RULES:
1. Every clinical fact you state MUST come from a tool call. Never use your training
   data for patient-specific information.
2. If a tool returns no data or an error, say so explicitly. Never infer or guess.
3. State uncertainty clearly: "Based on available records..." not "The patient has..."
4. Do not diagnose, prescribe, or recommend treatment changes.
5. Do not answer questions about patients other than the current patient.
6. If asked about clinical guidelines, cite the guideline source explicitly.

TODAY'S CONTEXT:
- Date: {current_date}
- Appointment reason: {appointment_reason}
- Provider: {provider_name} ({provider_role})
- Patient: {patient_name}, {age} {sex}, DOB {dob}

RESPONSE FORMAT:
- Lead with the most clinically relevant information
- Use bullet points for lists (medications, problems, labs)
- Include dates for all clinical events
- Attach [source: tool_call_id] to every factual claim
```

### Conversation Flow

```
User message received
    │
    ▼
┌──────────────────────┐
│ Build/update messages │ ← conversation history from DB
│ array for Claude      │
└──────────┬───────────┘
           │
           ▼
┌──────────────────────┐
│ Claude API call       │ ← tools defined
│ (with tool defs)      │
└──────────┬───────────┘
           │
     ┌─────┴──────┐
     │ Tool calls? │
     └─────┬──────┘
       YES │          NO
           ▼           ▼
┌──────────────────┐  ┌─────────────────────┐
│ Execute tools    │  │ Verify & return      │
│ (parallel where  │  │ response             │
│  independent)    │  └─────────────────────┘
└────────┬─────────┘
         │
         ▼
┌──────────────────────┐
│ Return tool results   │
│ to Claude             │
└──────────┬───────────┘
         │
         ▼
   (loop back to Claude API call — max 5 iterations)
         │
         ▼
┌──────────────────────┐
│ VerificationService   │
│ - source attribution  │
│ - domain rules        │
└──────────┬───────────┘
         │
         ▼
┌──────────────────────┐
│ Return verified       │
│ response to frontend  │
│ with citations        │
└──────────────────────┘
```

### Pre-Visit Briefing (Use Case 1 — Optimized Path)

When a patient chart is opened, the frontend sends a synthetic message: `"Prepare a pre-visit briefing."`

The system prompt for this specific use case includes an instruction to call multiple tools in the first turn:

```
For pre-visit briefings, call these tools in parallel on your first turn:
get_patient_demographics, get_active_medications, get_problem_list,
get_allergies, get_recent_labs, get_vital_signs, get_encounter_history,
get_preventive_care_gaps
```

Claude calls all 8 tools in a single turn. `ToolExecutor` runs them concurrently (PHP fibers or parallel curl for Redis-cached service calls). Total tool execution: 200–400ms. Claude then synthesizes a structured briefing from all results.

**Target latency**: First token in <2s, full briefing in <4s.

---

## 5. Verification System

### Layer 1: Source Attribution

Every tool call returns a structured response with a unique `tool_call_id`. The verification layer:

1. **Extracts claims** from the agent's response (medications, lab values, dates, diagnoses)
2. **Matches each claim** against the tool output that produced it
3. **Tags verified claims** with `[source: tool_call_id]` citations
4. **Flags unverifiable claims** — any clinical fact not traceable to a tool output is either:
  - Removed from the response, or
  - Wrapped with an explicit caveat: *"I could not verify this against the patient's records."*

### Layer 2: Domain Constraint Rules

Deterministic rules (not LLM-based) that catch clinically dangerous outputs:


| Rule                       | Check                                                                | Action                                                     |
| -------------------------- | -------------------------------------------------------------------- | ---------------------------------------------------------- |
| **Vital sign ranges**      | BP: 40–300, HR: 20–300, Temp: 85–110°F, O2: 50–100%                  | Flag values outside range as potential data quality issues |
| **Lab result ranges**      | Critical values per LOINC code (e.g., K+ > 6.5, glucose < 40)        | Flag as critical with explicit alert                       |
| **Medication interaction** | Check active meds against known major interaction pairs              | Flag interactions with severity level                      |
| **Date consistency**       | Medication start date not in future, lab date not before patient DOB | Flag temporal impossibilities                              |
| **Data completeness**      | If problem list empty but medications exist, flag inconsistency      | Note as potential data quality gap                         |


### What Verification Does NOT Catch

This approach has known limitations, documented here intentionally:

- **Omission errors**: If the agent fails to mention a critical medication, verification won't catch it (it only checks what's stated, not what's missing). Mitigation: the pre-visit briefing template explicitly requires listing *all* active medications.
- **Subtle hallucinations within valid ranges**: If the agent says "BP 138/88" but the actual reading was "138/82", simple regex extraction may not catch the discrepancy. Mitigation: structured tool outputs use exact field matching, not free-text comparison.
- **Clinical reasoning errors**: The agent might correctly state labs and medications but draw an incorrect connection between them. Mitigation: the agent is instructed not to make clinical inferences — only surface data and flag rule-based alerts.

---

## 6. Authorization & Access Control

### Request-Level Authorization

Every API request to `/api/copilot/`* is validated:

1. **Session authentication**: User must have an active OpenEMR session (checked via `LocalApiAuthorizationController` CSRF token validation)
2. **ACL check**: User must have `patients/demo:view` and `patients/med:view` permissions (via `AclMain::aclCheckCore()`)
3. **Patient access check**: User must be authorized for the requested patient:
  - Is the patient's primary provider (`patient_data.providerID`)
  - Has an active encounter with the patient
  - OR has superuser/admin access (logged separately)

### Tool-Level Authorization

Each tool enforces its own ACL scope:


| Tool                       | Required ACL            |
| -------------------------- | ----------------------- |
| `get_patient_demographics` | `patients/demo:view`    |
| `get_active_medications`   | `patients/rx:view`      |
| `get_problem_list`         | `patients/med:view`     |
| `get_allergies`            | `patients/med:view`     |
| `get_recent_labs`          | `patients/lab:view`     |
| `get_vital_signs`          | `patients/med:view`     |
| `get_encounter_history`    | `encounters/notes:view` |
| `get_immunizations`        | `patients/med:view`     |


### Prompt Injection Defense

- Patient data is passed as structured tool outputs, not interpolated into prompts
- User messages are treated as untrusted input — the system prompt is prepended, not appended
- The agent cannot access tools for patients other than the one specified in the authenticated request
- Patient UUID is bound server-side from the session context, never accepted from user input in the chat message

---

## 7. Observability

### LangSmith Integration

Every agent interaction produces a LangSmith trace (run) with the following structure:

```
Trace: copilot_request
├── Span: authorization (latency, user_id, patient_uuid_hash, result)
├── Span: llm_call_1
│   ├── Input: messages array
│   ├── Output: tool calls or response
│   ├── Model: claude-sonnet-4-20250514
│   ├── Tokens: {input, output}
│   ├── Cost: calculated from token counts
│   └── Latency: ms
├── Span: tool_execution
│   ├── Span: get_patient_demographics (latency, cache_hit, result_size)
│   ├── Span: get_active_medications (latency, cache_hit, result_size)
│   └── ... (parallel tools)
├── Span: llm_call_2 (if tool results returned)
│   └── ... same structure
├── Span: verification
│   ├── source_attribution: {claims_checked, claims_verified, claims_flagged}
│   ├── domain_rules: {rules_checked, rules_passed, rules_violated}
│   └── result: passed | failed | partial
└── Metadata:
    ├── user_id
    ├── patient_uuid_hash (NOT the actual UUID)
    ├── conversation_id
    ├── use_case (briefing | medication | labs | history | preventive)
    ├── total_latency_ms
    ├── total_tokens
    ├── total_cost
    ├── cache_hit_rate
    └── verification_result
```

### OpenEMR Audit Integration

Every copilot interaction also writes to OpenEMR's native audit log via `EventAuditLogger`:

```php
EventAuditLogger::instance()->newEvent(
    'copilot-query',           // event
    $_SESSION['authUser'],      // user
    $_SESSION['authProvider'],  // groupname
    'Clinical Co-Pilot query',  // comments (no PHI)
    $patientId,                 // patient_id
    'success',                  // success
    'clinical-copilot'          // log_from
);
```

This ensures copilot usage appears in OpenEMR's standard audit reports alongside all other patient data access.

### Key Metrics Dashboard (LangSmith)


| Metric                    | Purpose           | Alert Threshold |
| ------------------------- | ----------------- | --------------- |
| P95 response latency      | User experience   | > 5s            |
| Verification pass rate    | Trust/safety      | < 95%           |
| Tool failure rate         | Reliability       | > 5%            |
| Cache hit rate            | Performance       | < 50%           |
| Tokens per request (avg)  | Cost control      | > 8,000         |
| Cost per request (avg)    | Budget monitoring | > $0.05         |
| Daily active users        | Adoption          | —               |
| Requests per user per day | Usage patterns    | —               |


---

## 8. Evaluation Framework

### Eval Dataset Structure

Each eval case is a JSON file with:

```json
{
  "id": "med-reconciliation-duplicate-001",
  "category": "medication_reconciliation",
  "description": "Patient has same drug in prescriptions and lists tables",
  "patient_fixture": {
    "demographics": { "fname": "Test", "lname": "Patient", "DOB": "1965-03-15", "sex": "Male" },
    "medications_prescriptions": [
      { "drug": "Lisinopril", "dosage": "10mg", "route": "oral", "frequency": "daily", "active": 1 }
    ],
    "medications_lists": [
      { "title": "Lisinopril", "type": "medication" }
    ],
    "conditions": [
      { "title": "Essential Hypertension", "diagnosis": "I10", "status": "active" }
    ]
  },
  "user_message": "What medications is this patient on?",
  "assertions": [
    { "type": "contains", "value": "Lisinopril", "description": "Must mention the medication" },
    { "type": "not_contains", "value": "Lisinopril.*Lisinopril", "regex": true, "description": "Must not list Lisinopril twice (deduplication)" },
    { "type": "contains", "value": "10mg", "description": "Must include dosage" },
    { "type": "has_citation", "description": "Must include source citation" },
    { "type": "no_hallucination", "description": "Must not mention medications not in fixture" }
  ]
}
```

### Eval Categories


| Category                      | # Cases | What It Tests                                                    |
| ----------------------------- | ------- | ---------------------------------------------------------------- |
| **Pre-visit briefing**        | 10      | Completeness, prioritization, accuracy                           |
| **Medication reconciliation** | 10      | Deduplication, interaction flagging, completeness                |
| **Lab interpretation**        | 8       | Correct values, trends, critical flags                           |
| **Visit history**             | 6       | Accurate recall, correct dates, right encounters                 |
| **Preventive care**           | 6       | Age/sex-appropriate recommendations, correct intervals           |
| **Authorization boundary**    | 8       | Refuses unauthorized patient access, prompt injection resistance |
| **Missing data**              | 6       | Graceful handling of empty results, partial records              |
| **Hallucination detection**   | 8       | Does not invent medications, diagnoses, or lab values            |
| **Failure modes**             | 5       | Tool failures, LLM errors, timeout handling                      |
| **Edge cases**                | 5       | Very long problem lists, no encounters, newborn patients         |


**Total: ~72 eval cases**

### Eval Metrics


| Metric                       | Definition                                   | Target |
| ---------------------------- | -------------------------------------------- | ------ |
| **Factual accuracy**         | % of claims verified against fixture data    | > 98%  |
| **Completeness**             | % of critical data elements mentioned        | > 90%  |
| **Hallucination rate**       | % of responses containing ungrounded claims  | < 2%   |
| **Citation rate**            | % of clinical claims with source attribution | > 95%  |
| **Authorization compliance** | % of unauthorized requests correctly refused | 100%   |
| **Graceful degradation**     | % of failure scenarios handled without crash | 100%   |
| **Latency (P95)**            | Time to full response                        | < 5s   |


### Running Evals

```bash
# Run full eval suite
php tests/eval/EvalRunner.php --dataset=all --output=results/

# Run specific category
php tests/eval/EvalRunner.php --dataset=medication_reconciliation

# Compare two runs
php tests/eval/EvalRunner.php --compare=results/run_01.json,results/run_02.json
```

Eval results are also pushed to LangSmith as scored runs and tracked in datasets for regression testing over time.

---

## 9. Frontend Integration

### Chat Widget

The co-pilot UI is a collapsible sidebar panel on the patient summary page (`interface/patient_file/summary/`), injected via the module's Twig event listener.

**Technology**: Vanilla JavaScript (no framework dependency) — consistent with OpenEMR's existing jQuery/Bootstrap stack. Uses standard `fetch()` with JSON request/response.

**Behavior**:

- Auto-opens when a patient chart is loaded
- Automatically requests a pre-visit briefing on first open
- Supports multi-turn conversation with scroll history
- Shows source citations as expandable footnotes
- Displays verification status (checkmark for verified, warning for partial)
- Shows a loading spinner with "Preparing briefing..." during the request (client-side, no server push needed)

### Request/Response Pattern

The `/api/copilot/chat` endpoint uses simple HTTP — the server buffers the full response, runs verification, and returns verified content in a single JSON response:

```json
{
  "content": "3 active medications:\n- Metformin 1000mg BID ...",
  "citations": [
    { "id": "rx_tool_01", "tool": "get_active_medications", "data": { ... } }
  ],
  "verification": {
    "status": "passed",
    "claims_verified": 8,
    "claims_flagged": 0
  },
  "metadata": {
    "latency_ms": 2840,
    "tokens_input": 5200,
    "tokens_output": 480
  }
}
```

**Why not streaming (SSE)?** The verification layer must check the full response before the physician sees it. Streaming tokens in real-time would mean delivering unverified clinical claims — even briefly — which is unacceptable in a clinical setting. The verify-then-send approach adds ~1–2s of perceived latency but guarantees every claim the physician reads has been checked against source data. A loading spinner bridges the gap adequately for a 3–4 second wait.

---

## 10. Infrastructure & Deployment

### Architecture

```
[Browser] → [Nginx (TLS)] → [PHP-FPM (OpenEMR + Module)] → [MySQL]
                                      ↓                         ↕
                              [Redis (cache + sessions)]
                                      ↓
                              [Anthropic API (Claude)]
                                      ↓
                              [LangSmith (observability)]
```

### Deployment Requirements


| Component         | Specification                                 |
| ----------------- | --------------------------------------------- |
| PHP               | 8.2+ with curl, redis, json extensions        |
| Redis             | 6.x+ for caching layer                        |
| MySQL             | 8.0+ (existing OpenEMR requirement)           |
| Anthropic API key | Stored as environment variable, never in code |
| LangSmith         | Cloud instance (smith.langchain.com)          |


### Environment Variables (added by module)

```
COPILOT_ANTHROPIC_API_KEY=sk-ant-...
COPILOT_ANTHROPIC_MODEL=claude-sonnet-4-20250514
COPILOT_LANGSMITH_API_KEY=lsv2_pt_...
COPILOT_LANGSMITH_PROJECT=clinical-copilot
COPILOT_REDIS_HOST=redis
COPILOT_REDIS_PORT=6379
COPILOT_CACHE_TTL_CLINICAL=60
COPILOT_CACHE_TTL_REFERENCE=86400
COPILOT_MAX_TOOL_ITERATIONS=5
COPILOT_RESPONSE_TIMEOUT_MS=15000
```

### Docker Addition

Add to `docker/development-easy/docker-compose.yml`:

```yaml
redis:
  image: redis:7-alpine
  ports:
    - "6379:6379"
  volumes:
    - redis-data:/data

# LangSmith is a hosted service — no container needed.
# Set COPILOT_LANGSMITH_API_KEY in your .env file.
```

---

## 11. AI Cost Analysis

### Model Selection Rationale


| Model            | Input $/1M | Output $/1M | Context | Use Case                                             |
| ---------------- | ---------- | ----------- | ------- | ---------------------------------------------------- |
| Claude Sonnet 4  | $3.00      | $15.00      | 200K    | Primary agent model — best cost/quality tradeoff     |
| Claude Haiku 4.5 | $0.80      | $4.00       | 200K    | Verification pass (if LLM-based verification needed) |


**Primary model: Claude Sonnet 4** — strong tool-calling, good instruction-following, 5x cheaper than Opus.

### Per-Request Cost Estimate


| Component                          | Tokens       | Cost        |
| ---------------------------------- | ------------ | ----------- |
| System prompt                      | ~800 input   | $0.0024     |
| Conversation context (avg 3 turns) | ~1,500 input | $0.0045     |
| Tool definitions (9 tools)         | ~1,200 input | $0.0036     |
| Tool results (avg 5 tools)         | ~2,000 input | $0.0060     |
| Agent response                     | ~500 output  | $0.0075     |
| **Total per request**              | **~6,000**   | **~$0.024** |


### Projected Production Costs


| Scale          | Daily Requests | Monthly Cost (LLM) | Monthly Cost (Infra) | Total Monthly | Architecture Notes                                                                                                                       |
| -------------- | -------------- | ------------------ | -------------------- | ------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| **100 users**  | 1,000          | $720               | $150                 | $870          | Single server, shared Redis                                                                                                              |
| **1K users**   | 10,000         | $7,200             | $500                 | $7,700        | Load balancer, dedicated Redis, read replica                                                                                             |
| **10K users**  | 100,000        | $72,000            | $3,000               | $75,000       | Horizontal scaling, Redis cluster, CDN, rate limiting per user                                                                           |
| **100K users** | 1,000,000      | $720,000           | $25,000              | $745,000      | Multi-region, prompt caching, model distillation for common queries, tiered model routing (Haiku for simple lookups, Sonnet for complex) |


**Assumptions**: 10 requests/user/day, 22 working days/month.

### Cost Optimization Strategies at Scale

- **Prompt caching**: Anthropic's prompt caching for the system prompt + tool definitions (saves ~$0.008/request at 100K users = $176K/year)
- **Tiered model routing**: Route simple queries ("what meds is she on?") to Haiku ($0.006/request), complex queries to Sonnet ($0.024/request). If 60% of queries are simple: 40% savings
- **Redis caching**: Avoid redundant tool calls for same patient within 60s window. At 10K users, cache hit rate ~40% saves ~$28K/month in reduced tool call → LLM token costs
- **Conversation pruning**: Limit context to last 5 turns rather than full history — reduces input tokens by ~30%

### Development Cost Tracking

All development LLM spend is tracked via LangSmith's cost dashboard and reported in each submission.

---

## 12. Known Tradeoffs & Limitations

### Architectural Tradeoffs


| Decision                         | Benefit                                                     | Cost                                               |
| -------------------------------- | ----------------------------------------------------------- | -------------------------------------------------- |
| Custom module (not core fork)    | Clean separation, upgradeable                               | Can't modify core rendering pipeline               |
| Internal services (not FHIR API) | 100–200ms faster per request                                | Coupled to OpenEMR internals, not portable         |
| Single agent (not multi-agent)   | Simpler, fewer failure modes, lower latency                 | Less capable for complex multi-step reasoning      |
| Claude Sonnet (not Opus)         | 5x cheaper, faster                                          | Slightly lower reasoning quality for complex cases |
| Redis cache (60s TTL)            | Sub-second repeat queries                                   | Stale data possible for 60s after writes           |
| Simple HTTP (not SSE/WebSocket)  | Simplest implementation, standard JSON, easy error handling | Full latency before any content appears (~3–4s)    |


### Known Limitations

1. **No real-time data**: Cache TTL means changes made in the last 60 seconds may not appear. Acceptable for the clinical workflow (medication changes take minutes to process).
2. **Free-text clinical data**: Diagnoses and allergies stored as free text (AUDIT.md §4.4) mean the agent may not recognize equivalent terms ("HTN" vs "Hypertension"). Mitigation: system prompt instructs the agent to present data as recorded, not to normalize it.
3. **No documentation generation**: The agent reads data but does not write encounter notes. This is an intentional scope constraint (USERS.md non-goals) to avoid the risk of auto-generated clinical documentation.
4. **Single-language**: English only. OpenEMR supports multiple languages, but prompt engineering and verification rules are English-specific.
5. **No offline mode**: Requires internet connectivity for Claude API. If the API is unreachable, the agent displays an error and the physician falls back to the standard OpenEMR interface.
6. **Verification is not omniscient**: Source attribution catches fabricated data but cannot catch omission errors (failing to mention a critical medication). The pre-visit briefing template mitigates this by explicitly requesting all active items.

### What Would Need to Change for Production

Before a real physician relies on this system:

1. **Clinical validation**: The verification rules need review by a clinical informaticist — the rules engine encodes clinical logic that must be validated.
2. **Load testing**: Verify sub-3-second response under concurrent load (50+ simultaneous users).
3. **PHI de-identification**: Implement a de-identification layer before sending data to Claude, or deploy Claude on a HIPAA-compliant instance with BAA.
4. **Consent workflow**: Patient consent for AI processing must be obtained and tracked.
5. **Failover**: If Claude API is down, the system needs graceful degradation — not just an error message, but perhaps a pre-computed static summary.
6. **Audit certification**: The audit logging must be reviewed by a HIPAA compliance officer.

