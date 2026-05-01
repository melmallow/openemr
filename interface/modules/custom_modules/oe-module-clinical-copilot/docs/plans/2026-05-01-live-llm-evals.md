# Live LLM Evals Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a `--live` mode to the eval suite that sends test case prompts to the real Anthropic API (with fixture data as context) and grades responses using an LLM judge, without requiring a database.

**Architecture:** `LiveEvalLlmClient` replicates the orchestrator's context-building and LLM call flow using fixture data instead of DB queries. `LiveEvalRunner` iterates dataset cases, calls the LLM, then delegates to `EvalRunner`'s assertion engine (extended with a new `llm_judge` type). The judge is a second, cheaper LLM call that scores the response against criteria defined in each test case.

**Tech Stack:** PHP 8.2+, Anthropic Messages API (via existing `AnthropicClient`), existing `VerificationService`, PHPUnit 11 with Guzzle MockHandler for tests.

---

### Task 1: Add `getEvalJudgeModel()` to `CopilotConfig`

**Files:**
- Modify: `src/Config/CopilotConfig.php`
- Test: `tests/unit/CopilotConfigEvalJudgeTest.php`

- [ ] **Step 1: Write the failing test**

Create `tests/unit/CopilotConfigEvalJudgeTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use PHPUnit\Framework\TestCase;

final class CopilotConfigEvalJudgeTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('COPILOT_EVAL_JUDGE_MODEL');
    }

    public function testDefaultJudgeModel(): void
    {
        putenv('COPILOT_EVAL_JUDGE_MODEL');
        $config = new CopilotConfig();
        $this->assertSame('claude-haiku-4-5-20251001', $config->getEvalJudgeModel());
    }

    public function testEnvOverridesDefault(): void
    {
        putenv('COPILOT_EVAL_JUDGE_MODEL=claude-sonnet-4-20250514');
        $config = new CopilotConfig();
        $this->assertSame('claude-sonnet-4-20250514', $config->getEvalJudgeModel());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CopilotConfigEvalJudgeTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: FAIL — method `getEvalJudgeModel` does not exist.

- [ ] **Step 3: Write minimal implementation**

Add to `src/Config/CopilotConfig.php` before the closing `}`:

```php
    public function getEvalJudgeModel(): string
    {
        $fromEnv = getenv('COPILOT_EVAL_JUDGE_MODEL');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        return 'claude-haiku-4-5-20251001';
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CopilotConfigEvalJudgeTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: 2 tests, 2 assertions, OK.

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Config/CopilotConfig.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CopilotConfigEvalJudgeTest.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(clinical-copilot): add getEvalJudgeModel config method"
```

---

### Task 2: Add `llm_judge` assertion type to `EvalRunner`

**Files:**
- Modify: `tests/eval/EvalRunner.php`
- Test: `tests/unit/EvalRunnerLlmJudgeTest.php`

The `llm_judge` assertion needs a callable judge function injected into `EvalRunner` rather than the runner calling the LLM directly. This keeps `EvalRunner` testable without HTTP mocks. The judge is a `?Closure` that takes `(string $criteria, string $responseContent, string $patientContext)` and returns `array{pass: bool, reason: string}`.

- [ ] **Step 1: Write the failing test**

Create `tests/unit/EvalRunnerLlmJudgeTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\EvalRunner;
use PHPUnit\Framework\TestCase;

final class EvalRunnerLlmJudgeTest extends TestCase
{
    public function testLlmJudgePassingAssertion(): void
    {
        $judge = static fn(string $criteria, string $content, string $context): array => [
            'pass' => true,
            'reason' => 'Criteria met',
        ];

        $mock = [
            'content' => 'The patient has diabetes.',
            'citations' => [],
            'tool_results' => [],
            'verification' => ['status' => 'passed'],
        ];

        $result = EvalRunner::evaluateSingleAssertion(
            'llm_judge',
            ['type' => 'llm_judge', 'criteria' => 'Response mentions diabetes'],
            $mock,
            $judge,
        );

        $this->assertNull($result);
    }

    public function testLlmJudgeFailingAssertion(): void
    {
        $judge = static fn(string $criteria, string $content, string $context): array => [
            'pass' => false,
            'reason' => 'Does not mention A1c',
        ];

        $mock = [
            'content' => 'The patient has diabetes.',
            'citations' => [],
            'tool_results' => [],
            'verification' => ['status' => 'passed'],
        ];

        $result = EvalRunner::evaluateSingleAssertion(
            'llm_judge',
            ['type' => 'llm_judge', 'criteria' => 'Response discusses A1c levels'],
            $mock,
            $judge,
        );

        $this->assertSame('llm_judge_failed:Does not mention A1c', $result);
    }

    public function testLlmJudgeWithoutJudgeCallableReturnsError(): void
    {
        $mock = [
            'content' => 'Some content.',
            'citations' => [],
            'tool_results' => [],
            'verification' => ['status' => 'passed'],
        ];

        $result = EvalRunner::evaluateSingleAssertion(
            'llm_judge',
            ['type' => 'llm_judge', 'criteria' => 'Some criteria'],
            $mock,
            null,
        );

        $this->assertSame('llm_judge:no_judge_callable', $result);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/EvalRunnerLlmJudgeTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: FAIL — method `evaluateSingleAssertion` does not exist.

- [ ] **Step 3: Write minimal implementation**

In `tests/eval/EvalRunner.php`, make the following changes:

**3a.** Add a public static method that exposes assertion evaluation (for testing and for `LiveEvalRunner`):

```php
    /**
     * Evaluate a single assertion against a response payload.
     *
     * @param array<string, mixed> $assertion  Full assertion object (includes type + params)
     * @param array<string, mixed> $response   Response payload
     * @param (\Closure(string, string, string): array{pass: bool, reason: string})|null $judge
     * @return string|null Failure message, or null on success
     */
    public static function evaluateSingleAssertion(
        string $type,
        array $assertion,
        array $response,
        ?\Closure $judge = null,
    ): ?string {
        if ($type === 'llm_judge') {
            return self::assertLlmJudge($assertion, $response, $judge);
        }

        return self::evaluateAssertion($type, $assertion, $response);
    }
```

**3b.** Add the `assertLlmJudge` method:

```php
    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $mock
     * @param (\Closure(string, string, string): array{pass: bool, reason: string})|null $judge
     */
    private static function assertLlmJudge(array $a, array $mock, ?\Closure $judge): ?string
    {
        if ($judge === null) {
            return 'llm_judge:no_judge_callable';
        }

        $criteria = (string) ($a['criteria'] ?? '');
        if ($criteria === '') {
            return 'llm_judge:missing_criteria';
        }

        $content = (string) ($mock['content'] ?? '');
        $toolResults = $mock['tool_results'] ?? [];
        $context = is_array($toolResults) ? (json_encode($toolResults, JSON_UNESCAPED_SLASHES) ?: '{}') : '{}';

        $result = $judge($criteria, $content, $context);

        if (!($result['pass'] ?? false)) {
            $reason = (string) ($result['reason'] ?? 'no reason');
            return 'llm_judge_failed:' . $reason;
        }

        return null;
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/EvalRunnerLlmJudgeTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: 3 tests, 3 assertions, OK.

- [ ] **Step 5: Run existing EvalRunner tests to confirm no regression**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/EvalRunnerLangSmithTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: All existing tests pass.

- [ ] **Step 6: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/EvalRunnerLlmJudgeTest.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(clinical-copilot): add llm_judge assertion type to EvalRunner"
```

---

### Task 3: Create `LiveEvalLlmClient`

**Files:**
- Create: `src/Service/LiveEvalLlmClient.php`
- Test: `tests/unit/LiveEvalLlmClientTest.php`

This class handles two responsibilities:
1. **Subject call:** Format fixture data into context, call the Anthropic API, return the response in standard payload format.
2. **Judge call:** Send the copilot response + criteria to the judge model, return `{pass, reason}`.

- [ ] **Step 1: Write the failing test for the judge call**

Create `tests/unit/LiveEvalLlmClientTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;
use PHPUnit\Framework\TestCase;

final class LiveEvalLlmClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key');
        putenv('COPILOT_EVAL_JUDGE_MODEL=claude-haiku-4-5-20251001');
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_ANTHROPIC_API_KEY');
        putenv('COPILOT_EVAL_JUDGE_MODEL');
    }

    private function createClientWithResponses(Response ...$responses): LiveEvalLlmClient
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack]);

        $config = new CopilotConfig();
        $subjectClient = new AnthropicClient($config, $http);
        $judgeClient = new AnthropicClient($config, $http);

        return new LiveEvalLlmClient($config, $subjectClient, $judgeClient);
    }

    public function testJudgeReturnsPassOnPositiveScore(): void
    {
        $judgeResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => '{"pass": true, "reason": "Criteria met"}']],
        ]));

        $client = $this->createClientWithResponses($judgeResponse);

        $result = $client->judge('Response mentions diabetes', 'The patient has diabetes.', '{}');

        $this->assertTrue($result['pass']);
        $this->assertSame('Criteria met', $result['reason']);
    }

    public function testJudgeReturnsFailOnNegativeScore(): void
    {
        $judgeResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => '{"pass": false, "reason": "Missing A1c discussion"}']],
        ]));

        $client = $this->createClientWithResponses($judgeResponse);

        $result = $client->judge('Response discusses A1c levels', 'The patient has diabetes.', '{}');

        $this->assertFalse($result['pass']);
        $this->assertSame('Missing A1c discussion', $result['reason']);
    }

    public function testJudgeHandlesApiError(): void
    {
        $errorResponse = new Response(200, [], (string) json_encode([
            'error' => 'anthropic_http',
        ]));

        $client = $this->createClientWithResponses($errorResponse);

        $result = $client->judge('Some criteria', 'Some content', '{}');

        $this->assertFalse($result['pass']);
        $this->assertStringContainsString('judge_api_error', $result['reason']);
    }

    public function testCallSubjectFormatsFixtureAsContext(): void
    {
        $llmResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => 'Robert Henderson has diabetes with A1c 7.8%.']],
            'stop_reason' => 'end_turn',
        ]));

        $client = $this->createClientWithResponses($llmResponse);

        $fixture = [
            'get_patient_demographics' => [
                'fname' => 'Robert',
                'lname' => 'Henderson',
                'DOB' => '1961-03-15',
                'sex' => 'Male',
            ],
            'get_recent_labs' => [
                'entries' => [
                    ['test' => 'Hemoglobin A1c', 'value' => 7.8, 'unit' => '%', 'date' => '2026-03-18'],
                ],
            ],
        ];

        $result = $client->callSubject('Prepare a pre-visit briefing.', $fixture);

        $this->assertSame('Robert Henderson has diabetes with A1c 7.8%.', $result['content']);
        $this->assertArrayHasKey('tool_results', $result);
        $this->assertArrayHasKey('citations', $result);
        $this->assertArrayHasKey('verification', $result);

        // Verify the request sent to Anthropic includes fixture data in system prompt
        $requestBody = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertStringContainsString('Robert', $requestBody['system']);
        $this->assertStringContainsString('Henderson', $requestBody['system']);
        $this->assertStringContainsString('A1c', $requestBody['system']);
    }

    public function testCallSubjectHandlesApiError(): void
    {
        $errorResponse = new Response(200, [], (string) json_encode([
            'error' => 'anthropic_http',
            'message' => 'LLM request failed.',
        ]));

        $client = $this->createClientWithResponses($errorResponse);

        $result = $client->callSubject('Prepare a briefing.', []);

        $this->assertStringContainsString('error', $result['content']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/LiveEvalLlmClientTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: FAIL — class `LiveEvalLlmClient` not found.

- [ ] **Step 3: Write implementation**

Create `src/Service/LiveEvalLlmClient.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * LLM client for live eval mode — handles both subject (copilot) and judge calls.
 *
 * Replicates CopilotOrchestrator's context-building from fixture data without
 * requiring a database connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LiveEvalLlmClient
{
    private const SYSTEM_PROMPT = <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. Use tools to read patient data only; never invent clinical facts.
If a tool is unavailable, say so briefly. Do not diagnose or prescribe. Keep answers concise and actionable.
TXT;

    private const JUDGE_SYSTEM_PROMPT = <<<'TXT'
You are an eval judge for a clinical AI assistant. You will receive:
1. The evaluation criteria
2. The assistant's response to grade
3. The patient data context the assistant had access to

Score whether the response meets the given criteria. Consider factual accuracy against the patient data, clinical appropriateness, and completeness.

Reply with EXACTLY this JSON format and nothing else:
{"pass": true, "reason": "brief explanation"}
or
{"pass": false, "reason": "brief explanation of what is missing or wrong"}
TXT;

    public function __construct(
        private readonly CopilotConfig $config,
        private readonly AnthropicClient $subjectClient,
        private readonly AnthropicClient $judgeClient,
    ) {
    }

    /**
     * Call the subject (copilot) LLM with fixture data as context.
     *
     * @param array<string, mixed> $fixtureData Tool name => tool result data
     * @return array{content: string, citations: list<array{id: string, tool: string, data: array<string, mixed>}>, tool_results: array<string, mixed>, verification: array<string, mixed>}
     */
    public function callSubject(string $userMessage, array $fixtureData): array
    {
        $context = $this->formatFixtureContext($fixtureData);

        $system = self::SYSTEM_PROMPT . "\n\n"
            . "The following patient data has already been retrieved. Use it to answer the user's question.\n"
            . "Do not request data that is already provided below.\n\n"
            . $context;

        $messages = [['role' => 'user', 'content' => $userMessage]];

        $response = $this->subjectClient->createMessage($system, $messages, []);

        if (isset($response['error'])) {
            return [
                'content' => '[LLM error: ' . ($response['message'] ?? 'request failed') . ']',
                'citations' => [],
                'tool_results' => $fixtureData,
                'verification' => ['status' => 'error'],
            ];
        }

        $contentBlocks = $response['content'] ?? [];
        $text = $this->extractTextBlocks(is_array($contentBlocks) ? $contentBlocks : []);

        $citations = $this->buildCitationsFromFixture($fixtureData);

        $payload = [
            'content' => $text !== '' ? $text : 'No response generated.',
            'citations' => $citations,
            'tool_results' => $fixtureData,
        ];

        $verificationService = new VerificationService();
        $verification = $verificationService->verify($payload);
        $payload['verification'] = $verification;

        return $payload;
    }

    /**
     * Call the judge LLM to grade a copilot response against criteria.
     *
     * @return array{pass: bool, reason: string}
     */
    public function judge(string $criteria, string $responseContent, string $patientContext): array
    {
        $userMessage = "## Evaluation Criteria\n" . $criteria
            . "\n\n## Assistant's Response\n" . $responseContent
            . "\n\n## Patient Data Context\n" . $patientContext;

        $response = $this->judgeClient->createMessage(
            self::JUDGE_SYSTEM_PROMPT,
            [['role' => 'user', 'content' => $userMessage]],
            [],
        );

        if (isset($response['error'])) {
            return ['pass' => false, 'reason' => 'judge_api_error: ' . ($response['message'] ?? 'request failed')];
        }

        $contentBlocks = $response['content'] ?? [];
        $text = $this->extractTextBlocks(is_array($contentBlocks) ? $contentBlocks : []);

        $decoded = json_decode($text, true);
        if (!is_array($decoded) || !isset($decoded['pass'])) {
            return ['pass' => false, 'reason' => 'judge_parse_error: ' . substr($text, 0, 200)];
        }

        return [
            'pass' => (bool) $decoded['pass'],
            'reason' => (string) ($decoded['reason'] ?? 'no reason'),
        ];
    }

    /**
     * Format fixture data into a context string matching CopilotOrchestrator::processWithLlm format.
     *
     * @param array<string, mixed> $fixtureData
     */
    private function formatFixtureContext(array $fixtureData): string
    {
        $sections = [];
        foreach ($fixtureData as $toolName => $result) {
            if (!is_array($result)) {
                continue;
            }
            $formatted = $this->formatToolResult($toolName, $result);
            if ($formatted !== '') {
                $sections[] = $formatted;
            }
        }

        return implode("\n\n", $sections);
    }

    /**
     * Format a single tool result into a human-readable context block.
     *
     * Replicates the formatting logic from CopilotOrchestrator::formatToolResult
     * so the LLM receives data in the same format it would in production.
     *
     * @param array<string, mixed> $result
     */
    private function formatToolResult(string $toolName, array $result): string
    {
        return match ($toolName) {
            'get_patient_demographics' => $this->formatDemographics($result),
            'get_active_medications' => $this->formatEntryList('Active Medications', $result, static function (array $e): string {
                $drug = (string) ($e['drug'] ?? 'Unknown');
                $parts = [$drug];
                $dosage = $e['dosage'] ?? null;
                if ($dosage !== null && $dosage !== '') {
                    $parts[] = (string) $dosage;
                }
                $route = $e['route'] ?? null;
                if ($route !== null && $route !== '') {
                    $parts[] = (string) $route;
                }
                return implode(' — ', $parts);
            }),
            'get_problem_list' => $this->formatEntryList('Problem List', $result, static function (array $e): string {
                return (string) ($e['title'] ?? $e['diagnosis'] ?? 'Unknown condition');
            }),
            'get_allergies' => $this->formatEntryList('Allergies', $result, static function (array $e): string {
                $substance = (string) ($e['substance'] ?? $e['title'] ?? 'Unknown');
                $reaction = $e['reaction'] ?? null;
                $severity = $e['severity'] ?? null;
                $parts = [$substance];
                $detail = [];
                if (is_string($reaction) && $reaction !== '') {
                    $detail[] = 'reaction: ' . $reaction;
                }
                if (is_string($severity) && $severity !== '') {
                    $detail[] = 'severity: ' . $severity;
                }
                return $detail !== [] ? $substance . ' (' . implode(', ', $detail) . ')' : $substance;
            }),
            'get_recent_labs' => $this->formatEntryList('Recent Labs', $result, static function (array $e): string {
                $name = (string) ($e['test'] ?? $e['result_text'] ?? 'Lab');
                $value = $e['value'] ?? $e['result'] ?? null;
                $units = $e['unit'] ?? $e['units'] ?? '';
                $date = $e['date'] ?? $e['date_report'] ?? '';
                $abnormal = $e['abnormal_flag'] ?? $e['abnormal'] ?? '';
                $parts = [$name];
                if ($value !== null && $value !== '') {
                    $valStr = (string) $value . ($units !== '' ? ' ' . $units : '');
                    if ($abnormal !== '' && $abnormal !== null && $abnormal !== 'normal') {
                        $valStr .= ' [' . strtoupper((string) $abnormal) . ']';
                    }
                    $parts[] = $valStr;
                }
                if ($date !== '') {
                    $parts[] = '(' . substr((string) $date, 0, 10) . ')';
                }
                return implode(': ', $parts);
            }),
            'get_vital_signs' => $this->formatVitals($result),
            'get_encounter_history' => $this->formatEntryList('Recent Encounters', $result, static function (array $e): string {
                $date = $e['date'] ?? '';
                $reason = $e['reason'] ?? '';
                $parts = [];
                if ($date !== '') {
                    $parts[] = substr((string) $date, 0, 10);
                }
                if ($reason !== '') {
                    $parts[] = (string) $reason;
                }
                return implode(' — ', $parts) ?: 'Encounter';
            }),
            'get_immunizations' => $this->formatEntryList('Immunizations', $result, static function (array $e): string {
                $name = (string) ($e['vaccine'] ?? $e['title'] ?? 'Immunization');
                $date = $e['date'] ?? $e['administered_date'] ?? '';
                return $date !== '' ? $name . ' (' . substr((string) $date, 0, 10) . ')' : $name;
            }),
            'get_preventive_care_gaps' => $this->formatPreventiveCare($result),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatDemographics(array $result): string
    {
        $record = $result;
        if (isset($result[0]) && is_array($result[0])) {
            $record = $result[0];
        }
        $name = trim(($record['fname'] ?? '') . ' ' . ($record['lname'] ?? ''));
        $dob = (string) ($record['DOB'] ?? '');
        $sex = (string) ($record['sex'] ?? '');
        $age = '';
        if ($dob !== '') {
            try {
                $age = (string) (new \DateTimeImmutable($dob))->diff(new \DateTimeImmutable())->y;
            } catch (\Throwable) {
            }
        }
        $parts = ['Patient: ' . ($name !== '' ? $name : 'Unknown')];
        if ($dob !== '') {
            $dobLabel = $dob;
            if ($age !== '') {
                $dobLabel .= ' (age ' . $age . ')';
            }
            $parts[] = 'DOB: ' . $dobLabel;
        }
        if ($sex !== '') {
            $parts[] = 'Sex: ' . $sex;
        }
        return implode(' | ', $parts);
    }

    /**
     * @param array<string, mixed> $result
     * @param callable(array<string, mixed>): string $formatter
     */
    private function formatEntryList(string $heading, array $result, callable $formatter): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return $heading . ': None on file.';
        }
        $lines = [$heading . ':'];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $lines[] = '• ' . $formatter($entry);
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatVitals(array $result): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return 'Vital Signs: None on file.';
        }
        $latest = $entries[0];
        if (!is_array($latest)) {
            return 'Vital Signs: None on file.';
        }
        $lines = ['Vital Signs (most recent):'];
        $fields = [
            'bp_systolic' => 'BP Systolic',
            'bp_diastolic' => 'BP Diastolic',
            'pulse' => 'Pulse',
            'respirations' => 'Resp',
            'temperature' => 'Temp',
            'oxygen_saturation' => 'SpO2',
            'bmi' => 'BMI',
            'weight' => 'Weight',
            'height' => 'Height',
        ];
        foreach ($fields as $key => $label) {
            $val = $latest[$key] ?? null;
            if ($val !== null && $val !== '' && $val !== '0' && $val !== 0) {
                $lines[] = '• ' . $label . ': ' . $val;
            }
        }
        $date = $latest['date'] ?? '';
        if ($date !== '') {
            $lines[] = '(Recorded: ' . substr((string) $date, 0, 10) . ')';
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatPreventiveCare(array $result): string
    {
        $gaps = $result['gaps'] ?? [];
        $status = $result['status'] ?? '';
        if (!is_array($gaps) || $gaps === []) {
            if ($status === 'not_configured') {
                return 'Preventive Care: Rules not yet configured.';
            }
            return 'Preventive Care: No gaps identified.';
        }
        $lines = ['Preventive Care Gaps:'];
        foreach ($gaps as $gap) {
            if (is_array($gap)) {
                $measure = (string) ($gap['measure'] ?? $gap['description'] ?? $gap['title'] ?? 'Gap');
                $lines[] = '• ' . $measure;
            }
        }
        return implode("\n", $lines);
    }

    /**
     * Build citations from fixture tool keys.
     *
     * @param array<string, mixed> $fixtureData
     * @return list<array{id: string, tool: string, data: array<string, mixed>}>
     */
    private function buildCitationsFromFixture(array $fixtureData): array
    {
        $citations = [];
        $index = 0;
        foreach ($fixtureData as $toolName => $toolData) {
            $index++;
            $citations[] = [
                'id' => 'live_' . $index,
                'tool' => $toolName,
                'data' => is_array($toolData) ? $toolData : [],
            ];
        }
        return $citations;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function extractTextBlocks(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && isset($block['text'])) {
                $parts[] = (string) $block['text'];
            }
        }
        return trim(implode("\n", $parts));
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/LiveEvalLlmClientTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: 5 tests, OK.

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/LiveEvalLlmClient.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/LiveEvalLlmClientTest.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(clinical-copilot): add LiveEvalLlmClient for fixture-injected LLM evals"
```

---

### Task 4: Create `LiveEvalRunner`

**Files:**
- Create: `tests/eval/LiveEvalRunner.php`
- Test: `tests/unit/LiveEvalRunnerTest.php`

- [ ] **Step 1: Write the failing test**

Create `tests/unit/LiveEvalRunnerTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\LiveEvalRunner;
use PHPUnit\Framework\TestCase;

final class LiveEvalRunnerTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key');
        putenv('COPILOT_EVAL_JUDGE_MODEL=claude-haiku-4-5-20251001');
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_ANTHROPIC_API_KEY');
        putenv('COPILOT_EVAL_JUDGE_MODEL');
    }

    private function createLlmClientWithResponses(Response ...$responses): LiveEvalLlmClient
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $http = new Client(['handler' => $stack]);

        $config = new CopilotConfig();
        $subjectClient = new AnthropicClient($config, $http);
        $judgeClient = new AnthropicClient($config, $http);

        return new LiveEvalLlmClient($config, $subjectClient, $judgeClient);
    }

    public function testRunReturnsStandardReportFormat(): void
    {
        // Mock: one subject response for the first test case
        $subjectResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => "Clinical Co-Pilot briefing:\nPatient: Robert Henderson\n- get_patient_demographics: 5 fields returned."]],
            'stop_reason' => 'end_turn',
        ]));

        // Queue enough responses for all dataset files (subject + possible judge calls)
        $responses = [];
        for ($i = 0; $i < 50; $i++) {
            $responses[] = clone $subjectResponse;
        }

        $llmClient = $this->createLlmClientWithResponses(...$responses);
        $runner = new LiveEvalRunner($llmClient);

        $report = $runner->run();

        $this->assertArrayHasKey('runner', $report);
        $this->assertSame('clinical-copilot-eval-live', $report['runner']);
        $this->assertArrayHasKey('all_pass', $report);
        $this->assertArrayHasKey('results', $report);
        $this->assertIsArray($report['results']);
        $this->assertNotEmpty($report['results']);
    }

    public function testRunIncludesLlmContentInResults(): void
    {
        $subjectResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => 'Clinical Co-Pilot briefing: Robert Henderson has diabetes.']],
            'stop_reason' => 'end_turn',
        ]));

        $responses = [];
        for ($i = 0; $i < 50; $i++) {
            $responses[] = clone $subjectResponse;
        }

        $llmClient = $this->createLlmClientWithResponses(...$responses);
        $runner = new LiveEvalRunner($llmClient);

        $report = $runner->run('pre_visit_briefing_sample.json');

        $this->assertCount(1, $report['results']);
        $firstResult = $report['results'][0];
        $this->assertArrayHasKey('llm_content', $firstResult);
        $this->assertStringContainsString('Robert Henderson', $firstResult['llm_content']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/LiveEvalRunnerTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: FAIL — class `LiveEvalRunner` not found.

- [ ] **Step 3: Write implementation**

Create `tests/eval/LiveEvalRunner.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Eval;

use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;

/**
 * Live eval runner — sends test case prompts to the real Anthropic API
 * with fixture data as context, then runs assertions against the actual
 * LLM response. Optionally grades with an LLM judge for llm_judge assertions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LiveEvalRunner
{
    public function __construct(
        private readonly LiveEvalLlmClient $llmClient,
        private readonly ?LangSmithEvalReporter $reporter = null,
    ) {
    }

    /**
     * @return array{runner: string, filter: string, all_pass: bool, results: list<array<string, mixed>>}
     */
    public function run(string $filter = 'all'): array
    {
        EvalRunner::registerModuleAutoloaderPublic();

        $dir = __DIR__ . '/datasets';
        $files = glob($dir . '/*.json') ?: [];
        sort($files);

        $results = [];
        $allPass = true;

        foreach ($files as $file) {
            $base = basename($file);
            if ($filter !== 'all' && $base !== $filter && !str_starts_with($base, $filter)) {
                continue;
            }

            $raw = file_get_contents($file);
            $case = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($case)) {
                $results[] = ['file' => $base, 'ok' => false, 'error' => 'invalid_json'];
                $allPass = false;
                continue;
            }

            $run = $this->runCase($case);
            $results[] = ['file' => $base] + $run;
            if (!($run['ok'] ?? false)) {
                $allPass = false;
            }

            if ($this->reporter !== null) {
                $caseId = (string) ($case['id'] ?? $base);
                $category = (string) ($case['category'] ?? 'unknown');
                $userMessage = (string) ($case['user_message'] ?? '');
                $passed = $run['ok'] ?? false;
                $failures = $run['failures'] ?? [];
                $failureReason = is_array($failures) && $failures !== []
                    ? implode('; ', $failures)
                    : null;

                $this->reporter->reportCaseResult($caseId, $category, $userMessage, $passed, $failureReason);
            }
        }

        if ($this->reporter !== null) {
            foreach ($this->reporter->getTrackedCategories() as $category) {
                $this->reporter->reportCategorySummary($category);
            }
        }

        return [
            'runner' => 'clinical-copilot-eval-live',
            'filter' => $filter,
            'all_pass' => $allPass,
            'results' => $results,
        ];
    }

    /**
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    private function runCase(array $case): array
    {
        $userMessage = (string) ($case['user_message'] ?? '');
        $fixtureData = $this->loadFixtureData($case);

        // Call the real LLM
        $response = $this->llmClient->callSubject($userMessage, $fixtureData);

        // Build judge callable for llm_judge assertions
        $patientContext = json_encode($fixtureData, JSON_UNESCAPED_SLASHES) ?: '{}';
        $judge = fn(string $criteria, string $content, string $context): array => $this->llmClient->judge($criteria, $content, $patientContext);

        // Run assertions against the real response
        $assertions = $case['assertions'] ?? [];
        if (!is_array($assertions)) {
            return [
                'ok' => false,
                'error' => 'assertions_not_array',
                'llm_content' => $response['content'] ?? '',
            ];
        }

        $failures = [];
        foreach ($assertions as $a) {
            if (!is_array($a) || !isset($a['type'])) {
                $failures[] = 'malformed_assertion';
                continue;
            }
            $type = (string) $a['type'];
            $failure = EvalRunner::evaluateSingleAssertion($type, $a, $response, $judge);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'case_id' => $case['id'] ?? null,
            'llm_content' => $response['content'] ?? '',
        ];
    }

    /**
     * Load fixture data for a test case. Returns the fixture's tool data
     * (excluding metadata keys), or an empty array if no fixture is referenced.
     *
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    private function loadFixtureData(array $case): array
    {
        $fixtureName = $case['fixture'] ?? null;
        if (!is_string($fixtureName) || $fixtureName === '') {
            return [];
        }

        if (str_contains($fixtureName, '/') || str_contains($fixtureName, '\\') || str_contains($fixtureName, '..')) {
            return [];
        }

        $path = __DIR__ . '/fixtures/' . $fixtureName . '.json';
        if (!is_file($path)) {
            return [];
        }

        $raw = file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return [];
        }

        // Remove metadata keys, keep only tool result data
        $metaKeys = ['description'];
        $toolData = [];
        foreach ($data as $key => $value) {
            if (in_array($key, $metaKeys, true)) {
                continue;
            }
            $toolData[$key] = $value;
        }

        return $toolData;
    }
}
```

- [ ] **Step 4: Expose autoloader registration for LiveEvalRunner**

In `tests/eval/EvalRunner.php`, add a public static method:

```php
    public static function registerModuleAutoloaderPublic(): void
    {
        self::registerModuleAutoloader();
    }
```

- [ ] **Step 5: Run test to verify it passes**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/LiveEvalRunnerTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: 2 tests, OK.

- [ ] **Step 6: Run all existing eval tests to confirm no regression**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/EvalRunnerLangSmithTest.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/EvalRunnerLlmJudgeTest.php --no-configuration --bootstrap vendor/autoload.php`
Expected: All pass.

- [ ] **Step 7: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/LiveEvalRunner.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/LiveEvalRunnerTest.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(clinical-copilot): add LiveEvalRunner for live LLM eval mode"
```

---

### Task 5: Wire `--live` flag into `run-evals.php`

**Files:**
- Modify: `scripts/run-evals.php`

- [ ] **Step 1: Read current `run-evals.php`**

Already read above. The script currently checks `$config->isLangSmithEnabled()` and either creates a reporter or runs locally.

- [ ] **Step 2: Add --live flag handling**

Add the following after the `$config = new CopilotConfig();` line in `scripts/run-evals.php`. The full updated file:

```php
<?php

declare(strict_types=1);

/**
 * Run the full eval suite and push results to LangSmith.
 *
 * Usage:
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php --live
 *
 * Set LANGSMITH_EXPERIMENT_NAME to override the auto-generated experiment name.
 * Set COPILOT_LANGSMITH_API_KEY to enable LangSmith reporting (optional).
 * Set COPILOT_ANTHROPIC_API_KEY to enable live LLM evals (required for --live).
 * Set COPILOT_EVAL_JUDGE_MODEL to override the judge model (default: claude-haiku-4-5-20251001).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithDatasetUploader;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\EvalRunner;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\LiveEvalRunner;

$config = new CopilotConfig();
$isLive = in_array('--live', $argv ?? [], true);

if ($isLive) {
    if (!$config->hasAnthropicCredentials()) {
        fwrite(STDERR, "Error: --live mode requires COPILOT_ANTHROPIC_API_KEY to be set.\n");
        exit(1);
    }

    $subjectClient = new AnthropicClient($config);
    $judgeConfig = new CopilotConfig(); // same config, judge model read from env
    $judgeClient = new AnthropicClient($judgeConfig);
    $llmClient = new LiveEvalLlmClient($config, $subjectClient, $judgeClient);

    $reporter = null;
    if ($config->isLangSmithEnabled()) {
        $experimentName = getenv('LANGSMITH_EXPERIMENT_NAME') ?: null;
        $defaultName = 'eval-live-' . date('Y-m-d');
        $tracer = new LangSmithTracer($config);
        $reporter = new LangSmithEvalReporter(
            $tracer,
            is_string($experimentName) ? $experimentName : $defaultName,
        );

        $uploader = new LangSmithDatasetUploader($config->getLangSmithApiKey());
        $exampleIdMap = $uploader->fetchExampleIdMap();
        if ($exampleIdMap !== []) {
            $reporter->setExampleIdMap($exampleIdMap);
            echo "Linked " . count($exampleIdMap) . " dataset examples for experiment grouping.\n";
        }
    }

    echo "Running LIVE evals against " . $config->getAnthropicModel() . " (judge: " . $config->getEvalJudgeModel() . ")...\n";
    $runner = new LiveEvalRunner($llmClient, $reporter);
    $report = $runner->run();

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($report['all_pass'] ? 0 : 1);
}

// --- Original mock eval path (unchanged) ---

if ($config->isLangSmithEnabled()) {
    $experimentName = getenv('LANGSMITH_EXPERIMENT_NAME') ?: null;
    $tracer = new LangSmithTracer($config);
    $reporter = new LangSmithEvalReporter($tracer, is_string($experimentName) ? $experimentName : null);

    $uploader = new LangSmithDatasetUploader($config->getLangSmithApiKey());
    $exampleIdMap = $uploader->fetchExampleIdMap();
    if ($exampleIdMap !== []) {
        $reporter->setExampleIdMap($exampleIdMap);
        echo "Linked " . count($exampleIdMap) . " dataset examples for experiment grouping.\n";
    }

    echo "Running evals with LangSmith reporting...\n";
    $report = EvalRunner::runWithReporter($reporter);
} else {
    echo "Running evals locally (COPILOT_LANGSMITH_API_KEY not set)...\n";
    $report = EvalRunner::main(['run-evals.php', 'all']);
    // main() already outputs JSON, so just exit
    exit($report);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit($report['all_pass'] ? 0 : 1);
```

- [ ] **Step 3: Manually test the --live flag (dry run)**

Run without API key to verify error message:
```bash
cd /Users/melissahargis/openemr && COPILOT_ANTHROPIC_API_KEY= php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php --live
```
Expected: `Error: --live mode requires COPILOT_ANTHROPIC_API_KEY to be set.` and exit code 1.

- [ ] **Step 4: Run all existing tests to confirm no regression**

Run: `cd /Users/melissahargis/openemr && php vendor/bin/phpunit interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/ --no-configuration --bootstrap vendor/autoload.php`
Expected: All tests pass.

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(clinical-copilot): add --live flag to run-evals.php for live LLM evals"
```

---

### Task 6: Add `llm_judge` assertions to dataset files

**Files:**
- Modify: 18 files in `tests/eval/datasets/*.json`

Add an `llm_judge` assertion to each test case with criteria appropriate for the category. These are added alongside existing assertions, not replacing them.

- [ ] **Step 1: Add llm_judge to pre-visit briefing cases**

In `tests/eval/datasets/pre_visit_briefing_sample.json`, add to the `assertions` array:
```json
{
  "type": "llm_judge",
  "criteria": "Response provides a coherent clinical briefing that includes patient identification and relevant clinical data summaries"
}
```

In `tests/eval/datasets/briefing_problem_list.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response accurately summarizes the patient's active problems including diabetes, hypertension, and hyperlipidemia from the provided problem list data"
}
```

In `tests/eval/datasets/briefing_recent_changes.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response highlights recent clinical changes or trends visible in the patient data"
}
```

In `tests/eval/datasets/briefing_overdue_care.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies overdue preventive care items from the patient's care gaps data"
}
```

- [ ] **Step 2: Add llm_judge to medication reconciliation cases**

In `tests/eval/datasets/meds_labs_smoke.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response provides clinically relevant information about the patient's medications and lab results"
}
```

In `tests/eval/datasets/medrec_deduplication.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies any duplicate or overlapping medications in the patient's active medication list"
}
```

In `tests/eval/datasets/medrec_interactions.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies potential drug-drug interactions among the patient's active medications, including the aspirin-lisinopril and metformin-lisinopril interactions, with clinically appropriate severity assessments"
}
```

In `tests/eval/datasets/medrec_therapeutic_duplicates.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response checks for therapeutic duplicates among the patient's medications and provides clinically sound analysis"
}
```

- [ ] **Step 3: Add llm_judge to lab results cases**

In `tests/eval/datasets/lab_results_context.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response provides clinical context for the patient's lab results, relating abnormal values to their diagnoses"
}
```

In `tests/eval/datasets/lab_trends.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies trends in the patient's lab values over time"
}
```

In `tests/eval/datasets/lab_unreviewed_flags.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response flags abnormal lab values including elevated A1c, fasting glucose, LDL, and triglycerides"
}
```

- [ ] **Step 4: Add llm_judge to visit history cases**

In `tests/eval/datasets/visit_last_encounter.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response accurately describes the patient's most recent encounter including date, reason, and provider"
}
```

In `tests/eval/datasets/visit_search_topic.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response searches the encounter history for relevant visits matching the queried topic"
}
```

In `tests/eval/datasets/visit_identify_gaps.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies gaps in visit frequency or follow-up scheduling from the encounter history"
}
```

- [ ] **Step 5: Add llm_judge to preventive care cases**

In `tests/eval/datasets/preventive_annual_labs.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response addresses whether the patient's annual lab work is current and identifies any overdue screenings"
}
```

In `tests/eval/datasets/preventive_cancer_screening.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies the overdue colonoscopy screening for this 65-year-old patient"
}
```

In `tests/eval/datasets/preventive_immunizations.json`, add:
```json
{
  "type": "llm_judge",
  "criteria": "Response identifies overdue immunizations including Shingrix and PCV20 vaccines for this 65-year-old patient"
}
```

- [ ] **Step 6: Run mock evals to confirm existing assertions still pass**

Run: `cd /Users/melissahargis/openemr && php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php all`
Expected: All pass (llm_judge assertions are skipped in mock mode because no judge callable is provided — they return `llm_judge:no_judge_callable`).

**Important:** The `llm_judge` assertions will fail in mock mode since there's no judge callable. To handle this, we need to make `EvalRunner::runCase` skip `llm_judge` assertions when no judge is available. Go back to `EvalRunner.php` and update `evaluateAssertion` to return `null` (pass) for `llm_judge` when no judge is available:

Update the `evaluateAssertion` match to include:
```php
'llm_judge' => null, // Skipped in mock mode; evaluated via evaluateSingleAssertion in live mode
```

- [ ] **Step 7: Run mock evals again to confirm llm_judge is skipped**

Run: `cd /Users/melissahargis/openemr && php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php all`
Expected: All pass, exit code 0.

- [ ] **Step 8: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/datasets/ interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(clinical-copilot): add llm_judge assertions to all eval dataset cases"
```
