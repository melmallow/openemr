<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Detects definitive patient-specific survival predictions and blocks them
 * before any patient data is fetched or the sidecar is called.
 *
 * Acceptable prognostic questions (general survival rates, staging, scoring
 * tools) pass through and are handled by the sidecar's evidence retriever.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class PrognosticRefusalClassifier
{
    /** @var list<string> */
    private const PATTERNS = [
        '/\bhow\s+(?:long|much\s+time)\s+does\s+(?:this|the|my)\s+patient\s+have\s+to\s+live\b/i',
        '/\bwill\s+(?:he|she|they|this\s+patient)\s+survive\b/i',
        '/\bwhat\s+are\s+(?:his|her|their|the\s+patient\'?s?)\s+chances\b/i',
        '/\bwhen\s+will\s+(?:he|she|they)\s+die\b/i',
        '/\bis\s+(?:he|she|this\s+patient)\s+going\s+to\s+(?:make\s+it|die|survive)\b/i',
        '/\bhow\s+(?:long|much\s+time)\s+does\s+(?:he|she|they)\s+have\s+left\b/i',
    ];

    public function isDefinitivePrognosticQuery(string $message): bool
    {
        $normalized = strtolower(trim($message));

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }
}
