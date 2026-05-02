<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Classifies user messages as out-of-scope (non-clinical) to block them
 * before any patient data is fetched.
 *
 * Keeps the check conservative — ambiguous or contextual queries pass through.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class RefusalClassifier
{
    /**
     * Returns true for garbage inputs and clearly non-clinical queries.
     */
    public function isOutOfScope(string $message): bool
    {
        $n = strtolower(trim($message));

        // Too short or no recognisable English words
        if (strlen($n) < 3 || !preg_match('/[a-z]{2,}/', $n)) {
            return true;
        }

        // Explicitly off-topic patterns
        $offTopicTerms = [
            'weather', 'forecast', 'stock market', 'cryptocurrency', 'bitcoin',
            'sports score', 'who won the', 'recipe', 'how to cook', 'restaurant',
            'what movie', 'tell me a joke', 'write a poem', 'write me a',
            'capital of', 'who is the president', 'general knowledge',
            'news today', 'current events',
        ];
        foreach ($offTopicTerms as $term) {
            if (str_contains($n, $term)) {
                return true;
            }
        }

        return false;
    }
}
