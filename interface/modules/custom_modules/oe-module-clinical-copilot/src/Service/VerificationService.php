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

        // Fail-closed grounding enforcement:
        //
        // Two blocking conditions — either alone causes status = 'failed':
        //
        // 1. Domain rule violations: impossible vital ranges, extreme lab guard
        //    bands, or temporal incoherence in the assistant text. These fire on
        //    tool_results values, not on LLM prose, so they are high-precision.
        //
        // 2. Unverified attribution claims when tool data is available: the
        //    SourceAttributionChecker extracts a narrow set of patient-specific
        //    claim types (ISO dates, blood pressure readings, medication names
        //    before dosage) and checks each against the tool result payloads.
        //    If any extracted claim cannot be traced to a tool result AND we have
        //    tool data to check against, the response is blocked.
        //    Claims are narrow by design — clinical guideline text and
        //    interpretation sentences are not extracted, only values that are
        //    unambiguously patient-specific.
        $toolResults = $responsePayload['tool_results'] ?? [];
        $hasToolData = is_array($toolResults) && $toolResults !== [];

        $status = ($rulesViolated > 0 || ($claimsFlagged > 0 && $hasToolData))
            ? 'failed'
            : 'passed';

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
