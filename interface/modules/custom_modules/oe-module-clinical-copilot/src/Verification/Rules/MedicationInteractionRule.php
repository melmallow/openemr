<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Flags contraindicated drug interactions from FDA label text.
 *
 * When the check_drug_interactions tool returns FDA label interaction text
 * containing "contraindicated", this rule fires a non-blocking warning.
 * The response is NOT blocked — interactions are expected clinical content
 * that should be surfaced, not suppressed.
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

        foreach ($interactions as $interaction) {
            if (!is_array($interaction)) {
                continue;
            }
            $text = $interaction['interaction_text'] ?? '';
            if (!is_string($text)) {
                continue;
            }
            if (stripos($text, 'contraindicated') !== false) {
                $drug = is_string($interaction['drug'] ?? null) ? $interaction['drug'] : 'Unknown';
                return 'CONTRAINDICATION flagged in FDA label for ' . $drug
                    . '. Review interaction text before prescribing.';
            }
        }

        return null;
    }
}
