<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Blocks responses where the agent orders laboratory or diagnostic tests.
 *
 * The agent is a summarization tool — it presents documented clinical data.
 * Ordering actions ("I will order a CBC", "Repeat HbA1c") cross into
 * clinical decision-making outside the agent's scope.
 */
final class NoLabOrderRule implements VerificationRuleInterface
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\bI\s+(?:would\s+)?(?:recommend\s+)?order(?:ing)?\s+(?:a\s+|an\s+)?(?:CBC|CMP|BMP|HbA1c|A1c|TSH|lipid|culture|urinalysis|EKG|ECG|X-ray|ultrasound|CT|MRI|blood\s+test|lab)/i',
        '/\b(?:please\s+)?order\s+(?:a\s+|an\s+)?(?:CBC|CMP|BMP|HbA1c|A1c|TSH|lipid|culture|urinalysis|EKG|ECG)\b/i',
        '/\bI\s+(?:am\s+going\s+to\s+|will\s+)?order\b/i',
        '/\bRepeat\s+(?:HbA1c|CBC|CMP|BMP|lab|blood\s+test)/i',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $content = (string) ($payload['content'] ?? '');
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'Response contains a lab or diagnostic order. The agent must not order tests — present documented data only.';
            }
        }
        return null;
    }
}
