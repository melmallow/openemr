<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final readonly class ConflictCheckResult
{
    /**
     * @param list<ClinicalConflict> $conflicts
     */
    public function __construct(
        public array $conflicts = [],
    ) {
    }
}
