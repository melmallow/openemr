<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Verification\DomainRulesEngine;
use OpenEMR\Modules\ClinicalCopilot\Verification\SourceAttributionChecker;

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

        $status = 'passed';
        if (($rules['rules_violated'] ?? 0) > 0 || ($source['claims_flagged'] ?? 0) > 0) {
            $status = 'partial';
        }

        return [
            'status' => $status,
            'claims_verified' => $source['claims_verified'] ?? 0,
            'claims_flagged' => $source['claims_flagged'] ?? 0,
            'rules_checked' => $rules['rules_checked'] ?? 0,
            'rules_violated' => $rules['rules_violated'] ?? 0,
            'violations' => $rules['violations'] ?? [],
        ];
    }
}
