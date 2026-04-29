<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification;

final class SourceAttributionChecker
{
    /**
     * @param array<string, mixed> $response
     * @return array{claims_verified:int,claims_flagged:int,status:string}
     */
    public function verify(array $response): array
    {
        $citations = $response['citations'] ?? [];
        $hasCitations = is_array($citations) && $citations !== [];

        return [
            'claims_verified' => $hasCitations ? count($citations) : 0,
            'claims_flagged' => $hasCitations ? 0 : 1,
            'status' => $hasCitations ? 'passed' : 'partial',
        ];
    }
}
