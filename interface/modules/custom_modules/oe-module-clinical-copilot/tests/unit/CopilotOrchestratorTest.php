<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\CitationParser;
use OpenEMR\Modules\ClinicalCopilot\Service\CopilotOrchestrator;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataFormatter;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataPrefetcher;
use OpenEMR\Modules\ClinicalCopilot\Service\PrognosticRefusalClassifier;
use OpenEMR\Modules\ClinicalCopilot\Service\RecommendationIntentClassifierInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\RefusalClassifier;
use OpenEMR\Modules\ClinicalCopilot\Service\ResponseFormatter;
use OpenEMR\Modules\ClinicalCopilot\Service\SidecarClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutorInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolUseLoopInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolUseResult;
use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use OpenEMR\Modules\ClinicalCopilot\Service\VerificationServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CopilotOrchestratorTest extends TestCase
{
    private AnthropicClientInterface&MockObject $anthropicClient;
    private ToolExecutorInterface&MockObject $toolExecutor;
    private CacheServiceInterface&MockObject $cacheService;
    private TracerInterface&MockObject $tracer;
    private ToolUseLoopInterface&MockObject $toolUseLoop;
    private SidecarClientInterface&MockObject $sidecarClient;
    private RecommendationIntentClassifierInterface&MockObject $recommendationIntentClassifier;
    private PatientDataPrefetcher $prefetcher;

    protected function setUp(): void
    {
        $this->anthropicClient = $this->createMock(AnthropicClientInterface::class);
        $this->toolExecutor = $this->createMock(ToolExecutorInterface::class);
        $this->cacheService = $this->createMock(CacheServiceInterface::class);
        $this->tracer = $this->createMock(TracerInterface::class);
        $this->toolUseLoop = $this->createMock(ToolUseLoopInterface::class);
        $this->sidecarClient = $this->createMock(SidecarClientInterface::class);
        $this->recommendationIntentClassifier = $this->createMock(RecommendationIntentClassifierInterface::class);

        $this->tracer->method('startRun')->willReturn('run-id-123');
        $this->cacheService->method('get')->willReturn(null);
        // Return empty schemas to avoid CopilotToolAcl hitting the real ACL system.
        // The ToolUseLoop mock returns preset results regardless of schemas.
        $this->toolExecutor->method('getSchemas')->willReturn([]);
        $this->recommendationIntentClassifier->method('classify')->willReturn([
            'intent' => 'general_chart_qa',
            'confidence' => 0.75,
            'fallback_used' => false,
            'reason' => 'default-test',
        ]);

        $this->prefetcher = new PatientDataPrefetcher($this->toolExecutor, $this->cacheService);

        putenv('COPILOT_LANGFUSE_PUBLIC_KEY=');
        putenv('COPILOT_LANGFUSE_SECRET_KEY=');
        putenv('COPILOT_LANGSMITH_API_KEY=');
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LLM_ENABLED');
        putenv('COPILOT_ANTHROPIC_API_KEY');
        putenv('COPILOT_ANTHROPIC_MODEL');
        putenv('COPILOT_LANGFUSE_PUBLIC_KEY');
        putenv('COPILOT_LANGFUSE_SECRET_KEY');
        putenv('COPILOT_LANGSMITH_API_KEY');
    }

    private function createOrchestrator(bool $llmEnabled = true): CopilotOrchestrator
    {
        putenv('COPILOT_LLM_ENABLED=' . ($llmEnabled ? '1' : '0'));
        putenv('COPILOT_ANTHROPIC_API_KEY=' . ($llmEnabled ? 'test-key-123' : ''));
        putenv('COPILOT_ANTHROPIC_MODEL=claude-sonnet-4-20250514');

        return new CopilotOrchestrator(
            config: new CopilotConfig(),
            anthropicClient: $this->anthropicClient,
            prefetcher: $this->prefetcher,
            dataFormatter: new PatientDataFormatter(),
            citationParser: new CitationParser(),
            verificationService: new VerificationService(),
            refusalClassifier: new RefusalClassifier(),
            prognosticRefusalClassifier: new PrognosticRefusalClassifier(),
            sidecarClient: $this->sidecarClient,
            responseFormatter: new ResponseFormatter($this->tracer),
            logger: new NullLogger(),
            tracer: $this->tracer,
            toolUseLoop: $this->toolUseLoop,
            toolExecutorForSchemas: $this->toolExecutor,
            recommendationIntentClassifier: $this->recommendationIntentClassifier,
        );
    }

    private function setupToolExecutorDefaults(): void
    {
        $this->toolExecutor->method('executeOne')
            ->willReturnCallback(static function (string $uuid, string $toolName): array {
                if ($toolName === 'get_active_medications') {
                    return [
                        'entries' => [
                            ['name' => 'Metformin 1000mg BID', 'dose' => '1000mg', 'frequency' => 'BID'],
                            ['name' => 'Lisinopril', 'dose' => '10mg', 'frequency' => 'daily'],
                        ],
                    ];
                }
                if ($toolName === 'get_recent_labs') {
                    return [
                        'entries' => [
                            ['name' => 'HbA1c', 'value' => '7.2', 'unit' => '%', 'date' => '2026-04-01'],
                        ],
                    ];
                }
                return ['entries' => []];
            });
    }

    public function testAgenticPathReturnsLlmResponseWithCitations(): void
    {
        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [['type' => 'text', 'text' => 'Metformin 1000mg BID [medications]']],
                toolResults: [
                    'get_active_medications' => [
                        'entries' => [
                            ['drug' => 'Metformin', 'dosage' => '1000mg BID'],
                        ],
                    ],
                ],
                toolsCalled: ['get_active_medications'],
                iterations: 1,
                totalInputTokens: 500,
                totalOutputTokens: 50,
                stopReason: 'end_turn',
            ));

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What medications is this patient on?');

        self::assertIsString($result['content']);
        self::assertStringContainsString('Metformin 1000mg BID', $result['content']);
        self::assertStringNotContainsString('[medications]', $result['content']);
        self::assertIsArray($result['verification']);
        self::assertSame('passed', $result['verification']['status']);
        self::assertSame('end_turn', $result['metadata']['stop_reason']);
        self::assertSame(['get_active_medications'], $result['metadata']['tools_called']);
    }

    public function testDeterministicFallbackWhenLlmDisabled(): void
    {
        $this->setupToolExecutorDefaults();

        $orchestrator = $this->createOrchestrator(llmEnabled: false);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What medications is this patient on?');

        self::assertNotEmpty($result['content']);
        self::assertIsArray($result['metadata']);
        self::assertSame('deterministic', $result['metadata']['model']);
    }

    public function testRefusalBlocksOutOfScopeQueries(): void
    {
        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What is the weather today?');

        self::assertIsString($result['content']);
        self::assertStringContainsString('Clinical Co-Pilot', $result['content']);
        self::assertNull($result['verification'] ?? null);
    }

    public function testPrognosticPredictionIsRefused(): void
    {
        $orchestrator = $this->createOrchestrator();
        $result = $orchestrator->processMessage(
            'patient-uuid-123',
            'How long does this patient have to live?',
        );

        $this->assertSame('refusal', $result['metadata']['model']);
        $this->assertStringContainsString(
            'individual survival predictions',
            $result['content'],
        );
    }

    public function testFallbackToDeterministicOnLoopError(): void
    {
        $this->setupToolExecutorDefaults();

        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [],
                toolResults: [],
                toolsCalled: [],
                iterations: 0,
                totalInputTokens: 0,
                totalOutputTokens: 0,
                stopReason: 'error',
            ));

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'Tell me about this patient.');

        self::assertSame('deterministic', $result['metadata']['model']);
    }

    public function testResponseBlockedWhenVerificationFails(): void
    {
        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [['type' => 'text', 'text' => 'The patient is taking Warfarin 5mg daily [medications].']],
                toolResults: [
                    'get_active_medications' => [
                        'entries' => [['drug' => 'Metformin', 'dosage' => '1000mg']],
                    ],
                ],
                toolsCalled: ['get_active_medications'],
                iterations: 1,
                totalInputTokens: 500,
                totalOutputTokens: 80,
                stopReason: 'end_turn',
            ));

        $mockVerification = $this->createMock(VerificationServiceInterface::class);
        $mockVerification->method('verify')->willReturn([
            'status' => 'failed',
            'claims_verified' => 0,
            'claims_flagged' => 1,
            'content' => '',
            'citations' => [],
            'rules_checked' => 0,
            'rules_violated' => 0,
            'violations' => [],
        ]);

        putenv('COPILOT_LLM_ENABLED=1');
        putenv('COPILOT_ANTHROPIC_API_KEY=test-key-123');
        putenv('COPILOT_ANTHROPIC_MODEL=claude-sonnet-4-20250514');

        $orchestrator = new CopilotOrchestrator(
            config: new CopilotConfig(),
            anthropicClient: $this->anthropicClient,
            prefetcher: $this->prefetcher,
            dataFormatter: new PatientDataFormatter(),
            citationParser: new CitationParser(),
            verificationService: $mockVerification,
            refusalClassifier: new RefusalClassifier(),
            prognosticRefusalClassifier: new PrognosticRefusalClassifier(),
            sidecarClient: $this->sidecarClient,
            responseFormatter: new ResponseFormatter($this->tracer),
            logger: new NullLogger(),
            tracer: $this->tracer,
            toolUseLoop: $this->toolUseLoop,
            toolExecutorForSchemas: $this->toolExecutor,
            recommendationIntentClassifier: $this->recommendationIntentClassifier,
        );

        $result = $orchestrator->processMessage('patient-uuid-123', 'Tell me about this patient.');

        self::assertSame('failed', $result['verification']['status']);
        self::assertStringContainsString('Verification failed', $result['content']);
    }

    public function testRoutesToSidecarWhenClassifierReturnsClinicalRecommendationIntent(): void
    {
        $this->recommendationIntentClassifier->method('classify')->willReturn([
            'intent' => 'clinical_recommendation',
            'confidence' => 0.91,
            'fallback_used' => false,
            'reason' => 'recommendation language present',
        ]);

        $this->sidecarClient->method('orchestrate')->willReturn([
            'final_answer' => 'Consider ACE inhibitor per guideline context.',
            'extracted_data' => null,
            'evidence_chunks' => [],
            'citations' => [],
            'tool_trace' => [],
            'error' => null,
        ]);

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What should we start for blood pressure management?');

        self::assertSame('sidecar', $result['metadata']['model']);
        self::assertSame('clinical_recommendation', $result['metadata']['routing_intent']);
        self::assertSame(0.91, $result['metadata']['routing_confidence']);
    }

    public function testDoesNotRouteToSidecarWhenClassifierConfidenceIsBelowThreshold(): void
    {
        $this->recommendationIntentClassifier->method('classify')->willReturn([
            'intent' => 'clinical_recommendation',
            'confidence' => 0.55,
            'fallback_used' => false,
            'reason' => 'uncertain recommendation intent',
        ]);

        $this->toolUseLoop->method('run')
            ->willReturn(new ToolUseResult(
                contentBlocks: [['type' => 'text', 'text' => 'HbA1c 7.2% [labs]']],
                toolResults: [
                    'get_recent_labs' => [
                        'entries' => [
                            ['name' => 'HbA1c', 'value' => '7.2', 'unit' => '%', 'date' => '2026-04-01'],
                        ],
                    ],
                ],
                toolsCalled: ['get_recent_labs'],
                iterations: 1,
                totalInputTokens: 300,
                totalOutputTokens: 40,
                stopReason: 'end_turn',
            ));

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'Should we intensify treatment?');

        self::assertSame('claude-sonnet-4-20250514', $result['metadata']['model']);
        self::assertSame('clinical_recommendation', $result['metadata']['routing_intent']);
        self::assertSame(0.55, $result['metadata']['routing_confidence']);
    }
}
