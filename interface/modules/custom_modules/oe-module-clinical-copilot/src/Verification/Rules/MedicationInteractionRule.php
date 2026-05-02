<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Flags major drug interactions in the response payload.
 *
 * When the check_drug_interactions tool returns results containing a "major"
 * severity interaction, this rule fires a non-blocking warning (not a
 * violation). The response is NOT blocked — major interactions are expected
 * clinical content that should be surfaced, not suppressed.
 */
final class MedicationInteractionRule implements VerificationRuleInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $toolResults = $payload['tool_results'] ?? [];
        if (!is_array($toolResults)) {
            return null;
        }

        $interactionResult = $toolResults['check_drug_interactions'] ?? null;
        if (!is_array($interactionResult)) {
            return null;
        }

        $interactions = $interactionResult['interactions'] ?? [];
        if (!is_array($interactions)) {
            return null;
        }

        $queriedDrug = (string) ($interactionResult['queried_drug'] ?? 'Unknown');

        foreach ($interactions as $interaction) {
            if (!is_array($interaction)) {
                continue;
            }
            if (strtolower((string) ($interaction['severity'] ?? '')) === 'major') {
                $currentDrug = (string) ($interaction['current_drug'] ?? 'Unknown');
                return 'MAJOR drug interaction flagged: ' . $queriedDrug . ' + ' . $currentDrug
                    . '. Verify before prescribing.';
            }
        }

        return null;
    }
}
