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
        if (!is_array($results) || $results === []) {
            return;
        }

        // Resolve pid from UUID
        $pid = $this->resolvePidFromUuid($patientUuid);
        if ($pid <= 0) {
            $this->logger->warning('Cannot persist lab results: unable to resolve pid', [
                'patient_uuid' => $patientUuid,
            ]);
            return;
        }

        // Determine earliest collection date from results
        $earliestDate = null;
        foreach ($results as $r) {
            if (!is_array($r)) {
                continue;
            }
            $d = $r['collection_date'] ?? null;
            if (is_string($d) && ($earliestDate === null || $d < $earliestDate)) {
                $earliestDate = $d;
            }
        }
        $collectionDate = $earliestDate ?? date('Y-m-d H:i:s');
        $now = date('Y-m-d H:i:s');

        // 1. Create procedure_order
        $orderId = \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO procedure_order
                (patient_id, date_ordered, date_collected, order_status,
                 history_order, procedure_order_type, activity)
             VALUES (?, ?, ?, 'complete', '1', 'laboratory_test', 1)",
            [$pid, $now, $collectionDate]
        );

        // 2. Create procedure_report
        $reportId = \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO procedure_report
                (procedure_order_id, procedure_order_seq, date_collected,
                 date_report, report_status)
             VALUES (?, 1, ?, ?, 'final')",
            [$orderId, $collectionDate, $now]
        );

        // 3. Create procedure_result per extracted test
        foreach ($results as $result) {
            if (!is_array($result)) {
                continue;
            }
            $abnormal = !empty($result['abnormal_flag']) ? 'yes' : 'no';
            $resultDate = $result['collection_date'] ?? $collectionDate;

            \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                "INSERT INTO procedure_result
                    (procedure_report_id, result_text, result, units, `range`,
                     `date`, abnormal, document_id, result_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'final')",
                [
                    $reportId,
                    $result['test_name'] ?? '',
                    $result['value'] ?? '',
                    $result['unit'] ?? '',
                    $result['reference_range'] ?? '',
                    $resultDate,
                    $abnormal,
                    $documentId,
                ]
            );

            $this->logger->info('Persisted lab result', [
                'patient_uuid' => $patientUuid,
                'document_id' => $documentId,
                'test_name' => $result['test_name'] ?? 'unknown',
                'procedure_report_id' => $reportId,
            ]);
        }
    }

    private function resolvePidFromUuid(string $patientUuid): int
    {
        $row = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT pid FROM patient_data WHERE uuid = ?",
            [\OpenEMR\Common\Uuid\UuidRegistry::uuidToBytes($patientUuid)]
        );

        if ($row === [] || !isset($row[0]['pid'])) {
            return 0;
        }

        return (int) $row[0]['pid'];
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
