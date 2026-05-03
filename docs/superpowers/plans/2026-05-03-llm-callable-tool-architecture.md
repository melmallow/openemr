# LLM-Callable Tool Architecture Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Convert the Clinical Co-pilot from fat-context single-call to fully agentic architecture where the LLM decides which clinical tools to call.

**Architecture:** A new `ToolUseLoop` service handles the Anthropic API tool-use cycle (call LLM, execute requested tools, feed results back, repeat until `end_turn` or budget exhausted). The orchestrator delegates to this loop instead of pre-fetching all data. Verification checks only tools the LLM actually called.

**Tech Stack:** PHP 8.2, PHPUnit 11, Anthropic Messages API (tool_use), existing `AnthropicClient`, `ToolExecutor`, `VerificationService`

**Spec:** `docs/superpowers/specs/2026-05-03-llm-callable-tool-architecture-design.md`

**Test runner:** `composer phpunit-isolated` (runs without Docker/DB)

**Base path:** `interface/modules/custom_modules/oe-module-clinical-copilot`

---

## File Structure

| File | Action | Responsibility |
|---|---|---|
| `src/Tool/ClinicalToolInterface.php` | Modify | Add `getSchema()` method |
| `src/Tool/PatientDemographicsTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/MedicationListTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/ProblemListTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/AllergyListTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/LabResultsTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/VitalSignsTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/EncounterHistoryTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/ImmunizationsTool.php` | Modify | Implement `getSchema()` |
| `src/Tool/PreventiveCareGapsTool.php` | Modify | Implement `getSchema()` |
| `src/Service/ToolUseResult.php` | Create | Readonly value object for loop results |
| `src/Service/ToolUseLoop.php` | Create | Tool-use loop: LLM call cycle with iteration/timeout budget |
| `src/Service/ToolExecutor.php` | Modify | Add `getSchemas()` method |
| `src/Service/CopilotOrchestrator.php` | Modify | Replace `processWithLlm()` to use `ToolUseLoop` |
| `tests/unit/ToolSchemaTest.php` | Create | Test all tools return valid Anthropic schemas |
| `tests/unit/ToolUseLoopTest.php` | Create | Test loop logic: end_turn, multi-iteration, timeout, errors |
| `tests/unit/CopilotOrchestratorTest.php` | Modify | Update LLM-path tests for agentic architecture |

---

### Task 1: Add `getSchema()` to `ClinicalToolInterface`

**Files:**
- Modify: `src/Tool/ClinicalToolInterface.php`

- [ ] **Step 1: Add `getSchema()` to the interface**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

interface ClinicalToolInterface
{
    public function getName(): string;

    /**
     * Anthropic-compatible tool definition.
     *
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function getSchema(): array;

    /**
     * @return array<string, mixed>
     */
    public function execute(string $patientUuid): array;
}
```

- [ ] **Step 2: Verify the codebase compiles with the new method**

Run: `php -l src/Tool/ClinicalToolInterface.php`

Expected: `No syntax errors detected`

Note: At this point, existing tool classes that implement `ClinicalToolInterface` will be broken because they don't implement `getSchema()` yet. That's expected -- we fix them in Tasks 2-3.

- [ ] **Step 3: Commit**

```bash
git add src/Tool/ClinicalToolInterface.php
git commit -m "feat(clinical-copilot): add getSchema() to ClinicalToolInterface"
```

---

### Task 2: Implement `getSchema()` on all 9 data tools

**Files:**
- Modify: `src/Tool/PatientDemographicsTool.php`
- Modify: `src/Tool/MedicationListTool.php`
- Modify: `src/Tool/ProblemListTool.php`
- Modify: `src/Tool/AllergyListTool.php`
- Modify: `src/Tool/LabResultsTool.php`
- Modify: `src/Tool/VitalSignsTool.php`
- Modify: `src/Tool/EncounterHistoryTool.php`
- Modify: `src/Tool/ImmunizationsTool.php`
- Modify: `src/Tool/PreventiveCareGapsTool.php`

- [ ] **Step 1: Add `getSchema()` to `PatientDemographicsTool`**

Add this method to the class:

```php
public function getSchema(): array
{
    return [
        'name' => 'get_patient_demographics',
        'description' => 'Retrieve patient demographics: name, date of birth, age, and sex.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 2: Add `getSchema()` to `MedicationListTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_active_medications',
        'description' => 'Retrieve all active medications for the current patient, including drug name, dosage, route, RxNorm code, and date range.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 3: Add `getSchema()` to `ProblemListTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_problem_list',
        'description' => 'Retrieve the active problem list: diagnoses, conditions, and ICD codes with onset dates.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 4: Add `getSchema()` to `AllergyListTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_allergies',
        'description' => 'Retrieve documented allergies with reaction type and severity.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 5: Add `getSchema()` to `LabResultsTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_recent_labs',
        'description' => 'Retrieve recent lab results including HbA1c, CBC, metabolic panel, lipid panel, and other ordered labs with values, units, reference ranges, and abnormal flags.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 6: Add `getSchema()` to `VitalSignsTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_vital_signs',
        'description' => 'Retrieve all vital sign readings: blood pressure, heart rate, temperature, weight, height, BMI, SpO2, and respiration rate. Returns multiple readings for trend analysis.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 7: Add `getSchema()` to `EncounterHistoryTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_encounter_history',
        'description' => 'Retrieve recent encounter (visit) history with dates, reasons, and encounter types.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 8: Add `getSchema()` to `ImmunizationsTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_immunizations',
        'description' => 'Retrieve immunization records: vaccine names, administration dates, and completion status.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 9: Add `getSchema()` to `PreventiveCareGapsTool`**

```php
public function getSchema(): array
{
    return [
        'name' => 'get_preventive_care_gaps',
        'description' => 'Retrieve data for preventive care gap analysis: patient profile (age, sex), immunization records, active conditions, recent labs, and encounter history. Use with USPSTF, CDC-ACIP, and ADA guidelines to identify overdue screenings.',
        'input_schema' => [
            'type' => 'object',
            'properties' => (object) [],
            'required' => [],
        ],
    ];
}
```

- [ ] **Step 10: Verify all files parse**

Run: `find src/Tool -name '*.php' -exec php -l {} \;`

Expected: `No syntax errors detected` for each file.

- [ ] **Step 11: Commit**

```bash
git add src/Tool/
git commit -m "feat(clinical-copilot): implement getSchema() on all 9 data tools"
```

---

### Task 3: Test all tool schemas

**Files:**
- Create: `tests/unit/ToolSchemaTest.php`

- [ ] **Step 1: Write the test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Tool\AllergyListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ClinicalToolInterface;
use OpenEMR\Modules\ClinicalCopilot\Tool\DrugInteractionTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\EncounterHistoryTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ImmunizationsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\LabResultsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\MedicationListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\PatientDemographicsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\PreventiveCareGapsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ProblemListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\VitalSignsTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolSchemaTest extends TestCase
{
    /**
     * @return array<string, array{ClinicalToolInterface}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function toolProvider(): array
    {
        return [
            'demographics' => [new PatientDemographicsTool()],
            'medications' => [new MedicationListTool()],
            'problems' => [new ProblemListTool()],
            'allergies' => [new AllergyListTool()],
            'labs' => [new LabResultsTool()],
            'vitals' => [new VitalSignsTool()],
            'encounters' => [new EncounterHistoryTool()],
            'immunizations' => [new ImmunizationsTool()],
            'preventive_care' => [new PreventiveCareGapsTool()],
            'drug_interactions' => [new DrugInteractionTool()],
        ];
    }

    #[DataProvider('toolProvider')]
    public function testSchemaHasRequiredFields(ClinicalToolInterface $tool): void
    {
        $schema = $tool->getSchema();

        self::assertArrayHasKey('name', $schema);
        self::assertArrayHasKey('description', $schema);
        self::assertArrayHasKey('input_schema', $schema);
        self::assertSame($tool->getName(), $schema['name']);
        self::assertNotEmpty($schema['description']);
        self::assertSame('object', $schema['input_schema']['type']);
    }
}
```

- [ ] **Step 2: Run the test**

Run: `composer phpunit-isolated -- --filter ToolSchemaTest`

Expected: 10 tests pass (one per tool).

- [ ] **Step 3: Commit**

```bash
git add tests/unit/ToolSchemaTest.php
git commit -m "test(clinical-copilot): add schema validation tests for all clinical tools"
```

---

### Task 4: Add `getSchemas()` to `ToolExecutor`

**Files:**
- Modify: `src/Service/ToolExecutor.php`
- Modify: `tests/unit/ToolExecutorTest.php`

- [ ] **Step 1: Write the failing test**

Add to `tests/unit/ToolExecutorTest.php`:

```php
public function testGetSchemasReturnsAllToolSchemas(): void
{
    $executor = new ToolExecutor();
    $schemas = $executor->getSchemas();

    // 10 tools registered: 9 data tools + drug interactions
    $this->assertCount(10, $schemas);

    $names = array_column($schemas, 'name');
    $this->assertContains('get_patient_demographics', $names);
    $this->assertContains('get_active_medications', $names);
    $this->assertContains('get_problem_list', $names);
    $this->assertContains('get_allergies', $names);
    $this->assertContains('get_recent_labs', $names);
    $this->assertContains('get_vital_signs', $names);
    $this->assertContains('get_encounter_history', $names);
    $this->assertContains('get_immunizations', $names);
    $this->assertContains('get_preventive_care_gaps', $names);
    $this->assertContains('check_drug_interactions', $names);

    // Each schema has required Anthropic fields
    foreach ($schemas as $schema) {
        $this->assertArrayHasKey('name', $schema);
        $this->assertArrayHasKey('description', $schema);
        $this->assertArrayHasKey('input_schema', $schema);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `composer phpunit-isolated -- --filter ToolExecutorTest::testGetSchemasReturnsAllToolSchemas`

Expected: FAIL — `getSchemas()` method does not exist.

- [ ] **Step 3: Implement `getSchemas()` in `ToolExecutor`**

Add this method to `ToolExecutor`:

```php
/**
 * Return Anthropic-compatible tool schemas for all registered tools.
 *
 * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
 */
public function getSchemas(): array
{
    return array_values(array_map(
        static fn (ClinicalToolInterface $tool): array => $tool->getSchema(),
        $this->tools,
    ));
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `composer phpunit-isolated -- --filter ToolExecutorTest`

Expected: All tests pass.

- [ ] **Step 5: Commit**

```bash
git add src/Service/ToolExecutor.php tests/unit/ToolExecutorTest.php
git commit -m "feat(clinical-copilot): add getSchemas() to ToolExecutor"
```

---

### Task 5: Create `ToolUseResult` value object

**Files:**
- Create: `src/Service/ToolUseResult.php`

- [ ] **Step 1: Create the value object**

```php
<?php

/**
 * Value object returned by ToolUseLoop after the LLM tool-use cycle completes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

final readonly class ToolUseResult
{
    /**
     * @param list<array<string, mixed>>          $contentBlocks    Final LLM content blocks
     * @param array<string, array<string, mixed>> $toolResults      Tool results keyed by tool name
     * @param list<string>                        $toolsCalled      Ordered list of tool names invoked
     * @param int                                 $iterations       Number of loop iterations used
     * @param int                                 $totalInputTokens
     * @param int                                 $totalOutputTokens
     * @param string                              $stopReason       'end_turn'|'max_iterations'|'timeout'|'error'
     */
    public function __construct(
        public array $contentBlocks,
        public array $toolResults,
        public array $toolsCalled,
        public int $iterations,
        public int $totalInputTokens,
        public int $totalOutputTokens,
        public string $stopReason,
    ) {
    }
}
```

- [ ] **Step 2: Verify syntax**

Run: `php -l src/Service/ToolUseResult.php`

Expected: `No syntax errors detected`

- [ ] **Step 3: Commit**

```bash
git add src/Service/ToolUseResult.php
git commit -m "feat(clinical-copilot): add ToolUseResult value object"
```

---

### Task 6: Create `ToolUseLoop` service with tests

**Files:**
- Create: `src/Service/ToolUseLoop.php`
- Create: `tests/unit/ToolUseLoopTest.php`

- [ ] **Step 1: Write the failing test — single-turn end_turn**

Create `tests/unit/ToolUseLoopTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutorInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolUseLoop;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ToolUseLoopTest extends TestCase
{
    private AnthropicClientInterface&MockObject $anthropicClient;
    private ToolExecutorInterface&MockObject $toolExecutor;
    private TracerInterface&MockObject $tracer;
    private ToolUseLoop $loop;

    protected function setUp(): void
    {
        $this->anthropicClient = $this->createMock(AnthropicClientInterface::class);
        $this->toolExecutor = $this->createMock(ToolExecutorInterface::class);
        $this->tracer = $this->createMock(TracerInterface::class);
        $this->tracer->method('startRun')->willReturn('span-id');

        putenv('COPILOT_LLM_ENABLED=1');
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key');

        $this->loop = new ToolUseLoop(
            anthropicClient: $this->anthropicClient,
            toolExecutor: $this->toolExecutor,
            config: new CopilotConfig(),
            tracer: $this->tracer,
            logger: new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LLM_ENABLED');
        putenv('COPILOT_ANTHROPIC_API_KEY');
    }

    public function testEndTurnWithNoToolCalls(): void
    {
        $this->anthropicClient->method('createMessage')
            ->willReturn([
                'content' => [['type' => 'text', 'text' => 'The patient has no allergies on file.']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
            ]);

        $result = $this->loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Any allergies?']],
            toolSchemas: [],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('end_turn', $result->stopReason);
        self::assertSame(0, $result->iterations);
        self::assertSame([], $result->toolsCalled);
        self::assertSame([], $result->toolResults);
        self::assertSame(100, $result->totalInputTokens);
        self::assertSame(20, $result->totalOutputTokens);
        self::assertCount(1, $result->contentBlocks);
        self::assertSame('The patient has no allergies on file.', $result->contentBlocks[0]['text']);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest::testEndTurnWithNoToolCalls`

Expected: FAIL — class `ToolUseLoop` does not exist.

- [ ] **Step 3: Implement `ToolUseLoop`**

Create `src/Service/ToolUseLoop.php`:

```php
<?php

/**
 * Agentic tool-use loop for the Anthropic Messages API.
 *
 * Calls the LLM, executes any requested tools, feeds results back, and repeats
 * until the LLM returns end_turn, the iteration budget is exhausted, or the
 * timeout is reached.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ToolUseLoop
{
    public function __construct(
        private readonly AnthropicClientInterface $anthropicClient,
        private readonly ToolExecutorInterface $toolExecutor,
        private readonly CopilotConfig $config,
        private readonly TracerInterface $tracer,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param string                                          $system       System prompt
     * @param list<array<string, mixed>>                      $messages     Conversation messages
     * @param list<array{name: string, description: string, input_schema: array<string, mixed>}> $toolSchemas
     * @param string                                          $patientUuid  Injected server-side
     * @param string                                          $parentRunId  Tracing parent span
     */
    public function run(
        string $system,
        array $messages,
        array $toolSchemas,
        string $patientUuid,
        string $parentRunId = '',
    ): ToolUseResult {
        $maxIterations = $this->config->getMaxToolIterations();
        $timeoutMs = $this->config->getResponseTimeoutMs();
        $t0 = microtime(true);

        $loopRunId = $this->tracer->startRun(
            'tool_use_loop',
            RunType::Chain,
            ['max_iterations' => $maxIterations, 'tool_count' => count($toolSchemas)],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $toolResults = [];
        $toolsCalled = [];
        $totalInputTokens = 0;
        $totalOutputTokens = 0;
        $contentBlocks = [];
        $iteration = 0;

        while ($iteration < $maxIterations) {
            $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
            if ($elapsedMs >= $timeoutMs) {
                $this->tracer->endRun($loopRunId, [
                    'stop_reason' => 'timeout',
                    'iterations' => $iteration,
                    'tools_called' => $toolsCalled,
                ]);
                return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'timeout');
            }

            // ── LLM call ────────────────────────────────────────────────
            $llmRunId = $this->tracer->startRun(
                'llm_call_' . ($iteration + 1),
                RunType::Llm,
                ['model' => $this->config->getAnthropicModel(), 'message_count' => count($messages)],
                ['ls_model_name' => $this->config->getAnthropicModel(), 'ls_provider' => 'anthropic'],
                $loopRunId !== '' ? $loopRunId : null,
            );

            $response = $this->anthropicClient->createMessage($system, $messages, $toolSchemas);

            $inputTokens = 0;
            $outputTokens = 0;
            if (isset($response['usage']) && is_array($response['usage'])) {
                $inputTokens = is_int($response['usage']['input_tokens'] ?? null) ? $response['usage']['input_tokens'] : 0;
                $outputTokens = is_int($response['usage']['output_tokens'] ?? null) ? $response['usage']['output_tokens'] : 0;
            }
            $totalInputTokens += $inputTokens;
            $totalOutputTokens += $outputTokens;

            $usageMetadata = $inputTokens > 0 || $outputTokens > 0
                ? ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'total_tokens' => $inputTokens + $outputTokens]
                : null;

            // ── Error from API ───────────────────────────────────────────
            if (isset($response['error'])) {
                $this->logger->warning('LLM call failed in tool-use loop', ['error' => $response['error'], 'iteration' => $iteration]);
                $this->tracer->endRun($llmRunId, ['error' => $response['error']], $usageMetadata);
                $this->tracer->endRun($loopRunId, [
                    'stop_reason' => 'error',
                    'iterations' => $iteration,
                    'tools_called' => $toolsCalled,
                ]);
                return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'error');
            }

            /** @var list<array<string, mixed>> $responseBlocks */
            $responseBlocks = is_array($response['content'] ?? null) ? $response['content'] : [];
            $rawStopReason = $response['stop_reason'] ?? 'end_turn';
            $stopReason = is_string($rawStopReason) ? $rawStopReason : 'end_turn';

            $this->tracer->endRun($llmRunId, [
                'stop_reason' => $stopReason,
                'content_blocks' => count($responseBlocks),
            ], $usageMetadata);

            // ── end_turn: LLM is done ────────────────────────────────────
            if ($stopReason === 'end_turn') {
                $contentBlocks = $responseBlocks;
                $this->tracer->endRun($loopRunId, [
                    'stop_reason' => 'end_turn',
                    'iterations' => $iteration,
                    'tools_called' => $toolsCalled,
                    'total_input_tokens' => $totalInputTokens,
                    'total_output_tokens' => $totalOutputTokens,
                ]);
                return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'end_turn');
            }

            // ── tool_use: execute requested tools ────────────────────────
            $toolUseBlocks = array_filter(
                $responseBlocks,
                static fn (array $block): bool => ($block['type'] ?? '') === 'tool_use',
            );

            $toolResultMessages = [];
            foreach ($toolUseBlocks as $block) {
                $toolName = is_string($block['name'] ?? null) ? $block['name'] : '';
                $toolUseId = is_string($block['id'] ?? null) ? $block['id'] : '';

                if ($toolName === '' || $toolUseId === '') {
                    continue;
                }

                $toolSpanId = $this->tracer->startRun(
                    'tool_exec:' . $toolName,
                    RunType::Tool,
                    ['tool_name' => $toolName],
                    [],
                    $loopRunId !== '' ? $loopRunId : null,
                );

                $toolResult = $this->toolExecutor->executeOne($patientUuid, $toolName);

                $hasError = array_key_exists('error', $toolResult);
                $this->tracer->endRun($toolSpanId, [
                    'tool_name' => $toolName,
                    'success' => !$hasError,
                ]);

                $toolResults[$toolName] = $toolResult;
                $toolsCalled[] = $toolName;

                $toolResultMessages[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content' => json_encode($toolResult, JSON_THROW_ON_ERROR),
                ];
            }

            // Append assistant turn (all content blocks) and tool results to messages
            $messages[] = ['role' => 'assistant', 'content' => $responseBlocks];
            $messages[] = ['role' => 'user', 'content' => $toolResultMessages];

            $iteration++;
        }

        // Exhausted iteration budget
        $this->tracer->endRun($loopRunId, [
            'stop_reason' => 'max_iterations',
            'iterations' => $iteration,
            'tools_called' => $toolsCalled,
        ]);

        return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'max_iterations');
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest::testEndTurnWithNoToolCalls`

Expected: PASS

- [ ] **Step 5: Write test — single tool call then end_turn**

Add to `ToolUseLoopTest`:

```php
public function testSingleToolCallThenEndTurn(): void
{
    $callCount = 0;
    $this->anthropicClient->method('createMessage')
        ->willReturnCallback(function () use (&$callCount): array {
            $callCount++;
            if ($callCount === 1) {
                return [
                    'content' => [
                        ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_allergies', 'input' => []],
                    ],
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 200, 'output_tokens' => 30],
                ];
            }
            return [
                'content' => [['type' => 'text', 'text' => 'No allergies on file [allergies]']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 300, 'output_tokens' => 15],
            ];
        });

    $this->toolExecutor->method('executeOne')
        ->with('patient-uuid', 'get_allergies')
        ->willReturn(['entries' => []]);

    $result = $this->loop->run(
        system: 'You are a clinical assistant.',
        messages: [['role' => 'user', 'content' => 'Any allergies?']],
        toolSchemas: [['name' => 'get_allergies', 'description' => 'Get allergies', 'input_schema' => ['type' => 'object', 'properties' => (object) [], 'required' => []]]],
        patientUuid: 'patient-uuid',
    );

    self::assertSame('end_turn', $result->stopReason);
    self::assertSame(1, $result->iterations);
    self::assertSame(['get_allergies'], $result->toolsCalled);
    self::assertArrayHasKey('get_allergies', $result->toolResults);
    self::assertSame(500, $result->totalInputTokens);
    self::assertSame(45, $result->totalOutputTokens);
}
```

- [ ] **Step 6: Run the test**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest::testSingleToolCallThenEndTurn`

Expected: PASS

- [ ] **Step 7: Write test — parallel tool calls in one response**

Add to `ToolUseLoopTest`:

```php
public function testParallelToolCallsExecutedAndReturned(): void
{
    $callCount = 0;
    $this->anthropicClient->method('createMessage')
        ->willReturnCallback(function () use (&$callCount): array {
            $callCount++;
            if ($callCount === 1) {
                return [
                    'content' => [
                        ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_active_medications', 'input' => []],
                        ['type' => 'tool_use', 'id' => 'toolu_02', 'name' => 'get_recent_labs', 'input' => []],
                    ],
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 200, 'output_tokens' => 40],
                ];
            }
            return [
                'content' => [['type' => 'text', 'text' => 'Metformin 1000mg [medications], HbA1c 7.2% [labs]']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 400, 'output_tokens' => 25],
            ];
        });

    $this->toolExecutor->method('executeOne')
        ->willReturnCallback(static function (string $uuid, string $toolName): array {
            return match ($toolName) {
                'get_active_medications' => ['entries' => [['drug' => 'Metformin', 'dosage' => '1000mg']]],
                'get_recent_labs' => ['entries' => [['result_text' => 'HbA1c', 'result' => '7.2']]],
                default => ['entries' => []],
            };
        });

    $result = $this->loop->run(
        system: 'You are a clinical assistant.',
        messages: [['role' => 'user', 'content' => 'Meds and labs?']],
        toolSchemas: [],
        patientUuid: 'patient-uuid',
    );

    self::assertSame('end_turn', $result->stopReason);
    self::assertSame(1, $result->iterations);
    self::assertCount(2, $result->toolsCalled);
    self::assertContains('get_active_medications', $result->toolsCalled);
    self::assertContains('get_recent_labs', $result->toolsCalled);
    self::assertArrayHasKey('get_active_medications', $result->toolResults);
    self::assertArrayHasKey('get_recent_labs', $result->toolResults);
}
```

- [ ] **Step 8: Run the test**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest::testParallelToolCallsExecutedAndReturned`

Expected: PASS

- [ ] **Step 9: Write test — API error returns error stop reason**

Add to `ToolUseLoopTest`:

```php
public function testApiErrorReturnsErrorResult(): void
{
    $this->anthropicClient->method('createMessage')
        ->willReturn(['error' => 'anthropic_http', 'message' => 'LLM request failed.']);

    $result = $this->loop->run(
        system: 'You are a clinical assistant.',
        messages: [['role' => 'user', 'content' => 'Any meds?']],
        toolSchemas: [],
        patientUuid: 'patient-uuid',
    );

    self::assertSame('error', $result->stopReason);
    self::assertSame(0, $result->iterations);
    self::assertSame([], $result->toolsCalled);
}
```

- [ ] **Step 10: Run the test**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest::testApiErrorReturnsErrorResult`

Expected: PASS

- [ ] **Step 11: Write test — max iterations exceeded**

Add to `ToolUseLoopTest`:

```php
public function testMaxIterationsReturnsMaxIterationsStopReason(): void
{
    // Always return tool_use — never end_turn
    $this->anthropicClient->method('createMessage')
        ->willReturn([
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_allergies', 'input' => []],
            ],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 50, 'output_tokens' => 10],
        ]);

    $this->toolExecutor->method('executeOne')
        ->willReturn(['entries' => []]);

    // Use a config with max 2 iterations to keep the test fast
    putenv('COPILOT_LLM_ENABLED=1');
    putenv('COPILOT_ANTHROPIC_API_KEY=test-key');

    $config = new class extends CopilotConfig {
        public function getMaxToolIterations(): int
        {
            return 2;
        }
    };

    $loop = new ToolUseLoop(
        anthropicClient: $this->anthropicClient,
        toolExecutor: $this->toolExecutor,
        config: $config,
        tracer: $this->tracer,
        logger: new NullLogger(),
    );

    $result = $loop->run(
        system: 'You are a clinical assistant.',
        messages: [['role' => 'user', 'content' => 'Allergies?']],
        toolSchemas: [],
        patientUuid: 'patient-uuid',
    );

    self::assertSame('max_iterations', $result->stopReason);
    self::assertSame(2, $result->iterations);
}
```

- [ ] **Step 12: Run the test**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest::testMaxIterationsReturnsMaxIterationsStopReason`

Expected: PASS

- [ ] **Step 13: Write test — tool error forwarded to LLM**

Add to `ToolUseLoopTest`:

```php
public function testToolErrorForwardedToLlm(): void
{
    $callCount = 0;
    $this->anthropicClient->method('createMessage')
        ->willReturnCallback(function (string $system, array $messages) use (&$callCount): array {
            $callCount++;
            if ($callCount === 1) {
                return [
                    'content' => [
                        ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_recent_labs', 'input' => []],
                    ],
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
                ];
            }
            // On the second call, the LLM should have received the error as a tool_result.
            // Verify by checking messages contain the error.
            $lastMsg = end($messages);
            $content = $lastMsg['content'] ?? [];
            $toolResultJson = is_array($content) && isset($content[0]['content']) ? $content[0]['content'] : '';
            self::assertStringContainsString('forbidden', $toolResultJson);

            return [
                'content' => [['type' => 'text', 'text' => 'I do not have access to lab results.']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 200, 'output_tokens' => 15],
            ];
        });

    $this->toolExecutor->method('executeOne')
        ->willReturn(['error' => 'forbidden', 'message' => 'Insufficient permission for this data source.']);

    $result = $this->loop->run(
        system: 'You are a clinical assistant.',
        messages: [['role' => 'user', 'content' => 'Show me labs']],
        toolSchemas: [],
        patientUuid: 'patient-uuid',
    );

    self::assertSame('end_turn', $result->stopReason);
    self::assertSame(1, $result->iterations);
    self::assertArrayHasKey('get_recent_labs', $result->toolResults);
    self::assertSame('forbidden', $result->toolResults['get_recent_labs']['error']);
}
```

- [ ] **Step 14: Run all ToolUseLoop tests**

Run: `composer phpunit-isolated -- --filter ToolUseLoopTest`

Expected: All 5 tests pass.

- [ ] **Step 15: Commit**

```bash
git add src/Service/ToolUseLoop.php tests/unit/ToolUseLoopTest.php
git commit -m "feat(clinical-copilot): add ToolUseLoop agentic tool-use service"
```

---

### Task 7: Update `CopilotOrchestrator` to use `ToolUseLoop`

**Files:**
- Modify: `src/Service/CopilotOrchestrator.php`
- Modify: `tests/unit/CopilotOrchestratorTest.php`

- [ ] **Step 1: Update the orchestrator constructor and `processWithLlm()`**

Changes to `CopilotOrchestrator`:

1. Add `ToolUseLoop` and `ToolExecutor` to constructor (keep `PatientDataPrefetcher` and `PatientDataFormatter` for deterministic path):

```php
public function __construct(
    private readonly CopilotConfig $config = new CopilotConfig(),
    private readonly AnthropicClientInterface $anthropicClient = new AnthropicClient(),
    private readonly PatientDataPrefetcher $prefetcher = new PatientDataPrefetcher(),
    private readonly PatientDataFormatter $dataFormatter = new PatientDataFormatter(),
    private readonly CitationParser $citationParser = new CitationParser(),
    private readonly VerificationServiceInterface $verificationService = new VerificationService(),
    private readonly RefusalClassifier $refusalClassifier = new RefusalClassifier(),
    private readonly ResponseFormatter $responseFormatter = new ResponseFormatter(),
    private readonly LoggerInterface $logger = new NullLogger(),
    ?TracerInterface $tracer = null,
    private readonly ?ToolUseLoop $toolUseLoop = null,
    private readonly ?ToolExecutor $toolExecutorForSchemas = null,
) {
    $this->tracer = $tracer ?? $this->createDefaultTracer();
}
```

2. Replace the body of `processMessage()` — remove the pre-fetch span in the LLM path. The LLM path no longer pre-fetches; only the deterministic path does:

In `processMessage()`, replace the try block (lines ~147-176) with:

```php
try {
    // ── LLM path (agentic) ──────────────────────────────────────
    if (!$forceDeterministic && $this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
        $llmResult = $this->processWithLlm($patientUuid, $message, $conversationHistory, $t0, $parentRunId);
        if ($llmResult !== null) {
            return $llmResult;
        }
    }

    // ── Deterministic fallback (pre-fetch all) ──────────────────
    $toolRunId = $this->tracer->startRun(
        'patient_data_fetch',
        RunType::Tool,
        ['tool_count' => count(PatientDataPrefetcher::ALL_TOOLS)],
        [],
        $parentRunId !== '' ? $parentRunId : null,
    );

    $toolResults = $this->prefetcher->fetchAll($patientUuid);

    $this->tracer->endRun($toolRunId, [
        'tools_fetched' => count($toolResults),
    ]);

    return $this->processDeterministic($toolResults, $t0, $parentRunId);
} catch (\Throwable $e) {
    $this->tracer->endRun($parentRunId, ['error' => $e::class]);
    throw $e;
}
```

3. Replace `processWithLlm()` with the new agentic version:

```php
/**
 * Agentic LLM path — the LLM decides which tools to call.
 *
 * @param list<array<string, mixed>> $conversationHistory
 * @return array<string, mixed>|null null → fall back to deterministic path
 */
private function processWithLlm(
    string $patientUuid,
    string $message,
    array $conversationHistory,
    float $t0,
    string $parentRunId,
): ?array {
    $loop = $this->toolUseLoop ?? new ToolUseLoop(
        anthropicClient: $this->anthropicClient,
        toolExecutor: $this->toolExecutorForSchemas ?? new ToolExecutor(),
        config: $this->config,
        tracer: $this->tracer,
        logger: $this->logger,
    );

    $executor = $this->toolExecutorForSchemas ?? new ToolExecutor();

    // 1. Collect ACL-filtered tool schemas
    $allSchemas = $executor->getSchemas();
    $schemas = array_values(array_filter(
        $allSchemas,
        static fn (array $s): bool => CopilotToolAcl::isAllowed(
            is_string($s['name'] ?? null) ? $s['name'] : '',
        ),
    ));

    // 2. Build messages
    $messages = $this->buildMessageHistory($conversationHistory);
    $messages[] = ['role' => 'user', 'content' => $message];

    $modelName = $this->config->getAnthropicModel();
    $system = $this->buildSystemPrompt();

    // 3. Run tool-use loop
    $loopResult = $loop->run($system, $messages, $schemas, $patientUuid, $parentRunId);

    // 4. Handle loop errors — fall back to deterministic
    if ($loopResult->stopReason === 'error') {
        $this->logger->warning('Tool-use loop failed, falling back to deterministic', [
            'iterations' => $loopResult->iterations,
        ]);
        return null;
    }

    // 5. Extract text from content blocks
    $text = $this->extractTextBlocks($loopResult->contentBlocks);
    if ($text === '') {
        $text = 'No response generated.';
    }

    // 6. Parse citations
    $citationResult = $this->citationParser->parse($text);

    // 7. Run verification against only the tools the LLM called
    $payload = [
        'content'      => $citationResult->cleanContent,
        'citations'    => [],
        'tool_results' => $loopResult->toolResults,
        'tool_calls'   => $loopResult->toolsCalled,
    ];

    $verification = $this->runVerificationSpan($payload, $parentRunId);

    $verificationCitations = isset($verification['citations']) && is_array($verification['citations'])
        ? $verification['citations']
        : [];

    $rawStatus = $verification['status'] ?? 'passed';
    $verificationStatus = is_string($rawStatus) ? $rawStatus : 'passed';

    $usageMetadata = [
        'input_tokens'  => $loopResult->totalInputTokens,
        'output_tokens' => $loopResult->totalOutputTokens,
        'total_tokens'  => $loopResult->totalInputTokens + $loopResult->totalOutputTokens,
    ];

    $latencyMs = (int) round((microtime(true) - $t0) * 1000);

    // 8. If verification failed → block response
    if ($verificationStatus === 'failed') {
        $this->tracer->endRun($parentRunId, [
            'outcome'    => 'blocked_by_verification',
            'model'      => $modelName,
            'latency_ms' => $latencyMs,
        ]);

        return [
            'content'      => 'Verification failed — this response contained claims that could not be confirmed against the source data and has been blocked. Please review the patient chart directly.',
            'citations'    => [],
            'tool_results' => [],
            'tool_calls'   => $loopResult->toolsCalled,
            'verification' => [
                'status'          => 'failed',
                'claims_verified' => $verification['claims_verified'] ?? 0,
                'claims_flagged'  => $verification['claims_flagged'] ?? 0,
            ],
            'metadata'     => [
                'model'         => $modelName,
                'tool_count'    => count($loopResult->toolResults),
                'latency_ms'    => $latencyMs,
                'tokens_input'  => $usageMetadata['input_tokens'],
                'tokens_output' => $usageMetadata['output_tokens'],
                'tokens_total'  => $usageMetadata['total_tokens'],
                'iterations'    => $loopResult->iterations,
                'stop_reason'   => $loopResult->stopReason,
                'tools_called'  => $loopResult->toolsCalled,
            ],
            'request_id'   => $parentRunId,
        ];
    }

    // 9. Success
    $this->tracer->endRun($parentRunId, [
        'outcome'    => 'success',
        'model'      => $modelName,
        'tool_count' => count($loopResult->toolResults),
        'latency_ms' => $latencyMs,
    ]);

    return [
        'content'      => $citationResult->cleanContent,
        'citations'    => $verificationCitations,
        'tool_results' => $loopResult->toolResults,
        'tool_calls'   => $loopResult->toolsCalled,
        'verification' => [
            'status'          => 'passed',
            'claims_verified' => $verification['claims_verified'] ?? 0,
            'claims_flagged'  => $verification['claims_flagged'] ?? 0,
        ],
        'metadata'     => [
            'model'         => $modelName,
            'tool_count'    => count($loopResult->toolResults),
            'latency_ms'    => $latencyMs,
            'tokens_input'  => $usageMetadata['input_tokens'],
            'tokens_output' => $usageMetadata['output_tokens'],
            'tokens_total'  => $usageMetadata['total_tokens'],
            'iterations'    => $loopResult->iterations,
            'stop_reason'   => $loopResult->stopReason,
            'tools_called'  => $loopResult->toolsCalled,
        ],
        'request_id'   => $parentRunId,
    ];
}
```

4. Update `buildSystemPrompt()` — replace the tool-use and citation sections:

Replace the current `buildSystemPrompt()` method body. Keep all existing clinical safety rules, data presentation rules, preventive care, and vital signs sections. Replace the opening paragraph, instructions block, and citation rules with:

```
You are Clinical Co-Pilot inside OpenEMR. You have access to clinical data tools for the current patient. Call them to retrieve data before answering.

TOOL USE:
- Do not guess or assume clinical data. If you need information, call the appropriate tool.
- When a question spans multiple domains (e.g., "medications and labs"), call all relevant tools in parallel.
- If a tool returns an error, acknowledge the gap — do not fabricate data for that domain.
- Never invent, guess, or extrapolate clinical facts beyond what a tool returned.
- Do not diagnose, prescribe, or make treatment decisions.
- If the tools do not provide enough information to answer, say so.
- Keep answers concise and well-organised.

CITATION RULES:
- When you reference data from a tool result, cite the source inline.
  Example: "Metformin 1000mg BID [medications]" or "HbA1c 7.2% [labs]"
- Only cite tools you actually called and received data from.
```

Keep the rest of the prompt unchanged (DATA PRESENTATION RULES, PREVENTIVE CARE GAPS, VITAL SIGNS TRENDS).

- [ ] **Step 2: Update `CopilotOrchestratorTest`**

Replace the contents of `tests/unit/CopilotOrchestratorTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\CitationParser;
use OpenEMR\Modules\ClinicalCopilot\Service\CopilotOrchestrator;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataFormatter;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataPrefetcher;
use OpenEMR\Modules\ClinicalCopilot\Service\RefusalClassifier;
use OpenEMR\Modules\ClinicalCopilot\Service\ResponseFormatter;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutor;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutorInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolUseLoop;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolUseResult;
use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use OpenEMR\Modules\ClinicalCopilot\Service\VerificationServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CopilotOrchestratorTest extends TestCase
{
    private AnthropicClientInterface&MockObject $anthropicClient;
    private ToolExecutorInterface&MockObject $toolExecutor;
    private CacheServiceInterface&MockObject $cacheService;
    private TracerInterface&MockObject $tracer;
    private ToolUseLoop&MockObject $toolUseLoop;
    private PatientDataPrefetcher $prefetcher;

    protected function setUp(): void
    {
        $this->anthropicClient = $this->createMock(AnthropicClientInterface::class);
        $this->toolExecutor = $this->createMock(ToolExecutorInterface::class);
        $this->cacheService = $this->createMock(CacheServiceInterface::class);
        $this->tracer = $this->createMock(TracerInterface::class);
        $this->toolUseLoop = $this->createMock(ToolUseLoop::class);

        $this->tracer->method('startRun')->willReturn('run-id-123');
        $this->cacheService->method('get')->willReturn(null);

        $this->prefetcher = new PatientDataPrefetcher($this->toolExecutor, $this->cacheService);

        putenv('COPILOT_LANGFUSE_PUBLIC_KEY=');
        putenv('COPILOT_LANGFUSE_SECRET_KEY=');
        putenv('COPILOT_LANGSMITH_API_KEY=');
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LLM_ENABLED');
        putenv('COPILOT_ANTHROPIC_API_KEY');
        putenv('COPILOT_ANTHROPIC_MODEL');
        putenv('COPILOT_LANGFUSE_PUBLIC_KEY');
        putenv('COPILOT_LANGFUSE_SECRET_KEY');
        putenv('COPILOT_LANGSMITH_API_KEY');
    }

    private function createOrchestrator(bool $llmEnabled = true): CopilotOrchestrator
    {
        putenv('COPILOT_LLM_ENABLED=' . ($llmEnabled ? '1' : '0'));
        putenv('COPILOT_ANTHROPIC_API_KEY=' . ($llmEnabled ? 'test-key-123' : ''));
        putenv('COPILOT_ANTHROPIC_MODEL=claude-sonnet-4-20250514');

        return new CopilotOrchestrator(
            config: new CopilotConfig(),
            anthropicClient: $this->anthropicClient,
            prefetcher: $this->prefetcher,
            dataFormatter: new PatientDataFormatter(),
            citationParser: new CitationParser(),
            verificationService: new VerificationService(),
            refusalClassifier: new RefusalClassifier(),
            responseFormatter: new ResponseFormatter($this->tracer),
            logger: new NullLogger(),
            tracer: $this->tracer,
            toolUseLoop: $this->toolUseLoop,
            toolExecutorForSchemas: new ToolExecutor(),
        );
    }

    private function setupToolExecutorDefaults(): void
    {
        $this->toolExecutor->method('executeOne')
            ->willReturnCallback(static function (string $uuid, string $toolName): array {
                if ($toolName === 'get_active_medications') {
                    return [
                        'entries' => [
                            ['name' => 'Metformin 1000mg BID', 'dose' => '1000mg', 'frequency' => 'BID'],
                            ['name' => 'Lisinopril', 'dose' => '10mg', 'frequency' => 'daily'],
                        ],
                    ];
                }
                if ($toolName === 'get_recent_labs') {
                    return [
                        'entries' => [
                            ['name' => 'HbA1c', 'value' => '7.2', 'unit' => '%', 'date' => '2026-04-01'],
                        ],
                    ];
                }
                return ['entries' => []];
            });
    }

    public function testAgenticPathReturnsLlmResponseWithCitations(): void
    {
        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [['type' => 'text', 'text' => 'Metformin 1000mg BID [medications]']],
                toolResults: [
                    'get_active_medications' => [
                        'entries' => [
                            ['drug' => 'Metformin', 'dosage' => '1000mg BID'],
                        ],
                    ],
                ],
                toolsCalled: ['get_active_medications'],
                iterations: 1,
                totalInputTokens: 500,
                totalOutputTokens: 50,
                stopReason: 'end_turn',
            ));

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What medications is this patient on?');

        self::assertIsString($result['content']);
        self::assertStringContainsString('Metformin 1000mg BID', $result['content']);
        self::assertStringNotContainsString('[medications]', $result['content']);
        self::assertIsArray($result['verification']);
        self::assertSame('passed', $result['verification']['status']);
        self::assertSame('end_turn', $result['metadata']['stop_reason']);
        self::assertSame(['get_active_medications'], $result['metadata']['tools_called']);
    }

    public function testDeterministicFallbackWhenLlmDisabled(): void
    {
        $this->setupToolExecutorDefaults();

        $orchestrator = $this->createOrchestrator(llmEnabled: false);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What medications is this patient on?');

        self::assertNotEmpty($result['content']);
        self::assertIsArray($result['metadata']);
        self::assertSame('deterministic', $result['metadata']['model']);
    }

    public function testRefusalBlocksOutOfScopeQueries(): void
    {
        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What is the weather today?');

        self::assertIsString($result['content']);
        self::assertStringContainsString('Clinical Co-Pilot', $result['content']);
        self::assertSame('passed', $result['verification']['status']);
    }

    public function testFallbackToDeterministicOnLoopError(): void
    {
        $this->setupToolExecutorDefaults();

        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [],
                toolResults: [],
                toolsCalled: [],
                iterations: 0,
                totalInputTokens: 0,
                totalOutputTokens: 0,
                stopReason: 'error',
            ));

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'Tell me about this patient.');

        self::assertSame('deterministic', $result['metadata']['model']);
    }

    public function testResponseBlockedWhenVerificationFails(): void
    {
        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [['type' => 'text', 'text' => 'The patient is taking Warfarin 5mg daily [medications].']],
                toolResults: [
                    'get_active_medications' => [
                        'entries' => [['drug' => 'Metformin', 'dosage' => '1000mg']],
                    ],
                ],
                toolsCalled: ['get_active_medications'],
                iterations: 1,
                totalInputTokens: 500,
                totalOutputTokens: 80,
                stopReason: 'end_turn',
            ));

        $mockVerification = $this->createMock(VerificationServiceInterface::class);
        $mockVerification->method('verify')->willReturn([
            'status' => 'failed',
            'claims_verified' => 0,
            'claims_flagged' => 1,
            'content' => '',
            'citations' => [],
            'rules_checked' => 0,
            'rules_violated' => 0,
            'violations' => [],
        ]);

        putenv('COPILOT_LLM_ENABLED=1');
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key-123');
        putenv('COPILOT_ANTHROPIC_MODEL=claude-sonnet-4-20250514');

        $orchestrator = new CopilotOrchestrator(
            config: new CopilotConfig(),
            anthropicClient: $this->anthropicClient,
            prefetcher: $this->prefetcher,
            dataFormatter: new PatientDataFormatter(),
            citationParser: new CitationParser(),
            verificationService: $mockVerification,
            refusalClassifier: new RefusalClassifier(),
            responseFormatter: new ResponseFormatter($this->tracer),
            logger: new NullLogger(),
            tracer: $this->tracer,
            toolUseLoop: $this->toolUseLoop,
            toolExecutorForSchemas: new ToolExecutor(),
        );

        $result = $orchestrator->processMessage('patient-uuid-123', 'Tell me about this patient.');

        self::assertSame('failed', $result['verification']['status']);
        self::assertStringContainsString('Verification failed', $result['content']);
    }
}
```

- [ ] **Step 3: Run all orchestrator tests**

Run: `composer phpunit-isolated -- --filter CopilotOrchestratorTest`

Expected: All 5 tests pass.

- [ ] **Step 4: Run the full copilot test suite**

Run: `composer phpunit-isolated`

Expected: All tests pass (existing + new).

- [ ] **Step 5: Commit**

```bash
git add src/Service/CopilotOrchestrator.php tests/unit/CopilotOrchestratorTest.php
git commit -m "feat(clinical-copilot): wire ToolUseLoop into CopilotOrchestrator for agentic LLM path"
```

---

### Task 8: Run full quality checks and fix issues

**Files:**
- Any files flagged by quality checks

- [ ] **Step 1: Run PHPStan**

Run: `composer phpstan`

Expected: No new errors in changed files. Fix any type errors.

- [ ] **Step 2: Run PHP code style check**

Run: `composer phpcs`

Expected: No new violations. Run `composer phpcbf` if auto-fixable.

- [ ] **Step 3: Run all isolated tests**

Run: `composer phpunit-isolated`

Expected: All tests pass.

- [ ] **Step 4: Commit any fixes**

```bash
git add -A
git commit -m "fix(clinical-copilot): address phpstan and phpcs issues from agentic tool architecture"
```

(Skip this commit if no fixes were needed.)

---

### Task 9: Update APPLICATION_FLOW.md

**Files:**
- Modify: `docs/APPLICATION_FLOW.md`

- [ ] **Step 1: Update sections 4.2 and 4.3**

Replace section 4.2 (Deterministic Path) description to note it is now also the LLM fallback path.

Replace section 4.3 (LLM Path) with the new agentic architecture:

```markdown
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
```

Remove section 4.4 (Tool Selection / `pickTools`) — the LLM now decides which tools to call.

- [ ] **Step 2: Commit**

```bash
git add docs/APPLICATION_FLOW.md
git commit -m "docs(clinical-copilot): update APPLICATION_FLOW.md for agentic tool architecture"
```
