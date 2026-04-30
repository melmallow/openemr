<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Intentionally inert: interaction checking requires an external, citeable knowledge source.
 * Do not infer drug interactions from the LLM alone.
 */
final class MedicationInteractionRule
{
    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        unset($payload);
        return null;
    }
}
