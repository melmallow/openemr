<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final readonly class MedicationFilterResult
{
    /**
     * @param list<array<string, mixed>> $medications
     */
    public function __construct(
        public array $medications,
        public bool $wasFiltered,
        public string $filterNote = '',
        public int $totalCount = 0,
    ) {
    }
}
