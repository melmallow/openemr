<?php

/**
 * Interface for drug interaction lookup services.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface RxNavInteractionServiceInterface
{
    /**
     * Resolve a drug name to an RxNorm CUI.
     */
    public function resolveRxCui(string $drugName): ?string;

    /**
     * Check pairwise drug interactions for a list of medications.
     *
     * @param list<array{drug: string, rxcui: ?string}> $medications
     * @return array{
     *     queried_drug: null,
     *     medications_checked: list<string>,
     *     medications_skipped: list<string>,
     *     interactions: list<array{severity: string, drug_a: string, drug_b: string, description: string, source: string}>,
     *     error?: string,
     * }
     */
    public function checkInteractions(array $medications): array;
}
