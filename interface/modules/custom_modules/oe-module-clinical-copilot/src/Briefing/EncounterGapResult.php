<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final readonly class EncounterGapResult
{
    public function __construct(
        public bool $hasWarning,
        public string $message = '',
    ) {
    }
}
