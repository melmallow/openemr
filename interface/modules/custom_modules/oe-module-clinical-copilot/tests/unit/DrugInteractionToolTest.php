<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Tool\DrugInteractionTool;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class DrugInteractionToolTest extends TestCase
{
    private ClinicalDataServiceInterface&MockObject $dataService;
    private RxNavInteractionServiceInterface&MockObject $interactionService;
    private DrugInteractionTool $tool;

    protected function setUp(): void
    {
        $this->dataService = $this->createMock(ClinicalDataServiceInterface::class);
        $this->interactionService = $this->createMock(RxNavInteractionServiceInterface::class);
        $this->tool = new DrugInteractionTool($this->dataService, $this->interactionService);
    }

    public function testGetNameReturnsCorrectIdentifier(): void
    {
        $this->assertSame('check_drug_interactions', $this->tool->getName());
    }

    public function testGetSchemaReturnsAnthropicToolDefinition(): void
    {
        $schema = $this->tool->getSchema();

        $this->assertSame('check_drug_interactions', $schema['name']);
        $this->assertNotEmpty($schema['description']);
        $this->assertSame('object', $schema['input_schema']['type']);
    }

    public function testExecuteReturnsInteractions(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'entries' => [
                ['drug' => 'Loratadine', 'rxnorm' => '7078'],
                ['drug' => 'Ketoconazole', 'rxnorm' => '6135'],
            ],
        ]);

        $expectedResult = [
            'queried_drug' => null,
            'medications_checked' => ['Loratadine', 'Ketoconazole'],
            'medications_skipped' => [],
            'interactions' => [
                [
                    'severity' => 'major',
                    'drug_a' => 'Loratadine',
                    'drug_b' => 'Ketoconazole',
                    'description' => 'May increase loratadine levels.',
                    'source' => 'DrugBank',
                ],
            ],
        ];

        $this->interactionService->method('checkInteractions')->willReturn($expectedResult);

        $result = $this->tool->execute('patient-uuid-123');

        $this->assertSame($expectedResult, $result);
    }

    public function testExecuteHandlesNoMedications(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'entries' => [],
        ]);

        $result = $this->tool->execute('patient-uuid-123');

        $this->assertSame([], $result['interactions']);
        $this->assertSame([], $result['medications_checked']);
    }

    public function testExecuteHandlesMedicationFetchError(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'error' => 'forbidden',
            'message' => 'Insufficient permission.',
        ]);

        $result = $this->tool->execute('patient-uuid-123');

        $this->assertArrayHasKey('error', $result);
    }

    public function testExecutePassesRxnormCodesToService(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'entries' => [
                ['drug' => 'Loratadine', 'rxnorm' => '7078'],
                ['drug' => 'Norgestimate', 'rxnorm' => null],
            ],
        ]);

        $this->interactionService->expects($this->once())
            ->method('checkInteractions')
            ->with($this->callback(function (array $meds): bool {
                /** @var list<array{drug: string, rxcui: ?string}> $meds */
                return $meds[0]['drug'] === 'Loratadine'
                    && $meds[0]['rxcui'] === '7078'
                    && $meds[1]['drug'] === 'Norgestimate'
                    && $meds[1]['rxcui'] === null;
            }))
            ->willReturn([
                'queried_drug' => null,
                'medications_checked' => ['Loratadine', 'Norgestimate'],
                'medications_skipped' => [],
                'interactions' => [],
            ]);

        $this->tool->execute('patient-uuid-123');
    }
}
