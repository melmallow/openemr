<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class LabResultsTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_recent_labs';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_recent_labs',
            'description'  => 'Retrieve recent laboratory results for the current patient, including test name, value, units, reference range, abnormal flags, and result date.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getRecentLabs($patientUuid);
    }
}
