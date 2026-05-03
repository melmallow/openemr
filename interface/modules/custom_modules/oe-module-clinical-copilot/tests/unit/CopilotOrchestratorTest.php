<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\CitationParser;
use OpenEMR\Modules\ClinicalCopilot\Service\CopilotOrchestrator;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataFormatter;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataPrefetcher;
use OpenEMR\Modules\ClinicalCopilot\Service\RefusalClassifier;
use OpenEMR\Modules\ClinicalCopilot\Service\ResponseFormatter;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutorInterface;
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
    private PatientDataPrefetcher $prefetcher;

    protected function setUp(): void
    {
        $this->anthropicClient = $this->createMock(AnthropicClientInterface::class);
        $this->toolExecutor = $this->createMock(ToolExecutorInterface::class);
        $this->cacheService = $this->createMock(CacheServiceInterface::class);
        $this->tracer = $this->createMock(TracerInterface::class);

        $this->tracer->method('startRun')->willReturn('run-id-123');
        $this->cacheService->method('get')->willReturn(null);

        $this->prefetcher = new PatientDataPrefetcher($this->toolExecutor, $this->cacheService);

        // Set env vars to control CopilotConfig behavior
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
            responseFormatter: new ResponseFormatter($this->tracer),
            logger: new NullLogger(),
            tracer: $this->tracer,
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

    public function testSingleCallReturnsLlmResponseWithCitations(): void
    {
        $this->setupToolExecutorDefaults();

        // The LLM response must only reference data that exists in tool results
        // so the SourceAttributionChecker can verify it. Use simple text with
        // values that appear verbatim in the tool JSON.
        $this->anthropicClient->method('createMessage')
            ->willReturn([
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Metformin 1000mg BID [medications]',
                    ],
                ],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 500, 'output_tokens' => 50],
            ]);

        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What medications is this patient on?');

        // Content has tags stripped
        self::assertIsString($result['content']);
        self::assertStringContainsString('Metformin 1000mg BID', $result['content']);
        self::assertStringNotContainsString('[medications]', $result['content']);

        // tool_calls has source='llm_citation'
        self::assertIsArray($result['tool_calls']);
        self::assertNotEmpty($result['tool_calls']);
        $sources = array_column($result['tool_calls'], 'source');
        self::assertContains('llm_citation', $sources);

        // citations populated from verification (source attribution)
        self::assertIsArray($result['citations']);
        self::assertNotEmpty($result['citations']);

        // verification status is 'passed'
        self::assertIsArray($result['verification']);
        self::assertSame('passed', $result['verification']['status']);
    }

    public function testDeterministicFallbackWhenLlmDisabled(): void
    {
        $this->setupToolExecutorDefaults();

        $orchestrator = $this->createOrchestrator(llmEnabled: false);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What medications is this patient on?');

        // content contains formatted data
        self::assertNotEmpty($result['content']);

        // metadata.model is 'deterministic'
        self::assertIsArray($result['metadata']);
        self::assertSame('deterministic', $result['metadata']['model']);
    }

    public function testRefusalBlocksOutOfScopeQueries(): void
    {
        $orchestrator = $this->createOrchestrator(llmEnabled: true);
        $result = $orchestrator->processMessage('patient-uuid-123', 'What is the weather today?');

        // content contains "Clinical Co-Pilot"
        self::assertIsString($result['content']);
        self::assertStringContainsString('Clinical Co-Pilot', $result['content']);

        // verification.status is 'passed'
        self::assertIsArray($result['verification']);
        self::assertSame('passed', $result['verification']['status']);
    }

    public function testResponseBlockedWhenVerificationFails(): void
    {
        $this->setupToolExecutorDefaults();

        $this->anthropicClient->method('createMessage')
            ->willReturn([
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'The patient is taking Warfarin 5mg daily [medications].',
                    ],
                ],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 500, 'output_tokens' => 80],
            ]);

        // Force verification to fail via domain rule violation (e.g., impossible vital sign)
        $mockVerification = $this->createMock(VerificationServiceInterface::class);
        $mockVerification->method('verify')->willReturn([
            'status' => 'failed',
            'claims_verified' => 0,
            'claims_flagged' => 0,
            'content' => '',
            'citations' => [],
            'rules_checked' => 1,
            'rules_violated' => 1,
            'violations' => ['Vital sign out of plausible range'],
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
            responseFormatter: new ResponseFormatter($this->tracer),
            logger: new NullLogger(),
            tracer: $this->tracer,
        );

        $result = $orchestrator->processMessage('patient-uuid-123', 'Tell me about this patient.');

        self::assertSame('failed', $result['verification']['status']);
        self::assertStringContainsString('Verification failed', $result['content']);
    }
}
