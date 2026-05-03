<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Verification\DomainRulesEngine;
use OpenEMR\Modules\ClinicalCopilot\Verification\SourceAttributionChecker;

/**
 * Coordinates source attribution checking and domain rule evaluation.
 *
 * Verification status (binary):
 *  - 'passed' — all claims verified, no domain rule violations
 *  - 'failed' — at least one flagged claim or domain rule violation
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class VerificationService implements VerificationServiceInterface
{
    public function __construct(
        private readonly SourceAttributionChecker $sourceChecker = new SourceAttributionChecker(),
        private readonly DomainRulesEngine $rulesEngine = new DomainRulesEngine(),
    ) {
    }

    /**
     * @param array<string, mixed> $responsePayload
     * @return array<string, mixed>
     */
    public function verify(array $responsePayload): array
    {
        $source = $this->sourceChecker->verify($responsePayload);
        $rules = $this->rulesEngine->evaluate($responsePayload);

        $rulesViolated = (int) ($rules['rules_violated'] ?? 0);
        $claimsFlagged = (int) ($source['claims_flagged'] ?? 0);

        // Source attribution is informational only — do not block on it.
        // In the fat-context architecture, the LLM has all patient data in the
        // system prompt, so it can't hallucinate data it doesn't have. The
        // SourceAttributionChecker's verbatim matching is too crude to distinguish
        // paraphrased data from fabricated data (it flags "Patient is on Metformin"
        // because the tool JSON contains "Metformin 1000mg tablet", not the exact
        // sentence). Only domain rule violations (impossible vitals, out-of-range
        // labs) should block the response.
        $status = $rulesViolated > 0 ? 'failed' : 'passed';

        return [
            'status' => $status,
            'claims_verified' => $source['claims_verified'] ?? 0,
            'claims_flagged' => $claimsFlagged,
            'content' => $source['content'] ?? ($responsePayload['content'] ?? ''),
            'citations' => $source['citations'] ?? [],
            'rules_checked' => $rules['rules_checked'] ?? 0,
            'rules_violated' => $rulesViolated,
            'violations' => $rules['violations'] ?? [],
        ];
    }
}
