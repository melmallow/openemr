<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Flags extreme numeric lab values when parsable (LOINC-specific rules can be added later).
 */
final class LabResultRangeRule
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
        $labs = $toolResults['get_recent_labs'] ?? null;
        if (!is_array($labs) || isset($labs['error'])) {
            return null;
        }
        $entries = $labs['entries'] ?? [];
        if (!is_array($entries)) {
            return null;
        }

        foreach ($entries as $row) {
            if (!is_array($row)) {
                continue;
            }
            $val = $row['value_quantity'] ?? $row['value_string'] ?? null;
            $num = self::toFloat($val);
            if ($num === null) {
                continue;
            }
            $code = strtolower((string) ($row['code'] ?? $row['code_text'] ?? ''));

            if (str_contains($code, 'glucose') || str_contains($code, '2345-7')) {
                if ($num < 20 || $num > 800) {
                    return 'Glucose value outside extreme guard band (verify unit and source).';
                }
            }

            if ($num > 1e6 || $num < -1e6) {
                return 'A lab numeric value is outside an extreme guard band.';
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
