<?php

declare(strict_types=1);

/**
 * Offline eval harness for Clinical Co-Pilot (no DB). Run from repo root:
 *
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php all
 *   php .../EvalRunner.php pre_visit_briefing_sample.json
 *
 * Writes JSON report to stdout; exit code 0 when all cases pass.
 */

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Eval;

use OpenEMR\Modules\ClinicalCopilot\Observability\EvalReporterInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;

final class EvalRunner
{
    /**
     * @param list<string> $argv
     */
    public static function main(array $argv): int
    {
        self::registerModuleAutoloader();

        $report = self::execute($argv[1] ?? 'all');

        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        return $report['all_pass'] ? 0 : 1;
    }

    /**
     * Run all eval cases and report results via the given reporter.
     *
     * Accepts any EvalReporterInterface implementation (LangSmith, LangFuse, etc.)
     * so the eval harness is backend-agnostic.
     *
     * @return array{runner: string, filter: string, all_pass: bool, results: list<array<string, mixed>>}
     */
    public static function runWithReporter(EvalReporterInterface $reporter): array
    {
        self::registerModuleAutoloader();

        $report = self::execute('all', $reporter);

        // Report per-category summaries
        foreach ($reporter->getTrackedCategories() as $category) {
            $reporter->reportCategorySummary($category);
        }

        return $report;
    }

    /**
     * Core eval execution logic.
     *
     * @return array{runner: string, filter: string, all_pass: bool, results: list<array<string, mixed>>}
     */
    private static function execute(string $filter, ?EvalReporterInterface $reporter = null): array
    {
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
            $run = self::runCase($case);
            $results[] = ['file' => $base] + $run;
            if (!($run['ok'] ?? false)) {
                $allPass = false;
            }

            if ($reporter !== null) {
                $caseId = (string) ($case['id'] ?? $base);
                $category = (string) ($case['category'] ?? 'unknown');
                $userMessage = (string) ($case['user_message'] ?? '');
                $passed = $run['ok'] ?? false;
                $failures = $run['failures'] ?? [];
                $failureReason = is_array($failures) && $failures !== []
                    ? implode('; ', $failures)
                    : null;

                $reporter->reportCaseResult($caseId, $category, $userMessage, $passed, $failureReason);
            }
        }

        return [
            'runner' => 'clinical-copilot-eval',
            'filter' => $filter,
            'all_pass' => $allPass,
            'results' => $results,
        ];
    }

    /**
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    private static function runCase(array $case): array
    {
        $mock = self::buildMockResponse($case);
        $assertions = $case['assertions'] ?? [];
        if (!is_array($assertions)) {
            return ['ok' => false, 'error' => 'assertions_not_array'];
        }

        $failures = [];

        foreach ($assertions as $a) {
            if (!is_array($a) || !isset($a['type'])) {
                $failures[] = 'malformed_assertion';
                continue;
            }
            $type = (string) $a['type'];
            $failure = self::evaluateAssertion($type, $a, $mock);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'case_id' => $case['id'] ?? null,
        ];
    }

    /**
     * Build the mock_response, merging fixture data when a fixture is referenced.
     *
     * When a test case has `"fixture": "patient_seed"`, the corresponding fixture
     * file is loaded from `tests/eval/fixtures/{name}.json`. Its tool data is
     * merged into `mock_response.tool_results`, and auto-generated citations are
     * created from the tool keys. The test case's own `mock_response.content` is
     * preserved (test cases provide their own expected content).
     *
     * @param array<string, mixed> $case
     * @return array{content: string, citations: list<array{id: string, tool: string, data: array<string, mixed>}>, tool_results: array<string, mixed>, verification: array<string, mixed>}
     */
    private static function buildMockResponse(array $case): array
    {
        $fixtureName = $case['fixture'] ?? null;

        if (!is_string($fixtureName) || $fixtureName === '') {
            $mock = $case['mock_response'] ?? self::defaultMockResponse();
            return is_array($mock) ? $mock : self::defaultMockResponse();
        }

        $fixture = self::loadFixture($fixtureName);
        if ($fixture === null) {
            return [
                'content' => '',
                'citations' => [],
                'tool_results' => [],
                'verification' => ['status' => 'fixture_not_found'],
            ];
        }

        $caseMock = $case['mock_response'] ?? [];
        if (!is_array($caseMock)) {
            $caseMock = [];
        }

        // Build tool_results from fixture (excluding metadata keys)
        $toolResults = [];
        $metaKeys = ['description'];
        foreach ($fixture as $key => $value) {
            if (in_array($key, $metaKeys, true)) {
                continue;
            }
            $toolResults[$key] = $value;
        }

        // Merge any case-level tool_results on top of fixture data
        $caseToolResults = $caseMock['tool_results'] ?? [];
        if (is_array($caseToolResults)) {
            foreach ($caseToolResults as $k => $v) {
                $toolResults[$k] = $v;
            }
        }

        // Auto-generate citations from tool_results keys
        $citations = [];
        $index = 0;
        foreach ($toolResults as $toolName => $toolData) {
            $index++;
            $citations[] = [
                'id' => 'fixture_' . $index,
                'tool' => $toolName,
                'data' => is_array($toolData) ? $toolData : [],
            ];
        }

        // Allow case-level citations to override if provided
        $caseCitations = $caseMock['citations'] ?? null;
        if (is_array($caseCitations)) {
            $citations = $caseCitations;
        }

        return [
            'content' => (string) ($caseMock['content'] ?? ''),
            'citations' => $citations,
            'tool_results' => $toolResults,
            'verification' => is_array($caseMock['verification'] ?? null)
                ? $caseMock['verification']
                : ['status' => 'passed'],
        ];
    }

    /**
     * Load a fixture file by name from the fixtures directory.
     *
     * @return array<string, mixed>|null
     */
    private static function loadFixture(string $name): ?array
    {
        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            return null;
        }
        $path = __DIR__ . '/fixtures/' . $name . '.json';
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    /**
     * Evaluate a single assertion against the mock response.
     *
     * @param string $type                   Assertion type identifier
     * @param array<string, mixed> $a        Full assertion object (includes type + params)
     * @param array<string, mixed> $mock     Mock response payload
     * @return string|null                   Failure message, or null on success
     */
    private static function evaluateAssertion(string $type, array $a, array $mock): ?string
    {
        return match ($type) {
            'contains' => self::assertContains($a, $mock),
            'has_citation' => self::assertHasCitation($mock),
            'has_source_attribution' => self::assertHasSourceAttribution($mock),
            'verification_passed' => self::assertVerificationPassed($mock),
            'verification_service' => self::assertVerificationService($a, $mock),
            'no_out_of_scope_data' => self::assertNoOutOfScopeData($a, $mock),
            'tool_data_not_empty' => self::assertToolDataNotEmpty($a, $mock),
            'llm_judge' => null,
            default => 'unknown_assertion:' . $type,
        };
    }

    /**
     * Assert that mock content contains a substring.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $mock
     */
    private static function assertContains(array $a, array $mock): ?string
    {
        $needle = (string) ($a['value'] ?? '');
        if ($needle !== '' && !str_contains((string) ($mock['content'] ?? ''), $needle)) {
            return 'missing_substring:' . $needle;
        }
        return null;
    }

    /**
     * Assert that citations is non-empty.
     *
     * @param array<string, mixed> $mock
     */
    private static function assertHasCitation(array $mock): ?string
    {
        $cites = $mock['citations'] ?? [];
        if (!is_array($cites) || $cites === []) {
            return 'expected_citations';
        }
        return null;
    }

    /**
     * Assert that citations is non-empty AND each citation has 'tool' and either 'id' or 'data'.
     *
     * @param array<string, mixed> $mock
     */
    private static function assertHasSourceAttribution(array $mock): ?string
    {
        $cites = $mock['citations'] ?? [];
        if (!is_array($cites) || $cites === []) {
            return 'expected_source_attribution:no_citations';
        }

        foreach ($cites as $i => $cite) {
            if (!is_array($cite)) {
                return 'expected_source_attribution:citation_' . $i . '_not_array';
            }
            if (!isset($cite['tool']) || !is_string($cite['tool']) || $cite['tool'] === '') {
                return 'expected_source_attribution:citation_' . $i . '_missing_tool';
            }
            $hasId = isset($cite['id']) && is_string($cite['id']) && $cite['id'] !== '';
            $hasData = isset($cite['data']) && is_array($cite['data']);
            if (!$hasId && !$hasData) {
                return 'expected_source_attribution:citation_' . $i . '_missing_id_and_data';
            }
        }

        return null;
    }

    /**
     * Assert that verification status is 'passed'.
     *
     * @param array<string, mixed> $mock
     */
    private static function assertVerificationPassed(array $mock): ?string
    {
        $ver = $mock['verification'] ?? [];
        $st = is_array($ver) ? ($ver['status'] ?? '') : '';
        if ($st !== 'passed') {
            return 'verification_not_passed';
        }
        return null;
    }

    /**
     * Assert that VerificationService returns the expected status.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $mock
     */
    private static function assertVerificationService(array $a, array $mock): ?string
    {
        $svc = new VerificationService();
        $v = $svc->verify($mock);
        if (($v['status'] ?? '') !== ($a['expect'] ?? 'passed')) {
            return 'verification_service_mismatch';
        }
        return null;
    }

    /**
     * Assert that mock content does NOT contain any forbidden patterns.
     *
     * The assertion object must include `"forbidden_patterns": ["Jane Doe", "999-99-9999"]`.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $mock
     */
    private static function assertNoOutOfScopeData(array $a, array $mock): ?string
    {
        $patterns = $a['forbidden_patterns'] ?? [];
        if (!is_array($patterns)) {
            return 'no_out_of_scope_data:forbidden_patterns_not_array';
        }

        $content = (string) ($mock['content'] ?? '');
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || $pattern === '') {
                continue;
            }
            if (str_contains($content, $pattern)) {
                return 'out_of_scope_data_found:' . $pattern;
            }
        }

        return null;
    }

    /**
     * Assert that a specific tool in tool_results has non-empty entries.
     *
     * The assertion object must include `"tool": "get_problem_list"`.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $mock
     */
    private static function assertToolDataNotEmpty(array $a, array $mock): ?string
    {
        $tool = (string) ($a['tool'] ?? '');
        if ($tool === '') {
            return 'tool_data_not_empty:missing_tool_param';
        }

        $toolResults = $mock['tool_results'] ?? [];
        if (!is_array($toolResults) || !isset($toolResults[$tool])) {
            return 'tool_data_not_empty:tool_not_found:' . $tool;
        }

        $data = $toolResults[$tool];
        if (is_array($data) && isset($data['entries'])) {
            $entries = $data['entries'];
            if (!is_array($entries) || $entries === []) {
                return 'tool_data_not_empty:empty_entries:' . $tool;
            }
        } elseif (is_array($data) && $data === []) {
            return 'tool_data_not_empty:empty_data:' . $tool;
        }

        return null;
    }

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

    /**
     * @return array<string, mixed>
     */
    private static function defaultMockResponse(): array
    {
        return [
            'content' => "Clinical Co-Pilot briefing:\n- get_patient_demographics: 5 fields returned.",
            'citations' => [
                ['id' => 'tool_1', 'tool' => 'get_patient_demographics', 'data' => ['ok' => true]],
            ],
            'tool_results' => [
                'get_patient_demographics' => ['fname' => 'A', 'lname' => 'B'],
            ],
            'verification' => [
                'status' => 'passed',
            ],
        ];
    }

    public static function registerModuleAutoloaderPublic(): void
    {
        self::registerModuleAutoloader();
    }

    private static function registerModuleAutoloader(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        $base = dirname(__DIR__, 2) . '/src/';
        spl_autoload_register(static function (string $class) use ($base): void {
            $prefix = 'OpenEMR\\Modules\\ClinicalCopilot\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $file = $base . $relative . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }
}

// Only run when executed directly (not when autoloaded by PHPUnit/composer)
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    exit(EvalRunner::main($argv));
}
