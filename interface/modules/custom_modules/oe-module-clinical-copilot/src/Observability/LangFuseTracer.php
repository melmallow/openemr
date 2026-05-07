<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use GuzzleHttp\Client;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * LangFuse observability tracer with nested span support.
 *
 * Maps the same startRun/endRun/createFeedback API as LangSmithTracer onto
 * LangFuse's batch ingestion protocol:
 *
 *   Root runs (no parent)       → trace-create
 *   Child chain/tool runs       → span-create / span-update
 *   Child LLM runs              → generation-create / generation-update
 *   Scores (feedback)           → score-create (via same ingestion batch)
 *   Dataset experiment linking  → POST /api/public/dataset-run-items (flushed separately)
 *
 * All events are buffered and sent in a single batch POST to
 * /api/public/ingestion after the HTTP response has been delivered.
 *
 * Why LangFuse over LangSmith for healthcare:
 *   LangFuse supports fully self-hosted deployment, meaning PHI-adjacent
 *   metadata never leaves your own infrastructure. LangSmith is SaaS-only,
 *   which creates data-residency risk for HIPAA-covered entities even when
 *   PHI is stripped, because metadata patterns can still be sensitive.
 *
 * HIPAA Safety: Never log PHI in any payload. Callers must pass only
 * aggregated metrics, hashed identifiers, and non-identifying metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LangFuseTracer implements TracerInterface
{
    private const INGESTION_PATH = '/api/public/ingestion';
    private const DATASET_RUN_ITEMS_PATH = '/api/public/dataset-run-items';

    /**
     * Batch ingestion events (traces, spans, generations, scores).
     *
     * @var list<array{id: string, type: string, timestamp: string, body: array<string, mixed>}>
     */
    private array $batch = [];

    /**
     * Dataset run item payloads — sent separately after the ingestion batch.
     *
     * @var list<array<string, string>>
     */
    private array $datasetRunItems = [];

    /**
     * Per-run metadata for hierarchy tracking.
     *
     * @var array<string, array{traceId: string, type: 'trace'|'span'|'generation'}>
     */
    private array $runMeta = [];

    /**
     * Dataset link queue: runId → {datasetItemId, runName}.
     * Consumed by endRun() to emit dataset-run-items after the run completes.
     *
     * @var array<string, array{datasetItemId: string, runName: string}>
     */
    private array $datasetLinks = [];

    private bool $shutdownRegistered = false;
    private int $eventSeq = 0;

    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly ?Client $http = null,
    ) {
    }

    /**
     * @param array<string, mixed> $inputs
     * @param array<string, mixed> $metadata
     * @param list<string>         $tags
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
        if (!$this->config->isLangFuseEnabled()) {
            return '';
        }

        $runId = bin2hex(random_bytes(16));
        $now = self::nowIso();

        if ($parentRunId === null) {
            // ── Root run → LangFuse trace ─────────────────────────────────
            $this->runMeta[$runId] = ['traceId' => $runId, 'type' => 'trace'];

            $body = [
                'id'        => $runId,
                'name'      => $name,
                'input'     => $inputs !== [] ? $inputs : ['source' => 'openemr_clinical_copilot'],
                'metadata'  => $metadata,
                'timestamp' => $now,
            ];

            if ($tags !== []) {
                $body['tags'] = $tags;
            }

            // sessionId groups related traces into an experiment in LangFuse,
            // equivalent to LangSmith's session_name / experiment grouping.
            if ($sessionName !== null) {
                $body['sessionId'] = $sessionName;
            }

            $this->enqueueBatch('trace-create', $body);

            // Store dataset link; consumed in endRun() once the run is closed.
            if ($referenceExampleId !== null && $sessionName !== null) {
                $this->datasetLinks[$runId] = [
                    'datasetItemId' => $referenceExampleId,
                    'runName'       => $sessionName,
                ];
            }
        } else {
            // ── Child run → span (chain/tool) or generation (llm) ─────────
            // Resolve traceId from parent; fall back to parentRunId itself,
            // which is the traceId when the parent was a root trace.
            $traceId = $this->runMeta[$parentRunId]['traceId'] ?? $parentRunId;
            $type    = $runType === RunType::Llm ? 'generation' : 'span';
            $this->runMeta[$runId] = ['traceId' => $traceId, 'type' => $type];

            $body = [
                'id'                  => $runId,
                'traceId'             => $traceId,
                'parentObservationId' => $parentRunId,
                'name'                => $name,
                'startTime'           => $now,
            ];

            if ($inputs !== []) {
                $body['input'] = $inputs;
            }

            if ($metadata !== []) {
                $body['metadata'] = $metadata;
            }

            // LangFuse generations surface the model name in the UI for cost tracking.
            if ($runType === RunType::Llm && isset($metadata['ls_model_name']) && is_string($metadata['ls_model_name'])) {
                $body['model'] = $metadata['ls_model_name'];
            }

            $this->enqueueBatch($type . '-create', $body);
        }

        return $runId;
    }

    /**
     * @param array<string, mixed>      $outputs
     * @param array<string, mixed>|null $usageMetadata
     * @param array<string, mixed>      $extraMetadata
     */
    public function endRun(
        string $runId,
        array $outputs = [],
        ?array $usageMetadata = null,
        array $extraMetadata = [],
    ): void {
        if ($runId === '' || !$this->config->isLangFuseEnabled()) {
            return;
        }

        $meta = $this->runMeta[$runId] ?? null;
        if ($meta === null) {
            return;
        }

        $now = self::nowIso();

        if ($meta['type'] === 'trace') {
            // ── Update root trace output ───────────────────────────────────
            // trace-create acts as an upsert in LangFuse: re-sending with the
            // same ID merges the output field onto the existing trace.
            $body = ['id' => $runId, 'output' => $outputs];
            if ($extraMetadata !== []) {
                $body['metadata'] = $extraMetadata;
            }

            $this->enqueueBatch('trace-create', $body);

            // Emit dataset-run-item linking this trace to its dataset entry.
            $link = $this->datasetLinks[$runId] ?? null;
            if ($link !== null) {
                $this->datasetRunItems[] = [
                    'datasetItemId' => $link['datasetItemId'],
                    'runName'       => $link['runName'],
                    'traceId'       => $runId,
                ];
                unset($this->datasetLinks[$runId]);
            }
        } elseif ($meta['type'] === 'generation') {
            // ── Close generation span ──────────────────────────────────────
            $body = [
                'id'      => $runId,
                'traceId' => $meta['traceId'],
                'endTime' => $now,
                'output'  => $outputs,
            ];

            if ($usageMetadata !== null) {
                $body['usage'] = [
                    'input'  => $usageMetadata['input_tokens'] ?? 0,
                    'output' => $usageMetadata['output_tokens'] ?? 0,
                    'total'  => $usageMetadata['total_tokens'] ?? 0,
                    'unit'   => 'TOKENS',
                ];
            }

            if ($extraMetadata !== []) {
                $body['metadata'] = $extraMetadata;
            }

            $this->enqueueBatch('generation-update', $body);
        } else {
            // ── Close generic span ─────────────────────────────────────────
            $body = [
                'id'      => $runId,
                'traceId' => $meta['traceId'],
                'endTime' => $now,
                'output'  => $outputs,
            ];

            if ($extraMetadata !== []) {
                $body['metadata'] = $extraMetadata;
            }

            $this->enqueueBatch('span-update', $body);
        }
    }

    /**
     * Attach a numeric score to a completed span.
     *
     * Score is added to the ingestion batch as a score-create event, which
     * LangFuse links to the correct trace and (optionally) observation.
     */
    public function createFeedback(string $runId, string $key, float $score, string $comment = ''): void
    {
        if ($runId === '' || !$this->config->isLangFuseEnabled()) {
            return;
        }

        $meta    = $this->runMeta[$runId] ?? null;
        $traceId = $meta['traceId'] ?? $runId;
        $isTrace = ($meta['type'] ?? 'trace') === 'trace';

        $body = [
            'id'       => bin2hex(random_bytes(8)),
            'traceId'  => $traceId,
            'name'     => $key,
            'value'    => $score,
            'dataType' => 'NUMERIC',
        ];

        // For child observations, scope the score to the specific span.
        if (!$isTrace) {
            $body['observationId'] = $runId;
        }

        if ($comment !== '') {
            $body['comment'] = $comment;
        }

        $this->enqueueBatch('score-create', $body);
    }

    /**
     * Legacy fire-and-forget trace. Equivalent to a single root trace with
     * immediate output set (no separate start/end timing).
     *
     * @deprecated Use startRun() and endRun() for proper span support.
     *
     * @param array<string, mixed> $metadata
     */
    public function trace(string $name, array $metadata = []): void
    {
        if (!$this->config->isLangFuseEnabled()) {
            return;
        }

        $this->enqueueBatch('trace-create', [
            'id'        => bin2hex(random_bytes(16)),
            'name'      => $name,
            'input'     => ['source' => 'openemr_clinical_copilot'],
            'output'    => $metadata,
            'timestamp' => self::nowIso(),
        ]);
    }

    /**
     * Drain the event queue: send the ingestion batch and any dataset-run-items.
     *
     * Called automatically via register_shutdown_function. Tests call this
     * explicitly instead of relying on the shutdown hook.
     */
    public function flush(): void
    {
        if ($this->batch === [] && $this->datasetRunItems === []) {
            return;
        }

        $client  = $this->getClient();
        $headers = $this->getHeaders();
        $baseUrl = $this->config->getLangFuseBaseUrl();

        // ── Send ingestion batch (traces, spans, generations, scores) ──────
        if ($this->batch !== []) {
            $batch       = $this->batch;
            $this->batch = [];

            try {
                // JSON_PRESERVE_ZERO_FRACTION keeps 1.0 as 1.0 (not 1) so that
                // LangFuse score values are always NUMERIC floats, not integers.
                $encoded = json_encode(
                    ['batch' => $batch],
                    JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
                );
                $client->post($baseUrl . self::INGESTION_PATH, [
                    'headers' => array_merge($headers, ['Content-Type' => 'application/json']),
                    'body'    => is_string($encoded) ? $encoded : '{"batch":[]}',
                ]);
            } catch (\Throwable) {
                // Intentionally silent: telemetry must never break clinical flow.
            }
        }

        // ── Send dataset-run-item links (experiment association) ───────────
        if ($this->datasetRunItems !== []) {
            $items               = $this->datasetRunItems;
            $this->datasetRunItems = [];

            $isCli = PHP_SAPI === 'cli';

            foreach ($items as $i => $item) {
                // Throttle to avoid LangFuse free-tier rate limit (burst of 38+ items).
                if ($i > 0) {
                    usleep(300_000); // 300 ms between requests
                }
                try {
                    $response = $client->post($baseUrl . self::DATASET_RUN_ITEMS_PATH, [
                        'headers' => $headers,
                        'json'    => $item,
                    ]);
                    if ($isCli && $response->getStatusCode() >= 400) {
                        fwrite(STDERR, "[LangFuse] dataset-run-item failed {$response->getStatusCode()}: "
                            . (string) $response->getBody() . "\n");
                    }
                } catch (\Throwable $e) {
                    if ($isCli) {
                        $body = ($e instanceof \GuzzleHttp\Exception\RequestException && $e->getResponse() !== null)
                            ? (string) $e->getResponse()->getBody()
                            : $e->getMessage();
                        fwrite(STDERR, "[LangFuse] dataset-run-item 400 body: " . $body . "\n");
                    }
                }
            }
        }
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * @param array<string, mixed> $body
     */
    private function enqueueBatch(string $type, array $body): void
    {
        $this->eventSeq++;

        $this->batch[] = [
            'id'        => bin2hex(random_bytes(8)) . '-' . $this->eventSeq,
            'type'      => $type,
            'timestamp' => self::nowIso(),
            // Scrub PHI from every body field before it enters the outbound batch.
            // PhiScrubber::scrub() recurses into nested arrays and replaces recognised
            // patterns with typed placeholders (e.g. [REDACTED_SSN]) so that accidental
            // inclusion of patient data never reaches the LangFuse backend.
            'body'      => PhiScrubber::scrub($body),
        ];

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function($this->flush(...));
        }
    }

    private static function nowIso(): string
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
            'Authorization' => 'Basic ' . base64_encode(
                $this->config->getLangFusePublicKey() . ':' . $this->config->getLangFuseSecretKey()
            ),
            'Content-Type' => 'application/json',
        ];
    }
}
