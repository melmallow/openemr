<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\EvalReporterInterface;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseTracer;
use PHPUnit\Framework\TestCase;

final class LangFuseEvalReporterTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history;
    private MockHandler $mockHandler;
    private LangFuseTracer $tracer;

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

    private function createReporter(?string $experimentName = null): LangFuseEvalReporter
    {
        for ($i = 0; $i < 30; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"status":"ok"}'));
        }

        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->history));
        $client      = new Client(['handler' => $stack]);
        $this->tracer = new LangFuseTracer(new CopilotConfig(), $client);

        return new LangFuseEvalReporter($this->tracer, $experimentName);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function batchPayload(int $requestIndex): array
    {
        $entry = $this->history[$requestIndex] ?? null;
        $this->assertNotNull($entry, "No request at index {$requestIndex}");
        /** @var array{batch: list<array<string, mixed>>} $decoded */
        $decoded = json_decode((string) $entry['request']->getBody(), true);
        return $decoded['batch'] ?? [];
    }

    // =========================================================================
    // Interface
    // =========================================================================

    public function testImplementsEvalReporterInterface(): void
    {
        $reporter = $this->createReporter();
        $this->assertInstanceOf(EvalReporterInterface::class, $reporter);
    }

    // =========================================================================
    // reportCaseResult
    // =========================================================================

    public function testReportCaseResultSendsIngestionBatchWithThreeEvents(): void
    {
        $reporter = $this->createReporter('eval-run-2026-05-01');

        $reporter->reportCaseResult(
            caseId: 'briefing-001',
            category: 'pre_visit_briefing',
            userMessage: 'Prepare a pre-visit briefing.',
            passed: true,
            failureReason: null,
        );

        $this->tracer->flush();

        // One ingestion POST containing: trace-create (start) + trace-create (end/upsert) + score-create
        $this->assertCount(1, $this->history);
        $batch = $this->batchPayload(0);
        $this->assertCount(3, $batch);

        // Event 0: trace-create (startRun)
        $this->assertSame('trace-create', $batch[0]['type']);
        $this->assertSame('eval:briefing-001', $batch[0]['body']['name']);
        $this->assertSame('Prepare a pre-visit briefing.', $batch[0]['body']['input']['query']);
        $this->assertSame('briefing-001', $batch[0]['body']['input']['case_id']);
        $this->assertSame('pre_visit_briefing', $batch[0]['body']['input']['category']);
        $this->assertSame('eval-run-2026-05-01', $batch[0]['body']['sessionId']);
        $this->assertContains('eval', $batch[0]['body']['tags']);
        $this->assertContains('category:pre_visit_briefing', $batch[0]['body']['tags']);

        // Event 1: trace-create (endRun upsert with output)
        $this->assertSame('trace-create', $batch[1]['type']);
        $this->assertTrue($batch[1]['body']['output']['passed']);
        $this->assertNull($batch[1]['body']['output']['failure_reason']);

        // Event 2: score-create (eval_pass = 1.0 for pass)
        $this->assertSame('score-create', $batch[2]['type']);
        $this->assertSame('eval_pass', $batch[2]['body']['name']);
        $this->assertSame(1.0, $batch[2]['body']['value']);
        $this->assertSame('passed', $batch[2]['body']['comment']);
        $this->assertSame('NUMERIC', $batch[2]['body']['dataType']);
    }

    public function testReportCaseResultFailureScoreIsZero(): void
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

        $batch      = $this->batchPayload(0);
        $scoreEvent = $batch[2];
        $this->assertSame('score-create', $scoreEvent['type']);
        $this->assertSame(0.0, $scoreEvent['body']['value']);
        $this->assertSame('missing_substring:Aspirin', $scoreEvent['body']['comment']);
    }

    public function testReportCaseResultRecordsNothingWhenDisabled(): void
    {
        putenv('COPILOT_LANGFUSE_PUBLIC_KEY=');
        putenv('COPILOT_LANGFUSE_SECRET_KEY=');

        $reporter = $this->createReporter('test');
        $reporter->reportCaseResult('case-1', 'labs', 'query', true, null);
        $this->tracer->flush();

        $this->assertCount(0, $this->history);
    }

    // =========================================================================
    // reportCategorySummary
    // =========================================================================

    public function testReportCategorySummaryAttachesPassRateScore(): void
    {
        $reporter = $this->createReporter('eval-run-2026-05-01');

        $reporter->reportCaseResult('case-1', 'labs', 'query 1', true, null);
        $reporter->reportCaseResult('case-2', 'labs', 'query 2', false, 'fail reason');
        $reporter->reportCategorySummary('labs');

        $this->tracer->flush();

        // 3 events per case (trace-create×2 + score) + 1 summary score = 7 events total in batch
        $batch = $this->batchPayload(0);
        $this->assertCount(7, $batch);

        $summaryEvent = $batch[6];
        $this->assertSame('score-create', $summaryEvent['type']);
        $this->assertSame('use_case_pass_rate', $summaryEvent['body']['name']);
        $this->assertSame(0.5, $summaryEvent['body']['value']);
        $this->assertSame('1/2 passed for labs', $summaryEvent['body']['comment']);
    }

    public function testReportCategorySummaryAllPassed(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportCaseResult('c1', 'preventive', 'q1', true, null);
        $reporter->reportCaseResult('c2', 'preventive', 'q2', true, null);
        $reporter->reportCaseResult('c3', 'preventive', 'q3', true, null);
        $reporter->reportCategorySummary('preventive');

        $this->tracer->flush();

        $batch        = $this->batchPayload(0);
        $summaryEvent = $batch[9];  // 3 cases × 3 events + 1 summary = index 9
        $this->assertSame(1.0, $summaryEvent['body']['value']);
        $this->assertSame('3/3 passed for preventive', $summaryEvent['body']['comment']);
    }

    public function testReportCategorySummaryNoopsForUnknownCategory(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportCategorySummary('nonexistent');

        $this->tracer->flush();
        $this->assertCount(0, $this->history);
    }

    // =========================================================================
    // Dataset item linking
    // =========================================================================

    public function testDatasetItemLinkedWhenExampleIdMapProvided(): void
    {
        $reporter = $this->createReporter('eval-run-2026-05-01');
        $reporter->setExampleIdMap(['briefing-001' => 'langfuse-item-id-xyz']);

        $reporter->reportCaseResult(
            caseId: 'briefing-001',
            category: 'pre_visit_briefing',
            userMessage: 'Prepare briefing.',
            passed: true,
            failureReason: null,
        );

        $this->tracer->flush();

        // Two HTTP calls: ingestion batch + dataset-run-items
        $this->assertCount(2, $this->history);

        $datasetRequest = $this->history[1]['request'];
        $this->assertStringEndsWith('/api/public/dataset-run-items', (string) $datasetRequest->getUri());

        $payload = json_decode((string) $datasetRequest->getBody(), true);
        $this->assertSame('langfuse-item-id-xyz', $payload['datasetItemId']);
        $this->assertSame('eval-run-2026-05-01', $payload['datasetRunName']);
    }

    public function testNoDatasetRunItemWhenCaseIdNotMapped(): void
    {
        $reporter = $this->createReporter('eval-run-2026-05-01');
        $reporter->setExampleIdMap(['other-case' => 'item-id']);

        $reporter->reportCaseResult('unmapped-case', 'labs', 'query', true, null);
        $this->tracer->flush();

        // Only one HTTP call (no dataset-run-items)
        $this->assertCount(1, $this->history);
    }

    // =========================================================================
    // getTrackedCategories
    // =========================================================================

    public function testGetTrackedCategoriesReturnsAllReportedCategories(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportCaseResult('c1', 'labs', 'q', true, null);
        $reporter->reportCaseResult('c2', 'preventive', 'q', false, 'fail');
        $reporter->reportCaseResult('c3', 'labs', 'q', true, null);

        $this->tracer->flush();

        $categories = $reporter->getTrackedCategories();
        $this->assertContains('labs', $categories);
        $this->assertContains('preventive', $categories);
        $this->assertCount(2, $categories);
    }

    // =========================================================================
    // Auto-generated experiment name
    // =========================================================================

    public function testExperimentNameAutoGeneratedWhenNull(): void
    {
        $reporter = $this->createReporter(null);
        $reporter->reportCaseResult('case-1', 'labs', 'query', true, null);
        $this->tracer->flush();

        $batch      = $this->batchPayload(0);
        $experiment = $batch[0]['body']['metadata']['experiment'] ?? '';
        $this->assertMatchesRegularExpression('/^eval-run-\d{4}-\d{2}-\d{2}$/', $experiment);
    }
}
