<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final class ClinicalConflictChecker
{
    /**
     * Each rule defines two condition groups. If a patient has at least one condition
     * from group A and at least one from group B, a conflict is reported.
     *
     * Keywords are matched case-insensitively against the problem title.
     * ICD-10 prefixes are matched against the start of the diagnosis code.
     *
     * To add a new rule, append an entry to this array — no logic changes needed.
     *
     * @var list<array{
     *     groupA: array{keywords: list<string>, icd10Prefixes: list<string>},
     *     groupB: array{keywords: list<string>, icd10Prefixes: list<string>},
     *     description: string
     * }>
     */
    /** @var list<array{groupA: array{keywords: list<string>, icd10Prefixes: list<string>}, groupB: array{keywords: list<string>, icd10Prefixes: list<string>}, description: string}> */
    private const CONFLICT_RULES = [
        [
            'groupA' => [
                'keywords' => ['atrial fibrillation', 'afib', 'a-fib', 'dvt', 'deep vein thrombosis', 'pulmonary embolism', 'PE'],
                'icd10Prefixes' => ['I48', 'I26', 'I82'],
            ],
            'groupB' => [
                'keywords' => ['gi bleed', 'gastrointestinal bleed', 'gi bleeding', 'gi hemorrhage', 'peptic ulcer hemorrhage', 'peptic ulcer bleed'],
                'icd10Prefixes' => ['K25.4', 'K25.0', 'K26.4', 'K26.0', 'K92.0', 'K92.1', 'K92.2'],
            ],
            'description' => 'Anticoagulation may be indicated for the first condition but is contraindicated due to active bleeding risk from the second condition.',
        ],
        [
            'groupA' => [
                'keywords' => ['chronic kidney disease', 'ckd', 'renal failure', 'renal insufficiency'],
                'icd10Prefixes' => ['N18', 'N19'],
            ],
            'groupB' => [
                'keywords' => ['osteoarthritis', 'chronic pain', 'degenerative joint'],
                'icd10Prefixes' => ['M15', 'M16', 'M17', 'M18', 'M19', 'G89.2', 'G89.4'],
            ],
            'description' => 'NSAIDs are commonly used for pain/arthritis management but are contraindicated in chronic kidney disease due to nephrotoxicity risk.',
        ],
        [
            'groupA' => [
                'keywords' => ['heart failure', 'hypertension', 'essential hypertension', 'htn'],
                'icd10Prefixes' => ['I50', 'I10', 'I11', 'I12', 'I13'],
            ],
            'groupB' => [
                'keywords' => ['asthma', 'reactive airway', 'bronchospasm'],
                'icd10Prefixes' => ['J45', 'J46'],
            ],
            'description' => 'Beta-blockers may be indicated for the cardiac condition but are relatively contraindicated in asthma/reactive airway disease due to bronchospasm risk.',
        ],
    ];

    /**
     * @param list<array<string, mixed>> $problemEntries
     */
    public function check(array $problemEntries): ConflictCheckResult
    {
        if ($problemEntries === []) {
            return new ConflictCheckResult();
        }

        $conflicts = [];
        foreach (self::CONFLICT_RULES as $rule) {
            $matchA = $this->findMatch($problemEntries, $rule['groupA']);
            $matchB = $this->findMatch($problemEntries, $rule['groupB']);

            if ($matchA !== null && $matchB !== null) {
                $conflicts[] = new ClinicalConflict(
                    $matchA,
                    $matchB,
                    $rule['description'],
                );
            }
        }

        return new ConflictCheckResult($conflicts);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array{keywords: list<string>, icd10Prefixes: list<string>} $group
     * @return string|null The matched problem title, or null if no match
     */
    private function findMatch(array $entries, array $group): ?string
    {
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $title = strtolower(trim((string) ($entry['title'] ?? '')));
            $icd10 = strtoupper(trim((string) ($entry['diagnosis'] ?? '')));

            foreach ($group['keywords'] as $keyword) {
                if ($title !== '' && str_contains($title, strtolower($keyword))) {
                    return (string) ($entry['title'] ?? '');
                }
            }

            if ($icd10 !== '') {
                foreach ($group['icd10Prefixes'] as $prefix) {
                    if (str_starts_with($icd10, strtoupper($prefix))) {
                        return (string) ($entry['title'] ?? $icd10);
                    }
                }
            }
        }

        return null;
    }
}
