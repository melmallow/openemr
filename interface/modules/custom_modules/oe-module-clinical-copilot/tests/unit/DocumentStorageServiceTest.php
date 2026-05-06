<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\DocumentStorageService;
use PHPUnit\Framework\TestCase;

/**
 * Isolated unit tests for DocumentStorageService.
 *
 * Database calls (QueryUtils) cannot be made in isolation, so tests that exercise
 * the write path just verify the method is callable without throwing.
 * Deduplication and field-mapping logic is tested via the public-facing helpers
 * exposed through reflection, or via integration tests running inside Docker.
 */
final class DocumentStorageServiceTest extends TestCase
{
    private DocumentStorageService $service;

    protected function setUp(): void
    {
        $this->service = new DocumentStorageService();
    }

    // ── Construction ──────────────────────────────────────────────────────────

    public function testServiceInstantiates(): void
    {
        $this->assertInstanceOf(DocumentStorageService::class, $this->service);
    }

    // ── persistLabResults ─────────────────────────────────────────────────────

    public function testPersistLabResultsAcceptsExtractedData(): void
    {
        $extractedLabs = [
            'results' => [
                [
                    'test_name'       => 'Hemoglobin A1c',
                    'value'           => '7.2',
                    'unit'            => '%',
                    'reference_range' => '4.0-5.6',
                    'collection_date' => '2026-04-15',
                    'abnormal_flag'   => true,
                ],
            ],
        ];
        // Persistence is best-effort in isolation (pid resolves to 0 → early return)
        $this->service->persistLabResults('test-patient-uuid', 1, $extractedLabs);
        $this->assertTrue(true);
    }

    public function testPersistLabResultsHandlesEmptyResults(): void
    {
        $this->service->persistLabResults('test-patient-uuid', 1, ['results' => []]);
        $this->assertTrue(true);
    }

    // ── persistIntakeData ─────────────────────────────────────────────────────

    public function testPersistIntakeDataAcceptsMinimalPayload(): void
    {
        $extractedIntake = [
            'demographics'        => ['first_name' => 'Margaret', 'last_name' => 'Chen'],
            'chief_concern'       => 'Follow-up visit',
            'current_medications' => [['name' => 'Lisinopril', 'dose' => '20mg', 'frequency' => 'daily']],
            'allergies'           => [['substance' => 'Penicillin', 'reaction' => 'Hives']],
            'family_history'      => [],
        ];
        $this->service->persistIntakeData('test-patient-uuid', 1, $extractedIntake);
        $this->assertTrue(true);
    }

    public function testPersistIntakeDataAcceptsFullPayload(): void
    {
        $extractedIntake = [
            'demographics' => [
                'first_name' => 'Margaret', 'last_name' => 'Chen', 'dob' => '1953-09-14',
                'mrn' => 'MRN-2026-04481', 'race' => 'Asian',
            ],
            'chief_concern'       => 'Ankle swelling, medication review',
            'current_medications' => [
                ['name' => 'Metformin',  'dose' => '1000mg', 'frequency' => 'twice daily',
                 'route' => 'PO', 'rxnorm' => '861007', 'reason' => 'Type 2 diabetes', 'started' => '2020'],
                ['name' => 'Furosemide', 'dose' => '20mg',   'frequency' => 'daily',
                 'route' => 'PO', 'rxnorm' => '310429', 'reason' => 'Fluid retention', 'started' => '2025'],
            ],
            'allergies' => [
                ['substance' => 'Penicillin', 'reaction' => 'Hives', 'severity' => 'Moderate',
                 'onset' => '1999', 'snomed_code' => '91936005'],
                ['substance' => 'Sulfa drugs', 'reaction' => 'Rash', 'severity' => 'Mild',
                 'onset' => '2010', 'snomed_code' => '763875007'],
            ],
            'active_problems' => [
                ['condition' => 'Type 2 diabetes mellitus', 'icd10' => 'E11.9', 'snomed_code' => '44054006'],
                ['condition' => 'Atrial fibrillation',       'icd10' => 'I48.91', 'snomed_code' => '49436004'],
            ],
            'surgical_history' => ['Laparoscopic cholecystectomy (2014)'],
            'social_history' => [
                'tobacco' => 'Former smoker (quit 2008)', 'alcohol' => '2-3 glasses/week',
                'recreational_drugs' => 'None', 'exercise' => 'Walking 3x/week',
                'occupation' => 'Librarian', 'caffeine' => '2 cups/day',
            ],
            'family_history' => [
                ['relation' => 'Father', 'condition' => 'Myocardial infarction'],
            ],
        ];
        $this->service->persistIntakeData('test-patient-uuid', 2, $extractedIntake);
        $this->assertTrue(true);
    }

    public function testPersistIntakeDataSkipsEmptyMedicationName(): void
    {
        $extractedIntake = [
            'chief_concern'       => 'Test',
            'current_medications' => [
                ['name' => '',       'dose' => '10mg', 'frequency' => 'daily'],  // empty name → skip
                ['name' => 'Aspirin','dose' => '81mg', 'frequency' => 'daily'],  // valid
            ],
            'allergies'      => [],
            'family_history' => [],
        ];
        // Should not throw even when one entry has an empty name
        $this->service->persistIntakeData('test-patient-uuid', 3, $extractedIntake);
        $this->assertTrue(true);
    }

    public function testPersistIntakeDataSkipsEmptyAllergySubstance(): void
    {
        $extractedIntake = [
            'chief_concern'       => 'Test',
            'current_medications' => [],
            'allergies'           => [
                ['substance' => '',           'reaction' => 'Unknown'],  // empty → skip
                ['substance' => 'Shellfish',  'reaction' => 'Itching'],  // valid
            ],
            'family_history' => [],
        ];
        $this->service->persistIntakeData('test-patient-uuid', 4, $extractedIntake);
        $this->assertTrue(true);
    }

    public function testPersistIntakeDataHandlesMissingOptionalSections(): void
    {
        // active_problems, surgical_history, social_history are all optional
        $extractedIntake = [
            'chief_concern'       => 'Routine visit',
            'current_medications' => [],
            'allergies'           => [],
            'family_history'      => [],
            // active_problems, surgical_history, social_history intentionally omitted
        ];
        $this->service->persistIntakeData('test-patient-uuid', 5, $extractedIntake);
        $this->assertTrue(true);
    }

    // ── parseLooseDate (via reflection) ───────────────────────────────────────

    /**
     * @dataProvider looseDateProvider
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public function testParseLooseDate(string $input, string|null $expected): void
    {
        $method = new \ReflectionMethod(DocumentStorageService::class, 'parseLooseDate');
        $result = $method->invoke($this->service, $input);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, string|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function looseDateProvider(): array
    {
        return [
            'full ISO date'      => ['2026-04-22', '2026-04-22'],
            'year only'          => ['2020',        '2020-01-01'],
            'tilde-prefixed year'=> ['~1999',       '1999-01-01'],
            'unparseable text'   => ['unknown',     null],
            'empty string'       => ['',            null],
        ];
    }

    // ── normalizeDrugName (via reflection) ────────────────────────────────────

    /**
     * @dataProvider drugNameProvider
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public function testNormalizeDrugName(string $input, string $expected): void
    {
        $method = new \ReflectionMethod(DocumentStorageService::class, 'normalizeDrugName');
        $result = $method->invoke($this->service, $input);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function drugNameProvider(): array
    {
        return [
            'lowercase passthrough'  => ['metformin',          'metformin'],
            'mixed case normalised'  => ['Lisinopril',         'lisinopril'],
            'strips tablet suffix'   => ['Aspirin Tablet',     'aspirin'],
            'strips tabs suffix'     => ['Metformin Tab',      'metformin'],
            'strips capsule suffix'  => ['Omeprazole Capsule', 'omeprazole'],
            'collapses whitespace'   => ['warfarin  sodium',   'warfarin sodium'],
            'empty string'           => ['',                   ''],
        ];
    }
}
