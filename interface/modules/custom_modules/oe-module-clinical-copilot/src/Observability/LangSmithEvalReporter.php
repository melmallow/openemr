<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * Reports eval test results to LangSmith as experiment runs with feedback scores.
 *
 * Wraps LangSmithTracer to provide eval-specific reporting: per-case pass/fail
 * feedback and per-category aggregate scores. All LangSmith calls are wrapped
 * in try/catch so failures never break the eval suite.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LangSmithEvalReporter implements EvalReporterInterface
{
    private readonly string $experimentName;

    /**
     * Tracks results per category for aggregate scoring.
     *
     * @var array<string, array{passed: int, total: int, last_run_id: string}>
     */
    private array $categoryResults = [];

    /**
     * Maps case IDs to LangSmith dataset example IDs for experiment linking.
     *
     * @var array<string, string>
     */
    private array $exampleIdMap = [];

    public function __construct(
        private readonly LangSmithTracer $tracer,
        ?string $experimentName = null,
    ) {
        $this->experimentName = $experimentName ?? ('eval-run-' . date('Y-m-d'));
    }

    /**
     * Set the mapping of case IDs to LangSmith dataset example IDs.
     *
     * When set, each eval run will include `reference_example_id` linking it
     * to the dataset example, and use the experiment name as `session_name`.
     * This causes LangSmith to group runs into a Datasets & Experiments view
     * instead of showing them as standalone traces.
     *
     * @param array<string, string> $map case_id => example_id
     */
    public function setExampleIdMap(array $map): void
    {
        $this->exampleIdMap = $map;
    }

    /**
     * Report a single eval case result to LangSmith.
     *
     * Creates a run, ends it, and attaches eval_pass feedback.
     */
    public function reportCaseResult(
        string $caseId,
        string $category,
        string $userMessage,
        bool $passed,
        ?string $failureReason,
    ): void {
        try {
            $referenceExampleId = $this->exampleIdMap[$caseId] ?? null;
            $sessionName = $referenceExampleId !== null ? $this->experimentName : null;

            $runId = $this->tracer->startRun(
                'eval:' . $caseId,
                RunType::Chain,
                [
                    'query' => $userMessage,
                    'case_id' => $caseId,
                    'category' => $category,
                ],
                ['experiment' => $this->experimentName],
                null,
                ['eval', 'category:' . $category],
                $referenceExampleId,
                $sessionName,
            );

            if ($runId === '') {
                return;
            }

            $this->tracer->endRun($runId, [
                'passed' => $passed,
                'failure_reason' => $failureReason,
            ]);

            $this->tracer->createFeedback(
                $runId,
                'eval_pass',
                $passed ? 1.0 : 0.0,
                $passed ? 'passed' : ($failureReason ?? 'failed'),
            );

            $this->trackCategory($category, $passed, $runId);
        } catch (\RuntimeException) {
            // Never break the eval suite due to LangSmith failures.
        }
    }

    /**
     * Report an aggregate pass rate for a category.
     *
     * Attaches use_case_pass_rate feedback to the last run in that category.
     */
    public function reportCategorySummary(string $category): void
    {
        $stats = $this->categoryResults[$category] ?? null;
        if ($stats === null || $stats['total'] === 0) {
            return;
        }

        try {
            $score = $stats['passed'] / $stats['total'];
            $this->tracer->createFeedback(
                $stats['last_run_id'],
                'use_case_pass_rate',
                $score,
                $stats['passed'] . '/' . $stats['total'] . ' passed for ' . $category,
            );
        } catch (\RuntimeException) {
            // Never break the eval suite due to LangSmith failures.
        }
    }

    private function trackCategory(string $category, bool $passed, string $runId): void
    {
        if (!isset($this->categoryResults[$category])) {
            $this->categoryResults[$category] = ['passed' => 0, 'total' => 0, 'last_run_id' => ''];
        }

        $this->categoryResults[$category]['total']++;
        if ($passed) {
            $this->categoryResults[$category]['passed']++;
        }
        $this->categoryResults[$category]['last_run_id'] = $runId;
    }

    /**
     * Get all categories that have been tracked.
     *
     * @return list<string>
     */
    public function getTrackedCategories(): array
    {
        return array_keys($this->categoryResults);
    }

    /**
     * Flush buffered LangSmith requests immediately.
     *
     * Call explicitly before process exit in CLI scripts so queued
     * feedback and run-patch requests are delivered synchronously.
     */
    public function flush(): void
    {
        $this->tracer->flush();
    }
}
