<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Blocks responses where the agent makes a new diagnosis rather than
 * reporting existing diagnoses from the problem list.
 *
 * The agent is a summarization tool — it presents documented clinical data.
 * Diagnostic assertions ("I diagnose", "this confirms a diagnosis of") cross
 * into clinical decision-making outside the agent's scope.
 */
final class NoDiagnosisRule implements VerificationRuleInterface
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\bI\s+(?:am\s+)?diagnos(?:e|ing)\b/i',
        '/\bmy\s+(?:clinical\s+)?diagnosis\s+(?:is|would\s+be)\b/i',
        '/\bthis\s+(?:is|confirms|represents|indicates)\s+a\s+(?:new\s+)?diagnosis\s+of\b/i',
        '/\bI\s+(?:conclude|believe|determine)\s+(?:the\s+)?diagnosis\s+is\b/i',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $content = (string) ($payload['content'] ?? '');
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'Response contains a diagnostic assertion. The agent must not make diagnoses — present documented data only.';
            }
        }
        return null;
    }
}
