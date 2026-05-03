<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\LiveEvalRunner;
use PHPUnit\Framework\TestCase;

final class LiveEvalRunnerTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key');
        putenv('COPILOT_EVAL_JUDGE_MODEL=claude-haiku-4-5-20251001');
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_ANTHROPIC_API_KEY');
        putenv('COPILOT_EVAL_JUDGE_MODEL');
    }

    private function createLlmClientWithResponses(Response ...$responses): LiveEvalLlmClient
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $http = new Client(['handler' => $stack]);

        $config = new CopilotConfig();
        $subjectClient = new AnthropicClient($config, $http);
        $judgeClient = new AnthropicClient($config, $http);

        return new LiveEvalLlmClient($config, $subjectClient, $judgeClient);
    }

    public function testRunReturnsStandardReportFormat(): void
    {
        $subjectResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => "Clinical Co-Pilot briefing:\nPatient: Robert Henderson\n- get_patient_demographics: 5 fields returned."]],
            'stop_reason' => 'end_turn',
        ]));

        $responses = [];
        for ($i = 0; $i < 100; $i++) {
            $responses[] = clone $subjectResponse;
        }

        $llmClient = $this->createLlmClientWithResponses(...$responses);
        $runner = new LiveEvalRunner($llmClient);

        $report = $runner->run();

        $this->assertArrayHasKey('runner', $report);
        $this->assertSame('clinical-copilot-eval-live', $report['runner']);
        $this->assertArrayHasKey('all_pass', $report);
        $this->assertArrayHasKey('results', $report);
        $this->assertIsArray($report['results']);
        $this->assertNotEmpty($report['results']);
    }

    public function testRunIncludesLlmContentInResults(): void
    {
        $subjectResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => 'Clinical Co-Pilot briefing: Robert Henderson has diabetes.']],
            'stop_reason' => 'end_turn',
        ]));

        $responses = [];
        for ($i = 0; $i < 100; $i++) {
            $responses[] = clone $subjectResponse;
        }

        $llmClient = $this->createLlmClientWithResponses(...$responses);
        $runner = new LiveEvalRunner($llmClient);

        $report = $runner->run('pre_visit_briefing_sample.json');

        $this->assertCount(1, $report['results']);
        $firstResult = $report['results'][0];
        $this->assertArrayHasKey('llm_content', $firstResult);
        $this->assertStringContainsString('Robert Henderson', $firstResult['llm_content']);
    }
}
