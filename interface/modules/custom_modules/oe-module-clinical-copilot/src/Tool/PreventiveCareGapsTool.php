<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class PreventiveCareGapsTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_preventive_care_gaps';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_preventive_care_gaps',
            'description'  => 'Identify overdue preventive care items for the current patient based on age, sex, and problem list, including immunizations, cancer screenings, and annual labs per USPSTF and CDC guidelines.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getPreventiveCareGaps($patientUuid);
    }
}
