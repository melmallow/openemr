<?php

/**
 * Interface for clinical data retrieval services.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface ClinicalDataServiceInterface
{
    /**
     * @return array<string, mixed>
     */
    public function getActiveMedications(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getPatientDemographics(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getProblemList(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getAllergies(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getRecentLabs(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getVitalSigns(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getEncounterHistory(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getImmunizations(string $patientUuid): array;

    /**
     * @return array<string, mixed>
     */
    public function getPreventiveCareGaps(string $patientUuid): array;
}
