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
     * Load fixture data for a test case.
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
