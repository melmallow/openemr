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
     * @param array<string, mixed> $requestMetadata Non-PHI session metadata for tracing
     * @return array<string, mixed>
     */
    public function processMessage(string $patientUuid, string $message, array $requestMetadata = [], bool $forceDeterministic = false): array
    {
        $t0 = microtime(true);

        $environment = isset($requestMetadata['environment']) && is_string($requestMetadata['environment'])
            ? $requestMetadata['environment']
            : (getenv('APP_ENV') ?: 'development');

        $tags = [
            'use_case:' . UseCaseClassifier::classify($message),
            'env:' . $environment,
        ];

        $parentRunId = $this->tracer->startRun(
            'copilot_request',
            RunType::Chain,
            ['message_length' => strlen($message)],
            $requestMetadata,
            null,
            $tags,
        );

        try {
            $interactionDrug = self::parseInteractionQuery($message);
            if (!$forceDeterministic && $interactionDrug !== null) {
                return $this->processInteractionQuery($patientUuid, $interactionDrug, $t0, $parentRunId);
            }

            if (!$forceDeterministic && $this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
                $llmResult = $this->processWithLlm($patientUuid, $message, $t0, $parentRunId);
                if ($llmResult !== null) {
                    return $llmResult;
                }
            }

            return $this->processDeterministic($patientUuid, $message, $t0, $parentRunId);
        } catch (\Throwable $e) {
            $this->tracer->endRun($parentRunId, ['error' => $e::class]);
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null null => fall back to deterministic path
     */
    /**
     * Pre-fetch relevant patient data and send it as context in a single LLM
     * call, eliminating the tool-use round-trip. The check_drug_interactions
     * tool is still offered since it requires a dynamic drug_name input that
     * only the LLM can determine from the user's free-text message.
     *
     * @return array<string, mixed>|null null => fall back to deterministic path
     */
    private function processWithLlm(string $patientUuid, string $message, float $t0, string $parentRunId): ?array
    {
        // --- Phase 1: pre-fetch patient data (fast DB queries) ----------
        $toolNames = $this->pickTools($message);

        $prefetchRunId = $this->tracer->startRun(
            'patient_data_prefetch',
            RunType::Tool,
            ['tool_count' => count($toolNames), 'tools' => $toolNames],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $prefetchedResults = $this->toolExecutor->execute($patientUuid, $toolNames);

        $this->tracer->endRun($prefetchRunId, $this->sanitizeToolOutputBatch($toolNames, $prefetchedResults));

        // Build a concise context block from the pre-fetched data
        $contextLines = [];
        foreach ($prefetchedResults as $toolName => $result) {
            if (isset($result['error'])) {
                continue;
            }
            $formatted = $this->formatToolResult($toolName, $result);
            if ($formatted !== '') {
                $contextLines[] = $formatted;
            }
        }
        $context = implode("\n\n", $contextLines);

        // Build tool call records for citations
        /** @var list<array<string, mixed>> $allToolCallRecords */
        $allToolCallRecords = [];
        $index = 1;
        foreach ($toolNames as $name) {
            if (isset($prefetchedResults[$name])) {
                $allToolCallRecords[] = [
                    'id' => 'pf_' . $index,
                    'name' => $name,
                    'source' => 'prefetch',
                ];
            }
            $index++;
        }

        // --- Phase 2: single LLM call with context ----------------------
        $system = $this->buildSystemPrompt() . "\n\n"
            . "The following patient data has already been retrieved. Use it to answer the user's question.\n"
            . "Do not request data that is already provided below.\n\n"
            . $context;

        // Only offer check_drug_interactions as a tool (needs dynamic input)
        $interactionTool = $this->interactionToolSpec();
        $tools = $interactionTool !== null ? [$interactionTool] : [];

        $messages = [
            [
                'role' => 'user',
                'content' => $message,
            ],
        ];

        $modelName = $this->config->getAnthropicModel();
        $llmRunId = $this->tracer->startRun(
            'llm_inference',
            RunType::Llm,
            ['iteration' => 1, 'model' => $modelName, 'prefetched_tools' => count($toolNames)],
            ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $r = $this->anthropicClient->createMessage($system, $messages, $tools);

        $usageMetadata = isset($r['usage']) && is_array($r['usage']) ? [
            'input_tokens' => $r['usage']['input_tokens'] ?? 0,
            'output_tokens' => $r['usage']['output_tokens'] ?? 0,
            'total_tokens' => ($r['usage']['input_tokens'] ?? 0) + ($r['usage']['output_tokens'] ?? 0),
        ] : null;

        $llmExtraMeta = ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'];

        if (isset($r['error'])) {
            $this->tracer->endRun($llmRunId, ['error' => $r['error']], $usageMetadata, $llmExtraMeta);
            return null;
        }

        $this->tracer->endRun($llmRunId, [
            'stop_reason' => $r['stop_reason'] ?? 'unknown',
            'content_blocks' => count($r['content'] ?? []),
        ], $usageMetadata, $llmExtraMeta);

        /** @var list<array<string, mixed>> $contentBlocks */
        $contentBlocks = $r['content'] ?? [];

        // Handle a possible check_drug_interactions tool call (single extra round-trip only for interactions)
        if ($this->contentBlocksHaveToolUse($contentBlocks)) {
            $interactionResult = $this->handleInteractionToolUse($contentBlocks, $patientUuid, $prefetchedResults, $allToolCallRecords, $parentRunId);
            if ($interactionResult !== null) {
                [$prefetchedResults, $allToolCallRecords, $contentBlocks] = $interactionResult;
            }
        }

        $text = $this->extractTextBlocks($contentBlocks);
        $payload = [
            'content' => $text !== '' ? $text : 'No response generated.',
            'citations' => $this->buildCitations($prefetchedResults, $allToolCallRecords),
            'tool_results' => $prefetchedResults,
            'tool_calls' => $allToolCallRecords,
        ];
        $verification = $this->runVerificationSpan($payload, $parentRunId);

        return $this->finalizeResponse($payload, $verification, count($prefetchedResults), $this->config->getAnthropicModel(), $t0, $parentRunId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function interactionToolSpec(): ?array
    {
        if (!CopilotToolAcl::isAllowed('check_drug_interactions')) {
            return null;
        }

        return [
            'name' => 'check_drug_interactions',
            'description' => 'Check for drug-drug interactions between a specified medication and the patient\'s current active medications.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'drug_name' => [
                        'type' => 'string',
                        'description' => 'The medication name to check interactions for.',
                    ],
                ],
                'required' => ['drug_name'],
            ],
        ];
    }

    /**
     * Handle check_drug_interactions tool calls from the LLM response.
     * Executes the interaction check and makes one follow-up LLM call.
     *
     * @param list<array<string, mixed>> $contentBlocks
     * @param array<string, array<string, mixed>> $prefetchedResults
     * @param list<array<string, mixed>> $allToolCallRecords
     * @return array{array<string, array<string, mixed>>, list<array<string, mixed>>, list<array<string, mixed>>}|null
     */
    private function handleInteractionToolUse(
        array $contentBlocks,
        string $patientUuid,
        array $prefetchedResults,
        array $allToolCallRecords,
        string $parentRunId,
    ): ?array {
        $toolResultContent = [];
        foreach ($contentBlocks as $block) {
            if (($block['type'] ?? '') !== 'tool_use') {
                continue;
            }
            $toolUseId = (string) ($block['id'] ?? '');
            $toolName = (string) ($block['name'] ?? '');
            if ($toolUseId === '' || $toolName !== 'check_drug_interactions') {
                continue;
            }

            $allToolCallRecords[] = [
                'id' => $toolUseId,
                'name' => $toolName,
                'input' => $block['input'] ?? new \stdClass(),
            ];

            $toolRunId = $this->tracer->startRun(
                'patient_data_fetch',
                RunType::Tool,
                ['tool_name' => $toolName],
                [],
                $parentRunId !== '' ? $parentRunId : null,
            );

            $out = $this->executeInteractionTool($patientUuid, $block['input'] ?? []);
            $prefetchedResults[$toolName] = $out;

            $this->tracer->endRun($toolRunId, $this->sanitizeToolOutput($toolName, $out));

            $encoded = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $toolResultContent[] = [
                'type' => 'tool_result',
                'tool_use_id' => $toolUseId,
                'content' => $encoded !== false ? $encoded : '{}',
            ];
        }

        if ($toolResultContent === []) {
            return null;
        }

        // Follow-up call with tool results
        $system = $this->buildSystemPrompt();
        $followUpMessages = [
            ['role' => 'assistant', 'content' => $contentBlocks],
            ['role' => 'user', 'content' => $toolResultContent],
        ];

        $followUpModelName = $this->config->getAnthropicModel();
        $followUpRunId = $this->tracer->startRun(
            'llm_inference_followup',
            RunType::Llm,
            ['iteration' => 2, 'model' => $followUpModelName],
            ['ls_model_name' => $followUpModelName, 'ls_provider' => 'anthropic'],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $r = $this->anthropicClient->createMessage($system, $followUpMessages, []);

        $followUpUsage = isset($r['usage']) && is_array($r['usage']) ? [
            'input_tokens' => $r['usage']['input_tokens'] ?? 0,
            'output_tokens' => $r['usage']['output_tokens'] ?? 0,
            'total_tokens' => ($r['usage']['input_tokens'] ?? 0) + ($r['usage']['output_tokens'] ?? 0),
        ] : null;

        $followUpExtraMeta = ['ls_model_name' => $followUpModelName, 'ls_provider' => 'anthropic'];

        if (isset($r['error'])) {
            $this->tracer->endRun($followUpRunId, ['error' => $r['error']], $followUpUsage, $followUpExtraMeta);
            return null;
        }

        $this->tracer->endRun($followUpRunId, [
            'stop_reason' => $r['stop_reason'] ?? 'unknown',
            'content_blocks' => count($r['content'] ?? []),
        ], $followUpUsage, $followUpExtraMeta);

        return [$prefetchedResults, $allToolCallRecords, $r['content'] ?? []];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function contentBlocksHaveToolUse(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'tool_use') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function finalizeResponse(array $payload, array $verification, int $toolCount, string $modelLabel, float $t0, string $parentRunId = ''): array
    {
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        $assemblyRunId = $this->tracer->startRun(
            'response_assembly',
            RunType::Chain,
            ['tool_count' => $toolCount, 'model' => $modelLabel],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        // Use content from verification (may contain [UNVERIFIED: ...] markers)
        $content = (string) ($verification['content'] ?? $payload['content']);
        // Use citations from verification layer (claim-level attribution)
        $citations = $verification['citations'] ?? $payload['citations'];

        $verificationSummary = [
            'status' => $verification['status'] ?? 'passed',
            'claims_verified' => $verification['claims_verified'] ?? 0,
            'claims_flagged' => $verification['claims_flagged'] ?? 0,
        ];

        if (($verification['rules_violated'] ?? 0) > 0) {
            $verificationSummary['violations'] = $verification['violations'] ?? [];
        }

        $result = [
            'content' => $content,
            'citations' => $citations,
            'tool_results' => $payload['tool_results'] ?? [],
            'tool_calls' => $payload['tool_calls'] ?? [],
            'verification' => $verificationSummary,
            'metadata' => [
                'model' => $modelLabel,
                'tool_count' => $toolCount,
                'latency_ms' => $latencyMs,
            ],
        ];

        $this->tracer->endRun($assemblyRunId, [
            'verification_status' => $verificationSummary['status'],
            'content_length' => strlen($content),
        ]);

        // Log verification result as LangSmith feedback score
        $verificationStatus = $verificationSummary['status'];
        $feedbackScore = match ($verificationStatus) {
            'passed' => 1.0,
            'partial' => 0.5,
            default => 0.0,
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
            'tool_count' => $toolCount,
            'verification_status' => $verificationStatus,
            'model' => $modelLabel,
            'latency_ms' => $latencyMs,
        ]);

        return $result;
    }

    private function buildSystemPrompt(): string
    {
        return <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. Use tools to read patient data only; never invent clinical facts.
If a tool is unavailable, say so briefly. Do not diagnose or prescribe. Keep answers concise and actionable.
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
        $index = 1;
        foreach ($toolNames as $name) {
            $toolCalls[] = [
                'id' => 'det_' . $index,
                'name' => $name,
                'source' => 'deterministic',
            ];
            $index++;
        }
        $payload = [
            'content' => $content,
            'citations' => $this->buildCitations($toolResults, $toolCalls),
            'tool_results' => $toolResults,
            'tool_calls' => $toolCalls,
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
     * @param array<string, array<string, mixed>> $toolResults
     */
    private function buildContent(array $toolResults, string $parentRunId = ''): string
    {
        $isBriefing = isset($toolResults['get_encounter_history']) && isset($toolResults['get_problem_list']);

        // Apply briefing enrichments (edge cases) when we have enough tool data
        $enrichment = null;
        if ($isBriefing) {
            $enrichRunId = $this->tracer->startRun(
                'briefing_enrichment',
                RunType::Chain,
                ['checks' => ['encounter_gap', 'data_scope', 'clinical_conflicts', 'medication_filter']],
                [],
                $parentRunId !== '' ? $parentRunId : null,
            );

            $enricher = new BriefingEnricher(new \DateTimeImmutable());
            $enrichment = $enricher->enrich($toolResults);

            $this->tracer->endRun($enrichRunId, [
                'prepend_count' => count($enrichment->prependSections),
                'append_count' => count($enrichment->appendSections),
                'medications_filtered' => $enrichment->filteredMedications !== null,
            ]);

            // Replace medication entries with filtered subset if applicable
            if ($enrichment->filteredMedications !== null && isset($toolResults['get_active_medications'])) {
                $toolResults['get_active_medications'] = ['entries' => $enrichment->filteredMedications];
            }
        }

        $sections = [];

        // Prepend enrichment sections (conflicts, gap warnings) before clinical data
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

        // Append medication filter note after the medications section
        if ($enrichment !== null && $enrichment->medicationFilterNote !== '') {
            $sections[] = $enrichment->medicationFilterNote;
        }

        // Append enrichment sections (disclaimer, staleness warnings) after clinical data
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
            'get_active_medications' => $this->formatEntryList('Active Medications', $result, static function (array $e): string {
                $drug = (string) ($e['drug'] ?? 'Unknown');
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
                $title = (string) ($e['title'] ?? $e['description'] ?? 'Unknown');
                $reaction = $e['reaction_title'] ?? $e['reaction'] ?? null;
                if (is_array($reaction)) {
                    $descriptions = array_filter(array_column($reaction, 'description'));
                    $reaction = $descriptions !== [] ? implode(', ', $descriptions) : null;
                }
                $severity = $e['severity_al'] ?? null;
                $parts = [$title];
                $detail = [];
                if (is_string($reaction) && $reaction !== '') {
                    $detail[] = 'reaction: ' . $reaction;
                }
                if (is_string($severity) && $severity !== '') {
                    $detail[] = 'severity: ' . $severity;
                }
                return $detail !== [] ? $title . ' (' . implode(', ', $detail) . ')' : $title;
            }),
            'get_recent_labs' => $this->formatEntryList('Recent Labs', $result, static function (array $e): string {
                $name = (string) ($e['result_text'] ?? $e['code_text'] ?? $e['description'] ?? 'Lab');
                $value = $e['result'] ?? $e['ob_value'] ?? null;
                $units = $e['units'] ?? $e['ob_units'] ?? '';
                $date = $e['date_report'] ?? $e['date'] ?? '';
                $abnormal = $e['abnormal'] ?? '';
                $parts = [$name];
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
            'get_vital_signs' => $this->formatVitals($result),
            'get_encounter_history' => $this->formatEntryList('Recent Encounters', $result, static function (array $e): string {
                $date = $e['date'] ?? '';
                $reason = $e['reason'] ?? $e['pc_catname'] ?? '';
                $parts = [];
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
            'check_drug_interactions' => $this->formatInteractionResult($result),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatDemographics(array $result): string
    {
        // ProcessingResult::getData() returns a list; unwrap first record.
        $record = $result;
        if (isset($result[0]) && is_array($result[0])) {
            $record = $result[0];
        }
        $name = trim(($record['fname'] ?? '') . ' ' . ($record['lname'] ?? ''));
        $dob = $record['DOB'] ?? '';
        $sex = $record['sex'] ?? '';
        $age = '';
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
     * @param array<string, mixed> $result
     * @param callable(array<string, mixed>): string $formatter
     */
    private function formatEntryList(string $heading, array $result, callable $formatter): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return $heading . ": None on file.";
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
            return "Vital Signs: None on file.";
        }
        $latest = $entries[0];
        if (!is_array($latest)) {
            return "Vital Signs: None on file.";
        }
        $lines = ['Vital Signs (most recent):'];
        $fields = [
            'bps' => 'BP Systolic',
            'bpd' => 'BP Diastolic',
            'pulse' => 'Pulse',
            'respiration' => 'Resp',
            'temperature' => 'Temp',
            'oxygen_saturation' => 'SpO2',
            'BMI' => 'BMI',
            'weight' => 'Weight',
            'height' => 'Height',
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
        $gaps = $result['gaps'] ?? [];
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
     * @param array<string, array<string, mixed>> $toolResults
     * @param list<array<string, mixed>> $toolCallRecords
     * @return list<array<string, mixed>>
     */
    private function buildCitations(array $toolResults, array $toolCallRecords = []): array
    {
        // Build a name → id map from tool call records
        $callIdMap = [];
        foreach ($toolCallRecords as $call) {
            if (!is_array($call)) {
                continue;
            }
            $name = (string) ($call['name'] ?? '');
            $id = (string) ($call['id'] ?? '');
            if ($name !== '' && $id !== '') {
                $callIdMap[$name] = $id;
            }
        }

        $citations = [];
        $index = 1;
        foreach ($toolResults as $toolName => $result) {
            $citations[] = [
                'id' => $callIdMap[$toolName] ?? 'tool_' . $index,
                'tool' => $toolName,
                'data' => $result,
            ];
            $index++;
        }
        return $citations;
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

    /**
     * @return array<string, mixed>
     */
    private function processInteractionQuery(string $patientUuid, string $drugName, float $t0, string $parentRunId): array
    {
        if (!CopilotToolAcl::isAllowed('check_drug_interactions')) {
            $payload = [
                'content' => 'Insufficient permission to check drug interactions.',
                'citations' => [],
                'tool_results' => [],
                'tool_calls' => [],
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

        $result = $service->check($drugName, $patientUuid);

        $this->tracer->endRun($toolRunId, $this->sanitizeToolOutput('check_drug_interactions', $result));

        $content = $this->formatInteractionResult($result);

        $toolResults = ['check_drug_interactions' => $result];
        $toolCalls = [[
            'id' => 'ix_tool_01',
            'name' => 'check_drug_interactions',
            'source' => 'interaction_check',
            'input' => ['drug_name' => $drugName],
        ]];

        $payload = [
            'content' => $content,
            'citations' => $this->buildCitations($toolResults, $toolCalls),
            'tool_results' => $toolResults,
            'tool_calls' => $toolCalls,
        ];

        $verification = $this->runVerificationSpan($payload, $parentRunId);

        return $this->finalizeResponse($payload, $verification, 1, 'interaction_check', $t0, $parentRunId);
    }

    /**
     * Handle check_drug_interactions tool call from the LLM tool-use loop.
     *
     * @return array<string, mixed>
     */
    private function executeInteractionTool(string $patientUuid, mixed $input): array
    {
        if (!CopilotToolAcl::isAllowed('check_drug_interactions')) {
            return ['error' => 'forbidden', 'message' => 'Insufficient permission for drug interaction check.'];
        }

        $drugName = is_array($input) ? trim((string) ($input['drug_name'] ?? '')) : '';
        $service = new DrugInteractionService(
            anthropicClient: $this->anthropicClient,
            config: $this->config,
        );
        return $service->check($drugName, $patientUuid);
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
            'status' => $verification['status'] ?? 'unknown',
            'claims_verified' => $verification['claims_verified'] ?? 0,
            'claims_flagged' => $verification['claims_flagged'] ?? 0,
        ]);

        return $verification;
    }

    /**
     * Sanitize a single tool output for tracing (no PHI).
     *
     * @param array<string, mixed> $output
     * @return array<string, mixed>
     */
    private function sanitizeToolOutput(string $toolName, array $output): array
    {
        if (isset($output['error'])) {
            return ['tool_name' => $toolName, 'status' => 'error'];
        }

        $entries = $output['entries'] ?? null;
        $recordCount = is_array($entries) ? count($entries) : null;

        $sanitized = ['tool_name' => $toolName, 'status' => 'ok'];
        if ($recordCount !== null) {
            $sanitized['record_count'] = $recordCount;
        }

        return $sanitized;
    }

    /**
     * Sanitize a batch of tool outputs for tracing (no PHI).
     *
     * @param list<string> $toolNames
     * @param array<string, array<string, mixed>> $toolResults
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

    /**
     * @param array<string, mixed> $result
     */
    private function formatInteractionResult(array $result): string
    {
        if (isset($result['error'])) {
            return (string) ($result['message'] ?? 'Unable to check interactions.');
        }

        $drug = (string) ($result['queried_drug'] ?? 'Unknown');
        $currentMeds = $result['current_medications'] ?? [];
        $interactions = $result['interactions'] ?? [];
        $noInteraction = $result['no_interaction'] ?? [];
        $uncertain = $result['uncertain'] ?? [];
        $source = (string) ($result['source'] ?? '');

        if ($source === 'drug_not_recognized') {
            return "I wasn't able to identify \"" . $drug . "\". Please check the spelling or use the generic name.";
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
        $lines = [];

        // Check for major interactions to prepend warning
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
                $severity = strtolower((string) ($ix['severity'] ?? 'moderate'));
                $marker = match ($severity) {
                    'major' => "MAJOR",
                    'moderate' => "MODERATE",
                    'minor' => "MINOR",
                    default => "MODERATE",
                };
                $currentDrug = (string) ($ix['current_drug'] ?? 'Unknown');
                $desc = (string) ($ix['description'] ?? '');
                $rec = (string) ($ix['recommendation'] ?? '');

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
                $safeLines[] = "No known interaction with " . (string) $safeDrug;
            }
        }
        if (is_array($uncertain)) {
            foreach ($uncertain as $uncDrug) {
                $safeLines[] = "Interaction status unclear for " . (string) $uncDrug
                    . " \u{2014} verify with pharmacy reference";
            }
        }
        if ($safeLines !== []) {
            $lines[] = implode("\n", $safeLines);
        }

        if ((!is_array($interactions) || $interactions === []) && $noInteraction === [] && $uncertain === []) {
            $lines[] = "No known interactions detected between " . $drug
                . " and this patient's current medications. Always verify with clinical judgment.";
        }

        $disclaimer = (string) ($result['disclaimer'] ?? '');
        if ($disclaimer !== '') {
            $lines[] = $disclaimer;
        }

        return implode("\n\n", $lines);
    }
}
