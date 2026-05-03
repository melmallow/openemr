# LLM-Callable Tool Architecture Design

**Date:** 2026-05-03
**Branch:** `feat/drug-interaction-tool`
**Status:** Approved

## Summary

Convert the Clinical Co-pilot from a "fat-context, single-call" architecture
(pre-fetch all data, inject into system prompt, one LLM call with no tools) to a
fully agentic architecture where the LLM decides which clinical tools to call and
when.

## Decisions

| Decision | Choice |
|---|---|
| Which tools are LLM-callable? | All 10 (full agentic) |
| Pre-fetch strategy for LLM path? | None -- LLM requests what it needs |
| Deterministic fallback? | Keep as-is (separate code path, still pre-fetches) |
| Verification scope? | Verify against only the tools the LLM called |
| Tool-use loop budget? | Max 5 iterations (existing `getMaxToolIterations()`), 15s timeout |
| Tool schema source? | `getSchema()` on `ClinicalToolInterface`, implemented per tool |
| Architecture pattern? | Dedicated `ToolUseLoop` service (Approach 2) |

## Section 1: ClinicalToolInterface + Tool Schemas

### Interface Change

Add `getSchema()` to `ClinicalToolInterface`:

```php
interface ClinicalToolInterface
{
    public function getName(): string;

    /** @return array{name: string, description: string, input_schema: array<string, mixed>} */
    public function getSchema(): array;

    /** @return array<string, mixed> */
    public function execute(string $patientUuid): array;
}
```

### Data Tool Schemas

All 9 data tools return a no-input schema since the patient UUID is injected
server-side. Each tool's `description` is specific enough for the LLM to know
when to call it.

Example (`MedicationListTool`):

```php
public function getSchema(): array
{
    return [
        'name' => 'get_active_medications',
        'description' => 'Retrieve all active medications for the current patient, '
            . 'including drug name, dosage, route, RxNorm code, and date range.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

Tool descriptions per tool:

| Tool | Description guidance |
|---|---|
| `get_patient_demographics` | Name, DOB, age, sex |
| `get_active_medications` | Drug name, dosage, route, RxNorm, date range |
| `get_problem_list` | Active diagnoses, conditions, ICD codes |
| `get_allergies` | Allergies with reaction type, severity |
| `get_recent_labs` | Lab results, A1c, CBC, metabolic panel, with reference ranges |
| `get_vital_signs` | Blood pressure, heart rate, weight, BMI, temperature, SpO2 trends |
| `get_encounter_history` | Visit dates, reasons, encounter types |
| `get_immunizations` | Vaccine records, administration dates, completion status |
| `get_preventive_care_gaps` | Patient profile, immunization records, conditions, recent labs for gap analysis |
| `check_drug_interactions` | Already has `getSchema()` -- no change needed |

## Section 2: ToolUseLoop Service

New class: `src/Service/ToolUseLoop.php`

### Constructor Dependencies

- `AnthropicClientInterface` -- makes LLM calls
- `ToolExecutorInterface` -- executes tools by name
- `CopilotConfig` -- max iterations, timeout, model name
- `TracerInterface` -- child spans per LLM call and tool execution
- `LoggerInterface`

### Public API

```php
public function run(
    string $system,
    array $messages,
    array $toolSchemas,
    string $patientUuid,
    string $parentRunId = '',
): ToolUseResult;
```

### Return Type

New value object: `src/Service/ToolUseResult.php`

```php
final readonly class ToolUseResult
{
    /**
     * @param list<array<string, mixed>>              $contentBlocks
     * @param array<string, array<string, mixed>>     $toolResults
     * @param list<string>                            $toolsCalled
     * @param int                                     $iterations
     * @param int                                     $totalInputTokens
     * @param int                                     $totalOutputTokens
     * @param string                                  $stopReason  'end_turn'|'max_iterations'|'timeout'|'error'
     */
    public function __construct(
        public array $contentBlocks,
        public array $toolResults,
        public array $toolsCalled,
        public int $iterations,
        public int $totalInputTokens,
        public int $totalOutputTokens,
        public string $stopReason,
    ) {}
}
```

### Loop Logic

```
iteration = 0
while iteration < maxIterations AND elapsed < timeout:
    response = anthropicClient.createMessage(system, messages, toolSchemas)
    accumulate token usage

    if response has error:
        return ToolUseResult with stopReason='error'

    extract content blocks from response

    if stop_reason == 'end_turn':
        return ToolUseResult with final content + accumulated tool results

    if stop_reason == 'tool_use':
        for each tool_use block in content:
            trace child span for tool execution
            result = toolExecutor.executeOne(patientUuid, toolName)
            store in toolResults[toolName]
            end child span

        append assistant message (content blocks) to messages
        append tool_result message(s) to messages
        iteration++

return ToolUseResult with stopReason='max_iterations'
```

### Key Behaviors

- **Parallel tool calls:** When the LLM requests multiple tools in a single
  response, they are executed sequentially in PHP but all returned in a single
  `tool_result` message.
- **Error forwarding:** If a tool returns an error (ACL denied, exception), the
  error payload is sent back to the LLM as the tool result. The LLM can adapt
  (e.g., "I don't have access to lab results").
- **Timeout:** Checked at the top of each iteration. A single slow tool
  execution is not killed mid-flight.
- **Duplicate calls:** If the LLM calls the same tool twice across iterations,
  the latest result overwrites the earlier one in `toolResults`. This is correct
  -- the final response is based on the most recent data.

## Section 3: Orchestrator Changes

### New Dependency

`ToolUseLoop` added to `CopilotOrchestrator` constructor. `PatientDataPrefetcher`
and `PatientDataFormatter` are no longer needed for the LLM path but remain for
the deterministic fallback.

### New `processWithLlm()` Flow

1. Build system prompt (clinical guidelines only -- no patient data sections)
2. Collect tool schemas from `ToolExecutor::getSchemas()`
3. Filter schemas through `CopilotToolAcl::isAllowed()`
4. Build message history (same as today)
5. Call `toolUseLoop->run(system, messages, schemas, patientUuid, parentRunId)`
6. Extract text from `ToolUseResult::contentBlocks`
7. Parse citations via `CitationParser`
8. Run verification against `ToolUseResult::toolResults`
9. If verification failed: return blocked response
10. Return success response

### New ToolExecutor Method

```php
/** @return list<array<string, mixed>> */
public function getSchemas(): array
{
    return array_values(array_map(
        static fn (ClinicalToolInterface $tool) => $tool->getSchema(),
        $this->tools,
    ));
}
```

ACL filtering in the orchestrator:

```php
$allSchemas = $this->toolExecutor->getSchemas();
$schemas = array_values(array_filter(
    $allSchemas,
    static fn (array $s) => CopilotToolAcl::isAllowed($s['name']),
));
```

### Response Payload Changes

Same top-level shape. New metadata fields:

- `metadata.iterations` -- number of loop rounds
- `metadata.stop_reason` -- how the loop exited
- `metadata.tools_called` -- which tools the LLM invoked

### Unchanged

- `processDeterministic()` -- completely untouched
- Refusal classifier -- still runs before any tool/LLM work
- Response structure -- same shape
- Conversation persistence -- same payload to `ConversationService`

## Section 4: System Prompt Changes

The system prompt no longer references pre-injected data sections. It guides the
LLM on tool use instead.

### Removed

- References to "labeled sections below"
- "Reference only sections relevant to the query"

### Added

```
TOOL USE:
- You have access to clinical data tools for the current patient.
  Call them to retrieve data before answering.
- Do not guess or assume clinical data. If you need information,
  call the appropriate tool.
- When a question spans multiple domains (e.g., "medications and labs"),
  call all relevant tools in parallel.
- If a tool returns an error, acknowledge the gap -- do not fabricate
  data for that domain.
```

### Citation Rules Updated

Citations use the same short labels as today (`[medications]`, `[labs]`, etc.)
for readability. `PatientDataFormatter::SECTION_MAP` already defines the mapping.

```
CITATION RULES:
- When you reference data from a tool result, cite the tool name inline.
  Example: "Metformin 1000mg BID [medications]" or "HbA1c 7.2% [labs]"
- Only cite tools you actually called and received data from.
```

### Unchanged

- Clinical safety rules (don't diagnose, prescribe, or add urgency)
- Data presentation rules (factual, no judgement adjectives)
- Preventive care guidelines (USPSTF/CDC-ACIP/ADA)
- Vital signs trend rules (outlier, gap, missing vital)

### CitationParser

No changes. Already handles short labels.

## Section 5: Verification Changes

Minimal changes. `VerificationService`, `SourceAttributionChecker`,
`DomainRulesEngine`, and all rule classes are unchanged.

### What Changes

The `tool_results` passed to verification contain only the tools the LLM called,
not the full pre-fetched dataset:

```php
$payload = [
    'content'      => $citationResult->cleanContent,
    'tool_results' => $loopResult->toolResults,   // only called tools
    'tool_calls'   => $loopResult->toolsCalled,
];
$verification = $this->verificationService->verify($payload);
```

### Behavior

- **Unfetched domain claims fail:** If the LLM mentions a blood pressure but
  never called `get_vital_signs`, the claim has no source data and is flagged
  as unverifiable. With `$hasToolData = true` (at least one tool was called),
  this triggers `status: 'failed'`.
- **Domain rules check only called tools:** `DomainRulesEngine` only evaluates
  rules for domains present in `tool_results`.
- **Duplicate tool calls:** Latest result wins in the keyed map, which is what
  the LLM's final response is based on.

### Unchanged

- `VerificationService`
- `SourceAttributionChecker`
- `DomainRulesEngine`
- All verification rule classes

## Section 6: Tracing Changes

### New Span Hierarchy (LLM Path)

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

### Span Metadata

- `llm_call_N`: model name, message count, token usage, stop reason
- `tool_exec:{name}`: tool name, success/error, execution time
- `tool_use_loop`: total iterations, tools called, stop reason, total tokens

### Ownership

- `ToolUseLoop` creates and manages the `tool_use_loop` parent span and all
  child spans within it.
- `CopilotOrchestrator` still owns the outer `copilot_request` span and the
  `verification` span.
- Deterministic path tracing stays unchanged.

## Files Changed

| File | Change |
|---|---|
| `src/Tool/ClinicalToolInterface.php` | Add `getSchema()` method |
| `src/Tool/PatientDemographicsTool.php` | Implement `getSchema()` |
| `src/Tool/MedicationListTool.php` | Implement `getSchema()` |
| `src/Tool/ProblemListTool.php` | Implement `getSchema()` |
| `src/Tool/AllergyListTool.php` | Implement `getSchema()` |
| `src/Tool/LabResultsTool.php` | Implement `getSchema()` |
| `src/Tool/VitalSignsTool.php` | Implement `getSchema()` |
| `src/Tool/EncounterHistoryTool.php` | Implement `getSchema()` |
| `src/Tool/ImmunizationsTool.php` | Implement `getSchema()` |
| `src/Tool/PreventiveCareGapsTool.php` | Implement `getSchema()` |
| `src/Service/ToolUseResult.php` | New -- loop result value object |
| `src/Service/ToolUseLoop.php` | New -- tool-use loop service |
| `src/Service/ToolExecutor.php` | Add `getSchemas()` method |
| `src/Service/CopilotOrchestrator.php` | Replace `processWithLlm()`, add `ToolUseLoop` dependency |
| `docs/APPLICATION_FLOW.md` | Update sections 4.2 and 4.3 to reflect agentic architecture |

## Files Unchanged

- `src/Service/AnthropicClient.php` -- already supports tools parameter
- `src/Service/VerificationService.php` -- same interface, different input scope
- `src/Verification/*` -- all rules and checkers unchanged
- `src/Service/PatientDataPrefetcher.php` -- still used by deterministic path
- `src/Service/PatientDataFormatter.php` -- still used by deterministic path
- `src/Service/ResponseFormatter.php` -- still used by deterministic path
- `src/Service/CitationParser.php` -- short labels unchanged
- `src/Service/CopilotToolAcl.php` -- same ACL logic, called from new location
- `src/Config/CopilotConfig.php` -- existing settings sufficient
- `src/Controller/CopilotController.php` -- same orchestrator interface
