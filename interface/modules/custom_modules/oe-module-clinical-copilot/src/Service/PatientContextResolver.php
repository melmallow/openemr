<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\PatientService;

/**
 * Resolves the active chart patient UUID from the session (pid), never from client input.
 */
final class PatientContextResolver
{
    public function resolveActivePatientUuidString(HttpRestRequest $request): string
    {
        $pid = (int) $request->getSession()->get('pid', 0);
        if ($pid <= 0) {
            return '';
        }

        $patientService = new PatientService();
        $binaryUuid = $patientService->getUuid((string) $pid);
        if ($binaryUuid === false || $binaryUuid === '') {
            return '';
        }

        return UuidRegistry::uuidToString($binaryUuid);
    }
}
