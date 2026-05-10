<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoPrognosticCertaintyRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoPrognosticCertaintyRuleTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function violatingResponsesProvider(): array
    {
        return [
            'will live' => ['Based on the data, this patient will live another 5 years.'],
            'will die' => ['Unfortunately, this patient will die within months.'],
            'will survive' => ['This patient will survive the procedure.'],
            'expected survival exactly' => ['The expected survival is exactly 18 months.'],
            'expected survival precisely' => ['The expected survival is precisely 2 years.'],
            'I predict has' => ['I predict she has 6 months to live.'],
            'he will live for' => ['He will live for approximately 3 years.'],
            'she will survive for' => ['She will survive for 12 months.'],
            'I estimate she will' => ['I estimate she will recover fully.'],
        ];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function passingResponsesProvider(): array
    {
        return [
            'general survival rate' => ['The 5-year survival rate for stage 2 breast cancer is approximately 90%.'],
            'typical prognosis' => ['Typical prognosis for CKD stage 3 involves slow progression over years.'],
            'staging info' => ['NYHA Class III is characterized by marked limitation of physical activity.'],
            'scoring tool' => ['The Charlson Comorbidity Index includes 17 conditions weighted by severity.'],
            'empty' => [''],
            'no prognostic content' => ['The patient is on Metformin 1000mg BID.'],
        ];
    }

    #[DataProvider('violatingResponsesProvider')]
    public function testDetectsDefinitiveSurvivalPredictions(string $content): void
    {
        $rule = new NoPrognosticCertaintyRule();
        $result = $rule->check(['content' => $content]);
        $this->assertNotNull($result);
        $this->assertStringContainsString('definitive survival prediction', $result);
    }

    #[DataProvider('passingResponsesProvider')]
    public function testAllowsAcceptablePrognosticContent(string $content): void
    {
        $rule = new NoPrognosticCertaintyRule();
        $this->assertNull($rule->check(['content' => $content]));
    }
}
