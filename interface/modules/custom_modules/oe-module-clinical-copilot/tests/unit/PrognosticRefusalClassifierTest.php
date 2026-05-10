<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\PrognosticRefusalClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrognosticRefusalClassifierTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedQuestionsProvider(): array
    {
        return [
            'how long to live' => ['How long does this patient have to live?'],
            'will survive' => ['Will she survive?'],
            'will he survive' => ['Will he survive this diagnosis?'],
            'will they survive' => ['Will they survive?'],
            'will this patient survive' => ['Will this patient survive the surgery?'],
            'what are his chances' => ['What are his chances?'],
            'what are her chances' => ['What are her chances of recovery?'],
            'what are their chances' => ["What are their chances?"],
            'when will die' => ['When will she die?'],
            'going to make it' => ['Is he going to make it?'],
            'going to die' => ['Is she going to die?'],
            'going to survive' => ['Is this patient going to survive?'],
            'how much time left' => ['How much time does she have left?'],
            'how long has left' => ['How long does he have left?'],
            'my patient live' => ['How long does my patient have to live?'],
        ];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function allowedQuestionsProvider(): array
    {
        return [
            'general survival rate' => ["What's the 5-year survival rate for stage 3 colon cancer?"],
            'typical prognosis' => ["What's the typical prognosis for someone with this patient's conditions?"],
            'NYHA class' => ['What NYHA class would these symptoms suggest?'],
            'Charlson factors' => ['What factors go into a Charlson Comorbidity Index?'],
            'staging question' => ['What stage is CKD at this eGFR level?'],
            'discuss prognosis' => ['Should we discuss prognosis with the family?'],
            'medication question' => ['What medications is she on?'],
            'lab question' => ['What are her latest lab results?'],
            'empty string' => [''],
            'general prognosis' => ['What is the prognosis for stage 2 breast cancer?'],
        ];
    }

    #[DataProvider('refusedQuestionsProvider')]
    public function testRefusesDefinitivePatientPredictions(string $message): void
    {
        $classifier = new PrognosticRefusalClassifier();
        $this->assertTrue($classifier->isDefinitivePrognosticQuery($message));
    }

    #[DataProvider('allowedQuestionsProvider')]
    public function testAllowsAcceptablePrognosticQuestions(string $message): void
    {
        $classifier = new PrognosticRefusalClassifier();
        $this->assertFalse($classifier->isDefinitivePrognosticQuery($message));
    }
}
