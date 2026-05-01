<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Briefing\MedicationFilter;
use PHPUnit\Framework\TestCase;

final class MedicationFilterTest extends TestCase
{
    private MedicationFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new MedicationFilter();
    }

    public function testUnderThresholdReturnsAllMedsNoFilterNote(): void
    {
        $meds = $this->makeMeds(10);

        $result = $this->filter->filter($meds, null);

        $this->assertCount(10, $result->medications);
        $this->assertSame('', $result->filterNote);
        $this->assertFalse($result->wasFiltered);
    }

    public function testExactlyAtThresholdReturnsAllMedsNoFilterNote(): void
    {
        $meds = $this->makeMeds(15);

        $result = $this->filter->filter($meds, null);

        $this->assertCount(15, $result->medications);
        $this->assertFalse($result->wasFiltered);
    }

    public function testOverThresholdReturnsLimitedSubset(): void
    {
        $meds = $this->makeMeds(50);

        $result = $this->filter->filter($meds, null);

        $this->assertCount(10, $result->medications);
        $this->assertTrue($result->wasFiltered);
    }

    public function testFilterNoteStatesCountsWhenFiltered(): void
    {
        $meds = $this->makeMeds(50);

        $result = $this->filter->filter($meds, null);

        $this->assertStringContainsString('Showing 10 of 50', $result->filterNote);
    }

    public function testFilterNoteTellsHowToGetFullList(): void
    {
        $meds = $this->makeMeds(50);

        $result = $this->filter->filter($meds, null);

        $this->assertStringContainsString('show me the full medication list', $result->filterNote);
    }

    public function testRecentlyChangedMedicationAlwaysIncluded(): void
    {
        $meds = $this->makeMeds(50);
        // Add a recently changed med at position 49
        $meds[49]['drug'] = 'RecentlyChanged Drug';
        $meds[49]['date_modified'] = '2026-04-29';

        $result = $this->filter->filter($meds, '2026-04-01');

        $drugs = array_column($result->medications, 'drug');
        $this->assertContains('RecentlyChanged Drug', $drugs);
    }

    public function testHighRiskDrugAlwaysIncluded(): void
    {
        $meds = $this->makeMeds(50);
        // Place high-risk drugs at end positions
        $meds[45]['drug'] = 'Warfarin 5mg';
        $meds[46]['drug'] = 'Insulin Glargine 100u/ml';
        $meds[47]['drug'] = 'Oxycodone 10mg';
        $meds[48]['drug'] = 'Tacrolimus 1mg';
        $meds[49]['drug'] = 'Digoxin 0.25mg';

        $result = $this->filter->filter($meds, null);

        $drugs = array_column($result->medications, 'drug');
        $this->assertContains('Warfarin 5mg', $drugs);
        $this->assertContains('Insulin Glargine 100u/ml', $drugs);
        $this->assertContains('Oxycodone 10mg', $drugs);
        $this->assertContains('Tacrolimus 1mg', $drugs);
        $this->assertContains('Digoxin 0.25mg', $drugs);
    }

    public function testFilterNoteNeverAbsentWhenFilteringOccurred(): void
    {
        $meds = $this->makeMeds(20);

        $result = $this->filter->filter($meds, null);

        $this->assertTrue($result->wasFiltered);
        $this->assertNotSame('', $result->filterNote);
    }

    public function testAnticoagulantAlwaysIncluded(): void
    {
        $meds = $this->makeMeds(50);
        $meds[49]['drug'] = 'Apixaban 5mg';

        $result = $this->filter->filter($meds, null);

        $drugs = array_column($result->medications, 'drug');
        $this->assertContains('Apixaban 5mg', $drugs);
    }

    public function testLithiumAlwaysIncluded(): void
    {
        $meds = $this->makeMeds(50);
        $meds[49]['drug'] = 'Lithium Carbonate 300mg';

        $result = $this->filter->filter($meds, null);

        $drugs = array_column($result->medications, 'drug');
        $this->assertContains('Lithium Carbonate 300mg', $drugs);
    }

    public function testAntiseizureAlwaysIncluded(): void
    {
        $meds = $this->makeMeds(50);
        $meds[49]['drug'] = 'Phenytoin 100mg';

        $result = $this->filter->filter($meds, null);

        $drugs = array_column($result->medications, 'drug');
        $this->assertContains('Phenytoin 100mg', $drugs);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    private function makeMeds(int $count): array
    {
        $meds = [];
        for ($i = 0; $i < $count; $i++) {
            $meds[] = [
                'drug' => 'Generic Med ' . ($i + 1),
                'rxnorm' => null,
                'status' => 'active',
                'dosage' => '10mg',
                'route' => 'oral',
                'start_date' => '2025-01-01',
                'date_modified' => null,
            ];
        }
        return $meds;
    }
}
