<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Flags implausible vitals in tool payloads (data-quality signal, not clinical diagnosis).
 */
final class VitalSignRangeRule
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
            $pulse = self::toFloat($row['pulse'] ?? null);
            if ($pulse !== null && ($pulse < 20 || $pulse > 260)) {
                return 'Vital pulse outside plausible range.';
            }
            $bps = self::toFloat($row['bps'] ?? null);
            $bpd = self::toFloat($row['bpd'] ?? null);
            if ($bps !== null && ($bps < 50 || $bps > 300)) {
                return 'Systolic BP outside plausible range.';
            }
            if ($bpd !== null && ($bpd < 25 || $bpd > 200)) {
                return 'Diastolic BP outside plausible range.';
            }
            $temp = self::toFloat($row['temperature'] ?? null);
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

    private static function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        if (!is_string($v)) {
            return null;
        }
        if (preg_match('/-?\d+(?:\.\d+)?/', $v, $m)) {
            return (float) $m[0];
        }

        return null;
    }
}
