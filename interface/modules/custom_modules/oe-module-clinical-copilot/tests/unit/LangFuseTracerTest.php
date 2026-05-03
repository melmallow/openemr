<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use PHPUnit\Framework\TestCase;

final class LangFuseTracerTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history;
    private MockHandler $mockHandler;

    protected function setUp(): void
    {
        putenv('COPILOT_LANGFUSE_PUBLIC_KEY=test-public-key');
        putenv('COPILOT_LANGFUSE_SECRET_KEY=test-secret-key');
        putenv('COPILOT_LANGFUSE_BASE_URL=https://langfuse.test');
        $this->history     = [];
        $this->mockHandler = new MockHandler();
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LANGFUSE_PUBLIC_KEY');
        putenv('COPILOT_LANGFUSE_SECRET_KEY');
        putenv('COPILOT_LANGFUSE_BASE_URL');
    }

    private function createTracer(bool $enabled = true): LangFuseTracer
    {
        if (!$enabled) {
            putenv('COPILOT_LANGFUSE_PUBLIC_KEY=');
            putenv('COPILOT_LANGFUSE_SECRET_KEY=');
        }

        for ($i = 0; $i < 10; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"status":"ok"}'));
        }

        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);

        return new LangFuseTracer(new CopilotConfig(), $client);
    }

    // =========================================================================
    // Implements TracerInterface
    // =========================================================================

    public function testImplementsTracerInterface(): void
    {
        $tracer = $this->createTracer();
        $this->assertInstanceOf(TracerInterface::class, $tracer);
    }

    // =========================================================================
    // startRun — root (trace)
    // =========================================================================

    public function testStartRunRootCreatesTraceInBatch(): void
    {
        $tracer = $this->createTracer();

        $runId = $tracer->startRun('copilot_request', RunType::Chain, ['message_length' => 10]);

        $this->assertNotSame('', $runId);
        $this->assertCount(0, $this->history, 'No HTTP calls before flush');

        $tracer->flush();

        $this->assertCount(1, $this->history, 'One POST to /api/public/ingestion after flush');
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/api/public/ingestion', (string) $request->getUri());

        $payload = $this->decodePayload(0);
        $batch   = $payload['batch'];
        $this->assertCount(1, $batch);

        $event = $batch[0];
        $this->assertSame('trace-create', $event['type']);
        $this->assertSame($runId, $event['body']['id']);
        $this->assertSame('copilot_request', $event['body']['name']);
        $this->assertSame(['message_length' => 10], $event['body']['input']);
    }

    public function testStartRunRootReturnsEmptyStringWhenDisabled(): void
    {
        $tracer = $this->createTracer(enabled: false);

        $runId = $tracer->startRun('test', RunType::Chain);

        $this->assertSame('', $runId);
        $tracer->flush();
        $this->assertCount(0, $this->history);
    }

    public function testStartRunRootIncludesTagsWhenProvided(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('copilot_request', RunType::Chain, [], [], null, ['use_case:meds', 'env:prod']);

        $tracer->flush();
        $event = $this->batchEvent(0, 0);
        $this->assertSame(['use_case:meds', 'env:prod'], $event['body']['tags']);
    }

    public function testStartRunRootOmitsTagsWhenEmpty(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('copilot_request', RunType::Chain);

        $tracer->flush();
        $event = $this->batchEvent(0, 0);
        $this->assertArrayNotHasKey('tags', $event['body']);
    }

    public function testStartRunRootSetsSessionIdFromSessionName(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('copilot_request', RunType::Chain, [], [], null, [], null, 'eval-run-2026-05-01');

        $tracer->flush();
        $event = $this->batchEvent(0, 0);
        $this->assertSame('eval-run-2026-05-01', $event['body']['sessionId']);
    }

    public function testStartRunRootOmitsSessionIdWhenNull(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('copilot_request', RunType::Chain);

        $tracer->flush();
        $event = $this->batchEvent(0, 0);
        $this->assertArrayNotHasKey('sessionId', $event['body']);
    }

    // =========================================================================
    // startRun — child span (Chain/Tool)
    // =========================================================================

    public function testStartRunChildChainCreatesSpanCreate(): void
    {
        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('parent', RunType::Chain);
        $childId  = $tracer->startRun('child_tool', RunType::Tool, ['tool_name' => 'get_labs'], [], $parentId);

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $this->assertCount(2, $batch);

        $childEvent = $batch[1];
        $this->assertSame('span-create', $childEvent['type']);
        $this->assertSame($childId, $childEvent['body']['id']);
        $this->assertSame($parentId, $childEvent['body']['traceId']);
        $this->assertSame($parentId, $childEvent['body']['parentObservationId']);
        $this->assertSame('child_tool', $childEvent['body']['name']);
        $this->assertArrayHasKey('startTime', $childEvent['body']);
    }

    // =========================================================================
    // startRun — child generation (Llm)
    // =========================================================================

    public function testStartRunChildLlmCreatesGenerationCreate(): void
    {
        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('root', RunType::Chain);
        $llmId    = $tracer->startRun(
            'llm_inference',
            RunType::Llm,
            [],
            ['ls_model_name' => 'claude-sonnet-4-20250514', 'ls_provider' => 'anthropic'],
            $parentId,
        );

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $llmEvent = $batch[1];
        $this->assertSame('generation-create', $llmEvent['type']);
        $this->assertSame($llmId, $llmEvent['body']['id']);
        $this->assertSame($parentId, $llmEvent['body']['traceId']);
        // Model name extracted from ls_model_name metadata
        $this->assertSame('claude-sonnet-4-20250514', $llmEvent['body']['model']);
    }

    // =========================================================================
    // endRun
    // =========================================================================

    public function testEndRunRootEmitsTraceCreateWithOutput(): void
    {
        $tracer = $this->createTracer();

        $runId = $tracer->startRun('root', RunType::Chain);
        $tracer->endRun($runId, ['outcome' => 'success', 'latency_ms' => 120]);

        $tracer->flush();
        $batch = $this->batchPayload(0);

        // trace-create (start) + trace-create (end/upsert)
        $this->assertCount(2, $batch);
        $endEvent = $batch[1];
        $this->assertSame('trace-create', $endEvent['type']);
        $this->assertSame($runId, $endEvent['body']['id']);
        $this->assertSame(['outcome' => 'success', 'latency_ms' => 120], $endEvent['body']['output']);
    }

    public function testEndRunChildSpanEmitsSpanUpdate(): void
    {
        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('root', RunType::Chain);
        $childId  = $tracer->startRun('tool', RunType::Tool, [], [], $parentId);
        $tracer->endRun($childId, ['result' => 'ok']);

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $this->assertCount(3, $batch);
        $updateEvent = $batch[2];
        $this->assertSame('span-update', $updateEvent['type']);
        $this->assertSame($childId, $updateEvent['body']['id']);
        $this->assertSame($parentId, $updateEvent['body']['traceId']);
        $this->assertSame(['result' => 'ok'], $updateEvent['body']['output']);
        $this->assertArrayHasKey('endTime', $updateEvent['body']);
    }

    public function testEndRunChildGenerationEmitsGenerationUpdateWithUsage(): void
    {
        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('root', RunType::Chain);
        $llmId    = $tracer->startRun('llm', RunType::Llm, [], [], $parentId);

        $usage = ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150];
        $tracer->endRun($llmId, ['stop_reason' => 'end_turn'], $usage);

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $genUpdate = $batch[2];
        $this->assertSame('generation-update', $genUpdate['type']);
        $this->assertSame($llmId, $genUpdate['body']['id']);

        $langFuseUsage = $genUpdate['body']['usage'];
        $this->assertSame(100, $langFuseUsage['input']);
        $this->assertSame(50, $langFuseUsage['output']);
        $this->assertSame(150, $langFuseUsage['total']);
        $this->assertSame('TOKENS', $langFuseUsage['unit']);
    }

    public function testEndRunSkipsWhenRunIdEmpty(): void
    {
        $tracer = $this->createTracer();

        $tracer->endRun('', ['result' => 'should not send']);

        $tracer->flush();
        $this->assertCount(0, $this->history);
    }

    public function testEndRunSkipsWhenDisabled(): void
    {
        $tracer = $this->createTracer(enabled: false);

        $tracer->endRun('run-123', ['result' => 'x']);

        $tracer->flush();
        $this->assertCount(0, $this->history);
    }

    // =========================================================================
    // createFeedback → score-create
    // =========================================================================

    public function testCreateFeedbackEmitsScoreCreateForRootTrace(): void
    {
        $tracer = $this->createTracer();

        $runId = $tracer->startRun('root', RunType::Chain);
        $tracer->createFeedback($runId, 'eval_pass', 1.0, 'passed');

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $scoreEvent = $batch[1];
        $this->assertSame('score-create', $scoreEvent['type']);
        $this->assertSame($runId, $scoreEvent['body']['traceId']);
        $this->assertSame('eval_pass', $scoreEvent['body']['name']);
        $this->assertSame(1.0, $scoreEvent['body']['value']);
        $this->assertSame('passed', $scoreEvent['body']['comment']);
        $this->assertSame('NUMERIC', $scoreEvent['body']['dataType']);
        // Root trace scores must NOT have observationId
        $this->assertArrayNotHasKey('observationId', $scoreEvent['body']);
    }

    public function testCreateFeedbackEmitsScoreCreateWithObservationIdForChildSpan(): void
    {
        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('root', RunType::Chain);
        $childId  = $tracer->startRun('tool', RunType::Tool, [], [], $parentId);
        $tracer->createFeedback($childId, 'tool_quality', 0.8, 'good result');

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $scoreEvent = $batch[2];
        $this->assertSame('score-create', $scoreEvent['type']);
        $this->assertSame($parentId, $scoreEvent['body']['traceId']);
        $this->assertSame($childId, $scoreEvent['body']['observationId']);
        $this->assertSame('tool_quality', $scoreEvent['body']['name']);
        $this->assertSame(0.8, $scoreEvent['body']['value']);
    }

    public function testCreateFeedbackOmitsCommentWhenEmpty(): void
    {
        $tracer = $this->createTracer();

        $runId = $tracer->startRun('root', RunType::Chain);
        $tracer->createFeedback($runId, 'key', 1.0);

        $tracer->flush();
        $batch      = $this->batchPayload(0);
        $scoreEvent = $batch[1];
        $this->assertArrayNotHasKey('comment', $scoreEvent['body']);
    }

    public function testCreateFeedbackSkipsWhenRunIdEmpty(): void
    {
        $tracer = $this->createTracer();

        $tracer->createFeedback('', 'key', 1.0);

        $tracer->flush();
        $this->assertCount(0, $this->history);
    }

    // =========================================================================
    // Dataset run items
    // =========================================================================

    public function testDatasetRunItemSentOnEndRunWhenReferenceExampleIdProvided(): void
    {
        // Two mock responses: one for ingestion batch, one for dataset-run-items
        for ($i = 0; $i < 5; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"status":"ok"}'));
        }

        $tracer = $this->createTracer();

        $runId = $tracer->startRun(
            'eval:case-1',
            RunType::Chain,
            [],
            [],
            null,
            [],
            'dataset-item-uuid-abc',
            'eval-run-2026-05-01',
        );

        $tracer->endRun($runId, ['passed' => true]);
        $tracer->flush();

        // Two HTTP calls: batch ingestion + dataset-run-items
        $this->assertCount(2, $this->history);

        $datasetReq = $this->history[1]['request'];
        $this->assertSame('POST', $datasetReq->getMethod());
        $this->assertStringEndsWith('/api/public/dataset-run-items', (string) $datasetReq->getUri());

        $datasetPayload = json_decode((string) $datasetReq->getBody(), true);
        $this->assertSame('dataset-item-uuid-abc', $datasetPayload['datasetItemId']);
        $this->assertSame('eval-run-2026-05-01', $datasetPayload['runName']);
        $this->assertSame($runId, $datasetPayload['traceId']);
    }

    public function testNoDatasetRunItemWhenNoReferenceExampleId(): void
    {
        $tracer = $this->createTracer();

        $runId = $tracer->startRun('eval:case-1', RunType::Chain);
        $tracer->endRun($runId, ['passed' => true]);
        $tracer->flush();

        // Only one HTTP call (ingestion batch)
        $this->assertCount(1, $this->history);
    }

    // =========================================================================
    // Auth header
    // =========================================================================

    public function testFlushSendsBasicAuthHeader(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('test', RunType::Chain);
        $tracer->flush();

        $authHeader = $this->history[0]['request']->getHeaderLine('Authorization');
        $this->assertStringStartsWith('Basic ', $authHeader);

        $decoded = base64_decode(substr($authHeader, 6));
        $this->assertSame('test-public-key:test-secret-key', $decoded);
    }

    // =========================================================================
    // Legacy trace()
    // =========================================================================

    public function testLegacyTraceEmitsTraceCreate(): void
    {
        $tracer = $this->createTracer();

        $tracer->trace('legacy-event', ['key' => 'value']);

        $tracer->flush();
        $batch = $this->batchPayload(0);

        $this->assertCount(1, $batch);
        $event = $batch[0];
        $this->assertSame('trace-create', $event['type']);
        $this->assertSame('legacy-event', $event['body']['name']);
        $this->assertSame(['source' => 'openemr_clinical_copilot'], $event['body']['input']);
        $this->assertSame(['key' => 'value'], $event['body']['output']);
    }

    // =========================================================================
    // flush behaviour
    // =========================================================================

    public function testFlushDrainsAllPendingEventsInOneBatch(): void
    {
        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('root', RunType::Chain);
        $childId  = $tracer->startRun('tool', RunType::Tool, [], [], $parentId);
        $tracer->endRun($childId, ['result' => 'ok']);
        $tracer->createFeedback($parentId, 'score', 1.0);
        $tracer->endRun($parentId, ['done' => true]);

        $this->assertCount(0, $this->history, 'No HTTP calls before flush');

        $tracer->flush();

        // All 5 events go in ONE batch POST
        $this->assertCount(1, $this->history);
        $batch = $this->batchPayload(0);
        $this->assertCount(5, $batch);
    }

    public function testFlushIsIdempotent(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('test', RunType::Chain);
        $tracer->flush();
        $this->assertCount(1, $this->history);

        $tracer->flush();
        $this->assertCount(1, $this->history, 'Second flush sends nothing');
    }

    public function testSilentFailureOnHttpError(): void
    {
        $this->mockHandler->reset();
        $this->mockHandler->append(new ConnectException(
            'Connection refused',
            new Request('POST', '/api/public/ingestion'),
        ));

        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);
        $tracer = new LangFuseTracer(new CopilotConfig(), $client);

        $tracer->startRun('failing-run', RunType::Chain);
        $tracer->flush(); // Must not throw

        // Verify the attempt was made (history captured the failed request)
        $this->assertCount(1, $this->history, 'flush() attempted the HTTP call despite the connection error');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(int $requestIndex): array
    {
        $entry = $this->history[$requestIndex] ?? null;
        $this->assertNotNull($entry);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $entry['request']->getBody(), true);
        return $decoded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function batchPayload(int $requestIndex): array
    {
        $payload = $this->decodePayload($requestIndex);
        /** @var list<array<string, mixed>> $batch */
        $batch = $payload['batch'] ?? [];
        return $batch;
    }

    /**
     * @return array<string, mixed>
     */
    private function batchEvent(int $requestIndex, int $eventIndex): array
    {
        $batch = $this->batchPayload($requestIndex);
        $this->assertArrayHasKey($eventIndex, $batch);
        return $batch[$eventIndex];
    }
}
