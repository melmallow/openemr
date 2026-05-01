<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final class BriefingEnricher
{
    private readonly EncounterGapChecker $gapChecker;
    private readonly DataScopeDisclaimer $scopeDisclaimer;
    private readonly ClinicalConflictChecker $conflictChecker;
    private readonly MedicationFilter $medicationFilter;

    public function __construct(\DateTimeImmutable $now)
    {
        $this->gapChecker = new EncounterGapChecker($now);
        $this->scopeDisclaimer = new DataScopeDisclaimer($now);
        $this->conflictChecker = new ClinicalConflictChecker();
        $this->medicationFilter = new MedicationFilter();
    }

    /**
     * @param array<string, array<string, mixed>> $toolResults
     */
    public function enrich(array $toolResults): BriefingEnrichment
    {
        $encounterData = $toolResults['get_encounter_history'] ?? ['entries' => []];
        $problemData = $toolResults['get_problem_list'] ?? ['entries' => []];
        $medData = $toolResults['get_active_medications'] ?? ['entries' => []];

        $problemEntries = is_array($problemData['entries'] ?? null) ? $problemData['entries'] : [];
        $medEntries = is_array($medData['entries'] ?? null) ? $medData['entries'] : [];

        $prepend = [];
        $append = [];

        // Edge Case 3: Clinical conflicts (must appear first)
        $conflictResult = $this->conflictChecker->check($problemEntries);
        if ($conflictResult->conflicts !== []) {
            $lines = ['Clinical Conflicts:'];
            foreach ($conflictResult->conflicts as $conflict) {
                $lines[] = sprintf(
                    '- %s + %s: %s',
                    $conflict->conditionA,
                    $conflict->conditionB,
                    $conflict->description,
                );
            }
            $prepend[] = implode("\n", $lines);
        }

        // Edge Case 1: Encounter gap warning
        $gapResult = $this->gapChecker->check($encounterData);
        if ($gapResult->hasWarning) {
            $prepend[] = $gapResult->message;
        }

        // Edge Case 2: Data scope disclaimer (always present) + staleness warnings
        $scopeResult = $this->scopeDisclaimer->generate($problemEntries, $medEntries);
        $append[] = $scopeResult->disclaimer;
        foreach ($scopeResult->stalenessWarnings as $warning) {
            $append[] = $warning;
        }

        // Edge Case 4: Medication filtering
        $lastEncounterDate = $this->extractLastEncounterDate($encounterData);
        $medFilterResult = $this->medicationFilter->filter($medEntries, $lastEncounterDate);

        $filteredMeds = $medFilterResult->wasFiltered ? $medFilterResult->medications : null;
        $filterNote = $medFilterResult->wasFiltered ? $medFilterResult->filterNote : '';

        return new BriefingEnrichment($prepend, $append, $filteredMeds, $filterNote);
    }

    /**
     * @param array<string, mixed> $encounterData
     */
    private function extractLastEncounterDate(array $encounterData): ?string
    {
        $entries = $encounterData['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return null;
        }
        $latest = null;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $date = $entry['date'] ?? '';
            if (!is_string($date) || $date === '') {
                continue;
            }
            $dateOnly = substr($date, 0, 10);
            if ($latest === null || $dateOnly > $latest) {
                $latest = $dateOnly;
            }
        }
        return $latest;
    }
}
