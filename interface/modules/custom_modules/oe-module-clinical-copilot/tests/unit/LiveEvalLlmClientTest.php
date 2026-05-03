<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;
use PHPUnit\Framework\TestCase;

final class LiveEvalLlmClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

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

    private function createClientWithResponses(Response ...$responses): LiveEvalLlmClient
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack]);

        $config = new CopilotConfig();
        $subjectClient = new AnthropicClient($config, $http);
        $judgeClient = new AnthropicClient($config, $http);

        return new LiveEvalLlmClient($config, $subjectClient, $judgeClient);
    }

    public function testJudgeReturnsPassOnPositiveScore(): void
    {
        $judgeResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => '{"pass": true, "reason": "Criteria met"}']],
        ]));

        $client = $this->createClientWithResponses($judgeResponse);

        $result = $client->judge('Response mentions diabetes', 'The patient has diabetes.', '{}');

        $this->assertTrue($result['pass']);
        $this->assertSame('Criteria met', $result['reason']);
    }

    public function testJudgeReturnsFailOnNegativeScore(): void
    {
        $judgeResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => '{"pass": false, "reason": "Missing A1c discussion"}']],
        ]));

        $client = $this->createClientWithResponses($judgeResponse);

        $result = $client->judge('Response discusses A1c levels', 'The patient has diabetes.', '{}');

        $this->assertFalse($result['pass']);
        $this->assertSame('Missing A1c discussion', $result['reason']);
    }

    public function testJudgeHandlesApiError(): void
    {
        $errorResponse = new Response(200, [], (string) json_encode([
            'error' => 'anthropic_http',
        ]));

        $client = $this->createClientWithResponses($errorResponse);

        $result = $client->judge('Some criteria', 'Some content', '{}');

        $this->assertFalse($result['pass']);
        $this->assertStringContainsString('judge_api_error', $result['reason']);
    }

    public function testCallSubjectFormatsFixtureAsContext(): void
    {
        $llmResponse = new Response(200, [], (string) json_encode([
            'content' => [['type' => 'text', 'text' => 'Robert Henderson has diabetes with A1c 7.8%.']],
            'stop_reason' => 'end_turn',
        ]));

        $client = $this->createClientWithResponses($llmResponse);

        $fixture = [
            'get_patient_demographics' => [
                'fname' => 'Robert',
                'lname' => 'Henderson',
                'DOB' => '1961-03-15',
                'sex' => 'Male',
            ],
            'get_recent_labs' => [
                'entries' => [
                    ['test' => 'Hemoglobin A1c', 'value' => 7.8, 'unit' => '%', 'date' => '2026-03-18'],
                ],
            ],
        ];

        $result = $client->callSubject('Prepare a pre-visit briefing.', $fixture);

        $this->assertSame('Robert Henderson has diabetes with A1c 7.8%.', $result['content']);
        $this->assertArrayHasKey('tool_results', $result);
        $this->assertArrayHasKey('citations', $result);
        $this->assertArrayHasKey('verification', $result);

        // Verify the request sent to Anthropic includes fixture data in system prompt.
        // The system is sent as a structured block array [{type, text, cache_control}].
        $requestBody = json_decode((string) $this->history[0]['request']->getBody(), true);
        $systemText = $requestBody['system'][0]['text'] ?? '';
        $this->assertIsString($systemText);
        $this->assertStringContainsString('Robert', $systemText);
        $this->assertStringContainsString('Henderson', $systemText);
        $this->assertStringContainsString('A1c', $systemText);
    }

    public function testCallSubjectHandlesApiError(): void
    {
        $errorResponse = new Response(200, [], (string) json_encode([
            'error' => 'anthropic_http',
            'message' => 'LLM request failed.',
        ]));

        $client = $this->createClientWithResponses($errorResponse);

        $result = $client->callSubject('Prepare a briefing.', []);

        $this->assertStringContainsString('error', $result['content']);
    }
}
