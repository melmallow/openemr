<?php

/**
 * Interface for persisting documents and extracted facts into OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface DocumentStorageServiceInterface
{
    /**
     * Store the original uploaded document in OpenEMR's document system.
     *
     * @return int The OpenEMR document ID
     */
    public function storeDocument(string $patientUuid, string $fileBytes, string $docType, string $filename): int;

    /**
     * Persist extracted lab results as procedure result records.
     *
     * @param array<string, mixed> $extractedLabs
     */
    public function persistLabResults(string $patientUuid, int $documentId, array $extractedLabs): void;

    /**
     * Persist extracted intake data (demographics, medications, allergies, etc.).
     *
     * @param array<string, mixed> $extractedIntake
     */
    public function persistIntakeData(string $patientUuid, int $documentId, array $extractedIntake): void;

    /**
     * Persist the raw strict-schema extraction JSON for a document.
     *
     * @param array<string, mixed> $extractedData
     */
    public function persistRawExtraction(int $pid, int $documentId, string $docType, array $extractedData): void;

    /**
     * Retrieve all raw extraction JSONs for a patient.
     *
     * @return list<array{document_id: int, doc_type: string, extracted_data: array<string, mixed>}>
     */
    public function getRawExtractions(int $pid): array;

    /**
     * Check if a document has already been extracted (dedup guard).
     */
    public function isDocumentExtracted(int $documentId, int $pid): bool;

    /**
     * Resolve a patient UUID to a numeric pid.
     */
    public function resolvePidFromUuid(string $patientUuid): int;
}
