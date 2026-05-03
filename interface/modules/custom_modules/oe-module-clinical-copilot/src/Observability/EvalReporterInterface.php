<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * Shared interface for eval reporters (LangSmith, LangFuse, etc.).
 *
 * Implementations receive per-case results from the eval runner and push
 * them to their respective observability backend as experiment runs with
 * feedback scores. All reporter failures must be silently swallowed so
 * they never break the eval suite.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
interface EvalReporterInterface
{
    /**
     * Provide a mapping of case IDs to backend dataset item/example IDs.
     *
     * When set, each eval run will be linked to its dataset item, grouping
     * runs into an Experiments view on the backend. Empty map = standalone traces.
     *
     * @param array<string, string> $map case_id => backend_item_id
     */
    public function setExampleIdMap(array $map): void;

    /**
     * Report the result of a single eval case.
     *
     * Creates a trace/run on the backend, closes it, and attaches an
     * eval_pass feedback score (1.0 = pass, 0.0 = fail).
     */
    public function reportCaseResult(
        string $caseId,
        string $category,
        string $userMessage,
        bool $passed,
        ?string $failureReason,
    ): void;

    /**
     * Report an aggregate pass-rate score for a category.
     *
     * Should be called once per category after all cases in that category
     * have been reported via reportCaseResult().
     */
    public function reportCategorySummary(string $category): void;

    /**
     * Return all categories that have recorded at least one case result.
     *
     * @return list<string>
     */
    public function getTrackedCategories(): array;

    /**
     * Flush buffered telemetry to the backend immediately.
     *
     * Call this explicitly before process exit in CLI scripts to ensure
     * dataset-run-items and score payloads are delivered rather than
     * relying on the register_shutdown_function fallback.
     */
    public function flush(): void;
}
