<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Observability\UseCaseClassifier;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class CopilotOrchestrator
{
    private readonly TracerInterface $tracer;

    /**
     * @param TracerInterface|null $tracer Inject a specific tracer, or null to auto-select
     *                                     based on config (LangFuse preferred, LangSmith fallback).
     */
    public function __construct(
        private readonly ToolExecutor $toolExecutor = new ToolExecutor(),
        private readonly VerificationService $verificationService = new VerificationService(),
        private readonly CopilotConfig $config = new CopilotConfig(),
        ?TracerInterface $tracer = null,
        private readonly AnthropicClient $anthropicClient = new AnthropicClient(),
        private readonly RefusalClassifier $refusalClassifier = new RefusalClassifier(),
        private readonly ToolSpecRegistry $toolSpecRegistry = new ToolSpecRegistry(),
        private readonly ResponseFormatter $responseFormatter = new ResponseFormatter(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        // Auto-select: LangFuse preferred (self-hostable → better for HIPAA-adjacent data),
        // LangSmith as fallback, or a no-op LangSmithTracer when neither is configured.
        $this->tracer = $tracer ?? $this->createDefaultTracer();
    }

    /**
     * Pick the appropriate tracing backend from environment config.
     */
    private function createDefaultTracer(): TracerInterface
    {
        if ($this->config->isLangFuseEnabled()) {
            return new LangFuseTracer($this->config);
        }

        return new LangSmithTracer($this->config);
    }

    /**
     * @param array<string, mixed>      $requestMetadata    Non-PHI session metadata for tracing
     * @param list<array<string, mixed>> $conversationHistory Prior turns for multi-turn context
     * @return array<string, mixed>
     */
    public function processMessage(
        string $patientUuid,
        string $message,
        array $requestMetadata = [],
        bool $forceDeterministic = false,
        array $conversationHistory = [],
    ): array {
        $t0 = microtime(true);

        $environment = isset($requestMetadata['environment']) && is_string($requestMetadata['environment'])
            ? $requestMetadata['environment']
            : (getenv('APP_ENV') ?: 'development');

        $useCase = UseCaseClassifier::classify($message);
        $tags = [
            'use_case:' . $useCase,
            'env:' . $environment,
        ];

        $parentRunId = $this->tracer->startRun(
            'copilot_request',
            RunType::Chain,
            [
                'message_length' => strlen($message),
                'history_turns'  => count($conversationHistory),
                'use_case'       => $useCase,
            ],
            $requestMetadata,
            null,
            $tags,
        );

        // ── Refusal classifier ─────────────────────────────────────────────
        // Block out-of-scope and garbage queries *before* fetching any patient data.
        // Refusals bypass verification entirely — there are no clinical claims to check.
        if (!$forceDeterministic && $this->refusalClassifier->isOutOfScope($message)) {
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            $this->tracer->endRun($parentRunId, [
                'outcome'    => 'refused_out_of_scope',
                'use_case'   => $useCase,
                'latency_ms' => $latencyMs,
            ]);
            return [
                'content'      => "I'm a Clinical Co-Pilot and can only help with questions about this patient's medical record — such as medications, lab results, diagnoses, vital signs, or visit history. Please ask a clinical question.",
                'citations'    => [],
                'tool_results' => [],
                'tool_calls'   => [],
                'verification' => [
                    'status'          => 'passed',
                    'claims_verified' => 0,
                    'claims_flagged'  => 0,
                ],
                'metadata'     => [
                    'model'      => 'refusal',
                    'tool_count' => 0,
                    'latency_ms' => $latencyMs,
                ],
            ];
        }

        try {
            // ── LLM path: true agentic tool-use loop ──────────────────────
            // The LLM decides which tools to call; all clinical tools are LLM-callable.
            if (!$forceDeterministic && $this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
                $llmResult = $this->processWithLlm($patientUuid, $message, $t0, $parentRunId, $conversationHistory);
                if ($llmResult !== null) {
                    return $llmResult;
                }
            }

            // ── Deterministic fallback ─────────────────────────────────────
            // Drug interaction queries get a dedicated handler; everything else is
            // handled by the keyword-based tool selector.
            $interactionDrug = self::parseInteractionQuery($message);
            if ($interactionDrug !== null) {
                return $this->processInteractionQuery($patientUuid, $interactionDrug, $t0, $parentRunId);
            }

            return $this->processDeterministic($patientUuid, $message, $t0, $parentRunId);
        } catch (\Throwable $e) {
            $this->tracer->endRun($parentRunId, ['error' => $e::class]);
            throw $e;
        }
    }

    // =========================================================================
    // Agentic LLM path
    // =========================================================================

    /**
     * Full agentic tool-use loop: the LLM is given specs for every permitted
     * clinical tool and decides which to call based on the user's query.
     * Conversation history is prepended so follow-up questions carry context.
     *
     * @param list<array<string, mixed>> $conversationHistory
     * @return array<string, mixed>|null  null → fall back to deterministic path
     */
    private function processWithLlm(
        string $patientUuid,
        string $message,
        float $t0,
        string $parentRunId,
        array $conversationHistory = [],
    ): ?array {
        $tools = $this->toolSpecRegistry->buildPermittedToolSpecs();
        if ($tools === []) {
            // No tools permitted for this user — fall back to deterministic
            return null;
        }

        // Build message list: trimmed prior turns + current user message
        $messages   = $this->buildMessageHistory($conversationHistory);
        $messages[] = ['role' => 'user', 'content' => $message];
        $system     = $this->buildSystemPrompt();

        /** @var array<string, array<string, mixed>> $allToolResults */
        $allToolResults = [];
        /** @var list<array<string, mixed>> $allToolCallRecords */
        $allToolCallRecords   = [];
        $finalContentBlocks   = [];
        $maxIterations        = $this->config->getMaxToolIterations();
        // Focused queries (single topic, keyword-matched) use Haiku — they are
        // simple data-presentation tasks and Haiku is ~3-5x faster than Sonnet.
        // Broad queries (briefings, summaries, unknown intent) use Sonnet for
        // stronger multi-step reasoning across many tools.
        $modelName            = $this->isFocusedQuery($message)
            ? $this->config->getAnthropicFocusedModel()
            : $this->config->getAnthropicModel();
        $totalInputTokens     = 0;
        $totalOutputTokens    = 0;

        for ($iteration = 1; $iteration <= $maxIterations; $iteration++) {
            $llmRunId = $this->tracer->startRun(
                'llm_inference',
                RunType::Llm,
                [
                    'iteration'       => $iteration,
                    'model'           => $modelName,
                    'message_count'   => count($messages),
                    'tools_available' => count($tools),
                ],
                ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'],
                $parentRunId !== '' ? $parentRunId : null,
            );

            $r = $this->anthropicClient->createMessage($system, $messages, $tools);

            $usageMetadata = isset($r['usage']) && is_array($r['usage']) ? [
                'input_tokens'  => $r['usage']['input_tokens'] ?? 0,
                'output_tokens' => $r['usage']['output_tokens'] ?? 0,
                'total_tokens'  => ($r['usage']['input_tokens'] ?? 0) + ($r['usage']['output_tokens'] ?? 0),
            ] : null;

            if ($usageMetadata !== null) {
                $totalInputTokens  += (int) $usageMetadata['input_tokens'];
                $totalOutputTokens += (int) $usageMetadata['output_tokens'];
            }

            $llmExtraMeta = ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'];

            if (isset($r['error'])) {
                $this->logger->warning('LLM call failed, falling back to deterministic', [
                    'iteration' => $iteration,
                    'error' => $r['error'],
                ]);
                $this->tracer->endRun($llmRunId, ['error' => $r['error']], $usageMetadata, $llmExtraMeta);
                return null; // Fall back to deterministic
            }

            /** @var list<array<string, mixed>> $contentBlocks */
            $contentBlocks = $r['content'] ?? [];
            $stopReason    = (string) ($r['stop_reason'] ?? 'end_turn');

            $this->tracer->endRun($llmRunId, [
                'stop_reason'    => $stopReason,
                'iteration'      => $iteration,
                'content_blocks' => count($contentBlocks),
            ], $usageMetadata, $llmExtraMeta);

            // Collect any tool_use blocks from this response
            /** @var list<array<string, mixed>> $toolUseBlocks */
            $toolUseBlocks = array_values(array_filter(
                $contentBlocks,
                static fn (array $b): bool => ($b['type'] ?? '') === 'tool_use',
            ));

            // If no tools requested or the model is done → capture response and exit
            if ($toolUseBlocks === [] || $stopReason !== 'tool_use') {
                $finalContentBlocks = $contentBlocks;
                break;
            }

            // ── Execute every tool the LLM requested in this iteration ─────
            $toolResultContent = [];
            foreach ($toolUseBlocks as $block) {
                $toolUseId = (string) ($block['id'] ?? '');
                $toolName  = (string) ($block['name'] ?? '');
                /** @var array<string, mixed> $input */
                $input = is_array($block['input'] ?? null) ? $block['input'] : [];

                if ($toolUseId === '' || $toolName === '') {
                    continue;
                }

                $allToolCallRecords[] = [
                    'id'        => $toolUseId,
                    'name'      => $toolName,
                    'input'     => $input,
                    'source'    => 'llm_tool_call',
                    'iteration' => $iteration,
                ];

                $toolRunId = $this->tracer->startRun(
                    'patient_data_fetch',
                    RunType::Tool,
                    ['tool_name' => $toolName, 'iteration' => $iteration],
                    [],
                    $parentRunId !== '' ? $parentRunId : null,
                );

                $result = $this->executeToolByName($patientUuid, $toolName, $input);
                $allToolResults[$toolName] = $result;

                $this->tracer->endRun($toolRunId, $this->sanitizeToolOutput($toolName, $result));

                $encoded = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $toolResultContent[] = [
                    'type'        => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content'     => $encoded !== false ? $encoded : '{}',
                ];
            }

            if ($toolResultContent === []) {
                $finalContentBlocks = $contentBlocks;
                break;
            }

            // Normalize tool_use input fields: the API requires `input` to be an
            // object ({}), but the LLM sometimes returns null or [] for no-parameter
            // tools. Sending these back in the next turn causes a 400 error.
            $normalizedBlocks = array_map(static function (array $block): array {
                if (($block['type'] ?? '') === 'tool_use' && !is_object($block['input'] ?? null) && (!is_array($block['input'] ?? null) || $block['input'] === [])) {
                    $block['input'] = new \stdClass();
                }
                return $block;
            }, $contentBlocks);

            // Append assistant's tool-use turn + our tool results for the next call
            $messages[] = ['role' => 'assistant', 'content' => $normalizedBlocks];
            $messages[] = ['role' => 'user',      'content' => $toolResultContent];

            // At max iterations, make one final call (without tools) to force a text answer
            if ($iteration === $maxIterations) {
                $finalRunId = $this->tracer->startRun(
                    'llm_inference_final',
                    RunType::Llm,
                    ['iteration' => 'final', 'model' => $modelName],
                    ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'],
                    $parentRunId !== '' ? $parentRunId : null,
                );

                $finalR     = $this->anthropicClient->createMessage($system, $messages, []);
                $finalUsage = isset($finalR['usage']) && is_array($finalR['usage']) ? [
                    'input_tokens'  => $finalR['usage']['input_tokens'] ?? 0,
                    'output_tokens' => $finalR['usage']['output_tokens'] ?? 0,
                    'total_tokens'  => ($finalR['usage']['input_tokens'] ?? 0) + ($finalR['usage']['output_tokens'] ?? 0),
                ] : null;

                if ($finalUsage !== null) {
                    $totalInputTokens  += (int) $finalUsage['input_tokens'];
                    $totalOutputTokens += (int) $finalUsage['output_tokens'];
                }

                $this->tracer->endRun($finalRunId, [
                    'stop_reason' => $finalR['stop_reason'] ?? 'unknown',
                ], $finalUsage, ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic']);

                $finalContentBlocks = isset($finalR['error']) ? [] : ($finalR['content'] ?? []);
            }
        }

        $text    = $this->extractTextBlocks($finalContentBlocks);
        $payload = [
            'content'      => $text !== '' ? $text : 'No response generated.',
            'citations'    => $this->buildCitations($allToolResults, $allToolCallRecords),
            'tool_results' => $allToolResults,
            'tool_calls'   => $allToolCallRecords,
        ];

        $verification = $this->runVerificationSpan($payload, $parentRunId);

        return $this->finalizeResponse(
            $payload,
            $verification,
            count($allToolResults),
            $modelName,
            $t0,
            $parentRunId,
            $totalInputTokens,
            $totalOutputTokens,
        );
    }

    // =========================================================================
    // Model selection
    // =========================================================================

    /**
     * Returns true when the query clearly targets a single clinical topic
     * (medications, labs, vitals, etc.) via keyword matching.
     *
     * Focused queries use Haiku — they are simple data-presentation tasks.
     * Broad queries (briefings, summaries, unknown intent) use Sonnet for
     * stronger multi-step reasoning across many tools.
     *
     * The LLM is still fully in charge of tool selection in both cases;
     * this only governs which model handles the conversation.
     */
    private function isFocusedQuery(string $message): bool
    {
        $n = strtolower($message);

        // Broad intents → Sonnet
        foreach (['brief', 'summary', 'overview'] as $term) {
            if (str_contains($n, $term)) {
                return false;
            }
        }

        // Any recognised clinical keyword → Haiku
        $focusedTerms = [
            // Labs
            'lab', 'a1c', 'result', 'blood test', 'panel', 'cbc', 'bmp', 'cmp',
            'lipid', 'cholesterol', 'glucose', 'creatinine', 'potassium', 'sodium',
            'hemoglobin', 'abnormal',
            // Medications & interactions
            'medication', 'prescription', 'drug', 'medicine', 'dose', 'dosage',
            'taking', 'rx', 'interaction', 'interact', 'safe to take',
            'safe to prescribe', 'can they take',
            // Vitals
            'vital', 'blood pressure', 'bp', 'weight', 'bmi', 'temperature',
            'pulse', 'heart rate', 'spo2', 'oxygen',
            // Other clinical topics
            'allerg', 'reaction',
            'problem', 'diagnosis', 'diagnoses', 'condition', 'disease',
            'visit', 'encounter', 'last time', 'seen in', 'appointment',
            'immuniz', 'vaccin', 'shot',
            'due', 'preventive', 'screening', 'overdue',
        ];

        foreach ($focusedTerms as $term) {
            if (str_contains($n, $term)) {
                return true;
            }
        }

        // No recognised keyword → ambiguous; let Sonnet reason broadly
        return false;
    }

    // =========================================================================
    // Tool execution
    // =========================================================================

    /**
     * Execute any LLM-requested tool, routing drug interactions to DrugInteractionService.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function executeToolByName(string $patientUuid, string $toolName, array $input): array
    {
        if ($toolName === 'check_drug_interactions') {
            return $this->executeInteractionTool($patientUuid, $input);
        }

        return $this->toolExecutor->executeOne($patientUuid, $toolName);
    }

    /**
     * Handle check_drug_interactions tool call from the LLM tool-use loop.
     *
     * @return array<string, mixed>
     */
    private function executeInteractionTool(string $patientUuid, mixed $input): array
    {
        $drugName = '';
        if (is_array($input) && isset($input['drug_name'])) {
            $drugName = (string) $input['drug_name'];
        } elseif (is_string($input)) {
            $drugName = $input;
        }

        if ($drugName === '') {
            return [
                'error'   => true,
                'message' => 'No drug name provided for interaction check.',
            ];
        }

        $service = new DrugInteractionService(
            anthropicClient: $this->anthropicClient,
            config: $this->config,
        );

        return $service->check($drugName, $patientUuid, forceLlm: true);
    }

    /**
     * @param list<array<string, mixed>> $conversationHistory
     * @return list<array{role: string, content: string}>
     */
    private function buildMessageHistory(array $conversationHistory): array
    {
        $formatted = [];
        foreach ($conversationHistory as $msg) {
            $role    = (string) ($msg['role'] ?? '');
            $content = (string) ($msg['content'] ?? '');
            if (in_array($role, ['user', 'assistant'], true) && $content !== '') {
                $formatted[] = ['role' => $role, 'content' => $content];
            }
        }

        // Limit to last 10 messages to avoid token overflow
        if (count($formatted) > 10) {
            $formatted = array_slice($formatted, -10);
        }

        return $formatted;
    }

    // =========================================================================
    // Deterministic fallback path (no LLM)
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    private function processDeterministic(string $patientUuid, string $message, float $t0, string $parentRunId): array
    {
        $toolNames = $this->pickTools($message);

        $toolRunId = $this->tracer->startRun(
            'patient_data_fetch',
            RunType::Tool,
            ['tool_count' => count($toolNames), 'tools' => $toolNames],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $toolResults = $this->toolExecutor->execute($patientUuid, $toolNames);

        $this->tracer->endRun($toolRunId, $this->sanitizeToolOutputBatch($toolNames, $toolResults));

        $content = $this->responseFormatter->buildContent($toolResults, $parentRunId);
        /** @var list<array<string, mixed>> $toolCalls */
        $toolCalls = [];
        $index     = 1;
        foreach ($toolNames as $name) {
            $toolCalls[] = [
                'id'     => 'det_' . $index,
                'name'   => $name,
                'source' => 'deterministic',
            ];
            $index++;
        }
        $payload = [
            'content'      => $content,
            'citations'    => $this->buildCitations($toolResults, $toolCalls),
            'tool_results' => $toolResults,
            'tool_calls'   => $toolCalls,
        ];
        $verification = $this->runVerificationSpan($payload, $parentRunId);

        return $this->finalizeResponse($payload, $verification, count($toolNames), 'deterministic', $t0, $parentRunId);
    }

    /**
     * @return list<string>
     */
    private function pickTools(string $message): array
    {
        $n = strtolower($message);

        // Full briefing
        if (str_contains($n, 'brief')) {
            return [
                'get_patient_demographics',
                'get_active_medications',
                'get_problem_list',
                'get_allergies',
                'get_recent_labs',
                'get_vital_signs',
                'get_encounter_history',
                'get_preventive_care_gaps',
            ];
        }

        // Visit / encounter questions
        if (str_contains($n, 'visit') || str_contains($n, 'encounter') || str_contains($n, 'last time') || str_contains($n, 'discuss') || str_contains($n, 'seen in')) {
            return ['get_encounter_history'];
        }

        // Medication questions
        if (str_contains($n, 'medication') || str_contains($n, 'prescription') || str_contains($n, 'drug') || str_contains($n, 'interaction')) {
            return ['get_active_medications'];
        }

        // Lab questions
        if (str_contains($n, 'lab') || str_contains($n, 'a1c') || str_contains($n, 'abnormal') || str_contains($n, 'result')) {
            return ['get_recent_labs'];
        }

        // Allergy questions
        if (str_contains($n, 'allerg')) {
            return ['get_allergies'];
        }

        // Vital signs
        if (str_contains($n, 'vital') || str_contains($n, 'blood pressure') || str_contains($n, 'bp') || str_contains($n, 'weight') || str_contains($n, 'bmi')) {
            return ['get_vital_signs'];
        }

        // Problem list
        if (str_contains($n, 'problem') || str_contains($n, 'diagnosis') || str_contains($n, 'condition')) {
            return ['get_problem_list'];
        }

        // Immunizations
        if (str_contains($n, 'immuniz') || str_contains($n, 'vaccin')) {
            return ['get_immunizations'];
        }

        // Preventive care
        if (str_contains($n, 'due') || str_contains($n, 'preventive') || str_contains($n, 'screening') || str_contains($n, 'overdue')) {
            return ['get_preventive_care_gaps'];
        }

        // Default fallback
        return [
            'get_patient_demographics',
            'get_active_medications',
            'get_recent_labs',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function processInteractionQuery(string $patientUuid, string $drugName, float $t0, string $parentRunId): array
    {
        if (!CopilotToolAcl::isAllowed('check_drug_interactions')) {
            $payload = [
                'content'      => 'Insufficient permission to check drug interactions.',
                'citations'    => [],
                'tool_results' => [],
                'tool_calls'   => [],
            ];
            $verification = $this->runVerificationSpan($payload, $parentRunId);
            return $this->finalizeResponse($payload, $verification, 0, 'interaction_check', $t0, $parentRunId);
        }

        $toolRunId = $this->tracer->startRun(
            'patient_data_fetch',
            RunType::Tool,
            ['tool_name' => 'check_drug_interactions'],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $service = new DrugInteractionService(
            anthropicClient: $this->anthropicClient,
            config: $this->config,
        );

        // forceLlm=true: use LLM pharmacology assessment whenever credentials
        // are present, even in the deterministic fallback path, since there
        // is no meaningful deterministic alternative for drug interactions.
        $result = $service->check($drugName, $patientUuid, forceLlm: true);

        $this->tracer->endRun($toolRunId, $this->sanitizeToolOutput('check_drug_interactions', $result));

        $content     = $this->responseFormatter->formatInteractionResult($result);
        $toolResults = ['check_drug_interactions' => $result];
        $toolCalls   = [[
            'id'     => 'ix_tool_01',
            'name'   => 'check_drug_interactions',
            'source' => 'interaction_check',
            'input'  => ['drug_name' => $drugName],
        ]];

        $payload = [
            'content'      => $content,
            'citations'    => $this->buildCitations($toolResults, $toolCalls),
            'tool_results' => $toolResults,
            'tool_calls'   => $toolCalls,
        ];

        $verification = $this->runVerificationSpan($payload, $parentRunId);

        return $this->finalizeResponse($payload, $verification, 1, 'interaction_check', $t0, $parentRunId);
    }

    /**
     * Extract a drug name from an interaction query, or null if not an interaction question.
     */
    private static function parseInteractionQuery(string $message): ?string
    {
        $patterns = [
            '/interactions?\s+with\s+(.+)/i',
            '/interact\s+with\s+(.+)/i',
            '/safe\s+to\s+(?:take|prescribe|give|add|start)\s+(.+)/i',
            '/can\s+(?:this\s+patient|they|he|she)\s+take\s+(.+)/i',
            '/check\s+(?:for\s+)?interactions?\s+(?:for|with)\s+(.+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message, $matches)) {
                $drug = trim($matches[1], " \t\n\r\0\x0B?.![]");
                if ($drug !== '' && strlen($drug) >= 2) {
                    return $drug;
                }
            }
        }

        return null;
    }

    // =========================================================================
    // Response assembly & verification
    // =========================================================================

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function finalizeResponse(
        array $payload,
        array $verification,
        int $toolCount,
        string $modelLabel,
        float $t0,
        string $parentRunId = '',
        int $totalInputTokens = 0,
        int $totalOutputTokens = 0,
    ): array {
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        $assemblyRunId = $this->tracer->startRun(
            'response_assembly',
            RunType::Chain,
            ['tool_count' => $toolCount, 'model' => $modelLabel],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        // ── Fail-closed: block PHI when verification fails ─────────────────
        // Unsupported or contradicted claims must be rejected, not shown with a warning.
        $verificationStatus = (string) ($verification['status'] ?? 'passed');
        if ($verificationStatus === 'failed') {
            $content    = '⚠ Verification failed — this response contained claims that could not be confirmed against the source data and has been blocked. Please review the patient chart directly.';
            $citations  = [];
            // Also clear tool results to prevent PHI leakage via the API response
            $payload['tool_results'] = [];
        } else {
            $content   = (string) ($verification['content'] ?? $payload['content']);
            $citations = $verification['citations'] ?? $payload['citations'];
        }

        $verificationSummary = [
            'status'          => $verificationStatus,
            'claims_verified' => $verification['claims_verified'] ?? 0,
            'claims_flagged'  => $verification['claims_flagged'] ?? 0,
        ];

        if (($verification['rules_violated'] ?? 0) > 0) {
            $verificationSummary['violations'] = $verification['violations'] ?? [];
        }

        $result = [
            'content'      => $content,
            'citations'    => $citations,
            'tool_results' => $payload['tool_results'] ?? [],
            'tool_calls'   => $payload['tool_calls'] ?? [],
            'verification' => $verificationSummary,
            'metadata'     => [
                'model'          => $modelLabel,
                'tool_count'     => $toolCount,
                'latency_ms'     => $latencyMs,
                'tokens_input'   => $totalInputTokens > 0 ? $totalInputTokens : null,
                'tokens_output'  => $totalOutputTokens > 0 ? $totalOutputTokens : null,
                'tokens_total'   => ($totalInputTokens + $totalOutputTokens) > 0 ? ($totalInputTokens + $totalOutputTokens) : null,
            ],
        ];

        $this->tracer->endRun($assemblyRunId, [
            'verification_status' => $verificationStatus,
            'content_length'      => strlen($content),
            'blocked_by_verify'   => $verificationStatus === 'failed',
        ]);

        $this->tracer->endRun($parentRunId, [
            'outcome'    => $verificationStatus === 'failed' ? 'blocked_by_verification' : 'success',
            'model'      => $modelLabel,
            'tool_count' => $toolCount,
            'latency_ms' => $latencyMs,
        ]);

        return $result;
    }

    private function buildSystemPrompt(): string
    {
        return <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. You have access to tools that read patient data directly from the electronic health record.

INSTRUCTIONS:
- Use tools to retrieve the patient data needed to answer the question. Only call tools that are relevant to the query.
- For a pre-visit briefing or comprehensive summary, call all relevant data tools.
- Never invent, guess, or extrapolate clinical facts. Only report what the tools return.
- Do not diagnose, prescribe, or make treatment decisions.
- If a query is not about this patient's clinical record, politely decline to answer.
- Keep answers concise and well-organised.

DATA PRESENTATION RULES:
- Present lab values, vitals, and findings factually. State the value and whether it falls outside the reference range (e.g. "Potassium: 6.7 mEq/L (H, ref 3.5–5.0)").
- Do NOT add urgency language such as "requires immediate attention", "critically elevated", "dangerously low", or similar phrases. The clinician determines urgency.
- Do NOT characterise trends with interpretive adjectives such as "concerning", "worrying", or "alarming". State the direction and magnitude of change only (e.g. "Creatinine has risen from 1.9 → 2.1 → 2.3 mg/dL over the past six months").
- Do NOT include a "Clinical Note" or "Assessment" section that renders a clinical opinion. If a summary is needed, limit it to objective facts drawn directly from the data.
TXT;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function extractTextBlocks(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && isset($block['text'])) {
                $parts[] = (string) $block['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * Wrap verification in a child span.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runVerificationSpan(array $payload, string $parentRunId): array
    {
        $verifyRunId = $this->tracer->startRun(
            'verification',
            RunType::Chain,
            ['content_length' => strlen((string) ($payload['content'] ?? ''))],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $verification = $this->verificationService->verify($payload);

        $this->tracer->endRun($verifyRunId, [
            'status'          => $verification['status'] ?? 'unknown',
            'claims_verified' => $verification['claims_verified'] ?? 0,
            'claims_flagged'  => $verification['claims_flagged'] ?? 0,
        ]);

        return $verification;
    }

    // =========================================================================
    // Citations & tracing helpers
    // =========================================================================

    /**
     * @param array<string, array<string, mixed>> $toolResults
     * @param list<array<string, mixed>>           $toolCallRecords
     * @return list<array<string, mixed>>
     */
    private function buildCitations(array $toolResults, array $toolCallRecords = []): array
    {
        $callIdMap = [];
        foreach ($toolCallRecords as $call) {
            if (!is_array($call)) {
                continue;
            }
            $name = (string) ($call['name'] ?? '');
            $id   = (string) ($call['id'] ?? '');
            if ($name !== '' && $id !== '') {
                $callIdMap[$name] = $id;
            }
        }

        $citations = [];
        $index     = 1;
        foreach ($toolResults as $toolName => $result) {
            $citations[] = [
                'id'   => $callIdMap[$toolName] ?? 'tool_' . $index,
                'tool' => $toolName,
                'data' => $result,
            ];
            $index++;
        }

        return $citations;
    }

    /**
     * Sanitize a single tool output for tracing (strip PHI — counts only).
     *
     * @param array<string, mixed> $output
     * @return array<string, mixed>
     */
    private function sanitizeToolOutput(string $toolName, array $output): array
    {
        if (isset($output['error'])) {
            return ['tool_name' => $toolName, 'status' => 'error'];
        }

        $entries     = $output['entries'] ?? null;
        $recordCount = is_array($entries) ? count($entries) : null;

        $sanitized = ['tool_name' => $toolName, 'status' => 'ok'];
        if ($recordCount !== null) {
            $sanitized['record_count'] = $recordCount;
        }

        return $sanitized;
    }

    /**
     * Sanitize a batch of tool outputs for tracing.
     *
     * @param list<string>                         $toolNames
     * @param array<string, array<string, mixed>>  $toolResults
     * @return array<string, mixed>
     */
    private function sanitizeToolOutputBatch(array $toolNames, array $toolResults): array
    {
        $summary = [];
        foreach ($toolNames as $name) {
            if (isset($toolResults[$name])) {
                $summary[$name] = $this->sanitizeToolOutput($name, $toolResults[$name]);
            } else {
                $summary[$name] = ['status' => 'missing'];
            }
        }

        return ['tools' => $summary, 'total' => count($toolNames)];
    }
}
