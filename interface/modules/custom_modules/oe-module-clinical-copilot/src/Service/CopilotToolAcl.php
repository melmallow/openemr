<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Common\Acl\AclMain;

/**
 * Per-tool ACL requirements aligned with ARCHITECTURE.md.
 *
 * @return array{0: string, 1: string}|null null if tool has no mapping (deny)
 */
final class CopilotToolAcl
{
    /**
     * @return array{0: string, 1: string}|null
     */
    public static function requiredAclForTool(string $toolName): ?array
    {
        return match ($toolName) {
            'get_patient_demographics', 'get_preventive_care_gaps' => ['patients', 'demo'],
            'get_active_medications', 'check_drug_interactions' => ['patients', 'rx'],
            'get_problem_list', 'get_allergies', 'get_vital_signs', 'get_immunizations' => ['patients', 'med'],
            'get_recent_labs' => ['patients', 'lab'],
            'get_encounter_history' => ['encounters', 'notes'],
            default => null,
        };
    }

    public static function isAllowed(string $toolName): bool
    {
        $spec = self::requiredAclForTool($toolName);
        if ($spec === null) {
            return false;
        }

        return AclMain::aclCheckCore($spec[0], $spec[1]);
    }
}
