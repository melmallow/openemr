<?php

/**
 * Agentic tool-use loop for the Anthropic Messages API.
 *
 * Calls the LLM, executes any requested tools, feeds results back, and repeats
 * until the LLM returns end_turn, the iteration budget is exhausted, or the
 * timeout is reached.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ToolUseLoop implements ToolUseLoopInterface
{
    public function __construct(
        private readonly AnthropicClientInterface $anthropicClient,
        private readonly ToolExecutorInterface $toolExecutor,
        private readonly CopilotConfig $config,
        private readonly TracerInterface $tracer,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param string                                          $system       System prompt
     * @param list<array<string, mixed>>                      $messages     Conversation messages
     * @param list<array{name: string, description: string, input_schema: array<string, mixed>}> $toolSchemas
     * @param string                                          $patientUuid  Injected server-side
     * @param string                                          $parentRunId  Tracing parent span
     */
    public function run(
        string $system,
        array $messages,
        array $toolSchemas,
        string $patientUuid,
        string $parentRunId = '',
    ): ToolUseResult {
        $maxIterations = $this->config->getMaxToolIterations();
        $timeoutMs = $this->config->getResponseTimeoutMs();
        $t0 = microtime(true);

        $loopRunId = $this->tracer->startRun(
            'tool_use_loop',
            RunType::Chain,
            ['max_iterations' => $maxIterations, 'tool_count' => count($toolSchemas)],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $toolResults = [];
        $toolsCalled = [];
        $totalInputTokens = 0;
        $totalOutputTokens = 0;
        $contentBlocks = [];
        $iteration = 0;

        while ($iteration < $maxIterations) {
            $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
            if ($elapsedMs >= $timeoutMs) {
                $this->tracer->endRun($loopRunId, [
                    'stop_reason' => 'timeout',
                    'iterations' => $iteration,
                    'tools_called' => $toolsCalled,
                ]);

                return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'timeout');
            }

            $llmRunId = $this->tracer->startRun(
                'llm_call_' . ($iteration + 1),
                RunType::Llm,
                ['model' => $this->config->getAnthropicModel(), 'message_count' => count($messages)],
                ['ls_model_name' => $this->config->getAnthropicModel(), 'ls_provider' => 'anthropic'],
                $loopRunId !== '' ? $loopRunId : null,
            );

            $response = $this->anthropicClient->createMessage($system, $messages, $toolSchemas);

            $inputTokens = 0;
            $outputTokens = 0;
            if (isset($response['usage']) && is_array($response['usage'])) {
                $inputTokens = is_int($response['usage']['input_tokens'] ?? null) ? $response['usage']['input_tokens'] : 0;
                $outputTokens = is_int($response['usage']['output_tokens'] ?? null) ? $response['usage']['output_tokens'] : 0;
            }
            $totalInputTokens += $inputTokens;
            $totalOutputTokens += $outputTokens;

            $usageMetadata = $inputTokens > 0 || $outputTokens > 0
                ? ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'total_tokens' => $inputTokens + $outputTokens]
                : null;

            if (isset($response['error'])) {
                $this->logger->warning('LLM call failed in tool-use loop', ['error' => $response['error'], 'iteration' => $iteration]);
                $this->tracer->endRun($llmRunId, ['error' => $response['error']], $usageMetadata);
                $this->tracer->endRun($loopRunId, [
                    'stop_reason' => 'error',
                    'iterations' => $iteration,
                    'tools_called' => $toolsCalled,
                ]);

                return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'error');
            }

            /** @var list<array<string, mixed>> $responseBlocks */
            $responseBlocks = is_array($response['content'] ?? null) ? $response['content'] : [];
            $rawStopReason = $response['stop_reason'] ?? 'end_turn';
            $stopReason = is_string($rawStopReason) ? $rawStopReason : 'end_turn';

            $this->tracer->endRun($llmRunId, [
                'stop_reason' => $stopReason,
                'content_blocks' => count($responseBlocks),
            ], $usageMetadata);

            if ($stopReason === 'end_turn') {
                $contentBlocks = $responseBlocks;
                $this->tracer->endRun($loopRunId, [
                    'stop_reason' => 'end_turn',
                    'iterations' => $iteration,
                    'tools_called' => $toolsCalled,
                    'total_input_tokens' => $totalInputTokens,
                    'total_output_tokens' => $totalOutputTokens,
                ]);

                return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'end_turn');
            }

            $toolUseBlocks = array_filter(
                $responseBlocks,
                static fn (array $block): bool => ($block['type'] ?? '') === 'tool_use',
            );

            $toolResultMessages = [];
            foreach ($toolUseBlocks as $block) {
                $toolName = is_string($block['name'] ?? null) ? $block['name'] : '';
                $toolUseId = is_string($block['id'] ?? null) ? $block['id'] : '';

                if ($toolName === '' || $toolUseId === '') {
                    continue;
                }

                $toolSpanId = $this->tracer->startRun(
                    'tool_exec:' . $toolName,
                    RunType::Tool,
                    ['tool_name' => $toolName],
                    [],
                    $loopRunId !== '' ? $loopRunId : null,
                );

                $toolResult = $this->toolExecutor->executeOne($patientUuid, $toolName);

                $hasError = array_key_exists('error', $toolResult);
                $this->tracer->endRun($toolSpanId, [
                    'tool_name' => $toolName,
                    'success' => !$hasError,
                ]);

                $toolResults[$toolName] = $toolResult;
                $toolsCalled[] = $toolName;

                $toolResultMessages[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content' => json_encode($toolResult, JSON_THROW_ON_ERROR),
                ];
            }

            // Anthropic requires tool_use.input to be a JSON object, but
            // json_decode({}, true) produces an empty PHP array which
            // json_encode re-serialises as [] (array) instead of {} (object).
            // Cast input to stdClass so it round-trips correctly.
            $normalised = array_map(static function (array $block): array {
                if (($block['type'] ?? '') === 'tool_use') {
                    $input = $block['input'] ?? [];
                    $block['input'] = is_array($input) ? (object) $input : $input;
                }
                return $block;
            }, $responseBlocks);

            $messages[] = ['role' => 'assistant', 'content' => $normalised];
            $messages[] = ['role' => 'user', 'content' => $toolResultMessages];

            $iteration++;
        }

        $this->tracer->endRun($loopRunId, [
            'stop_reason' => 'max_iterations',
            'iterations' => $iteration,
            'tools_called' => $toolsCalled,
        ]);

        return new ToolUseResult($contentBlocks, $toolResults, $toolsCalled, $iteration, $totalInputTokens, $totalOutputTokens, 'max_iterations');
    }
}
