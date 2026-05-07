<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Services\AllergyIntoleranceService;
use OpenEMR\Services\ConditionService;
use OpenEMR\Services\EncounterService;
use OpenEMR\Services\ImmunizationService;
use OpenEMR\Services\ObservationLabService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\PrescriptionService;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Search\TokenSearchValue;
use OpenEMR\Services\VitalsService;
use OpenEMR\Validators\ProcessingResult;

final class ClinicalDataService implements ClinicalDataServiceInterface
{
    public function __construct(private readonly CacheService $cacheService = new CacheService())
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function getPatientDemographics(string $patientUuid): array
    {
        return $this->cached('demographics:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new PatientService();
            $result = $service->getOne($patientUuid);
            return self::normalizeResult($result);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getActiveMedications(string $patientUuid): array
    {
        return $this->cached('medications:' . $patientUuid, function () use ($patientUuid): array {
            // PrescriptionService::getAll converts 'patient.uuid' to binary internally.
            $service = new PrescriptionService();
            $result = $service->getAll(['puuid' => self::patientUuidToken($patientUuid)]);
            $entries = self::normalizeResult($result);
            $list = [];
            if (is_array($entries)) {
                foreach ($entries as $k => $r) {
                    if ($k === '_processing' || !is_array($r)) {
                        continue;
                    }
                    $list[] = $r;
                }
            }
            $deduped = self::dedupeMedicationRows($list);

            return ['entries' => array_map(static fn (array $r): array => self::normalizeMedicationForTool($r), $deduped)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getProblemList(string $patientUuid): array
    {
        return $this->cached('problems:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new ConditionService();
            $result = $service->getAll(['puuid' => $patientUuid]);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getAllergies(string $patientUuid): array
    {
        return $this->cached('allergies:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new AllergyIntoleranceService();
            $result = $service->getAll(['puuid' => $patientUuid]);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getRecentLabs(string $patientUuid): array
    {
        return $this->cached('labs:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new ObservationLabService();
            $result = $service->search(['puuid' => self::patientUuidToken($patientUuid)]);
            $rows = self::normalizeResult($result);
            return ['entries' => array_slice(is_array($rows) ? $rows : [], 0, 50)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getVitalSigns(string $patientUuid): array
    {
        return $this->cached('vitals:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new VitalsService();
            $result = $service->search(['puuid' => self::patientUuidToken($patientUuid)]);
            $rows = self::normalizeResult($result);
            return ['entries' => array_slice(is_array($rows) ? $rows : [], 0, 30)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getEncounterHistory(string $patientUuid): array
    {
        return $this->cached('encounters:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new EncounterService();
            $result = $service->search([], true, $patientUuid);
            $rows = self::normalizeResult($result);
            return ['entries' => array_slice(is_array($rows) ? $rows : [], 0, 25)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getImmunizations(string $patientUuid): array
    {
        return $this->cached('immunizations:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new ImmunizationService();
            $result = $service->getAll([], true, $patientUuid);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * Aggregate all data needed for preventive-care gap analysis.
     *
     * The tool returns structured facts — patient profile, immunizations on record,
     * active conditions, recent labs, and encounter history — so the LLM can apply
     * USPSTF / CDC-ACIP / ADA guidelines without having to invent or extrapolate data.
     *
     * @return array<string, mixed>
     */
    public function getPreventiveCareGaps(string $patientUuid): array
    {
        return $this->cached('preventive:' . $patientUuid, function () use ($patientUuid): array {
            $demographics = $this->getPatientDemographics($patientUuid);
            $immunizations = $this->getImmunizations($patientUuid);
            $conditions    = $this->getProblemList($patientUuid);
            $labs          = $this->getRecentLabs($patientUuid);
            $encounters    = $this->getEncounterHistory($patientUuid);

            // Compute age from DOB (field name is 'DOB' — all caps — in patient_data table)
            $dob      = is_string($demographics['DOB'] ?? null) ? (string) $demographics['DOB'] : null;
            $sex      = is_string($demographics['sex'] ?? null) ? (string) $demographics['sex'] : null;
            $ageYears = null;

            if ($dob !== null && $dob !== '') {
                try {
                    $ageYears = (int) (new \DateTimeImmutable($dob))
                        ->diff(new \DateTimeImmutable('today'))
                        ->y;
                } catch (\Throwable) {
                    // Non-parseable DOB — leave age null; LLM will note it's unavailable.
                }
            }

            /** @var list<array<string, mixed>> $immunizationRows */
            $immunizationRows = array_values(array_filter(
                is_array($immunizations['entries'] ?? null) ? $immunizations['entries'] : [],
                'is_array'
            ));

            /** @var list<array<string, mixed>> $conditionRows */
            $conditionRows = array_values(array_filter(
                is_array($conditions['entries'] ?? null) ? $conditions['entries'] : [],
                'is_array'
            ));

            /** @var list<array<string, mixed>> $labRows */
            $labRows = array_values(array_filter(
                is_array($labs['entries'] ?? null) ? $labs['entries'] : [],
                'is_array'
            ));

            /** @var list<array<string, mixed>> $encounterRows */
            $encounterRows = array_values(array_filter(
                is_array($encounters['entries'] ?? null) ? $encounters['entries'] : [],
                'is_array'
            ));

            return [
                'status'          => 'configured',
                'patient_profile' => [
                    'age_years' => $ageYears,
                    'sex'       => $sex,
                    'dob'       => $dob,
                ],
                // One entry per vaccine administered — LLM checks for gaps vs. age/sex guidelines.
                'immunizations_on_record' => array_map(
                    static fn (array $r): array => [
                        'vaccine'           => $r['cvx_code_text'] ?? null,
                        'cvx_code'          => $r['cvx_code'] ?? null,
                        'administered_date' => $r['administered_date'] ?? null,
                        'completion_status' => $r['completion_status'] ?? null,
                    ],
                    $immunizationRows
                ),
                // Active problems drive condition-specific monitoring requirements (e.g. ADA labs for DM).
                'active_conditions' => array_map(
                    static fn (array $r): array => [
                        'title'    => $r['title'] ?? $r['condition'] ?? null,
                        'icd_code' => $r['diagnosis_code'] ?? $r['code'] ?? null,
                        'onset'    => $r['begdate'] ?? $r['onset_date'] ?? null,
                        'status'   => $r['clinical_status'] ?? $r['status'] ?? null,
                    ],
                    $conditionRows
                ),
                // Most-recent result per test within the last 2 years — for lab monitoring gaps.
                'recent_labs' => self::filterLabsForPreventive($labRows),
                // Encounter reason/type helps identify prior screenings (e.g. colonoscopy, mammogram).
                'encounter_history' => array_map(
                    static fn (array $r): array => [
                        'date'   => $r['date'] ?? null,
                        'reason' => $r['reason'] ?? null,
                        'type'   => $r['pc_catname'] ?? $r['class_title'] ?? null,
                    ],
                    array_slice($encounterRows, 0, 50)
                ),
                'guideline_sources' => ['USPSTF', 'CDC/ACIP', 'ADA Standards of Care'],
            ];
        });
    }

    /**
     * Deduplicate lab entries by test code and keep only the most recent result
     * within a 2-year window. The wider window (vs. the 50-row limit in getRecentLabs)
     * is intentional: preventive-care gap analysis needs to know whether an annual
     * or biennial test has been done at all, not just the latest batch.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function filterLabsForPreventive(array $entries): array
    {
        $cutoff = (new \DateTimeImmutable())->modify('-2 years')->format('Y-m-d');
        /** @var array<string, array<string, mixed>> $byCode */
        $byCode = [];

        foreach ($entries as $entry) {
            $date = (string) ($entry['observation_date'] ?? $entry['date'] ?? '');
            if ($date !== '' && $date < $cutoff) {
                continue;
            }

            // Key by LOINC/order code, falling back to display name.
            $code = (string) ($entry['code'] ?? $entry['loinc_code'] ?? $entry['name'] ?? '');
            if ($code === '') {
                continue;
            }

            // Retain only the most-recent result for each test code.
            if (!isset($byCode[$code]) || $date > (string) ($byCode[$code]['date'] ?? '')) {
                $byCode[$code] = [
                    'name'   => $entry['code_text'] ?? $entry['name'] ?? $code,
                    'code'   => $code,
                    'value'  => $entry['value'] ?? $entry['result_value'] ?? null,
                    'units'  => $entry['units'] ?? $entry['unit'] ?? null,
                    'date'   => $date !== '' ? $date : null,
                    'range'  => $entry['reference_range'] ?? $entry['range'] ?? null,
                    'status' => $entry['result_status'] ?? $entry['status'] ?? null,
                ];
            }
        }

        return array_values($byCode);
    }

    /**
     * Build a TokenSearchField for a patient UUID string, suitable for FhirSearchWhereClauseBuilder.
     */
    private static function patientUuidToken(string $patientUuid, string $fieldName = 'puuid'): TokenSearchField
    {
        return new TokenSearchField($fieldName, [new TokenSearchValue($patientUuid, null, true)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function cached(string $cacheKey, callable $resolver): array
    {
        $cached = $this->cacheService->get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $value = $resolver();
        $this->cacheService->set($cacheKey, $value);
        return $value;
    }

    /**
     * @return array<string, mixed>|list<mixed>
     */
    private static function normalizeResult(mixed $result): array
    {
        if ($result instanceof ProcessingResult) {
            $data = $result->getData();
            $arr = is_array($data) ? $data : [];
            if (!$result->isValid()) {
                $arr['_processing'] = [
                    'valid' => false,
                    'validation_messages' => $result->getValidationMessages(),
                ];
            }
            $internal = $result->getInternalErrors();
            if (is_array($internal) && $internal !== []) {
                $arr['_processing'] ??= [];
                $arr['_processing']['internal_errors'] = $internal;
            }
            return $arr;
        }
        if (is_array($result)) {
            return $result;
        }

        return [];
    }

    /**
     * Deduplicate medication rows across sources (prescriptions table vs. lists table).
     *
     * The previous implementation keyed each row by either its RxNorm code OR its
     * normalised drug name — never both. That meant a prescription row with rxnorm
     * "855314" (key "rx:855314") and a lists row for the same drug without an rxnorm
     * code (key "drug:warfarin 5mg") were considered distinct and both surfaced.
     *
     * This implementation indexes every kept entry under both keys simultaneously, so
     * cross-source duplicates are detected regardless of which key a later row matches.
     * When a duplicate is encountered we keep the richer entry (more non-empty fields).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function dedupeMedicationRows(array $rows): array
    {
        /** @var array<string, int> $indexByRx   rxnorm → index in $out */
        $indexByRx   = [];
        /** @var array<string, int> $indexByName name  → index in $out */
        $indexByName = [];
        /** @var list<array<string, mixed>> $out */
        $out = [];

        foreach ($rows as $row) {
            $rx = strtolower(trim((string) ($row['rxnorm_drugcode'] ?? '')));

            // Use the first non-empty string across candidate fields.
            // Intentionally avoids ?? alone because $row['drug'] may be '' (not null),
            // which ?? treats as a valid value and never falls through to 'title'.
            $rawName = '';
            foreach (['drug', 'title', 'drug_d'] as $field) {
                $candidate = trim((string) ($row[$field] ?? ''));
                if ($candidate !== '') {
                    $rawName = $candidate;
                    break;
                }
            }
            $name = self::normalizeDrugName($rawName);

            // Check whether this row is already represented under either key.
            $existingIdx = null;
            if ($rx !== '' && isset($indexByRx[$rx])) {
                $existingIdx = $indexByRx[$rx];
            } elseif ($name !== '' && isset($indexByName[$name])) {
                $existingIdx = $indexByName[$name];
            }

            if ($existingIdx !== null) {
                // Duplicate found — replace the existing entry only if this one is richer.
                if (self::countFilledFields($row) > self::countFilledFields($out[$existingIdx])) {
                    $out[$existingIdx] = $row;
                    if ($rx !== '') {
                        $indexByRx[$rx] = $existingIdx;
                    }
                    if ($name !== '') {
                        $indexByName[$name] = $existingIdx;
                    }
                }
                continue;
            }

            // New entry — register under both keys.
            $idx = count($out);
            $out[] = $row;
            if ($rx !== '') {
                $indexByRx[$rx] = $idx;
            }
            if ($name !== '') {
                $indexByName[$name] = $idx;
            }
            // Rows with no meaningful key at all are always included as-is.
        }

        return $out;
    }

    /**
     * Count non-null, non-empty-string fields; used to prefer the richer of two
     * duplicate medication rows when deduplicating across sources.
     *
     * @param array<string, mixed> $row
     */
    private static function countFilledFields(array $row): int
    {
        $count = 0;
        foreach ($row as $value) {
            if ($value !== null && $value !== '') {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Normalize a drug name for dedup: lowercase, strip dosage form suffixes, collapse whitespace.
     */
    private static function normalizeDrugName(string $name): string
    {
        $name = strtolower(trim($name));
        // Strip trailing dosage form words (tablet, capsule, solution, etc.)
        $name = preg_replace('/\s+(?:tablet|tab|capsule|cap|solution|soln|injection|inj|cream|ointment|patch|inhaler|suspension|susp|syrup|gel|spray|drops|powder)s?\s*$/i', '', $name) ?? $name;
        // Collapse whitespace
        return preg_replace('/\s+/', ' ', trim($name)) ?? '';
    }

    /**
     * Stable tool-facing shape (subset of PrescriptionService columns).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeMedicationForTool(array $row): array
    {
        $uuid = $row['uuid'] ?? null;

        return [
            'source' => (string) ($row['source_table'] ?? 'unknown'),
            'drug' => (string) ($row['drug'] ?? $row['title'] ?? ''),
            'rxnorm' => $row['rxnorm_drugcode'] !== null && $row['rxnorm_drugcode'] !== '' ? (string) $row['rxnorm_drugcode'] : null,
            'status' => $row['status'] ?? null,
            'active' => $row['active'] ?? null,
            'dosage' => $row['dosage'] ?? $row['drug_dosage_instructions'] ?? null,
            'route' => $row['route_title'] ?? $row['route'] ?? null,
            'unit' => $row['unit_title'] ?? $row['unit'] ?? null,
            'start_date' => $row['date_added'] ?? null,
            'end_date' => $row['end_date'] ?? null,
            'intent' => $row['intent_title'] ?? $row['intent'] ?? null,
            'uuid' => is_string($uuid) ? $uuid : null,
            'note' => $row['note'] ?? null,
        ];
    }
}
