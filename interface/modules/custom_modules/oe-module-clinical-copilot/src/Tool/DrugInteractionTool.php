<?php

/**
 * Drug interaction tool — checks pairwise interactions for all active medications.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;
use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionService;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionServiceInterface;

final class DrugInteractionTool implements ClinicalToolInterface
{
    public function __construct(
        private readonly ClinicalDataServiceInterface $dataService = new ClinicalDataService(),
        private readonly RxNavInteractionServiceInterface $interactionService = new RxNavInteractionService(),
    ) {
    }

    public function getName(): string
    {
        return 'check_drug_interactions';
    }

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function getSchema(): array
    {
        return [
            'name' => 'check_drug_interactions',
            'description' => 'Check for known drug-drug interactions between all of the patient\'s active medications. Returns interaction pairs with severity levels (major, moderate, minor), descriptions, and source databases. No input parameters required — automatically checks all active medications on file.',
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [],
                'required' => [],
            ],
        ];
    }

    public function execute(string $patientUuid): array
    {
        $medResult = $this->dataService->getActiveMedications($patientUuid);

        if (isset($medResult['error'])) {
            return [
                'queried_drug' => null,
                'medications_checked' => [],
                'medications_skipped' => [],
                'interactions' => [],
                'error' => is_string($medResult['error']) ? $medResult['error'] : 'unknown',
                'message' => is_string($medResult['message'] ?? null) ? $medResult['message'] : 'Unable to fetch medications.',
            ];
        }

        $entries = $medResult['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return [
                'queried_drug' => null,
                'medications_checked' => [],
                'medications_skipped' => [],
                'interactions' => [],
            ];
        }

        $medications = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rawDrug = $entry['drug'] ?? '';
            $drug = is_string($rawDrug) ? $rawDrug : '';
            if ($drug === '') {
                continue;
            }
            $rawRxnorm = $entry['rxnorm'] ?? null;
            $rxnorm = is_string($rawRxnorm) && $rawRxnorm !== '' ? $rawRxnorm : null;
            $medications[] = ['drug' => $drug, 'rxcui' => $rxnorm];
        }

        if (count($medications) < 2) {
            $names = array_map(static fn (array $m): string => $m['drug'], $medications);
            return [
                'queried_drug' => null,
                'medications_checked' => $names,
                'medications_skipped' => [],
                'interactions' => [],
            ];
        }

        return $this->interactionService->checkInteractions($medications);
    }
}
