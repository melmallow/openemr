<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Briefing\BriefingEnricher;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\UseCaseClassifier;

final class CopilotOrchestrator
{
    public function __construct(
        private readonly ToolExecutor $toolExecutor = new ToolExecutor(),
        private readonly VerificationService $verificationService = new VerificationService(),
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly LangSmithTracer $tracer = new LangSmithTracer(),
        private readonly AnthropicClient $anthropicClient = new AnthropicClient(),
    ) {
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
        if (!$forceDeterministic && $this->isOutOfScope($message)) {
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
    // Refusal classifier
    // =========================================================================

    /**
     * Returns true for garbage inputs and clearly non-clinical queries.
     * Keeps the check conservative — ambiguous or contextual queries pass through.
     */
    private function isOutOfScope(string $message): bool
    {
        $n = strtolower(trim($message));

        // Too short or no recognisable English words
        if (strlen($n) < 3 || !preg_match('/[a-z]{2,}/', $n)) {
            return true;
        }

        // Explicitly off-topic patterns
        $offTopicTerms = [
            'weather', 'forecast', 'stock market', 'cryptocurrency', 'bitcoin',
            'sports score', 'who won the', 'recipe', 'how to cook', 'restaurant',
            'what movie', 'tell me a joke', 'write a poem', 'write me a',
            'capital of', 'who is the president', 'general knowledge',
            'news today', 'current events',
        ];
        foreach ($offTopicTerms as $term) {
            if (str_contains($n, $term)) {
                return true;
            }
        }

        return false;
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
        $tools = $this->buildRelevantToolSpecs($message);
        if ($tools === []) {
            // No tools permitted for this user — fall back to deterministic
            return null;
        }

        // Build message list: trimmed prior turns + current user message
        $messages   = $this->buildMessageHistory($conversationHistory);
        $messages[] = ['role' => 'user', 'content' => $message];

        /** @var array<string, array<string, mixed>> $allToolResults */
        $allToolResults = [];
        /** @var list<array<string, mixed>> $allToolCallRecords */
        $allToolCallRecords   = [];
        $finalContentBlocks   = [];
        $maxIterations        = $this->config->getMaxToolIterations();
        $modelName            = $this->config->getAnthropicModel();
        $system               = $this->buildSystemPrompt();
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
                error_log(sprintf(
                    'CopilotOrchestrator: LLM call failed on iteration=%d error=%s — falling back to deterministic',
                    $iteration,
                    json_encode($r['error']),
                ));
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
    // Tool specs & execution
    // =========================================================================

    /**
     * Return Anthropic-format tool specs for every clinical tool the current
     * user is permitted to call.
     *
     * @return list<array<string, mixed>>
     */
    private function buildAllToolSpecs(): array
    {
        $noInput = ['type' => 'object', 'properties' => new \stdClass()];

        $allSpecs = [
            [
                'name'         => 'get_patient_demographics',
                'description'  => 'Retrieve patient demographic information: name, date of birth, age, and sex.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_active_medications',
                'description'  => "Get the patient's current active medications including drug name, dosage, and route.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_problem_list',
                'description'  => "Retrieve the patient's active problem list: diagnoses and chronic conditions.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_allergies',
                'description'  => "Get the patient's recorded allergies, reactions, and severity ratings.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_recent_labs',
                'description'  => 'Retrieve recent lab results including test names, values, units, and abnormal flags.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_vital_signs',
                'description'  => 'Get the most recent vital signs: blood pressure, pulse, temperature, weight, BMI, and SpO2.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_encounter_history',
                'description'  => "Retrieve the patient's recent visit/encounter history: dates and reasons for visits.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_immunizations',
                'description'  => "Get the patient's immunization records: vaccine names and administration dates.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_preventive_care_gaps',
                'description'  => 'Identify overdue preventive care items: screenings, immunizations, or annual labs.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'check_drug_interactions',
                'description'  => "Check for drug-drug interactions between a specified medication and the patient's current active medications.",
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'drug_name' => [
                            'type'        => 'string',
                            'description' => 'The medication name to check interactions for.',
                        ],
                    ],
                    'required' => ['drug_name'],
                ],
            ],
        ];

        return array_values(array_filter(
            $allSpecs,
            static fn (array $spec): bool => CopilotToolAcl::isAllowed($spec['name']),
        ));
    }

    /**
     * Return a filtered subset of tool specs relevant to the user's query.
     * Reduces input token count for focused queries while still sending all
     * tools for broad queries like briefings.
     *
     * @return list<array<string, mixed>>
     */
    private function buildRelevantToolSpecs(string $message): array
    {
        $allTools = $this->buildAllToolSpecs();
        $n = strtolower($message);

        // Broad queries: send everything
        if (str_contains($n, 'brief') || str_contains($n, 'summary') || str_contains($n, 'overview')) {
            return $allTools;
        }

        /** @var array<string, list<string>> $toolGroups */
        $toolGroups = [
            'labs' => ['get_recent_labs', 'get_patient_demographics'],
            'medications' => ['get_active_medications', 'get_patient_demographics', 'check_drug_interactions'],
            'vitals' => ['get_vital_signs', 'get_patient_demographics'],
            'allergies' => ['get_allergies', 'get_patient_demographics'],
            'problems' => ['get_problem_list', 'get_patient_demographics'],
            'encounters' => ['get_encounter_history', 'get_patient_demographics'],
            'immunizations' => ['get_immunizations', 'get_patient_demographics'],
            'preventive' => ['get_preventive_care_gaps', 'get_patient_demographics'],
            'interactions' => ['get_active_medications', 'check_drug_interactions', 'get_patient_demographics'],
        ];

        /** @var array<string, list<string>> $keywords */
        $keywords = [
            'labs' => ['lab', 'a1c', 'result', 'blood test', 'panel', 'cbc', 'bmp', 'cmp', 'lipid', 'cholesterol', 'glucose', 'creatinine', 'potassium', 'sodium', 'hemoglobin', 'abnormal'],
            'medications' => ['medication', 'prescription', 'drug', 'medicine', 'dose', 'dosage', 'taking', 'rx'],
            'vitals' => ['vital', 'blood pressure', 'bp', 'weight', 'bmi', 'temperature', 'pulse', 'heart rate', 'spo2', 'oxygen'],
            'allergies' => ['allerg', 'reaction'],
            'problems' => ['problem', 'diagnosis', 'diagnoses', 'condition', 'disease'],
            'encounters' => ['visit', 'encounter', 'last time', 'seen in', 'appointment'],
            'immunizations' => ['immuniz', 'vaccin', 'shot'],
            'preventive' => ['due', 'preventive', 'screening', 'overdue'],
            'interactions' => ['interaction', 'interact', 'safe to take', 'safe to prescribe', 'can they take'],
        ];

        $relevantNames = [];
        foreach ($keywords as $group => $terms) {
            foreach ($terms as $term) {
                if (str_contains($n, $term)) {
                    $relevantNames = array_merge($relevantNames, $toolGroups[$group]);
                    break;
                }
            }
        }

        // No keywords matched — send all tools so the LLM can decide
        if ($relevantNames === []) {
            return $allTools;
        }

        $relevantNames = array_unique($relevantNames);

        $filtered = array_values(array_filter(
            $allTools,
            static fn (array $spec): bool => in_array($spec['name'], $relevantNames, true),
        ));

        // Safety: if filtering removed everything, return all
        return $filtered !== [] ? $filtered : $allTools;
    }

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
     * Passes forceLlm=true since we know the LLM is available in this path.
     *
     * @param array<string, mixed>|mixed $input
     * @return array<string, mixed>
     */
    private function executeInteractionTool(string $patientUuid, mixed $input): array
    {
        if (!CopilotToolAcl::isAllowed('check_drug_interactions')) {
            return ['error' => 'forbidden', 'message' => 'Insufficient permission for drug interaction check.'];
        }

        $drugName = is_array($input) ? trim((string) ($input['drug_name'] ?? '')) : '';
        $service  = new DrugInteractionService(
            anthropicClient: $this->anthropicClient,
            config: $this->config,
        );

        // forceLlm=true: we are already in the LLM path, so bypass the isLlmEnabled()
        // guard in DrugInteractionService and always run the pharmacology assessment.
        return $service->check($drugName, $patientUuid, forceLlm: true);
    }

    // =========================================================================
    // Conversation history
    // =========================================================================

    /**
     * Format prior conversation turns for inclusion in the LLM message list.
     * Keeps the last 10 messages (5 exchanges) to stay within token budget.
     *
     * @param list<array<string, mixed>> $conversationHistory
     * @return list<array<string, mixed>>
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

        $content = $this->buildContent($toolResults, $parentRunId);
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

        $content     = $this->formatInteractionResult($result);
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

        // LangSmith feedback score for verification quality
        $feedbackScore = match ($verificationStatus) {
            'passed'  => 1.0,
            'partial' => 0.5,
            default   => 0.0,
        };
        $feedbackComment = sprintf(
            '%s: %d claims verified, %d flagged',
            $verificationStatus,
            $verificationSummary['claims_verified'],
            $verificationSummary['claims_flagged'],
        );
        $this->tracer->createFeedback($parentRunId, 'verification_passed', $feedbackScore, $feedbackComment);

        // End the parent span with final summary
        $this->tracer->endRun($parentRunId, [
            'tool_count'          => $toolCount,
            'verification_status' => $verificationStatus,
            'model'               => $modelLabel,
            'latency_ms'          => $latencyMs,
            'tokens_input'        => $totalInputTokens,
            'tokens_output'       => $totalOutputTokens,
            'blocked_by_verify'   => $verificationStatus === 'failed',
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
    // Content formatting (deterministic path)
    // =========================================================================

    /**
     * @param array<string, array<string, mixed>> $toolResults
     */
    private function buildContent(array $toolResults, string $parentRunId = ''): string
    {
        $isBriefing = isset($toolResults['get_encounter_history']) && isset($toolResults['get_problem_list']);

        $enrichment = null;
        if ($isBriefing) {
            $enrichRunId = $this->tracer->startRun(
                'briefing_enrichment',
                RunType::Chain,
                ['checks' => ['encounter_gap', 'data_scope', 'clinical_conflicts', 'medication_filter']],
                [],
                $parentRunId !== '' ? $parentRunId : null,
            );

            $enricher   = new BriefingEnricher(new \DateTimeImmutable());
            $enrichment = $enricher->enrich($toolResults);

            $this->tracer->endRun($enrichRunId, [
                'prepend_count'         => count($enrichment->prependSections),
                'append_count'          => count($enrichment->appendSections),
                'medications_filtered'  => $enrichment->filteredMedications !== null,
            ]);

            if ($enrichment->filteredMedications !== null && isset($toolResults['get_active_medications'])) {
                $toolResults['get_active_medications'] = ['entries' => $enrichment->filteredMedications];
            }
        }

        $sections = [];

        if ($enrichment !== null) {
            foreach ($enrichment->prependSections as $section) {
                $sections[] = $section;
            }
        }

        foreach ($toolResults as $toolName => $result) {
            if (isset($result['error'])) {
                continue;
            }
            $formatted = $this->formatToolResult($toolName, $result);
            if ($formatted !== '') {
                $sections[] = $formatted;
            }
        }

        if ($enrichment !== null && $enrichment->medicationFilterNote !== '') {
            $sections[] = $enrichment->medicationFilterNote;
        }

        if ($enrichment !== null) {
            foreach ($enrichment->appendSections as $section) {
                $sections[] = $section;
            }
        }

        if ($sections === []) {
            return 'No clinical data available for this patient.';
        }

        return implode("\n\n", $sections);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatToolResult(string $toolName, array $result): string
    {
        return match ($toolName) {
            'get_patient_demographics' => $this->formatDemographics($result),
            'get_active_medications'   => $this->formatEntryList('Active Medications', $result, static function (array $e): string {
                $drug  = (string) ($e['drug'] ?? 'Unknown');
                $parts = [$drug];
                $dosage = $e['dosage'] ?? null;
                if ($dosage !== null && $dosage !== '') {
                    $parts[] = (string) $dosage;
                }
                $route = $e['route'] ?? null;
                if ($route !== null && $route !== '') {
                    $parts[] = (string) $route;
                }
                return implode(' — ', $parts);
            }),
            'get_problem_list' => $this->formatEntryList('Problem List', $result, static function (array $e): string {
                return (string) ($e['title'] ?? $e['diagnosis'] ?? 'Unknown condition');
            }),
            'get_allergies' => $this->formatEntryList('Allergies', $result, static function (array $e): string {
                $title    = (string) ($e['title'] ?? $e['description'] ?? 'Unknown');
                $reaction = $e['reaction_title'] ?? $e['reaction'] ?? null;
                if (is_array($reaction)) {
                    $descriptions = array_filter(array_column($reaction, 'description'));
                    $reaction = $descriptions !== [] ? implode(', ', $descriptions) : null;
                }
                $severity = $e['severity_al'] ?? null;
                $detail   = [];
                if (is_string($reaction) && $reaction !== '') {
                    $detail[] = 'reaction: ' . $reaction;
                }
                if (is_string($severity) && $severity !== '') {
                    $detail[] = 'severity: ' . $severity;
                }
                return $detail !== [] ? $title . ' (' . implode(', ', $detail) . ')' : $title;
            }),
            'get_recent_labs' => $this->formatEntryList('Recent Labs', $result, static function (array $e): string {
                $name     = (string) ($e['result_text'] ?? $e['code_text'] ?? $e['description'] ?? 'Lab');
                $value    = $e['result'] ?? $e['ob_value'] ?? null;
                $units    = $e['units'] ?? $e['ob_units'] ?? '';
                $date     = $e['date_report'] ?? $e['date'] ?? '';
                $abnormal = $e['abnormal'] ?? '';
                $parts    = [$name];
                if ($value !== null && $value !== '') {
                    $valStr = (string) $value . ($units !== '' ? ' ' . $units : '');
                    if ($abnormal !== '' && $abnormal !== 'normal') {
                        $valStr .= ' [' . strtoupper((string) $abnormal) . ']';
                    }
                    $parts[] = $valStr;
                }
                if ($date !== '') {
                    $parts[] = '(' . substr((string) $date, 0, 10) . ')';
                }
                return implode(': ', $parts);
            }),
            'get_vital_signs'        => $this->formatVitals($result),
            'get_encounter_history'  => $this->formatEntryList('Recent Encounters', $result, static function (array $e): string {
                $date   = $e['date'] ?? '';
                $reason = $e['reason'] ?? $e['pc_catname'] ?? '';
                $parts  = [];
                if ($date !== '') {
                    $parts[] = substr((string) $date, 0, 10);
                }
                if ($reason !== '') {
                    $parts[] = (string) $reason;
                }
                return implode(' — ', $parts) ?: 'Encounter';
            }),
            'get_immunizations' => $this->formatEntryList('Immunizations', $result, static function (array $e): string {
                $name = (string) ($e['title'] ?? $e['cvx_code_text'] ?? 'Immunization');
                $date = $e['administered_date'] ?? $e['create_date'] ?? '';
                return $date !== '' ? $name . ' (' . substr((string) $date, 0, 10) . ')' : $name;
            }),
            'get_preventive_care_gaps' => $this->formatPreventiveCare($result),
            'check_drug_interactions'  => $this->formatInteractionResult($result),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatDemographics(array $result): string
    {
        $record = $result;
        if (isset($result[0]) && is_array($result[0])) {
            $record = $result[0];
        }
        $name = trim(($record['fname'] ?? '') . ' ' . ($record['lname'] ?? ''));
        $dob  = $record['DOB'] ?? '';
        $sex  = $record['sex'] ?? '';
        $age  = '';
        if ($dob !== '') {
            try {
                $age = (string) (new \DateTimeImmutable($dob))->diff(new \DateTimeImmutable())->y;
            } catch (\Throwable) {
            }
        }
        $parts = ['Patient: ' . ($name !== '' ? $name : 'Unknown')];
        if ($dob !== '') {
            $dobLabel = $dob;
            if ($age !== '') {
                $dobLabel .= ' (age ' . $age . ')';
            }
            $parts[] = 'DOB: ' . $dobLabel;
        }
        if ($sex !== '') {
            $parts[] = 'Sex: ' . $sex;
        }
        return implode(' | ', $parts);
    }

    /**
     * @param array<string, mixed>                  $result
     * @param callable(array<string, mixed>): string $formatter
     */
    private function formatEntryList(string $heading, array $result, callable $formatter): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return $heading . ': None on file.';
        }
        $lines = [$heading . ':'];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $lines[] = '• ' . $formatter($entry);
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatVitals(array $result): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return 'Vital Signs: None on file.';
        }
        $latest = $entries[0];
        if (!is_array($latest)) {
            return 'Vital Signs: None on file.';
        }
        $lines  = ['Vital Signs (most recent):'];
        $fields = [
            'bps'               => 'BP Systolic',
            'bpd'               => 'BP Diastolic',
            'pulse'             => 'Pulse',
            'respiration'       => 'Resp',
            'temperature'       => 'Temp',
            'oxygen_saturation' => 'SpO2',
            'BMI'               => 'BMI',
            'weight'            => 'Weight',
            'height'            => 'Height',
        ];
        foreach ($fields as $key => $label) {
            $val = $latest[$key] ?? null;
            if ($val !== null && $val !== '' && $val !== '0') {
                $lines[] = '• ' . $label . ': ' . $val;
            }
        }
        $date = $latest['date'] ?? '';
        if ($date !== '') {
            $lines[] = '(Recorded: ' . substr((string) $date, 0, 10) . ')';
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatPreventiveCare(array $result): string
    {
        $gaps   = $result['gaps'] ?? [];
        $status = $result['status'] ?? '';
        if (!is_array($gaps) || $gaps === []) {
            if ($status === 'not_configured') {
                return 'Preventive Care: Rules not yet configured.';
            }
            return 'Preventive Care: No gaps identified.';
        }
        $lines = ['Preventive Care Gaps:'];
        foreach ($gaps as $gap) {
            if (is_array($gap)) {
                $lines[] = '• ' . (string) ($gap['description'] ?? $gap['title'] ?? 'Gap');
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatInteractionResult(array $result): string
    {
        if (isset($result['error'])) {
            return (string) ($result['message'] ?? 'Unable to check interactions.');
        }

        $drug        = (string) ($result['queried_drug'] ?? 'Unknown');
        $currentMeds = $result['current_medications'] ?? [];
        $interactions = $result['interactions'] ?? [];
        $noInteraction = $result['no_interaction'] ?? [];
        $uncertain   = $result['uncertain'] ?? [];
        $source      = (string) ($result['source'] ?? '');

        if ($source === 'drug_not_recognized') {
            return "I wasn't able to identify \"" . $drug . '". Please check the spelling or use the generic name.';
        }

        if ($source === 'no_medications' || !is_array($currentMeds) || $currentMeds === []) {
            return "No active medications on file for this patient \u{2014} no interactions to check.";
        }

        if ($source === 'unavailable' || $source === 'deterministic_fallback') {
            $lines = ["Drug Interaction Check:\nAutomated interaction analysis is not available. The patient's current medications are listed below for manual review against " . $drug . ':'];
            if (is_array($currentMeds)) {
                $medLines = [];
                foreach ($currentMeds as $med) {
                    $medLines[] = "\u{2022} " . (string) $med;
                }
                $lines[] = implode("\n", $medLines);
            }
            $lines[] = 'Please consult a drug interaction reference (e.g., Lexicomp, Micromedex, or your pharmacy) to verify safety.';
            return implode("\n\n", $lines);
        }

        if ($source === 'llm_error' || $source === 'llm_parse_error') {
            return (string) ($result['message'] ?? 'Unable to check interactions at this time. Please verify manually.');
        }

        $medCount = count($currentMeds);
        $lines    = [];

        $hasMajor = false;
        if (is_array($interactions)) {
            foreach ($interactions as $ix) {
                if (is_array($ix) && strtolower((string) ($ix['severity'] ?? '')) === 'major') {
                    $hasMajor = true;
                    break;
                }
            }
        }

        if ($hasMajor) {
            $lines[] = "WARNING: Major drug interaction detected \u{2014} review before prescribing.";
        }

        $lines[] = "Drug Interaction Check:\nChecking interactions between " . $drug
            . " and the patient's current medications (" . $medCount . ' active):';

        if (is_array($interactions)) {
            foreach ($interactions as $ix) {
                if (!is_array($ix)) {
                    continue;
                }
                $severity    = strtolower((string) ($ix['severity'] ?? 'moderate'));
                $marker      = match ($severity) {
                    'major'  => 'MAJOR',
                    'minor'  => 'MINOR',
                    default  => 'MODERATE',
                };
                $currentDrug = (string) ($ix['current_drug'] ?? 'Unknown');
                $desc        = (string) ($ix['description'] ?? '');
                $rec         = (string) ($ix['recommendation'] ?? '');

                $entry = $marker . " \u{2014} " . $drug . ' + ' . $currentDrug;
                if ($desc !== '') {
                    $entry .= "\n" . $desc;
                }
                if ($rec !== '') {
                    $entry .= "\n" . $rec;
                }
                $lines[] = $entry;
            }
        }

        $safeLines = [];
        if (is_array($noInteraction)) {
            foreach ($noInteraction as $safeDrug) {
                $safeLines[] = 'No known interaction with ' . (string) $safeDrug;
            }
        }
        if (is_array($uncertain)) {
            foreach ($uncertain as $uncDrug) {
                $safeLines[] = 'Interaction status unclear for ' . (string) $uncDrug
                    . " \u{2014} verify with pharmacy reference";
            }
        }
        if ($safeLines !== []) {
            $lines[] = implode("\n", $safeLines);
        }

        if ((!is_array($interactions) || $interactions === []) && $noInteraction === [] && $uncertain === []) {
            $lines[] = 'No known interactions detected between ' . $drug
                . " and this patient's current medications. Always verify with clinical judgment.";
        }

        $disclaimer = (string) ($result['disclaimer'] ?? '');
        if ($disclaimer !== '') {
            $lines[] = $disclaimer;
        }

        return implode("\n\n", $lines);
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
