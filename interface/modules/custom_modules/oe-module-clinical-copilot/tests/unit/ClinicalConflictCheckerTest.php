<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Briefing\ClinicalConflictChecker;
use PHPUnit\Framework\TestCase;

final class ClinicalConflictCheckerTest extends TestCase
{
    private ClinicalConflictChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new ClinicalConflictChecker();
    }

    public function testAfibAndGiBleedDetectsConflict(): void
    {
        $problems = [
            ['title' => 'Atrial fibrillation', 'diagnosis' => 'I48.91'],
            ['title' => 'GI bleed', 'diagnosis' => 'K92.2'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
        $this->assertStringContainsString('Atrial fibrillation', $result->conflicts[0]->conditionA);
        $this->assertStringContainsString('GI bleed', $result->conflicts[0]->conditionB);
        $this->assertStringContainsString('anticoagul', strtolower($result->conflicts[0]->description));
    }

    public function testCkdAndOsteoarthritisDetectsConflict(): void
    {
        $problems = [
            ['title' => 'Chronic kidney disease, stage 3', 'diagnosis' => 'N18.3'],
            ['title' => 'Osteoarthritis', 'diagnosis' => 'M19.90'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
        $this->assertStringContainsString('NSAID', $result->conflicts[0]->description);
    }

    public function testHeartFailureAndAsthmaDetectsConflict(): void
    {
        $problems = [
            ['title' => 'Heart failure', 'diagnosis' => 'I50.9'],
            ['title' => 'Asthma', 'diagnosis' => 'J45.20'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
        $this->assertStringContainsString('beta-blocker', strtolower($result->conflicts[0]->description));
    }

    public function testNoConflictsWhenProblemsAreUnrelated(): void
    {
        $problems = [
            ['title' => 'Hypertension', 'diagnosis' => 'I10'],
            ['title' => 'Type 2 diabetes mellitus', 'diagnosis' => 'E11.9'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(0, $result->conflicts);
    }

    public function testEmptyProblemListReturnsNoConflicts(): void
    {
        $result = $this->checker->check([]);

        $this->assertCount(0, $result->conflicts);
    }

    public function testMatchesByKeywordWhenIcd10Missing(): void
    {
        $problems = [
            ['title' => 'Atrial fibrillation'],
            ['title' => 'Peptic ulcer hemorrhage'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
    }

    public function testMatchesByIcd10PrefixOnly(): void
    {
        $problems = [
            ['title' => 'Some cardiac condition', 'diagnosis' => 'I48.0'],
            ['title' => 'Some GI condition', 'diagnosis' => 'K25.4'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
    }

    public function testDvtAndGiBleedDetectsConflict(): void
    {
        $problems = [
            ['title' => 'Deep vein thrombosis', 'diagnosis' => 'I82.40'],
            ['title' => 'Active GI bleeding'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
    }

    public function testConflictDoesNotSuggestResolution(): void
    {
        $problems = [
            ['title' => 'Atrial fibrillation'],
            ['title' => 'GI bleed'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
        $description = strtolower($result->conflicts[0]->description);
        $this->assertStringNotContainsString('recommend', $description);
        $this->assertStringNotContainsString('prescribe', $description);
        $this->assertStringNotContainsString('should use', $description);
        $this->assertStringNotContainsString('switch to', $description);
    }

    public function testHypertensionAndAsthmaDetectsConflict(): void
    {
        $problems = [
            ['title' => 'Essential hypertension', 'diagnosis' => 'I10'],
            ['title' => 'Reactive airway disease'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
    }

    public function testChronicPainAndCkdDetectsConflict(): void
    {
        $problems = [
            ['title' => 'Chronic pain syndrome'],
            ['title' => 'Chronic kidney disease'],
        ];

        $result = $this->checker->check($problems);

        $this->assertCount(1, $result->conflicts);
    }
}
