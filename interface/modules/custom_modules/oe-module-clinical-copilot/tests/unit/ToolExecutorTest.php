<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutor;
use PHPUnit\Framework\TestCase;

final class ToolExecutorTest extends TestCase
{
    public function testExecuteUnknownToolReturnsEmptyResult(): void
    {
        $executor = new ToolExecutor();
        $result = $executor->execute('test-patient', ['nonexistent_tool']);
        $this->assertSame([], $result);
    }

    public function testGetSchemasReturnsAllToolSchemas(): void
    {
        $executor = new ToolExecutor();
        $schemas = $executor->getSchemas();

        // 10 tools registered: 9 data tools + drug interactions
        $this->assertCount(10, $schemas);

        $names = array_column($schemas, 'name');
        $this->assertContains('get_patient_demographics', $names);
        $this->assertContains('get_active_medications', $names);
        $this->assertContains('get_problem_list', $names);
        $this->assertContains('get_allergies', $names);
        $this->assertContains('get_recent_labs', $names);
        $this->assertContains('get_vital_signs', $names);
        $this->assertContains('get_encounter_history', $names);
        $this->assertContains('get_immunizations', $names);
        $this->assertContains('get_preventive_care_gaps', $names);
        $this->assertContains('check_drug_interactions', $names);

        foreach ($schemas as $schema) {
            $this->assertArrayHasKey('name', $schema);
            $this->assertArrayHasKey('description', $schema);
            $this->assertArrayHasKey('input_schema', $schema);
        }
    }
}
