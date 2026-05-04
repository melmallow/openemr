<?php

/**
 * Document storage service — persists uploaded docs and extracted facts into OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class DocumentStorageService implements DocumentStorageServiceInterface
{
    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function storeDocument(string $patientUuid, string $fileBytes, string $docType, string $filename): int
    {
        // In production this would use OpenEMR's Document class to store in the
        // documents table + filesystem. For now, log and return a placeholder ID.
        // Integration with OpenEMR's document system requires the full app context.
        $this->logger->info('Storing document', [
            'patient_uuid' => $patientUuid,
            'doc_type' => $docType,
            'filename' => $filename,
            'size_bytes' => strlen($fileBytes),
        ]);

        // TODO: Replace with actual OpenEMR Document storage when running in full context
        // $doc = new \Document();
        // $doc->createDocument($pid, $category, $filename, $mimeType, $fileBytes);
        // return (int) $doc->get_id();

        return 0;
    }

    public function persistLabResults(string $patientUuid, int $documentId, array $extractedLabs): void
    {
        $results = $extractedLabs['results'] ?? [];
        if (!is_array($results)) {
            return;
        }

        foreach ($results as $result) {
            if (!is_array($result)) {
                continue;
            }
            $this->logger->info('Persisting lab result', [
                'patient_uuid' => $patientUuid,
                'document_id' => $documentId,
                'test_name' => $result['test_name'] ?? 'unknown',
            ]);

            // TODO: Create procedure_result or Observation-equivalent record
            // when running in full OpenEMR context
        }
    }

    public function persistIntakeData(string $patientUuid, int $documentId, array $extractedIntake): void
    {
        $this->logger->info('Persisting intake data', [
            'patient_uuid' => $patientUuid,
            'document_id' => $documentId,
            'has_demographics' => isset($extractedIntake['demographics']),
            'medication_count' => count($extractedIntake['current_medications'] ?? []),
            'allergy_count' => count($extractedIntake['allergies'] ?? []),
        ]);

        // TODO: Update patient demographics, create allergy/medication/problem entries
        // when running in full OpenEMR context
    }
}
