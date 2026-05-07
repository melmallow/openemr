<?php

/**
 * CopilotOrchestrator — agentic tool-use architecture with deterministic fallback.
 *
 * When the LLM is enabled, delegates to a ToolUseLoop that lets the model call
 * clinical data tools on demand. When the LLM is disabled or the loop fails,
 * falls back to a deterministic path that pre-fetches all data.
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

    private const EVIDENCE_KEYWORDS = [
        'guideline',
        'recommend',
        'evidence',
        'should i',
        'should we',
        'standard of care',
        'best practice',
        'treatment option',
        'what changed',
        'pay attention',
        'screening',
        'immunization',
        'vaccine',
        'management of',
    ];

    /**
     * @param TracerInterface|null $tracer                Inject a specific tracer, or null to auto-select
     *                                                    based on config (LangFuse preferred, LangSmith fallback).
     * @param ToolUseLoopInterface|null $toolUseLoop           Inject for testing; null auto-creates in processWithLlm().
     * @param ToolExecutorInterface|null $toolExecutorForSchemas Inject for testing; null auto-creates in processWithLlm().
     */
    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly AnthropicClientInterface $anthropicClient = new AnthropicClient(),
        private readonly PatientDataPrefetcher $prefetcher = new PatientDataPrefetcher(),
        private readonly PatientDataFormatter $dataFormatter = new PatientDataFormatter(),
        private readonly CitationParser $citationParser = new CitationParser(),
        private readonly VerificationServiceInterface $verificationService = new VerificationService(),
        private readonly RefusalClassifier $refusalClassifier = new RefusalClassifier(),
        private readonly SidecarClientInterface $sidecarClient = new SidecarClient(),
        private readonly DocumentStorageServiceInterface $documentStorage = new DocumentStorageService(),
        private readonly ResponseFormatter $responseFormatter = new ResponseFormatter(),
        private readonly LoggerInterface $logger = new NullLogger(),
        ?TracerInterface $tracer = null,
        private readonly ?ToolUseLoopInterface $toolUseLoop = null,
        private readonly ?ToolExecutorInterface $toolExecutorForSchemas = null,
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

        // ── Sidecar path (Week 2: documents + evidence) ──────────────
        $fileBase64 = $requestMetadata['file_base64'] ?? null;
        $docType = $requestMetadata['doc_type'] ?? null;

        if (is_string($fileBase64) || $this->needsEvidenceRetrieval($message)) {
            return $this->processWithSidecar(
                $patientUuid,
                $message,
                is_string($fileBase64) ? $fileBase64 : null,
                is_string($docType) ? $docType : null,
                $t0,
                $parentRunId,
            );
        }

        try {
            // ── LLM path (agentic) ──────────────────────────────────────
            if (!$forceDeterministic && $this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
                $llmResult = $this->processWithLlm($patientUuid, $message, $conversationHistory, $t0, $parentRunId);
                if ($llmResult !== null) {
                    return $llmResult;
                }
            }

            // ── Deterministic fallback (pre-fetch all) ──────────────────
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

            return $this->processDeterministic($toolResults, $t0, $parentRunId);
        } catch (\Throwable $e) {
            $this->tracer->endRun($parentRunId, ['error' => $e::class]);
            throw $e;
        }
    }

    // =========================================================================
    // Agentic LLM path (tool-use loop)
    // =========================================================================

    /**
     * Run the agentic tool-use loop. Returns null on loop error to fall back
     * to the deterministic path.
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
        $loop = $this->toolUseLoop ?? new ToolUseLoop(
            anthropicClient: $this->anthropicClient,
            toolExecutor: $this->toolExecutorForSchemas ?? new ToolExecutor(),
            config: $this->config,
            tracer: $this->tracer,
            logger: $this->logger,
        );

        $executor = $this->toolExecutorForSchemas ?? new ToolExecutor();

        // 1. Collect ACL-filtered tool schemas
        $allSchemas = $executor->getSchemas();
        $schemas = array_values(array_filter(
            $allSchemas,
            static fn (array $s): bool => CopilotToolAcl::isAllowed(
                is_string($s['name'] ?? null) ? $s['name'] : '',
            ),
        ));

        // 2. Build messages
        $messages = $this->buildMessageHistory($conversationHistory);
        $messages[] = ['role' => 'user', 'content' => $message];

        $modelName = $this->config->getAnthropicModel();
        $system = $this->buildSystemPrompt();

        // 3. Run tool-use loop
        $loopResult = $loop->run($system, $messages, $schemas, $patientUuid, $parentRunId);

        // 4. Handle loop errors — fall back to deterministic
        if ($loopResult->stopReason === 'error') {
            $this->logger->warning('Tool-use loop failed, falling back to deterministic', [
                'iterations' => $loopResult->iterations,
            ]);
            return null;
        }

        // 5. Extract text from content blocks
        $text = $this->extractTextBlocks($loopResult->contentBlocks);
        if ($text === '') {
            $text = 'No response generated.';
        }

        // 6. Parse citations
        $citationResult = $this->citationParser->parse($text);

        // 7. Run verification against only the tools the LLM called
        $payload = [
            'content'      => $citationResult->cleanContent,
            'citations'    => [],
            'tool_results' => $loopResult->toolResults,
            'tool_calls'   => $loopResult->toolsCalled,
        ];

        $verification = $this->runVerificationSpan($payload, $parentRunId);

        $verificationCitations = isset($verification['citations']) && is_array($verification['citations'])
            ? $verification['citations']
            : [];

        $rawStatus = $verification['status'] ?? 'passed';
        $verificationStatus = is_string($rawStatus) ? $rawStatus : 'passed';

        $usageMetadata = [
            'input_tokens'  => $loopResult->totalInputTokens,
            'output_tokens' => $loopResult->totalOutputTokens,
            'total_tokens'  => $loopResult->totalInputTokens + $loopResult->totalOutputTokens,
        ];

        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        // 8. If verification failed → block response
        if ($verificationStatus === 'failed') {
            $this->tracer->endRun($parentRunId, [
                'outcome'    => 'blocked_by_verification',
                'model'      => $modelName,
                'latency_ms' => $latencyMs,
            ]);

            return [
                'content'      => 'Verification failed — this response contained claims that could not be confirmed against the source data and has been blocked. Please review the patient chart directly.',
                'citations'    => [],
                'tool_results' => [],
                'tool_calls'   => $loopResult->toolsCalled,
                'verification' => [
                    'status'          => 'failed',
                    'claims_verified' => $verification['claims_verified'] ?? 0,
                    'claims_flagged'  => $verification['claims_flagged'] ?? 0,
                ],
                'metadata'     => [
                    'model'         => $modelName,
                    'tool_count'    => count($loopResult->toolResults),
                    'latency_ms'    => $latencyMs,
                    'tokens_input'  => $usageMetadata['input_tokens'],
                    'tokens_output' => $usageMetadata['output_tokens'],
                    'tokens_total'  => $usageMetadata['total_tokens'],
                    'iterations'    => $loopResult->iterations,
                    'stop_reason'   => $loopResult->stopReason,
                    'tools_called'  => $loopResult->toolsCalled,
                ],
                'request_id'   => $parentRunId,
            ];
        }

        // 9. Success
        $this->tracer->endRun($parentRunId, [
            'outcome'    => 'success',
            'model'      => $modelName,
            'tool_count' => count($loopResult->toolResults),
            'latency_ms' => $latencyMs,
        ]);

        return [
            'content'      => $citationResult->cleanContent,
            'citations'    => $verificationCitations,
            'tool_results' => $loopResult->toolResults,
            'tool_calls'   => $loopResult->toolsCalled,
            'verification' => [
                'status'          => 'passed',
                'claims_verified' => $verification['claims_verified'] ?? 0,
                'claims_flagged'  => $verification['claims_flagged'] ?? 0,
            ],
            'metadata'     => [
                'model'         => $modelName,
                'tool_count'    => count($loopResult->toolResults),
                'latency_ms'    => $latencyMs,
                'tokens_input'  => $usageMetadata['input_tokens'],
                'tokens_output' => $usageMetadata['output_tokens'],
                'tokens_total'  => $usageMetadata['total_tokens'],
                'iterations'    => $loopResult->iterations,
                'stop_reason'   => $loopResult->stopReason,
                'tools_called'  => $loopResult->toolsCalled,
            ],
            'request_id'   => $parentRunId,
        ];
    }

    /**
     * Route to the Python sidecar for Week 2 flows (document extraction + RAG).
     *
     * @return array<string, mixed>
     */
    private function processWithSidecar(
        string $patientUuid,
        string $message,
        ?string $fileBase64,
        ?string $docType,
        float $t0,
        string $parentRunId,
    ): array {
        $sidecarRunId = $this->tracer->startRun(
            'sidecar_orchestrate',
            RunType::Chain,
            ['has_file' => $fileBase64 !== null, 'doc_type' => $docType ?? 'none'],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        // Pre-fetch structured patient data so the sidecar can ground its answer
        $toolResults = $this->prefetcher->fetchAll($patientUuid);
        $patientContext = $this->dataFormatter->format($toolResults);

        // Fetch document references so the synthesizer can cite specific documents
        $documentReferences = $this->fetchDocumentReferences($patientUuid);

        // Fetch previously extracted data so question-only flows can cite source documents
        $previousExtractions = $this->fetchPreviousExtractions($patientUuid);

        // Fetch raw document bytes so synthesizer can search for citation quotes in PDFs
        $documentFiles = $this->fetchDocumentFiles($documentReferences);

        $result = $this->sidecarClient->orchestrate(
            $message,
            $patientUuid,
            $fileBase64,
            $docType,
            $parentRunId,
            $patientContext,
            $documentReferences,
            $previousExtractions,
            $documentFiles,
        );

        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        $this->tracer->endRun($sidecarRunId, [
            'has_answer' => $result['final_answer'] !== null,
            'error' => $result['error'] ?? null,
            'trace_nodes' => count($result['tool_trace'] ?? []),
        ]);

        $this->tracer->endRun($parentRunId, [
            'outcome' => $result['error'] !== null ? 'sidecar_error' : 'sidecar_success',
            'latency_ms' => $latencyMs,
        ]);

        return [
            'content' => $result['final_answer'] ?? 'Unable to process request.',
            'citations' => $result['citations'] ?? [],
            'tool_results' => [
                'extracted_data' => $result['extracted_data'],
                'evidence_chunks' => $result['evidence_chunks'] ?? [],
            ],
            'tool_calls' => array_column($result['tool_trace'] ?? [], 'node'),
            'verification' => [
                'status' => $result['error'] === null ? 'passed' : 'partial',
                'claims_verified' => count($result['citations'] ?? []),
                'claims_flagged' => 0,
            ],
            'metadata' => [
                'model' => 'sidecar',
                'tool_count' => count($result['tool_trace'] ?? []),
                'latency_ms' => $latencyMs,
            ],
            'request_id' => $parentRunId,
        ];
    }

    /**
     * Fetch the list of patient documents (Lab Report, Patient Information) for citation linking.
     *
     * @return list<array{id: int, name: string, date: string, category: string}>
     */
    private function fetchDocumentReferences(string $patientUuid): array
    {
        $pid = $this->documentStorage->resolvePidFromUuid($patientUuid);
        if ($pid === 0) {
            return [];
        }

        $sql = "SELECT d.id, d.name, d.date, c.name AS category
                FROM documents d
                JOIN categories_to_documents ctd ON ctd.document_id = d.id
                JOIN categories c ON c.id = ctd.category_id
                WHERE d.foreign_id = ?
                  AND d.deleted = 0
                  AND c.name IN ('Lab Report', 'Patient Information')
                ORDER BY d.date DESC";

        return \OpenEMR\Common\Database\QueryUtils::fetchRecords($sql, [$pid]);
    }

    /**
     * Fetch raw file bytes for each document reference so the sidecar can search
     * for citation quotes in the PDF text and produce precise bounding boxes.
     *
     * @param list<array{id: int|string, name: string, date: string, category: string}> $documentReferences
     * @return array<string, string> Map of document_id → base64-encoded file bytes (PDFs only)
     */
    private function fetchDocumentFiles(array $documentReferences): array
    {
        $files = [];
        foreach ($documentReferences as $ref) {
            $docId = (int) ($ref['id'] ?? 0);
            if ($docId <= 0) {
                continue;
            }
            try {
                $doc = new \Document($docId);
                $url = $doc->get_url();
                if ($url === '') {
                    continue;
                }
                // Only fetch PDFs — images don't need pdfplumber word extraction
                $mimetype = $doc->get_mimetype();
                if ($mimetype !== 'application/pdf') {
                    continue;
                }
                $path = str_replace('file://', '', $url);
                if (is_file($path)) {
                    $bytes = file_get_contents($path);
                    if ($bytes !== false) {
                        $files[(string) $docId] = base64_encode($bytes);
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->debug('Could not fetch document file', [
                    'document_id' => $docId,
                    'exception' => $e,
                ]);
            }
        }
        return $files;
    }

    /**
     * Fetch previously extracted data (raw extraction JSONs) so question-only flows
     * can build document-level citations without re-extracting.
     *
     * Merges all raw extractions into a single dict with combined results, medications, etc.
     *
     * @return array<string, mixed>
     */
    private function fetchPreviousExtractions(string $patientUuid): array
    {
        $pid = $this->documentStorage->resolvePidFromUuid($patientUuid);
        if ($pid === 0) {
            return [];
        }

        $rawExtractions = $this->documentStorage->getRawExtractions($pid);
        if ($rawExtractions === []) {
            return [];
        }

        // Merge all extractions into a single dict, replacing source_id placeholders
        $merged = [];
        foreach ($rawExtractions as $extraction) {
            $data = $extraction['extracted_data'];
            $docId = (string) $extraction['document_id'];

            // Lab results — replace source_id placeholder with actual document ID
            if (isset($data['results']) && is_array($data['results'])) {
                foreach ($data['results'] as &$result) {
                    if (isset($result['source_citation']['source_id'])) {
                        $result['source_citation']['source_id'] = $docId;
                    }
                }
                unset($result);
                $merged['results'] = array_merge($merged['results'] ?? [], $data['results']);
            }

            // Intake top-level citation
            if (isset($data['source_citation']['source_id'])) {
                $data['source_citation']['source_id'] = $docId;
            }

            // Intake fields
            foreach (['chief_concern', 'demographics', 'source_citation'] as $key) {
                if (isset($data[$key]) && !isset($merged[$key])) {
                    $merged[$key] = $data[$key];
                }
            }
            foreach (['current_medications', 'allergies', 'active_problems', 'family_history'] as $key) {
                if (isset($data[$key]) && is_array($data[$key])) {
                    $merged[$key] = array_merge($merged[$key] ?? [], $data[$key]);
                }
            }
        }

        return $merged;
    }

    /**
     * Check if the message should be routed to the sidecar for evidence retrieval.
     */
    private function needsEvidenceRetrieval(string $message): bool
    {
        $lower = strtolower($message);
        foreach (self::EVIDENCE_KEYWORDS as $keyword) {
            if (str_contains($lower, $keyword)) {
                return true;
            }
        }
        return false;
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
You are Clinical Co-Pilot inside OpenEMR. You have access to clinical data tools for the current patient. Call them to retrieve data before answering.

TOOL USE:
- Do not guess or assume clinical data. If you need information, call the appropriate tool.
- When a question spans multiple domains (e.g., "medications and labs"), call all relevant tools in parallel.
- If a tool returns an error, acknowledge the gap — do not fabricate data for that domain.
- Never invent, guess, or extrapolate clinical facts beyond what a tool returned.
- Do not diagnose, prescribe, or make treatment decisions.
- If the tools do not provide enough information to answer, say so.
- Keep answers concise and well-organised.

CITATION RULES:
- When you reference data from a tool result, cite the source inline.
  Example: "Metformin 1000mg BID [medications]" or "HbA1c 7.2% [labs]"
- Only cite tools you actually called and received data from.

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
