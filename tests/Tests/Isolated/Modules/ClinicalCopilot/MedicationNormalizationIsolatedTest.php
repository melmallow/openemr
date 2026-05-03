<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\ClinicalCopilot;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;
use OpenEMR\Modules\ClinicalCopilot\Verification\SourceAttributionChecker;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class MedicationNormalizationIsolatedTest extends TestCase
{
    public function testDedupeMedicationRowsCollapsesSameRxnorm(): void
    {
        $m = new ReflectionMethod(ClinicalDataService::class, 'dedupeMedicationRows');
        $rows = [
            ['rxnorm_drugcode' => '1191', 'drug' => 'Aspirin', 'source_table' => 'prescriptions'],
            ['rxnorm_drugcode' => '1191', 'drug' => 'ASA', 'source_table' => 'lists'],
        ];
        /** @var list<array<string, mixed>> $out */
        $out = $m->invoke(null, $rows);
        $this->assertCount(1, $out);
    }

    public function testNormalizeMedicationForToolStableKeys(): void
    {
        $m = new ReflectionMethod(ClinicalDataService::class, 'normalizeMedicationForTool');
        $row = [
            'source_table' => 'lists',
            'drug' => 'Metformin',
            'rxnorm_drugcode' => '6809',
            'status' => 'active',
            'active' => '1',
            'dosage' => '500 mg',
            'route_title' => 'Oral',
            'date_added' => '2024-01-01',
            'end_date' => null,
            'intent_title' => 'Plan',
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'note' => null,
        ];
        /** @var array<string, mixed> $norm */
        $norm = $m->invoke(null, $row);
        $this->assertSame('lists', $norm['source']);
        $this->assertSame('Metformin', $norm['drug']);
        $this->assertSame('6809', $norm['rxnorm']);
        $this->assertArrayHasKey('route', $norm);
    }

    public function testSourceAttributionFindsNumericClaimInToolResults(): void
    {
        $checker = new SourceAttributionChecker();
        $r = $checker->verify([
            'content' => 'Glucose was 118.',
            'citations' => [['id' => 't1', 'tool' => 'get_recent_labs', 'data' => []]],
            'tool_results' => [
                'get_recent_labs' => ['entries' => [['value_quantity' => '118']]],
            ],
        ]);
        $this->assertSame('passed', $r['status']);
        $this->assertGreaterThan(0, $r['claims_verified']);
    }
}
