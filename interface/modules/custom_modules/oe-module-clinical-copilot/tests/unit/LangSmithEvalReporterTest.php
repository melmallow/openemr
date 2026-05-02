<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use PHPUnit\Framework\TestCase;

final class LangSmithEvalReporterTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history;
    private MockHandler $mockHandler;
    private LangSmithTracer $tracer;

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

    private function createReporter(?string $experimentName = null): LangSmithEvalReporter
    {
        // Queue enough responses for all expected API calls
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200));
        }

        $handlerStack = HandlerStack::create($this->mockHandler);
        $handlerStack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $handlerStack]);
        $this->tracer = new LangSmithTracer(new CopilotConfig(), $client);

        return new LangSmithEvalReporter($this->tracer, $experimentName);
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadAt(int $index): array
    {
        $entry = $this->history[$index] ?? null;
        $this->assertNotNull($entry, "No HTTP request captured at index {$index}");
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $entry['request']->getBody(), true);
        return $decoded;
    }

    public function testReportCaseResultCreatesRunWithFeedback(): void
    {
        $reporter = $this->createReporter('eval-run-2026-04-30');

        $reporter->reportCaseResult(
            caseId: 'briefing-001',
            category: 'pre_visit_briefing',
            userMessage: 'Prepare a pre-visit briefing.',
            passed: true,
            failureReason: null,
        );

        $this->tracer->flush();

        // Expect 3 API calls: startRun (POST /runs), endRun (PATCH /runs/{id}), createFeedback (POST /feedback)
        $this->assertCount(3, $this->history);

        // First call: startRun
        $startPayload = $this->payloadAt(0);
        $this->assertSame('eval:briefing-001', $startPayload['name']);
        $this->assertSame('chain', $startPayload['run_type']);
        $this->assertSame('Prepare a pre-visit briefing.', $startPayload['inputs']['query']);
        $this->assertSame('briefing-001', $startPayload['inputs']['case_id']);
        $this->assertSame('pre_visit_briefing', $startPayload['inputs']['category']);
        $this->assertContains('eval', $startPayload['tags']);
        $this->assertContains('category:pre_visit_briefing', $startPayload['tags']);
        $this->assertSame('eval-run-2026-04-30', $startPayload['extra']['metadata']['experiment']);

        // Second call: endRun
        $endRequest = $this->history[1]['request'];
        $this->assertSame('PATCH', $endRequest->getMethod());

        // Third call: createFeedback
        $fbPayload = $this->payloadAt(2);
        $this->assertSame('eval_pass', $fbPayload['key']);
        $this->assertEquals(1.0, $fbPayload['score']);
        $this->assertSame('passed', $fbPayload['comment']);
    }

    public function testReportCaseResultRecordsFailure(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportCaseResult(
            caseId: 'medrec-001',
            category: 'medication_reconciliation',
            userMessage: 'Check medications.',
            passed: false,
            failureReason: 'missing_substring:Aspirin',
        );

        $this->tracer->flush();

        // Check feedback has score 0.0 and failure reason
        $fbPayload = $this->payloadAt(2);
        $this->assertEquals(0.0, $fbPayload['score']);
        $this->assertSame('missing_substring:Aspirin', $fbPayload['comment']);
    }

    public function testReportCategorySummaryCreatesFeedback(): void
    {
        $reporter = $this->createReporter('eval-run-2026-04-30');

        // Report two cases in same category (uses 6 API calls: 3 per case)
        $reporter->reportCaseResult('case-1', 'labs', 'query 1', true, null);
        $reporter->reportCaseResult('case-2', 'labs', 'query 2', false, 'fail reason');

        // Now report summary — should create one more feedback call
        $reporter->reportCategorySummary('labs');

        $this->tracer->flush();

        // 6 calls for cases + 1 for summary feedback = 7
        $this->assertCount(7, $this->history);

        $summaryPayload = $this->payloadAt(6);
        $this->assertSame('use_case_pass_rate', $summaryPayload['key']);
        $this->assertEquals(0.5, $summaryPayload['score']);
        $this->assertSame('1/2 passed for labs', $summaryPayload['comment']);
    }

    public function testReportCategorySummaryAllPassed(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportCaseResult('c1', 'preventive', 'q1', true, null);
        $reporter->reportCaseResult('c2', 'preventive', 'q2', true, null);
        $reporter->reportCaseResult('c3', 'preventive', 'q3', true, null);

        $reporter->reportCategorySummary('preventive');

        $this->tracer->flush();

        // 9 calls for cases + 1 summary = 10
        $summaryPayload = $this->payloadAt(9);
        $this->assertEquals(1.0, $summaryPayload['score']);
        $this->assertSame('3/3 passed for preventive', $summaryPayload['comment']);
    }

    public function testReportCategorySummaryNoopsForUnknownCategory(): void
    {
        $reporter = $this->createReporter();

        // No cases reported for 'unknown' category
        $reporter->reportCategorySummary('unknown');

        // Should not make any API calls
        $this->assertCount(0, $this->history);
    }

    public function testReportCaseResultIncludesReferenceExampleId(): void
    {
        $reporter = $this->createReporter('eval-run-2026-04-30');
        $reporter->setExampleIdMap(['briefing-001' => 'example-uuid-abc']);

        $reporter->reportCaseResult(
            caseId: 'briefing-001',
            category: 'pre_visit_briefing',
            userMessage: 'Prepare a pre-visit briefing.',
            passed: true,
            failureReason: null,
        );

        $this->tracer->flush();

        // startRun payload should include reference_example_id
        $startPayload = $this->payloadAt(0);
        $this->assertSame('example-uuid-abc', $startPayload['reference_example_id']);
    }

    public function testReportCaseResultOmitsReferenceExampleIdWhenNotMapped(): void
    {
        $reporter = $this->createReporter('eval-run-2026-04-30');
        $reporter->setExampleIdMap(['other-case' => 'example-uuid-xyz']);

        $reporter->reportCaseResult(
            caseId: 'unmapped-case',
            category: 'labs',
            userMessage: 'Check labs.',
            passed: true,
            failureReason: null,
        );

        $this->tracer->flush();

        $startPayload = $this->payloadAt(0);
        $this->assertArrayNotHasKey('reference_example_id', $startPayload);
    }

    public function testReportCaseResultUsesExperimentNameAsSessionName(): void
    {
        $reporter = $this->createReporter('eval-run-2026-04-30');
        $reporter->setExampleIdMap(['case-1' => 'ex-1']);

        $reporter->reportCaseResult(
            caseId: 'case-1',
            category: 'labs',
            userMessage: 'query',
            passed: true,
            failureReason: null,
        );

        $this->tracer->flush();

        $startPayload = $this->payloadAt(0);
        $this->assertSame('eval-run-2026-04-30', $startPayload['session_name']);
    }

    public function testExperimentNameAutoGeneratedWhenNull(): void
    {
        $reporter = $this->createReporter(null);

        $reporter->reportCaseResult('case-1', 'labs', 'query', true, null);

        $this->tracer->flush();

        $startPayload = $this->payloadAt(0);
        $experiment = $startPayload['extra']['metadata']['experiment'];
        $this->assertStringStartsWith('eval-run-', $experiment);
        // Should contain a date-like pattern
        $this->assertMatchesRegularExpression('/^eval-run-\d{4}-\d{2}-\d{2}$/', $experiment);
    }
}
