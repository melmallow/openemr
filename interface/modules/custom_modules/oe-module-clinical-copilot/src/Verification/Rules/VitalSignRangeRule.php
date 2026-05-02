<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Flags implausible vitals in tool payloads (data-quality signal, not clinical diagnosis).
 */
final class VitalSignRangeRule implements VerificationRuleInterface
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
        $vit = $toolResults['get_vital_signs'] ?? null;
        if (!is_array($vit) || isset($vit['error'])) {
            return null;
        }
        $entries = $vit['entries'] ?? [];
        if (!is_array($entries)) {
            return null;
        }

        foreach ($entries as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pulse = NumericParser::toFloat($row['pulse'] ?? null);
            if ($pulse !== null && ($pulse < 20 || $pulse > 260)) {
                return 'Vital pulse outside plausible range.';
            }
            $bps = NumericParser::toFloat($row['bps'] ?? null);
            $bpd = NumericParser::toFloat($row['bpd'] ?? null);
            if ($bps !== null && ($bps < 50 || $bps > 300)) {
                return 'Systolic BP outside plausible range.';
            }
            if ($bpd !== null && ($bpd < 25 || $bpd > 200)) {
                return 'Diastolic BP outside plausible range.';
            }
            $temp = NumericParser::toFloat($row['temperature'] ?? null);
            if ($temp !== null) {
                if ($temp > 55) {
                    if ($temp < 85 || $temp > 115) {
                        return 'Temperature (°F) outside plausible range.';
                    }
                } elseif ($temp < 30 || $temp > 45) {
                    return 'Temperature (°C) outside plausible range.';
                }
            }
        }

        return null;
    }
}
