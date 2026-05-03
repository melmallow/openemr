<?php

/**
 * CopilotOrchestrator — agentic tool-calling architecture.
 *
 * Passes all 9 clinical tool schemas to the LLM. The LLM decides which tools
 * to invoke; the orchestrator executes them via the prefetcher (cache-first)
 * and feeds the results back in a tool-use loop until stop_reason=end_turn.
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
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly AnthropicClientInterface $anthropicClient = new AnthropicClient(),
        private readonly PatientDataPrefetcher $prefetcher = new PatientDataPrefetcher(),
        private readonly PatientDataFormatter $dataFormatter = new PatientDataFormatter(),
        private readonly CitationParser $citationParser = new CitationParser(),
        private readonly VerificationServiceInterface $verificationService = new VerificationService(),
        private readonly RefusalClassifier $refusalClassifier = new RefusalClassifier(),
        private readonly ResponseFormatter $responseFormatter = new ResponseFormatter(),
        private readonly LoggerInterface $logger = new NullLogger(),
        ?TracerInterface $tracer = null,
    ) {
        $this->tracer = $tracer ?? $this->createDefaultTracer();
    }

    /**
     * Forward physician feedback to the observability backend.
     *
     * Called by CopilotController::feedback() after the rating has been
     * persisted to the local DB. The request_id is the tracer root-span ID
     * returned in the original chat/briefing response.
     *
     * Score convention: 1.0 = thumbs up, 0.0 = thumbs down.
     */
    public function recordFeedback(string $requestId, float $score, string $comment = ''): void
    {
        if ($requestId === '') {
            return;
        }
        $this->tracer->createFeedback($requestId, 'physician_rating', $score, $comment);
        $this->tracer->flush();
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
                'request_id'   => $parentRunId,
            ];
        }

        try {
            // ── Pre-fetch ALL patient data ────────────────────────────────────
            $toolRunId = $this->tracer->startRun(
                'patient_data_fetch',
                RunType::Tool,
                ['tool_count' => count(PatientDataPrefetcher::ALL_TOOLS)],
                [],
                $parentRunId !== '' ? $parentRunId : null,
            );

            $toolResults = $this->prefetcher->fetchAll($patientUuid);

            $this->tracer->endRun($toolRunId, [
                'tools_fetched' => count($toolResults),
            ]);

            // ── LLM path ─────────────────────────────────────────────────────
            if (!$forceDeterministic && $this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
                $llmResult = $this->processWithLlm($patientUuid, $message, $conversationHistory, $t0, $parentRunId);
                if ($llmResult !== null) {
                    return $llmResult;
                }
            }

            // ── Deterministic fallback ───────────────────────────────────────
            return $this->processDeterministic($toolResults, $t0, $parentRunId);
        } catch (\Throwable $e) {
            $this->tracer->endRun($parentRunId, ['error' => $e::class]);
            throw $e;
        }
    }

    // =========================================================================
    // Agentic tool-use loop
    // =========================================================================

    /**
     * LLM-driven tool-use loop.
     *
     * Passes all clinical tool schemas to the model. While stop_reason is
     * "tool_use", executes each requested tool via the prefetcher (cache-first),
     * appends the results, and calls the model again. Exits on "end_turn" or
     * when the iteration guard trips.
     *
     * @param list<array<string, mixed>> $conversationHistory
     * @return array<string, mixed>|null null → fall back to deterministic path
     */
    private function processWithLlm(
        string $patientUuid,
        string $message,
        array $conversationHistory,
        float $t0,
        string $parentRunId,
    ): ?array {
        // 1. Collect tool schemas and build the system prompt
        $toolSchemas = $this->prefetcher->getToolSchemas();
        $system      = $this->buildSystemPrompt();

        // 2. Build initial message list
        // @var annotation widens the type to accept multipart content blocks
        // appended during the tool-use loop (tool_use / tool_result turns).
        /** @var list<array<string, mixed>> $messages */
        $messages   = $this->buildMessageHistory($conversationHistory);
        $messages[] = ['role' => 'user', 'content' => $message];

        $modelName = $this->config->getAnthropicModel();

        $llmRunId = $this->tracer->startRun(
            'llm_inference',
            RunType::Llm,
            [
                'model'         => $modelName,
                'message_count' => count($messages),
                'tool_count'    => count($toolSchemas),
            ],
            ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'],
            $parentRunId !== '' ? $parentRunId : null,
        );

        // 3. Tool-use loop ────────────────────────────────────────────────────
        /** @var array<string, array<string, mixed>> $toolResults */
        $toolResults   = [];
        $totalInput    = 0;
        $totalOutput   = 0;
        $maxIterations = 15;
        $iterations    = 0;
        $stopReason    = 'end_turn';
        /** @var list<array<string, mixed>> $contentBlocks */
        $contentBlocks = [];
        $lastError     = null;

        while ($iterations < $maxIterations) {
            $r = $this->anthropicClient->createMessage($system, $messages, $toolSchemas);
            $iterations++;

            // Accumulate token usage across iterations
            if (isset($r['usage']) && is_array($r['usage'])) {
                $totalInput  += is_int($r['usage']['input_tokens']  ?? null) ? $r['usage']['input_tokens']  : 0;
                $totalOutput += is_int($r['usage']['output_tokens'] ?? null) ? $r['usage']['output_tokens'] : 0;
            }

            if (isset($r['error'])) {
                $lastError = $r['error'];
                break;
            }

            $contentBlocks = is_array($r['content'] ?? null) ? $r['content'] : [];
            $rawStop       = $r['stop_reason'] ?? 'end_turn';
            $stopReason    = is_string($rawStop) ? $rawStop : 'end_turn';

            if ($stopReason !== 'tool_use') {
                // end_turn (or unexpected) — we're done
                break;
            }

            // Collect tool_use blocks from this response
            /** @var array<int, array<string, mixed>> $toolUseBlocks */
            $toolUseBlocks = array_values(array_filter(
                $contentBlocks,
                static fn(array $b) => ($b['type'] ?? '') === 'tool_use',
            ));

            if ($toolUseBlocks === []) {
                // No tool calls despite stop_reason=tool_use — break to avoid infinite loop
                break;
            }

            // Append the assistant turn (contains tool_use blocks)
            $messages[] = ['role' => 'assistant', 'content' => $contentBlocks];

            // Execute each tool and build the tool_result blocks
            /** @var list<array<string, mixed>> $toolResultBlocks */
            $toolResultBlocks = [];
            foreach ($toolUseBlocks as $block) {
                $toolUseId = is_string($block['id']   ?? null) ? $block['id']   : '';
                $toolName  = is_string($block['name'] ?? null) ? $block['name'] : '';

                $result = $this->prefetcher->fetchOne($patientUuid, $toolName);
                $toolResults[$toolName] = $result;

                $encoded = json_encode($result);
                $toolResultBlocks[] = [
                    'type'        => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content'     => is_string($encoded) ? $encoded : '{}',
                ];
            }

            // Append user turn with tool results so the model can continue
            $messages[] = ['role' => 'user', 'content' => $toolResultBlocks];
        }

        $usageMetadata = [
            'input_tokens'  => $totalInput,
            'output_tokens' => $totalOutput,
            'total_tokens'  => $totalInput + $totalOutput,
        ];

        $llmExtraMeta = ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'];

        if ($lastError !== null) {
            $this->logger->warning('LLM call failed, falling back to deterministic', [
                'error' => $lastError,
            ]);
            $this->tracer->endRun($llmRunId, ['error' => $lastError], $usageMetadata, $llmExtraMeta);
            return null;
        }

        $this->tracer->endRun($llmRunId, [
            'stop_reason'   => $stopReason,
            'content_blocks' => count($contentBlocks),
            'iterations'    => $iterations,
            'tools_invoked' => count($toolResults),
        ], $usageMetadata, $llmExtraMeta);

        // 4. Extract text, parse citations
        $text = $this->extractTextBlocks($contentBlocks);
        if ($text === '') {
            $text = 'No response generated.';
        }

        $citationResult = $this->citationParser->parse($text);

        // 5. Run verification against the tools that were actually invoked
        $payload = [
            'content'      => $citationResult->cleanContent,
            'citations'    => [],
            'tool_results' => $toolResults,
            'tool_calls'   => $citationResult->toolCalls,
        ];

        $verification = $this->runVerificationSpan($payload, $parentRunId);

        // Citations from the SourceAttributionChecker — maps claims to their
        // source tools with snippets for the frontend citation UI.
        $verificationCitations = isset($verification['citations']) && is_array($verification['citations'])
            ? $verification['citations']
            : [];

        // 6. If verification failed → block response
        $rawStatus        = $verification['status'] ?? 'passed';
        $verificationStatus = is_string($rawStatus) ? $rawStatus : 'passed';
        if ($verificationStatus === 'failed') {
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);

            $this->tracer->endRun($parentRunId, [
                'outcome'    => 'blocked_by_verification',
                'model'      => $modelName,
                'latency_ms' => $latencyMs,
            ]);

            return [
                'content'      => 'Verification failed — this response contained claims that could not be confirmed against the source data and has been blocked. Please review the patient chart directly.',
                'citations'    => [],
                'tool_results' => [],
                'tool_calls'   => $citationResult->toolCalls,
                'verification' => [
                    'status'          => 'failed',
                    'claims_verified' => $verification['claims_verified'] ?? 0,
                    'claims_flagged'  => $verification['claims_flagged'] ?? 0,
                ],
                'metadata'     => [
                    'model'         => $modelName,
                    'tool_count'    => count($toolResults),
                    'latency_ms'    => $latencyMs,
                    'tokens_input'  => $usageMetadata['input_tokens'],
                    'tokens_output' => $usageMetadata['output_tokens'],
                    'tokens_total'  => $usageMetadata['total_tokens'],
                ],
                'request_id'   => $parentRunId,
            ];
        }

        // 7. Return successful result
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        $this->tracer->endRun($parentRunId, [
            'outcome'    => 'success',
            'model'      => $modelName,
            'tool_count' => count($toolResults),
            'latency_ms' => $latencyMs,
        ]);

        return [
            'content'      => $citationResult->cleanContent,
            'citations'    => $verificationCitations,
            'tool_results' => $toolResults,
            'tool_calls'   => $citationResult->toolCalls,
            'verification' => [
                'status'          => 'passed',
                'claims_verified' => $verification['claims_verified'] ?? 0,
                'claims_flagged'  => $verification['claims_flagged'] ?? 0,
            ],
            'metadata'     => [
                'model'         => $modelName,
                'tool_count'    => count($toolResults),
                'latency_ms'    => $latencyMs,
                'tokens_input'  => $usageMetadata['input_tokens'],
                'tokens_output' => $usageMetadata['output_tokens'],
                'tokens_total'  => $usageMetadata['total_tokens'],
            ],
            'request_id'   => $parentRunId,
        ];
    }

    // =========================================================================
    // Deterministic fallback path (no LLM)
    // =========================================================================

    /**
     * @param array<string, array<string, mixed>> $toolResults
     * @return array<string, mixed>
     */
    private function processDeterministic(array $toolResults, float $t0, string $parentRunId): array
    {
        $content = $this->responseFormatter->buildContent($toolResults, $parentRunId);

        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        $this->tracer->endRun($parentRunId, [
            'outcome'    => 'success',
            'model'      => 'deterministic',
            'tool_count' => count($toolResults),
            'latency_ms' => $latencyMs,
        ]);

        $citations = $this->buildDeterministicCitations($toolResults);

        return [
            'content'      => $content,
            'citations'    => $citations,
            'tool_results' => $toolResults,
            'tool_calls'   => [],
            'verification' => [
                'status'          => 'passed',
                'claims_verified' => 0,
                'claims_flagged'  => 0,
            ],
            'metadata'     => [
                'model'      => 'deterministic',
                'tool_count' => count($toolResults),
                'latency_ms' => $latencyMs,
            ],
            'request_id'   => $parentRunId,
        ];
    }

    // =========================================================================
    // Shared helpers
    // =========================================================================

    /**
     * @param list<array<string, mixed>> $conversationHistory
     * @return list<array{role: string, content: string}>
     */
    private function buildMessageHistory(array $conversationHistory): array
    {
        $formatted = [];
        foreach ($conversationHistory as $msg) {
            $role = isset($msg['role']) && is_string($msg['role']) ? $msg['role'] : '';
            $content = isset($msg['content']) && is_string($msg['content']) ? $msg['content'] : '';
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

    private function buildSystemPrompt(): string
    {
        return <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. You have access to clinical tools that retrieve live patient data. Call only the tool(s) needed to answer the question, then respond using only the data those tools return.

INSTRUCTIONS:
- Call only the tools relevant to the query — do not call tools whose data you will not use.
- Use only data returned by your tool calls. Never invent, guess, or extrapolate clinical facts.
- Do not diagnose, prescribe, or make treatment decisions.
- If the tool data does not contain enough information to answer, say so.
- Keep answers concise and well-organised.

CITATION RULES:
- When you reference data returned by a tool, cite it inline with the tool name as a tag.
  Example: "Metformin 1000mg BID [get_active_medications]" or "HbA1c 7.2% [get_recent_labs]"
- You may cite multiple tools in one response.
- Only cite tools you actually called.

DATA PRESENTATION RULES:
- Present lab values, vitals, and findings factually with reference ranges.
- Do NOT add urgency language such as "requires immediate attention", "critically elevated", "dangerously low", or similar phrases.
- Do NOT use diagnostic or judgement adjectives such as "concerning", "worrying", "alarming", "significant", "serious", or "remarkable". State objective facts only.
- Do NOT characterise findings as normal or abnormal beyond stating whether a value falls inside or outside the reference range.
- Do NOT include a "Clinical Note" or "Assessment" section. The clinician interprets.
- State direction and magnitude of trends only (e.g. "Creatinine: 1.9 → 2.1 → 2.3 mg/dL over six months"), not what the trend might mean.

PREVENTIVE CARE GAPS (Use Case 5):
- When asked about preventive care, overdue screenings, or "what's due", use the [preventive_care_gaps] section.
- Apply USPSTF, CDC/ACIP, and ADA Standards of Care guidelines based on the patient's documented age, sex, and active conditions.
- For each item: state what was last done and the date, or "not documented in this system" if absent.
- Always include the Data Scope Note — screenings done at outside facilities may not appear in this system.
- Do not order tests or immunizations. Report what is documented and identify what is absent.

VITAL SIGNS TRENDS (Use Case 6):
- When asked about vital sign trends, use ALL readings in the [vitals] section — not only the most recent.
- Report readings in chronological order. State direction and magnitude only (e.g. "BP: 148/94 → 145/92 → 138/88 — three readings over 12 months, gradual downward trend").
- Outlier rule: if a single reading for a given vital type is more than 2 standard deviations from the patient's own mean across all available readings of that type, flag it explicitly as an outlier and note its date. Do not average it silently into the trend.
- Gap rule: if two consecutive readings are separated by more than 6 months, explicitly note the gap and decline to characterise the comparison as a continuous trend.
- Missing vital rule: if a specific vital type (e.g. weight) was never recorded in any reading, state it was not recorded — do not conflate the absence of one vital type with the absence of all vitals.
- Report the patient's condition-specific target where one exists (e.g. BP target <130/80 for a patient with diabetes per ADA, or <140/90 per JNC 8 for general hypertension) and compare the most recent reading against it.
TXT;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function extractTextBlocks(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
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
    /**
     * Build citation entries for the deterministic path from tool results.
     * Delegates to VerificationService which uses SourceAttributionChecker
     * to generate readable snippets.
     *
     * @param array<string, array<string, mixed>> $toolResults
     * @return list<array{id: string, tool: string, snippet: string}>
     */
    private function buildDeterministicCitations(array $toolResults): array
    {
        $verification = $this->verificationService->verify([
            'content' => '',
            'tool_calls' => [],
            'tool_results' => $toolResults,
        ]);

        return is_array($verification['citations'] ?? null) ? $verification['citations'] : [];
    }

    private function runVerificationSpan(array $payload, string $parentRunId): array
    {
        $verifyRunId = $this->tracer->startRun(
            'verification',
            RunType::Chain,
            ['content_length' => strlen(is_string($payload['content'] ?? null) ? $payload['content'] : '')],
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
}
