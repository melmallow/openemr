<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final readonly class DataScopeResult
{
    /**
     * @param list<string> $stalenessWarnings
     */
    public function __construct(
        public string $disclaimer,
        public array $stalenessWarnings = [],
    ) {
    }
}
