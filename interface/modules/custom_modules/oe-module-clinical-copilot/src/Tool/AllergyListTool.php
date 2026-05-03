<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class AllergyListTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_allergies';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_allergies',
            'description'  => 'Retrieve the allergy list for the current patient, including allergen name, reaction type, severity, and date documented.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getAllergies($patientUuid);
    }
}
