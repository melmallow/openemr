<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

final class DateConsistencyRule
{
    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        return null;
    }
}
