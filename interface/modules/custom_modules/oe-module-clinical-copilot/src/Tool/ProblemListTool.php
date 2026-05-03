<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;

final class ProblemListTool implements ClinicalToolInterface
{
    public function __construct(private readonly ClinicalDataService $dataService = new ClinicalDataService())
    {
    }

    public function getName(): string
    {
        return 'get_problem_list';
    }

    public function getSchema(): array
    {
        return [
            'name'         => 'get_problem_list',
            'description'  => 'Retrieve the active problem list for the current patient, including diagnoses, chronic conditions, and their onset dates.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
        ];
    }

    public function execute(string $patientUuid): array
    {
        return $this->dataService->getProblemList($patientUuid);
    }
}
