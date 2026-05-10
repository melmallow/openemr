<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final class MedicationFilter
{
    /** @var int */
    private const DISPLAY_THRESHOLD = 15;
    /** @var int */
    private const BRIEFING_LIMIT = 10;

    /**
     * High-risk drug keywords matched case-insensitively against the drug name.
     *
     * @var list<string>
     */
    private const HIGH_RISK_KEYWORDS = [
        // Anticoagulants
        'warfarin', 'coumadin', 'heparin', 'enoxaparin', 'lovenox',
        'apixaban', 'eliquis', 'rivaroxaban', 'xarelto', 'dabigatran', 'pradaxa', 'edoxaban',
        // Insulin
        'insulin', 'glargine', 'lantus', 'lispro', 'humalog', 'aspart', 'novolog', 'detemir', 'levemir',
        // Opioids
        'oxycodone', 'hydrocodone', 'morphine', 'fentanyl', 'methadone', 'codeine', 'tramadol',
        'oxycontin', 'percocet', 'vicodin', 'dilaudid', 'hydromorphone', 'buprenorphine', 'suboxone',
        // Immunosuppressants
        'tacrolimus', 'cyclosporine', 'mycophenolate', 'azathioprine', 'sirolimus', 'everolimus',
        // Antiseizure
        'phenytoin', 'dilantin', 'carbamazepine', 'tegretol', 'valproic', 'depakote',
        'lamotrigine', 'levetiracetam', 'topiramate',
        // Narrow therapeutic index
        'digoxin', 'lithium', 'theophylline', 'aminophylline',
    ];

    /**
     * @param list<array<string, mixed>> $medications
     * @param string|null $lastEncounterDate Date of most recent encounter (YYYY-MM-DD), used to detect recently changed meds
     */
    public function filter(array $medications, ?string $lastEncounterDate): MedicationFilterResult
    {
        $totalCount = count($medications);

        if ($totalCount <= self::DISPLAY_THRESHOLD) {
            return new MedicationFilterResult($medications, false, '', $totalCount);
        }

        // Score each medication for prioritization
        $scored = [];
        foreach ($medications as $index => $med) {
            $score = 0;

            // Priority 1: Recently changed (since last encounter)
            if ($lastEncounterDate !== null && $this->wasChangedSince($med, $lastEncounterDate)) {
                $score += 1000;
            }

            // Priority 2: High-risk drug class
            if ($this->isHighRisk($med)) {
                $score += 500;
            }

            // Use original index for stable ordering among same-score meds
            $scored[] = ['index' => $index, 'score' => $score, 'med' => $med];
        }

        // Sort by score descending, then original index ascending for stability
        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            return $a['index'] <=> $b['index'];
        });

        $selected = array_slice($scored, 0, self::BRIEFING_LIMIT);
        $result = array_map(static fn (array $item): array => $item['med'], $selected);

        $filterNote = sprintf(
            'Showing %d of %d active medications (prioritized by risk and recency). Ask "show me the full medication list" to see all.',
            self::BRIEFING_LIMIT,
            $totalCount,
        );

        return new MedicationFilterResult($result, true, $filterNote, $totalCount);
    }

    /**
     * @param array<string, mixed> $med
     */
    private function wasChangedSince(array $med, string $sinceDate): bool
    {
        $modDate = $med['date_modified'] ?? $med['date_added'] ?? null;
        if (!is_string($modDate) || $modDate === '') {
            return false;
        }
        return substr($modDate, 0, 10) >= $sinceDate;
    }

    /**
     * @param array<string, mixed> $med
     */
    private function isHighRisk(array $med): bool
    {
        $drug = strtolower(trim((string) ($med['drug'] ?? '')));
        if ($drug === '') {
            return false;
        }

        foreach (self::HIGH_RISK_KEYWORDS as $keyword) {
            if (str_contains($drug, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
