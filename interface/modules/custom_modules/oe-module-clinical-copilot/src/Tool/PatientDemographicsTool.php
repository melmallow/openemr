<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class PatientDemographicsTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_patient_demographics';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_patient_demographics',
            'description'  => 'Retrieve demographic information for the current patient, including name, date of birth, sex, and contact details.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getPatientDemographics($patientUuid);
    }
}
