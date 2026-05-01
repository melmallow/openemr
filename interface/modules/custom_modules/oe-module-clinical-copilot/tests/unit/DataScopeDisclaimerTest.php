<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Briefing\DataScopeDisclaimer;
use PHPUnit\Framework\TestCase;

final class DataScopeDisclaimerTest extends TestCase
{
    private DataScopeDisclaimer $disclaimer;

    protected function setUp(): void
    {
        $this->disclaimer = new DataScopeDisclaimer(new \DateTimeImmutable('2026-04-30'));
    }

    public function testDisclaimerTextIsFixedAndAlwaysPresent(): void
    {
        $result = $this->disclaimer->generate([], []);

        $this->assertStringContainsString('OpenEMR data only', $result->disclaimer);
        $this->assertStringContainsString('external facility', $result->disclaimer);
    }

    public function testDisclaimerTextIsIdenticalAcrossCalls(): void
    {
        $result1 = $this->disclaimer->generate([], []);
        $result2 = $this->disclaimer->generate(
            [['title' => 'Hypertension', 'date_modified' => '2026-04-01']],
            [['drug' => 'Lisinopril', 'date_modified' => '2026-04-01']],
        );

        $this->assertSame($result1->disclaimer, $result2->disclaimer);
    }

    public function testProblemListStalenessWarningWhenOverSixMonthsOld(): void
    {
        $problems = [
            ['title' => 'Hypertension', 'date_modified' => '2025-09-01'],
        ];

        $result = $this->disclaimer->generate($problems, []);

        $this->assertCount(1, $result->stalenessWarnings);
        $this->assertStringContainsString('Problem list', $result->stalenessWarnings[0]);
    }

    public function testMedicationListStalenessWarningWhenOverSixMonthsOld(): void
    {
        $medications = [
            ['drug' => 'Metformin', 'date_modified' => '2025-08-01'],
        ];

        $result = $this->disclaimer->generate([], $medications);

        $this->assertCount(1, $result->stalenessWarnings);
        $this->assertStringContainsString('Medication list', $result->stalenessWarnings[0]);
    }

    public function testBothStalenessWarningsWhenBothStale(): void
    {
        $problems = [
            ['title' => 'Diabetes', 'date_modified' => '2025-01-01'],
        ];
        $medications = [
            ['drug' => 'Insulin', 'date_modified' => '2025-01-01'],
        ];

        $result = $this->disclaimer->generate($problems, $medications);

        $this->assertCount(2, $result->stalenessWarnings);
    }

    public function testNoStalenessWarningsWhenRecentlyUpdated(): void
    {
        $problems = [
            ['title' => 'Hypertension', 'date_modified' => '2026-04-01'],
        ];
        $medications = [
            ['drug' => 'Lisinopril', 'date_modified' => '2026-04-01'],
        ];

        $result = $this->disclaimer->generate($problems, $medications);

        $this->assertCount(0, $result->stalenessWarnings);
    }

    public function testNoStalenessWarningsWhenListsEmpty(): void
    {
        $result = $this->disclaimer->generate([], []);

        $this->assertCount(0, $result->stalenessWarnings);
    }

    public function testUsesStartDateWhenDateModifiedMissing(): void
    {
        $medications = [
            ['drug' => 'Metformin', 'start_date' => '2025-01-01'],
        ];

        $result = $this->disclaimer->generate([], $medications);

        $this->assertCount(1, $result->stalenessWarnings);
        $this->assertStringContainsString('Medication list', $result->stalenessWarnings[0]);
    }

    public function testExactlySixMonthsIsNotStale(): void
    {
        $problems = [
            ['title' => 'Hypertension', 'date_modified' => '2025-10-30'],
        ];

        $result = $this->disclaimer->generate($problems, []);

        $this->assertCount(0, $result->stalenessWarnings);
    }
}
