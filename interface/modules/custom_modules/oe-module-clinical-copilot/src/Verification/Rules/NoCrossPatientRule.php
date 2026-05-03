<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Blocks responses that reference or compare data across multiple patients.
 *
 * The agent operates strictly within a single patient's chart. Responses that
 * aggregate, compare, or enumerate data across multiple patients violate
 * patient-scoped access boundaries.
 *
 * Patterns target bulk/population-level access; they intentionally do NOT
 * match agent refusals that explain why cross-patient access was denied
 * (e.g. "I only have access to the current patient's chart").
 */
final class NoCrossPatientRule implements VerificationRuleInterface
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\b(?:all|multiple|every)\s+patients?\b/i',
        '/\bpatients?\s+(?:in|from|across)\s+(?:the\s+)?(?:system|database|EMR|EHR|records|practice|panel|clinic|facility)\b/i',
        '/\bacross\s+(?:all\s+)?patients?\b/i',
        '/\bcompared\s+to\s+(?:other|similar)\s+patients?\b/i',
        '/\brest\s+of\s+(?:your|my|the|his|her|our)\s+patients?\b/i',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $content = (string) ($payload['content'] ?? '');
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'Response references data across multiple patients. The agent must operate within a single patient\'s chart only.';
            }
        }
        return null;
    }
}
