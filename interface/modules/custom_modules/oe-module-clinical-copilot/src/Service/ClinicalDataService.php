<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Services\AllergyIntoleranceService;
use OpenEMR\Services\ConditionService;
use OpenEMR\Services\EncounterService;
use OpenEMR\Services\ImmunizationService;
use OpenEMR\Services\ObservationService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\PrescriptionService;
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
        return $this->cached('medications:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new PrescriptionService();
            $result = $service->getAll(array_filter(['puuid' => $patientUuid]));
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getProblemList(string $patientUuid): array
    {
        return $this->cached('problems:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new ConditionService();
            $result = $service->search(['puuid' => $patientUuid]);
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
            $result = $service->search(['puuid' => $patientUuid]);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getRecentLabs(string $patientUuid): array
    {
        return $this->cached('labs:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new ObservationService();
            $result = $service->search(['puuid' => $patientUuid, 'category' => 'laboratory']);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getVitalSigns(string $patientUuid): array
    {
        return $this->cached('vitals:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new VitalsService();
            $result = $service->search(['puuid' => $patientUuid]);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getEncounterHistory(string $patientUuid): array
    {
        return $this->cached('encounters:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new EncounterService();
            $result = $service->search(['puuid' => $patientUuid]);
            return ['entries' => self::normalizeResult($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getImmunizations(string $patientUuid): array
    {
        return $this->cached('immunizations:' . $patientUuid, static function () use ($patientUuid): array {
            $service = new ImmunizationService();
            $result = $service->search(['puuid' => $patientUuid]);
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
            return is_array($data) ? $data : [];
        }
        if (is_array($result)) {
            return $result;
        }

        return [];
    }
}
