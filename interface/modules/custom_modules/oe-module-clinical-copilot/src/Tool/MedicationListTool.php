<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class MedicationListTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_active_medications';
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getActiveMedications($patientUuid);
    }
}
