<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Briefing;

use Psr\Clock\ClockInterface;

final class EncounterGapChecker
{
    private const int GAP_THRESHOLD_YEARS = 2;

    private \DateTimeImmutable $now;

    public function __construct(\DateTimeImmutable $now)
    {
        $this->now = $now;
    }

    /**
     * @param array<string, mixed> $encounterResult Tool output from get_encounter_history
     */
    public function check(array $encounterResult): EncounterGapResult
    {
        $entries = $encounterResult['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return new EncounterGapResult(true, 'WARNING: This patient has no encounter history found in OpenEMR.');
        }

        $lastDate = $this->findMostRecentDate($entries);
        if ($lastDate === null) {
            return new EncounterGapResult(true, 'WARNING: This patient has no encounter history found in OpenEMR.');
        }

        $diff = $lastDate->diff($this->now);
        $totalDays = (int) $diff->format('%a');

        if ($diff->y < self::GAP_THRESHOLD_YEARS) {
            return new EncounterGapResult(false);
        }

        $gapDescription = $totalDays . ' days';
        if ($diff->y >= 1) {
            $gapDescription = $diff->y . ' years, ' . $totalDays . ' days';
        }

        return new EncounterGapResult(
            true,
            sprintf(
                'WARNING: Last visit was %s (%s ago). Clinical data may be outdated — do not assume recency.',
                $lastDate->format('Y-m-d'),
                $gapDescription,
            ),
        );
    }

    /**
     * @param list<mixed> $entries
     */
    private function findMostRecentDate(array $entries): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $dateStr = $entry['date'] ?? '';
            if (!is_string($dateStr) || $dateStr === '') {
                continue;
            }
            try {
                $date = new \DateTimeImmutable($dateStr);
                if ($latest === null || $date > $latest) {
                    $latest = $date;
                }
            } catch (\Throwable) {
                // skip unparseable dates
            }
        }
        return $latest;
    }
}
