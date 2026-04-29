<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Tool\AllergyListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ClinicalToolInterface;
use OpenEMR\Modules\ClinicalCopilot\Tool\EncounterHistoryTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ImmunizationsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\LabResultsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\MedicationListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\PatientDemographicsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\PreventiveCareGapsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ProblemListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\VitalSignsTool;

final class ToolExecutor
{
    /** @var array<string, ClinicalToolInterface> */
    private array $tools = [];

    public function __construct()
    {
        foreach ([
            new PatientDemographicsTool(),
            new MedicationListTool(),
            new ProblemListTool(),
            new AllergyListTool(),
            new LabResultsTool(),
            new VitalSignsTool(),
            new EncounterHistoryTool(),
            new ImmunizationsTool(),
            new PreventiveCareGapsTool(),
        ] as $tool) {
            $this->tools[$tool->getName()] = $tool;
        }
    }

    /**
     * @param list<string> $toolNames
     * @return array<string, array<string, mixed>>
     */
    public function execute(string $patientUuid, array $toolNames): array
    {
        $results = [];
        foreach ($toolNames as $toolName) {
            if (!isset($this->tools[$toolName])) {
                continue;
            }
            $results[$toolName] = $this->tools[$toolName]->execute($patientUuid);
        }
        return $results;
    }
}
