<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Compares ISO dates mentioned in assistant text with patient DOB and "not in the future".
 */
final class DateConsistencyRule implements VerificationRuleInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $content = (string) ($payload['content'] ?? '');
        $toolResults = $payload['tool_results'] ?? [];
        if (!is_array($toolResults)) {
            return null;
        }
        $demo = $toolResults['get_patient_demographics'] ?? null;
        if (!is_array($demo) || isset($demo['error'])) {
            return null;
        }
        $dobStr = (string) ($demo['DOB'] ?? $demo['birth_datetime'] ?? '');
        $dob = self::parseYmd($dobStr);
        $today = gmdate('Y-m-d');

        if (preg_match_all('/\b(\d{4}-\d{2}-\d{2})\b/', $content, $m)) {
            foreach ($m[1] as $d) {
                if ($d > $today) {
                    return 'Assistant text references a date in the future.';
                }
                if ($dob !== null && $d < $dob) {
                    return 'Assistant text references a date before patient date of birth.';
                }
            }
        }

        return null;
    }

    private static function parseYmd(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            return $m[1];
        }
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (strlen($digits) >= 8 && preg_match('/^(\d{8})/', $digits, $m)) {
            $s = $m[1];
            return substr($s, 0, 4) . '-' . substr($s, 4, 2) . '-' . substr($s, 6, 2);
        }

        return null;
    }
}
