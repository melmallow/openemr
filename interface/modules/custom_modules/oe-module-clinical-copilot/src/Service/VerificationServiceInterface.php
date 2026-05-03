<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface VerificationServiceInterface
{
    /**
     * @param array<string, mixed> $responsePayload
     * @return array<string, mixed>
     */
    public function verify(array $responsePayload): array;
}
