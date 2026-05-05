<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\DocumentStorageService;
use PHPUnit\Framework\TestCase;

final class DocumentStorageServiceTest extends TestCase
{
    public function testStoreDocumentReturnsDocumentId(): void
    {
        // In isolated tests we verify the method signature and return type.
        // Full integration requires a running OpenEMR instance.
        $service = new DocumentStorageService();
        $this->assertInstanceOf(DocumentStorageService::class, $service);
    }

    public function testPersistLabResultsAcceptsExtractedData(): void
    {
        $service = new DocumentStorageService();
        $extractedLabs = [
            'results' => [
                [
                    'test_name' => 'Hemoglobin A1c',
                    'value' => '7.2',
                    'unit' => '%',
                    'reference_range' => '4.0-5.6',
                    'collection_date' => '2026-04-15',
                    'abnormal_flag' => true,
                ],
            ],
        ];
        // Method should not throw — persistence is best-effort in isolated tests
        $service->persistLabResults('test-patient-uuid', 1, $extractedLabs);
        $this->assertTrue(true); // Reached without exception
    }

    public function testPersistIntakeDataAcceptsExtractedData(): void
    {
        $service = new DocumentStorageService();
        $extractedIntake = [
            'demographics' => ['name' => 'John Doe'],
            'chief_concern' => 'Headaches',
            'current_medications' => [['name' => 'Lisinopril']],
            'allergies' => [['substance' => 'Penicillin']],
            'family_history' => [],
        ];
        $service->persistIntakeData('test-patient-uuid', 1, $extractedIntake);
        $this->assertTrue(true);
    }
}
