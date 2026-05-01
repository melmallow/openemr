<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Briefing\BriefingEnricher;
use PHPUnit\Framework\TestCase;

final class BriefingEnricherTest extends TestCase
{
    private BriefingEnricher $enricher;

    protected function setUp(): void
    {
        $this->enricher = new BriefingEnricher(new \DateTimeImmutable('2026-04-30'));
    }

    public function testEncounterGapWarningPrependedToContent(): void
    {
        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2020-01-15 10:00:00']]],
            'get_problem_list' => ['entries' => []],
            'get_active_medications' => ['entries' => []],
        ];

        $result = $this->enricher->enrich($toolResults);

        $this->assertStringContainsString('WARNING: Last visit was 2020-01-15', $result->prependSections[0]);
    }

    public function testClinicalConflictsAppearBeforeOtherContent(): void
    {
        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2026-04-01 10:00:00']]],
            'get_problem_list' => ['entries' => [
                ['title' => 'Atrial fibrillation', 'diagnosis' => 'I48.91'],
                ['title' => 'GI bleed', 'diagnosis' => 'K92.2'],
            ]],
            'get_active_medications' => ['entries' => []],
        ];

        $result = $this->enricher->enrich($toolResults);

        $hasConflict = false;
        foreach ($result->prependSections as $section) {
            if (str_contains($section, 'Clinical Conflicts')) {
                $hasConflict = true;
                break;
            }
        }
        $this->assertTrue($hasConflict, 'Clinical Conflicts section should be prepended');
    }

    public function testDataScopeDisclaimerAlwaysAppended(): void
    {
        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2026-04-01 10:00:00']]],
            'get_problem_list' => ['entries' => []],
            'get_active_medications' => ['entries' => []],
        ];

        $result = $this->enricher->enrich($toolResults);

        $this->assertStringContainsString('OpenEMR data only', $result->appendSections[0]);
    }

    public function testMedicationFilterAppliedWhenOverThreshold(): void
    {
        $meds = [];
        for ($i = 0; $i < 50; $i++) {
            $meds[] = ['drug' => 'Med ' . ($i + 1), 'dosage' => '10mg', 'route' => 'oral'];
        }

        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2026-04-01 10:00:00']]],
            'get_problem_list' => ['entries' => []],
            'get_active_medications' => ['entries' => $meds],
        ];

        $result = $this->enricher->enrich($toolResults);

        $this->assertCount(10, $result->filteredMedications);
        $this->assertStringContainsString('Showing 10 of 50', $result->medicationFilterNote);
    }

    public function testMedicationsUnchangedWhenUnderThreshold(): void
    {
        $meds = [];
        for ($i = 0; $i < 10; $i++) {
            $meds[] = ['drug' => 'Med ' . ($i + 1), 'dosage' => '10mg', 'route' => 'oral'];
        }

        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2026-04-01 10:00:00']]],
            'get_problem_list' => ['entries' => []],
            'get_active_medications' => ['entries' => $meds],
        ];

        $result = $this->enricher->enrich($toolResults);

        $this->assertNull($result->filteredMedications);
        $this->assertSame('', $result->medicationFilterNote);
    }

    public function testConflictSectionBeforeEncounterGapWarning(): void
    {
        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2020-01-15 10:00:00']]],
            'get_problem_list' => ['entries' => [
                ['title' => 'Atrial fibrillation'],
                ['title' => 'GI bleed'],
            ]],
            'get_active_medications' => ['entries' => []],
        ];

        $result = $this->enricher->enrich($toolResults);

        // Conflicts should come first in prependSections
        $conflictIdx = null;
        $gapIdx = null;
        foreach ($result->prependSections as $i => $section) {
            if (str_contains($section, 'Clinical Conflicts')) {
                $conflictIdx = $i;
            }
            if (str_contains($section, 'WARNING: Last visit')) {
                $gapIdx = $i;
            }
        }
        $this->assertNotNull($conflictIdx);
        $this->assertNotNull($gapIdx);
        $this->assertLessThan($gapIdx, $conflictIdx, 'Conflicts must appear before encounter gap');
    }

    public function testStalenessWarningsIncludedWhenDataOld(): void
    {
        $toolResults = [
            'get_encounter_history' => ['entries' => [['date' => '2026-04-01 10:00:00']]],
            'get_problem_list' => ['entries' => [
                ['title' => 'Hypertension', 'date_modified' => '2025-01-01'],
            ]],
            'get_active_medications' => ['entries' => [
                ['drug' => 'Lisinopril', 'date_modified' => '2025-01-01'],
            ]],
        ];

        $result = $this->enricher->enrich($toolResults);

        $appendText = implode("\n", $result->appendSections);
        $this->assertStringContainsString('Problem list', $appendText);
        $this->assertStringContainsString('Medication list', $appendText);
    }
}
