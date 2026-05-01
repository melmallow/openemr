<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final readonly class BriefingEnrichment
{
    /**
     * @param list<string> $prependSections Sections to place before briefing content (conflicts, gap warnings)
     * @param list<string> $appendSections  Sections to place after briefing content (disclaimer, staleness)
     * @param list<array<string, mixed>>|null $filteredMedications Filtered medication list, or null if no filtering
     */
    public function __construct(
        public array $prependSections = [],
        public array $appendSections = [],
        public ?array $filteredMedications = null,
        public string $medicationFilterNote = '',
    ) {
    }
}
