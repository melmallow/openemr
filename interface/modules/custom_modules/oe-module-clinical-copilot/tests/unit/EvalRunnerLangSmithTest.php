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
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\EvalRunner;
use PHPUnit\Framework\TestCase;

final class EvalRunnerLangSmithTest extends TestCase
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

    private function createReporter(): LangSmithEvalReporter
    {
        for ($i = 0; $i < 300; $i++) {
            $this->mockHandler->append(new Response(200));
        }

        $handlerStack = HandlerStack::create($this->mockHandler);
        $handlerStack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $handlerStack]);
        $this->tracer = new LangSmithTracer(new CopilotConfig(), $client);

        return new LangSmithEvalReporter($this->tracer, 'test-experiment');
    }

    public function testRunWithReporterSendsResultsToLangSmith(): void
    {
        $reporter = $this->createReporter();

        // Run all eval cases with the reporter injected
        $result = EvalRunner::runWithReporter($reporter);

        // The result should still contain the standard fields
        $this->assertArrayHasKey('runner', $result);
        $this->assertArrayHasKey('all_pass', $result);
        $this->assertArrayHasKey('results', $result);
        $this->assertSame('clinical-copilot-eval', $result['runner']);

        $this->tracer->flush();

        // LangSmith should have received API calls (at least 3 per case + category summaries)
        $this->assertGreaterThan(0, count($this->history), 'Expected LangSmith API calls');

        // Verify at least one startRun call was made with eval tags
        $firstPayload = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertContains('eval', $firstPayload['tags']);
    }

    public function testRunWithReporterReportsCategorySummaries(): void
    {
        $reporter = $this->createReporter();

        EvalRunner::runWithReporter($reporter);

        $this->tracer->flush();

        // Check that category summaries were reported
        $categories = $reporter->getTrackedCategories();
        $this->assertNotEmpty($categories, 'Expected at least one tracked category');

        // Find use_case_pass_rate feedback calls
        $summaryFeedbacks = [];
        foreach ($this->history as $entry) {
            $payload = json_decode((string) $entry['request']->getBody(), true);
            if (is_array($payload) && ($payload['key'] ?? null) === 'use_case_pass_rate') {
                $summaryFeedbacks[] = $payload;
            }
        }
        $this->assertCount(
            count($categories),
            $summaryFeedbacks,
            'Expected one summary feedback per tracked category',
        );
    }
}
