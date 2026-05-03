<?php

/**
 * Tests for the agentic tool-use loop.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutorInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolUseLoop;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ToolUseLoopTest extends TestCase
{
    private AnthropicClientInterface&MockObject $anthropicClient;
    private ToolExecutorInterface&MockObject $toolExecutor;
    private TracerInterface&MockObject $tracer;
    private ToolUseLoop $loop;

    protected function setUp(): void
    {
        $this->anthropicClient = $this->createMock(AnthropicClientInterface::class);
        $this->toolExecutor = $this->createMock(ToolExecutorInterface::class);
        $this->tracer = $this->createMock(TracerInterface::class);
        $this->tracer->method('startRun')->willReturn('span-id');

        putenv('COPILOT_LLM_ENABLED=1');
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key');

        $this->loop = new ToolUseLoop(
            anthropicClient: $this->anthropicClient,
            toolExecutor: $this->toolExecutor,
            config: new CopilotConfig(),
            tracer: $this->tracer,
            logger: new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LLM_ENABLED');
        putenv('COPILOT_ANTHROPIC_API_KEY');
        unset($GLOBALS['copilot_max_tool_iterations']);
    }

    public function testEndTurnWithNoToolCalls(): void
    {
        $this->anthropicClient->method('createMessage')
            ->willReturn([
                'content' => [['type' => 'text', 'text' => 'The patient has no allergies on file.']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
            ]);

        $result = $this->loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Any allergies?']],
            toolSchemas: [],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('end_turn', $result->stopReason);
        self::assertSame(0, $result->iterations);
        self::assertSame([], $result->toolsCalled);
        self::assertSame([], $result->toolResults);
        self::assertSame(100, $result->totalInputTokens);
        self::assertSame(20, $result->totalOutputTokens);
        self::assertCount(1, $result->contentBlocks);
        self::assertSame('The patient has no allergies on file.', $result->contentBlocks[0]['text']);
    }

    public function testSingleToolCallThenEndTurn(): void
    {
        $callCount = 0;
        $this->anthropicClient->method('createMessage')
            ->willReturnCallback(function () use (&$callCount): array {
                $callCount++;
                if ($callCount === 1) {
                    return [
                        'content' => [
                            ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_allergies', 'input' => []],
                        ],
                        'stop_reason' => 'tool_use',
                        'usage' => ['input_tokens' => 200, 'output_tokens' => 30],
                    ];
                }

                return [
                    'content' => [['type' => 'text', 'text' => 'No allergies on file [allergies]']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 300, 'output_tokens' => 15],
                ];
            });

        $this->toolExecutor->method('executeOne')
            ->with('patient-uuid', 'get_allergies')
            ->willReturn(['entries' => []]);

        $result = $this->loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Any allergies?']],
            toolSchemas: [['name' => 'get_allergies', 'description' => 'Get allergies', 'input_schema' => ['type' => 'object', 'properties' => (object) [], 'required' => []]]],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('end_turn', $result->stopReason);
        self::assertSame(1, $result->iterations);
        self::assertSame(['get_allergies'], $result->toolsCalled);
        self::assertArrayHasKey('get_allergies', $result->toolResults);
        self::assertSame(500, $result->totalInputTokens);
        self::assertSame(45, $result->totalOutputTokens);
    }

    public function testParallelToolCallsExecutedAndReturned(): void
    {
        $callCount = 0;
        $this->anthropicClient->method('createMessage')
            ->willReturnCallback(function () use (&$callCount): array {
                $callCount++;
                if ($callCount === 1) {
                    return [
                        'content' => [
                            ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_active_medications', 'input' => []],
                            ['type' => 'tool_use', 'id' => 'toolu_02', 'name' => 'get_recent_labs', 'input' => []],
                        ],
                        'stop_reason' => 'tool_use',
                        'usage' => ['input_tokens' => 200, 'output_tokens' => 40],
                    ];
                }

                return [
                    'content' => [['type' => 'text', 'text' => 'Metformin 1000mg [medications], HbA1c 7.2% [labs]']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 400, 'output_tokens' => 25],
                ];
            });

        $this->toolExecutor->method('executeOne')
            ->willReturnCallback(static function (string $uuid, string $toolName): array {
                return match ($toolName) {
                    'get_active_medications' => ['entries' => [['drug' => 'Metformin', 'dosage' => '1000mg']]],
                    'get_recent_labs' => ['entries' => [['result_text' => 'HbA1c', 'result' => '7.2']]],
                    default => ['entries' => []],
                };
            });

        $result = $this->loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Meds and labs?']],
            toolSchemas: [],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('end_turn', $result->stopReason);
        self::assertSame(1, $result->iterations);
        self::assertCount(2, $result->toolsCalled);
        self::assertContains('get_active_medications', $result->toolsCalled);
        self::assertContains('get_recent_labs', $result->toolsCalled);
        self::assertArrayHasKey('get_active_medications', $result->toolResults);
        self::assertArrayHasKey('get_recent_labs', $result->toolResults);
    }

    public function testApiErrorReturnsErrorResult(): void
    {
        $this->anthropicClient->method('createMessage')
            ->willReturn(['error' => 'anthropic_http', 'message' => 'LLM request failed.']);

        $result = $this->loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Any meds?']],
            toolSchemas: [],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('error', $result->stopReason);
        self::assertSame(0, $result->iterations);
        self::assertSame([], $result->toolsCalled);
    }

    public function testMaxIterationsReturnsMaxIterationsStopReason(): void
    {
        $this->anthropicClient->method('createMessage')
            ->willReturn([
                'content' => [
                    ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_allergies', 'input' => []],
                ],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 50, 'output_tokens' => 10],
            ]);

        $this->toolExecutor->method('executeOne')
            ->willReturn(['entries' => []]);

        // Set max iterations to 2 via GLOBALS (CopilotConfig reads from OEGlobalsBag)
        $GLOBALS['copilot_max_tool_iterations'] = 2;

        $loop = new ToolUseLoop(
            anthropicClient: $this->anthropicClient,
            toolExecutor: $this->toolExecutor,
            config: new CopilotConfig(),
            tracer: $this->tracer,
            logger: new NullLogger(),
        );

        $result = $loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Allergies?']],
            toolSchemas: [],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('max_iterations', $result->stopReason);
        self::assertSame(2, $result->iterations);
    }

    public function testToolErrorForwardedToLlm(): void
    {
        $callCount = 0;
        $this->anthropicClient->method('createMessage')
            ->willReturnCallback(function (string $system, array $messages) use (&$callCount): array {
                $callCount++;
                if ($callCount === 1) {
                    return [
                        'content' => [
                            ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_recent_labs', 'input' => []],
                        ],
                        'stop_reason' => 'tool_use',
                        'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
                    ];
                }
                $lastMsg = end($messages);
                $content = $lastMsg['content'] ?? [];
                $toolResultJson = is_array($content) && isset($content[0]['content']) ? $content[0]['content'] : '';
                self::assertStringContainsString('forbidden', $toolResultJson);

                return [
                    'content' => [['type' => 'text', 'text' => 'I do not have access to lab results.']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 200, 'output_tokens' => 15],
                ];
            });

        $this->toolExecutor->method('executeOne')
            ->willReturn(['error' => 'forbidden', 'message' => 'Insufficient permission for this data source.']);

        $result = $this->loop->run(
            system: 'You are a clinical assistant.',
            messages: [['role' => 'user', 'content' => 'Show me labs']],
            toolSchemas: [],
            patientUuid: 'patient-uuid',
        );

        self::assertSame('end_turn', $result->stopReason);
        self::assertSame(1, $result->iterations);
        self::assertArrayHasKey('get_recent_labs', $result->toolResults);
        self::assertSame('forbidden', $result->toolResults['get_recent_labs']['error']);
    }
}
