<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use PHPUnit\Framework\TestCase;

final class VerificationServiceTest extends TestCase
{
    public function testVerificationReturnsPartialWithoutCitations(): void
    {
        $service = new VerificationService();
        $result = $service->verify(['content' => 'No citations']);

        $this->assertSame('partial', $result['status']);
    }

    public function testPassedWhenAllClaimsVerified(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Lab result on 2025-01-15 was 7.2',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_recent_labs'],
            ],
            'tool_results' => [
                'get_recent_labs' => [
                    'entries' => [
                        ['date' => '2025-01-15', 'result' => '7.2', 'result_text' => 'HbA1c'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status']);
        $this->assertGreaterThan(0, $result['claims_verified']);
        $this->assertSame(0, $result['claims_flagged']);
        $this->assertIsArray($result['citations']);
    }

    public function testPartialWhenSomeClaimsUnverified(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Lab on 2025-01-15 showed value 999.9 which is not in tool data',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_recent_labs'],
            ],
            'tool_results' => [
                'get_recent_labs' => [
                    'entries' => [
                        ['date' => '2025-01-15', 'result' => '7.2'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('partial', $result['status']);
        $this->assertGreaterThan(0, $result['claims_flagged']);
        $this->assertIsArray($result['unverified_claims']);
    }

    public function testCitationsReturnedWithToolCallIds(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Metformin 1000 mg',
            'tool_calls' => [
                ['id' => 'rx_tool_01', 'name' => 'get_active_medications'],
            ],
            'tool_results' => [
                'get_active_medications' => [
                    'entries' => [
                        ['drug' => 'Metformin', 'dosage' => '1000 mg'],
                    ],
                ],
            ],
        ]);

        $this->assertNotEmpty($result['citations']);
        $citation = $result['citations'][0];
        $this->assertSame('rx_tool_01', $citation['id']);
        $this->assertSame('get_active_medications', $citation['tool']);
    }

    public function testContentContainsUnverifiedMarkers(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Patient takes Metformin 500mg and Wonderdrug 200mg daily',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_active_medications'],
            ],
            'tool_results' => [
                'get_active_medications' => [
                    'entries' => [
                        ['drug' => 'Metformin', 'dosage' => '500mg'],
                    ],
                ],
            ],
        ]);

        $this->assertStringContainsString('[UNVERIFIED:', $result['content']);
    }

    public function testLlmMedicationListWithHyphenSeparatorsVerifiesAsPassed(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => "The patient is currently on the following active medications:\n\n"
                . "**Prescribed Medications:**\n"
                . "- Warfarin 5mg tablet - 5 mg, Oral (started 2022-05-01)\n"
                . "- Metformin 1000mg tablet - 1000 mg, Oral (started 2018-05-01)\n"
                . "\n**Additional Active Medication List Entries:**\n"
                . "- Warfarin 5mg (noted for anticoagulation for A-fib)\n"
                . "- Metformin 1000mg (noted for T2DM management)",
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_active_medications'],
            ],
            'tool_results' => [
                'get_active_medications' => [
                    'entries' => [
                        ['drug' => 'Warfarin 5mg tablet', 'dosage' => '5 mg', 'route' => 'Oral', 'begdate' => '2022-05-01'],
                        ['drug' => 'Metformin 1000mg tablet', 'dosage' => '1000 mg', 'route' => 'Oral', 'begdate' => '2018-05-01'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status'], 'LLM medication list with hyphen separators should verify as passed');
        $this->assertSame(0, $result['claims_flagged']);
    }

    public function testVerificationStructureKeys(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Test',
            'tool_calls' => [],
            'tool_results' => [],
        ]);

        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('claims_verified', $result);
        $this->assertArrayHasKey('claims_flagged', $result);
        $this->assertArrayHasKey('verified_claims', $result);
        $this->assertArrayHasKey('unverified_claims', $result);
        $this->assertArrayHasKey('citations', $result);
        $this->assertArrayHasKey('content', $result);
        $this->assertArrayHasKey('rules_checked', $result);
        $this->assertArrayHasKey('rules_violated', $result);
        $this->assertArrayHasKey('violations', $result);
    }
}
