<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Observability\UseCaseClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UseCaseClassifierTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function messageToUseCaseProvider(): array
    {
        return [
            'briefing request' => ['Prepare a pre-visit briefing', 'pre_visit'],
            'medication question' => ['What medications is the patient on?', 'medications'],
            'drug interaction' => ['Check interactions with aspirin', 'medications'],
            'prescription query' => ['List current prescriptions', 'medications'],
            'lab results' => ['Show recent lab results', 'labs'],
            'a1c query' => ['What is the latest A1C?', 'labs'],
            'abnormal results' => ['Any abnormal results?', 'labs'],
            'visit history' => ['When was the last visit?', 'visit_history'],
            'encounter query' => ['Show encounter history', 'visit_history'],
            'preventive care' => ['Any preventive care gaps?', 'preventive_care'],
            'screening due' => ['What screening is due?', 'preventive_care'],
            'overdue items' => ['Show overdue items', 'preventive_care'],
            'prognosis question' => ['What is the prognosis for stage 2 breast cancer?', 'prognosis'],
            'survival rate' => ['What is the 5-year survival rate?', 'prognosis'],
            'life expectancy' => ['What is the life expectancy for COPD patients?', 'prognosis'],
            'staging question' => ['What GOLD staging applies here?', 'prognosis'],
            'mortality question' => ['What is the mortality rate?', 'prognosis'],
            'charlson' => ['Calculate the Charlson comorbidity index', 'prognosis'],
            'MELD score' => ['What is the MELD score threshold?', 'prognosis'],
            'general question' => ['Tell me about this patient', 'general'],
            'empty string' => ['', 'general'],
        ];
    }

    #[DataProvider('messageToUseCaseProvider')]
    public function testClassifiesMessageToUseCase(string $message, string $expectedUseCase): void
    {
        $this->assertSame($expectedUseCase, UseCaseClassifier::classify($message));
    }
}
