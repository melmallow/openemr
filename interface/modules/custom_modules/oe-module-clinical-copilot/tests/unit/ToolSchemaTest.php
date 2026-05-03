<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolSchemaTest extends TestCase
{
    /**
     * @return array<string, array{ClinicalToolInterface}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function toolProvider(): array
    {
        return [
            'demographics' => [new PatientDemographicsTool()],
            'medications' => [new MedicationListTool()],
            'problems' => [new ProblemListTool()],
            'allergies' => [new AllergyListTool()],
            'labs' => [new LabResultsTool()],
            'vitals' => [new VitalSignsTool()],
            'encounters' => [new EncounterHistoryTool()],
            'immunizations' => [new ImmunizationsTool()],
            'preventive_care' => [new PreventiveCareGapsTool()],
            'drug_interactions' => [new DrugInteractionTool()],
        ];
    }

    #[DataProvider('toolProvider')]
    public function testSchemaHasRequiredFields(ClinicalToolInterface $tool): void
    {
        $schema = $tool->getSchema();

        self::assertArrayHasKey('name', $schema);
        self::assertArrayHasKey('description', $schema);
        self::assertArrayHasKey('input_schema', $schema);
        self::assertSame($tool->getName(), $schema['name']);
        self::assertNotEmpty($schema['description']);
        self::assertSame('object', $schema['input_schema']['type']);
    }
}
