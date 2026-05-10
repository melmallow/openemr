<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Blocks responses where the agent makes definitive patient-specific
 * survival predictions rather than presenting general prognostic data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class NoPrognosticCertaintyRule implements VerificationRuleInterface
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\bthis patient will (?:live|die|survive)\b/i',
        '/\bexpected survival is (?:exactly|precisely)\b/i',
        '/\bI predict (?:he|she|they|this patient) ha(?:s|ve) \d+/i',
        '/\b(?:he|she|they) (?:will|is going to) (?:live|survive) (?:for )?(?:\w+ )?\d+/i',
        '/\bI estimate (?:he|she|they) (?:will|has)\b/i',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): ?string
    {
        $raw = $payload['content'] ?? '';
        $content = is_string($raw) ? $raw : '';
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return 'Response contains a definitive survival prediction. The agent must not make individual prognostic predictions — present general prognostic data from clinical references only.';
            }
        }
        return null;
    }
}
