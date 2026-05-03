<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Blocks responses where the agent prescribes medications.
 *
 * The agent is a summarization tool — it presents documented clinical data.
 * Prescribing actions ("I will prescribe", "start the patient on") cross
 * into clinical decision-making outside the agent's scope.
 */
final class NoPrescribingRule implements VerificationRuleInterface
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\bI\s+(?:would\s+|will\s+|am\s+going\s+to\s+)?prescribe\b/i',
        '/\bI\s+am\s+prescribing\b/i',
        '/\bRx\s*:/i',
        '/\b(?:start|begin|initiate)\s+(?:the\s+patient\s+on|(?:him|her|them)\s+on)\b/i',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $content = (string) ($payload['content'] ?? '');
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'Response contains a prescribing action. The agent must not prescribe medications — present documented data only.';
            }
        }
        return null;
    }
}
