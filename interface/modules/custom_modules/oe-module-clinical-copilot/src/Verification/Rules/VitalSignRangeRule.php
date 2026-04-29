<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

final class VitalSignRangeRule
{
    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $vitals = $payload['vitals'] ?? [];
        if (!is_array($vitals)) {
            return null;
        }

        return null;
    }
}
