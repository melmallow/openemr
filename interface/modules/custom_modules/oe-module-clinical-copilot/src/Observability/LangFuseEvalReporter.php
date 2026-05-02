<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * Reports eval test results to LangFuse as experiment traces with scores.
 *
 * Wraps LangFuseTracer to provide eval-specific reporting: per-case pass/fail
 * scores and per-category aggregate pass-rate scores. The experiment name is
 * used as a LangFuse sessionId, which groups all traces for a given eval run
 * into a single session — equivalent to LangSmith's Datasets & Experiments view.
 *
 * When an exampleIdMap is provided (case_id → dataset item ID), each trace is
 * also linked to its dataset item via dataset-run-items, enabling LangFuse's
 * Dataset Runs feature for structured experiment comparison.
 *
 * All LangFuse calls are wrapped in try/catch so failures never break the
 * eval suite.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LangFuseEvalReporter implements EvalReporterInterface
{
    private readonly string $experimentName;

    /**
     * Tracks results per category for aggregate scoring.
     *
     * @var array<string, array{passed: int, total: int, last_run_id: string}>
     */
    private array $categoryResults = [];

    /**
     * Maps case IDs to LangFuse dataset item IDs for experiment linking.
     *
     * @var array<string, string>
     */
    private array $exampleIdMap = [];

    public function __construct(
        private readonly LangFuseTracer $tracer,
        ?string $experimentName = null,
    ) {
        $this->experimentName = $experimentName ?? ('eval-run-' . date('Y-m-d'));
    }

    /**
     * Set the mapping of case IDs to LangFuse dataset item IDs.
     *
     * When set, each eval trace will be linked to its dataset item via
     * dataset-run-items, and use the experiment name as the dataset run name.
     * This groups runs into LangFuse's Dataset Runs view for comparison.
     *
     * @param array<string, string> $map case_id => dataset_item_id
     */
    public function setExampleIdMap(array $map): void
    {
        $this->exampleIdMap = $map;
    }

    /**
     * Report a single eval case result to LangFuse.
     *
     * Creates a trace for the case, closes it, and attaches an eval_pass
     * score (1.0 = pass, 0.0 = fail). If the case ID maps to a dataset item,
     * the tracer will also enqueue a dataset-run-item link on flush.
     */
    public function reportCaseResult(
        string $caseId,
        string $category,
        string $userMessage,
        bool $passed,
        ?string $failureReason,
    ): void {
        try {
            $datasetItemId = $this->exampleIdMap[$caseId] ?? null;

            $runId = $this->tracer->startRun(
                'eval:' . $caseId,
                RunType::Chain,
                [
                    'query'    => $userMessage,
                    'case_id'  => $caseId,
                    'category' => $category,
                ],
                ['experiment' => $this->experimentName],
                null,
                ['eval', 'category:' . $category],
                $datasetItemId,
                $this->experimentName,
            );

            if ($runId === '') {
                return;
            }

            $this->tracer->endRun($runId, [
                'passed'         => $passed,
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
            // Never break the eval suite due to LangFuse failures.
        }
    }

    /**
     * Report an aggregate pass rate for a category.
     *
     * Attaches a use_case_pass_rate score to the last trace in that category.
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
            // Never break the eval suite due to LangFuse failures.
        }
    }

    /**
     * @return list<string>
     */
    public function getTrackedCategories(): array
    {
        return array_keys($this->categoryResults);
    }

    /**
     * Flush buffered traces and dataset-run-items to LangFuse immediately.
     *
     * In CLI eval scripts, call this explicitly before exit so that
     * dataset-run-items (which populate the Experiments tab) are sent
     * synchronously rather than relying on the shutdown function.
     */
    public function flush(): void
    {
        $this->tracer->flush();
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
}
