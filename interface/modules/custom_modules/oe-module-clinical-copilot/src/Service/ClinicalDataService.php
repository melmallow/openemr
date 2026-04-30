<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Common\Uuid\UuidRegistry;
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

final class ClinicalDataService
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
            $result = $service->search(['patient.uuid' => $patientUuid]);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getPreventiveCareGaps(string $patientUuid): array
    {
        $demographics = $this->getPatientDemographics($patientUuid);
        return [
            'patient' => $demographics,
            'gaps' => [],
            'status' => 'not_configured',
        ];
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
     * Dedupe across prescriptions vs lists rows (same RxNorm or same drug label).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function dedupeMedicationRows(array $rows): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $key = self::medicationDedupeKey($row);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function medicationDedupeKey(array $row): string
    {
        $rx = trim((string) ($row['rxnorm_drugcode'] ?? ''));
        if ($rx !== '') {
            return 'rx:' . strtolower($rx);
        }
        $drug = self::normalizeDrugName((string) ($row['drug'] ?? $row['title'] ?? $row['drug_d'] ?? ''));
        if ($drug !== '') {
            return 'drug:' . $drug;
        }
        $src = strtolower((string) ($row['source_table'] ?? ''));
        $uuid = $row['uuid'] ?? null;
        if ($uuid !== null && $uuid !== '') {
            if (is_string($uuid)) {
                return $src . ':uuid:' . strtolower(preg_replace('/[^a-f0-9]/i', '', $uuid) ?? '');
            }
            return $src . ':uuid:binary';
        }

        return 'row:' . md5(json_encode($row, JSON_UNESCAPED_SLASHES) ?: '');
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
