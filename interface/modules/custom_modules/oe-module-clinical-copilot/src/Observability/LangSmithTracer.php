<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * Optional LangSmith run ingest (no PHI — caller must pass aggregates only).
 */
final class LangSmithTracer
{
    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly ?Client $http = null,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function trace(string $name, array $metadata = []): void
    {
        if (!$this->config->isLangSmithEnabled()) {
            return;
        }

        $client = $this->http ?? new Client(['timeout' => 3.0]);
        $runId = bin2hex(random_bytes(16));
        $now = gmdate('c');

        try {
            $client->post('https://api.smith.langchain.com/runs', [
                'headers' => [
                    'x-api-key' => $this->config->getLangSmithApiKey(),
                    'Content-Type' => 'application/json',
                ],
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
}
