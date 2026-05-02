<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Defines Anthropic-format tool specifications for clinical tools and
 * filters them by ACL permissions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class ToolSpecRegistry
{
    /**
     * Return Anthropic-format tool specs for every clinical tool the current
     * user is permitted to call.
     *
     * @return list<array<string, mixed>>
     */
    public function buildPermittedToolSpecs(): array
    {
        return $this->buildAllToolSpecs();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildAllToolSpecs(): array
    {
        $noInput = ['type' => 'object', 'properties' => new \stdClass()];

        $allSpecs = [
            [
                'name'         => 'get_patient_demographics',
                'description'  => 'Retrieve patient demographic information: name, date of birth, age, and sex.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_active_medications',
                'description'  => "Get the patient's current active medications including drug name, dosage, and route.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_problem_list',
                'description'  => "Retrieve the patient's active problem list: diagnoses and chronic conditions.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_allergies',
                'description'  => "Get the patient's recorded allergies, reactions, and severity ratings.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_recent_labs',
                'description'  => 'Retrieve recent lab results including test names, values, units, and abnormal flags.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_vital_signs',
                'description'  => 'Get the most recent vital signs: blood pressure, pulse, temperature, weight, BMI, and SpO2.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_encounter_history',
                'description'  => "Retrieve the patient's recent visit/encounter history: dates and reasons for visits.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_immunizations',
                'description'  => "Get the patient's immunization records: vaccine names and administration dates.",
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'get_preventive_care_gaps',
                'description'  => 'Identify overdue preventive care items: screenings, immunizations, or annual labs.',
                'input_schema' => $noInput,
            ],
            [
                'name'         => 'check_drug_interactions',
                'description'  => "Check for drug-drug interactions between a specified medication and the patient's current active medications.",
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'drug_name' => [
                            'type'        => 'string',
                            'description' => 'The medication name to check interactions for.',
                        ],
                    ],
                    'required' => ['drug_name'],
                ],
            ],
        ];

        return array_values(array_filter(
            $allSpecs,
            static fn (array $spec): bool => CopilotToolAcl::isAllowed($spec['name']),
        ));
    }
}
