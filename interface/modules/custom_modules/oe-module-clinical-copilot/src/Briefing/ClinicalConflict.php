<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final readonly class ClinicalConflict
{
    public function __construct(
        public string $conditionA,
        public string $conditionB,
        public string $description,
    ) {
    }
}
