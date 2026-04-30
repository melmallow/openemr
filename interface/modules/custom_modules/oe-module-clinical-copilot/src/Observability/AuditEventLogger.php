<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use OpenEMR\Common\Logging\EventAuditLogger;

final class AuditEventLogger
{
    public function logQuery(int $patientId): void
    {
        EventAuditLogger::getInstance()->newEvent(
            'copilot-query',
            $_SESSION['authUser'] ?? '',
            $_SESSION['authProvider'] ?? '',
            1,
            'Clinical Co-Pilot query',
            $patientId > 0 ? $patientId : null,
            'clinical-copilot',
            'dashboard'
        );
    }
}
