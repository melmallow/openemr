<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class ImmunizationsTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_immunizations';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_immunizations',
            'description'  => 'Retrieve the immunization record for the current patient, including vaccine name, date administered, lot number, and administering provider.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getImmunizations($patientUuid);
    }
}
