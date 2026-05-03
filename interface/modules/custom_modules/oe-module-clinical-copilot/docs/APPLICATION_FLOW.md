# Clinical Copilot Module - Application Flow

## 1. Module Initialization

### 1.1 Bootstrap (`src/Bootstrap.php`)
- Registers module namespace with OpenEMR's `ModulesClassLoader`
- Subscribes to Symfony `EventDispatcher` events:
  - **RestApiCreateEvent** - registers REST API routes
  - **PatientRenderEvent** - injects chat widget into patient demographics iframe
  - **PatientUpdatedEvent** - invalidates cached clinical data

### 1.2 Route Registration
- `POST /api/copilot/chat` - interactive chat (LLM or deterministic)
- `GET /api/copilot/briefing` - fast pre-visit briefing (deterministic only, <4s target)
- `GET /api/copilot/history/:conversationUuid` - retrieve conversation history
- `GET /api/copilot/status` - module health check

### 1.3 Configuration (`src/Config/CopilotConfig.php`, `moduleConfig.php`)
- User-configurable globals:
  - `copilot_enabled` (bool) - master switch
  - `copilot_llm_enabled` (bool) - requires API key
  - `copilot_anthropic_model` (string) - defaults to `claude-sonnet-4-20250514`
  - `copilot_max_tool_iterations` (int) - max tool-use rounds
  - `copilot_response_timeout_ms` (int) - response deadline
  - `copilot_langsmith_api_key` (string) - optional observability
  - `copilot_redis_url` (string) - optional shared cache
- All settings overridable via environment variables (`COPILOT_LLM_ENABLED`, `COPILOT_ANTHROPIC_API_KEY`, etc.)

---

## 2. Frontend UI

### 2.1 Widget Injection
- Controller renders inline script into patient demographics iframe
- Creates `<div id="clinical-copilot-root">` in `top.document`
- Loads `copilot-chat.css`, `copilot-chat-utils.js`, `copilot-chat.js`
- Exposes `window.ClinicalCopilot.reinit()` for patient switches

### 2.2 UI Components (`public/js/copilot-chat.js`)
- **Header** - title + action buttons (New Conversation, History, Clear, Retry)
- **History area** - message transcript with citations and verification badges
- **Composer** - textarea + Send button
- **Suggestions panel** - categorized prompt chips (Pre-Visit, Medications, Labs, Visit History, Preventive Care)

### 2.3 State Management
```
conversationId  - UUID hex for session grouping
pid             - active patient ID
isLoading       - request in-flight flag
lastUserMessage - for retry support
hadHistoryFromServer - conversation restored from DB
```

### 2.4 User Interaction Flow
1. **On init** - auto-fetches deterministic briefing via `GET /api/copilot/briefing`; caches in `sessionStorage`
2. **Send message** - `POST /api/copilot/chat` with `{message, conversationId}`; renders user bubble, loading state, then assistant response
3. **View history** - `GET /api/copilot/history/:uuid`; loads persisted conversation
4. **New conversation** - clears conversationId, transcript, and suggestions

### 2.5 Response Rendering (`formatAssistantContent`)
- Parses response into clinical sections (Patient, Medications, Labs, etc.)
- **Citation markers** - clickable footnotes with source data popups
- **Verification badges**:
  - Passed (green) - all claims grounded in source data
  - Partial (yellow) - some claims unverified
  - Failed (red) - domain rule violations detected
- **Unverified markers** - wraps unverified claims in `[UNVERIFIED: ...]` with warning icon

---

## 3. Backend API Layer

### 3.1 Controller (`src/Controller/CopilotController.php`)

#### Authorization
- All endpoints require ACL check: `patients` / `demo` permission
- Patient UUID resolved from session (never from client input)
- `hasPatientAccess()` validates the resolved UUID matches request context

#### POST /api/copilot/chat
1. Resolve active patient UUID via `PatientContextResolver`
2. Generate `conversationId` if not provided (`bin2hex(random_bytes(16))`)
3. Build request metadata (hashed user_id, session_id, environment)
4. Delegate to `CopilotOrchestrator.processMessage()`
5. Persist exchange via `ConversationService.recordExchange()`
6. Log audit event
7. Return `{content, citations, tool_results, tool_calls, verification, conversationId}`

#### GET /api/copilot/briefing
1. Same patient resolution as chat
2. Calls orchestrator with `forceDeterministic=true`
3. Hardcoded message: "Prepare a pre-visit briefing."
4. Returns same structure as chat

#### GET /api/copilot/history/:conversationUuid
1. Validate user_id from session
2. `ConversationService.getHistory(uuid, userId)`
3. Returns array of `{role, content, citations, tool_calls, tool_results, created_at}`

---

## 4. Orchestration Layer (`src/Service/CopilotOrchestrator.php`)

### 4.1 Decision Logic (`processMessage`)

```
Request arrives
    |
    v
Check for interaction query (regex: "interactions with X", "safe to...")
    |-- Match --> processInteractionQuery()
    |
    v
Is forceDeterministic OR LLM disabled OR no API key?
    |-- Yes --> processDeterministic()
    |-- No  --> processWithLlm()
```

### 4.2 Deterministic Path (`processDeterministic`)
1. `pickTools()` selects relevant tools by message keywords
2. `ToolExecutor.execute()` fetches all data
3. `formatToolResult()` builds structured text summary
4. Returns content directly (no LLM call)

> **Note:** This path also serves as the fallback when the LLM path fails (i.e., the tool-use loop returns `stopReason='error'`).

### 4.3 LLM Path (`processWithLlm`) — Agentic Tool Use

**Phase 1 — Schema collection**
1. `ToolExecutor.getSchemas()` returns all tool definitions
2. Filter through `CopilotToolAcl` — only include tools the user has ACL for

**Phase 2 — Tool-use loop (`ToolUseLoop.run()`)**
1. Build system prompt (clinical guidelines, tool-use instructions)
2. First LLM call with tool schemas — LLM decides what data to fetch
3. Loop: if `stop_reason === 'tool_use'`, execute requested tools via `ToolExecutor.executeOne()`, append `tool_result` messages, call API again
4. Exit on `end_turn`, max iterations (5), or timeout (15s)
5. Returns `ToolUseResult` with content blocks, all tool results, and metadata

**Phase 3 — Verification**
1. Parse citations from LLM response
2. Run `VerificationService.verify()` against only the tools the LLM called
3. If failed → block response
4. If passed → return content with citations

---

## 5. Data Retrieval Layer

### 5.1 Tool Executor (`src/Service/ToolExecutor.php`)

Manages 10 clinical tools, each implementing `ClinicalToolInterface`. The `getSchemas()` method returns tool definitions (name, description, input schema) for all registered tools, used by the agentic LLM path to advertise available tools.

| Tool | Data Source |
|------|------------|
| `PatientDemographicsTool` | Name, DOB, sex, age |
| `MedicationListTool` | Active medications (RxNorm, dosage, route, dates) |
| `ProblemListTool` | Diagnoses / conditions |
| `AllergyListTool` | Allergies with reactions and severity |
| `LabResultsTool` | Recent lab values (up to 50) |
| `VitalSignsTool` | Vital signs (up to 30) |
| `EncounterHistoryTool` | Visits (up to 25) |
| `ImmunizationsTool` | Vaccine administration records |
| `PreventiveCareGapsTool` | Screening / preventive care gaps |
| `DrugInteractionTool` | Drug-drug interaction checks |

Each tool delegates to `ClinicalDataService` and returns `{entries: [...]}` or `{error, message}`.

### 5.2 Clinical Data Service (`src/Service/ClinicalDataService.php`)

Retrieves raw data from OpenEMR service classes:
- `PatientService` - demographics
- `PrescriptionService` - medications (deduped by RxNorm code)
- `ConditionService` - problem list
- `AllergyIntoleranceService` - allergies
- `ObservationLabService` - lab results
- `VitalsService` - vital signs
- `EncounterService` - encounter history
- `ImmunizationService` - immunizations

### 5.3 Caching (`src/Service/CacheService.php`)
- **In-memory cache** - request-scoped, always active
- **Redis backing** - optional, 600s TTL, shared across requests
- **Key format**: `{tool_name}:{patient_uuid}`
- **Invalidation**: triggered by `PatientUpdatedEvent`

### 5.4 Drug Interaction Service (`src/Service/DrugInteractionService.php`)
- **LLM path** - sends drug list + queried drug to Claude with pharmacology prompt; returns JSON with severity levels (major/moderate/minor); retries on parse failure
- **Deterministic fallback** - returns current medication list for manual review

---

## 6. Briefing Enrichment (`src/Briefing/BriefingEnricher.php`)

Applied when all tools return (full briefing). Adds clinical intelligence on top of raw data:

### 6.1 Encounter Gap Checker
- Detects if no encounter in 12+ months
- Returns warning with gap duration

### 6.2 Clinical Conflict Checker
- Checks problem list for known condition incompatibilities
- Examples: Afib + GI bleed (anticoagulation), CKD + Osteoarthritis (NSAIDs), Heart failure + Asthma (beta-blockers)

### 6.3 Medication Filter
- Hides medications started/ended >30 days from last encounter
- Returns filtered list with explanatory note

### 6.4 Data Scope Disclaimer
- Adds: "This briefing includes only data in OpenEMR"
- Staleness warnings for stale problem list entries

### 6.5 Output Structure
```
BriefingEnrichment {
  prependSections  - clinical conflicts, gap warnings (shown first)
  appendSections   - data scope disclaimer, staleness warnings (shown last)
  filteredMedications - subset of meds (or null if no filtering)
  medicationFilterNote - explanation of filtering
}
```

---

## 7. Verification Layer

### 7.1 Source Attribution Checker (`src/Verification/SourceAttributionChecker.php`)
1. Extract clinical claims from response (dates, blood pressures, numbers, medication names, diagnosis lines)
2. Build index of tool outputs
3. For each claim, search tool outputs for substring match
4. Mark unverified claims with `[UNVERIFIED: ...]` wrappers

### 7.2 Domain Rules Engine (`src/Verification/DomainRulesEngine.php`)
Validates response content against clinical rules:
- **VitalSignRangeRule** - BP 0-300 systolic, HR 40-200, temp 95-106
- **LabResultRangeRule** - lab values within physiologic ranges
- **MedicationInteractionRule** - severe interactions in active list
- **DateConsistencyRule** - chronological encounters, no future dates

### 7.3 Verification Service (`src/Service/VerificationService.php`)
Combines both checkers:
- **passed** - no violations, no flagged claims
- **partial** - no violations, some claims unverifiable
- **failed** - domain rule violations detected

Returns `{status, claims_verified, claims_flagged, verified_claims, unverified_claims, violations, content}`.

---

## 8. Conversation Persistence

### 8.1 Conversation Service (`src/Service/ConversationService.php`)
Dual-path storage:
- **Database** (primary) - if `copilot_conversations` / `copilot_messages` tables exist
- **Session** (fallback) - `SessionInterface::get('conversation:{uuid}')` via `SessionWrapperFactory`

### 8.2 Conversation Repository (`src/Repository/ConversationRepository.php`)
- `ensureConversation()` - upsert conversation row (binary UUID)
- `appendMessage()` - insert message with JSON-encoded tool calls/results
- `getMessagesForConversation()` - JOIN with conversations for auth check

---

## 9. Observability (`src/Observability/LangSmithTracer.php`)

### 9.1 Tracing
- `startRun()` - creates a span in LangSmith (`POST /runs`)
- `endRun()` - closes span with outputs and token usage (`PATCH /runs/{id}`)
- Nested spans via `parentRunId`

### 9.2 Run Hierarchy

**LLM (agentic) path:**
```
copilot_request (Chain)
  +-- tool_use_loop (Chain)
  |   +-- llm_call_1 (Llm)
  |   +-- tool_exec:get_active_medications (Tool)
  |   +-- tool_exec:get_recent_labs (Tool)
  |   +-- llm_call_2 (Llm)
  |   +-- tool_exec:check_drug_interactions (Tool)
  |   +-- llm_call_3 (Llm)
  +-- verification (Chain)
```

**Deterministic / briefing path:**
```
copilot_request (Chain)
  +-- patient_data_prefetch (Tool)
  +-- briefing_enrichment (Chain) [if briefing]
  +-- verification (Chain)
  +-- response_assembly (Chain)
```

### 9.3 Feedback
- Verification results posted as feedback scores:
  - 1.0 = passed, 0.5 = partial, 0.0 = failed

### 9.4 Use Case Classifier (`src/Observability/UseCaseClassifier.php`)
Tags each request by message keywords: `pre_visit`, `medications`, `labs`, `visit_history`, `preventive_care`, `general`.

---

## 10. Security & Access Control

### 10.1 Patient Authorization
- Patient UUID resolved server-side from session `pid` (never from client)
- ACL check: `patients` / `demo` permission required
- `hasPatientAccess()` validates UUID matches session context

### 10.2 Tool ACL (`src/Service/CopilotToolAcl.php`)
- Per-tool access control (extensible)
- Currently: all tools allowed if user has patient access
- Designed for future role-based restrictions (e.g., interaction checks restricted to pharmacists)

### 10.3 Audit Logging
- All queries logged to `copilot_audit_log` (non-PHI)
- Actions: `query`, `tool_call`, `llm_call`, `verification`, `error`

---

## 11. Error Handling & Fallback Paths

| Failure | Fallback |
|---------|----------|
| LLM unavailable | Deterministic tool-based retrieval |
| Interaction check fails | Returns current meds for manual review |
| Database unavailable | Session storage for conversation history |
| Redis unavailable | In-memory cache only |
| Tool execution error | Error object in `tool_results`; other tools continue |
| Verification error | Skips verification, returns content as-is |

---

## 12. Database Schema (`sql/install.sql`)

### copilot_conversations
- `uuid` BINARY(16) UNIQUE - conversation identifier
- `patient_uuid` BINARY(16) - patient reference
- `user_id` BIGINT - clinician reference
- Indexed on `(patient_uuid, user_id)` and `updated_at`

### copilot_messages
- `conversation_uuid` BINARY(16) - parent conversation
- `role` ENUM('user', 'assistant', 'system', 'tool')
- `content` TEXT
- `tool_calls`, `tool_results`, `source_citations` - JSON columns
- `verification_status` ENUM('passed', 'failed', 'partial', 'skipped')
- `tokens_input`, `tokens_output`, `latency_ms` - performance metrics

### copilot_audit_log
- `user_id`, `patient_uuid` - actor and subject
- `action` ENUM('query', 'tool_call', 'llm_call', 'verification', 'error')
- `detail` JSON

---

## 13. Key File Reference

| Component | Path |
|-----------|------|
| Bootstrap | `src/Bootstrap.php` |
| Config | `src/Config/CopilotConfig.php` |
| Controller | `src/Controller/CopilotController.php` |
| Orchestrator | `src/Service/CopilotOrchestrator.php` |
| Tool Executor | `src/Service/ToolExecutor.php` |
| Clinical Tools (10x) | `src/Tool/{Name}Tool.php` |
| Clinical Data Service | `src/Service/ClinicalDataService.php` |
| Drug Interaction Service | `src/Service/DrugInteractionService.php` |
| Anthropic Client | `src/Service/AnthropicClient.php` |
| Cache Service | `src/Service/CacheService.php` |
| Verification Service | `src/Service/VerificationService.php` |
| Source Attribution | `src/Verification/SourceAttributionChecker.php` |
| Domain Rules Engine | `src/Verification/DomainRulesEngine.php` |
| Briefing Enricher | `src/Briefing/BriefingEnricher.php` |
| Conversation Service | `src/Service/ConversationService.php` |
| Conversation Repository | `src/Repository/ConversationRepository.php` |
| LangSmith Tracer | `src/Observability/LangSmithTracer.php` |
| Use Case Classifier | `src/Observability/UseCaseClassifier.php` |
| Tool ACL | `src/Service/CopilotToolAcl.php` |
| Tool Use Loop | `src/Service/ToolUseLoop.php` |
| Tool Use Loop Interface | `src/Service/ToolUseLoopInterface.php` |
| Tool Use Result | `src/Service/ToolUseResult.php` |
| Frontend JS | `public/js/copilot-chat.js` |
| Frontend Utils | `public/js/copilot-chat-utils.js` |
| Database Schema | `sql/install.sql` |
