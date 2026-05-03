<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class EncounterHistoryTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_encounter_history';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_encounter_history',
            'description'  => 'Retrieve the encounter history for the current patient, including visit dates, providers, chief complaints, and encounter summaries.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getEncounterHistory($patientUuid);
    }
}
