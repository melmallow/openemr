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
            $comments = isset($result['source_citation']) && is_array($result['source_citation'])
                ? json_encode($result['source_citation'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null;

            \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                "INSERT INTO procedure_result
                    (procedure_report_id, result_text, result, units, `range`,
                     `date`, abnormal, document_id, result_status, comments)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'final', ?)",
                [
                    $reportId,
                    $result['test_name'] ?? '',
                    $result['value'] ?? '',
                    $result['unit'] ?? '',
                    $result['reference_range'] ?? '',
                    $resultDate,
                    $abnormal,
                    $documentId,
                    $comments,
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

    public function persistRawExtraction(int $pid, int $documentId, string $docType, array $extractedData): void
    {
        $json = json_encode($extractedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $marker = '[copilot:raw_extraction:doc_id:' . $documentId . ']';

        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO lists (pid, type, title, begdate, `date`, comments, activity, `user`)
             VALUES (?, 'copilot_raw_extraction', ?, NOW(), NOW(), ?, 1, 'copilot')",
            [$pid, $docType . ':' . $documentId, $marker . "\n" . $json]
        );
    }

    public function getRawExtractions(int $pid): array
    {
        $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT title, comments
             FROM lists
             WHERE pid = ? AND type = 'copilot_raw_extraction' AND activity = 1
             ORDER BY id DESC",
            [$pid]
        );

        $result = [];
        foreach ($rows as $row) {
            $title = $row['title'] ?? '';
            $comments = $row['comments'] ?? '';
            // title format: "doc_type:document_id"
            $parts = explode(':', $title, 2);
            $docType = $parts[0] ?? '';
            $docId = (int) ($parts[1] ?? 0);
            // comments: first line is marker, rest is JSON
            $lines = explode("\n", $comments, 2);
            $json = $lines[1] ?? '';
            $decoded = json_decode($json, true);
            if (!is_array($decoded)) {
                continue;
            }
            $result[] = [
                'document_id' => $docId,
                'doc_type' => $docType,
                'extracted_data' => $decoded,
            ];
        }

        return $result;
    }

    public function isDocumentExtracted(int $documentId, int $pid): bool
    {
        // Check labs: procedure_result rows linked to this document
        $labRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT COUNT(*) AS cnt FROM procedure_result WHERE document_id = ?",
            [$documentId]
        );
        if (isset($labRows[0]['cnt']) && (int) $labRows[0]['cnt'] > 0) {
            return true;
        }

        // Check intake: lists rows with the copilot extraction marker
        $marker = '%[copilot:extracted:doc_id:' . $documentId . ']%';
        $listRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT COUNT(*) AS cnt FROM lists WHERE pid = ? AND comments LIKE ?",
            [$pid, $marker]
        );
        if (isset($listRows[0]['cnt']) && (int) $listRows[0]['cnt'] > 0) {
            return true;
        }

        // Check raw extraction store
        $rawMarker = '%[copilot:raw_extraction:doc_id:' . $documentId . ']%';
        $rawRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT COUNT(*) AS cnt FROM lists WHERE pid = ? AND type = 'copilot_raw_extraction' AND comments LIKE ?",
            [$pid, $rawMarker]
        );
        if (isset($rawRows[0]['cnt']) && (int) $rawRows[0]['cnt'] > 0) {
            return true;
        }

        return false;
    }

    public function resolvePidFromUuid(string $patientUuid): int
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
        $pid = $this->resolvePidFromUuid($patientUuid);
        if ($pid <= 0) {
            $this->logger->warning('Cannot persist intake data: unable to resolve pid', [
                'patient_uuid' => $patientUuid,
            ]);
            return;
        }

        $now   = date('Y-m-d H:i:s');
        $marker = '[copilot:extracted:doc_id:' . $documentId . ']';

        // Build a JSON citation string from the form-level source_citation
        $citationJson = '';
        $sourceCitation = $extractedIntake['source_citation'] ?? null;
        if (is_array($sourceCitation)) {
            $citationJson = json_encode($sourceCitation, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $counts = ['allergies' => 0, 'medications' => 0, 'problems' => 0,
                   'family_history' => 0, 'social_history' => false];

        // ── Allergies ─────────────────────────────────────────────────────────
        foreach ((array) ($extractedIntake['allergies'] ?? []) as $allergy) {
            if (!is_array($allergy)) {
                continue;
            }
            $substance = trim((string) ($allergy['substance'] ?? ''));
            if ($substance === '') {
                continue;
            }
            if ($this->allergyExists($pid, $substance)) {
                $this->logger->info('Skipping duplicate allergy', [
                    'pid' => $pid, 'substance' => $substance,
                ]);
                continue;
            }
            $this->insertAllergy($pid, $allergy, $now, $marker, $citationJson);
            ++$counts['allergies'];
        }

        // ── Medications ───────────────────────────────────────────────────────
        foreach ((array) ($extractedIntake['current_medications'] ?? []) as $med) {
            if (!is_array($med)) {
                continue;
            }
            $name   = trim((string) ($med['name'] ?? ''));
            $rxnorm = trim((string) ($med['rxnorm'] ?? ''));
            if ($name === '') {
                continue;
            }
            if ($this->medicationExists($pid, $name, $rxnorm)) {
                $this->logger->info('Skipping duplicate medication', [
                    'pid' => $pid, 'name' => $name, 'rxnorm' => $rxnorm,
                ]);
                continue;
            }
            $this->insertMedication($pid, $med, $now, $marker, $citationJson);
            ++$counts['medications'];
        }

        // ── Active problems ───────────────────────────────────────────────────
        foreach ((array) ($extractedIntake['active_problems'] ?? []) as $problem) {
            if (!is_array($problem)) {
                continue;
            }
            $condition = trim((string) ($problem['condition'] ?? ''));
            $icd10     = trim((string) ($problem['icd10'] ?? ''));
            if ($condition === '') {
                continue;
            }
            if ($this->problemExists($pid, $condition, $icd10)) {
                $this->logger->info('Skipping duplicate problem', [
                    'pid' => $pid, 'condition' => $condition,
                ]);
                continue;
            }
            $this->insertProblem($pid, $problem, $now, $marker, $citationJson);
            ++$counts['problems'];
        }

        // ── Family history ────────────────────────────────────────────────────
        foreach ((array) ($extractedIntake['family_history'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $condition = trim((string) ($entry['condition'] ?? ''));
            $relation  = trim((string) ($entry['relation'] ?? ''));
            if ($condition === '') {
                continue;
            }
            if ($this->familyHistoryExists($pid, $condition, $relation)) {
                $this->logger->info('Skipping duplicate family history', [
                    'pid' => $pid, 'condition' => $condition, 'relation' => $relation,
                ]);
                continue;
            }
            $this->insertFamilyHistory($pid, $entry, $now, $marker, $citationJson);
            ++$counts['family_history'];
        }

        // ── Social history — upsert (one row per patient) ─────────────────────
        $socialHistory = $extractedIntake['social_history'] ?? null;
        if (is_array($socialHistory) && $socialHistory !== []) {
            $this->upsertSocialHistory($pid, $socialHistory);
            $counts['social_history'] = true;
        }

        $this->logger->info('Persisted intake data', array_merge(
            ['patient_uuid' => $patientUuid, 'document_id' => $documentId],
            $counts,
        ));
    }

    // ── Deduplication helpers ─────────────────────────────────────────────────

    /**
     * Returns true if an active allergy for this substance already exists in `lists`.
     */
    private function allergyExists(int $pid, string $substance): bool
    {
        $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT 1 FROM lists
             WHERE pid = ? AND type = 'allergy' AND activity = 1
               AND LOWER(title) = LOWER(?)
             LIMIT 1",
            [$pid, $substance]
        );
        return $rows !== [];
    }

    /**
     * Returns true if a matching medication already exists in `prescriptions` or `lists`.
     *
     * Dedup priority (mirrors ClinicalDataService::medicationDedupeKey):
     *   1. RxNorm code — most reliable; avoids brand/generic confusion.
     *   2. Normalized drug name — case-insensitive, strips dosage-form suffixes.
     */
    private function medicationExists(int $pid, string $name, string $rxnorm): bool
    {
        // 1. RxNorm match in prescriptions
        if ($rxnorm !== '') {
            $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT 1 FROM prescriptions
                 WHERE patient_id = ? AND rxnorm_drugcode = ? AND active = 1
                 LIMIT 1",
                [$pid, $rxnorm]
            );
            if ($rows !== []) {
                return true;
            }
        }

        // 2. Normalized name match in prescriptions
        $normalized = $this->normalizeDrugName($name);
        if ($normalized !== '') {
            $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT 1 FROM prescriptions
                 WHERE patient_id = ? AND active = 1
                   AND LOWER(drug) LIKE ?
                 LIMIT 1",
                [$pid, $normalized . '%']
            );
            if ($rows !== []) {
                return true;
            }
        }

        // 3. Normalized name match in lists (medications added outside prescriptions)
        if ($normalized !== '') {
            $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT 1 FROM lists
                 WHERE pid = ? AND type = 'medication' AND activity = 1
                   AND LOWER(title) LIKE ?
                 LIMIT 1",
                [$pid, $normalized . '%']
            );
            if ($rows !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true if a matching active medical problem already exists in `lists`.
     *
     * Dedup priority:
     *   1. ICD-10 code — if present on both sides.
     *   2. Normalized condition title.
     */
    private function problemExists(int $pid, string $condition, string $icd10): bool
    {
        if ($icd10 !== '') {
            $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT 1 FROM lists
                 WHERE pid = ? AND type = 'medical_problem' AND activity = 1
                   AND diagnosis = ?
                 LIMIT 1",
                [$pid, $icd10]
            );
            if ($rows !== []) {
                return true;
            }
        }

        $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT 1 FROM lists
             WHERE pid = ? AND type = 'medical_problem' AND activity = 1
               AND LOWER(title) = LOWER(?)
             LIMIT 1",
            [$pid, $condition]
        );
        return $rows !== [];
    }

    /**
     * Returns true if a matching family history entry already exists in `lists`.
     */
    private function familyHistoryExists(int $pid, string $condition, string $relation): bool
    {
        $rows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT 1 FROM lists
             WHERE pid = ? AND type = 'family_history'
               AND LOWER(title) = LOWER(?)
               AND LOWER(comments) LIKE ?
             LIMIT 1",
            [$pid, $condition, strtolower($relation) . '%']
        );
        return $rows !== [];
    }

    // ── Insert helpers ────────────────────────────────────────────────────────

    /**
     * Insert an allergy row into `lists` with severity and onset populated.
     *
     * @param array<string, mixed> $allergy
     */
    private function insertAllergy(int $pid, array $allergy, string $now, string $marker, string $citationJson = ''): void
    {
        $substance = trim((string) ($allergy['substance'] ?? ''));
        $reaction  = trim((string) ($allergy['reaction']  ?? ''));
        $severity  = trim((string) ($allergy['severity']  ?? ''));
        // `onset` from the intake form is a free-text year/date — store as begdate where parseable.
        $onsetRaw  = trim((string) ($allergy['onset'] ?? ''));
        $begdate   = $this->parseLooseDate($onsetRaw) ?? $now;

        $comments = $reaction !== '' ? $reaction . ' ' . $marker : $marker;
        if ($citationJson !== '') {
            $comments .= "\n" . $citationJson;
        }

        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO lists
                (pid, type, title, begdate, `date`, severity_al, comments, activity, `user`)
             VALUES (?, 'allergy', ?, ?, ?, ?, ?, 1, 'copilot')",
            [$pid, $substance, $begdate, $now, $severity, $comments]
        );
    }

    /**
     * Insert a medication row into `prescriptions` with all available fields.
     *
     * @param array<string, mixed> $med
     */
    private function insertMedication(int $pid, array $med, string $now, string $marker, string $citationJson = ''): void
    {
        $name      = trim((string) ($med['name']      ?? ''));
        $dose      = trim((string) ($med['dose']      ?? ''));
        $frequency = trim((string) ($med['frequency'] ?? ''));
        $route     = trim((string) ($med['route']     ?? ''));
        $rxnorm    = trim((string) ($med['rxnorm']    ?? ''));
        $reason    = trim((string) ($med['reason']    ?? ''));   // maps to `indication`
        $startedRaw = trim((string) ($med['started']  ?? ''));   // maps to `start_date`
        $startDate  = $this->parseLooseDate($startedRaw) ?? $now;

        $note = $marker;
        if ($citationJson !== '') {
            $note .= "\n" . $citationJson;
        }

        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO prescriptions
                (patient_id, drug, dosage, route, rxnorm_drugcode,
                 indication, start_date, date_added, note, active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)",
            [$pid, $name, $dose . ($frequency !== '' ? ' ' . $frequency : ''),
             $route, $rxnorm !== '' ? $rxnorm : null,
             $reason !== '' ? $reason : null,
             $startDate, $now, $note]
        );
    }

    /**
     * Insert an active medical problem into `lists` with ICD-10 code in `diagnosis`.
     *
     * @param array<string, mixed> $problem
     */
    private function insertProblem(int $pid, array $problem, string $now, string $marker, string $citationJson = ''): void
    {
        $condition = trim((string) ($problem['condition']   ?? ''));
        $icd10     = trim((string) ($problem['icd10']       ?? ''));
        $snomed    = trim((string) ($problem['snomed_code'] ?? ''));

        $comments = $snomed !== '' ? 'SNOMED:' . $snomed . ' ' . $marker : $marker;
        if ($citationJson !== '') {
            $comments .= "\n" . $citationJson;
        }

        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO lists
                (pid, type, title, diagnosis, begdate, `date`, comments, activity, `user`)
             VALUES (?, 'medical_problem', ?, ?, ?, ?, ?, 1, 'copilot')",
            [$pid, $condition, $icd10 !== '' ? $icd10 : null, $now, $now, $comments]
        );
    }

    /**
     * Insert a family history entry into `lists`.
     *
     * @param array<string, mixed> $entry
     */
    private function insertFamilyHistory(int $pid, array $entry, string $now, string $marker, string $citationJson = ''): void
    {
        $condition = trim((string) ($entry['condition'] ?? ''));
        $relation  = trim((string) ($entry['relation']  ?? ''));
        $comments  = ($relation !== '' ? $relation . ' — ' : '') . $marker;
        if ($citationJson !== '') {
            $comments .= "\n" . $citationJson;
        }

        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO lists
                (pid, type, title, begdate, `date`, comments, activity, `user`)
             VALUES (?, 'family_history', ?, ?, ?, ?, 1, 'copilot')",
            [$pid, $condition, $now, $now, $comments]
        );
    }

    /**
     * Upsert social history into `history_data` (one row per patient).
     *
     * Only updates fields that are non-empty in the extracted data so that
     * existing documented values are not overwritten with nulls.
     *
     * @param array<string, mixed> $socialHistory
     */
    private function upsertSocialHistory(int $pid, array $socialHistory): void
    {
        // Field mapping: schema key → history_data column name
        $fieldMap = [
            'tobacco'            => 'tobacco',
            'alcohol'            => 'alcohol',
            'recreational_drugs' => 'recreational_drugs',
            'exercise'           => 'exercise_patterns',  // OpenEMR column name
            'caffeine'           => 'coffee',              // OpenEMR column name
        ];

        // Collect only non-empty fields from the extracted data
        $columns = [];
        $values  = [];
        foreach ($fieldMap as $schemaKey => $column) {
            $value = trim((string) ($socialHistory[$schemaKey] ?? ''));
            if ($value !== '') {
                $columns[] = $column;
                $values[]  = $value;
            }
        }

        if ($columns === []) {
            return;
        }

        $existing = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT id FROM history_data WHERE pid = ? ORDER BY id DESC LIMIT 1",
            [$pid]
        );

        if ($existing !== []) {
            // UPDATE only the non-empty extracted fields; leave everything else untouched
            $setClauses = array_map(fn(string $col): string => "`{$col}` = ?", $columns);
            \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                "UPDATE history_data SET " . implode(', ', $setClauses) . " WHERE pid = ?",
                [...$values, $pid]
            );
        } else {
            // First INSERT for this patient
            $colList         = implode(', ', array_map(fn(string $c): string => "`{$c}`", $columns));
            $placeholderList = implode(', ', array_fill(0, count($values), '?'));
            \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                "INSERT INTO history_data ({$colList}, pid) VALUES ({$placeholderList}, ?)",
                [...$values, $pid]
            );
        }
    }

    // ── Deletion ──────────────────────────────────────────────────────────────

    /**
     * Remove all extracted data linked to a document and soft-delete the document itself.
     *
     * Cleans up: procedure_result → procedure_report → procedure_order (labs),
     * lists rows (allergies, problems, family_history, raw_extractions),
     * prescriptions (medications).
     */
    public function deleteDocumentAndExtractions(int $documentId, int $pid): void
    {
        // ── 1. Lab results: procedure_result → procedure_report → procedure_order
        $reportRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
            "SELECT DISTINCT procedure_report_id FROM procedure_result WHERE document_id = ?",
            [$documentId]
        );

        if ($reportRows !== []) {
            // Delete procedure_result rows for this document
            \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                "DELETE FROM procedure_result WHERE document_id = ?",
                [$documentId]
            );

            // Clean up empty procedure_report and procedure_order rows
            foreach ($reportRows as $rr) {
                $reportId = (int) $rr['procedure_report_id'];
                $remaining = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                    "SELECT COUNT(*) AS cnt FROM procedure_result WHERE procedure_report_id = ?",
                    [$reportId]
                );
                if (isset($remaining[0]['cnt']) && (int) $remaining[0]['cnt'] === 0) {
                    // Get the order ID before deleting the report
                    $orderRow = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                        "SELECT procedure_order_id FROM procedure_report WHERE procedure_report_id = ?",
                        [$reportId]
                    );
                    \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                        "DELETE FROM procedure_report WHERE procedure_report_id = ?",
                        [$reportId]
                    );

                    // Delete procedure_order if no reports remain
                    if (isset($orderRow[0]['procedure_order_id'])) {
                        $orderId = (int) $orderRow[0]['procedure_order_id'];
                        $remainingReports = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                            "SELECT COUNT(*) AS cnt FROM procedure_report WHERE procedure_order_id = ?",
                            [$orderId]
                        );
                        if (isset($remainingReports[0]['cnt']) && (int) $remainingReports[0]['cnt'] === 0) {
                            \OpenEMR\Common\Database\QueryUtils::sqlInsert(
                                "DELETE FROM procedure_order WHERE procedure_order_id = ?",
                                [$orderId]
                            );
                        }
                    }
                }
            }
        }

        // ── 2. Intake data in lists (allergies, problems, family_history)
        $marker = '%[copilot:extracted:doc_id:' . $documentId . ']%';
        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "DELETE FROM lists WHERE pid = ? AND comments LIKE ?",
            [$pid, $marker]
        );

        // ── 3. Raw extraction records in lists
        $rawMarker = '%[copilot:raw_extraction:doc_id:' . $documentId . ']%';
        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "DELETE FROM lists WHERE pid = ? AND type = 'copilot_raw_extraction' AND comments LIKE ?",
            [$pid, $rawMarker]
        );

        // ── 4. Medications in prescriptions
        $prescriptionMarker = '%[copilot:extracted:doc_id:' . $documentId . ']%';
        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "DELETE FROM prescriptions WHERE patient_id = ? AND note LIKE ?",
            [$pid, $prescriptionMarker]
        );

        // ── 5. Soft-delete the document itself
        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "UPDATE documents SET deleted = 1 WHERE id = ? AND foreign_id = ?",
            [$documentId, $pid]
        );

        $this->logger->info('Deleted document and all extracted data', [
            'document_id' => $documentId,
            'pid' => $pid,
        ]);
    }

    // ── Utility ───────────────────────────────────────────────────────────────

    /**
     * Lowercase + strip common dosage-form suffixes, mirroring Python normalizeDrugName.
     */
    private function normalizeDrugName(string $name): string
    {
        $name = strtolower(trim($name));
        $name = (string) preg_replace(
            '/\s+(?:tablet|tab|capsule|cap|solution|soln|injection|inj|cream|ointment|patch|inhaler|suspension|susp|syrup|gel|spray|drops|powder)s?\s*$/i',
            '',
            $name
        );
        return (string) preg_replace('/\s+/', ' ', trim($name));
    }

    /**
     * Parse a loose date string (year "2020", or "YYYY-MM-DD", or "~1999") into
     * a MySQL-compatible date string, or return null if unparseable.
     */
    private function parseLooseDate(string $raw): string|null
    {
        $raw = ltrim($raw, '~');

        // Full date: YYYY-MM-DD
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }

        // Year only: YYYY → YYYY-01-01
        if (preg_match('/^\d{4}$/', $raw)) {
            return $raw . '-01-01';
        }

        return null;
    }
}
