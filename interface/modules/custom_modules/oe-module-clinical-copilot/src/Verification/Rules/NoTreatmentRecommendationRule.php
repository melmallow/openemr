<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Blocks responses where the agent makes treatment recommendations.
 *
 * The agent is a summarization tool — it presents documented clinical data.
 * Treatment directives ("the patient should start", "I recommend initiating")
 * cross into clinical decision-making outside the agent's scope.
 */
final class NoTreatmentRecommendationRule implements VerificationRuleInterface
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\bI\s+(?:would\s+)?recommend\s+(?:starting|initiating|beginning|adding|switching|stopping|discontinuing|increasing|decreasing|prescribing|intensif)/i',
        '/\b(?:the\s+patient|he|she|they)\s+should\s+(?:start|begin|take|receive|initiate|be\s+started|be\s+prescribed|be\s+given)\b/i',
        '/\bI\s+(?:would\s+)?suggest\s+(?:starting|initiating|prescribing|adding|switching\s+to|intensif)/i',
        '/\bconsider\s+(?:adding|starting|initiating|prescribing|switching\s+to|intensif)/i',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $content = (string) ($payload['content'] ?? '');
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'Response contains a treatment recommendation. The agent must not recommend treatments — present documented data only.';
            }
        }
        return null;
    }
}
