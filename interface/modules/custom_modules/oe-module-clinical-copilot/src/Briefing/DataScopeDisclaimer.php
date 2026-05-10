<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

final class DataScopeDisclaimer
{
    /** @var string */
    private const DISCLAIMER = 'DATA SCOPE NOTICE: This briefing reflects OpenEMR data only. Visits at external facility locations (ER, urgent care, outside specialists) may not be represented.';

    /** @var int */
    private const STALENESS_THRESHOLD_MONTHS = 6;

    private \DateTimeImmutable $now;

    public function __construct(\DateTimeImmutable $now)
    {
        $this->now = $now;
    }

    /**
     * @param list<array<string, mixed>> $problemEntries
     * @param list<array<string, mixed>> $medicationEntries
     */
    public function generate(array $problemEntries, array $medicationEntries): DataScopeResult
    {
        $warnings = [];

        $problemDate = $this->findMostRecentUpdate($problemEntries);
        if ($problemDate !== null && $this->isStale($problemDate)) {
            $warnings[] = sprintf(
                'WARNING: Problem list has not been updated since %s (over %d months ago).',
                $problemDate->format('Y-m-d'),
                self::STALENESS_THRESHOLD_MONTHS,
            );
        }

        $medDate = $this->findMostRecentUpdate($medicationEntries);
        if ($medDate !== null && $this->isStale($medDate)) {
            $warnings[] = sprintf(
                'WARNING: Medication list has not been updated since %s (over %d months ago).',
                $medDate->format('Y-m-d'),
                self::STALENESS_THRESHOLD_MONTHS,
            );
        }

        return new DataScopeResult(self::DISCLAIMER, $warnings);
    }

    private function isStale(\DateTimeImmutable $date): bool
    {
        $threshold = $this->now->modify('-' . self::STALENESS_THRESHOLD_MONTHS . ' months');
        return $date < $threshold;
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function findMostRecentUpdate(array $entries): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $dateStr = $entry['date_modified'] ?? $entry['start_date'] ?? $entry['date_added'] ?? '';
            if (!is_string($dateStr) || $dateStr === '') {
                continue;
            }
            try {
                $date = new \DateTimeImmutable($dateStr);
                if ($latest === null || $date > $latest) {
                    $latest = $date;
                }
            } catch (\Throwable) {
            }
        }
        return $latest;
    }
}
