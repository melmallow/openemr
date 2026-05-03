<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PatientDataFormatter — verifies labeled context section output.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissa@example.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class PatientDataFormatterTest extends TestCase
{
    private PatientDataFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new PatientDataFormatter();
    }

    public function testFormatProducesLabeledSections(): void
    {
        $toolResults = [
            'get_active_medications' => [
                'entries' => [
                    ['drug' => 'Lisinopril', 'dosage' => '10mg', 'route' => 'oral'],
                ],
            ],
            'get_recent_labs' => [
                'entries' => [
                    ['result_text' => 'HbA1c', 'result' => '6.5', 'units' => '%'],
                ],
            ],
        ];

        $output = $this->formatter->format($toolResults);

        $this->assertStringContainsString('[PATIENT_DATA:medications]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:labs]', $output);
        $this->assertStringContainsString('Lisinopril', $output);
        $this->assertStringContainsString('HbA1c', $output);
    }

    public function testFormatSkipsErrorResults(): void
    {
        $toolResults = [
            'get_active_medications' => [
                'error' => 'Service unavailable',
            ],
            'get_recent_labs' => [
                'entries' => [
                    ['result_text' => 'Glucose', 'result' => '95', 'units' => 'mg/dL'],
                ],
            ],
        ];

        $output = $this->formatter->format($toolResults);

        $this->assertStringNotContainsString('[PATIENT_DATA:medications]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:labs]', $output);
    }

    public function testFormatEmptyEntriesShowsNoneOnFile(): void
    {
        $toolResults = [
            'get_allergies' => [
                'entries' => [],
            ],
        ];

        $output = $this->formatter->format($toolResults);

        $this->assertStringContainsString('[PATIENT_DATA:allergies]', $output);
        $this->assertStringContainsString('None on file', $output);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sectionNameProvider(): array
    {
        return [
            'demographics' => ['get_patient_demographics', 'demographics'],
            'medications' => ['get_active_medications', 'medications'],
            'problems' => ['get_problem_list', 'problems'],
            'allergies' => ['get_allergies', 'allergies'],
            'labs' => ['get_recent_labs', 'labs'],
            'vitals' => ['get_vital_signs', 'vitals'],
            'encounters' => ['get_encounter_history', 'encounters'],
            'immunizations' => ['get_immunizations', 'immunizations'],
            'preventive_care_gaps' => ['get_preventive_care_gaps', 'preventive_care_gaps'],
            'drug_interactions' => ['check_drug_interactions', 'drug_interactions'],
        ];
    }

    #[DataProvider('sectionNameProvider')]
    public function testSectionNameMapping(string $toolName, string $expectedLabel): void
    {
        $toolResults = [
            $toolName => ['entries' => []],
        ];

        // Demographics doesn't use 'entries', give it a basic structure
        if ($toolName === 'get_patient_demographics') {
            $toolResults[$toolName] = ['fname' => 'Test', 'lname' => 'Patient', 'DOB' => '1990-01-01', 'sex' => 'Male'];
        }

        $output = $this->formatter->format($toolResults);

        $this->assertStringContainsString('[PATIENT_DATA:' . $expectedLabel . ']', $output);
    }
}
