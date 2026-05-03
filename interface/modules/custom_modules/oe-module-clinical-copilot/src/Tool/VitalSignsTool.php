<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class VitalSignsTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_vital_signs';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_vital_signs',
            'description'  => 'Retrieve vital sign readings across all encounters for the current patient, including blood pressure, heart rate, weight, BMI, temperature, and oxygen saturation.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getVitalSigns($patientUuid);
    }
}
