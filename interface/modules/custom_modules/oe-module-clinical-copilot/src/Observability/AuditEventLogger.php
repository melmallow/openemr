<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use OpenEMR\Common\Logging\EventAuditLogger;

final class AuditEventLogger
{
    public function logQuery(int $patientId): void
    {
        EventAuditLogger::instance()->newEvent(
            'copilot-query',
            $_SESSION['authUser'] ?? '',
            $_SESSION['authProvider'] ?? '',
            'Clinical Co-Pilot query',
            $patientId,
            'success',
            'clinical-copilot'
        );
    }
}
