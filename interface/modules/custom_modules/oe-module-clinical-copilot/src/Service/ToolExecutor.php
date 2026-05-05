<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Tool\AllergyListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ClinicalToolInterface;
use OpenEMR\Modules\ClinicalCopilot\Tool\DrugInteractionTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\EncounterHistoryTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ImmunizationsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\LabResultsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\MedicationListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\PatientDemographicsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\PreventiveCareGapsTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\ProblemListTool;
use OpenEMR\Modules\ClinicalCopilot\Tool\VitalSignsTool;

final class ToolExecutor implements ToolExecutorInterface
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
            new DrugInteractionTool(),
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
            if (!CopilotToolAcl::isAllowed($toolName)) {
                $results[$toolName] = [
                    'error' => 'forbidden',
                    'message' => 'Insufficient permission for this data source.',
                ];
                continue;
            }
            try {
                $results[$toolName] = $this->tools[$toolName]->execute($patientUuid);
            } catch (\Throwable) {
                $results[$toolName] = [
                    'error' => 'tool_execution_failed',
                    'message' => 'Failed to retrieve data from ' . $toolName,
                ];
            }
        }
        return $results;
    }

    /**
     * Return the Anthropic tool-schema for every registered tool.
     *
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    public function getSchemas(): array
    {
        return array_values(array_map(
            static fn(ClinicalToolInterface $t) => $t->getSchema(),
            $this->tools,
        ));
    }

    /**
     * Run a single tool by name (used by LLM tool-use loop).
     *
     * @return array<string, mixed>
     */
    public function executeOne(string $patientUuid, string $toolName): array
    {
        if (!isset($this->tools[$toolName])) {
            return ['error' => 'unknown_tool', 'message' => $toolName];
        }
        if (!CopilotToolAcl::isAllowed($toolName)) {
            return [
                'error' => 'forbidden',
                'message' => 'Insufficient permission for this data source.',
            ];
        }

        try {
            return $this->tools[$toolName]->execute($patientUuid);
        } catch (\Throwable $e) {
            return [
                'error' => 'tool_execution_failed',
                'message' => 'Failed to retrieve data from ' . $toolName,
            ];
        }
    }

}
