<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use GuzzleHttp\Client;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * LangSmith run ingest with nested span support for waterfall tracing.
 *
 * HIPAA Safety: Never log PHI in any payload. Callers must pass only
 * aggregated metrics, hashed identifiers, and non-identifying metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LangSmithTracer
{
    private const string API_BASE = 'https://api.smith.langchain.com';

    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly ?Client $http = null,
    ) {
    }

    /**
     * Start a new LangSmith run (span), optionally nested under a parent run.
     *
     * @param array<string, mixed> $inputs             Non-PHI input data for the run
     * @param array<string, mixed> $metadata           Non-PHI metadata (e.g., hashed user ID, request type)
     * @param list<string>         $tags               LangSmith tags for filtering (e.g., ["use_case:medications", "env:production"])
     * @param string|null          $referenceExampleId Links run to a dataset Example for Experiments grouping
     * @param string|null          $sessionName        Overrides the default project as session_name (used for experiment grouping)
     *
     * @return string The generated run ID, or empty string if LangSmith is disabled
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
    ): string {
        if (!$this->config->isLangSmithEnabled()) {
            return '';
        }

        $client = $this->getClient();
        $runId = bin2hex(random_bytes(16));
        $now = self::nowWithMicroseconds();

        $payload = [
            'id' => $runId,
            'name' => $name,
            'run_type' => $runType->value,
            'session_name' => $sessionName ?? $this->config->getLangSmithProject(),
            'inputs' => $inputs !== [] ? $inputs : ['source' => 'openemr_clinical_copilot'],
            'extra' => ['metadata' => $metadata],
            'start_time' => $now,
        ];

        if ($tags !== []) {
            $payload['tags'] = $tags;
        }

        if ($parentRunId !== null) {
            $payload['parent_run_id'] = $parentRunId;
        }

        if ($referenceExampleId !== null) {
            $payload['reference_example_id'] = $referenceExampleId;
        }

        try {
            $client->post(self::API_BASE . '/runs', [
                'headers' => $this->getHeaders(),
                'json' => $payload,
            ]);
        } catch (\Throwable) {
            // Run was never created; return empty to skip downstream endRun/createFeedback calls.
            return '';
        }

        return $runId;
    }

    /**
     * End a previously started run by patching it with outputs and timing.
     *
     * First Token (time-to-first-token) is not reported because the Anthropic
     * API call uses a synchronous (non-streaming) request. Streaming would be
     * required to capture the first chunk timestamp.
     *
     * @param array<string, mixed>      $outputs       Non-PHI output data for the run
     * @param array<string, mixed>|null $usageMetadata Token usage data (e.g., input_tokens, output_tokens, total_tokens)
     * @param array<string, mixed>      $extraMetadata Additional metadata to merge into extra.metadata on the PATCH
     *                                                 (e.g., ls_model_name, ls_provider for cost calculation)
     */
    public function endRun(
        string $runId,
        array $outputs = [],
        ?array $usageMetadata = null,
        array $extraMetadata = [],
    ): void {
        if ($runId === '' || !$this->config->isLangSmithEnabled()) {
            return;
        }

        $client = $this->getClient();
        $now = self::nowWithMicroseconds();

        $payload = [
            'outputs' => $outputs,
            'end_time' => $now,
        ];

        // LangSmith's PATCH endpoint does not reliably consume top-level
        // usage_metadata — it is only guaranteed on POST (run creation).
        // To ensure tokens and cost appear in the UI we write the data into
        // extra.metadata (always accepted on PATCH) and keep the top-level
        // field for forward-compatibility with newer API versions.
        if ($usageMetadata !== null) {
            $payload['usage_metadata'] = $usageMetadata;
            $extraMetadata['usage_metadata'] = $usageMetadata;
        }

        if ($extraMetadata !== []) {
            $payload['extra'] = ['metadata' => $extraMetadata];
        }

        try {
            $client->patch(self::API_BASE . '/runs/' . $runId, [
                'headers' => $this->getHeaders(),
                'json' => $payload,
            ]);
        } catch (\Throwable) {
            // Intentionally silent: telemetry must not break clinical flow.
        }
    }

    /**
     * Post verification feedback scores for a run via the LangSmith feedback API.
     *
     * @param string $runId   The run ID to attach feedback to
     * @param string $key     Feedback key (e.g., "verification_passed")
     * @param float  $score   Score value (typically 0.0 to 1.0)
     * @param string $comment Non-PHI comment describing the feedback
     */
    public function createFeedback(string $runId, string $key, float $score, string $comment = ''): void
    {
        if ($runId === '' || !$this->config->isLangSmithEnabled()) {
            return;
        }

        $client = $this->getClient();

        $payload = [
            'run_id' => $runId,
            'key' => $key,
            'score' => $score,
        ];

        if ($comment !== '') {
            $payload['comment'] = $comment;
        }

        try {
            $client->post(self::API_BASE . '/feedback', [
                'headers' => $this->getHeaders(),
                'json' => $payload,
            ]);
        } catch (\Throwable) {
            // Intentionally silent: telemetry must not break clinical flow.
        }
    }

    /**
     * Legacy single-shot trace method. Creates a complete run in one call.
     *
     * @deprecated Use startRun() and endRun() for nested span support.
     * @see startRun()
     * @see endRun()
     *
     * @param array<string, mixed> $metadata
     */
    public function trace(string $name, array $metadata = []): void
    {
        if (!$this->config->isLangSmithEnabled()) {
            return;
        }

        $client = $this->getClient();
        $runId = bin2hex(random_bytes(16));
        $now = self::nowWithMicroseconds();

        try {
            $client->post(self::API_BASE . '/runs', [
                'headers' => $this->getHeaders(),
                'json' => [
                    'id' => $runId,
                    'name' => $name,
                    'run_type' => 'chain',
                    'session_name' => $this->config->getLangSmithProject(),
                    'inputs' => ['source' => 'openemr_clinical_copilot'],
                    'outputs' => $metadata,
                    'start_time' => $now,
                    'end_time' => $now,
                ],
            ]);
        } catch (\Throwable) {
            // Intentionally silent: telemetry must not break clinical flow.
        }
    }

    /**
     * ISO 8601 timestamp with microsecond precision for accurate span duration.
     */
    private static function nowWithMicroseconds(): string
    {
        $now = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)));
        if ($now === false) {
            return gmdate('c');
        }
        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function getClient(): Client
    {
        return $this->http ?? new Client(['timeout' => 3.0]);
    }

    /**
     * @return array<string, string>
     */
    private function getHeaders(): array
    {
        return [
            'x-api-key' => $this->config->getLangSmithApiKey(),
            'Content-Type' => 'application/json',
        ];
    }
}
