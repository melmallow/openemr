<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * Shared interface for observability tracers (LangSmith, LangFuse, etc.).
 *
 * Both backends implement identical semantics: startRun opens a span,
 * endRun closes it with output and usage, createFeedback attaches a score,
 * and flush drains the outbound queue after the response has been sent.
 *
 * HIPAA Safety: Implementations must never log PHI in any payload. Callers
 * must pass only aggregated metrics, hashed identifiers, and non-identifying
 * metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
interface TracerInterface
{
    /**
     * Open a new tracing span, optionally nested under a parent span.
     *
     * @param array<string, mixed> $inputs             Non-PHI input data
     * @param array<string, mixed> $metadata           Non-PHI metadata
     * @param list<string>         $tags               Tags for filtering
     * @param string|null          $referenceExampleId Link to a dataset example (eval experiments)
     * @param string|null          $sessionName        Session/experiment name for grouping
     *
     * @return string The generated run/span ID, or empty string if the backend is disabled
     */
    public function startRun(
        string $name,
        RunType $runType,
        array $inputs = [],
        array $metadata = [],
        ?string $parentRunId = null,
        array $tags = [],
        ?string $referenceExampleId = null,
        ?string $sessionName = null,
    ): string;

    /**
     * Close a previously opened span with outputs and optional usage metrics.
     *
     * @param array<string, mixed>      $outputs       Non-PHI output data
     * @param array<string, mixed>|null $usageMetadata Token counts: input_tokens, output_tokens, total_tokens
     * @param array<string, mixed>      $extraMetadata Additional metadata to merge (e.g., model name, provider)
     */
    public function endRun(
        string $runId,
        array $outputs = [],
        ?array $usageMetadata = null,
        array $extraMetadata = [],
    ): void;

    /**
     * Attach a numeric score (feedback) to a completed span.
     *
     * @param string $runId   The span to score
     * @param string $key     Score key (e.g., "verification_passed", "eval_pass")
     * @param float  $score   Score value, typically 0.0–1.0
     * @param string $comment Non-PHI comment
     */
    public function createFeedback(string $runId, string $key, float $score, string $comment = ''): void;

    /**
     * Legacy fire-and-forget single-event trace.
     *
     * @deprecated Use startRun() / endRun() for proper span support.
     *
     * @param array<string, mixed> $metadata Non-PHI metadata to attach as output
     */
    public function trace(string $name, array $metadata = []): void;

    /**
     * Drain the outbound queue, sending buffered events to the backend.
     *
     * Registered as a shutdown function so telemetry calls happen after the
     * HTTP response has been sent. Tests invoke this explicitly.
     */
    public function flush(): void;
}
