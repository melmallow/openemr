<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use PHPUnit\Framework\TestCase;

final class VerificationServiceTest extends TestCase
{
    public function testPassedWhenAllClaimsFoundInData(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Metformin 1000mg tablet - 1000mg, Oral (started 2022-05-01)',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_active_medications'],
            ],
            'tool_results' => [
                'get_active_medications' => [
                    'entries' => [
                        ['drug' => 'Metformin 1000mg tablet', 'dosage' => '1000mg', 'route' => 'Oral', 'begdate' => '2022-05-01'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status']);
        $this->assertGreaterThan(0, $result['claims_verified']);
        $this->assertSame(0, $result['claims_flagged']);
    }

    public function testSourceAttributionBlocksWhenToolDataExists(): void
    {
        $service = new VerificationService();
        // Content references a medication not in the chart. With fail-closed
        // attribution and tool data available, this blocks the response.
        $result = $service->verify([
            'content' => 'Patient takes Atorvastatin 40mg daily (started 2024-03-15)',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_active_medications'],
            ],
            'tool_results' => [
                'get_active_medications' => [
                    'entries' => [
                        ['drug' => 'Metformin 1000mg tablet', 'dosage' => '1000mg'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('failed', $result['status']);
        $this->assertGreaterThan(0, $result['claims_flagged']);
    }

    public function testFailedWhenDomainRuleViolated(): void
    {
        $service = new VerificationService();
        // Temperature 120°F is outside plausible range (85-115°F)
        $result = $service->verify([
            'content' => 'Patient temperature is 120 degrees Fahrenheit',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_vital_signs'],
            ],
            'tool_results' => [
                'get_vital_signs' => [
                    'entries' => [
                        ['temperature' => '120'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('failed', $result['status']);
        $this->assertGreaterThan(0, $result['rules_violated']);
    }

    public function testPassedWithNoClaimsAndNoData(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => '',
            'tool_calls' => [],
            'tool_results' => [],
        ]);

        $this->assertSame('passed', $result['status']);
    }

    public function testGuidelineBpTargetDoesNotTriggerAttributionFailure(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Latest BP is 138/88. ADA target is <130/80.',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_vital_signs'],
            ],
            'tool_results' => [
                'get_vital_signs' => [
                    'entries' => [
                        ['bps' => '138', 'bpd' => '88'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status']);
        $this->assertSame(0, $result['claims_flagged']);
    }

    public function testGoalBpPhraseWithoutComparatorDoesNotTriggerAttributionFailure(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Most recent BP is 138/88. Goal BP is 130/80.',
            'tool_calls' => [
                ['id' => 'tc_1', 'name' => 'get_vital_signs'],
            ],
            'tool_results' => [
                'get_vital_signs' => [
                    'entries' => [
                        ['bps' => '138', 'bpd' => '88'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status']);
        $this->assertSame(0, $result['claims_flagged']);
    }

    public function testCitationsListAllToolsWhenOnlySomeClaimsMatch(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Problem list includes Hypertension.',
            'tool_calls' => [
                ['id' => 'tc_pl', 'name' => 'get_problem_list'],
                ['id' => 'tc_demo', 'name' => 'get_patient_demographics'],
            ],
            'tool_results' => [
                'get_problem_list' => [
                    'entries' => [
                        ['title' => 'Hypertension'],
                    ],
                ],
                'get_patient_demographics' => [
                    'fname' => 'Jane',
                    'lname' => 'Doe',
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status']);
        /** @var list<array{tool: string, snippet: string}> $citations */
        $citations = $result['citations'];
        $tools = array_map(static fn (array $c): string => $c['tool'], $citations);
        $this->assertContains('get_problem_list', $tools);
        $this->assertContains('get_patient_demographics', $tools);
    }
}
