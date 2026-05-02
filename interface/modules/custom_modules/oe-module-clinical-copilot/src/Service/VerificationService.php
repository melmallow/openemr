<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Verification\DomainRulesEngine;
use OpenEMR\Modules\ClinicalCopilot\Verification\SourceAttributionChecker;

/**
 * Coordinates source attribution checking and domain rule evaluation.
 *
 * Verification status:
 *  - 'passed'  — all claims verified, no domain rule violations
 *  - 'partial' — some claims unverified but no domain rule violations
 *  - 'failed'  — at least one domain rule violation fired
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class VerificationService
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

        if ($rulesViolated > 0) {
            $status = 'failed';
        } elseif ($claimsFlagged > 0) {
            $status = 'partial';
        } else {
            $status = 'passed';
        }

        $warnings = $rules['warnings'] ?? [];

        return [
            'status' => $status,
            'claims_verified' => $source['claims_verified'] ?? 0,
            'claims_flagged' => $claimsFlagged,
            'verified_claims' => $source['verified_claims'] ?? [],
            'unverified_claims' => $source['unverified_claims'] ?? [],
            'citations' => $source['citations'] ?? [],
            'content' => $source['content'] ?? ($responsePayload['content'] ?? ''),
            'rules_checked' => $rules['rules_checked'] ?? 0,
            'rules_violated' => $rulesViolated,
            'violations' => $rules['violations'] ?? [],
            'warnings' => $warnings,
        ];
    }
}
