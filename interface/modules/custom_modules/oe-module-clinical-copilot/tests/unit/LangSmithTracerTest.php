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
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use PHPUnit\Framework\TestCase;

final class LangSmithTracerTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history;
    private MockHandler $mockHandler;

    protected function setUp(): void
    {
        putenv('COPILOT_LANGSMITH_API_KEY=test-api-key');
        putenv('COPILOT_LANGSMITH_PROJECT=test-project');
        $this->history = [];
        $this->mockHandler = new MockHandler();
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LANGSMITH_API_KEY');
        putenv('COPILOT_LANGSMITH_PROJECT');
    }

    private function createTracer(bool $enabled = true): LangSmithTracer
    {
        if (!$enabled) {
            putenv('COPILOT_LANGSMITH_API_KEY=');
        }

        for ($i = 0; $i < 5; $i++) {
            $this->mockHandler->append(new Response(200));
        }

        $handlerStack = HandlerStack::create($this->mockHandler);
        $handlerStack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $handlerStack]);

        return new LangSmithTracer(new CopilotConfig(), $client);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastPayload(int $index = 0): array
    {
        $entry = $this->history[$index] ?? null;
        $this->assertNotNull($entry, "No HTTP request captured at index {$index}");
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $entry['request']->getBody(), true);
        return $decoded;
    }

    public function testStartRunCreatesRunViaPost(): void
    {
        $tracer = $this->createTracer();

        $runId = $tracer->startRun(
            'pre-visit-briefing',
            RunType::Chain,
            ['query' => 'summarize'],
            ['request_type' => 'briefing'],
        );

        $this->assertNotSame('', $runId);
        $this->assertCount(0, $this->history, 'Requests should be deferred until flush');
        $tracer->flush();
        $this->assertCount(1, $this->history);

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/runs', (string) $request->getUri());

        $payload = $this->lastPayload();
        $this->assertSame('pre-visit-briefing', $payload['name']);
        $this->assertSame('chain', $payload['run_type']);
        $this->assertSame('test-project', $payload['session_name']);
        $this->assertSame(['query' => 'summarize'], $payload['inputs']);
        $this->assertSame(['metadata' => ['request_type' => 'briefing']], $payload['extra']);
        $this->assertArrayHasKey('start_time', $payload);
        $this->assertArrayHasKey('id', $payload);
    }

    public function testStartRunWithParentIncludesParentRunId(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun(
            'tool-call',
            RunType::Tool,
            [],
            [],
            'parent-run-id-abc',
        );

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertSame('parent-run-id-abc', $payload['parent_run_id']);
    }

    public function testStartRunReturnsEmptyStringWhenDisabled(): void
    {
        $tracer = $this->createTracer(enabled: false);

        $runId = $tracer->startRun('test', RunType::Chain);

        $this->assertSame('', $runId);
        $this->assertCount(0, $this->history);
    }

    public function testEndRunPatchesRunWithOutputs(): void
    {
        $tracer = $this->createTracer();

        $tracer->endRun('run-123', ['result' => 'success']);

        $this->assertCount(0, $this->history);
        $tracer->flush();
        $this->assertCount(1, $this->history);

        $request = $this->history[0]['request'];
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertStringEndsWith('/runs/run-123', (string) $request->getUri());

        $payload = $this->lastPayload();
        $this->assertSame(['result' => 'success'], $payload['outputs']);
        $this->assertArrayHasKey('end_time', $payload);
    }

    public function testEndRunWithUsageMetadata(): void
    {
        $tracer = $this->createTracer();

        $usage = ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150];
        $tracer->endRun('run-456', ['answer' => 'done'], $usage);

        $tracer->flush();
        $payload = $this->lastPayload();
        // Top-level for forward-compat with newer LangSmith API
        $this->assertArrayHasKey('usage_metadata', $payload);
        $this->assertSame($usage, $payload['usage_metadata']);
        // Also in extra.metadata for reliable PATCH support
        $this->assertSame($usage, $payload['extra']['metadata']['usage_metadata']);
    }

    public function testEndRunSkipsWhenRunIdEmpty(): void
    {
        $tracer = $this->createTracer();

        $tracer->endRun('', ['result' => 'should not send']);

        $this->assertCount(0, $this->history);
    }

    public function testCreateFeedbackPostsToFeedbackEndpoint(): void
    {
        $tracer = $this->createTracer();

        $tracer->createFeedback('run-789', 'verification_passed', 0.95, 'All claims verified');

        $this->assertCount(0, $this->history);
        $tracer->flush();
        $this->assertCount(1, $this->history);

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/feedback', (string) $request->getUri());

        $payload = $this->lastPayload();
        $this->assertSame('run-789', $payload['run_id']);
        $this->assertSame('verification_passed', $payload['key']);
        $this->assertSame(0.95, $payload['score']);
        $this->assertSame('All claims verified', $payload['comment']);
    }

    public function testCreateFeedbackSkipsWhenRunIdEmpty(): void
    {
        $tracer = $this->createTracer();

        $tracer->createFeedback('', 'test_key', 1.0);

        $this->assertCount(0, $this->history);
    }

    public function testSilentFailureOnHttpError(): void
    {
        $this->mockHandler->reset();
        $this->mockHandler->append(new ConnectException(
            'Connection refused',
            new Request('POST', '/runs'),
        ));

        $handlerStack = HandlerStack::create($this->mockHandler);
        $handlerStack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $handlerStack]);
        $tracer = new LangSmithTracer(new CopilotConfig(), $client);

        $runId = $tracer->startRun('failing-run', RunType::Llm);

        // With deferred execution, startRun always returns an ID.
        // The failure is silently swallowed during flush.
        $this->assertNotSame('', $runId);
        $tracer->flush(); // Should not throw
    }

    public function testEndRunPlacesUsageInBothTopLevelAndExtra(): void
    {
        $tracer = $this->createTracer();

        $usage = ['input_tokens' => 200, 'output_tokens' => 80, 'total_tokens' => 280];
        $tracer->endRun('run-usage-top', ['answer' => 'done'], $usage);

        $tracer->flush();
        $payload = $this->lastPayload();

        // Top-level usage_metadata for newer LangSmith API versions
        $this->assertArrayHasKey('usage_metadata', $payload);
        $this->assertSame($usage, $payload['usage_metadata']);

        // Also in extra.metadata so PATCH reliably delivers token data
        $this->assertSame($usage, $payload['extra']['metadata']['usage_metadata']);
    }

    public function testEndRunWithExtraMetadataMergesWithUsage(): void
    {
        $tracer = $this->createTracer();

        $usage = ['input_tokens' => 200, 'output_tokens' => 80, 'total_tokens' => 280];
        $extraMeta = ['ls_model_name' => 'claude-sonnet-4-20250514', 'ls_provider' => 'anthropic'];
        $tracer->endRun('run-model', ['answer' => 'done'], $usage, $extraMeta);

        $tracer->flush();
        $payload = $this->lastPayload();

        $metadata = $payload['extra']['metadata'];
        // Model info present for cost calculation
        $this->assertSame('claude-sonnet-4-20250514', $metadata['ls_model_name']);
        $this->assertSame('anthropic', $metadata['ls_provider']);
        // Usage data present alongside model info
        $this->assertSame($usage, $metadata['usage_metadata']);
    }

    public function testEndRunWithoutUsageMetadataOmitsKey(): void
    {
        $tracer = $this->createTracer();

        $tracer->endRun('run-no-usage', ['answer' => 'done']);

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertArrayNotHasKey('usage_metadata', $payload);
        $this->assertArrayNotHasKey('extra', $payload);
    }

    public function testStartRunIncludesTagsWhenProvided(): void
    {
        $tracer = $this->createTracer();

        $tags = ['use_case:medications', 'env:development'];
        $tracer->startRun(
            'copilot_request',
            RunType::Chain,
            ['message_length' => 42],
            ['source' => 'test'],
            null,
            $tags,
        );

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertArrayHasKey('tags', $payload);
        $this->assertSame($tags, $payload['tags']);
    }

    public function testStartRunOmitsTagsWhenEmpty(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('copilot_request', RunType::Chain);

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertArrayNotHasKey('tags', $payload);
    }

    public function testStartRunIncludesLsModelNameInMetadata(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun(
            'llm_inference',
            RunType::Llm,
            ['model' => 'claude-sonnet-4-20250514'],
            ['ls_model_name' => 'claude-sonnet-4-20250514', 'ls_provider' => 'anthropic'],
        );

        $tracer->flush();
        $payload = $this->lastPayload();
        $extra = $payload['extra'] ?? [];
        $metadata = $extra['metadata'] ?? [];
        $this->assertSame('claude-sonnet-4-20250514', $metadata['ls_model_name']);
        $this->assertSame('anthropic', $metadata['ls_provider']);
    }

    public function testStartRunIncludesReferenceExampleIdWhenProvided(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun(
            'eval:briefing-001',
            RunType::Chain,
            ['query' => 'test'],
            [],
            null,
            [],
            'example-uuid-123',
        );

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertSame('example-uuid-123', $payload['reference_example_id']);
    }

    public function testStartRunOmitsReferenceExampleIdWhenNull(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('normal-run', RunType::Chain);

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertArrayNotHasKey('reference_example_id', $payload);
    }

    public function testStartRunUsesSessionNameOverrideWhenProvided(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun(
            'eval:case-1',
            RunType::Chain,
            [],
            [],
            null,
            [],
            null,
            'eval-run-2026-04-30',
        );

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertSame('eval-run-2026-04-30', $payload['session_name']);
    }

    public function testStartRunUsesDefaultSessionNameWhenOverrideNull(): void
    {
        $tracer = $this->createTracer();

        $tracer->startRun('normal-run', RunType::Chain);

        $tracer->flush();
        $payload = $this->lastPayload();
        $this->assertSame('test-project', $payload['session_name']);
    }

    public function testFlushDrainsAllPendingRequests(): void
    {
        // Queue enough mock responses for all expected requests
        for ($i = 0; $i < 10; $i++) {
            $this->mockHandler->append(new Response(200));
        }

        $tracer = $this->createTracer();

        $parentId = $tracer->startRun('parent', RunType::Chain);
        $childId = $tracer->startRun('child', RunType::Llm, [], [], $parentId);
        $tracer->endRun($childId, ['result' => 'ok']);
        $tracer->createFeedback($parentId, 'score', 1.0);
        $tracer->endRun($parentId, ['done' => true]);

        $this->assertCount(0, $this->history, 'No HTTP calls before flush');

        $tracer->flush();

        $this->assertCount(5, $this->history, 'All 5 queued requests sent after flush');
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

    public function testLegacyTraceStillWorks(): void
    {
        $tracer = $this->createTracer();

        $tracer->trace('legacy-event', ['key' => 'value']);

        $this->assertCount(0, $this->history);
        $tracer->flush();
        $this->assertCount(1, $this->history);

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/runs', (string) $request->getUri());

        $payload = $this->lastPayload();
        $this->assertSame('legacy-event', $payload['name']);
        $this->assertSame('chain', $payload['run_type']);
        $this->assertSame('test-project', $payload['session_name']);
        $this->assertSame(['source' => 'openemr_clinical_copilot'], $payload['inputs']);
        $this->assertSame(['key' => 'value'], $payload['outputs']);
        $this->assertArrayHasKey('start_time', $payload);
        $this->assertArrayHasKey('end_time', $payload);
    }
}
