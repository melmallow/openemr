<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClientInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\RecommendationIntentClassifier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RecommendationIntentClassifierTest extends TestCase
{
    private AnthropicClientInterface&MockObject $anthropicClient;

    protected function setUp(): void
    {
        $this->anthropicClient = $this->createMock(AnthropicClientInterface::class);
    }

    public function testClassifiesClinicalRecommendationIntent(): void
    {
        $this->anthropicClient->method('createMessage')->willReturn([
            'content' => [
                [
                    'type' => 'text',
                    'text' => '{"intent":"clinical_recommendation","confidence":0.92,"reason":"asks for next best step"}',
                ],
            ],
        ]);

        $classifier = new RecommendationIntentClassifier(
            anthropicClient: $this->anthropicClient,
            config: new CopilotConfig(),
            logger: new NullLogger(),
        );

        $result = $classifier->classify('Should we start a statin for this patient?');

        self::assertSame('clinical_recommendation', $result['intent']);
        self::assertSame(0.92, $result['confidence']);
        self::assertSame(false, $result['fallback_used']);
    }

    public function testFallsBackToGeneralIntentWhenModelResponseInvalid(): void
    {
        $this->anthropicClient->method('createMessage')->willReturn([
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'not-json',
                ],
            ],
        ]);

        $classifier = new RecommendationIntentClassifier(
            anthropicClient: $this->anthropicClient,
            config: new CopilotConfig(),
            logger: new NullLogger(),
        );

        $result = $classifier->classify('Show me the latest lipid panel values.');

        self::assertSame('general_chart_qa', $result['intent']);
        self::assertSame(true, $result['fallback_used']);
    }

    public function testMedicationInteractionQuestionsRouteToGeneralChartQaUsingLlmJudgment(): void
    {
        $this->anthropicClient->expects(self::once())->method('createMessage')->willReturn([
            'content' => [
                [
                    'type' => 'text',
                    'text' => '{"intent":"general_chart_qa","confidence":0.95,"reason":"factual medication interaction lookup"}',
                ],
            ],
        ]);

        $classifier = new RecommendationIntentClassifier(
            anthropicClient: $this->anthropicClient,
            config: new CopilotConfig(),
            logger: new NullLogger(),
        );

        $result = $classifier->classify('Are there any interactions with warfarin?');

        self::assertSame('general_chart_qa', $result['intent']);
        self::assertSame(false, $result['fallback_used']);
        self::assertSame(0.95, $result['confidence']);
    }

    public function testStraightforwardLabQuestionRoutesToGeneralChartQaUsingLlmJudgment(): void
    {
        $this->anthropicClient->expects(self::once())->method('createMessage')->willReturn([
            'content' => [
                [
                    'type' => 'text',
                    'text' => '{"intent":"general_chart_qa","confidence":0.96,"reason":"factual lab retrieval"}',
                ],
            ],
        ]);

        $classifier = new RecommendationIntentClassifier(
            anthropicClient: $this->anthropicClient,
            config: new CopilotConfig(),
            logger: new NullLogger(),
        );

        $result = $classifier->classify('What was the most recent INR?');

        self::assertSame('general_chart_qa', $result['intent']);
        self::assertSame(false, $result['fallback_used']);
        self::assertSame(0.96, $result['confidence']);
    }

    public function testGuidanceQuestionStillUsesClassifierPath(): void
    {
        $this->anthropicClient->expects(self::once())->method('createMessage')->willReturn([
            'content' => [
                [
                    'type' => 'text',
                    'text' => '{"intent":"clinical_recommendation","confidence":0.88,"reason":"asks for treatment recommendation"}',
                ],
            ],
        ]);

        $classifier = new RecommendationIntentClassifier(
            anthropicClient: $this->anthropicClient,
            config: new CopilotConfig(),
            logger: new NullLogger(),
        );

        $result = $classifier->classify('Should we start an ACE inhibitor for this patient?');

        self::assertSame('clinical_recommendation', $result['intent']);
        self::assertSame(false, $result['fallback_used']);
        self::assertSame(0.88, $result['confidence']);
    }
}
