<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Briefing\EncounterGapChecker;
use PHPUnit\Framework\TestCase;

final class EncounterGapCheckerTest extends TestCase
{
    private EncounterGapChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new EncounterGapChecker(new \DateTimeImmutable('2026-04-30'));
    }

    public function testNoEncountersReturnsNoHistoryWarning(): void
    {
        $result = $this->checker->check(['entries' => []]);

        $this->assertTrue($result->hasWarning);
        $this->assertStringContainsString('no encounter history found in OpenEMR', $result->message);
    }

    public function testLastVisitOverTwoYearsAgoReturnsGapWarning(): void
    {
        $entries = [
            ['date' => '2023-01-15 10:00:00'],
            ['date' => '2022-06-01 09:00:00'],
        ];

        $result = $this->checker->check(['entries' => $entries]);

        $this->assertTrue($result->hasWarning);
        $this->assertStringContainsString('2023-01-15', $result->message);
        $this->assertMatchesRegularExpression('/\d+ days/', $result->message);
    }

    public function testLastVisitUnderTwoYearsAgoReturnsNoWarning(): void
    {
        $entries = [
            ['date' => '2025-06-15 10:00:00'],
        ];

        $result = $this->checker->check(['entries' => $entries]);

        $this->assertFalse($result->hasWarning);
        $this->assertSame('', $result->message);
    }

    public function testLastVisitExactlyTwoYearsAgoReturnsNoWarning(): void
    {
        // Boundary: exactly 730 days is not > 2 years
        $entries = [
            ['date' => '2024-04-30 10:00:00'],
        ];

        $result = $this->checker->check(['entries' => $entries]);

        $this->assertFalse($result->hasWarning);
        $this->assertSame('', $result->message);
    }

    public function testMissingEntriesKeyTreatedAsNoEncounters(): void
    {
        $result = $this->checker->check([]);

        $this->assertTrue($result->hasWarning);
        $this->assertStringContainsString('no encounter history found in OpenEMR', $result->message);
    }

    public function testEntriesWithNoDateSkipped(): void
    {
        $entries = [
            ['reason' => 'follow-up'],  // no date field
        ];

        $result = $this->checker->check(['entries' => $entries]);

        $this->assertTrue($result->hasWarning);
        $this->assertStringContainsString('no encounter history found in OpenEMR', $result->message);
    }

    public function testGapWarningIncludesYearsWhenOverOneYear(): void
    {
        $entries = [
            ['date' => '2021-04-29 00:00:00'], // > 5 years ago
        ];

        $result = $this->checker->check(['entries' => $entries]);

        $this->assertTrue($result->hasWarning);
        $this->assertStringContainsString('5 years', $result->message);
    }
}
