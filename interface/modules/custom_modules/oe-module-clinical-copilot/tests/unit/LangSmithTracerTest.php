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
    /**
     * @return array{LangSmithTracer, array<int, array<string, mixed>>, MockHandler}
     */
    private function createTracer(bool $enabled = true): array
    {
        $mock = new MockHandler([
            new Response(200),
            new Response(200),
            new Response(200),
            new Response(200),
            new Response(200),
        ]);
        $container = [];
        $history = Middleware::history($container);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push($history);
        $client = new Client(['handler' => $handlerStack]);

        $config = $this->createMock(CopilotConfig::class);
        $config->method('isLangSmithEnabled')->willReturn($enabled);
        $config->method('getLangSmithApiKey')->willReturn('test-api-key');
        $config->method('getLangSmithProject')->willReturn('test-project');

        $tracer = new LangSmithTracer($config, $client);

        return [$tracer, &$container, $mock];
    }

    public function testStartRunCreatesRunViaPost(): void
    {
        [$tracer, $container] = $this->createTracer();

        $runId = $tracer->startRun(
            'pre-visit-briefing',
            RunType::Chain,
            ['query' => 'summarize'],
            ['request_type' => 'briefing'],
        );

        $this->assertNotSame('', $runId);
        $this->assertCount(1, $container);

        $request = $container[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/runs', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true);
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
        [$tracer, $container] = $this->createTracer();

        $tracer->startRun(
            'tool-call',
            RunType::Tool,
            [],
            [],
            'parent-run-id-abc',
        );

        $payload = json_decode((string) $container[0]['request']->getBody(), true);
        $this->assertSame('parent-run-id-abc', $payload['parent_run_id']);
    }

    public function testStartRunReturnsEmptyStringWhenDisabled(): void
    {
        [$tracer, $container] = $this->createTracer(enabled: false);

        $runId = $tracer->startRun('test', RunType::Chain);

        $this->assertSame('', $runId);
        $this->assertCount(0, $container);
    }

    public function testEndRunPatchesRunWithOutputs(): void
    {
        [$tracer, $container] = $this->createTracer();

        $tracer->endRun('run-123', ['result' => 'success']);

        $this->assertCount(1, $container);

        $request = $container[0]['request'];
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertStringEndsWith('/runs/run-123', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true);
        $this->assertSame(['result' => 'success'], $payload['outputs']);
        $this->assertArrayHasKey('end_time', $payload);
    }

    public function testEndRunWithUsageMetadata(): void
    {
        [$tracer, $container] = $this->createTracer();

        $usage = ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150];
        $tracer->endRun('run-456', ['answer' => 'done'], $usage);

        $payload = json_decode((string) $container[0]['request']->getBody(), true);
        $this->assertSame($usage, $payload['extra']['usage_metadata']);
    }

    public function testEndRunSkipsWhenRunIdEmpty(): void
    {
        [$tracer, $container] = $this->createTracer();

        $tracer->endRun('', ['result' => 'should not send']);

        $this->assertCount(0, $container);
    }

    public function testCreateFeedbackPostsToFeedbackEndpoint(): void
    {
        [$tracer, $container] = $this->createTracer();

        $tracer->createFeedback('run-789', 'verification_passed', 0.95, 'All claims verified');

        $this->assertCount(1, $container);

        $request = $container[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/feedback', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true);
        $this->assertSame('run-789', $payload['run_id']);
        $this->assertSame('verification_passed', $payload['key']);
        $this->assertSame(0.95, $payload['score']);
        $this->assertSame('All claims verified', $payload['comment']);
    }

    public function testCreateFeedbackSkipsWhenRunIdEmpty(): void
    {
        [$tracer, $container] = $this->createTracer();

        $tracer->createFeedback('', 'test_key', 1.0);

        $this->assertCount(0, $container);
    }

    public function testSilentFailureOnHttpError(): void
    {
        [$tracer, , $mock] = $this->createTracer();

        $mock->reset();
        $mock->append(new ConnectException(
            'Connection refused',
            new Request('POST', '/runs'),
        ));

        $runId = $tracer->startRun('failing-run', RunType::Llm);

        // When the HTTP call fails, empty string is returned so downstream calls are skipped
        $this->assertSame('', $runId);
    }

    public function testLegacyTraceStillWorks(): void
    {
        [$tracer, $container] = $this->createTracer();

        $tracer->trace('legacy-event', ['key' => 'value']);

        $this->assertCount(1, $container);

        $request = $container[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/runs', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true);
        $this->assertSame('legacy-event', $payload['name']);
        $this->assertSame('chain', $payload['run_type']);
        $this->assertSame('test-project', $payload['session_name']);
        $this->assertSame(['source' => 'openemr_clinical_copilot'], $payload['inputs']);
        $this->assertSame(['key' => 'value'], $payload['outputs']);
        $this->assertArrayHasKey('start_time', $payload);
        $this->assertArrayHasKey('end_time', $payload);
    }
}
