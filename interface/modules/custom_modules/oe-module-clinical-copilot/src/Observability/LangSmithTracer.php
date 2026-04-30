<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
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
     * Use run_type values: "chain" for orchestration, "tool" for data fetches,
     * "llm" for model calls.
     *
     * @param array<string, mixed> $inputs   Non-PHI input data for the run
     * @param array<string, mixed> $metadata Non-PHI metadata (e.g., hashed patient ID, request type)
     *
     * @return string The generated run ID, or empty string if LangSmith is disabled
     */
    public function startRun(
        string $name,
        string $runType,
        array $inputs = [],
        array $metadata = [],
        ?string $parentRunId = null,
    ): string {
        if (!$this->config->isLangSmithEnabled()) {
            return '';
        }

        $client = $this->getClient();
        $runId = bin2hex(random_bytes(16));
        $now = gmdate('c');

        $payload = [
            'id' => $runId,
            'name' => $name,
            'run_type' => $runType,
            'session_name' => $this->config->getLangSmithProject(),
            'inputs' => $inputs !== [] ? $inputs : ['source' => 'openemr_clinical_copilot'],
            'extra' => ['metadata' => $metadata],
            'start_time' => $now,
        ];

        if ($parentRunId !== null) {
            $payload['parent_run_id'] = $parentRunId;
        }

        try {
            $client->post(self::API_BASE . '/runs', [
                'headers' => $this->getHeaders(),
                'json' => $payload,
            ]);
        } catch (GuzzleException) {
            // Intentionally silent: telemetry must not break clinical flow.
        }

        return $runId;
    }

    /**
     * End a previously started run by patching it with outputs and timing.
     *
     * @param array<string, mixed>      $outputs       Non-PHI output data for the run
     * @param array<string, mixed>|null $usageMetadata Token usage data (e.g., prompt_tokens, completion_tokens, total_tokens)
     */
    public function endRun(string $runId, array $outputs = [], ?array $usageMetadata = null): void
    {
        if (!$this->config->isLangSmithEnabled()) {
            return;
        }

        $client = $this->getClient();
        $now = gmdate('c');

        $payload = [
            'outputs' => $outputs,
            'end_time' => $now,
        ];

        if ($usageMetadata !== null) {
            $payload['extra'] = ['usage_metadata' => $usageMetadata];
        }

        try {
            $client->patch(self::API_BASE . '/runs/' . $runId, [
                'headers' => $this->getHeaders(),
                'json' => $payload,
            ]);
        } catch (GuzzleException) {
            // Intentionally silent: telemetry must not break clinical flow.
        }
    }

    /**
     * Post verification feedback scores for a run via the LangSmith feedback API.
     *
     * @param string $runId   The run ID to attach feedback to
     * @param string $key     Feedback key (e.g., "verification_score", "source_attribution")
     * @param float  $score   Score value (typically 0.0 to 1.0)
     * @param string $comment Non-PHI comment describing the feedback
     */
    public function createFeedback(string $runId, string $key, float $score, string $comment = ''): void
    {
        if (!$this->config->isLangSmithEnabled()) {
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
        } catch (GuzzleException) {
            // Intentionally silent: telemetry must not break clinical flow.
        }
    }

    /**
     * Legacy single-shot trace method. Creates a complete run in one call.
     *
     * @deprecated Use startRun() and endRun() for nested span support.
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
        $now = gmdate('c');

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
        } catch (GuzzleException) {
            // Intentionally silent: telemetry must not break clinical flow.
        }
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
